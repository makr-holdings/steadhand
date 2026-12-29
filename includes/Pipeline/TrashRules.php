<?php
/**
 * Read-only rules about the trash: whether this agent trashed a post and that trash is still the current one, whether a post is one
 * of the site's protected pages, and whether a post is sticky. Reads only; every write is in PostWriter.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Pipeline;

use Steadhand\Log\CheckedRead;
use Steadhand\MetaCaps;

defined( 'ABSPATH' ) || exit;

/**
 * The shared trash rules. MetaCaps, the trash and restore abilities and PostWriter all ask these questions, so the answer is the
 * same wherever it is asked. Every read is uncached, so a marker written in the same request is seen.
 */
final class TrashRules {

	/**
	 * The status WordPress stores for a trashed post, before it was trashed (core's _wp_trash_meta_status).
	 */
	public const CORE_STATUS_META = '_wp_trash_meta_status';

	/**
	 * The four post meta keys that mark a post Steadhand trashed: the agent's user ID, the trash time WordPress stored, the post's
	 * modified time as it was just after the trash, and the post's own ID. Every store, clear and uninstall reads this list, so the
	 * keys are named in one place. Each one protects against a different route (see PostWriter::store_markers()).
	 *
	 * @var string[]
	 */
	public const MARKER_KEYS = array(
		PostWriter::TRASHED_BY_META,
		PostWriter::TRASH_TIME_META,
		PostWriter::TRASH_MODIFIED_META,
		PostWriter::TRASH_POST_META,
	);

	/**
	 * A string of digits, the form in which WordPress and Steadhand store a time and a user ID.
	 */
	private const DIGITS = '/^\d+\z/';

	/**
	 * The one value a post meta key holds, read uncached, or null when the key has no row or more than one. WordPress can keep
	 * several rows of a key when a post is trashed again without its markers being removed, and get_post_meta() with $single
	 * returns only the first of them. So a rule that needs exactly one value reads every row through this method.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return string|null The value, or null when the number of rows is not one.
	 */
	public static function value( int $post_id, string $key ): ?string {
		wp_cache_delete( $post_id, 'post_meta' );

		$rows = get_post_meta( $post_id, $key, false );
		if ( 1 !== count( $rows ) || ! is_scalar( $rows[0] ) ) {
			return null;
		}

		return (string) $rows[0];
	}

	/**
	 * The options the trash rules read: the front page, the posts page, the privacy policy page, the sticky posts and the attachment
	 * pages setting. Each is read through get_option() (refreshed by refresh_options()) and from its stored row (stored_options()).
	 *
	 * @var string[]
	 */
	public const FRESH_OPTIONS = array(
		'page_on_front',
		'page_for_posts',
		'wp_page_for_privacy_policy',
		'sticky_posts',
		'wp_attachment_pages_enabled',
	);

	/**
	 * The reason blocker() returns when the stored option rows cannot be read. The writer refuses such a post, so a failed read is never
	 * taken as "not a protected page", "not sticky" or "attachment pages off". The permission layer's reads do not use it.
	 */
	public const UNREADABLE = 'unreadable';

	/**
	 * Makes the options the trash rules read fresh, so the next get_option() of each one reloads it. get_option() serves an option
	 * from the 'alloptions' cache, which is loaded when the request starts, so a change another request made after that does not
	 * reach this request. This deletes the 'alloptions' and 'notoptions' keys, and each option's own key, from the 'options' group.
	 *
	 * The reload is from the database, unless a persistent object cache is in use and another request has refilled 'alloptions' first.
	 * In that case the value is a value another request read from the database, possibly just before this request's delete.
	 * Cost: each call reloads the autoloaded options once, with a persistent object cache site-wide. Only the writer calls it, once per
	 * walk that asks for it: the live-children walk, when PostWriter::locked() or PostWriter::restore_locked() is asked with $fresh,
	 * the restore's slug check (PostWriter::restore_would_leave_no_slug()) when it gets '', the restore's backstop
	 * (PostWriter::restored_without_slug()) when the slug was lost, and PostWriter::move_to_trash(), which calls it twice (before its
	 * protected-page and sticky checks, and right before the write). So one restore can reload twice (the lock, then the slug check),
	 * and a restore whose slug was lost reloads a third time. The permission checks before a writer read the cached value, and the
	 * writer's own check decides. A write that does not reach a walk or a trash check reloads nothing.
	 *
	 * Reads stay on get_option(), so filters on these options still apply, and the stored rows are read directly by stored_options(),
	 * which does not use the cache at all. Nothing is written. wp_cache_delete() is not affected by
	 * wp_suspend_cache_invalidation(), which only stops clean_post_cache() and the other clean_*_cache() functions.
	 */
	public static function refresh_options(): void {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		foreach ( self::FRESH_OPTIONS as $name ) {
			wp_cache_delete( $name, 'options' );
		}
	}

	/**
	 * Whether this user trashed the post through steadhand/trash-post, and that trash is still the current one. It is true only when
	 * each of the five keys (the four in MARKER_KEYS, with WordPress's own trash time) has exactly one row, and:
	 * - the trashed-by marker is the user's ID, and the trash-time marker is the same string of digits as the single trash time
	 *   WordPress holds now;
	 * - the post-ID marker is the post's own ID, so a copy of the post with its meta is refused;
	 * - the modified-time marker is non-empty and equals the post's post_modified_gmt read again now, so any later save of the
	 *   post, including a status update that moved it out of the trash and back, is refused even when no listener ran.
	 * Any other count, or any value that is not digits, is false. An administrator who restored the post and trashed it again is
	 * refused, even when both trashes happened in the same second.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id The user who would restore the post.
	 * @return bool
	 */
	public static function own_trash( int $post_id, int $user_id ): bool {
		if ( $post_id < 1 || $user_id < 1 ) {
			return false;
		}

		$by       = self::value( $post_id, PostWriter::TRASHED_BY_META );
		$time     = self::value( $post_id, PostWriter::TRASH_TIME_META );
		$trash    = self::value( $post_id, PostWriter::TRASH_CORE_TIME_META );
		$modified = self::value( $post_id, PostWriter::TRASH_MODIFIED_META );
		$owner    = self::value( $post_id, PostWriter::TRASH_POST_META );

		if ( null === $by || null === $time || null === $trash || null === $modified || null === $owner ) {
			return false;
		}

		foreach ( array( $by, $time, $trash, $owner ) as $digits ) {
			if ( 1 !== preg_match( self::DIGITS, $digits ) ) {
				return false;
			}
		}

		if ( (int) $by !== $user_id || $time !== $trash || $owner !== (string) $post_id ) {
			return false;
		}

		return '' !== $modified && self::current_modified_gmt( $post_id ) === $modified;
	}

	/**
	 * The post's post_modified_gmt, read uncached, or null when the post does not exist. A meta write does not change it, so the
	 * value is the one the last save of the post stored.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	public static function current_modified_gmt( int $post_id ): ?string {
		// Read for the access decisions that call this (own_trash() through MetaCaps and the restore checks), so a refused
		// caller does not clean the post's cache. The writers that call it read the same stored row.
		$post = FreshPost::read_for_check( $post_id );

		return $post instanceof \WP_Post ? (string) $post->post_modified_gmt : null;
	}

	/**
	 * The status a trashed post had before the trash, as WordPress stored it, or null when there is not exactly one stored record.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	public static function stored_status( int $post_id ): ?string {
		return self::value( $post_id, self::CORE_STATUS_META );
	}

	/**
	 * The writer's check: the reason a trash refuses a post, read once. It is the one check that decides a trash, and it is called only
	 * by PostWriter (move_to_trash(), before the write and again right before it). UNREADABLE when the stored option rows cannot be read, otherwise
	 * 'front', 'posts' or 'privacy' for a protected page, 'sticky' for a sticky post, or null when neither applies. The order is the
	 * order of the refusals: unreadable first, then the protected pages, then sticky.
	 *
	 * Each of the five options is read two ways, and a post counts when either source names it: get_option() (so a filter on the
	 * option applies) and the stored row, read directly by stored_options(). An unreadable direct read refuses every post, so a
	 * database fault cannot read as "not the front page", "not sticky" or "attachment pages off".
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	public static function blocker( int $post_id ): ?string {
		if ( $post_id < 1 ) {
			return null;
		}

		$stored = self::stored_options();
		if ( null === $stored ) {
			return self::UNREADABLE;
		}

		$pages = array(
			'front'   => 'page_on_front',
			'posts'   => 'page_for_posts',
			'privacy' => 'wp_page_for_privacy_policy',
		);
		foreach ( $pages as $reason => $name ) {
			if ( (int) get_option( $name ) === $post_id || in_array( $post_id, self::stored_ids( $stored, $name ), true ) ) {
				return $reason;
			}
		}

		$stickies = get_option( 'sticky_posts', array() );
		if ( is_array( $stickies ) && in_array( $post_id, array_map( 'intval', $stickies ), true ) ) {
			return 'sticky';
		}

		if ( in_array( $post_id, self::stored_sticky_ids( $stored ), true ) ) {
			return 'sticky';
		}

		return null;
	}

	/**
	 * Which state the posts page is in for this post, from one read of the stored option rows: 'posts' when the post is the site's
	 * posts page (page_for_posts), 'unreadable' when the stored rows cannot be read so that it is not known, and null otherwise. It
	 * only chooses the wording of a refusal; the refusal itself is decided by shown_through_descendants().
	 *
	 * The posts page is asked on its own, not through protected_page(), which returns the first of the three options that match.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null 'posts', 'unreadable', or null.
	 */
	public static function posts_page_state( int $post_id ): ?string {
		if ( $post_id < 1 ) {
			return null;
		}

		$stored = self::stored_options();
		if ( null === $stored ) {
			return 'unreadable';
		}

		$posts = (int) get_option( 'page_for_posts' ) === $post_id || in_array( $post_id, self::stored_ids( $stored, 'page_for_posts' ), true );

		return $posts ? 'posts' : null;
	}

	/**
	 * The reason a post is one of the site's protected pages, or null. The front page is protected whenever the page_on_front option
	 * holds a positive ID, whatever show_on_front says: core resets page_on_front to 0 when that page is trashed, so the saved
	 * selection would be lost. The posts page and the privacy policy page are protected by their own options.
	 *
	 * This is the permission layer's read: it uses get_option() only, so it is served from the options cache and makes no direct read
	 * of the options table. The writer's check, blocker(), reads the stored rows as well and refuses when they cannot be read, and it
	 * is the check that decides a trash (PostWriter::move_to_trash()). A permission check that passes here is not the last word.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null 'front', 'posts' or 'privacy', or null.
	 */
	public static function protected_page( int $post_id ): ?string {
		if ( $post_id < 1 ) {
			return null;
		}

		if ( (int) get_option( 'page_on_front' ) === $post_id ) {
			return 'front';
		}

		if ( (int) get_option( 'page_for_posts' ) === $post_id ) {
			return 'posts';
		}

		if ( (int) get_option( 'wp_page_for_privacy_policy' ) === $post_id ) {
			return 'privacy';
		}

		return null;
	}

	/**
	 * The most posts the walk in has_live_children() visits. A page tree with more descendants than this is treated as having a live
	 * child, so the write is refused.
	 */
	public const MAX_DESCENDANTS = 1000;

	/**
	 * The statuses a child can have without its address being live: a draft, a pending or an auto-draft post, an inherited status
	 * (attachments and revisions) and the trash. Any other status is live, including one a plugin registers.
	 *
	 * @var string[]
	 */
	private const NOT_LIVE_STATUSES = array( 'draft', 'pending', 'auto-draft', 'inherit', 'trash' );

	/**
	 * The draft-like statuses. A child in one of them is live when it is a Customizer stub (MetaCaps::is_customizer_stub()), because
	 * WordPress may publish a stub with a changeset, and then its address is live.
	 *
	 * @var string[]
	 */
	private const DRAFT_LIKE_STATUSES = array( 'draft', 'pending', 'auto-draft' );

	/**
	 * How many parent IDs one query takes, so the placeholders stay few.
	 */
	private const CHUNK = 500;

	/**
	 * Whether a post has a live descendant: any child, grandchild and so on, of any post type except revisions, whose status is live
	 * (every status except NOT_LIVE_STATUSES). An attachment is live only while attachment pages are on, because its page URL is then
	 * built from the parent's permalink (core builds it from the parent, see get_attachment_link()). With attachment pages off, its URL is
	 * the uploads file, which does not depend on the parent.
	 *
	 * The walk goes through every node, including trashed, draft and pending ones, so a live post below a draft or trashed page is found.
	 * It reads the children level by level with one direct query per chunk of parents, selecting only ID, post_type and post_status.
	 * A direct query is used, not WP_Query, so no filter of another plugin can hide a row. The walk stops at the first live node. A walk that
	 * would visit more than MAX_DESCENDANTS posts returns true, so the caller refuses. Reads only.
	 *
	 * The second argument, $checked, is true only for the writer's walks (PostWriter passes its $fresh, and move_to_trash() passes true).
	 * Then the attachment setting is read two ways (get_option() and the stored row, see stored_options()), and an unreadable stored row
	 * returns true at once. With $checked false (the permission layer) the setting is read through get_option() only, the same as before
	 * this check existed, with no direct read of the options table. An unreadable read therefore refuses with the live-children refusal,
	 * the same as a failed children read: the message says the page has live children, and it can be given when Steadhand could not
	 * check, not only when a live child exists.
	 *
	 * When a read of a level's children fails, the walk returns true: a failed read is treated as a live child, and the caller refuses.
	 * A read fails when query() returns false or sets an error, not only on an SQL error: query() also returns false, with no error
	 * set, when a filter blanks the statement or the connection is not ready, and get_results() would then return an earlier query's
	 * rows or an empty list (see CheckedRead::rows() and children_rows()).
	 *
	 * A draft, pending or auto-draft child that is a Customizer stub counts as live too (MetaCaps::is_customizer_stub()). The
	 * unpublished changesets' list is read once per call, and the markers of each level's draft-like children in one query, so
	 * the walk does not query per descendant.
	 *
	 * @param \WP_Post $post    The post.
	 * @param bool     $checked Whether the stored option rows are read too (the writer's walks). False reads get_option() only.
	 * @return bool True when a live descendant exists, when the tree is too large to check, or when a read failed.
	 */
	public static function has_live_children( \WP_Post $post, bool $checked = false ): bool {
		return self::walk( $post, $checked, false );
	}

	/**
	 * Whether a post's address or title is shown through its place in the site, for the visibility rule
	 * (MetaCaps::is_shown_through_descendants()): the site's posts page, or a descendant that shows it.
	 *
	 * The stored option rows are read once for the whole call, and that one read serves both the posts-page check and the walk. The
	 * walk is has_live_children()'s, read checked, with one difference for attachments (see is_shown()). The post itself is not a
	 * trashed parent here: a post being restored comes back as a draft, so its own attachments do not count.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool True when the post is the posts page or a descendant shows it, when the tree is too large, or when a read failed.
	 */
	public static function shown_through_descendants( \WP_Post $post ): bool {
		$stored = self::stored_options();
		if ( null === $stored ) {
			return true;
		}

		$id = (int) $post->ID;
		if ( (int) get_option( 'page_for_posts' ) === $id || in_array( $id, self::stored_ids( $stored, 'page_for_posts' ), true ) ) {
			return true;
		}

		return self::walk( $post, true, true, $stored );
	}

	/**
	 * The walk behind has_live_children() ($shown false) and shown_through_descendants() ($shown true).
	 *
	 * @param \WP_Post                  $post    The post.
	 * @param bool                      $checked Whether the stored option rows are read too.
	 * @param bool                      $shown   Whether the visibility rule's attachment handling applies.
	 * @param array<string, mixed>|null $stored  The stored option rows the caller already read, or null to read them here when $checked.
	 * @return bool
	 */
	private static function walk( \WP_Post $post, bool $checked, bool $shown, ?array $stored = null ): bool {
		$attachments = (bool) get_option( 'wp_attachment_pages_enabled' );
		if ( $checked ) {
			$stored ??= self::stored_options();
			if ( null === $stored ) {
				return true; // The option rows cannot be read, so whether attachment pages are on is not known.
			}

			// Attachment pages are on when either source says so: get_option() (so a filter applies) or the stored row.
			$attachments = $attachments || self::attachments_on_stored( $stored );
		}

		$frontier    = array( (int) $post->ID );
		$statuses    = array(); // The status of each child read so far, for the visibility rule's trashed-parent test; the post itself is not in it.
		$visited     = 0;
		$listed      = null;
		$listed_read = false;
		$markers     = array(); // The trash marker of each trashed parent this walk has read, by parent ID: one read per parent, not per attachment.

		while ( array() !== $frontier ) {
			$next = array();

			foreach ( array_chunk( $frontier, self::CHUNK ) as $parents ) {
				// The rows read so far, at every level, count against the limit. One more than the limit is read at most, to see that it is over.
				$rows = self::children_rows( $parents, self::MAX_DESCENDANTS + 1 - $visited );
				if ( null === $rows ) {
					return true; // The read failed, so nothing can be said to be free of live children.
				}

				$visited += count( $rows );
				if ( $visited > self::MAX_DESCENDANTS ) {
					return true;
				}

				$drafts = array();
				foreach ( $rows as $row ) {
					$live = $shown
						? self::is_shown( $row['post_type'], $row['post_status'], $statuses[ (int) $row['post_parent'] ] ?? '', (int) $row['post_parent'], $attachments, $markers )
						: self::is_live( $row['post_type'], $row['post_status'], $attachments );
					if ( $live ) {
						return true;
					}

					$statuses[ (int) $row['ID'] ] = $row['post_status'];

					if ( in_array( $row['post_status'], self::DRAFT_LIKE_STATUSES, true ) ) {
						$drafts[] = (int) $row['ID'];
					}

					$next[] = (int) $row['ID'];
				}

				if ( array() !== $drafts ) {
					if ( ! $listed_read ) {
						$listed      = MetaCaps::listed_stub_ids();
						$listed_read = true;
					}

					if ( array() !== MetaCaps::stubs_among( $drafts, $listed ) ) {
						return true;
					}
				}
			}

			$frontier = $next;
		}

		return false;
	}

	/**
	 * Whether a child is shown for the visibility rule (see shown_through_descendants()): as is_live(), except that an attachment that inherits
	 * its status is shown only when attachment pages are on, its direct parent is trashed, and that parent was not a draft before the trash.
	 *
	 * @param string                  $type          Post type.
	 * @param string                  $status        Post status.
	 * @param string                  $parent_status The status of the child's direct parent as read in the walk, or '' for the post itself.
	 * @param int                     $parent_id     The ID of the child's direct parent.
	 * @param bool                    $attachments   Whether attachment pages are on.
	 * @param array<int, string|null> $markers       The trash markers this walk has read, by parent ID (see walk()). Filled here.
	 * @return bool
	 */
	private static function is_shown( string $type, string $status, string $parent_status, int $parent_id, bool $attachments, array &$markers ): bool {
		if ( 'attachment' === $type && 'inherit' === $status ) {
			if ( ! $attachments || 'trash' !== $parent_status ) {
				return false;
			}

			// The attachment inherits the status its trashed parent had before the trash (core gives it 'draft' under a draft). Only a
			// parent that was not a draft keeps its attachment page reachable. A missing or unreadable value counts as shown.
			if ( ! array_key_exists( $parent_id, $markers ) ) {
				$markers[ $parent_id ] = self::trashed_status( $parent_id );
			}
			$before = $markers[ $parent_id ];

			return null === $before || ! in_array( $before, self::DRAFT_LIKE_STATUSES, true );
		}

		return self::is_live( $type, $status, $attachments );
	}

	/**
	 * The status a post had before it was trashed, from the trash marker core keeps (_wp_trash_meta_status), read with a checked
	 * query and never from a cache. Null when the marker is missing or cannot be read.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	private static function trashed_status( int $post_id ): ?string {
		global $wpdb;

		// The lowest meta_id is core's marker when a duplicate exists, so the order is fixed (ORDER BY) before the LIMIT.
		$sql  = "SELECT /* steadhand:trash_marker */ meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name; both values go through prepare().
		$rows = CheckedRead::rows( $wpdb->prepare( $sql, $post_id, self::CORE_STATUS_META ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared on the line above.

		if ( null === $rows || array() === $rows ) {
			return null;
		}

		return (string) $rows[0]['meta_value'];
	}

	/**
	 * Whether a child with this type and status has a live address (see has_live_children()).
	 *
	 * @param string $type        Post type.
	 * @param string $status      Post status.
	 * @param bool   $attachments Whether attachment pages are on.
	 * @return bool
	 */
	private static function is_live( string $type, string $status, bool $attachments ): bool {
		if ( 'attachment' === $type && 'inherit' === $status ) {
			return $attachments;
		}

		return ! in_array( $status, self::NOT_LIVE_STATUSES, true );
	}

	/**
	 * The children of the given parents, of any type except revisions: ID, post type and status, at most $limit rows, in ID order. Read
	 * from the table itself, uncached, so a post cached by an earlier call is not used.
	 *
	 * A failed read returns null, never an empty list: the read goes through CheckedRead::rows(), which checks query()'s return value and
	 * last_error, because get_results() would return an earlier query's rows, or an empty list, on a failure that sets no error.
	 *
	 * @param int[] $parents The parent IDs, at most CHUNK of them.
	 * @param int   $limit   The most rows to return. At least 1.
	 * @return array<int, array{ID: string, post_type: string, post_status: string, post_parent: string}>|null The rows, or null when the query failed.
	 */
	private static function children_rows( array $parents, int $limit ): ?array {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $parents ), '%d' ) );
		$sql          = "SELECT ID, post_type, post_status, post_parent FROM {$wpdb->posts} WHERE post_parent IN ($placeholders) AND post_type <> %s ORDER BY ID LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, and one %d placeholder per parent ID.

		// The walk reads the table itself, so no filter or cache can hide a child; only four columns are read (the parent is needed by the visibility rule, shown_through_descendants()).
		return CheckedRead::rows(
			$wpdb->prepare( $sql, ...array_merge( array_map( 'intval', $parents ), array( 'revision', $limit ) ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is built above from core's table name and one %d placeholder per parent ID; every value goes through prepare().
		);
	}

	/**
	 * Whether the post is in the sticky_posts option. Core removes a post from it when the post is trashed, and does not put it back
	 * on a restore, so Steadhand refuses to trash a sticky post.
	 *
	 * This is the permission layer's read: get_option() only, served from the options cache. The writer's check, blocker(), also reads
	 * the stored row and refuses when it cannot be read (PostWriter::move_to_trash()).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_sticky( int $post_id ): bool {
		if ( $post_id < 1 ) {
			return false;
		}

		$stickies = get_option( 'sticky_posts', array() );

		return is_array( $stickies ) && in_array( $post_id, array_map( 'intval', $stickies ), true );
	}

	/**
	 * The stored rows of the five FRESH_OPTIONS, read straight from the options table with a checked read. Each option name maps to the
	 * list of values its rows hold, one string per row in row order (a NULL value is read as ''). An option with no row is absent from the
	 * map, which is not a failure: get_option() gives its default for it.
	 *
	 * Option names are trimmed and compare case-insensitively, as MySQL's IN does and as core's own read does, so a row whose name differs only in case is
	 * read under the canonical name. More than one row for a name is not a failure: every row is kept, and each one counts (see blocker()).
	 *
	 * Null when the read did not run cleanly, or when a row does not have the shape of an option row: both columns, an option_name that is
	 * a string and one of FRESH_OPTIONS in some case, and an option_value that is a string or NULL. A query filter that swaps the statement
	 * for another one, with other columns or other names, is therefore a failure. Reads only; uncached.
	 *
	 * @return array<string, string[]>|null
	 */
	private static function stored_options(): ?array {
		global $wpdb;

		$names        = self::FRESH_OPTIONS;
		$placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$sql          = "SELECT /* steadhand:trash_options */ option_name, option_value FROM {$wpdb->options} WHERE option_name IN ( $placeholders )"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, and one %s placeholder per option name.

		$rows = CheckedRead::rows( $wpdb->prepare( $sql, ...$names ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is built above from core's table name and one %s placeholder per option name; every name goes through prepare().
		$wpdb->flush();

		if ( null === $rows ) {
			return null;
		}

		$stored = array();
		foreach ( $rows as $row ) {
			if ( ! array_key_exists( 'option_name', $row ) || ! array_key_exists( 'option_value', $row ) ) {
				return null;
			}

			$name  = $row['option_name'];
			$value = $row['option_value'];
			if ( ! is_string( $name ) ) {
				return null;
			}

			$canonical = strtolower( trim( $name ) );
			if ( ! in_array( $canonical, $names, true ) ) {
				return null;
			}

			if ( null === $value ) {
				$value = '';
			} elseif ( ! is_string( $value ) ) {
				return null;
			}

			$stored[ $canonical ][] = $value;
		}

		return $stored;
	}

	/**
	 * The value a stored option row holds, decoded the way core's maybe_unserialize() decodes it: a serialized string is unserialized, any
	 * other string is returned as it is. Objects are not instantiated: allowed_classes is false, so an object of a real class comes back as
	 * __PHP_Incomplete_Class and its __wakeup() or __unserialize() never runs. A value that does not unserialize gives false, as core's does.
	 *
	 * @param string $raw The stored string.
	 * @return mixed
	 */
	private static function decode_stored( string $raw ): mixed {
		if ( is_serialized( $raw ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Core's maybe_unserialize() does the same: a corrupt value is false, not a warning. allowed_classes is false, so no object of a real class is made.
			return @unserialize( trim( $raw ), array( 'allowed_classes' => false ) );
		}

		return $raw;
	}

	/**
	 * The post IDs one stored option names, one per row. Each row's value is decoded (see decode_stored()) and read as a post ID by
	 * stored_id_value().
	 *
	 * @param array<string, string[]> $stored Rows from stored_options().
	 * @param string                  $name   Option name.
	 * @return int[]
	 */
	private static function stored_ids( array $stored, string $name ): array {
		$ids = array();
		foreach ( $stored[ $name ] ?? array() as $raw ) {
			$ids[] = self::stored_id_value( self::decode_stored( $raw ) );
		}

		return $ids;
	}

	/**
	 * A decoded option value as a post ID, the way get_option() casts it: an int for a scalar value (a digit string, " 12", "12abc" and a
	 * float or a boolean all cast), and 0 for anything else. So an array, an object or null names no post, and an array cannot cast to 1.
	 *
	 * @param mixed $value The decoded value.
	 */
	private static function stored_id_value( mixed $value ): int {
		return is_scalar( $value ) ? (int) $value : 0;
	}

	/**
	 * The post IDs in every stored sticky_posts row. A row decodes to a list (see decode_stored()); each scalar entry is read as an ID with
	 * (int), the same cast core's sticky rule applies with array_map( 'intval' ). A non-scalar entry is skipped, and a row that does not
	 * decode to an array gives no IDs.
	 *
	 * @param array<string, string[]> $stored Rows from stored_options().
	 * @return int[]
	 */
	private static function stored_sticky_ids( array $stored ): array {
		$ids = array();
		foreach ( $stored['sticky_posts'] ?? array() as $raw ) {
			$value = self::decode_stored( $raw );
			if ( ! is_array( $value ) ) {
				continue;
			}

			foreach ( $value as $entry ) {
				if ( is_scalar( $entry ) ) {
					$ids[] = (int) $entry;
				}
			}
		}

		return $ids;
	}

	/**
	 * Whether any stored wp_attachment_pages_enabled row turns attachment pages on, read as core reads it: the decoded value's truth.
	 * Off are '', '0', 'i:0;', 'b:0;', 'd:0;', 'a:0:{}', 'N;' and 's:1:"0";' (and NULL, which is read as ''). An object is on, as
	 * every object is true. A missing row is off from that source.
	 *
	 * @param array<string, string[]> $stored Rows from stored_options().
	 */
	private static function attachments_on_stored( array $stored ): bool {
		foreach ( $stored['wp_attachment_pages_enabled'] ?? array() as $raw ) {
			$value = self::decode_stored( $raw );
			if ( (bool) $value ) {
				return true;
			}
		}

		return false;
	}
}
