<?php
/**
 * The images and captions a dynamic core/gallery prints are the stored rows of its attachments, not the object cache's copies.
 *
 * Core lists the attachment IDs of the gallery with a WP_Query, then prints each image with wp_get_attachment_image() and its caption
 * from get_post(). Those per-attachment reads come from the object cache. dynamic_gallery_refused() therefore resolves the same IDs,
 * makes them fresh, and confirms each one with MediaReader::readable_attachment(); a gallery with an attachment that cannot be
 * confirmed is omitted. The cache entries here are replaced with objects the stored rows do not match (a caption the row does not
 * have, and another post's object), so a render that trusts the cache prints them.
 *
 * Each negative test renders the same page with a control paragraph, so an empty output cannot pass.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Covers the caption and object faults, the healthy controls, and a gallery whose attachment cannot be confirmed.
 */
final class GetRenderedGalleryImagesStoredRowTest extends MediaToolTestCase {

	use ReadFaults;

	private const TOOL_NAME = 'steadhand-get-rendered';
	private const GALLERY   = '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->';
	private const MARKER    = 'CACHED-CAPTION-NOT-IN-THE-ROW';

	/**
	 * Clears the query filters and cache entries this class added, so later reads are honest again.
	 */
	protected function tearDown(): void {
		$this->clear_faults();

		parent::tearDown();
	}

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
	 * A paragraph that prints when the page renders, so a page whose gallery is refused is still seen to render.
	 *
	 * @param string $text Paragraph text.
	 */
	private function control_paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * A published page holding a dynamic gallery and a control paragraph.
	 *
	 * @param string $control Control paragraph text.
	 */
	private function gallery_page( string $control ): int {
		return $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Gallery stored-row page',
				'post_content' => self::GALLERY . "\n\n" . $this->control_paragraph( $control ),
			)
		);
	}

	/**
	 * A cached copy of an attachment whose caption is not in its stored row.
	 *
	 * @param int $image Attachment ID.
	 */
	private function caption_only_in_cache( int $image ): void {
		$copy               = clone get_post( $image );
		$copy->post_excerpt = self::MARKER;

		$this->poison( $image, 'posts', $copy );
	}

	/**
	 * Control: a healthy gallery prints its image and the caption stored on it.
	 */
	public function test_control_a_healthy_gallery_prints_its_image_and_its_stored_caption(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();
		$page  = $this->gallery_page( 'CONTROL-HEALTHY-GALLERY' );
		$image = $this->image( $page, array( 'post_excerpt' => 'REAL-STORED-CAPTION' ) );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'wp-image-' . $image, $html, 'Control: the gallery lists its attached image.' );
		$this->assertStringContainsString( 'REAL-STORED-CAPTION', $html, 'Control: the caption of the stored row is printed.' );
		$this->assertStringContainsString( 'CONTROL-HEALTHY-GALLERY', $html );
	}

	/**
	 * A caption that only the object cache holds is not printed; the stored row's caption is.
	 */
	public function test_a_caption_the_stored_row_does_not_have_is_not_printed(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();
		$page  = $this->gallery_page( 'CONTROL-CACHED-CAPTION' );
		$image = $this->image( $page, array( 'post_excerpt' => 'REAL-STORED-CAPTION' ) );
		$this->html_of( $page );

		$this->caption_only_in_cache( $image );
		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'CONTROL-CACHED-CAPTION', $html, 'Control: the page still renders.' );
		$this->assertStringContainsString( 'wp-image-' . $image, $html, 'Control: the gallery still lists its image.' );
		$this->assertStringNotContainsString( self::MARKER, $html, 'A caption that the stored row does not have is not printed.' );
		$this->assertStringContainsString( 'REAL-STORED-CAPTION', $html, 'The stored row\'s caption is printed.' );
	}

	/**
	 * A cache entry under an attachment's ID that holds another post's object is not printed.
	 */
	public function test_another_posts_object_under_an_attachment_id_is_not_printed(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();
		$page    = $this->gallery_page( 'CONTROL-FOREIGN-OBJECT' );
		$image   = $this->image( $page, array( 'post_excerpt' => 'REAL-STORED-CAPTION' ) );
		$private = $this->admin_post(
			array(
				'post_status'  => 'private',
				'post_excerpt' => self::MARKER,
			)
		);
		$this->html_of( $page );

		// The private post's own fields, under the attachment's ID and type, so that core still prints an image for the entry.
		$foreign                 = clone get_post( $private );
		$foreign->ID             = $image;
		$foreign->post_type      = 'attachment';
		$foreign->post_mime_type = (string) get_post( $image )->post_mime_type;

		$this->poison( $image, 'posts', $foreign );
		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'CONTROL-FOREIGN-OBJECT', $html, 'Control: the page still renders.' );
		$this->assertStringContainsString( 'wp-image-' . $image, $html, 'Control: the gallery still lists its image.' );
		$this->assertStringNotContainsString( self::MARKER, $html, 'The caption of another post\'s object is not printed.' );
	}

	/**
	 * Renders a gallery whose object cache entry is refilled during the check, after the images were forgotten and primed. The refill
	 * happens when the batch read of the stored rows runs, so the object is not the one the refresh read. The refilled copy holds
	 * the caption (and, with $modified, another modified date) that the stored row does not have.
	 *
	 * @param bool $modified Whether the refilled copy's modified date differs from the row as well.
	 */
	private function render_with_refill_after_the_refresh( bool $modified ): string {
		$page  = $this->gallery_page( 'CONTROL-REFILLED' );
		$image = $this->image( $page, array( 'post_excerpt' => 'REAL-STORED-CAPTION' ) );
		$this->html_of( $page );

		$copy               = clone get_post( $image );
		$copy->post_excerpt = self::MARKER;
		if ( $modified ) {
			$copy->post_modified_gmt = '2001-01-01 00:00:00';
		}

		$refilled = false;
		$this->add_fault_hook(
			function ( $query ) use ( $image, $copy, &$refilled ) {
				if ( ! $refilled && str_contains( (string) $query, 'steadhand:post_rows' ) ) {
					$refilled = true;
					$this->poison( $image, 'posts', $copy );
				}

				return $query;
			}
		);

		$html = $this->html_of( $page );
		$this->assertTrue( $refilled, 'The refill must happen during the confirmation of the attachments.' );

		return $html;
	}

	/**
	 * A caption that the object cache gets back after the refresh is not printed, because the confirmation compares the whole stored row.
	 */
	public function test_a_caption_refilled_after_the_refresh_is_not_printed(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();

		$html = $this->render_with_refill_after_the_refresh( false );

		$this->assertStringContainsString( 'CONTROL-REFILLED', $html, 'The page still renders.' );
		$this->assertStringNotContainsString( self::MARKER, $html, 'A caption refilled after the refresh is not printed.' );
	}

	/**
	 * The same refill, with a modified date that differs from the row as well, is not printed either.
	 */
	public function test_a_refill_that_also_changes_the_modified_date_is_not_printed(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();

		$html = $this->render_with_refill_after_the_refresh( true );

		$this->assertStringContainsString( 'CONTROL-REFILLED', $html, 'The page still renders.' );
		$this->assertStringNotContainsString( self::MARKER, $html, 'A refilled object with a different modified date is not printed.' );
	}

	/**
	 * A gallery is omitted when one of the attachments it lists cannot be confirmed against its stored row. The batch read of the rows
	 * is blanked, and the row read of one attachment is blanked too, so that attachment cannot be confirmed; the other image is fine.
	 */
	public function test_a_gallery_is_refused_when_one_listed_attachment_cannot_be_confirmed(): void {
		$this->require_dynamic_gallery();
		$this->act_as_agent();
		$page    = $this->gallery_page( 'CONTROL-UNCONFIRMED' );
		$kept    = $this->image( $page );
		$blanked = $this->image( $page );

		$control = $this->html_of( $page );
		$this->assertStringContainsString( 'wp-image-' . $kept, $control, 'Control: the gallery renders while every attachment can be confirmed.' );
		$this->assertStringContainsString( 'wp-image-' . $blanked, $control, 'Control: the second image renders too.' );

		$count = 0;
		$this->add_fault_hook(
			static function ( $query ) use ( $blanked, &$count ) {
				$query = (string) $query;

				$batch    = str_contains( $query, 'steadhand:post_rows' );
				$one_read = str_contains( $query, 'steadhand:post_check' ) && str_contains( $query, "WHERE ID = $blanked" );
				if ( $batch || $one_read ) {
					++$count;

					return '';
				}

				return $query;
			}
		);

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'CONTROL-UNCONFIRMED', $html, 'The page still renders.' );
		$this->assertStringNotContainsString( 'wp-image-' . $kept, $html, 'The gallery is omitted, so the image that could be confirmed is not printed either.' );
		$this->assertStringNotContainsString( 'wp-image-' . $blanked, $html );
		$this->assertGreaterThan( 0, $count, 'The fault must reach the confirmation of the attachment.' );
	}
}
