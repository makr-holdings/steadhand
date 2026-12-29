<?php
/**
 * Steadhand – Secure AI Agent Access for WordPress
 *
 * @package     Steadhand
 * @copyright   2026 MAKR Holdings LLC
 * @license     GPL-2.0-or-later
 * @link        https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Steadhand is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published
 * by the Free Software Foundation, either version 2 of the License, or (at your option) any later version.
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * A dynamic core/gallery (dynamicContent with core/attached-media) lists the images of the post it renders in. Its check, which the
 * get-rendered wrapper runs before core's gallery callback, makes the post fresh and then asks PostReader::readable_post() about it,
 * as the navigation check does. With the object cache invalidation suspended the post cannot be made fresh, so the gallery is refused.
 */
final class GetRenderedGalleryStoredRowTest extends MediaToolTestCase {

	private const TOOL_NAME = 'steadhand-get-rendered';
	private const GALLERY   = '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->';

	/**
	 * Skips the calling test when this WordPress version has no dynamic gallery.
	 */
	private function require_dynamic_gallery(): void {
		if ( ! function_exists( 'block_core_gallery_resolve_dynamic_source' ) || ! \WP_Block_Type_Registry::get_instance()->is_registered( 'core/gallery' ) ) {
			$this->markTestSkipped( 'This WordPress version has no dynamic gallery.' );
		}
	}

	/**
	 * Renders a page as the agent and returns its HTML.
	 *
	 * @param int $page Page ID.
	 */
	private function html_of( int $page ): string {
		return $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];
	}

	/**
	 * A paragraph that prints when the page renders, so a page that renders with its gallery refused is still seen to render.
	 *
	 * @param string $text Paragraph text.
	 */
	private function control_paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Runs $work and returns how many database statements ran while dynamic_gallery_refused() was on the call stack.
	 *
	 * @param callable $work The work to run.
	 */
	private function statements_in_the_gallery_check( callable $work ): int {
		$count   = 0;
		$counter = static function ( $query ) use ( &$count ) {
			if ( self::on_stack( 'dynamic_gallery_refused' ) ) {
				++$count;
			}

			return $query;
		};

		add_filter( 'query', $counter );
		try {
			$work();
		} finally {
			remove_filter( 'query', $counter );
		}

		return $count;
	}

	/**
	 * Whether a frame of the named function is on the call stack.
	 *
	 * @param string $name Function name.
	 */
	private static function on_stack( string $name ): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
			if ( ( $frame['function'] ?? '' ) === $name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Control: a top-level dynamic gallery renders the image attached to its page.
	 */
	public function test_a_dynamic_gallery_renders_the_image_attached_to_its_page(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();
		$page  = $this->admin_post( array( 'post_content' => self::GALLERY . "\n\n" . $this->control_paragraph( 'CONTROL-GALLERY-PLAIN' ) ) );
		$image = $this->image( $page );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'wp-image-' . $image, $html, 'Control: the gallery lists the attached image.' );
		$this->assertStringContainsString( 'CONTROL-GALLERY-PLAIN', $html );
	}

	/**
	 * A dynamic gallery is refused while the cache invalidation is suspended, because its post cannot be made fresh. The page still
	 * renders, and its paragraph is printed.
	 */
	public function test_a_dynamic_gallery_is_refused_while_cache_invalidation_is_suspended(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();
		$page  = $this->admin_post( array( 'post_content' => self::GALLERY . "\n\n" . $this->control_paragraph( 'CONTROL-GALLERY-SUSPENDED' ) ) );
		$image = $this->image( $page );

		$control = $this->html_of( $page );
		$this->assertStringContainsString( 'wp-image-' . $image, $control, 'Control: the gallery renders while the cache can be made fresh.' );

		wp_suspend_cache_invalidation( true );
		try {
			$html = $this->html_of( $page );
		} finally {
			wp_suspend_cache_invalidation( false );
		}

		$this->assertStringContainsString( 'CONTROL-GALLERY-SUSPENDED', $html, 'The page still renders while the invalidation is suspended.' );
		$this->assertStringNotContainsString( 'wp-image-' . $image, $html, 'The gallery is refused when its post cannot be made fresh.' );
	}

	/**
	 * Statement count for the gallery check of one dynamic gallery of one image, with the cache as the render leaves it. Six statements
	 * run while dynamic_gallery_refused() is on the stack:
	 * - two for the gallery's post: its object read from the table, once the refresh has cleared the cache entry, and its light
	 *   confirmation (post_check);
	 * - one for core's list of the image IDs (a WP_Query on the post's attachments);
	 * - two for the image's forget-and-prime (FreshPost::forget() and _prime_post_caches()): one read of the image's posts row and
	 *   one read of its post meta, so core's per-image reads come from the cache;
	 * - one for the batch read of the stored rows of the image and the gallery's post.
	 * Before this check confirmed the whole row, the image had one read after its refresh and no meta read; the count rose by one.
	 */
	public function test_the_gallery_check_runs_six_statements_for_a_gallery_of_one_image(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();
		$page = $this->admin_post( array( 'post_content' => self::GALLERY ) );
		$this->image( $page );

		$inside = $this->statements_in_the_gallery_check( fn() => $this->html_of( $page ) );

		$this->assertSame( 6, $inside, 'The gallery check runs two statements for the post, one for the list of images, two to prime the image, and one batch read of the rows.' );
	}

	/**
	 * The gallery check drops the gallery's own post and its images from the cache with forget(), which fires no clean_post_cache(), so
	 * a read of a gallery fires none for any post. Two images are listed, so a per-image clean would show.
	 */
	public function test_the_gallery_check_fires_no_clean_post_cache_for_the_gallery_post_or_its_images(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();
		$page = $this->admin_post( array( 'post_content' => self::GALLERY ) );
		$this->image( $page );
		$this->image( $page );

		$cleaned  = array();
		$listener = static function ( $post_id ) use ( &$cleaned ): void {
			$cleaned[] = (int) $post_id;
		};
		add_action( 'clean_post_cache', $listener );
		try {
			$this->html_of( $page );
		} finally {
			remove_action( 'clean_post_cache', $listener );
		}

		$this->assertSame( array(), $cleaned, 'A gallery read fires no clean_post_cache(), for the gallery\'s own post or for its images.' );
	}
}
