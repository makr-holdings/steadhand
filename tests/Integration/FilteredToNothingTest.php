<?php
/**
 * Text that the save filters remove entirely is refused by update-post and create-post, for the title, the excerpt and the
 * content, under both KSES parsers. The controls next to them must still be accepted.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Tests the filtered-to-nothing refusal of update-post and create-post, and the controls around it.
 */
final class FilteredToNothingTest extends PostWriteTestCase {

	/** Markup that the post KSES filter removes whole, for an agent without unfiltered_html, under both parsers. */
	private const IFRAME = '<iframe src="https://example.com"></iframe>';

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
	 * Stores a post the agent will update, with a title, an excerpt and content. Returns the post ID.
	 *
	 * @return int
	 */
	private function stored_post(): int {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Stored title',
				'post_excerpt' => 'Stored excerpt',
				'post_content' => '<p>Stored content</p>',
			)
		);
		$this->act_as_agent();

		return $post;
	}

	/**
	 * Asserts a refusal of update-post that stored nothing: the code, the row unchanged and one blocked row in the change log.
	 *
	 * @param mixed $result The result of the call.
	 * @param int   $post   The post.
	 * @param array $before The row before the call.
	 * @param int   $agent  The agent.
	 * @param int   $rows   The change-log rows before the call.
	 */
	private function assert_update_refused( mixed $result, int $post, array $before, int $agent, int $rows ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_invalid_input', $result->get_error_code() );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );
	}

	/**
	 * Refused under each parser, with nothing stored.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_update_post_refuses_content_the_filters_remove_entirely( bool $legacy ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
		$post   = $this->stored_post();
		$agent  = get_current_user_id();
		$rows   = $this->count_rows( $agent );
		$before = $this->row( $post );

		$result = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'      => $post,
				'content' => self::IFRAME,
			)
		);

		$this->assert_update_refused( $result, $post, $before, $agent, $rows );
	}

	/**
	 * Refused under each parser, with nothing stored.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_update_post_refuses_a_title_the_filters_remove_entirely( bool $legacy ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
		$post   = $this->stored_post();
		$agent  = get_current_user_id();
		$rows   = $this->count_rows( $agent );
		$before = $this->row( $post );

		$result = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'    => $post,
				'title' => self::IFRAME,
			)
		);

		$this->assert_update_refused( $result, $post, $before, $agent, $rows );
		$this->assertStringContainsString( 'title you sent', $result->get_error_message() );
	}

	/**
	 * Refused under each parser, with nothing stored.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_update_post_refuses_an_excerpt_the_filters_remove_entirely( bool $legacy ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
		$post   = $this->stored_post();
		$agent  = get_current_user_id();
		$rows   = $this->count_rows( $agent );
		$before = $this->row( $post );

		$result = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'      => $post,
				'excerpt' => self::IFRAME,
			)
		);

		$this->assert_update_refused( $result, $post, $before, $agent, $rows );
		$this->assertStringContainsString( 'excerpt you sent', $result->get_error_message() );
	}

	/**
	 * Refused under each parser, with nothing stored.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_create_post_refuses_content_the_filters_remove_entirely( bool $legacy ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
		$this->act_as_agent();
		$agent = get_current_user_id();
		$count = $this->post_row_count();
		$rows  = $this->count_rows( $agent );

		$result = $this->execute_ability(
			'steadhand/create-post',
			array(
				'title'   => 'Iframe only',
				'content' => self::IFRAME,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_invalid_input', $result->get_error_code() );
		$this->assertSame( $count, $this->post_row_count(), 'Nothing is created.' );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );
	}

	/**
	 * Refused under each parser, with nothing stored.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_create_post_refuses_a_title_or_an_excerpt_the_filters_remove_entirely( bool $legacy ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
		$this->act_as_agent();
		$agent = get_current_user_id();
		$count = $this->post_row_count();
		$rows  = $this->count_rows( $agent );

		$title = $this->execute_ability(
			'steadhand/create-post',
			array(
				'title'   => self::IFRAME,
				'content' => 'Body',
			)
		);
		$this->assertWPError( $title );
		$this->assertSame( 'steadhand_invalid_input', $title->get_error_code() );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );

		$excerpt = $this->execute_ability(
			'steadhand/create-post',
			array(
				'title'   => 'Ok',
				'excerpt' => self::IFRAME,
			)
		);
		$this->assertWPError( $excerpt );
		$this->assertSame( 'steadhand_invalid_input', $excerpt->get_error_code() );
		$this->assertSame( $rows + 2, $this->count_rows( $agent ), 'A refused call is logged once.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );

		$this->assertSame( $count, $this->post_row_count(), 'Nothing is created.' );
	}

	/**
	 * Controls: each of these is accepted, under both parsers, and stores what was sent (or what the filters keep of it).
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function accepted_content(): array {
		return array(
			'empty paragraph block' => array( "<!-- wp:paragraph -->\n<!-- /wp:paragraph -->" ),
			'void block alone'      => array( '<!-- wp:spacer {"height":"10px"} /-->' ),
			'more break comment'    => array( '<!--more-->' ),
			'whitespace only'       => array( "  \n\t " ),
		);
	}

	/**
	 * Controls: accepted under each parser.
	 *
	 * @dataProvider accepted_content
	 * @dataProvider parser_modes_with_content
	 *
	 * @param string $content The content sent.
	 * @param bool   $legacy  Whether the legacy parser is set.
	 */
	public function test_content_the_filters_keep_or_that_is_not_empty_as_sent_is_accepted( string $content, bool $legacy = false ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
		$post = $this->stored_post();

		$out = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'      => $post,
				'content' => $content,
			)
		);

		$this->assertIsArray( $out, 'The call must not be refused.' );
	}

	/**
	 * Controls: the content "" clears the content, and an empty excerpt clears the excerpt, under both parsers.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_an_empty_content_and_an_empty_excerpt_clear_their_fields( bool $legacy ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
		$post = $this->stored_post();

		$out = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'      => $post,
				'content' => '',
				'excerpt' => '',
			)
		);

		$this->assertIsArray( $out, 'Clearing is not a refusal.' );
		$this->assertSame( '', (string) get_post( $post )->post_content );
		$this->assertSame( '', (string) get_post( $post )->post_excerpt );
	}

	/**
	 * Controls: an ordinary title and excerpt are accepted under both parsers.
	 *
	 * @dataProvider parser_modes
	 *
	 * @param bool $legacy Whether the legacy parser is set.
	 */
	public function test_an_ordinary_title_and_excerpt_are_accepted( bool $legacy ): void {
		if ( $legacy ) {
			$this->legacy_kses_parser();
		}
		$post = $this->stored_post();

		$out = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'      => $post,
				'title'   => 'A plain title',
				'excerpt' => 'A short excerpt.',
			)
		);

		$this->assertIsArray( $out );
		$this->assertSame( 'A plain title', get_post( $post )->post_title );
		$this->assertSame( 'A short excerpt.', get_post( $post )->post_excerpt );
	}

	/**
	 * The content controls under both parsers: the same case list, with the parser set.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function parser_modes_with_content(): array {
		$out = array();
		foreach ( self::accepted_content() as $label => $case ) {
			$out[ $label . ', legacy parser' ] = array( $case[0], true );
		}

		return $out;
	}
}
