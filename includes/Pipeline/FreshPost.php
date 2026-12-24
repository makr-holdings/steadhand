<?php
/**
 * The one place Steadhand makes a cached post fresh before a write, and the one place that knows when it cannot.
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
 * The read checks use the cached object and do not clean the cache. The object is confirmed against the stored row with a
 * checked read (confirmed()), and a post whose object does not match its stored row, or whose row cannot be read, is refused.
 */
final class FreshPost {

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
	 * Makes each of the given posts fresh, so the next read of it goes to the database. A call with no post IDs needs nothing and
	 * is always true.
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
		}

		return true;
	}

	/**
	 * Whether a post object matches the stored row of its ID. The row is read with a checked read: exactly one row, under the
	 * post's ID, that holds every required column, with string or int values. Each required column must be a scalar property of
	 * the object with the same value as the row, compared as strings. The other columns of the row are not compared.
	 *
	 * The required columns are the five post rules' columns, the modified date and the password (CHECK_COLUMNS), or with $whole
	 * every core column of the posts table (POST_COLUMNS).
	 *
	 * A failed read, a row count other than one, a row that is missing a required column or holds another ID, and a required
	 * column the object does not match all refuse the object. Nothing is written and the object cache is not touched.
	 *
	 * @param \WP_Post $post  Post object to confirm.
	 * @param bool     $whole Whether to confirm every core column (for the write paths), or only the light set (CHECK_COLUMNS).
	 * @return bool
	 */
	public static function confirmed( \WP_Post $post, bool $whole = false ): bool {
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
			return false;
		}

		$row = $rows[0];
		if ( ! isset( $row['ID'] ) || (int) $row['ID'] !== $id ) {
			return false;
		}

		foreach ( $required as $column ) {
			if ( ! array_key_exists( $column, $row ) ) {
				return false;
			}

			$value = $row[ $column ];
			if ( ! is_string( $value ) && ! is_int( $value ) ) {
				return false;
			}

			if ( ! property_exists( $post, $column ) || ! is_scalar( $post->{$column} ) || (string) $post->{$column} !== (string) $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the post of an ID from the object cache, when the object is confirmed against the stored row (confirmed()). Null when
	 * the post does not exist, when its object does not match the stored row, or when the row cannot be read. Nothing is refreshed
	 * and no cache entry is changed: a read that does not match is refused.
	 *
	 * Nothing is decided here on the post's type, status or parent; the callers do that on the returned object.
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
