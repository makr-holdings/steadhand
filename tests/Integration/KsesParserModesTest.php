<?php
/**
 * The KSES-dependent edit-blocks cases, run under both WordPress KSES parsers. WordPress 7.2 filters with the HTML API unless
 * wp_kses_force_legacy_parser is true; WordPress 6.9 has only the legacy parser, so the legacy case runs the same code there.
 * Each expectation is derived from wp_kses_post() of the markup as sent, so the same test holds under either parser.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Runs the key KSES-dependent refusals and filtered stores with the default parser and with the legacy parser.
 */
final class KsesParserModesTest extends PostWriteTestCase {

	private const EDIT = 'steadhand/edit-blocks';

	/**
	 * The two parser modes: the default one, and the legacy parser set by a site's filter.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public static function parser_modes(): array {
		return array(
			'default parser' => array( false ),
			'legacy parser'  => array( true ),
		);
	}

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
	 * Two paragraphs stored as the editor writes them, on a post the agent will edit. Returns the post ID.
	 *
	 * @return int
	 */
	private function two_paragraphs(): int {
		global $wpdb;

		$content = self::paragraph( 'One' ) . "\n\n" . self::paragraph( 'Two' );
		$post    = $this->admin_post(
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
	 * Sets the parser mode for this test. The filter is removed by tearDown().
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	private function parser( bool $legacy ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
	}

	/**
	 * Sent markup that leaves HTML open is refused, and the row is unchanged, under each parser.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_sent_markup_that_leaves_html_open_is_refused_and_the_row_is_unchanged( bool $legacy ): void {
		$this->parser( $legacy );
		$post   = $this->two_paragraphs();
		$before = $this->row( $post );

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'insert_before',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => '<textarea>abc',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( $before, $this->row( $post ) );
	}

	/**
	 * A sent script is not stored, and the stored text is what post KSES gives, under each parser.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_a_sent_script_is_not_stored_and_the_content_is_what_post_kses_gives( bool $legacy ): void {
		$this->parser( $legacy );
		$post = $this->two_paragraphs();
		$sent = "<!-- wp:paragraph -->\n<p>Hi<script>alert(1)</script></p>\n<!-- /wp:paragraph -->";

		$out = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => $sent,
					),
				),
			)
		);

		$this->assertTrue( $out['content_modified_on_save'] );
		$this->assertStringNotContainsString( '<script', (string) get_post( $post )->post_content );
		$this->assertSame( self::paragraph( 'One' ) . "\n\n" . wp_kses_post( $sent ), get_post( $post )->post_content );
	}

	/**
	 * A sent image is stored as post KSES gives it, and is flagged only when the filter changes it, under each parser.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_a_sent_image_is_stored_as_post_kses_gives_and_flagged_only_when_it_changes( bool $legacy ): void {
		$this->parser( $legacy );
		$post  = $this->two_paragraphs();
		$image = '<!-- wp:image -->' . "\n" . '<figure class="wp-block-image"><img src="https://example.com/a.jpg" alt=""/></figure>' . "\n" . '<!-- /wp:image -->';

		$out = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => $image,
					),
				),
			)
		);

		$this->assertSame( wp_kses_post( $image ) !== $image, $out['content_modified_on_save'] );
		$this->assertSame( self::paragraph( 'One' ) . "\n\n" . wp_kses_post( $image ), get_post( $post )->post_content );
	}

	/**
	 * Sent markup that the save filters remove entirely is refused before any write, under both parsers, and the refusal is
	 * logged as an error (it is raised in plan(), after the log row is reserved, so it counts toward the write limits).
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_sent_markup_the_filters_remove_entirely_is_refused_and_the_row_is_unchanged( bool $legacy ): void {
		$this->parser( $legacy );
		$post   = $this->two_paragraphs();
		$agent  = get_current_user_id();
		$before = $this->row( $post );
		$rows   = $this->count_rows( $agent );
		$sent   = '<script>alert(1)</script>';

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'insert_before',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => $sent,
					),
				),
			)
		);

		if ( '' === trim( wp_kses_post( $sent ) ) ) {
			$this->assertWPError( $result );
			$this->assertSame( 'steadhand_invalid_input', $this->refusal_code( $result ) );
			$this->assertSame( $before, $this->row( $post ) );
			$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
			$this->assertSame( 'error', $this->latest_row( $agent )['result'] );
			return;
		}

		// A parser that keeps the script's text stores that text, with no script.
		$this->assertStringNotContainsString( '<script', (string) get_post( $post )->post_content );
	}

	/**
	 * An iframe that the filters remove whole is refused by edit-blocks under both parsers, with nothing written and an error row.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_a_sent_iframe_the_filters_remove_whole_is_refused_and_the_row_is_unchanged( bool $legacy ): void {
		$this->parser( $legacy );
		$post   = $this->two_paragraphs();
		$agent  = get_current_user_id();
		$before = $this->row( $post );
		$rows   = $this->count_rows( $agent );

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'insert_before',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => '<iframe src="https://example.com"></iframe>',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_invalid_input', $result->get_error_code() );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'error', $this->latest_row( $agent )['result'] );
	}

	/**
	 * One script split over two adjacent operations is one sent run: a replace of the last block with "<script>", then an append of
	 * "alert(1)</script>", which is joined to it with the separator between them. The run is refused when post KSES leaves it blank (the script and its text go), and otherwise the stored text is what
	 * post KSES gives the joined run.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_a_script_split_over_two_adjacent_operations_is_one_run_and_is_filtered_as_one( bool $legacy ): void {
		$this->parser( $legacy );
		$post   = $this->two_paragraphs();
		$before = $this->row( $post );
		$joined = "<script>\n\nalert(1)</script>";

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => '<script>',
					),
					array(
						'op'     => 'append',
						'markup' => 'alert(1)</script>',
					),
				),
			)
		);

		if ( '' === trim( wp_kses_post( $joined ) ) ) {
			$this->assertWPError( $result );
			$this->assertSame( 'steadhand_invalid_input', $this->refusal_code( $result ) );
			$this->assertSame( $before, $this->row( $post ) );
			return;
		}

		$this->assertIsArray( $result );
		$this->assertStringNotContainsString( '<script', (string) get_post( $post )->post_content );
		$this->assertSame( self::paragraph( 'One' ) . "\n\n" . wp_kses_post( $joined ), get_post( $post )->post_content );
	}
}
