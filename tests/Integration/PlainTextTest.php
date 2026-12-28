<?php
/**
 * Unit tests for the strict plain-text rule that menu titles and option values share. Pure: no posts and no site state.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Steadhand\Pipeline\PlainText;

/**
 * Covers the double-encoded entity refusal (SPEC §5, update-menu titles), and that an ampersand written as &amp; still passes.
 */
final class PlainTextTest extends TestCase {

	/**
	 * Texts with an &amp; followed by the rest of an entity. A form that shows the text decodes one level on each save.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function double_encoded_texts(): array {
		return array(
			'named entity'        => array( 'Tom &amp;lt; Jerry' ),
			'decimal entity'      => array( 'Tom &amp;#60; Jerry' ),
			'hex entity'          => array( 'Tom &amp;#x3c; Jerry' ),
			'twice-encoded named' => array( 'Tom &amp;amp;lt; Jerry' ),
			'markup, double'      => array( '&amp;lt;img src=x onerror=alert(1)&amp;gt;' ),
		);
	}

	/**
	 * A double-encoded entity is not plain text.
	 *
	 * @dataProvider double_encoded_texts
	 *
	 * @param string $text The text.
	 */
	public function test_a_double_encoded_entity_is_not_plain_text( string $text ): void {
		$this->assertFalse( PlainText::valid( $text, 200 ) );
	}

	public function test_an_ampersand_written_as_an_entity_is_plain_text_and_passes(): void {
		$this->assertTrue( PlainText::valid( 'Tom &amp; Jerry', 200 ) );
	}

	public function test_a_bare_ampersand_is_still_refused_as_a_title(): void {
		$this->assertFalse( PlainText::valid( 'Tom & Jerry', 200 ) );
	}

	public function test_for_an_option_value_an_entity_written_as_text_is_refused_and_a_bare_ampersand_passes(): void {
		$this->assertFalse( PlainText::valid( 'Tom &amp; Jerry', 200, true ), 'The display form refuses an entity such as &amp;.' );
		$this->assertFalse( PlainText::valid( 'Tom &amp;lt; Jerry', 200, true ) );
		$this->assertTrue( PlainText::valid( 'Tom & Jerry', 200, true ), 'A bare ampersand is display text.' );
	}
}
