<?php
/**
 * The one place Steadhand makes a cached post fresh before a write, and the one place that reads a post for a read check.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Pipeline;

use Steadhand\Log\CheckedRead;

defined( 'ABSPATH' ) || exit;

/**
 * A post read through the object cache can be stale: another request, or a scheduled publish, may have changed the row
 * since the cache was filled. The write paths make the post fresh first with clean_post_cache(), so that a write decides on
 * the stored row. WordPress's wp_suspend_cache_invalidation() turns clean_post_cache() into a no-op, so while it is on nothing
 * can be made fresh, and the write paths refuse instead (fail closed).
 *
 * The read checks compare the cached object with the stored row (checked_post()). When they match, the cached object is used.
 * When the row is read cleanly and they differ, the post is built from the stored row, and the cache is not changed. A row that
 * cannot be read refuses the post. Nothing here cleans the cache on a read.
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
		$ids = array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return true;
		}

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

		$rows = CheckedRead::rows( $prepared );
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

		$rows = CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:post_row */ * FROM $wpdb->posts WHERE ID = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.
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
	 * @param int $post_id Post ID.
	 * @return \WP_Post|null
	 */
	public static function read( int $post_id ): ?\WP_Post {
		if ( $post_id < 1 || ! self::refresh( array( $post_id ) ) ) {
			return null;
		}

		return self::confirmed_post( $post_id, true );
	}
}
