<?php
/**
 * The only place Steadhand writes posts: inserts and updates, with a fixed set of fields.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Pipeline;

use Steadhand\Abilities\BlockEditor;
use Steadhand\Capabilities;
use Steadhand\Log\CheckedRead;
use Steadhand\MetaCaps;
use Steadhand\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Writes posts for the write abilities (SPEC §14.1, CLAUDE.md "Layout" rule). Every post write in Steadhand goes through
 * here, and only while Pipeline::is_writing() is true.
 *
 * Rules that hold for every write:
 * - Only the fields listed in INSERT_FIELDS or UPDATE_FIELDS are accepted. Anything else (post_author, post_password,
 *   ID, meta_input, tax_input, post_parent and so on) is an InvalidArgumentException.
 * - post_author is always the current user on insert, and is never passed on update. post_type is never passed on
 *   update.
 * - post_type must be allowed (PostTypes::is_allowed()). An update to a post whose stored type is not allowed, or to a
 *   trashed post, is refused.
 * - The four post-field KSES filters are in place for every write, insert or update, for every field. Steadhand never
 *   removes a KSES filter or a Global Styles filter.
 * - On update, a field the call does not send is put back as it is stored, for that one post. See update().
 */
final class PostWriter {

	/** Fields an insert may set. */
	private const INSERT_FIELDS = array( 'post_type', 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_status', 'post_date_gmt' );

	/** Fields an update may set. */
	private const UPDATE_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_status', 'post_date_gmt' );

	/**
	 * The statuses for which WordPress keeps a slug as sent, without making it unique. WordPress makes a slug unique only for a
	 * live status (wp_unique_post_slug()): a write that stores a slug on one of these is held to the rule in unique_slug_guard(),
	 * and a write that stores a slug on any other status (slug_is_live()) is verified before the write (verified_live_slug()).
	 */
	private const DRAFT_LIKE = array( 'draft', 'pending', 'auto-draft' );

	/** The key that carries a save's guard token into wp_insert_post() and wp_update_post(). WordPress never stores it. */
	private const GUARD_KEY = 'steadhand_slug_guard';

	/** How many times held_slug() repeats its checks before it gives up and stores no slug. */
	private const MAX_SLUG_PASSES = 20;

	/** The bare name WordPress gives a trashed post that had no slug, which a restore must not keep as an address. */
	private const TRASH_MARKER = '__trashed';

	/** The post meta key that holds the ID of the agent user who trashed the post through steadhand/trash-post. */
	public const TRASHED_BY_META = '_steadhand_trashed_by';

	/** The post meta key that holds the trash time that WordPress stored when Steadhand trashed the post. */
	public const TRASH_TIME_META = '_steadhand_trash_time';

	/** The post meta key that WordPress itself stores as the trash time of a trashed post. */
	public const TRASH_CORE_TIME_META = '_wp_trash_meta_time';

	/** The post meta key that holds the post's post_modified_gmt as it was just after the trash (TrashRules::own_trash()). */
	public const TRASH_MODIFIED_META = '_steadhand_trash_modified';

	/** The post meta key that holds the post's own ID, so a copy of a trashed post, with its meta, is not restorable. */
	public const TRASH_POST_META = '_steadhand_trash_post';

	/**
	 * The IDs of the posts whose trash() call is running now, as a set (ID => true). trash_starting() clears the stale core trash keys
	 * only for a post in this set, and only inside steadhand/trash-post. Added and removed by trash().
	 *
	 * @var array<int, true>
	 */
	private static array $trashing = array();

	/** The zero GMT date WordPress stores for "no date". */
	private const ZERO_DATE = '0000-00-00 00:00:00';

	/** The post fields that restore() sets and checks: the title, content and excerpt. */
	private const TEXT_FIELDS = array( 'post_title', 'post_content', 'post_excerpt' );

	/**
	 * The title, content and excerpt that each post's last Steadhand save stored, by post ID, as the row holds them (unslashed,
	 * after the save filters). Recorded by save(). An entry is cleared when a capture for the post opens and when it closes
	 * (Snapshots), and every write clears all entries once its outcome is decided (Pipeline::write_logged(), which run() and run_admin() both reach), so no entry outlives
	 * the write that made it, whether or not the write was undoable, failed or threw.
	 *
	 * @var array<int, array{post_title: string, post_content: string, post_excerpt: string}>
	 */
	private static array $written = array();

	/**
	 * The slug faults the guard recorded during a write, keyed by slug_fault_key(), until the writer takes them. Each holds the kind:
	 * 'checked' (the slug verified before the write was set), 'kept' (the post's stored slug was kept) or 'draft' (the post was held to
	 * draft). For 'checked' and 'kept', set is the slug the guard set or kept, which the message compares with the stored slug; for 'draft'
	 * it is empty.
	 *
	 * @var array<string, array{kind: string, set: string}>
	 */
	private static array $slug_faults = array();

	/**
	 * The save filters core adds for post fields (kses_init_filters() in wp-includes/kses.php), by post field. Each is
	 * added at priority 10, as core adds it. Each entry is the hook and the function. Every write has all four in place.
	 */
	private const KSES_FILTERS = array(
		'post_title'            => array( 'title_save_pre', 'wp_filter_kses' ),
		'post_content'          => array( 'content_save_pre', 'wp_filter_post_kses' ),
		'post_excerpt'          => array( 'excerpt_save_pre', 'wp_filter_post_kses' ),
		'post_content_filtered' => array( 'content_filtered_save_pre', 'wp_filter_post_kses' ),
	);

	/**
	 * Creates a post as the current user.
	 *
	 * @param array<string, string> $fields Fields to set. post_type is required and must be allowed.
	 * @return int|\WP_Error The new post ID, or the error WordPress reported.
	 * @throws \LogicException            When called outside a write.
	 * @throws \InvalidArgumentException  When a field is not allowed, or a value is not a string.
	 */
	public static function insert( array $fields ): int|\WP_Error {
		self::assert_writing();
		self::assert_fields( $fields, self::INSERT_FIELDS );

		$type = $fields['post_type'] ?? '';
		if ( ! is_string( $type ) || ! PostTypes::is_allowed( $type ) ) {
			return new \WP_Error( 'steadhand_forbidden', __( 'Not found, or this agent may not access it.', 'steadhand' ), array( 'status' => 403 ) );
		}

		$data                = self::dated( $fields );
		$data['post_type']   = $type;
		$data['post_author'] = get_current_user_id();

		// A new post in a live status gets a slug that is checked before the insert, as a save of a live status is (save()).
		$status   = (string) ( $fields['post_status'] ?? 'draft' );
		$verified = null;
		if ( self::slug_is_live( $status ) ) {
			$verified = self::verified_live_slug(
				self::candidate_slug( (string) ( $fields['post_name'] ?? '' ), (string) ( $fields['post_title'] ?? '' ) ),
				0,
				$status,
				$type,
				0
			);
			if ( null === $verified ) {
				return self::unchecked_slug_refusal();
			}
		}

		$token                   = bin2hex( random_bytes( 16 ) );
		$args                    = wp_slash( $data );
		$args[ self::GUARD_KEY ] = $token;

		$result = self::with_filters_added(
			self::bracket_filters(),
			static fn(): int|\WP_Error => self::with_slug_guard(
				0,
				$type,
				$token,
				array_key_exists( 'post_name', $fields ) || self::slug_is_live( $status ),
				static fn(): int|\WP_Error => wp_insert_post( $args, true ),
				$verified,
				array_key_exists( 'post_name', $fields )
			)
		);

		// A post that was created is reported as created, with its slug as the warnings' business (CreatePost). A fault in its slug
		// is not hidden, though: the post exists, so the partial error carries its ID for the change log and the agent to check.
		$fault = self::take_slug_fault( 0, $token );
		if ( null !== $fault && is_int( $result ) && $result > 0 ) {
			return self::slug_fault_error( $result, $fault, true );
		}

		return $result;
	}

	/**
	 * Updates a post as the current user. The author and type stay as they are.
	 *
	 * Core's wp_update_post() saves every stored field again, through the save filters, not only the fields the call sends.
	 * The four KSES filters are in place for the whole write, for every field, as they are for an insert. No filter is
	 * removed for any field, so no code that runs during the save, such as a save_post listener that writes another post or
	 * a revision insert, runs without them.
	 *
	 * To keep the fields the call does not send byte-identical, update() records their stored values before the write: the
	 * title, content, excerpt and filtered content that $fields does not name. A wp_insert_post_data filter at PHP_INT_MAX puts
	 * each one back, after the save filters have run, and sets it slashed, because core passes $data slashed to that filter
	 * and unslashes it afterwards. The filter acts only on this post's own update (the update flag, the ID and the stored
	 * post type must all match), and only the first time it matches, so a nested update of the same post from a save_post
	 * listener is filtered as usual and is not given these values again. It is removed in finally, whatever happens. The
	 * fields the call sends are never touched by it: they keep the value core computes with the KSES filters.
	 *
	 * The one limit: code that changes the row after wp_insert_post_data (a filter that runs later at PHP_INT_MAX, or a direct
	 * write to the table) can still alter an unsent field. UpdatePost reads the row again after the write and reports
	 * steadhand_update_partial when such a field differs from what was stored before the write.
	 *
	 * The caller's check runs on the post as it is read for this write, not on the post the caller saw (see fresh_post()).
	 *
	 * @param int                   $post_id       Post ID.
	 * @param array<string, string> $fields        Fields to set.
	 * @param callable              $still_allowed Receives the post as read uncached, immediately before the write. Returns true when the
	 *                                             caller may still change it. When it returns false, nothing is written and the result is steadhand_forbidden.
	 * @return int|\WP_Error The post ID, or the error WordPress reported.
	 * @throws \LogicException            When called outside a write.
	 * @throws \InvalidArgumentException  When a field is not allowed, or a value is not a string.
	 */
	public static function update( int $post_id, array $fields, callable $still_allowed ): int|\WP_Error {
		self::assert_writing();
		self::assert_fields( $fields, self::UPDATE_FIELDS );

		$post = self::fresh_post( $post_id, $still_allowed );
		if ( $post instanceof \WP_Error ) {
			return $post;
		}

		// The lock is decided once for this write. A slug change by a locked post is refused (live_children_refusal()), and a
		// locked post keeps its slug in the save (save() pins it).
		$locked = self::locked( $post, true );
		$status = array_key_exists( 'post_status', $fields ) ? (string) $fields['post_status'] : (string) $post->post_status;
		$moves  = array_key_exists( 'post_name', $fields ) && self::slug_would_change( $post, (string) $fields['post_name'], $status );
		$child  = self::live_children_refusal( $post, $moves, $locked );
		if ( null !== $child ) {
			return $child;
		}

		// The stored value of each field the call does not send, as the raw row holds it.
		$keep = array();
		foreach ( array_keys( self::KSES_FILTERS ) as $field ) {
			if ( ! array_key_exists( $field, $fields ) ) {
				$keep[ $field ] = (string) $post->$field;
			}
		}

		return self::save( $post, $fields, $keep, $locked );
	}

	/**
	 * Writes the post content made of kept bytes of the stored content and sent markup, filtered run by run (see assemble()).
	 *
	 * The stored content must still be the content the segments were computed from, or nothing is written and the refusal is
	 * steadhand_refused_content_changed. The title, excerpt and filtered content are put back as they are stored, and the
	 * content is put back as assembled, after the save filters have run. So the save filters never reach the kept bytes, and
	 * only the sent runs are filtered.
	 *
	 * @param int                                                                       $post_id     Post ID.
	 * @param string                                                                    $stored_sha256 SHA-256 of the stored content the segments were computed from.
	 * @param array<int, array{type: string, start?: int, length?: int, text?: string}> $segments  Segments, as BlockEditor::segments() gives them.
	 * @param string                                                                    $preview_sha256 SHA-256 of the content the guardrails checked.
	 * @param callable                                                                  $still_allowed Receives the post as read uncached, immediately before the write. Returns true when the caller may still change it.
	 * @return int|\WP_Error The post ID, or the refusal: steadhand_forbidden, steadhand_refused_content_changed, steadhand_refused_unsupported_markup, steadhand_update_failed, or the error WordPress reported.
	 * @throws \LogicException            When called outside a write.
	 * @throws \InvalidArgumentException  When a segment is not well formed.
	 */
	public static function splice( int $post_id, string $stored_sha256, array $segments, string $preview_sha256, callable $still_allowed ): int|\WP_Error {
		self::assert_writing();

		$post = self::fresh_post( $post_id, $still_allowed );
		if ( $post instanceof \WP_Error ) {
			return $post;
		}

		if ( ! hash_equals( $stored_sha256, hash( 'sha256', (string) $post->post_content ) ) ) {
			return self::content_changed();
		}

		$content = self::assemble( $post_id, (string) $post->post_content, $segments );
		if ( is_wp_error( $content ) ) {
			return $content;
		}

		// The plan took this hash from its own preview, and checked that preview against the content the guardrails saw. So the
		// content assembled here must be the one the guardrails saw. A different result means a filter gave a different output
		// between the steps, so nothing is written.
		if ( ! hash_equals( $preview_sha256, hash( 'sha256', $content ) ) ) {
			return self::preview_changed();
		}

		return self::save(
			$post,
			array( 'post_content' => $content ),
			array(
				'post_title'            => (string) $post->post_title,
				'post_excerpt'          => (string) $post->post_excerpt,
				'post_content_filtered' => (string) $post->post_content_filtered,
				'post_content'          => $content,
			)
		);
	}

	/**
	 * Puts a post's title, content and excerpt back to the text of an earlier revision, and changes nothing else. Used by
	 * steadhand/undo-change only.
	 *
	 * The post must still hold $expected, the text the change left, or nothing is written and the refusal is
	 * steadhand_refused_changed_since (409). That is checked in two places:
	 * 1. before the save, with an uncached read of the row (holds_text());
	 * 2. at the last point this code can reach before core writes the row. wp_insert_post() fires pre_post_update for an
	 *    update immediately before its $wpdb->update() of the posts table (wp-includes/post.php:4993, after the
	 *    wp_insert_post_data filter at 4978). Before that point, this post's row and its revisions are not written. Core can
	 *    rename a trashed post that has the same slug earlier in the save (add_trashed_suffix_to_trashed_posts, post.php:4883
	 *    to 4898), as it does for update-post; that is another post's row, and this check does not concern it.
	 *    An action for this post runs on every pre_post_update for it during the restore, and reads the row again, uncached.
	 *    When the row no longer holds $expected, the action arms a query filter for the very next query. The filter blanks that
	 *    query only when it is the UPDATE of this post's row, which wpdb::update() builds as "UPDATE `posts` SET ... WHERE
	 *    `ID` = <post>" (class-wpdb.php:2719). A blank query makes wpdb::query() return false (class-wpdb.php:2232), so
	 *    wpdb::update() returns false and wp_insert_post() returns a db_update_error before the row is written. No revision
	 *    is made. If the next query is anything else, nothing is blanked, and the call returns steadhand_update_partial.
	 * Nothing is thrown through a hook, and the callbacks take mixed arguments, so a value core passes cannot make them throw.
	 * The action and the filter are removed in finally, on every path.
	 *
	 * The action runs at PHP_INT_MAX. Whether it ran for this post, and whether it found a mismatch, is recorded. When the
	 * save reports success and the action never ran (a listener removed it, for example), the call returns
	 * steadhand_update_partial, never a success. When a mismatch was found and the abort could not be applied, the overwrite
	 * may land; the call returns steadhand_update_partial with the text that says the restore could not be stopped. Two causes
	 * are known: a posts table whose charset is not utf8, utf8mb3, utf8mb4 or latin1 makes wpdb issue a conversion query before
	 * its UPDATE (strip_invalid_text() in process_fields(), class-wpdb.php:2812 to 2828 and 3722 to 3753), and a query filter
	 * from another plugin that rewrites the statement. When a mismatch was found and the save was refused, steadhand_refused_
	 * changed_since is returned only when the row, read again uncached, does not hold $restore. Any other outcome after a
	 * mismatch is steadhand_update_partial.
	 *
	 * The guard runs on every pre_post_update for the post, so a nested update of the same post from an earlier hook is
	 * checked as well. The check is applied to each run, not only the first. A run that matches is not a reason to skip a
	 * later one, and a mismatch found on any run is reported. The after-save read in UndoChange stays.
	 *
	 * The restored bytes are kept as $restore holds them, after the save filters have run (the keep filter in save()), so the
	 * KSES filters never change the text an administrator stored. The stored post_content_filtered is kept as it is. Only the
	 * three text fields are sent. The save itself is WordPress's, as it is for update-post.
	 *
	 * The window that remains: between the action's read of the row and core's UPDATE statement, a concurrent request can
	 * change the row, and this save then overwrites that change. Nothing in this process can close that gap. UndoChange reads
	 * the row again after a successful save and reports steadhand_update_partial when it does not hold $restore.
	 *
	 * A WP_Error from wp_update_post() is returned as it is, unless a mismatch was found, as described above.
	 *
	 * @param int                                                                   $post_id  Post ID.
	 * @param array{post_title: string, post_content: string, post_excerpt: string} $expected The text the post must hold now.
	 * @param array{post_title: string, post_content: string, post_excerpt: string} $restore  The text to store.
	 * @param callable                                                              $still_allowed Receives the post as read uncached, immediately before the write. Returns true when the caller may still change it.
	 * @return int|\WP_Error The post ID, or the refusal or error.
	 */
	public static function restore( int $post_id, array $expected, array $restore, callable $still_allowed ): int|\WP_Error {
		self::assert_writing();
		self::assert_text( $expected );
		self::assert_text( $restore );

		$post = self::fresh_post( $post_id, $still_allowed );
		if ( $post instanceof \WP_Error ) {
			return $post;
		}

		if ( ! self::holds_text( $post_id, $expected ) ) {
			return self::changed_since();
		}

		$checked   = false; // The guard ran at least once for this post.
		$mismatch  = false; // A run of the guard found the row changed.
		$armed     = false; // The next query is stopped, if it is this post's UPDATE.
		$unstopped = false; // After a mismatch, the next query was not this post's UPDATE, so nothing was stopped.

		$guard = static function ( mixed $id ) use ( $post_id, $expected, &$checked, &$mismatch, &$armed ): void {
			if ( (int) $id !== $post_id ) {
				return;
			}

			$checked = true;
			if ( ! self::holds_text( $post_id, $expected ) ) {
				$mismatch = true;
				$armed    = true;
			}
		};

		$stop = static function ( mixed $sql ) use ( $post_id, &$armed, &$unstopped ): mixed {
			if ( ! $armed ) {
				return $sql;
			}

			// One query only: the next query after the guard. Nothing else is blanked.
			$armed = false;
			if ( is_string( $sql ) && self::is_post_update( $sql, $post_id ) ) {
				return '';
			}

			$unstopped = true;

			return $sql;
		};

		$keep = $restore + array( 'post_content_filtered' => (string) $post->post_content_filtered );

		add_action( 'pre_post_update', $guard, PHP_INT_MAX, 1 );
		add_filter( 'query', $stop, PHP_INT_MAX, 1 );
		try {
			$saved = self::save( $post, $restore, $keep );
		} finally {
			remove_action( 'pre_post_update', $guard, PHP_INT_MAX );
			remove_filter( 'query', $stop, PHP_INT_MAX );
		}

		if ( $mismatch ) {
			if ( $unstopped ) {
				return self::abort_failed();
			}

			if ( is_wp_error( $saved ) && ! self::holds_text( $post_id, $restore ) ) {
				return self::changed_since();
			}

			return self::changed_during_save();
		}

		if ( ! $checked && is_int( $saved ) ) {
			return self::unchecked_save();
		}

		return $saved;
	}

	/**
	 * Whether a query is the UPDATE of one post's row, as wpdb::update() builds it for array( 'ID' => $post_id ): it starts
	 * with the UPDATE of the posts table and ends with the WHERE clause for that ID (class-wpdb.php:2719).
	 *
	 * @param string $sql     The query.
	 * @param int    $post_id The post.
	 * @return bool
	 */
	private static function is_post_update( string $sql, int $post_id ): bool {
		global $wpdb;

		return str_starts_with( ltrim( $sql ), 'UPDATE `' . $wpdb->posts . '`' )
			&& str_ends_with( rtrim( $sql ), 'WHERE `ID` = ' . $post_id );
	}

	/**
	 * The refusal for a restore whose abort could not be applied: the overwrite may have landed. The one text for it.
	 *
	 * @return \WP_Error
	 */
	private static function abort_failed(): \WP_Error {
		return new \WP_Error(
			'steadhand_update_partial',
			__( 'The post changed while the restore was being saved, and the restore could not be stopped. Check the post before you continue.', 'steadhand' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * The error for a restore in which the post was found changed, and the outcome cannot be confirmed as a clean refusal.
	 *
	 * @return \WP_Error
	 */
	private static function changed_during_save(): \WP_Error {
		return new \WP_Error(
			'steadhand_update_partial',
			__( 'The post changed while the restore was being saved, so the result cannot be trusted. Check the post before you continue.', 'steadhand' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * The error for a restore that reported success although the check before the save never ran. Nothing is trusted then.
	 *
	 * @return \WP_Error
	 */
	private static function unchecked_save(): \WP_Error {
		return new \WP_Error(
			'steadhand_update_partial',
			__( 'The post was saved, but the check made just before the save did not run, so the restore cannot be confirmed. Check the post before you continue.', 'steadhand' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Whether the post's title, content and excerpt, read from the row now without the object cache, are exactly the given
	 * text. A missing row is not. The comparison is byte for byte.
	 *
	 * @param int                                                                   $post_id Post ID.
	 * @param array{post_title: string, post_content: string, post_excerpt: string} $text    The text.
	 * @return bool
	 */
	public static function holds_text( int $post_id, array $text ): bool {
		global $wpdb;

		// A direct, checked read of the row. The object cache is not used, so a row changed by another request is seen. A failed read is
		// not a row, and a row that is not this post's ID is refused, so no other post's text can match.
		$rows = CheckedRead::rows(
			$wpdb->prepare( "SELECT /* steadhand:post_text */ ID, post_title, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $post_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is core's; every value is bound by prepare().
		);
		if ( null === $rows || 1 !== count( $rows ) ) {
			return false;
		}

		$row = $rows[0];
		if ( (int) ( $row['ID'] ?? 0 ) !== $post_id ) {
			return false;
		}

		foreach ( self::TEXT_FIELDS as $field ) {
			if ( (string) ( $row[ $field ] ?? '' ) !== $text[ $field ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The refusal for a post that changed after the change being undone. The one text for it.
	 *
	 * @return \WP_Error
	 */
	public static function changed_since(): \WP_Error {
		return new \WP_Error(
			'steadhand_refused_changed_since',
			__( 'The post was edited after that change, so it cannot be undone. Nothing was changed.', 'steadhand' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Checks that a text array holds exactly the three text fields, each a string.
	 *
	 * @param array<mixed, mixed> $text Text.
	 * @throws \InvalidArgumentException When the keys differ or a value is not a string.
	 */
	private static function assert_text( array $text ): void {
		$keys = array_keys( $text );
		sort( $keys );
		$want = self::TEXT_FIELDS;
		sort( $want );
		if ( $keys !== $want ) {
			throw new \InvalidArgumentException( 'PostWriter needs exactly the title, content and excerpt.' );
		}

		foreach ( $text as $value ) {
			if ( ! is_string( $value ) ) {
				throw new \InvalidArgumentException( 'PostWriter needs the title, content and excerpt to be strings.' );
			}
		}
	}

	/**
	 * The title, content and excerpt that the last save of this post by Steadhand stored, or null when there is none since it
	 * was cleared. Snapshots::post_revision_after() accepts an after-revision only when it holds exactly this text.
	 *
	 * @param int $post_id Post ID.
	 * @return array{post_title: string, post_content: string, post_excerpt: string}|null
	 */
	public static function written_text( int $post_id ): ?array {
		return self::$written[ $post_id ] ?? null;
	}

	/**
	 * Forgets the text recorded for a post, or for every post when no ID is given. Snapshots calls it with a post ID when a
	 * capture for the post opens and when it closes. Pipeline::write_logged() calls it with no ID once a write's outcome is
	 * decided.
	 *
	 * A nested write clears every entry when it ends, including the outer write's entry. The outer call then names no
	 * after-state and is recorded as not undoable, which is the safe direction.
	 *
	 * @param int|null $post_id Post ID, or null for every post.
	 * @return void
	 */
	public static function forget_written_text( ?int $post_id = null ): void {
		if ( null === $post_id ) {
			self::$written = array();
			return;
		}

		unset( self::$written[ $post_id ] );
	}

	/**
	 * The title, content and excerpt of a save's data, unslashed. The data is slashed when the save filters see it, and core
	 * unslashes it after them, so this is the text the row holds.
	 *
	 * @param array<string, mixed> $data Slashed save data, after the save filters.
	 * @return array{post_title: string, post_content: string, post_excerpt: string}
	 */
	private static function stored_text( array $data ): array {
		return array(
			'post_title'   => wp_unslash( (string) ( $data['post_title'] ?? '' ) ),
			'post_content' => wp_unslash( (string) ( $data['post_content'] ?? '' ) ),
			'post_excerpt' => wp_unslash( (string) ( $data['post_excerpt'] ?? '' ) ),
		);
	}

	/**
	 * The save filters a write puts in place for its whole save, as triples of hook, function and priority: the four KSES
	 * filters, and the custom CSS strip for blocks, which core adds for users without edit_css. The custom CSS pair is
	 * used only when core has the function. Priority 8 is core's, so the strip runs before the global styles filter (9) and KSES (10).
	 *
	 * @return array<int, array{0: string, 1: string, 2: int}>
	 */
	private static function bracket_filters(): array {
		$filters = array();
		foreach ( self::KSES_FILTERS as $pair ) {
			$filters[] = array( $pair[0], $pair[1], 10 );
		}

		if ( function_exists( 'wp_strip_custom_css_from_blocks' ) ) {
			$filters[] = array( 'content_save_pre', 'wp_strip_custom_css_from_blocks', 8 );
			$filters[] = array( 'content_filtered_save_pre', 'wp_strip_custom_css_from_blocks', 8 );
		}

		return $filters;
	}

	/**
	 * Runs a step with every bracket filter that is missing added, and removes only the ones this call added. Used for every save
	 * and every filtered preview, so one list decides the filters.
	 *
	 * @param array<int, array{0: string, 1: string, 2: int}> $pairs Filters to have in place.
	 * @param callable                                        $step  The step.
	 * @return mixed What the step returned.
	 */
	private static function with_filters_added( array $pairs, callable $step ): mixed {
		$added = array();
		foreach ( $pairs as $pair ) {
			if ( false === has_filter( $pair[0], $pair[1] ) ) {
				add_filter( $pair[0], $pair[1], $pair[2] );
				$added[] = $pair;
			}
		}

		try {
			return $step();
		} finally {
			foreach ( array_reverse( $added ) as $pair ) {
				remove_filter( $pair[0], $pair[1], $pair[2] );
			}
		}
	}

	/**
	 * Runs a step while a revision of the post is saved, and makes every revision of that post, and not an autosave, mirror
	 * the post's row as it is stored at that moment: its title, content and excerpt, read again uncached. A revision is
	 * made from the row, never from anything in the call, so a revision matches the row even when the save filters would
	 * change the stored markup (the agent's KSES filters would otherwise strip what an administrator stored).
	 *
	 * Used by save() and by Snapshots::post_revision(). The filter applies to inserts of a revision whose parent is $post_id
	 * only. It is removed in finally.
	 *
	 * @param int      $post_id Post whose revisions mirror its row.
	 * @param callable $step    The step that saves the revision.
	 * @return mixed What the step returned.
	 */
	public static function with_revision_mirror( int $post_id, callable $step ): mixed {
		$mirror = static function ( array $data, array $postarr, array $unsanitized_postarr, bool $update ) use ( $post_id ): array {
			unset( $postarr, $unsanitized_postarr );

			if ( $update || 'revision' !== ( $data['post_type'] ?? null ) || (int) ( $data['post_parent'] ?? 0 ) !== $post_id ) {
				return $data;
			}

			if ( str_ends_with( (string) ( $data['post_name'] ?? '' ), '-autosave-v1' ) ) {
				return $data;
			}

			// Read again from the row. While the cache is suspended nothing can be read fresh, and the save is refused before it
			// gets here (fresh_post()), so the sent text is kept as it is.
			$parent = FreshPost::read( $post_id );
			if ( ! $parent instanceof \WP_Post ) {
				return $data;
			}

			foreach ( array( 'post_title', 'post_excerpt', 'post_content' ) as $field ) {
				// $data is slashed here, as core passes it. Core unslashes it after this filter, so the stored bytes come back.
				$data[ $field ] = wp_slash( (string) $parent->$field );
			}

			return $data;
		};

		add_filter( 'wp_insert_post_data', $mirror, PHP_INT_MAX, 4 );
		try {
			return $step();
		} finally {
			remove_filter( 'wp_insert_post_data', $mirror, PHP_INT_MAX );
		}
	}

	/**
	 * The refusal for content that WordPress produced differently from the content that was checked. The one text for it.
	 *
	 * @return \WP_Error
	 */
	public static function preview_changed(): \WP_Error {
		return new \WP_Error(
			'steadhand_update_failed',
			__( 'The content WordPress produced for this save was not the same as the content that was checked, so nothing was changed. Try again.', 'steadhand' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * The refusal for a post whose content changed after it was read for a write. The one text for it.
	 *
	 * @return \WP_Error
	 */
	public static function content_changed(): \WP_Error {
		return new \WP_Error(
			'steadhand_refused_content_changed',
			__( 'The post changed while this call was running, so nothing was changed. Call steadhand/get-blocks again, then send the operations again.', 'steadhand' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Moves a post to the trash, for steadhand/trash-post. The only call that trashes a post (wp_trash_post()), and it never
	 * deletes one: with the trash turned off, wp_trash_post() deletes the post permanently, so the trash is refused first.
	 *
	 * Order: the trash must be on (retention_days()); the post is read again, uncached, and must be of an allowed type, not trashed, and still
	 * allowed by the caller's check ($still_allowed, run on that post); the protected pages and the sticky posts are refused, and so is a call
	 * whose stored options cannot be read (steadhand_update_failed, see TrashRules::blocker()), before any write. The live-children walk runs,
	 * and the same checks are made again right before wp_trash_post() runs. Core's pre_trash_post filter may refuse it, and nothing is changed
	 * then. Once it has run, trash_starting() clears the stale core trash keys of an earlier trash and any earlier markers. The result is read
	 * again: the post must still exist, and must be in the trash. Then the four marker keys are stored and read back (store_markers()), after
	 * the core trash time has been checked to be exactly one row. If a marker cannot be stored, the move is undone, so a post is never left in
	 * the trash that steadhand/restore-post cannot restore.
	 *
	 * @param int      $post_id       Post ID.
	 * @param callable $still_allowed Receives the post as read uncached, immediately before the trash. Returns true when the caller may still
	 *                                trash it. When it returns false, nothing is changed and the result is steadhand_forbidden.
	 * @return array{previous_status: string, trash_time: int}|\WP_Error The status before, and the trash time core stored.
	 * @throws \LogicException When called outside a write.
	 */
	public static function trash( int $post_id, callable $still_allowed ): array|\WP_Error {
		self::assert_writing();

		// The ID stays in the set only while this call runs, so trash_starting() treats no other trash as this one.
		self::$trashing[ $post_id ] = true;
		try {
			return self::move_to_trash( $post_id, $still_allowed );
		} finally {
			unset( self::$trashing[ $post_id ] );
		}
	}

	/**
	 * The body of trash(), run while the post ID is in $trashing.
	 *
	 * @param int      $post_id       Post ID.
	 * @param callable $still_allowed The caller's check, run on the post as read now.
	 * @return array{previous_status: string, trash_time: int}|\WP_Error
	 */
	private static function move_to_trash( int $post_id, callable $still_allowed ): array|\WP_Error {
		if ( 0 === self::retention_days() ) {
			return self::trash_disabled();
		}

		$post = self::read_row( $post_id );
		if ( null === $post || 'trash' === $post->post_status || ! PostTypes::is_allowed( (string) $post->post_type ) ) {
			return self::not_found();
		}

		// The status the post has now is the one the caller's check is made on, and the one the trash reports as the previous status.
		if ( ! $still_allowed( $post ) ) {
			return self::not_found();
		}

		$previous_status = (string) $post->post_status;
		$previous_slug   = (string) $post->post_name;

		// The trash rules read five options two ways: get_option(), which can serve them from a cache loaded before another request
		// changed them, and the stored rows, read directly (TrashRules::blocker()). The get_option() reads are made fresh before the
		// first check here. The live-children walk below takes many queries, so the options are made fresh again, and checked again,
		// right before the write.
		TrashRules::refresh_options();

		$rule = self::trash_rule_refusal( $post_id );
		if ( null !== $rule ) {
			return $rule;
		}

		// Trashing renames the slug (__trashed), which moves the address of a live child (live_children_refusal()). The walk reads
		// the options that the refresh above made fresh. Only protected-page and sticky reads (no writes) come between that refresh
		// and this walk, so the walk does not reload them again.
		$child = self::live_children_refusal( $post, true, self::locked_checked( $post ) );
		if ( null !== $child ) {
			return $child;
		}

		TrashRules::refresh_options();

		$rule = self::trash_rule_refusal( $post_id );
		if ( null !== $rule ) {
			return $rule;
		}

		// wp_trash_post() saves the post again through the save filters, as an update does, so the text is kept as it is stored.
		// It fires wp_trash_post after core's pre_trash_post filter has passed, and before it writes its own keys. There
		// trash_starting() removes the stale core keys of an earlier trash and the earlier markers, so the new trash leaves
		// exactly one row of each core key (TrashRules::own_trash() needs that).
		self::keep_text_for( $post, static fn(): mixed => wp_trash_post( $post_id ) );

		$after = self::read_row( $post_id );
		if ( null === $after ) {
			return new \WP_Error(
				'steadhand_update_partial',
				__( 'The post could not be read after the trash step, so Steadhand cannot confirm the change. Check the site before you continue.', 'steadhand' ),
				array( 'status' => 500 )
			);
		}

		if ( 'trash' !== (string) $after->post_status ) {
			if ( $previous_status === (string) $after->post_status ) {
				return new \WP_Error(
					'steadhand_update_failed',
					__( 'WordPress could not move the post to the trash, so nothing was changed. Try again.', 'steadhand' ),
					array( 'status' => 500 )
				);
			}

			return new \WP_Error(
				'steadhand_update_partial',
				__( 'The post changed status during the trash step, so the change was at least partly applied. Check the post before you continue.', 'steadhand' ),
				array( 'status' => 500 )
			);
		}

		$time     = (string) TrashRules::value( $post_id, self::TRASH_CORE_TIME_META );
		$modified = (string) $after->post_modified_gmt;
		if ( '' === $time || '' === $modified || ! self::store_markers( $post_id, get_current_user_id(), $time, $modified ) ) {
			// Undo the move: a trashed post that steadhand/restore-post cannot restore is worse than a post that was not trashed.
			// The undo is an untrash, so for a post that was live, its publish hooks run a second time (SPEC section 5).
			$desired  = self::desired_slug( $post_id );
			$verified = self::slug_is_live( $previous_status ) ? self::verified_live_slug(
				self::candidate_slug( $desired, (string) $after->post_title ),
				$post_id,
				$previous_status,
				(string) $after->post_type,
				(int) $after->post_parent
			) : null;
			$back     = self::untrash_as( $post_id, $previous_status, $verified );
			if ( null !== $back && 'trash' !== $back ) {
				self::restore_empty_slug( $post_id, $previous_status, $verified );
			}
			// The status is read again here, after the restore: restore_empty_slug() can save the post again and fall back to draft,
			// so the status untrash_as() returned may no longer be where the post is.
			$row  = self::read_row( $post_id );
			$back = null === $row ? null : (string) $row->post_status;
			self::forget_markers( $post_id );
			// The fault, if any, is cleared here. Where the post is now decides the message (below).
			self::take_slug_fault( $post_id, null );

			if ( null === $back ) {
				return new \WP_Error(
					'steadhand_update_partial',
					__( 'The post could not be read after the move to the trash, so Steadhand cannot confirm where it is. Check the site before you continue.', 'steadhand' ),
					array( 'status' => 500 )
				);
			}

			if ( 'trash' === $back ) {
				return new \WP_Error(
					'steadhand_update_partial',
					__( 'The post was moved to the trash, but Steadhand could not record it, so steadhand-restore-post cannot restore it. Check the post before you continue.', 'steadhand' ),
					array( 'status' => 500 )
				);
			}

			// The post is back as it was when it has the status and the slug it had before the move: the same result as an untrash that
			// did not need the move undone. Otherwise the post is not as it was, and the message names where it is now.
			$stored = self::stored_slug( $post_id );
			if ( $back === $previous_status && $stored === $previous_slug ) {
				return new \WP_Error(
					'steadhand_update_failed',
					__( 'Steadhand could not record the move to the trash, so the post was moved back and nothing was changed. Try again.', 'steadhand' ),
					array( 'status' => 500 )
				);
			}

			return new \WP_Error(
				'steadhand_update_partial',
				sprintf(
					/* translators: 1: the status the post has now, e.g. draft. 2: the slug the post has now. */
					__( 'Steadhand could not record the move to the trash, so it moved the post back as %1$s, with the slug "%2$s", which is not the state it was in before the move. Check the post before you continue.', 'steadhand' ),
					$back,
					$stored
				),
				array( 'status' => 500 )
			);
		}

		return array(
			'previous_status' => $previous_status,
			'trash_time'      => (int) $time,
		);
	}

	/**
	 * The slug WordPress keeps for a trashed post when it restores it: the desired slug, read before the restore, because WordPress
	 * deletes it during the restore.
	 *
	 * @param int $post_id Post ID.
	 * @return string '' when there is none.
	 */
	private static function desired_slug( int $post_id ): string {
		return (string) get_post_meta( $post_id, '_wp_desired_post_slug', true );
	}

	/**
	 * The slug stored for a post, read again uncached. '' when the post no longer exists.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function stored_slug( int $post_id ): string {
		$post = self::read_row( $post_id );

		return null === $post ? '' : (string) $post->post_name;
	}

	/**
	 * The slug a restore asked for, when WordPress stored a different one for a draft or pending status, or '' when it stored the
	 * slug it was asked for (for a live status, the slug is checked before the restore, as verified_live_slug() does for a live save). The desired slug is the one WordPress would
	 * have kept, so it is what the warning compares with the stored slug.
	 *
	 * @param string $stored The slug stored after the restore.
	 * @param string $desired The desired slug read before the restore.
	 * @param string $status  The status the post has now.
	 * @return string
	 */
	private static function slug_asked( string $stored, string $desired, string $status ): string {
		return '' !== $desired && $stored !== $desired && ! self::is_live( $status ) ? $desired : '';
	}

	/**
	 * Takes a post out of the trash, for steadhand/restore-post, to $status. Only a post this agent trashed, and only while that trash
	 * is still the current one (TrashRules::own_trash()). The marker keys are deleted once WordPress has restored the post.
	 *
	 * WordPress's restored status is replaced for this one post only, through wp_untrash_post_status, which is removed again in
	 * finally. The status the post has afterwards is returned as it is, so a caller can see when another filter changed it.
	 *
	 * WordPress takes the status from its own stored record. That record must be exactly one row: with none or several, the post is
	 * restored as a draft, whatever $status asks. If WordPress restores the post live when $status is not live (a filter on its
	 * restore status, for one), the post is set to draft with a status-only save, which keeps the stored text. If that save does not
	 * make it a draft, the post is left live and steadhand_update_partial is returned. This backstop runs before the slug save
	 * (restore_empty_slug()), so that save is made on the status the post really has, and it is held to $status (hold_status()).
	 *
	 * The slug is the one WordPress restores: the desired slug, which WordPress keeps while the post is trashed. For a draft or
	 * pending status, a slug that another post now uses is changed to the one WordPress gives a published post, as in
	 * unique_slug_guard(). The slug stored is returned, and slug_asked is the slug the restore asked for ('' when it was kept).
	 *
	 * The post is read uncached, and $still_allowed is run on it before the restore, so the caller's check is made on the post as it is now.
	 *
	 * @param int      $post_id       The post ID.
	 * @param string   $status        The status to restore the post to.
	 * @param callable $still_allowed Receives the post as read uncached. Returns true when the caller may still restore it. When it returns false,
	 *                                nothing is changed and the result is steadhand_forbidden.
	 * @return array{status: string, restored_as: string, slug: string, slug_asked: string}|\WP_Error The status the post has now,
	 *                                                              the status WordPress gave it before Steadhand set a draft, the
	 *                                                              slug stored, and the slug the restore asked for.
	 * @throws \LogicException When called outside a write.
	 */
	public static function untrash( int $post_id, string $status, callable $still_allowed ): array|\WP_Error {
		self::assert_writing();

		$post = self::read_row( $post_id );
		if ( null === $post || 'trash' !== (string) $post->post_status || ! PostTypes::is_allowed( (string) $post->post_type ) || ! TrashRules::own_trash( $post_id, get_current_user_id() ) ) {
			return self::not_found();
		}

		if ( ! $still_allowed( $post ) ) {
			return self::not_found();
		}

		// A restore puts the slug back, which moves the address of a live child (live_children_refusal()).

		$child = self::live_children_refusal( $post, true, self::restore_locked( $post, true ) );
		if ( null !== $child ) {
			return $child;
		}

		if ( null === TrashRules::stored_status( $post_id ) ) {
			$status = 'draft';
		}

		// A draft or pending post is written back as a draft, so the agent needs steadhand_write_drafts as well (SPEC section 5). A
		// Customizer stub that comes back as a draft needs steadhand_publish instead (MetaCaps::edit_capability_for()).
		// The same reasons as edit_capability_for() (MetaCaps::draft_publish_reason()), read for the status the post comes back with, not
		// for its current status, which is trash. A post with a live child is refused above, by the slug rule, before any of these.
		if ( in_array( $status, array( 'draft', 'pending' ), true ) ) {
			$reason = MetaCaps::draft_publish_reason( $post );
			if ( null !== $reason ) {
				if ( ! Capabilities::user_has( wp_get_current_user(), Capabilities::PUBLISH ) ) {
					return match ( $reason ) {
						'stub'  => self::restore_publish_refusal(),
						'menu'  => self::restore_menu_publish_refusal(),
						default => self::restore_shown_publish_refusal(),
					};
				}
			} elseif ( ! Capabilities::user_has( wp_get_current_user(), Capabilities::WRITE_DRAFTS ) ) {
				return self::restore_draft_refusal();
			}
		}

		$desired = self::desired_slug( $post_id );
		if ( self::restore_would_leave_no_slug( $post, $status, $desired ) ) {
			return new \WP_Error(
				'steadhand_update_failed',
				__( 'This page has, or may have, child pages that are published, scheduled or private. Steadhand could not check the slug the page has to come back with, so restoring it now would leave it with no slug and move their addresses. Nothing was changed. Try again. If it keeps failing, an administrator can restore the page in WordPress.', 'steadhand' ),
				array( 'status' => 500 )
			);
		}

		// A restore to a live status stores the desired slug, or the title's slug when there is none (restore_empty_slug()). That slug is
		// checked before the restore, so a restore that cannot be checked changes nothing.
		$verified = null;
		if ( self::slug_is_live( $status ) ) {
			$verified = self::verified_live_slug(
				self::candidate_slug( $desired, (string) $post->post_title ),
				$post_id,
				$status,
				(string) $post->post_type,
				(int) $post->post_parent
			);
			if ( null === $verified ) {
				return self::unchecked_slug_refusal();
			}
		}

		$now = self::untrash_as( $post_id, $status, $verified );

		// The fault of the restore's own save is taken on every path below, so no fault stays recorded for this post.
		$fault = self::take_slug_fault( $post_id, null );
		if ( null === $now ) {
			return new \WP_Error(
				'steadhand_update_partial',
				__( 'The post could not be read after the restore, so Steadhand cannot confirm the change. Check the site before you continue.', 'steadhand' ),
				array( 'status' => 500 )
			);
		}

		if ( 'trash' === $now ) {
			if ( self::core_trash_time_gone( $post_id ) ) {
				// WordPress removed its trash keys before its update, and the update did not happen. The post is still in the
				// trash with no record of when it went there, so WordPress will not delete it, and Steadhand cannot restore it.
				self::forget_markers( $post_id );

				return new \WP_Error(
					'steadhand_update_partial',
					__( 'The restore failed part-way. The post is still in the trash, and WordPress\'s trash record for it was removed, so WordPress will not delete it automatically and Steadhand can no longer restore it. An administrator should restore it from the Posts → Trash screen.', 'steadhand' ),
					array( 'status' => 500 )
				);
			}

			return new \WP_Error(
				'steadhand_update_failed',
				__( 'WordPress could not restore the post, so nothing was changed. Try again.', 'steadhand' ),
				array( 'status' => 500 )
			);
		}

		// The backstop runs before the slug save, so the slug save sees the status the post has by then and cannot make a post live again.
		$restored_as = $now;
		if ( self::is_live( $now ) && ! self::is_live( $status ) ) {
			$now = self::set_draft( $post_id );
			if ( null === $now || self::is_live( $now ) ) {
				return new \WP_Error(
					'steadhand_update_partial',
					sprintf(
						/* translators: %s: the status the restored post has now, e.g. publish. */
						__( 'The post was restored and is now %s. Steadhand could not set it to draft, so an administrator should check it.', 'steadhand' ),
						$now ?? 'missing'
					),
					array( 'status' => 500 )
				);
			}
		}

		self::restore_empty_slug( $post_id, $status, $verified );
		self::forget_markers( $post_id );

		$stored = self::stored_slug( $post_id );

		$restore_fault = self::take_slug_fault( $post_id, null );
		$fault         = $fault ?? $restore_fault;
		if ( null !== $fault ) {
			return self::slug_fault_error( $post_id, $fault );
		}

		// The backstop for a slug lost during the write itself (after the pre-check, which is made before it): the page is not put back in
		// the trash, because the trash cannot be rebuilt exactly. An administrator sets the slug.
		if ( self::restored_without_slug( $post_id, $desired, $stored ) ) {
			return new \WP_Error(
				'steadhand_update_partial',
				__( 'The post was restored, but it has no slug, so the addresses of any child posts it has have moved. Steadhand could not check the slug the post has to come back with. Set the slug with steadhand-update-post, or ask an administrator to set it.', 'steadhand' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'status'      => $now,
			'restored_as' => $restored_as,
			'slug'        => $stored,
			'slug_asked'  => self::slug_asked( $stored, $desired, $now ),
		);
	}

	/**
	 * Whether a restore left the post with no slug while it has a live descendant, after the write (the backstop of untrash()). The
	 * pre-check (restore_would_leave_no_slug()) is made before the write; this one sees what the write stored. Nothing is written.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $desired The slug WordPress kept for the trashed post, read before the restore.
	 * @param string $stored  The slug stored after the restore.
	 * @return bool
	 */
	private static function restored_without_slug( int $post_id, string $desired, string $stored ): bool {
		if ( '' !== $stored || '' === $desired ) {
			return false;
		}

		$post = self::read_row( $post_id );
		// A row that cannot be read is not known to have no live children, so the lost slug is reported, as an unchecked slug is.
		if ( null === $post ) {
			return true;
		}

		if ( ! is_post_type_hierarchical( (string) $post->post_type ) ) {
			return false;
		}

		TrashRules::refresh_options();

		return TrashRules::has_live_children( $post, true );
	}

	/**
	 * Whether a status is one a post can be seen with: published, scheduled or private.
	 *
	 * @param string $status The status.
	 * @return bool
	 */
	private static function is_live( string $status ): bool {
		return in_array( $status, array( 'publish', 'future', 'private' ), true );
	}

	/**
	 * Sets a restored post to draft with a status-only save: wp_update_post() with the ID and the status, bracketed by keep_text_for(),
	 * so the stored title, content, excerpt and filtered content are the ones WordPress saved. Returns the status the post has now.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null The status after the save, or null when the post no longer exists.
	 */
	private static function set_draft( int $post_id ): ?string {
		$post = self::read_row( $post_id );
		if ( null === $post ) {
			return null;
		}

		self::keep_text_for(
			$post,
			static fn(): mixed => wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				)
			)
		);

		$after = self::read_row( $post_id );

		return null === $after ? null : (string) $after->post_status;
	}

	/**
	 * Runs a save of one post with its status held down, for that post only: a wp_insert_post_data filter at PHP_INT_MAX sets the
	 * save's status to $status only when the save asks for a live status (publish, future or private) and $status is not live. In
	 * every other case the filter returns the data unchanged. So it never raises a status, never overrides a live status the restore
	 * asked for, and never touches a status that is not live, which another plugin may have chosen (a moderation plugin that lowers
	 * a post to pending, for one). Core's date handling for a scheduled post is left to run. The filter is removed in finally.
	 *
	 * Used for the restore itself and for the slug save that follows it, with the status the restore asked for.
	 *
	 * @param int      $post_id Post ID.
	 * @param string   $status  The status the restore asked for.
	 * @param callable $step    The save.
	 * @return mixed What the save returned.
	 */
	private static function hold_status( int $post_id, string $status, callable $step ): mixed {
		$hold = static function ( array $data, array $postarr ) use ( $post_id, $status ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $post_id && ! self::is_live( $status ) && self::is_live( (string) ( $data['post_status'] ?? '' ) ) ) {
				$data['post_status'] = $status;
			}

			return $data;
		};

		add_filter( 'wp_insert_post_data', $hold, PHP_INT_MAX, 2 );
		try {
			return $step();
		} finally {
			remove_filter( 'wp_insert_post_data', $hold, PHP_INT_MAX );
		}
	}

	/**
	 * Gives back an empty slug to a post that WordPress restored from the trash. When the post had no slug, core keeps the bare
	 * "__trashed" suffix it added at the trash, because it restores the stored slug only when that slug is not empty. Left alone, the
	 * post would publish later under the slug "__trashed". The post is saved through keep_text_for(), so only its name changes.
	 *
	 * It runs after the backstop in untrash(). Its save is held to $status, the status the restore asked for (see hold_status()). For a
	 * live $status, WordPress gives the post the slug of its title, which the save checks against the other posts (unique_slug_guard()),
	 * as the restore's own save does. $verified is the slug that check gave in untrash() for this restore, and the fallback if it fails.
	 *
	 * @param int         $post_id  Post ID.
	 * @param string      $status   The status the restore asked for.
	 * @param string|null $verified The slug verified for a live $status (verified_live_slug()), or null for a status that is not live.
	 */
	private static function restore_empty_slug( int $post_id, string $status, ?string $verified ): void {
		$post = self::read_row( $post_id );
		if ( null === $post ) {
			return;
		}

		// The stored desired slug is deleted on every call, not only on the marker path: once the restore has a name (the first save
		// stored one, so the name is no longer the marker), a desired slug left behind would be read by a later restore of this post.
		if ( self::TRASH_MARKER !== (string) $post->post_name ) {
			delete_post_meta( $post_id, '_wp_desired_post_slug' );
			return;
		}

		self::hold_status(
			$post_id,
			$status,
			static fn(): mixed => self::with_slug_guard(
				$post_id,
				(string) $post->post_type,
				null,
				self::slug_is_live( $status ),
				static fn(): mixed => self::keep_text_for(
					$post,
					static fn(): mixed => wp_update_post(
						array(
							'ID'        => $post_id,
							'post_name' => '',
						)
					)
				),
				$verified,
				false,
				self::TRASH_MARKER
			)
		);
		delete_post_meta( $post_id, '_wp_desired_post_slug' );
	}

	/**
	 * Clears the trash markers of a post that WordPress has restored from the trash, by anyone. Hooked to core's untrashed_post action
	 * (Plugin::boot()), so the markers never survive a restore: an administrator who restores and trashes the post again cannot leave
	 * an agent with a marker that matches the new trash time, even when both happen in the same second.
	 *
	 * The argument is whatever the caller passed, so it is typed mixed, and a value that is not a positive integer is ignored.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function untrashed( mixed $post_id ): void {
		$id = self::positive_id( $post_id );
		if ( 0 !== $id ) {
			self::forget_markers( $id );
		}
	}

	/**
	 * Clears the trash markers when a post is about to be trashed, by anyone. Hooked to core's wp_trash_post action, which fires
	 * after core's pre_trash_post filter has passed and before core writes the trash keys. So the markers of an earlier trash never
	 * outlive a new one.
	 *
	 * The stale core trash keys (_wp_trash_meta_status and _wp_trash_meta_time) of an earlier trash are removed too, but only when
	 * steadhand/trash-post is the innermost Steadhand call and the post is the one trash() is working on. Any other trash (an
	 * administrator's, or another plugin's) leaves them alone, so the only change is the markers.
	 *
	 * The argument is whatever the caller passed, so it is typed mixed and a value that is not a positive integer is ignored.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function trash_starting( mixed $post_id ): void {
		$id = self::positive_id( $post_id );
		if ( 0 === $id ) {
			return;
		}

		self::forget_markers( $id );

		if ( self::is_steadhand_trash_of( $id ) ) {
			delete_post_meta( $id, TrashRules::CORE_STATUS_META );
			delete_post_meta( $id, self::TRASH_CORE_TIME_META );
		}
	}

	/**
	 * Clears the trash markers when a post leaves the trash by any route, including a plain status update that does not call
	 * wp_untrash_post(). Hooked to core's transition_post_status action. A status update fires no untrashed_post, so without this the
	 * markers would stay behind, and a later trash would make a second row of each core key.
	 *
	 * The arguments are whatever the caller passed, so they are typed mixed. Nothing happens unless the old status is trash, the new
	 * status is not, and the third argument is a WP_Post with a positive ID.
	 *
	 * @param mixed $new_status The status the post now has.
	 * @param mixed $old_status The status the post had.
	 * @param mixed $post       The post.
	 */
	public static function left_trash( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( 'trash' !== $old_status || 'trash' === $new_status || ! $post instanceof \WP_Post ) {
			return;
		}

		$id = self::positive_id( $post->ID );
		if ( 0 !== $id ) {
			self::forget_markers( $id );
		}
	}

	/**
	 * Whether the call running now is steadhand/trash-post, for the post trash() is working on.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_steadhand_trash_of( int $post_id ): bool {
		return isset( self::$trashing[ $post_id ] )
			&& Pipeline::is_write_call()
			&& 'steadhand/trash-post' === Pipeline::current_ability_name();
	}

	/**
	 * A value a listener was given, as a positive post ID, or 0 when it is not one. The cast is made only for a numeric value.
	 *
	 * @param mixed $value The value.
	 * @return int
	 */
	private static function positive_id( mixed $value ): int {
		if ( ! is_numeric( $value ) ) {
			return 0;
		}

		$id = (int) $value;

		return $id > 0 ? $id : 0;
	}

	/**
	 * The refusal for restoring a draft or pending post without steadhand_write_drafts. Used by the restore ability's object check and
	 * by untrash(), so the text is the same wherever it is asked. It is given only for the agent's own trash (SPEC section 5), so it
	 * reveals nothing about another post.
	 *
	 * @return \WP_Error
	 */
	public static function restore_draft_refusal(): \WP_Error {
		return new \WP_Error(
			'steadhand_forbidden',
			__( 'Restoring a draft needs steadhand_write_drafts as well as steadhand_trash.', 'steadhand' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The refusal for restoring a draft that a published classic menu item links to, without steadhand_publish (MetaCaps::is_menu_linked()).
	 * The object check and the writer's check give it, so the text is the same wherever it is asked.
	 *
	 * @return \WP_Error
	 */
	public static function restore_menu_publish_refusal(): \WP_Error {
		return new \WP_Error(
			'steadhand_forbidden',
			__( 'Restoring a draft that a published menu may link to needs steadhand_publish as well as steadhand_trash, and this agent does not hold steadhand_publish. Nothing was changed.', 'steadhand' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The refusal for a restore to a draft that is shown through its place in the site (MetaCaps::draft_publish_reason(), 'shown').
	 *
	 * @return \WP_Error
	 */
	public static function restore_shown_publish_refusal(): \WP_Error {
		return new \WP_Error(
			'steadhand_forbidden',
			__( 'Restoring this draft needs steadhand_publish as well as steadhand_trash. A published, scheduled or private page under it, or one Steadhand cannot check, may show its title, or the draft may be the site\'s posts page, which the blog page shows. This agent does not hold steadhand_publish. Nothing was changed.', 'steadhand' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * The refusal for restoring a draft that WordPress may publish with a Customizer change, without steadhand_publish. The same
	 * object check and writer check give it, so the text is the same wherever it is asked. It names no changeset.
	 *
	 * @return \WP_Error
	 */
	public static function restore_publish_refusal(): \WP_Error {
		return new \WP_Error(
			'steadhand_forbidden',
			__( 'Restoring a draft that WordPress may publish with a Customizer change needs steadhand_publish as well as steadhand_trash, and this agent does not hold steadhand_publish. Nothing was changed.', 'steadhand' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Whether WordPress holds no _wp_trash_meta_time row for the post, read uncached. Core removes that row before it updates a
	 * restored post, so a post still in the trash without it had its restore fail part-way.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function core_trash_time_gone( int $post_id ): bool {
		wp_cache_delete( $post_id, 'post_meta' );

		return array() === get_post_meta( $post_id, self::TRASH_CORE_TIME_META, false );
	}

	/**
	 * The writer's refusal for the trash rules: the stored options unreadable, a protected page, or a sticky post, in that order, or null
	 * when none applies. One read (TrashRules::blocker(), the union of get_option() and the stored rows) decides it. This is the check
	 * that decides a trash. The get_option() reads are made fresh by the caller (TrashRules::refresh_options()).
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Error|null
	 */
	private static function trash_rule_refusal( int $post_id ): ?\WP_Error {
		return self::refusal_for( TrashRules::blocker( $post_id ) );
	}

	/**
	 * The refusal for the reason TrashRules::blocker() gave, or null for no reason.
	 *
	 * @param string|null $reason 'unreadable', 'front', 'posts', 'privacy', 'sticky', or null.
	 * @return \WP_Error|null
	 */
	private static function refusal_for( ?string $reason ): ?\WP_Error {
		if ( null === $reason ) {
			return null;
		}

		if ( TrashRules::UNREADABLE === $reason ) {
			return self::trash_rules_unreadable();
		}

		if ( 'sticky' === $reason ) {
			return self::sticky_error();
		}

		return self::protected_page_error();
	}

	/**
	 * The refusal for a sticky post: trashing it removes it from the sticky posts, and a restore does not put it back. Null when
	 * the post is not sticky, by the permission layer's cached read (TrashRules::is_sticky()). The writer's check (blocker()) is the
	 * one that also reads the stored row and refuses when it cannot be read.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Error|null
	 */
	public static function sticky_refusal( int $post_id ): ?\WP_Error {
		return TrashRules::is_sticky( $post_id ) ? self::sticky_error() : null;
	}

	/**
	 * The refusal for a sticky post, with its text.
	 *
	 * @return \WP_Error
	 */
	private static function sticky_error(): \WP_Error {
		return new \WP_Error(
			'steadhand_refused_sticky_post',
			__( 'This post is sticky. Trashing it would remove it from the sticky posts, and restoring it would not put it back. Unstick it in WordPress first. Nothing was changed.', 'steadhand' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The refusal the writer gives when the stored options cannot be read, so it cannot tell whether the post is the front page, the
	 * posts page, the privacy policy page or a sticky post. It is a 500, as the other "could not check, nothing was changed" refusals
	 * are, and says nothing about the post. It is given only by move_to_trash(), before any write.
	 *
	 * @return \WP_Error
	 */
	private static function trash_rules_unreadable(): \WP_Error {
		return new \WP_Error(
			'steadhand_update_failed',
			__( 'Steadhand could not check whether this is the site\'s front page, posts page or privacy policy page, or a sticky post. Nothing was changed. Try again.', 'steadhand' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * The trash time in days that WordPress keeps a trashed post for, from EMPTY_TRASH_DAYS, or 0 when the trash is off. 0
	 * means wp_trash_post() would delete the post permanently, so steadhand/trash-post refuses. Read through trash_retention_days(),
	 * which is the one place the rule is decided.
	 *
	 * @return int
	 */
	public static function retention_days(): int {
		return self::trash_retention_days( defined( 'EMPTY_TRASH_DAYS' ) ? EMPTY_TRASH_DAYS : null );
	}

	/**
	 * The trash days a given EMPTY_TRASH_DAYS value allows: its positive whole number, or 0 when it is not one, which turns the
	 * trash off for WordPress. Takes the value as an argument, so the rule can be tested with any value. A numeric string is read
	 * as its number, as WordPress reads it.
	 *
	 * @param mixed $value The value of EMPTY_TRASH_DAYS.
	 * @return int 0 when the trash is off, otherwise the number of days.
	 */
	public static function trash_retention_days( mixed $value ): int {
		if ( is_string( $value ) && 1 === preg_match( '/^\d+\z/', $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && $value > 0 ? $value : 0;
	}

	/**
	 * The refusal for a site with the trash turned off, so that WordPress would delete the post permanently.
	 *
	 * @return \WP_Error
	 */
	public static function trash_disabled(): \WP_Error {
		return new \WP_Error(
			'steadhand_refused_trash_disabled',
			__( 'This site has the trash turned off (EMPTY_TRASH_DAYS), so WordPress would delete the post permanently. Steadhand never deletes permanently. Nothing was changed.', 'steadhand' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Whether a status is draft-like: draft, pending or auto-draft, the statuses WordPress makes no slug uniqueness check for.
	 *
	 * @param string $status The status.
	 * @return bool
	 */
	public static function is_draft_like( string $status ): bool {
		return in_array( $status, self::DRAFT_LIKE, true );
	}

	/**
	 * Whether a status is live, in the sense of slug_is_live(): publish, future, private, or a status a plugin registers.
	 *
	 * @param string $status The status.
	 * @return bool
	 */
	public static function is_slug_live( string $status ): bool {
		return self::slug_is_live( $status );
	}

	/**
	 * Whether the caller may write a live post (published, scheduled or private) with the given ID: the steadhand_publish capability
	 * and the native publish_post check. update-post's status rule and the live-children rule of update and trash ask this, so
	 * there is one definition of it for them. The restore path does not ask it: see restore_locked().
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function may_write_live( int $post_id ): bool {
		return Capabilities::user_has( wp_get_current_user(), Capabilities::PUBLISH ) && current_user_can( 'publish_post', $post_id );
	}

	/**
	 * Whether a save that sets the post's slug to $slug, with the status $status, would store a slug other than the one the post has.
	 * The slug is the one WordPress would store: a draft, pending or auto-draft post gets the held slug (held_slug(), the one the slug
	 * guard gives it), and any other status gets core's own answer from wp_unique_post_slug(), which a save checks before it writes (verified_live_slug()). Nothing is written.
	 *
	 * @param \WP_Post $post   The post as read for the write.
	 * @param string   $slug   The slug the call sends.
	 * @param string   $status The status the post has after the write.
	 * @return bool True when the stored slug would change, and also when the slug the call sends is empty, which is refused as a change.
	 */
	public static function slug_would_change( \WP_Post $post, string $slug, string $status ): bool {
		$candidate = sanitize_title( $slug, '' );
		if ( '' === $candidate ) {
			return true;
		}

		// The slug the post already has is not a move, even when another post uses it: the held slug is only for a different one.
		if ( $candidate === (string) $post->post_name ) {
			return false;
		}

		if ( in_array( $status, self::DRAFT_LIKE, true ) ) {
			$would = self::held_slug( $candidate, (int) $post->ID, (string) $post->post_type, (int) $post->post_parent );
		} else {
			// Flushed first, as held_slug() does: a row left in last_result would be read by a later blanked read of core's.
			global $wpdb;

			$wpdb->flush();
			$would = wp_unique_post_slug( $candidate, (int) $post->ID, $status, (string) $post->post_type, (int) $post->post_parent );
		}

		return $would !== (string) $post->post_name;
	}

	/**
	 * Whether a post is locked: it has a live descendant, and the caller may not write live posts. A locked post keeps its slug in every
	 * save (save() pins it), and a write that would change the slug or trash the post is refused. Only a hierarchical type can be locked,
	 * and the walk stops at the first live descendant. A restore is not decided here: it asks restore_locked(), which asks steadhand_publish
	 * alone, so no restore calls this.
	 *
	 * The walk reads wp_attachment_pages_enabled, through get_option() and the stored row. With $fresh set, the options are reloaded
	 * first, so the get_option() read sees the value in the database. Only the writer passes $fresh, once per write that reaches the
	 * walk. The permission checks call this with the default, and read the cached value; the writer's own check, made with $fresh,
	 * decides.
	 *
	 * @param \WP_Post $post  The post as read for the write.
	 * @param bool     $fresh Whether to reload the trash-rule options before the walk.
	 * @return bool
	 */
	public static function locked( \WP_Post $post, bool $fresh = false ): bool {
		if ( ! is_post_type_hierarchical( (string) $post->post_type ) || self::may_write_live( (int) $post->ID ) ) {
			return false;
		}

		if ( $fresh ) {
			TrashRules::refresh_options();
		}

		return TrashRules::has_live_children( $post, $fresh );
	}

	/**
	 * Whether a restore would leave the post with no slug while it has a live descendant, so their addresses would break.
	 *
	 * A restore of a draft or pending post keeps the slug it has to come back with through the slug guard (unique_slug_guard()), and
	 * the guard stores '' when it cannot verify that slug (held_slug() gives unchanged_slug(), which is '' for a trashed post). This
	 * asks the same question before anything is written, so the restore can be refused with the page still in the trash. The walk
	 * runs only when that answer is '', so an ordinary restore does not walk. Nothing is written.
	 *
	 * A restore with no slug to bring back, or to a status that is not a draft-like one, is never refused here.
	 *
	 * @param \WP_Post $post    The post as read for the restore, in the trash.
	 * @param string   $status  The status the restore asks for.
	 * @param string   $desired The slug WordPress keeps for the trashed post (desired_slug()).
	 * @return bool
	 */
	private static function restore_would_leave_no_slug( \WP_Post $post, string $status, string $desired ): bool {
		if ( '' === $desired || ! in_array( $status, self::DRAFT_LIKE, true ) || ! is_post_type_hierarchical( (string) $post->post_type ) ) {
			return false;
		}

		if ( '' !== self::held_slug( $desired, (int) $post->ID, (string) $post->post_type, (int) $post->post_parent ) ) {
			return false;
		}

		TrashRules::refresh_options();

		return TrashRules::has_live_children( $post, true );
	}

	/**
	 * Whether a post is locked for the writer's own walk in move_to_trash(): locked() with $fresh true, but with no refresh, because
	 * move_to_trash() refreshed the options just before its checks. The walk reads the stored option rows as well (checked).
	 *
	 * @param \WP_Post $post The post as read for the write.
	 * @return bool
	 */
	public static function locked_checked( \WP_Post $post ): bool {
		if ( ! is_post_type_hierarchical( (string) $post->post_type ) || self::may_write_live( (int) $post->ID ) ) {
			return false;
		}

		return TrashRules::has_live_children( $post, true );
	}

	/**
	 * Whether a restore of the post is locked, as restore_locked() decides it, with the stored option rows read too (no reload). The
	 * restore ability's check uses it, so an unreadable row answers the live-children refusal the writer gives, not a publish sentence.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	public static function restore_locked_checked( \WP_Post $post ): bool {
		if ( ! is_post_type_hierarchical( (string) $post->post_type ) || Capabilities::user_has( wp_get_current_user(), Capabilities::PUBLISH ) ) {
			return false;
		}

		return TrashRules::has_live_children( $post, true );
	}

	/**
	 * Whether a restore of the post is locked: it has a live descendant, and the caller does not hold steadhand_publish. Only the restore
	 * path asks this (RestorePost and untrash()); locked() is used for every other write.
	 *
	 * The native publish_post check is not asked here. Steadhand's own capability mapping (MetaCaps) refuses publish_post for every
	 * trashed post, so the native check cannot pass for a restore, and the lock could never be lifted. The restore is limited to the
	 * caller's own trash (TrashRules::own_trash()), and it comes back live only with steadhand_publish (RestorePost), so steadhand_publish
	 * decides here, as it does for the status a restore gets. An extra requirement that core or another plugin puts on publish_post
	 * for the page is honoured by update-post and trash-post, but not by this lock.
	 *
	 * $fresh works as it does for locked(): the options are reloaded before the walk. A restore can reload more than once (this lock, then
	 * the slug check when it gets '', then the backstop), one reload per walk that asks for it.
	 *
	 * @param \WP_Post $post  The post as read for the restore.
	 * @param bool     $fresh Whether to reload the trash-rule options before the walk.
	 * @return bool
	 */
	public static function restore_locked( \WP_Post $post, bool $fresh = false ): bool {
		// A non-hierarchical post's restore is not locked here: its children's status is answered by the publish rule instead
		// (MetaCaps::draft_publish_reason(), 'shown'), which refuses a draft-only agent with a live child page or post under it.
		if ( ! is_post_type_hierarchical( (string) $post->post_type ) || Capabilities::user_has( wp_get_current_user(), Capabilities::PUBLISH ) ) {
			return false;
		}

		if ( $fresh ) {
			TrashRules::refresh_options();
		}

		return TrashRules::has_live_children( $post, $fresh );
	}

	/**
	 * The refusal for a write that would change the address of a live child page, or null when the write may go on.
	 *
	 * A child's URL contains the slugs of all its ancestors whatever their status, so a draft or pending parent with a live child
	 * (published, scheduled or private, or a draft that is a Customizer stub) must not change: changing its slug, trashing it or restoring it would move the child's address. The write is refused when it
	 * changes the slug, trashes the post or restores it, the post is of a hierarchical type, the caller may not write live posts,
	 * and the post has a live descendant (TrashRules::has_live_children()). Nothing is written when it refuses. The restore callers
	 * pass their own lock decision (restore_locked()), which asks steadhand_publish alone.
	 *
	 * @param \WP_Post  $post      The post as read for the write.
	 * @param bool      $moves_url Whether the write changes the post's stored slug, trashes it or restores it.
	 * @param bool|null $locked    Whether the post is locked, when the caller has already decided it, or null to decide it here.
	 * @return \WP_Error|null
	 */
	public static function live_children_refusal( \WP_Post $post, bool $moves_url, ?bool $locked = null ): ?\WP_Error {
		if ( ! $moves_url ) {
			return null;
		}

		if ( ! ( $locked ?? self::locked( $post ) ) ) {
			return null;
		}

		return new \WP_Error(
			'steadhand_refused_live_children',
			__( 'This page has child pages that are published, scheduled or private, or that WordPress may publish with a Customizer change. Changing its slug, trashing or restoring it would change their addresses. That needs the publish permission. Nothing was changed.', 'steadhand' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The refusal the trash gives for the trash rules (TrashRules::blocker()): unreadable stored rows, a protected page or a sticky post,
	 * or null when none applies. The permission layer asks this first for a draft-like post that would need steadhand_publish, so that
	 * the writer's own answer for these keeps its code and text, as it did before the visibility rule. Nothing is read beyond blocker().
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Error|null
	 */
	public static function options_refusal( int $post_id ): ?\WP_Error {
		$reason = TrashRules::blocker( $post_id );

		return null === $reason ? null : self::refusal_for( $reason );
	}

	/**
	 * The refusal for a protected page, or null when the post is not one, by the permission layer's cached read
	 * (TrashRules::protected_page()). The writer's check (blocker()) is the one that also reads the stored row and refuses when it
	 * cannot be read.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Error|null
	 */
	public static function protected_page_refusal( int $post_id ): ?\WP_Error {
		return null === TrashRules::protected_page( $post_id ) ? null : self::protected_page_error();
	}

	/**
	 * The refusal for a protected page, with its text.
	 *
	 * @return \WP_Error
	 */
	private static function protected_page_error(): \WP_Error {
		return new \WP_Error(
			'steadhand_refused_protected_page',
			__( 'This page is the site\'s front page, posts page or privacy policy page, and Steadhand does not trash it. Nothing was changed.', 'steadhand' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Reads the post uncached, with the refusals every write makes: missing, trashed or of a type that is not allowed. Then the
	 * caller's check runs on that read.
	 *
	 * The check is made on the row as it is now, not on the post the caller read earlier, and the values save() puts back come from
	 * the same read. When the check returns false, the write is refused with the same generic steadhand_forbidden that any post the
	 * caller may not access gets, and nothing is written. The window that remains is between this read and the database write
	 * itself, which only a database lock could close.
	 *
	 * @param int      $post_id       Post ID.
	 * @param callable $still_allowed Receives the post as read here. Returns true when the caller may still write it.
	 * @return \WP_Post|\WP_Error
	 */
	private static function fresh_post( int $post_id, callable $still_allowed ): \WP_Post|\WP_Error {
		// Read again, uncached: the post may have been trashed or changed since the caller looked at it, and the values read
		// here are the ones put back by save().
		$post = FreshPost::read( $post_id );
		if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status || ! PostTypes::is_allowed( $post->post_type ) ) {
			return self::not_found();
		}

		if ( ! $still_allowed( $post ) ) {
			return self::not_found();
		}

		return $post;
	}

	/**
	 * Saves the fields with the four KSES filters in place for the whole save, and puts back the values in $keep after the save
	 * filters have run. Shared by update() and splice().
	 *
	 * A value in $keep is put back only in its field of the save's data, and only once: a nested update of this post, from a
	 * save_post listener, is filtered as usual and does not get the values again. The filter is removed in finally.
	 *
	 * @param \WP_Post              $post   The post as read for this write.
	 * @param array<string, string> $fields Fields to set.
	 * @param array<string, string> $keep   Values to put back, by field.
	 * @param bool|null             $locked Whether the post is locked, when the caller has decided it, or null to decide it here.
	 * @return int|\WP_Error
	 */
	private static function save( \WP_Post $post, array $fields, array $keep, ?bool $locked = null ): int|\WP_Error {
		$locked   ??= self::locked( $post, true );
		$data       = self::dated( $fields );
		$data['ID'] = $post->ID;

		unset( $keep['post_name'] );

		// Core gives a draft that has no date the time it is published. edit_date makes core use the date it is given, so it
		// is set only when the caller sends one. Otherwise a draft published later keeps no old date.
		if ( array_key_exists( 'post_date_gmt', $fields ) ) {
			$data['edit_date'] = true;
		}

		$target_id = (int) $post->ID;
		$post_type = (string) $post->post_type;

		// A save that sets a slug on a live status, or takes the post live, is checked before the write (verified_live_slug()). A
		// locked post keeps its stored slug, so it is not checked here.
		$status = array_key_exists( 'post_status', $fields ) ? (string) $fields['post_status'] : (string) $post->post_status;
		$live   = ! $locked && self::slug_is_live( $status ) && ( array_key_exists( 'post_name', $fields ) || ! self::slug_is_live( (string) $post->post_status ) );

		// A locked post keeps its stored slug in every pass of this write, nested ones included, whatever core or a plugin derives for
		// it: the pin is the last word on post_name, so a child's address is kept. A pending or draft post that the call does not take
		// live, and whose save sends no slug, keeps its stored slug too (SPEC §5: a call changes only the fields it sends; core blanks
		// a pending post's slug for a caller who may not publish). That second pin is applied once, on this call's own pass, so a save
		// a listener makes inside the write (for example a publish) gets WordPress's own slug.
		$locked_pin = $locked ? (string) $post->post_name : null;
		$draft_pin  = ( ! $live && ! array_key_exists( 'post_name', $fields ) && self::draft_like( (string) $post->post_status ) && self::draft_like( $status ) )
			? (string) $post->post_name
			: null;

		$verified = null;
		if ( $live ) {
			$verified = self::verified_live_slug(
				self::candidate_slug(
					array_key_exists( 'post_name', $fields ) ? (string) $fields['post_name'] : (string) $post->post_name,
					(string) ( $fields['post_title'] ?? $post->post_title )
				),
				$target_id,
				$status,
				$post_type,
				(int) $post->post_parent
			);
			if ( null === $verified ) {
				return self::unchecked_slug_refusal();
			}
		}

		$armed   = true;
		$restore = static function ( array $data, array $postarr, array $unsanitized_postarr, bool $update ) use ( &$armed, $target_id, $post_type, $keep, $locked_pin, $draft_pin ): array {
			unset( $unsanitized_postarr );

			if ( ! $update || (int) ( $postarr['ID'] ?? 0 ) !== $target_id || ( $data['post_type'] ?? null ) !== $post_type ) {
				return $data;
			}

			// Every pass for this post, nested ones included: core's blanking of a pending slug runs before this filter, so this is the last word.
			if ( null !== $locked_pin && array_key_exists( 'post_name', $data ) ) {
				$data['post_name'] = wp_slash( $locked_pin );
			}

			if ( ! $armed ) {
				return $data;
			}

			// This call's own pass only: a nested save of a draft-like post is not pinned, so WordPress's slug for it stands. Only a slug
			// that core blanked is restored: a slug that another filter set during a title-only save is kept.
			if ( null !== $draft_pin && '' !== $draft_pin && array_key_exists( 'post_name', $data ) && '' === $data['post_name'] ) {
				$data['post_name'] = wp_slash( $draft_pin );
			}

			// Once only: a nested update of this post, from a save_post listener, must not get the other values again.
			$armed = false;
			foreach ( $keep as $field => $value ) {
				if ( array_key_exists( $field, $data ) ) {
					// $data is slashed here, as core passes it. Core unslashes it after this filter, so the stored bytes come back.
					$data[ $field ] = wp_slash( $value );
				}
			}

			// This is the last value core will store for the row, from this write. Recorded once, like the kept values above, so a
			// nested update by another plugin does not replace it: the row then differs from the record, and the call is not undoable.
			self::$written[ $target_id ] = self::stored_text( $data );

			return $data;
		};

		$token                   = bin2hex( random_bytes( 16 ) );
		$args                    = wp_slash( $data );
		$args[ self::GUARD_KEY ] = $token;

		add_filter( 'wp_insert_post_data', $restore, PHP_INT_MAX, 4 );
		try {
			$saved = self::with_filters_added(
				self::bracket_filters(),
				static fn(): int|\WP_Error => self::with_revision_mirror(
					$target_id,
					static fn(): int|\WP_Error => self::with_slug_guard(
						$target_id,
						$post_type,
						$token,
						( array_key_exists( 'post_name', $fields ) && ! $locked ) || $live,
						static fn(): int|\WP_Error => wp_update_post( $args, true ),
						$verified,
						array_key_exists( 'post_name', $fields ) && ! $locked,
						null,
						! $locked
					)
				)
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $restore, PHP_INT_MAX );
		}

		$fault = self::take_slug_fault( $target_id, $token );
		if ( null !== $fault && is_int( $saved ) ) {
			return self::slug_fault_error( $target_id, $fault );
		}

		// The row must still hold the stored slug. Read again, uncached, after the save.
		if ( $locked && is_int( $saved ) ) {
			$after = self::read_row( $target_id );
			if ( null === $after || (string) $after->post_name !== (string) $post->post_name ) {
				return new \WP_Error(
					'steadhand_update_partial',
					__( 'WordPress changed the slug of a page that has child pages that are published, scheduled or private, or that WordPress may publish with a Customizer change, during the save, so the change was at least partly applied. Check the page before you continue.', 'steadhand' ),
					array( 'status' => 500 )
				);
			}
		}

		return $saved;
	}

	/**
	 * The content as WordPress would store it, with the save filters applied and nothing written. Used to check whether a save
	 * would change the content, before the save.
	 *
	 * The filters are the ones update() runs: the four KSES filters, with every other filter the save runs on post_content
	 * (sanitize_post_field() in the 'db' context: pre_post_content and content_save_pre, which carry the custom CSS strip,
	 * invalid entity conversion, tag balancing when enabled, and any plugin filter). The emoji step is the one wp_insert_post()
	 * runs after sanitize_post() when the content column is utf8 or utf8mb3. The result is unslashed, as wp_insert_post() unslashes
	 * before the row is written.
	 *
	 * Must be called during a write call (Pipeline::is_write_call()), because the filters it runs are the ones a write runs.
	 *
	 * @param int    $post_id Post ID. Passed to the filters, as the save passes it.
	 * @param string $content Content, unslashed.
	 * @return string The content as the save would store it.
	 * @throws \LogicException When called outside a write.
	 */
	public static function filtered_content( int $post_id, string $content ): string {
		self::assert_write_call();

		return (string) self::with_filters_added(
			self::bracket_filters(),
			static function () use ( $post_id, $content ): string {
				global $wpdb;

				$value = sanitize_post_field( 'post_content', wp_slash( $content ), $post_id, 'db' );
				$value = (string) $value;

				$charset = $wpdb->get_col_charset( $wpdb->posts, 'post_content' );
				if ( 'utf8' === $charset || 'utf8mb3' === $charset ) {
					$value = wp_encode_emoji( $value );
				}

				return wp_unslash( $value );
			}
		);
	}

	/**
	 * What WordPress stores for one post text field as the save filters leave it: sanitize_post_field() in the 'db' context, which
	 * runs the same title, excerpt and content filters a save runs, inside the same bracket as filtered_content(). Used to check
	 * what a title or an excerpt would become before it is written.
	 *
	 * @param int    $post_id Post ID the filters are run for. Passed to the filters, as the save passes it.
	 * @param string $field   The post field name: post_title, post_excerpt or post_content.
	 * @param string $value   The text as sent, unslashed.
	 * @return string The text as the save would store it.
	 * @throws \LogicException When called outside a write call.
	 */
	public static function filtered_field( int $post_id, string $field, string $value ): string {
		self::assert_write_call();

		return (string) self::with_filters_added(
			self::bracket_filters(),
			static function () use ( $post_id, $field, $value ): string {
				return wp_unslash( (string) sanitize_post_field( $field, wp_slash( $value ), $post_id, 'db' ) );
			}
		);
	}

	/**
	 * The post content the segments describe, with the sent runs filtered. See assemble_report().
	 *
	 * @param int                                                                       $post_id  Post ID.
	 * @param string                                                                    $stored   The stored content the segments refer to.
	 * @param array<int, array{type: string, start?: int, length?: int, text?: string}> $segments Segments, in document order.
	 * @return string
	 * @throws \LogicException           When called outside a write call.
	 * @throws \InvalidArgumentException When a segment is not well formed, or does not fit the stored content.
	 */
	public static function assemble( int $post_id, string $stored, array $segments ): string|\WP_Error {
		$report = self::assemble_report( $post_id, $stored, $segments );

		return is_wp_error( $report ) ? $report : $report['content'];
	}

	/**
	 * Builds the content the segments describe, and whether the save filters changed any sent run.
	 *
	 * A kept segment is the bytes of $stored in its range, verbatim: it is never filtered. Adjacent sent segments are one run,
	 * and each run is filtered once as a whole (filtered_content()). The segments are checked strictly first (see runs()), and
	 * anything that cannot be written safely is refused, with nothing written:
	 *
	 * 1. Stored HTML left open before a sent run (an unterminated script, comment, attribute or tag, as WP_HTML_Tag_Processor reads
	 *    it) refuses the call, because the sent markup would be read inside it.
	 * 2. A sent run that is not complete blocks after the filter refuses the call (steadhand_refused_unsupported_markup).
	 * 3. The structure of the content is checked against the stored content: every stored block that the segments keep is still
	 *    there, with its name at its new offset (see BlockEditor::preserved()).
	 *
	 * Callers are write calls, and it is called while the guardrails preview a write as well as while it is written, so it is
	 * guarded by Pipeline::is_write_call(), not is_writing().
	 *
	 * @param int                                                                       $post_id  Post ID. Passed to the filters.
	 * @param string                                                                    $stored   The stored content the segments refer to.
	 * @param array<int, array{type: string, start?: int, length?: int, text?: string}> $segments Segments, in document order.
	 * @return array{content: string, altered: bool}|\WP_Error The content, and whether a filter changed any sent run; or a refusal.
	 * @throws \LogicException           When called outside a write call.
	 * @throws \InvalidArgumentException When a segment is not well formed, or does not fit the stored content.
	 */
	public static function assemble_report( int $post_id, string $stored, array $segments ): array|\WP_Error {
		self::assert_write_call();

		$runs = self::runs( $stored, $segments );
		if ( null === BlockEditor::spans( $stored ) ) {
			return self::unsupported( __( 'Steadhand cannot read the block structure of this post the way WordPress does, so it cannot edit single blocks in it. Nothing was changed. Use steadhand/update-post with the complete new content instead.', 'steadhand' ) );
		}

		$content    = '';
		$altered    = false;
		$kept       = array();
		$sent       = array();
		$stored_end = 0;
		foreach ( $runs as $run ) {
			if ( 'kept' === $run['type'] ) {
				// A kept range that does not start where the previous kept range ended follows a removed or replaced span, or a sent
				// run. The bytes on either side were not adjacent in the stored content. Two things must hold: the assembled content
				// before the join leaves no HTML open, and so does the stored content before the range, because the removed span may
				// have been what kept the range inert (a textarea, say, that the following script was inside).
				if ( $run['start'] !== $stored_end && ( self::leaves_html_open( $content ) || self::leaves_html_open( substr( $stored, 0, $run['start'] ) ) ) ) {
					return self::unsupported( __( 'The stored content leaves HTML open where the edit removes the content between two of its parts, for example a script, a comment or an attribute that is not closed. Steadhand cannot tell how the content after the removal would be read. Nothing was changed. A person must fix the post in the block editor.', 'steadhand' ) );
				}

				$kept[]     = array(
					'start'       => $run['start'],
					'end'         => $run['start'] + $run['length'],
					'final_start' => strlen( $content ),
				);
				$content   .= substr( $stored, $run['start'], $run['length'] );
				$stored_end = $run['start'] + $run['length'];
				continue;
			}

			if ( '' === $run['text'] ) {
				continue;
			}

			if ( self::leaves_html_open( $content ) ) {
				return self::unsupported( __( 'The stored content leaves HTML open before the place where the markup you sent would go, for example a script, a comment or an attribute that is not closed. Steadhand cannot tell where the sent markup would land. Nothing was changed. A person must fix the post in the block editor.', 'steadhand' ) );
			}

			$filtered = self::filtered_content( $post_id, $run['text'] );
			if ( $filtered !== $run['text'] ) {
				$altered = true;
			}

			if ( null === BlockEditor::spans( $filtered ) ) {
				return self::unsupported( __( 'The markup you sent does not stay complete blocks once WordPress has filtered it, so nothing was changed. Send each block with its closing comment, and do not close a block you did not open.', 'steadhand' ) );
			}

			if ( ! BlockEditor::has_comment_check( $filtered ) ) {
				return self::unsupported( __( 'The markup you sent contains an HTML comment that is not a block comment, so nothing was changed. Send complete blocks only; use the core/more or core/nextpage block for a break.', 'steadhand' ) );
			}

			$sent[]   = array(
				'at'   => strlen( $content ),
				'text' => $filtered,
			);
			$content .= $filtered;
		}

		// A sent run that leaves HTML open would change how the stored bytes after it are read, so that is refused too.
		foreach ( $sent as $run ) {
			$end = $run['at'] + strlen( $run['text'] );
			if ( $end < strlen( $content ) && self::leaves_html_open( substr( $content, 0, $end ) ) ) {
				return self::unsupported( __( 'The markup you sent leaves HTML open, for example an unclosed script or textarea, so the stored content after it would be read differently. Nothing was changed. Send markup that closes what it opens.', 'steadhand' ) );
			}
		}

		// WordPress removes core/more delimiters from the content it shows, with a pattern that can run past a void delimiter. This
		// checks the whole final content: every match must be one whole delimiter, or an untouched match of the stored content.
		if ( false !== BlockEditor::display_split_problem( $content, $stored, $kept ) ) {
			return self::unsupported( __( 'This edit would make WordPress drop part of the content when it shows the post, so nothing was changed. If you sent a core/more block, send it with its opening and closing comments, not as a self-closing block.', 'steadhand' ) );
		}

		if ( ! BlockEditor::aligned( $stored, $kept, $sent, $content ) ) {
			return self::unsupported( __( 'The markup you sent, together with the stored content around it, would form a block that neither is on its own, so nothing was changed. Send complete blocks only, and do not send HTML comments that are not block comments.', 'steadhand' ) );
		}

		if ( ! BlockEditor::preserved( $stored, $kept, $content ) ) {
			return self::unsupported( __( 'The edit would change blocks it does not name, so nothing was changed. Use steadhand/update-post with the complete new content instead.', 'steadhand' ) );
		}

		return array(
			'content' => $content,
			'altered' => $altered,
		);
	}

	/**
	 * Whether the HTML before a point is left open, as WP_HTML_Tag_Processor reads it: an unterminated script, style, textarea,
	 * title, xmp or iframe, an unterminated comment, or an unterminated tag or attribute value. Fails closed when the processor
	 * or its paused_at_incomplete_token() method is missing (it is in WordPress 6.5 and later, so in every supported version).
	 *
	 * @param string $html HTML before the point.
	 */
	private static function leaves_html_open( string $html ): bool {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) || ! method_exists( 'WP_HTML_Tag_Processor', 'paused_at_incomplete_token' ) ) {
			return true;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$tokens    = 0;
		while ( $processor->next_token() ) {
			++$tokens; // Read every token: the state after the last one is what matters.
		}

		return $processor->paused_at_incomplete_token();
	}

	/**
	 * A refusal for markup that cannot be written as it was sent.
	 *
	 * @param string $message Message for the caller.
	 * @return \WP_Error
	 */
	private static function unsupported( string $message ): \WP_Error {
		return new \WP_Error( 'steadhand_refused_unsupported_markup', $message, array( 'status' => 409 ) );
	}

	/**
	 * Checks the segments and merges adjacent sent segments into runs.
	 *
	 * @param string                                                                    $stored   Stored content.
	 * @param array<int, array{type: string, start?: int, length?: int, text?: string}> $segments Segments.
	 * @return array<int, array{type: string, start?: int, length?: int, text?: string}>
	 * @throws \InvalidArgumentException When a segment is not well formed, or does not fit the stored content.
	 */
	private static function runs( string $stored, array $segments ): array {
		$runs   = array();
		$cursor = 0;

		foreach ( $segments as $segment ) {
			if ( ! is_array( $segment ) ) {
				throw new \InvalidArgumentException( 'Every segment must be an array.' );
			}

			if ( 'kept' === ( $segment['type'] ?? null ) ) {
				self::assert_keys( $segment, array( 'type', 'start', 'length' ) );
				$start  = $segment['start'];
				$length = $segment['length'];
				if ( ! is_int( $start ) || ! is_int( $length ) || $start < 0 || $length < 0 ) {
					throw new \InvalidArgumentException( 'A kept segment needs a start and a length that are integers, not negative.' );
				}
				if ( $start < $cursor || $start + $length > strlen( $stored ) ) {
					throw new \InvalidArgumentException( 'Kept segments must be ascending, must not overlap, and must lie inside the stored content.' );
				}

				$cursor = $start + $length;
				$runs[] = array(
					'type'   => 'kept',
					'start'  => $start,
					'length' => $length,
				);
				continue;
			}

			if ( 'sent' === ( $segment['type'] ?? null ) ) {
				self::assert_keys( $segment, array( 'type', 'text' ) );
				if ( ! is_string( $segment['text'] ) ) {
					throw new \InvalidArgumentException( 'A sent segment needs text that is a string.' );
				}

				$last = count( $runs ) > 0 ? $runs[ count( $runs ) - 1 ] : null;
				if ( null !== $last && 'sent' === $last['type'] ) {
					$runs[ count( $runs ) - 1 ]['text'] .= $segment['text'];
				} else {
					$runs[] = array(
						'type' => 'sent',
						'text' => $segment['text'],
					);
				}
				continue;
			}

			throw new \InvalidArgumentException( 'A segment must be of type kept or sent.' );
		}

		return $runs;
	}

	/**
	 * Refuses a segment with a key it should not have, or without one it needs.
	 *
	 * @param array<string, mixed> $segment Segment.
	 * @param string[]             $keys    The keys it must have, and no others.
	 * @throws \InvalidArgumentException When the keys differ.
	 */
	private static function assert_keys( array $segment, array $keys ): void {
		$have = array_keys( $segment );
		sort( $have );
		sort( $keys );
		if ( $have !== $keys ) {
			throw new \InvalidArgumentException( 'A segment has keys other than the ones its type takes.' );
		}
	}

	/**
	 * Reads the post uncached, whatever its status. Used by the trash and restore writes, which must see a trashed row.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Post|null
	 */
	private static function read_row( int $post_id ): ?\WP_Post {
		return FreshPost::read( $post_id );
	}

	/**
	 * Stores the four marker keys for a post that was just trashed, and reads them back uncached. Returns false when any of them
	 * does not hold the value it was given, or when the post's modified time has moved since it was read.
	 *
	 * Each key covers a route the others do not:
	 * - TRASHED_BY_META: the agent that trashed the post.
	 * - TRASH_TIME_META: the trash time WordPress stored, so an administrator's later trash is not this agent's.
	 * - TRASH_MODIFIED_META: the post's post_modified_gmt, read again after the trash. Any later save changes it, so a status update
	 *   that moves the post out of the trash and a direct update back into it are refused even when no listener ran (Steadhand
	 *   deactivated) and WordPress's trash time is unchanged. Writing meta does not change post_modified_gmt, and the read below
	 *   checks that. Two saves in the same second leave it unchanged, a limit the SPEC states.
	 * - TRASH_POST_META: the post's own ID, so a copy of the post with all its meta, which has a new ID, is refused.
	 *
	 * @param int    $post_id  The post ID.
	 * @param int    $user_id  The user who trashed the post.
	 * @param string $time     The trash time WordPress stored (TRASH_CORE_TIME_META).
	 * @param string $modified The post's post_modified_gmt, read after the trash.
	 * @return bool
	 */
	private static function store_markers( int $post_id, int $user_id, string $time, string $modified ): bool {
		update_post_meta( $post_id, self::TRASHED_BY_META, (string) $user_id );
		update_post_meta( $post_id, self::TRASH_TIME_META, $time );
		update_post_meta( $post_id, self::TRASH_MODIFIED_META, $modified );
		update_post_meta( $post_id, self::TRASH_POST_META, (string) $post_id );

		wp_cache_delete( $post_id, 'post_meta' );

		return (int) get_post_meta( $post_id, self::TRASHED_BY_META, true ) === $user_id
			&& (string) get_post_meta( $post_id, self::TRASH_TIME_META, true ) === $time
			&& (string) get_post_meta( $post_id, self::TRASH_MODIFIED_META, true ) === $modified
			&& (string) get_post_meta( $post_id, self::TRASH_POST_META, true ) === (string) $post_id
			&& TrashRules::current_modified_gmt( $post_id ) === $modified;
	}

	/**
	 * Deletes every marker key in TrashRules::MARKER_KEYS from a post.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function forget_markers( int $post_id ): void {
		foreach ( TrashRules::MARKER_KEYS as $key ) {
			delete_post_meta( $post_id, $key );
		}
	}

	/**
	 * Restores a trashed post to $status through wp_untrash_post(). Two layers keep the post from going live on the way (SPEC section 5):
	 * - wp_untrash_post_status, which replaces WordPress's restored status for this one post;
	 * - wp_insert_post_data at PHP_INT_MAX (hold_status()), which sets the save's status to $status for this one post only when the save
	 *   asks for a live status and $status is not live. It runs on the save itself, so a plugin's filter cannot make the post live
	 *   before the demotion in untrash().
	 * Both are removed in finally, and both apply only while wp_untrash_post() runs.
	 *
	 * The status the post has afterwards is returned as it is, so a caller can see when a filter that bypasses the second layer made
	 * it live. A save that only the second layer can stop (a plugin that writes the row some other way) is the backstop in untrash().
	 *
	 * @param int         $post_id  Post ID.
	 * @param string      $status   The status to restore the post to.
	 * @param string|null $verified The slug a live status stores, as verified_live_slug() gave it, or null for a status that is not live.
	 * @return string|null The status the post has afterwards, or null when the post no longer exists.
	 */
	private static function untrash_as( int $post_id, string $status, ?string $verified ): ?string {
		$before = self::read_row( $post_id );
		if ( null === $before ) {
			return null;
		}

		$only = static function ( mixed $new_status, mixed $id, mixed $previous ) use ( $post_id, $status ): mixed {
			unset( $previous );

			return (int) $id === $post_id ? $status : $new_status;
		};

		add_filter( 'wp_untrash_post_status', $only, PHP_INT_MAX, 3 );
		try {
			self::hold_status(
				$post_id,
				$status,
				static fn(): mixed => self::keep_text_for(
					$before,
					static fn(): mixed => self::with_slug_guard(
						$post_id,
						(string) $before->post_type,
						null,
						true,
						static fn(): mixed => wp_untrash_post( $post_id ),
						$verified,
						true,
						self::TRASH_MARKER
					)
				)
			);
		} finally {
			remove_filter( 'wp_untrash_post_status', $only, PHP_INT_MAX );
		}

		$after = self::read_row( $post_id );

		return null === $after ? null : (string) $after->post_status;
	}

	/**
	 * Runs a core call that saves the post again (wp_trash_post() and wp_untrash_post() both do), with the four KSES filters in place and
	 * the stored title, content, excerpt and filtered content put back after the save filters have run. This is what update() does
	 * for a post it changes, so the status change does not alter the text. Only the first save of this post in the call is changed,
	 * as in save(). The filter is removed in finally.
	 *
	 * Public for MenuWriter, which saves classic menu items the same way. The default keeps all four fields, as the trash does; a caller
	 * that changes the title passes the fields it keeps.
	 *
	 * @param \WP_Post $post   The post as stored, read raw.
	 * @param callable $step   The core call.
	 * @param string[] $fields The post fields to put back after the save filters. Any of the four text fields, and no other.
	 * @return mixed What the call returned.
	 */
	public static function keep_text_for( \WP_Post $post, callable $step, array $fields = array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' ) ): mixed {
		$target_id = (int) $post->ID;
		$stored    = array(
			'post_title'            => (string) $post->post_title,
			'post_content'          => (string) $post->post_content,
			'post_excerpt'          => (string) $post->post_excerpt,
			'post_content_filtered' => (string) $post->post_content_filtered,
		);
		$keep      = array_intersect_key( $stored, array_flip( $fields ) );

		$armed   = true;
		$restore = static function ( array $data, array $postarr, array $unsanitized_postarr, bool $update ) use ( &$armed, $target_id, $keep ): array {
			unset( $unsanitized_postarr );

			if ( ! $armed || ! $update || (int) ( $postarr['ID'] ?? 0 ) !== $target_id ) {
				return $data;
			}

			// Once only, as save() does. $data is slashed here, as core passes it.
			$armed = false;
			foreach ( $keep as $field => $value ) {
				if ( array_key_exists( $field, $data ) ) {
					$data[ $field ] = wp_slash( $value );
				}
			}

			return $data;
		};

		add_filter( 'wp_insert_post_data', $restore, PHP_INT_MAX, 4 );
		try {
			return self::with_filters_added(
				self::bracket_filters(),
				$step
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $restore, PHP_INT_MAX );
		}
	}

	/**
	 * The refusal for a post that is missing, trashed, of a type that is not allowed, or not trashed by this agent: the one generic text.
	 *
	 * @return \WP_Error
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'steadhand_forbidden', __( 'Not found, or this agent may not access it.', 'steadhand' ), array( 'status' => 403 ) );
	}

	/**
	 * Refuses a call made outside a write call. Unlike assert_writing(), this is true while the guardrails run, which is when
	 * the content is previewed.
	 *
	 * @throws \LogicException When Pipeline::is_write_call() is false.
	 */
	private static function assert_write_call(): void {
		if ( ! Pipeline::is_write_call() ) {
			throw new \LogicException( 'This helper may only be called during a write call.' );
		}
	}

	/**
	 * Whether a stored post's title, content or excerpt differs from what was submitted. Compares only the fields that
	 * were submitted, byte for byte, against the stored row (FreshPost::confirmed_post()). A missing post, or one whose row
	 * cannot be confirmed, counts as different.
	 *
	 * @param int                   $post_id Post ID.
	 * @param array<string, string> $fields  Fields that were submitted, unslashed.
	 * @return bool
	 */
	public static function stored_differs( int $post_id, array $fields ): bool {
		$post = FreshPost::confirmed_post( $post_id, true );
		if ( ! $post instanceof \WP_Post ) {
			return true;
		}

		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			if ( array_key_exists( $field, $fields ) && (string) $fields[ $field ] !== (string) $post->$field ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Runs a save with the slug guard in place for the post being saved. The guard is installed for every save, not only for one that
	 * sets its slug, so that a save another plugin raises to a live status is checked (raised_slug_data()). Inside the save, core's
	 * uniqueness answers are recorded for this post (see live_answer_recorder()), and the guard (unique_slug_guard()) acts on the answers
	 * that belong to this save before the post is stored. A save opens a frame on wp_insert_post_parent (save_frame_recorder()), so a
	 * nested save's answers are closed with that save and are never taken as this one's. Everything is removed in finally.
	 *
	 * The answers are checked only for a checked save: one that sets its slug or takes the post to a live status. A save that is not
	 * checked runs with the recorders and the frame only, so it makes no database read for them, and a slug the call did not send is
	 * never changed by the checked path (SPEC section 5). The raise check runs for any save that WordPress made at a draft-like status and
	 * that ends in a live status (see unique_slug_guard()), whether or not it has an answer.
	 *
	 * @param int         $target_id The post being saved, or 0 for an insert.
	 * @param string      $post_type The post's type.
	 * @param string|null $token     The token the save passes to WordPress under GUARD_KEY, or null to match the target by ID.
	 * @param bool        $applies   Whether the save is checked: it sets the post's slug, or takes the post to a live status.
	 * @param callable    $step      The save.
	 * @param string|null $verified  The slug verified_live_slug() gave this save, when it is a live save; null otherwise.
	 * @param bool        $draft     Whether the draft rule applies when the save ends in a draft-like status: the same condition as on
	 *                               a site without the live check (the call sends a slug). A save that only observes a live status
	 *                               does not apply it, so a status another plugin lowers to draft is stored as that plugin set it.
	 * @param string|null $marker    The bare trash marker ("__trashed") a restore's save holds when the post had no slug, or null. It is
	 *                               not an address, so the guard never keeps it as the post's slug or as a draft's.
	 * @param bool        $raise     Whether a save that WordPress made at a draft-like status, and that another plugin raised to a live
	 *                               status, is checked (raised_slug_data()). False for a locked post, whose slug is pinned (save()).
	 * @return mixed What the save returned.
	 */
	private static function with_slug_guard( int $target_id, string $post_type, ?string $token, bool $applies, callable $step, ?string $verified = null, bool $draft = false, ?string $marker = null, bool $raise = true ): mixed {
		// The guard is installed for every save, so a save that another plugin raises to a live status is seen whatever it asked for.
		// Only the recorders and the frame are added for a save that is not checked; they run no query. $applies says whether the answers
		// are checked (checked_slug_data()) and the draft rule applies, as before this guard was installed for every save.
		$seen = array(
			'events' => array(),
			'frames' => array(),
			'paused' => false,
			'pre'    => null,
			'post'   => null,
			'frame'  => null,
		);

		$seen['pre']   = self::live_override_recorder( $target_id, $seen );
		$seen['post']  = self::live_answer_recorder( $target_id, $seen );
		$seen['frame'] = self::save_frame_recorder( $seen );
		$guard         = self::unique_slug_guard( $target_id, $post_type, $token, $verified, $draft, $marker, $seen, $applies, $raise );

		add_filter( 'pre_wp_unique_post_slug', $seen['pre'], PHP_INT_MAX, 6 );
		add_filter( 'wp_unique_post_slug', $seen['post'], PHP_INT_MIN, 6 );
		add_filter( 'wp_insert_post_parent', $seen['frame'], PHP_INT_MIN, 4 );
		add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 3 );
		try {
			return $step();
		} finally {
			remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
			remove_filter( 'wp_insert_post_parent', $seen['frame'], PHP_INT_MIN );
			remove_filter( 'wp_unique_post_slug', $seen['post'], PHP_INT_MIN );
			remove_filter( 'pre_wp_unique_post_slug', $seen['pre'], PHP_INT_MAX );
		}
	}

	/**
	 * Opens a frame for each save that WordPress runs while the guard is in place, at the point where wp_insert_post() reaches its slug
	 * step: wp_insert_post_parent runs once per save, unconditionally, before core's own uniqueness call and before wp_insert_post_data.
	 * A frame records the save's post ID and token and the number of events recorded so far, so that the events the save records come
	 * after its frame. The frame is closed by the guard call of the same save (take_save_events()). The filter does not change the value.
	 *
	 * @param array $seen The state shared with the guard, by reference.
	 * @return \Closure
	 */
	private static function save_frame_recorder( array &$seen ): \Closure {
		return static function ( mixed $post_parent, mixed $post_id = null, mixed $new_postarr = null, mixed $postarr = null ) use ( &$seen ): mixed {
			unset( $post_id, $new_postarr );

			if ( is_array( $postarr ) ) {
				$seen['frames'][] = array(
					'id'    => (int) ( $postarr['ID'] ?? 0 ),
					'token' => is_string( $postarr[ self::GUARD_KEY ] ?? null ) ? $postarr[ self::GUARD_KEY ] : null,
					'start' => count( $seen['events'] ),
				);
			}

			return $post_parent;
		};
	}

	/**
	 * Closes the frame of the save whose guard call this is, and takes the events that save recorded, leaving the earlier ones in place.
	 *
	 * The frame is the most recent one with the same ID and token. Saves nest strictly, and a nested save's guard call runs before the
	 * save that contains it (its wp_insert_post_data filters run inside the outer save's), so the most recent open frame is this call's.
	 * Frames above it are saves that never reached the guard (a stale frame), and their events are taken with it; they are never
	 * verified for another save as their own.
	 *
	 * The events returned are every answer still pending, not only those recorded after the frame's start. A restore carries no token,
	 * so a stale frame of a nested save of the same post (one that threw between the parent filter and the data filter) can match the
	 * outer save, and the outer save's own answer is then before that frame's start. Returning every pending answer verifies it. The
	 * answers before the frame's start stay in place for the outer save's guard call, so the events are not lost to it. The nested
	 * save's own answers, recorded after its frame, are removed from the pending list here, as before, so the outer guard never sees them.
	 *
	 * @param array $seen  The state shared with the guard, by reference.
	 * @param int   $id    The save's post ID, or 0 for an insert.
	 * @param mixed $token The save's token, or null.
	 * @return array|null The pending events, or null when no frame matches (the events are then left in place).
	 */
	private static function take_save_events( array &$seen, int $id, mixed $token ): ?array {
		for ( $index = count( $seen['frames'] ) - 1; $index >= 0; --$index ) {
			$frame = $seen['frames'][ $index ];
			if ( $frame['id'] !== $id || $frame['token'] !== $token ) {
				continue;
			}

			$events         = $seen['events'];
			$seen['events'] = array_slice( $seen['events'], 0, $frame['start'] );
			$seen['frames'] = array_slice( $seen['frames'], 0, $index );

			return $events;
		}

		return null;
	}

	/**
	 * Records an override core returned from pre_wp_unique_post_slug for a live call on this post. Core returns an override without
	 * reading, so such a call has nothing to verify. The recorder only counts; it never changes the value. Calls made while the guard
	 * is paused (its own checks) are not recorded.
	 *
	 * @param int   $target_id The post's ID, or 0 for an insert.
	 * @param array $seen      The state shared with the guard, by reference.
	 * @return \Closure
	 */
	private static function live_override_recorder( int $target_id, array &$seen ): \Closure {
		return static function ( mixed $value, mixed $asked = null, mixed $id = null, mixed $post_status = null ) use ( $target_id, &$seen ): mixed {
			unset( $asked );

			if ( null !== $value && ! $seen['paused'] && (int) $id === $target_id && is_string( $post_status ) && self::slug_is_live( $post_status ) ) {
				$seen['events'][] = array( 'override' => true );
			}

			return $value;
		};
	}

	/**
	 * Records core's answer for a live call on this post: the slug core computed from its own reads, before any other callback on
	 * wp_unique_post_slug at a later priority changes it, with the type and the parent core checked. A call for another post, a draft
	 * status, or made while the guard is paused is not recorded. The recorder never changes the value.
	 *
	 * @param int   $target_id The post's ID, or 0 for an insert.
	 * @param array $seen      The state shared with the guard, by reference.
	 * @return \Closure
	 */
	private static function live_answer_recorder( int $target_id, array &$seen ): \Closure {
		return static function ( mixed $value, mixed $id = null, mixed $post_status = null, mixed $post_type = null, mixed $parent_id = null ) use ( $target_id, &$seen ): mixed {
			if ( ! $seen['paused'] && (int) $id === $target_id && is_string( $post_status ) && self::slug_is_live( $post_status ) && is_string( $post_type ) ) {
				$seen['events'][] = array(
					'override' => false,
					'answer'   => array(
						'slug'        => (string) $value,
						'post_type'   => $post_type,
						'post_parent' => is_post_type_hierarchical( $post_type ) ? (int) $parent_id : null,
					),
				);
			}

			return $value;
		};
	}

	/**
	 * The filter that observes core's slug for a write, and changes it only when core's answer cannot be verified.
	 *
	 * On a healthy site it changes nothing. Core computes the slug during wp_insert_post(), before wp_insert_post_data runs. Each save
	 * opens a frame when it reaches that step (save_frame_recorder()), and the answers recorded after the frame are that save's own
	 * (take_save_events()). The guard takes them at its own call, and verifies every one of them with Steadhand's checked read
	 * (slug_taken()). A write that stores a live status is then stored exactly as core and the other plugins computed it:
	 * - no answer recorded for this save: $data is left alone here. A save that WordPress made at a draft-like status and another plugin
	 *   raised to a live status after core's slug step has no answer, and raised_slug_data() checks its slug;
	 * - every answer verifies, or core returned an override without a read: $data is left alone, whatever its post_name is now, so
	 *   another plugin's slug is stored as it would be on a site without Steadhand.
	 * Only when a recorded answer cannot be verified (the read failed, or an answer is taken) does the guard change the save
	 * (live_slug_fault()). A removed recorder is treated as a failed check only for a checked save (see $intact in
	 * checked_slug_data()). Draft-like statuses keep the draft rule (held_slug()), as before.
	 *
	 * A save nested inside this one (another plugin's insert or update from a callback) has its own frame and its own guard call, which
	 * runs first. That call takes and drops the nested save's answers, so they are never verified as this save's. A nested save of this
	 * same post is verified on its own answers the same way, when it is a matched call. A nested call to wp_unique_post_slug() that is
	 * not a save (no frame) belongs to the save it runs in, and is verified with that save.
	 *
	 * The guard is paused while it runs its own checks, so those calls are not recorded for the next pass.
	 *
	 * @param int         $target_id The post being saved, or 0 for an insert, which has no ID until WordPress inserts it.
	 * @param string      $post_type The post's type.
	 * @param string|null $token     The token the save carries, or null to match the target by ID.
	 * @param string|null $verified  The slug verified_live_slug() gave this save before the write, for a live status; null when not checked.
	 * @param bool        $draft     Whether the draft rule applies to a draft-like status (see with_slug_guard()).
	 * @param string|null $marker    The bare trash marker a restore's save holds, or null (see with_slug_guard()).
	 * @param array       $seen      The state shared with the recorders, by reference.
	 * @param bool        $checked   Whether the save is checked (with_slug_guard()'s $applies); only then are its answers verified.
	 * @param bool        $raise     Whether the raise check runs for this save (raised_slug_data()).
	 * @return \Closure
	 */
	private static function unique_slug_guard( int $target_id, string $post_type, ?string $token, ?string $verified, bool $draft, ?string $marker, array &$seen, bool $checked, bool $raise ): \Closure {
		return static function ( array $data, array $postarr, array $unsanitized_postarr ) use ( $target_id, $post_type, $token, $verified, $draft, $marker, &$seen, $checked, $raise ): array {
			$save_token = is_string( $unsanitized_postarr[ self::GUARD_KEY ] ?? null ) ? $unsanitized_postarr[ self::GUARD_KEY ] : null;
			$save_id    = (int) ( $postarr['ID'] ?? 0 );

			// This save's own events, closed with its frame. Taken before anything else, so a call that is not this save's leaves none behind.
			$own = self::take_save_events( $seen, $save_id, $save_token );

			if ( ( $data['post_type'] ?? null ) !== $post_type ) {
				return $data;
			}

			$matched = null !== $token ? $save_token === $token : $save_id === $target_id;
			if ( ! $matched ) {
				return $data;
			}

			// A matched save with no frame (WordPress did not reach its slug step as expected) takes every event pending for the target.
			if ( null === $own ) {
				$own            = $seen['events'];
				$seen['events'] = array();
			}

			// $data is slashed here, as core passes it. Core unslashes it after this filter.
			$intact = null !== $seen['pre'] && null !== $seen['post'] && null !== $seen['frame']
				&& false !== has_filter( 'pre_wp_unique_post_slug', $seen['pre'] )
				&& false !== has_filter( 'wp_unique_post_slug', $seen['post'] );

			$seen['paused'] = true;
			try {
				if ( $checked ) {
					$data = self::checked_slug_data( $data, $own, $intact, $target_id, $post_type, $token, $verified, $draft, $marker );
				}

				// The raise check is for a save WordPress made at a draft-like status, which core did not check. Its status is the one
				// WordPress's slug step ran with ($postarr, which the filter receives as sanitised input), so it does not depend on the
				// recorders, or on the answers. A fault already recorded for this save is kept as it is.
				$made_draft = in_array( (string) ( $postarr['post_status'] ?? '' ), self::DRAFT_LIKE, true );
				if ( ! $raise || ! $made_draft || isset( self::$slug_faults[ self::slug_fault_key( $target_id, $token ) ] ) ) {
					return $data;
				}

				return self::raised_slug_data( $data, $target_id, $post_type, $verified, $token, $marker );
			} finally {
				$seen['paused'] = false;
			}
		};
	}

	/**
	 * The check of the answers a save's own events recorded, for a save that is checked (the call sends a slug, or takes the post to a
	 * live status): the verification unique_slug_guard() has always made, unchanged. Returns the data to store.
	 *
	 * A save that is not checked (no slug sent, or a locked post, and not a save to a live status: see save()) never reaches this method,
	 * so its answers are not read.
	 *
	 * @param array       $data      The save's data, slashed, as core passes it.
	 * @param array       $own       The events this save recorded (take_save_events()).
	 * @param bool        $intact    Whether the recorders and the frame were still in place at the guard call.
	 * @param int         $target_id The post's ID, or 0 for an insert.
	 * @param string      $post_type The post's type.
	 * @param string|null $token     The save's token, or null.
	 * @param string|null $verified  The slug verified before the write, for a live status, or null.
	 * @param bool        $draft     Whether the draft rule applies to a draft-like status.
	 * @param string|null $marker    The bare trash marker a restore's save holds, or null.
	 * @return array The data to store.
	 */
	private static function checked_slug_data( array $data, array $own, bool $intact, int $target_id, string $post_type, ?string $token, ?string $verified, bool $draft, ?string $marker ): array {
		// $data is slashed here, as core passes it. Core unslashes it after this filter.
		$status      = (string) ( $data['post_status'] ?? '' );
		$slug        = wp_unslash( (string) ( $data['post_name'] ?? '' ) );
		$post_parent = (int) ( $data['post_parent'] ?? 0 );

		if ( self::slug_is_live( $status ) ) {
			if ( ! $intact ) {
				return self::live_slug_fault( $data, $target_id, $post_type, $post_parent, $slug, $verified, $token, $marker );
			}

			// Every answer core recorded for this save of this post type is verified. An answer for another post type (a nested
			// insert of a private attachment, say) is not this save's slug. An override returned by pre_wp_unique_post_slug was
			// not read, so it has nothing to check, and an empty answer has nothing either. No answer at all: nothing to verify.
			$checks = array();
			foreach ( $own as $event ) {
				if ( false === $event['override'] && '' !== $event['answer']['slug'] && $post_type === $event['answer']['post_type'] ) {
					$checks[] = $event['answer'];
				}
			}
			if ( array() === $checks || false === self::slug_taken( $target_id, $checks ) ) {
				return $data;
			}

			return self::live_slug_fault( $data, $target_id, $post_type, $post_parent, $slug, $verified, $token, $marker );
		}

		if ( ! $draft || '' === $slug || ! in_array( $status, self::DRAFT_LIKE, true ) ) {
			return $data;
		}

		$data['post_name'] = wp_slash( self::held_slug( $slug, $target_id, $post_type, $post_parent ) );

		return $data;
	}

	/**
	 * The check for a save that WordPress made at a draft-like status, and that another plugin raised to a live status.
	 *
	 * WordPress checks a slug for uniqueness only at a live status (wp_unique_post_slug() returns a draft-like status's slug unchanged, and
	 * records no answer). A save raised after that step therefore has nothing that checked its slug. unique_slug_guard() calls this only when
	 * the status WordPress's slug step ran with (the sanitised post array the filter receives) is draft-like, and no fault is recorded for the
	 * save. It does not look at the recorders or at the answers, which a callback can remove or add to: a save that never recorded an answer,
	 * or whose recorders were removed, is checked the same way. When the save ends in a live status and its slug is not empty, this makes the
	 * check WordPress would have made had the status been live from the start: wp_unique_post_slug() for the final status, verified by
	 * Steadhand's checked read (verified_live_slug()). The answer is stored as the check gives it: the same slug is left alone, and a taken one
	 * gets the suffix WordPress gives. The call runs with the guard paused, so its answers are not recorded, and it leaves nothing for a later
	 * guard call to take.
	 *
	 * When the answer cannot be verified, the same fallback as an unverifiable in-write answer is used (live_slug_fault()).
	 *
	 * A save that is not raised (WordPress ran its slug step at a live status) makes no extra read here.
	 *
	 * @param array       $data        The save's data, slashed, as core passes it.
	 * @param int         $target_id   The post's ID, or 0 for an insert.
	 * @param string      $post_type   The post's type.
	 * @param string|null $verified    The slug verified before the write, or null.
	 * @param string|null $token       The save's token, or null.
	 * @param string|null $marker      The bare trash marker a restore's save holds, or null.
	 * @return array The data to store.
	 */
	private static function raised_slug_data( array $data, int $target_id, string $post_type, ?string $verified, ?string $token, ?string $marker ): array {
		$status      = (string) ( $data['post_status'] ?? '' );
		$slug        = wp_unslash( (string) ( $data['post_name'] ?? '' ) );
		$post_parent = (int) ( $data['post_parent'] ?? 0 );

		if ( ! self::slug_is_live( $status ) || '' === $slug ) {
			return $data;
		}

		$answer = self::verified_live_slug( $slug, $target_id, $status, $post_type, $post_parent );
		if ( null === $answer ) {
			return self::live_slug_fault( $data, $target_id, $post_type, $post_parent, $slug, $verified, $token, $marker );
		}

		$data['post_name'] = wp_slash( $answer );

		return $data;
	}

	/**
	 * The change the guard makes when core's answer for a live save cannot be verified, in this order:
	 * 1. the slug the save verified before the write ($verified), when a fresh checked read shows it is free now (kind 'checked');
	 * 2. for a post that is already live, its stored slug (unchanged_slug(), kind 'kept');
	 * 3. otherwise the post is held to draft through held_slug(), so the cross-type draft rule applies (kind 'draft').
	 * Each change is recorded (note_slug_fault()) so the writer reports it as a partial result, which says where the post is.
	 *
	 * @param array       $data        The save's data, slashed, as core passes it.
	 * @param int         $target_id   The post's ID, or 0 for an insert.
	 * @param string      $post_type   The post's type.
	 * @param int         $post_parent The post's parent.
	 * @param string      $slug        The slug the save holds, unslashed.
	 * @param string|null $verified    The slug verified before the write, or null.
	 * @param string|null $token       The save's token, for an insert.
	 * @param string|null $marker      The bare trash marker a restore's save holds, or null. It is never kept as an address.
	 * @return array The data to store.
	 */
	private static function live_slug_fault( array $data, int $target_id, string $post_type, int $post_parent, string $slug, ?string $verified, ?string $token, ?string $marker = null ): array {
		$key = self::slug_fault_key( $target_id, $token );

		if ( null !== $verified && '' !== $verified ) {
			$check = array(
				'slug'        => $verified,
				'post_type'   => $post_type,
				'post_parent' => is_post_type_hierarchical( $post_type ) ? $post_parent : null,
			);
			if ( false === self::slug_taken( $target_id, array( $check ) ) ) {
				$data['post_name'] = wp_slash( $verified );
				self::note_slug_fault( $key, 'checked', $verified );

				return $data;
			}
		}

		if ( $target_id > 0 ) {
			$stored = self::read_row( $target_id );
			if ( null !== $stored && self::slug_is_live( (string) $stored->post_status ) ) {
				$kept = self::unchanged_slug( $target_id );
				if ( '' !== $kept && $kept !== $marker ) {
					$data['post_name'] = wp_slash( $kept );
					self::note_slug_fault( $key, 'kept', $kept );

					return $data;
				}
			}
		}

		// The bare marker a restore holds when the post had no slug is not an address, so the draft has none. Only a restore's save
		// passes $marker; any other name, such as "about__trashed" on a live post, is an address like any other.
		if ( null !== $marker && $slug === $marker ) {
			$slug = '';
		}

		$held = '' === $slug ? '' : self::held_slug( $slug, $target_id, $post_type, $post_parent );
		if ( null !== $marker && $marker === $held ) {
			// held_slug() gives back the stored name when that name cannot be checked, and for a restore that name is the marker.
			$held = '';
		}

		$data['post_status'] = 'draft';
		$data['post_name']   = wp_slash( $held );
		self::note_slug_fault( $key, 'draft' );

		return $data;
	}

	/**
	 * The key a write's slug fault is recorded under: the post's ID, or the save's token for an insert, which has no ID yet.
	 *
	 * @param int         $target_id The post's ID, or 0.
	 * @param string|null $token     The save's token.
	 * @return string
	 */
	private static function slug_fault_key( int $target_id, ?string $token ): string {
		return $target_id > 0 ? 'id:' . $target_id : 'token:' . (string) $token;
	}

	/**
	 * Records that the guard changed a live save's slug or status.
	 *
	 * @param string $key  The key from slug_fault_key().
	 * @param string $kind 'checked', 'kept' or 'draft'.
	 * @param string $set  For 'checked', the slug the guard set; for 'kept', the slug it kept. Empty for 'draft'.
	 */
	private static function note_slug_fault( string $key, string $kind, string $set = '' ): void {
		self::$slug_faults[ $key ] = array(
			'kind' => $kind,
			'set'  => $set,
		);
	}

	/**
	 * Takes, and forgets, the slug fault a write recorded, or null when the guard changed nothing.
	 *
	 * @param int         $target_id The post's ID, or 0 for an insert.
	 * @param string|null $token     The save's token, for an insert.
	 * @return array{kind: string, set: string}|null The kind ('checked', 'kept' or 'draft') and, for 'checked' and 'kept', the slug the guard set or kept; or null.
	 */
	private static function take_slug_fault( int $target_id, ?string $token ): ?array {
		$key   = self::slug_fault_key( $target_id, $token );
		$fault = self::$slug_faults[ $key ] ?? null;
		unset( self::$slug_faults[ $key ] );

		return $fault;
	}

	/**
	 * The partial result for a write whose live slug the guard had to change. It says where the post is now, from the row, and its ID,
	 * because the adapter sends the error's data to the agent as nothing but the message. A new post's message also tells the agent
	 * to check that post before it creates another, as CreatePost's read-back partial does.
	 *
	 * @param int                              $post_id The post's ID.
	 * @param array{kind: string, set: string} $fault   The fault (see take_slug_fault()).
	 * @param bool                             $created Whether this write created the post.
	 * @return \WP_Error
	 */
	private static function slug_fault_error( int $post_id, array $fault, bool $created = false ): \WP_Error {
		$kind   = $fault['kind'];
		$post   = self::read_row( $post_id );
		$status = null === $post ? 'missing' : (string) $post->post_status;
		$slug   = null === $post ? '' : (string) $post->post_name;

		// A message never quotes an empty slug, and names no slug when the row cannot be read. A stored slug that is empty gets a sentence
		// without a quoted slug.
		if ( null === $post ) {
			// The row could not be read after the save, so no slug is named.
			$message = sprintf(
				/* translators: %d: the post's ID. */
				__( 'Steadhand could not read the post with ID %d after the save, so it cannot tell which slug the post has now. Check the post with steadhand/get-post before you continue.', 'steadhand' ),
				$post_id
			);
		} elseif ( 'draft' === $kind && '' === $slug ) {
			$message = sprintf(
				/* translators: 1: the post's ID. 2: the status the post has now, e.g. draft. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %1$d, so it saved the post as %2$s, with no slug. Check the post before you continue.', 'steadhand' ),
				$post_id,
				$status
			);
		} elseif ( 'draft' === $kind ) {
			$message = sprintf(
				/* translators: 1: the post's ID. 2: the status the post has now, e.g. draft. 3: the slug the post has now. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %1$d, so it saved the post as %2$s, with the slug "%3$s". Check the post before you continue.', 'steadhand' ),
				$post_id,
				$status,
				$slug
			);
		} elseif ( 'checked' === $kind && $slug !== $fault['set'] && '' === $slug ) {
			$message = sprintf(
				/* translators: 1: the post's ID. 2: the slug Steadhand set after checking it. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %1$d, and it had set the slug "%2$s". The post now has no slug, so something changed the slug after Steadhand set it. Check the post before you continue.', 'steadhand' ),
				$post_id,
				$fault['set']
			);
		} elseif ( 'checked' === $kind && $slug !== $fault['set'] ) {
			// The guard set a slug it had checked, and something after that set another one. The message names the stored slug, and does
			// not say it was checked before the save.
			$message = sprintf(
				/* translators: 1: the post's ID. 2: the slug Steadhand set after checking it. 3: the slug the post has now. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %1$d, and it had set the slug "%2$s". The post now has the slug "%3$s", so something changed the slug after Steadhand set it. Check the post before you continue.', 'steadhand' ),
				$post_id,
				$fault['set'],
				$slug
			);
		} elseif ( 'kept' === $kind ) {
			$message = self::kept_slug_message( $post_id, $slug, (string) $fault['set'] );
		} elseif ( '' === $slug ) {
			$message = sprintf(
				/* translators: %d: the post's ID. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %d, so it stored the slug it had checked before the save. The post now has no slug. Check the post before you continue.', 'steadhand' ),
				$post_id
			);
		} else {
			$message = sprintf(
				/* translators: 1: the post's ID. 2: the slug the post has now. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %1$d, so it stored the slug "%2$s" it had checked before the save. Check the post before you continue.', 'steadhand' ),
				$post_id,
				$slug
			);
		}

		if ( $created ) {
			$message .= sprintf(
				/* translators: %d: ID of the post that was created. */
				__( ' The post was created with ID %d. Check it with steadhand/get-post before you create another post, so that the post is not duplicated.', 'steadhand' ),
				$post_id
			);
		}

		return new \WP_Error(
			'steadhand_update_partial',
			$message,
			array(
				'status' => 500,
				'post'   => $post_id,
			)
		);
	}

	/**
	 * The message for a kept slug fault. The kept slug is the fault's set; the slug is the post's stored slug now. The message quotes the
	 * kept slug only when it is not empty, and says the post has no slug, or another one, as a change made after the save.
	 *
	 * @param int    $post_id The post's ID.
	 * @param string $slug    The post's stored slug now, or '' when it has none.
	 * @param string $kept    The slug the guard kept, or '' when the fault does not hold one.
	 * @return string
	 */
	private static function kept_slug_message( int $post_id, string $slug, string $kept ): string {
		if ( '' === $kept ) {
			return sprintf(
				/* translators: %d: the post's ID. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %d, so it kept the post\'s existing slug. Check the post before you continue.', 'steadhand' ),
				$post_id
			);
		}

		if ( '' === $slug ) {
			return sprintf(
				/* translators: 1: the post's ID. 2: the slug the post kept. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %1$d, so it kept the slug "%2$s" the post already had. The post now has no slug, so something changed the slug after Steadhand kept it. Check the post before you continue.', 'steadhand' ),
				$post_id,
				$kept
			);
		}

		if ( $slug !== $kept ) {
			return sprintf(
				/* translators: 1: the post's ID. 2: the slug the post kept. 3: the slug the post has now. */
				__( 'Steadhand could not check the slug WordPress gave the post with ID %1$d, so it kept the slug "%2$s" the post already had. The post now has the slug "%3$s", so something changed the slug after Steadhand kept it. Check the post before you continue.', 'steadhand' ),
				$post_id,
				$kept,
				$slug
			);
		}

		return sprintf(
			/* translators: 1: the post's ID. 2: the slug the post keeps. */
			__( 'Steadhand could not check the slug WordPress gave the post with ID %1$d, so it kept the slug "%2$s" the post already had. Check the post before you continue.', 'steadhand' ),
			$post_id,
			$slug
		);
	}

	/**
	 * Whether a status is one a slug is not made unique for: draft, pending or auto-draft. A post in one of these keeps the slug it is
	 * given, and save() pins the stored slug of such a post when a call sends none.
	 *
	 * @param string $status A post status.
	 * @return bool
	 */
	private static function draft_like( string $status ): bool {
		return in_array( $status, array( 'draft', 'pending', 'auto-draft' ), true );
	}

	/**
	 * Whether WordPress makes a post's slug unique for a status, so that a write which stores a slug on it is checked against the other
	 * posts of its type: any status that is not draft-like. That covers publish, future and private, and a status a plugin registers.
	 * The trash and inherit are left out. A trashed post's slug is a marker, not an address, and this class never writes an attachment.
	 *
	 * @param string $status The status.
	 * @return bool
	 */
	private static function slug_is_live( string $status ): bool {
		return ! in_array( $status, self::DRAFT_LIKE, true ) && ! in_array( $status, array( 'trash', 'inherit' ), true );
	}

	/**
	 * The slug a live save stores before WordPress sanitises it: the slug the call sends, or the stored one, and when that is empty, the
	 * slug of the title, as wp_insert_post() gives it. It is only a prediction for verified_live_slug() and the write's fallback: the
	 * write stores what core computes, and nothing it returns replaces that on a healthy site.
	 *
	 * @param string $slug  The slug sent, or the stored slug when none is sent.
	 * @param string $title The post's title as the save has it.
	 * @return string
	 */
	private static function candidate_slug( string $slug, string $title ): string {
		$candidate = sanitize_title( $slug, '' );

		return '' !== $candidate ? $candidate : sanitize_title( $title, '' );
	}

	/**
	 * The slug a live save stores, verified before the write, or null when it cannot be verified. Nothing is written.
	 *
	 * Core's answer is the one wp_unique_post_slug() gives for the save's own arguments, with the status the save gives the post. That is
	 * what core_unique_slug() records (the same recorders held_slug() uses for drafts), and slug_taken() checks each recorded answer under
	 * core's own rule for the type: a post of the type with the same name, other than the post itself, for a flat type; for a hierarchical
	 * type, a post of the type or an attachment with the same name under the same parent. There is no cross-type rule for a live status,
	 * and no status clause in core's rule, so any status counts.
	 *
	 * The call is verified only when one of these holds: core's answer was recorded and every recorded answer is free by Steadhand's
	 * read, or core returned a pre_wp_unique_post_slug override without a read (nothing to check). It is unverified, and the result is
	 * null, when a recorder was removed during the call, when the read failed (core takes a failed read as "the slug is free"), or when a
	 * recorded answer is taken. A value that another plugin's filter gives after a verified answer is stored as that plugin returned it,
	 * as it was before this check, so a translation plugin can keep its deliberate duplicate slug.
	 *
	 * @param string $slug        The slug the save sends, or stores, sanitised.
	 * @param int    $target_id   The post's ID, or 0 for an insert.
	 * @param string $status      The status the post has after the save.
	 * @param string $post_type   The post's type.
	 * @param int    $post_parent The post's parent after the save (0 for an insert).
	 * @return string|null The slug to store, or null when it cannot be verified.
	 */
	private static function verified_live_slug( string $slug, int $target_id, string $status, string $post_type, int $post_parent ): ?string {
		$checks    = array();
		$candidate = self::core_unique_slug( $slug, $target_id, $post_type, $post_parent, is_post_type_hierarchical( $post_type ) ? $post_parent : null, $checks, $status );

		return false === self::slug_taken( $target_id, $checks ) ? $candidate : null;
	}

	/**
	 * The refusal for a live save whose slug cannot be checked. Nothing has been written when it is returned.
	 *
	 * @return \WP_Error
	 */
	private static function unchecked_slug_refusal(): \WP_Error {
		return new \WP_Error(
			'steadhand_refused_slug_unchecked',
			__( 'Steadhand could not check the slug against the other posts, so nothing was changed. Try again. If it keeps failing, use a different slug or try later.', 'steadhand' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The slug a published post of this type would get, as WordPress decides it, for a draft that must not take a live URL.
	 *
	 * Core's check for a post compares only with posts of its type, and its check for a page only with pages (and attachments). But
	 * WordPress resolves a page path, and a post name, in ways that cross types, so a draft can take a live URL in another type:
	 * - a root page path is read with no status clause before a post name, and draft and pending pages are protected statuses, so
	 *   the rewrite does not skip them. A draft root page can therefore take a live post's address;
	 * - a page below a parent is read as parent/slug, again with no status clause, through get_page_by_path(). A draft child page
	 *   can take the address of a live post under a verbose structure such as /%category%/%postname%/.
	 * So for every draft-like post of a hierarchical type, the candidate is also checked against each public flat type (flat_types()).
	 * The checks are repeated, own type first, until one full pass changes nothing. That settles it, because each change only adds
	 * a suffix. If it has not settled after MAX_SLUG_PASSES passes, the result is '', and the post is stored with no slug (a draft
	 * may have none, and WordPress gives a slug when it is published).
	 *
	 * Core's reads can fail. wp_unique_post_slug() reads with get_var(), and a failed read is null, which core takes as "the slug is
	 * free". So each answer core computed for this call is verified with Steadhand's own read (slug_taken()). The answers are the ones
	 * recorded for this call's own arguments (core_unique_slug()): every matching answer is verified, so a nested call from another
	 * plugin's callback with different arguments is not verified in this call's place. Other plugins' slug filters still apply as before.
	 * A call with no answer recorded is verified only when pre_wp_unique_post_slug returned an override, so core did no read. Any other
	 * call with no answer, and any call during which a recorder was removed, is unverified, and the candidate is refused. When the
	 * verifying read fails, or finds a post that core's answer makes taken, or a call is unverified, the candidate is not stored: the post
	 * keeps the slug it has in the database (unchanged_slug()), and a new post is stored with no slug. Otherwise the candidate is returned
	 * as it was before this check existed.
	 *
	 * Known limits:
	 * - On a site where another plugin's callback is registered on wp_unique_post_slug at PHP_INT_MIN, before Steadhand's recorder, and
	 *   changes the slug, Steadhand verifies that plugin's value, not core's. The draft may keep its stored slug where it would have taken
	 *   the held one, and a failed read may go undetected there. It differs from before this check only on such a site.
	 * - If a callback removes Steadhand's recorder during the call (for example by removing all wp_unique_post_slug filters), the call is
	 *   unverified and the slug is not changed, even though the reads worked. This one is fail-safe: a removed recorder never lets an
	 *   unverified answer through.
	 *
	 * One gap remains inside core, which Steadhand cannot reach. For a flat type, core calls get_post() between its first check and
	 * its suffix loop, so a blanked read at that point can still make core's loop run without end. Steadhand flushes the result
	 * before each core call, so its own reads never leave one behind.
	 *
	 * @param string $slug        The slug the save held.
	 * @param int    $target_id   The post's ID, or 0 for an insert.
	 * @param string $post_type   The post's type.
	 * @param int    $post_parent The post's parent.
	 * @return string The slug to store.
	 */
	private static function held_slug( string $slug, int $target_id, string $post_type, int $post_parent ): string {
		$flat         = self::flat_types( $post_type );
		$hierarchical = is_post_type_hierarchical( $post_type );
		$candidate    = $slug;

		for ( $pass = 0; $pass < self::MAX_SLUG_PASSES; ++$pass ) {
			$before    = $candidate;
			$checks    = array();
			$candidate = self::core_unique_slug( $candidate, $target_id, $post_type, $post_parent, $hierarchical ? $post_parent : null, $checks );
			foreach ( $flat as $flat_type ) {
				$candidate = self::core_unique_slug( $candidate, $target_id, $flat_type, 0, null, $checks );
			}

			if ( $candidate === $before ) {
				// false only when the reads ran and found no post that core's answers make taken. Null (the read failed) and true (taken) are both refused.
				if ( false === self::slug_taken( $target_id, $checks ) ) {
					return $candidate;
				}

				return self::unchanged_slug( $target_id );
			}
		}

		return '';
	}

	/**
	 * Runs core's wp_unique_post_slug() for one call, and records core's own answers for that call before any other plugin's filter
	 * changes them.
	 *
	 * Two recorders are added for the call and removed in finally:
	 * - on pre_wp_unique_post_slug, at PHP_INT_MAX, so that it sees the override that is final for the call. Core returns a non-null
	 *   override without reading;
	 * - on wp_unique_post_slug, at PHP_INT_MIN, so that it sees the slug core computed from its reads before any other callback changes
	 *   it. Core runs this filter once per call, at the end of its function, with that slug as the first value.
	 * Both match a call by its arguments: the slug asked for, the post's ID, the status (publish), the type and the parent. A callback
	 * that another plugin registered on a wp_unique_post_slug_* filter can call wp_unique_post_slug() itself, before this call's final
	 * filter runs. Such a nested call's answer does not match this call's answer, so it is not taken for it. A nested call with identical
	 * arguments does match, so every matching answer is kept and each distinct non-empty one is verified. The recorders take their
	 * arguments with defaults, so a caller that passes fewer arguments to the filter does not match and does not raise an error.
	 *
	 * Then the call is one of these cases:
	 * - a recorder was removed during the call (a callback removed the filters, for example with remove_all_filters()): the call is
	 *   unverified, even if answers were recorded before the removal;
	 * - answers were recorded: each distinct non-empty one is a check to verify (slug_taken()). An empty answer has nothing to verify;
	 * - no answer, and the final pre_wp_unique_post_slug override was not null: core returned it without a read, so nothing to verify;
	 * - no answer and no such override: core read, but nothing can be verified for the call. The call is recorded as unverified, and
	 *   slug_taken() then refuses the held slug.
	 *
	 * The flush() before the call keeps a row left by an earlier read out of core's get_var() (see slug_taken()).
	 *
	 * @param string   $slug            The slug to make unique.
	 * @param int      $target_id       The post's ID, or 0 for an insert.
	 * @param string   $type            The post type core checks.
	 * @param int      $checked_parent  The parent core checks against.
	 * @param int|null $own_parent      The post's parent for the own type of a hierarchical post (its check compares parents), or null.
	 * @param array    $checks          The checks, a list of arrays with the keys slug (null when unverified), post_type and post_parent; this call's are appended.
	 * @param string   $status        The status core checks the call with: 'publish' for a draft, the save's own status for a live save.
	 * @return string What wp_unique_post_slug() returned, after the other filters.
	 */
	private static function core_unique_slug( string $slug, int $target_id, string $type, int $checked_parent, ?int $own_parent, array &$checks, string $status = 'publish' ): string {
		global $wpdb;

		$answers  = array();
		$override = null;
		$pre_seen = false;

		// Core's arguments to pre_wp_unique_post_slug: the slug asked for, then the post's ID, status, type and parent.
		$asked_here = static function ( mixed $asked, mixed $id, mixed $post_status, mixed $post_type, mixed $parent_id ) use ( $slug, $target_id, $status, $type, $checked_parent ): bool {
			return $asked === $slug && (int) $id === $target_id && $post_status === $status && $post_type === $type && (int) $parent_id === $checked_parent;
		};

		$pre_record = static function ( mixed $value, mixed $asked = null, mixed $id = null, mixed $post_status = null, mixed $post_type = null, mixed $parent_id = null ) use ( &$override, &$pre_seen, $asked_here ): mixed {
			if ( ! $pre_seen && $asked_here( $asked, $id, $post_status, $post_type, $parent_id ) ) {
				$pre_seen = true;
				$override = $value;
			}

			return $value;
		};

		// Core's arguments to wp_unique_post_slug: the computed slug, then the post's ID, status, type and parent, then the slug asked for.
		$record = static function ( mixed $value, mixed $id = null, mixed $post_status = null, mixed $post_type = null, mixed $parent_id = null, mixed $asked = null ) use ( &$answers, $asked_here ): mixed {
			if ( $asked_here( $asked, $id, $post_status, $post_type, $parent_id ) ) {
				$answers[] = (string) $value;
			}

			return $value;
		};

		add_filter( 'pre_wp_unique_post_slug', $pre_record, PHP_INT_MAX, 6 );
		add_filter( 'wp_unique_post_slug', $record, PHP_INT_MIN, 6 );
		$wpdb->flush();
		try {
			$result = wp_unique_post_slug( $slug, $target_id, $status, $type, $checked_parent );
			$intact = false !== has_filter( 'pre_wp_unique_post_slug', $pre_record ) && false !== has_filter( 'wp_unique_post_slug', $record );
		} finally {
			remove_filter( 'pre_wp_unique_post_slug', $pre_record, PHP_INT_MAX );
			remove_filter( 'wp_unique_post_slug', $record, PHP_INT_MIN );
		}

		if ( ! $intact || ( array() === $answers && ( ! $pre_seen || null === $override ) ) ) {
			$checks[] = array(
				'slug'        => null,
				'post_type'   => $type,
				'post_parent' => $own_parent,
			);

			return $result;
		}

		foreach ( array_values( array_unique( $answers ) ) as $answer ) {
			if ( '' !== $answer ) {
				$checks[] = array(
					'slug'        => $answer,
					'post_type'   => $type,
					'post_parent' => $own_parent,
				);
			}
		}

		return $result;
	}

	/**
	 * Whether a post that core's own answers make the slug unavailable exists, read by Steadhand from the posts table. One query
	 * covers the recorded checks: each is a pair of the slug core computed for one call and that call's type condition, so a row
	 * is a post that core said was free and is not. The conditions are core's:
	 * - the own type of a hierarchical post conflicts with a row of its own type, or an attachment, with the same parent;
	 * - a flat type (the own type of a flat post, or a flat type checked for a hierarchical post) conflicts with a row of that type,
	 *   with any parent.
	 * An attachment can never be the post type here, because PostTypes::allowed() drops every built-in type other than post and page,
	 * and so does nav_menu_item; no branch is made for it.
	 *
	 * The statement is built from core's table name and generated %s and %d placeholders; every value goes through prepare(). Its
	 * comment marks it for the tests, which need a needle that matches this read and no other statement.
	 *
	 * @param int   $target_id The post's ID, excluded from the read, or 0 for an insert.
	 * @param array $checks The checks recorded by core_unique_slug() in the settling pass, with the keys slug, post_type and post_parent.
	 * @return bool|null True when a conflicting row exists, false when the read ran cleanly and found none (or there was nothing to
	 *                   verify), and null when the read did not run cleanly.
	 */
	private static function slug_taken( int $target_id, array $checks ): ?bool {
		global $wpdb;

		if ( array() === $checks ) {
			return false;
		}

		foreach ( $checks as $check ) {
			if ( null === $check['slug'] ) {
				return null; // An unverified call: core's answer cannot be checked, so the held slug is refused.
			}
		}

		$groups = array();
		$args   = array( $target_id );
		foreach ( $checks as $check ) {
			if ( null === $check['post_parent'] ) {
				$condition      = 'post_type = %s';
				$condition_args = array( $check['post_type'] );
			} else {
				$condition      = "( post_type IN ( %s, 'attachment' ) AND post_parent = %d )";
				$condition_args = array( $check['post_type'], $check['post_parent'] );
			}

			$groups[] = "( post_name = %s AND $condition )";
			$args     = array_merge( $args, array( $check['slug'] ), $condition_args );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, and only %s and %d placeholders in the groups; every value goes through prepare().
		$sql = "SELECT /* steadhand:held_slug */ ID FROM {$wpdb->posts} WHERE ID != %d AND ( " . implode( ' OR ', $groups ) . ' ) LIMIT 1';

		// A failed read is null, which slug_taken() returns as null: never "no post takes the slug".
		$rows = CheckedRead::rows( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is built above from core's table name and placeholders only; every value goes through prepare().

		// get_var() returns the first value of $wpdb->last_result when a later statement is blanked, because query() then runs
		// nothing and does not clear it. Core's suffix loop in wp_unique_post_slug() would then see a taken slug on every pass and
		// never end. So the result is cleared here, as query() does at the start of each statement.
		$wpdb->flush();

		if ( null === $rows ) {
			return null;
		}

		return array() !== $rows;
	}

	/**
	 * The slug a post keeps when the held slug cannot be verified: for an existing post, the slug it has in the database, read fresh;
	 * for a new post, '' (the same as for a post in the trash, which keeps no slug, since its stored name is a trash marker and the
	 * restore's desired slug is the one that was taken). Any other post keeps its stored name as it is, including a name that ends in
	 * "__trashed". The one bare marker that a restore's own save holds is left to that save's caller (live_slug_fault()).
	 *
	 * If the fresh read fails as well, the post cannot be read at all, so '' is stored. That can take an existing draft's slug away,
	 * but it takes nothing from another post, which is the rule's point. This is the documented exception (SPEC section 5).
	 *
	 * @param int $target_id The post's ID, or 0 for an insert.
	 * @return string
	 */
	private static function unchanged_slug( int $target_id ): string {
		global $wpdb;

		if ( $target_id < 1 ) {
			return '';
		}

		$post = FreshPost::read( $target_id );

		// The read above leaves its row in $wpdb->last_result, where a later blanked read of core's would take it; see slug_taken().
		$wpdb->flush();

		if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) {
			return '';
		}

		return (string) $post->post_name;
	}

	/**
	 * The flat (non-hierarchical) public post types whose slugs a draft of a hierarchical type must not take, or none for a flat type.
	 * 'post' is always included. Attachments are left out.
	 *
	 * @param string $post_type The post's type.
	 * @return string[]
	 */
	private static function flat_types( string $post_type ): array {
		if ( ! is_post_type_hierarchical( $post_type ) ) {
			return array();
		}

		$types = array( 'post' );
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $name ) {
			if ( 'attachment' !== $name && 'post' !== $name && ! is_post_type_hierarchical( $name ) ) {
				$types[] = $name;
			}
		}

		return $types;
	}

	/**
	 * Adds the local date that matches a GMT date, so the two agree. Leaves the zero date alone.
	 *
	 * @param array<string, string> $fields Fields.
	 * @return array<string, string>
	 */
	private static function dated( array $fields ): array {
		$gmt = $fields['post_date_gmt'] ?? '';
		if ( '' !== $gmt && self::ZERO_DATE !== $gmt ) {
			$fields['post_date']     = get_date_from_gmt( $gmt );
			$fields['post_date_gmt'] = $gmt;
		}

		return $fields;
	}

	/**
	 * Refuses a call made outside a write.
	 *
	 * @throws \LogicException When Pipeline::is_writing() is false.
	 */
	private static function assert_writing(): void {
		if ( ! Pipeline::is_writing() ) {
			throw new \LogicException( 'PostWriter may only be called from a write ability.' );
		}
	}

	/**
	 * Checks that every key is allowed and every value is a string.
	 *
	 * @param array<mixed, mixed> $fields  Fields.
	 * @param string[]            $allowed Allowed keys.
	 * @throws \InvalidArgumentException When a key is not allowed, or a value is not a string.
	 */
	private static function assert_fields( array $fields, array $allowed ): void {
		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				throw new \InvalidArgumentException( 'PostWriter does not accept a field that is not on its allowlist.' );
			}

			if ( ! is_string( $value ) ) {
				throw new \InvalidArgumentException( 'PostWriter needs every field value to be a string.' );
			}
		}
	}
}
