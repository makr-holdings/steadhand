<?php
/**
 * The one place Steadhand makes a cached post fresh before it decides on it, and the one place that knows when it cannot.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Pipeline;

defined( 'ABSPATH' ) || exit;

/**
 * A post read through the object cache can be stale: another request, or a scheduled publish, may have changed the row
 * since the cache was filled. Every check that decides on a post, and every write that depends on one, makes the post
 * fresh first with clean_post_cache(). WordPress's wp_suspend_cache_invalidation() turns clean_post_cache() into a no-op,
 * so while it is on nothing can be made fresh, and the callers refuse instead (fail closed).
 */
final class FreshPost {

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
	 * Reads a post from the database, not from the object cache. Null when the post cannot be read fresh (the cache is suspended)
	 * or does not exist. A read that returns a row other than the post asked for is refused. Callers that need the row's trash or type rules check those on the returned post.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Post|null
	 */
	public static function read( int $post_id ): ?\WP_Post {
		if ( $post_id < 1 || ! self::refresh( array( $post_id ) ) ) {
			return null;
		}

		$post = get_post( $post_id );

		return $post instanceof \WP_Post && (int) $post->ID === $post_id ? $post : null;
	}
}
