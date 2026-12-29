<?php
/**
 * The one place Steadhand drops a cached post before an object check or a read check (forget(), which fires no action), and the one
 * place that makes a post fresh after an allowed check (refresh(), which fires clean_post_cache()). It also holds the confirmed reads.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Pipeline;

use Steadhand\Log\CheckedRead;

defined( 'ABSPATH' ) || exit;

/**
 * A post read through the object cache can be stale: another request, or a scheduled publish, may have changed the row
 * since the cache was filled. So the pipeline drops each post an object check names from the cache (forget()) before the check,
 * and the check decides on the stored row. Only an allowed call makes the post fresh with clean_post_cache() (refresh()), before
 * the write that follows, so a refused call cleans nothing and bumps no last-changed value. WordPress's
 * wp_suspend_cache_invalidation() turns clean_post_cache() into a no-op, so while it is on nothing can be made fresh and nothing
 * can be dropped, and the checks refuse instead (fail closed).
 *
 * The read checks compare the cached object with the stored row (checked_post()). When they match, the cached object is used.
 * When the row is read cleanly and they differ, the post is built from the stored row, and the cache is not changed. A row that
 * cannot be read refuses the post. No read here fires clean_post_cache(); forget() drops the object and meta entries with no action fired.
 */
final class FreshPost {

	/** Outcomes of outcome(): the row cannot be read or is not the post's, it matches, or it differs. */
	private const UNREADABLE = 'unreadable';
	private const MATCHES    = 'matches';
	private const DIFFERS    = 'differs';

	/**
	 * Every column of core's posts table, in its schema order (wp-admin/includes/schema.php).
	 */
	private const POST_COLUMNS = array(
		'ID',
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_content',
		'post_title',
		'post_excerpt',
		'post_status',
		'comment_status',
		'ping_status',
		'post_password',
		'post_name',
		'to_ping',
		'pinged',
		'post_modified',
		'post_modified_gmt',
		'post_content_filtered',
		'post_parent',
		'guid',
		'menu_order',
		'post_type',
		'post_mime_type',
		'comment_count',
	);

	/**
	 * The columns a light confirmation reads: the ones the post rules decide on, and the modified date and password.
	 */
	private const CHECK_COLUMNS = array( 'ID', 'post_type', 'post_status', 'post_parent', 'post_author', 'post_modified_gmt', 'post_password' );

	/**
	 * The most post IDs one with_rows() batch reads. A longer list runs without a batch, and every row is confirmed as before.
	 */
	private const BATCH_CAP = 200;

	/**
	 * The rows of the batch that is running, keyed by post ID, or null outside one. Each entry holds the row the batch read for
	 * the ID (null when the ID has no row), whether that row is whole (every core column) or only the light set, and the table
	 * name the batch read from ($wpdb->posts at batch time).
	 *
	 * @var array<int, array{whole: bool, row: array<string, mixed>|null, table: string}>|null
	 */
	private static ?array $memo = null;

	/**
	 * The memos of the enclosing with_rows() calls, outermost first, while a nested batch runs. A nested with_rows() pushes the
	 * memo it found and pops it back in its finally. refresh() clears an ID in every level, so a row that a nested batch
	 * refreshed is read again when the outer batch reaches it.
	 *
	 * @var array<int, array<int, array{whole: bool, row: array<string, mixed>|null, table: string}>|null>
	 */
	private static array $outer = array();

	/**
	 * Whether with_rows() batches. A test turns it off through reflection, to compare a result with and without the batch. It is
	 * not an extension point.
	 *
	 * @var bool
	 */
	private static bool $batching = true;

	/**
	 * Whether core's cache invalidation is suspended, so that clean_post_cache() does nothing.
	 *
	 * @return bool
	 */
	public static function suspended(): bool {
		// Core keeps wp_suspend_cache_invalidation()'s flag in this global. It is read here and never written.
		return (bool) ( $GLOBALS['_wp_suspend_cache_invalidation'] ?? false );
	}

	/**
	 * Makes each of the given posts fresh, so the next read of it (its object and its meta) goes to the database. A call with no
	 * post IDs needs nothing and is always true.
	 *
	 * Each ID is cleaned by clean_post_cache() first, as it always has. That function resolves the ID through get_post(), so an
	 * entry under the ID that holds another post's object makes it clean that other post, and the foreign object stays in place.
	 * So the ID's own object and meta entries are deleted after it: the next read of the ID then goes to the database.
	 *
	 * @param int[] $post_ids Post IDs. Values that are not positive are ignored.
	 * @return bool False when the posts cannot be made fresh, because the cache is suspended. Nothing is decided on them then.
	 */
	public static function refresh( array $post_ids ): bool {
		$ids = self::ids_of( $post_ids );
		if ( array() === $ids ) {
			return true;
		}

		self::forget_rows( $ids );

		if ( self::suspended() ) {
			return false;
		}

		foreach ( $ids as $id ) {
			clean_post_cache( $id );
			wp_cache_delete( $id, 'posts' );
			wp_cache_delete( $id, 'post_meta' );
		}

		return true;
	}

	/**
	 * Drops the cached objects and meta of each of the given posts, without core's clean_post_cache(), so that the next read of each goes
	 * to the database. A read-only call that must confirm a list of posts uses this (a gallery's images), where refresh() would fire
	 * clean_post_cache() for every one and change the posts' last-changed value. Each ID's object and meta entries are deleted, and
	 * nothing else is done: no action fires and no last-changed value changes. An ID's post is then read again, so an object that
	 * another post left under that ID is not used.
	 *
	 * The same ID filtering and batch-memo clearing as refresh() apply, and so does the refusal: when the cache invalidation is
	 * suspended the posts are not forgotten, and the result is false. A call with no post IDs needs nothing and is true.
	 *
	 * @internal Steadhand's own read checks. Not an extension point; it is not in docs/HOOKS.md and may change without notice.
	 *
	 * @param int[] $post_ids Post IDs. Values that are not positive are ignored.
	 * @return bool False when the cache invalidation is suspended, so nothing is forgotten. Nothing is decided on the posts then.
	 */
	public static function forget( array $post_ids ): bool {
		$ids = self::ids_of( $post_ids );
		if ( array() === $ids ) {
			return true;
		}

		self::forget_rows( $ids );

		if ( self::suspended() ) {
			return false;
		}

		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'posts' );
			wp_cache_delete( $id, 'post_meta' );
		}

		return true;
	}

	/**
	 * The distinct positive post IDs of a list, in the order given.
	 *
	 * @param array<mixed> $post_ids Post IDs.
	 * @return int[]
	 */
	private static function ids_of( array $post_ids ): array {
		$ids = array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => $id > 0 ) );

		return array_values( $ids );
	}

	/**
	 * Clears the batch rows of the given IDs, in the running batch and in every enclosing one (with_rows() keeps those in $outer), so
	 * that a row a batch read for one of these posts is no longer used for them. Called before anything is forgotten or cleaned.
	 *
	 * @param int[] $ids Distinct positive post IDs.
	 */
	private static function forget_rows( array $ids ): void {
		foreach ( $ids as $id ) {
			unset( self::$memo[ $id ] );
			foreach ( array_keys( self::$outer ) as $level ) {
				unset( self::$outer[ $level ][ $id ] );
			}
		}
	}

	/**
	 * Reads the stored row of a post with a checked read, and compares the object with it. The light read (CHECK_COLUMNS) or,
	 * with $whole, the whole read (POST_COLUMNS) is used. The row must be exactly one row under the post's ID, and hold every
	 * required column as a string or an int. Each required column must then be a scalar property of the object with the same
	 * value as the row, compared as strings. The other columns of the row are not compared.
	 *
	 * @param \WP_Post $post  Post object.
	 * @param bool     $whole Whether to read every core column, or only CHECK_COLUMNS.
	 * @return string One of UNREADABLE (the row cannot be read or is not the post's), MATCHES, or DIFFERS.
	 */
	private static function outcome( \WP_Post $post, bool $whole ): string {
		global $wpdb;

		$id = (int) $post->ID;
		if ( $whole ) {
			$required = self::POST_COLUMNS;
			$prepared = $wpdb->prepare( "SELECT /* steadhand:post_row */ * FROM $wpdb->posts WHERE ID = %d", $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.
		} else {
			$required = self::CHECK_COLUMNS;
			$prepared = $wpdb->prepare( "SELECT /* steadhand:post_check */ ID, post_type, post_status, post_parent, post_author, post_modified_gmt, post_password FROM $wpdb->posts WHERE ID = %d", $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.
		}

		// A batch row that is "no row" (array()) refuses here, as the database's own empty answer does. A query filter can shorten
		// the batch, so a missing batch row is not proof that the post is gone; refusing is the stricter answer, and the row is not
		// guessed at. The batch is never taken as "matches" for a row it did not return.
		$rows = self::memoised_rows( $id, $whole ) ?? CheckedRead::rows( $prepared );
		if ( null === $rows || 1 !== count( $rows ) ) {
			return self::UNREADABLE;
		}

		$row = $rows[0];
		if ( ! isset( $row['ID'] ) || (int) $row['ID'] !== $id ) {
			return self::UNREADABLE;
		}

		foreach ( $required as $column ) {
			if ( ! array_key_exists( $column, $row ) || ( ! is_string( $row[ $column ] ) && ! is_int( $row[ $column ] ) ) ) {
				return self::UNREADABLE;
			}
		}

		foreach ( $required as $column ) {
			if ( ! property_exists( $post, $column ) || ! is_scalar( $post->{$column} ) || (string) $post->{$column} !== (string) $row[ $column ] ) {
				return self::DIFFERS;
			}
		}

		return self::MATCHES;
	}

	/**
	 * The stored post, built from its whole row: only core's columns, as core builds a post object. Null when the row cannot be
	 * read, is not exactly one row, does not hold the post's ID, or lacks a core column. Nothing is cached or cleaned.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Post|null
	 */
	private static function stored_post( int $post_id ): ?\WP_Post {
		global $wpdb;

		// Only a whole row from a batch can stand for this read; a light row cannot (memoised_rows()). A batch "no row" (array())
		// returns null here, as an empty database answer does: the post is refused, never built from nothing.
		$rows = self::memoised_rows( $post_id, true ) ?? CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:post_row */ * FROM $wpdb->posts WHERE ID = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.
		if ( null === $rows || 1 !== count( $rows ) ) {
			return null;
		}

		$row  = $rows[0];
		$core = array();
		foreach ( self::POST_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $row ) || ( ! is_string( $row[ $column ] ) && ! is_int( $row[ $column ] ) ) ) {
				return null;
			}
			$core[ $column ] = $row[ $column ];
		}

		if ( (int) $core['ID'] !== $post_id ) {
			return null;
		}

		return new \WP_Post( sanitize_post( (object) $core, 'raw' ) );
	}

	/**
	 * Whether a post object matches the stored row of its ID: the light check (CHECK_COLUMNS) or, with $whole, every core column
	 * (POST_COLUMNS). A row that cannot be read, or an object that does not match, is false. Nothing is written and the object
	 * cache is not touched.
	 *
	 * @param \WP_Post $post  Post object to confirm.
	 * @param bool     $whole Whether to confirm every core column (for the write paths), or only the light set.
	 * @return bool
	 */
	public static function confirmed( \WP_Post $post, bool $whole = false ): bool {
		return self::MATCHES === self::outcome( $post, $whole );
	}

	/**
	 * The post of an ID for the read checks. The cached object is used when its columns match the stored row. When the row is read
	 * cleanly and they differ, the post is built from the stored row, and the cache is not changed. Null when the post does not exist,
	 * or when its row cannot be read or is not the post's.
	 *
	 * With $whole false only the light columns (CHECK_COLUMNS) are compared, which is enough to decide the post's type, status and
	 * parent. A display read of the post's text passes $whole true, so a cached title or content that differs from the row is not shown.
	 *
	 * Nothing is decided here on the post's type, status or parent; the callers do that on the returned object.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $whole   Whether to compare every core column (POST_COLUMNS), or only CHECK_COLUMNS.
	 * @return \WP_Post|null
	 */
	public static function checked_post( int $post_id, bool $whole = false ): ?\WP_Post {
		if ( $post_id < 1 ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || (int) $post->ID !== $post_id ) {
			return null;
		}

		$outcome = self::outcome( $post, $whole );
		if ( self::MATCHES === $outcome ) {
			return $post;
		}

		return self::UNREADABLE === $outcome ? null : self::stored_post( $post_id );
	}

	/**
	 * Returns the post of an ID from the object cache, when the object is confirmed against the stored row (confirmed()). Null when
	 * the post does not exist, when its object does not match the stored row, or when the row cannot be read. Nothing is refreshed
	 * and no cache entry is changed: a read that does not match is refused.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $whole   Whether to confirm every core column (see confirmed()).
	 * @return \WP_Post|null
	 */
	public static function confirmed_post( int $post_id, bool $whole = false ): ?\WP_Post {
		if ( $post_id < 1 ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || (int) $post->ID !== $post_id ) {
			return null;
		}

		return self::confirmed( $post, $whole ) ? $post : null;
	}

	/**
	 * Reads a post from the database, not from the object cache, and confirms every core column of it against the stored row.
	 * Null when the post cannot be read fresh (the cache is suspended), does not exist, or does not match its row. Callers that
	 * need the row's trash or type rules check those on the returned post.
	 *
	 * This fires clean_post_cache() for the post. It is for the write paths, after an access decision has allowed the call. A
	 * read that takes part in an access decision uses read_for_check() instead, so a refused caller leaves nothing behind.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Post|null
	 */
	public static function read( int $post_id ): ?\WP_Post {
		if ( $post_id < 1 || ! self::refresh( array( $post_id ) ) ) {
			return null;
		}

		return self::confirmed_post( $post_id, true );
	}

	/**
	 * Reads a post for an access decision, from the database and confirmed against its stored row (every core column), without
	 * firing clean_post_cache(). The cached object of the post is dropped first (forget()), so the object is read from the database
	 * and the decision is made on the stored row. Nothing else changes: no action fires and the last-changed value is left alone.
	 * Null when the cache invalidation is suspended, the post does not exist, or its row cannot be read or is not the post's.
	 *
	 * Used by the reads that run inside an object check (before the access decision), so that a call the check refuses does not
	 * clean the cache of a post the caller may not reach. A write made after an allowed check still uses read() or refresh().
	 *
	 * @internal Steadhand's own access checks. Not an extension point; it is not in docs/HOOKS.md and may change without notice.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Post|null
	 */
	public static function read_for_check( int $post_id ): ?\WP_Post {
		if ( $post_id < 1 || ! self::forget( array( $post_id ) ) ) {
			return null;
		}

		return self::confirmed_post( $post_id, true );
	}

	/**
	 * Runs $work with the stored rows of the given posts read in one checked statement. Each confirmation inside $work (outcome(), and
	 * the parent read of MediaReader::parent_permits()) then takes its row from that batch, not from a statement of its own. The rows
	 * are read once, when $work starts, so a row is confirmed against the database as it was then, within this request (SPEC §14.1).
	 * Nothing is kept after $work returns, also when it throws, and a nested call restores the state its caller had.
	 *
	 * No batch is read, and $work runs with none, when the list has no positive IDs or more than BATCH_CAP of them, when the batch
	 * read does not run cleanly (each confirmation then reads its own row, so a failed read is judged row by row, as before), or while
	 * a write call is on the stack (Pipeline::in_write_call()). $work must not write: a write made inside $work from a read would
	 * leave the other rows stale, and memoised_rows() ignores the batch under any write call anyway. Only read callbacks use this.
	 *
	 * A nested call keeps the enclosing batch's memo in $outer, and refresh() clears an ID at every level.
	 *
	 * @internal Steadhand's own list reads. Not an extension point; it is not in docs/HOOKS.md and may change without notice.
	 *
	 * @param int[]    $post_ids Post IDs. Values that are not positive integers are ignored.
	 * @param bool     $whole    Whether the batch reads every core column (POST_COLUMNS), or only CHECK_COLUMNS.
	 * @param callable $work     The work to run.
	 * @return mixed What $work returns.
	 */
	public static function with_rows( array $post_ids, bool $whole, callable $work ): mixed {
		self::$outer[] = self::$memo;
		self::$memo    = null;

		try {
			$ids = self::batch_ids( $post_ids );
			if ( self::$batching && array() !== $ids && ! Pipeline::in_write_call() ) {
				self::$memo = self::batch_read( $ids, $whole );
			}

			return $work();
		} finally {
			self::$memo = array_pop( self::$outer );
		}
	}

	/**
	 * The stored rows of a post as the running batch read them, in the shape of CheckedRead::rows(): array() when the batch recorded
	 * no row for the ID, a list of one row when it found one. Null when no batch row can stand for the read: there is no batch, a
	 * write call is on the stack, the batch was read from another table than $wpdb->posts now names, the ID was not in the batch or
	 * its rows were not attributable, or a light row was asked for a whole read. The caller then reads the row itself, as it always has.
	 *
	 * An empty array is a recorded "no row", and every caller must treat it as not known or as refused, never as "the post does not
	 * exist": parent_permits() reads the parent itself when it gets array() (a query filter can shorten the batch, so a missing row
	 * here proves nothing), and outcome() and stored_post() refuse on it.
	 *
	 * @internal Steadhand's own list reads. Not an extension point; it is not in docs/HOOKS.md and may change without notice.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $whole   Whether the read needs every core column.
	 * @return array<int, array<string, mixed>>|null
	 */
	public static function memoised_rows( int $post_id, bool $whole ): ?array {
		global $wpdb;

		if ( null === self::$memo || Pipeline::in_write_call() ) {
			return null;
		}

		$entry = self::$memo[ $post_id ] ?? null;
		if ( null === $entry || ( $whole && ! $entry['whole'] ) || $entry['table'] !== $wpdb->posts ) {
			return null;
		}

		return null === $entry['row'] ? array() : array( $entry['row'] );
	}

	/**
	 * The distinct positive integer IDs of a batch, in the order given. An empty list when there are more than BATCH_CAP of them, so
	 * that a long list runs without a batch.
	 *
	 * @param array<mixed> $post_ids Post IDs.
	 * @return int[]
	 */
	private static function batch_ids( array $post_ids ): array {
		$ids = array();
		foreach ( $post_ids as $id ) {
			if ( is_int( $id ) && $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		return count( $ids ) > self::BATCH_CAP ? array() : array_values( $ids );
	}

	/**
	 * Reads the rows of the IDs in one checked statement. Null when the read does not run cleanly, or when a row cannot be matched to
	 * one of the IDs (then no batch is used). An ID with no row is recorded with a null row. An ID with two rows is left out, so its
	 * confirmation reads its own rows as before.
	 *
	 * @param int[] $ids   Distinct positive post IDs.
	 * @param bool  $whole Whether to select every core column.
	 * @return array<int, array{whole: bool, row: array<string, mixed>|null, table: string}>|null
	 */
	private static function batch_read( array $ids, bool $whole ): ?array {
		global $wpdb;

		$columns      = $whole ? '*' : implode( ', ', self::CHECK_COLUMNS );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$prepared     = $wpdb->prepare( "SELECT /* steadhand:post_rows */ $columns FROM $wpdb->posts WHERE ID IN ($placeholders)", ...$ids ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Core's table name and the column names are constants; one %d placeholder per ID, and every value is bound by prepare().

		$rows = CheckedRead::rows( $prepared );
		if ( null === $rows ) {
			return null;
		}

		$wanted = array_flip( $ids );
		$by_id  = array();
		foreach ( $rows as $row ) {
			$row_id = isset( $row['ID'] ) && is_scalar( $row['ID'] ) ? (string) $row['ID'] : '';
			if ( ! ctype_digit( $row_id ) || ! isset( $wanted[ (int) $row_id ] ) ) {
				return null;
			}

			$by_id[ (int) $row_id ][] = $row;
		}

		$memo = array();
		foreach ( $ids as $id ) {
			$found = $by_id[ $id ] ?? array();
			if ( count( $found ) > 1 ) {
				continue;
			}

			$memo[ $id ] = array(
				'whole' => $whole,
				'row'   => $found[0] ?? null,
				'table' => $wpdb->posts,
			);
		}

		return $memo;
	}
}
