<?php
/**
 * Read-only rules about the trash: whether this agent trashed a post and that trash is still the current one, whether a post is one
 * of the site's protected pages, and whether a post is sticky. Reads only; every write is in PostWriter.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Pipeline;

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
		$post = FreshPost::read( $post_id );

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
	 * The reason a post is one of the site's protected pages, or null. The front page is protected whenever the page_on_front option
	 * holds a positive ID, whatever show_on_front says: core resets page_on_front to 0 when that page is trashed, so the saved
	 * selection would be lost. The posts page and the privacy policy page are protected by their own options.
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
	 * The statuses a live post has: a published, scheduled or private post, whose address a visitor can use.
	 *
	 * @var string[]
	 */
	private const LIVE_STATUSES = array( 'publish', 'future', 'private' );

	/**
	 * Whether a post has a live descendant: a child, grandchild and so on, of the same post type, in a live status, or, when attachment
	 * pages are on, an attachment whose page URL is built from the post's own (core builds it from the parent's permalink, see
	 * get_attachment_link()). With attachment pages off, an attachment's URL is the uploads file, which does not depend on the
	 * parent. Attachments are counted at every level, so one under a draft child is counted too.
	 *
	 * It walks level by level. At each level it asks the database, by ID only, for a live post and, when attachment pages are on,
	 * for an attachment, and stops at the first one it finds. Otherwise it reads the children that are not in the trash, which form
	 * the next level. A walk that would visit more than MAX_DESCENDANTS posts returns true, so the caller refuses. No cached post is
	 * used. Reads only.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool True when a live descendant exists, or when the tree is too large to check.
	 */
	public static function has_live_children( \WP_Post $post ): bool {
		$type        = (string) $post->post_type;
		$frontier    = array( (int) $post->ID );
		$visited     = 0;
		$attachments = (bool) get_option( 'wp_attachment_pages_enabled' );
		$statuses    = array_values( array_diff( get_post_stati(), array( 'trash' ) ) );

		while ( array() !== $frontier ) {
			if ( array() !== self::child_ids( $type, $frontier, array( 'post_status' => self::LIVE_STATUSES ), 1 ) ) {
				return true;
			}

			if ( $attachments && array() !== self::child_ids( 'attachment', $frontier, array( 'post_status' => 'inherit' ), 1 ) ) {
				return true;
			}

			$next     = self::child_ids( $type, $frontier, array( 'post_status' => $statuses ), self::MAX_DESCENDANTS + 1 - $visited );
			$visited += count( $next );
			if ( $visited > self::MAX_DESCENDANTS ) {
				return true;
			}

			$frontier = $next;
		}

		return false;
	}

	/**
	 * The IDs of the children, of the given type, of the given parents, that match a query. At most $limit of them, and no cached post is used.
	 *
	 * @param string $type    The post type to query.
	 * @param int[]  $parents The parent IDs.
	 * @param array  $query   Query arguments that differ from the defaults.
	 * @param int    $limit   The most IDs to return.
	 * @return int[]
	 */
	private static function child_ids( string $type, array $parents, array $query, int $limit ): array {
		$found = new \WP_Query(
			array_merge(
				array(
					'post_type'              => $type,
					'post_parent__in'        => $parents,
					'posts_per_page'         => $limit,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'ignore_sticky_posts'    => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				),
				$query
			)
		);

		return array_map( 'intval', $found->posts );
	}

	/**
	 * Whether the post is in the sticky_posts option. Core removes a post from it when the post is trashed, and does not put it back
	 * on a restore, so Steadhand refuses to trash a sticky post.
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
}
