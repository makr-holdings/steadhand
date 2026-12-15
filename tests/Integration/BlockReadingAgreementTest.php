<?php
/**
 * Block markup that WordPress's block tokeniser and Steadhand's scan read differently is refused by every write that could
 * store it. WordPress 7.2 reads a block delimiter only up to its first "-->", so the stored and sent markup below is read as
 * other blocks by core than by the scan. Covers edit-blocks on stored content, update-post and create-post on sent content,
 * and the controls that must still be accepted.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Tests that the scan and core's tokeniser must agree before any write stores block markup.
 */
final class BlockReadingAgreementTest extends PostWriteTestCase {

	private const EDIT = 'steadhand/edit-blocks';

	/**
	 * A paragraph block as the editor writes it.
	 *
	 * @param string $text Paragraph text.
	 * @return string
	 */
	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * Stores raw content on a post the agent will edit. Returns the post ID.
	 *
	 * @param string $content Content, stored as it is.
	 * @return int
	 */
	private function raw_post( string $content ): int {
		global $wpdb;

		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => 'placeholder',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Stores the fixture as another process would leave it.
		clean_post_cache( $post );
		$this->act_as_agent();

		return $post;
	}

	/**
	 * The group whose paragraph opener's JSON holds "-->": the processor reads the opener up to that arrow, the scan does not.
	 *
	 * @return string
	 */
	private static function group_with_arrow_in_json(): string {
		return '<!-- wp:group -->' . "\n" . '<div class="wp-block-group"><!-- wp:paragraph {"a":"--><!-- wp:paragraph -->"} -->' . "\n<p>x</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->";
	}

	public function test_edit_blocks_refuses_stored_markup_that_core_reads_differently_and_leaves_the_row_unchanged(): void {
		$post   = $this->raw_post( self::group_with_arrow_in_json() );
		$before = $this->row( $post );
		$agent  = get_current_user_id();
		$rows   = $this->count_rows( $agent );

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '0.0',
						'name'   => 'core/paragraph',
						'markup' => self::paragraph( 'Replaced' ),
					),
				),
			)
		);

		$this->assertSame( 'steadhand_refused_unsupported_markup', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'error', $this->latest_row( $agent )['result'], 'The refusal comes from EditBlocks::plan(), in the snapshot step after the row is reserved, so it is logged as an error.' );
	}

	public function test_update_post_refuses_an_arrow_inside_a_json_attribute_and_stores_nothing(): void {
		$post   = $this->raw_post( self::paragraph( 'before' ) );
		$before = $this->row( $post );
		$agent  = get_current_user_id();
		$rows   = $this->count_rows( $agent );

		$result = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'      => $post,
				'content' => "<!-- wp:paragraph {\"x\":\"-->\"} -->\n<p>a</p>\n<!-- /wp:paragraph -->",
			)
		);

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'invalid block markup', $result->get_error_message() );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );
	}

	public function test_create_post_refuses_an_arrow_inside_a_json_attribute_and_creates_nothing(): void {
		$this->act_as_agent();
		$agent = get_current_user_id();
		$count = $this->post_row_count();
		$rows  = $this->count_rows( $agent );

		$result = $this->execute_ability(
			'steadhand/create-post',
			array(
				'title'   => 'Arrow',
				'content' => "<!-- wp:paragraph {\"x\":\"-->\"} -->\n<p>a</p>\n<!-- /wp:paragraph -->",
			)
		);

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'invalid block markup', $result->get_error_message() );
		$this->assertSame( $count, $this->post_row_count() );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );
	}

	public function test_create_post_refuses_a_paragraph_opened_inside_an_unterminated_comment_and_creates_nothing(): void {
		$this->act_as_agent();
		$agent = get_current_user_id();
		$count = $this->post_row_count();
		$rows  = $this->count_rows( $agent );

		$result = $this->execute_ability(
			'steadhand/create-post',
			array(
				'title'   => 'Comment',
				'content' => "<code><!-- x</code><!-- wp:paragraph -->\n<p>a</p>\n<!-- /wp:paragraph -->",
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( $count, $this->post_row_count() );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );
	}

	public function test_create_post_accepts_editor_markup_with_escaped_dashes_in_json(): void {
		$this->act_as_agent();
		$content = '<!-- wp:group {"className":"a--b"} -->' . "\n<div class=\"wp-group\">" . self::paragraph( 'a' ) . "</div>\n<!-- /wp:group -->";

		$out = $this->execute_ability(
			'steadhand/create-post',
			array(
				'title'   => 'Control',
				'content' => $content,
			)
		);

		$this->assertIsInt( $out['id'] );
		$this->assertSame( array( 'core/group', 'core/paragraph' ), $this->block_names( (string) get_post( $out['id'] )->post_content ) );
	}

	/**
	 * The block names WordPress parses from a content, in order, with the nested ones.
	 *
	 * @param string $content Stored content.
	 * @return array<int, string>
	 */
	private function block_names( string $content ): array {
		$names = array();
		$walk  = static function ( array $blocks ) use ( &$walk, &$names ): void {
			foreach ( $blocks as $block ) {
				if ( null !== $block['blockName'] ) {
					$names[] = $block['blockName'];
				}
				$walk( $block['innerBlocks'] );
			}
		};
		$walk( parse_blocks( $content ) );

		return $names;
	}
}
