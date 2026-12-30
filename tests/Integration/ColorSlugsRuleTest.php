<?php
/**
 * The color-slug guardrail (the Color slugs preset, SPEC §6.2, D35): core blocks may name only slugs the palette has.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Presets;
use Steadhand\Guardrails\Result;
use Steadhand\Guardrails\Rules\ColorSlugs;
use WP_Theme_JSON_Data;
use WP_Theme_JSON_Resolver;

/**
 * Negative tests first: an unknown slug is refused on each of the five attributes, wherever the block sits, and a refusal never
 * shows the agent's text as it was sent. The rule is run directly here; the calls through the pipeline are in ColorSlugsWriteTest.
 */
final class ColorSlugsRuleTest extends TestCase {

	/** A custom-origin color slug the palette gets in setUp(). */
	private const CUSTOM_COLOR = 'brand-ink';

	/** A custom-origin gradient slug the palette gets in setUp(). */
	private const CUSTOM_GRADIENT = 'brand-sunrise';

	/**
	 * Filters this test adds, removed by tearDown().
	 *
	 * @var callable[]
	 */
	private array $filters = array();

	protected function setUp(): void {
		parent::setUp();

		$this->palette_with(
			array(
				'palette'   => array(
					array(
						'slug'  => self::CUSTOM_COLOR,
						'color' => '#123456',
						'name'  => 'Brand ink',
					),
				),
				'gradients' => array(
					array(
						'slug'     => self::CUSTOM_GRADIENT,
						'gradient' => 'linear-gradient(90deg, #ff0000 0%, #00ff00 100%)',
						'name'     => 'Brand sunrise',
					),
				),
			)
		);
	}

	protected function tearDown(): void {
		foreach ( $this->filters as $hook ) {
			remove_filter( 'wp_theme_json_data_user', $hook );
		}
		$this->filters = array();
		WP_Theme_JSON_Resolver::clean_cached_data();
		parent::tearDown();
	}

	/**
	 * Adds custom-origin palette and gradient entries through core's user-data filter, and clears core's cache so they are read.
	 *
	 * @param array<string, array<int, array<string, string>>> $settings Entries for palette and gradients.
	 */
	private function palette_with( array $settings ): void {
		$hook = static function ( WP_Theme_JSON_Data $data ) use ( $settings ): WP_Theme_JSON_Data {
			$data->update_with(
				array(
					'version'  => 3,
					'settings' => array(
						'color' => array(
							'palette'   => $settings['palette'] ?? array(),
							'gradients' => $settings['gradients'] ?? array(),
						),
					),
				)
			);

			return $data;
		};
		add_filter( 'wp_theme_json_data_user', $hook );
		$this->filters[] = $hook;
		WP_Theme_JSON_Resolver::clean_cached_data();
	}

	/**
	 * Runs the rule over one content field, as the update-post guardrails see it.
	 *
	 * @param string $markup Content.
	 */
	private function evaluate( string $markup ): Result {
		return ( new ColorSlugs() )->evaluate(
			new Context( 'steadhand/update-post', 'steadhand_write_drafts', 1, array(), 'post', 0, array( 'post_content' => $markup ) )
		);
	}

	/**
	 * The paragraph with one attribute set to a value.
	 *
	 * @param string $name  Block name.
	 * @param string $attr  Attribute.
	 * @param mixed  $value Value, JSON-encoded into the comment.
	 */
	private static function block( string $name, string $attr, mixed $value ): string {
		$json = (string) wp_json_encode( array( $attr => $value ) );

		return '<!-- wp:' . $name . ' ' . $json . " -->\n<p>Text</p>\n<!-- /wp:" . $name . ' -->';
	}

	/**
	 * The palette slugs of the default origin, read the way the rule reads them.
	 */
	private function first_default_color_slug(): string {
		$settings = wp_get_global_settings( array( 'color', 'palette' ) );
		$default  = is_array( $settings ) && is_array( $settings['default'] ?? null ) ? $settings['default'] : array();
		foreach ( $default as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['slug'] ?? null ) && '' !== $entry['slug'] ) {
				return $entry['slug'];
			}
		}

		$this->markTestSkipped( 'The active theme and core give no default color slug to test with.' );
	}

	public function test_the_rule_has_its_id(): void {
		$this->assertSame( 'steadhand/color-slugs', ( new ColorSlugs() )->id() );
	}

	public function test_a_custom_origin_color_slug_passes_on_each_color_attribute(): void {
		foreach ( array( 'backgroundColor', 'textColor', 'borderColor', 'overlayColor' ) as $attr ) {
			$this->assertSame(
				Result::MODE_ALLOW,
				$this->evaluate( self::block( 'core/group', $attr, self::CUSTOM_COLOR ) )->mode(),
				"$attr with a palette slug must pass."
			);
		}
	}

	public function test_a_custom_origin_gradient_slug_passes(): void {
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( self::block( 'core/group', 'gradient', self::CUSTOM_GRADIENT ) )->mode() );
	}

	public function test_a_default_origin_color_slug_passes(): void {
		$slug = $this->first_default_color_slug();

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( self::block( 'core/paragraph', 'backgroundColor', $slug ) )->mode() );
	}

	/**
	 * Each of the five attributes refuses a slug the palette does not have, and the refusal names the attribute and the slug.
	 *
	 * @dataProvider checked_attributes
	 *
	 * @param string $attr  Attribute.
	 * @param string $kind  'color' or 'gradient', as the refusal names the list.
	 */
	public function test_an_unknown_slug_is_refused_on_every_checked_attribute( string $attr, string $kind ): void {
		$result = $this->evaluate( self::block( 'core/paragraph', $attr, 'no-such-slug' ) );

		$this->assertSame( Result::MODE_BLOCK, $result->mode() );
		$this->assertStringContainsString( $attr, $result->message() );
		$this->assertStringContainsString( 'no-such-slug', $result->message() );
		$this->assertStringContainsString( 'core/paragraph', $result->message() );
		$this->assertStringContainsString( 'Nothing was written', $result->message() );
		$this->assertStringContainsString( $kind, $result->message() );
	}

	/**
	 * The attributes that are checked, with the kind of list each one is checked against.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function checked_attributes(): array {
		return array(
			'backgroundColor' => array( 'backgroundColor', 'color' ),
			'textColor'       => array( 'textColor', 'color' ),
			'borderColor'     => array( 'borderColor', 'color' ),
			'overlayColor'    => array( 'overlayColor', 'color' ),
			'gradient'        => array( 'gradient', 'gradient' ),
		);
	}

	public function test_a_color_slug_is_not_accepted_as_a_gradient_and_the_reverse(): void {
		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( self::block( 'core/group', 'gradient', self::CUSTOM_COLOR ) )->mode() );
		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( self::block( 'core/group', 'backgroundColor', self::CUSTOM_GRADIENT ) )->mode() );
	}

	public function test_an_unknown_slug_nested_in_group_columns_column_paragraph_is_refused(): void {
		$markup = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:paragraph {\"textColor\":\"no-such-slug\"} -->\n<p>x</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns --></div>\n<!-- /wp:group -->";

		$result = $this->evaluate( $markup );

		$this->assertSame( Result::MODE_BLOCK, $result->mode() );
		$this->assertStringContainsString( 'core/paragraph', $result->message() );
		$this->assertStringContainsString( 'no-such-slug', $result->message() );
	}

	public function test_an_unknown_slug_on_a_block_inside_an_allowed_palette_group_is_refused_and_a_valid_sibling_passes(): void {
		$markup = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph {\"textColor\":\"" . self::CUSTOM_COLOR . "\"} -->\n<p>ok</p>\n<!-- /wp:paragraph --><!-- wp:paragraph {\"textColor\":\"no-such-slug\"} -->\n<p>bad</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->";

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $markup )->mode() );
	}

	public function test_a_block_outside_core_with_an_unknown_slug_passes(): void {
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( self::block( 'my-plugin/card', 'backgroundColor', 'no-such-slug' ) )->mode() );
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( self::block( 'woocommerce/product', 'textColor', 'no-such-slug' ) )->mode() );
	}

	public function test_freeform_html_and_classic_content_pass(): void {
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( '<p class="has-no-such-slug-background-color">Hello</p>' )->mode() );
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( '' )->mode() );
	}

	public function test_a_hex_value_in_style_passes(): void {
		$markup = '<!-- wp:paragraph {"style":{"color":{"text":"#ff0000"},"elements":{"link":{"color":{"text":"#00ff00"}}}}} -->' . "\n<p>x</p>\n" . '<!-- /wp:paragraph -->';

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $markup )->mode() );
	}

	/**
	 * A value that is not a string, or an empty string, is not checked.
	 *
	 * @dataProvider unchecked_values
	 *
	 * @param mixed $value The attribute value.
	 */
	public function test_a_value_that_is_not_a_non_empty_string_is_not_checked( mixed $value ): void {
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( self::block( 'core/paragraph', 'backgroundColor', $value ) )->mode() );
	}

	/**
	 * Attribute values that are not checked: not a non-empty string.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function unchecked_values(): array {
		return array(
			'an int'          => array( 5 ),
			'a bool'          => array( true ),
			'null'            => array( null ),
			'an empty string' => array( '' ),
			'an array'        => array( array( 'no-such-slug' ) ),
		);
	}

	public function test_slugs_are_matched_exactly_and_case_sensitively(): void {
		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( self::block( 'core/paragraph', 'textColor', 'Brand-Ink' ) )->mode() );
		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( self::block( 'core/paragraph', 'textColor', 'brand-ink ' ) )->mode() );
	}

	public function test_with_the_preset_off_everything_passes_and_the_palette_is_not_read(): void {
		Presets::save(
			array(
				Presets::RANK_MATH   => true,
				Presets::COLOR_SLUGS => false,
			)
		);
		WP_Theme_JSON_Resolver::clean_cached_data();

		$reads = 0;
		$spy   = static function ( WP_Theme_JSON_Data $data ) use ( &$reads ): WP_Theme_JSON_Data {
			++$reads;

			return $data;
		};
		add_filter( 'wp_theme_json_data_user', $spy );
		$this->filters[] = $spy;

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( self::block( 'core/paragraph', 'textColor', 'no-such-slug' ) )->mode() );
		$this->assertSame( 0, $reads, 'With the preset off, the palette must not be read.' );
	}

	public function test_with_the_preset_on_an_unknown_slug_reads_the_palette(): void {
		WP_Theme_JSON_Resolver::clean_cached_data();

		$reads = 0;
		$spy   = static function ( WP_Theme_JSON_Data $data ) use ( &$reads ): WP_Theme_JSON_Data {
			++$reads;

			return $data;
		};
		add_filter( 'wp_theme_json_data_user', $spy );
		$this->filters[] = $spy;

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( self::block( 'core/paragraph', 'textColor', 'no-such-slug' ) )->mode() );
		$this->assertGreaterThan( 0, $reads );
	}

	public function test_a_palette_read_that_throws_refuses_the_call_and_says_the_slugs_were_not_checked(): void {
		$thrower = static function (): WP_Theme_JSON_Data {
			throw new \RuntimeException( 'Palette unavailable.' );
		};
		add_filter( 'wp_theme_json_data_user', $thrower );
		$this->filters[] = $thrower;
		WP_Theme_JSON_Resolver::clean_cached_data();

		$result = $this->evaluate( self::block( 'core/paragraph', 'textColor', self::CUSTOM_COLOR ) );

		$this->assertSame( Result::MODE_BLOCK, $result->mode() );
		$this->assertStringContainsString( 'could not be checked', $result->message() );
		$this->assertStringNotContainsString( 'Palette unavailable', $result->message(), 'The exception text must not reach the agent.' );
	}

	public function test_an_unknown_slug_is_not_shown_when_it_is_long_or_holds_other_characters(): void {
		$hostile = '<script>alert(1)</script>' . str_repeat( 'x', 300 );
		$result  = $this->evaluate( self::block( 'core/paragraph', 'textColor', $hostile ) );

		$this->assertSame( Result::MODE_BLOCK, $result->mode() );
		$this->assertStringContainsString( '(not shown)', $result->message() );
		$this->assertStringNotContainsString( '<script>', $result->message() );
		$this->assertStringNotContainsString( 'xxxxxxxxxx', $result->message() );

		$long = str_repeat( 'a', 61 );
		$this->assertStringContainsString( '(not shown)', $this->evaluate( self::block( 'core/paragraph', 'textColor', $long ) )->message() );
	}

	public function test_a_slug_of_exactly_sixty_safe_characters_is_shown(): void {
		$slug = str_repeat( 'a', 60 );

		$this->assertStringContainsString( '"' . $slug . '"', $this->evaluate( self::block( 'core/paragraph', 'textColor', $slug ) )->message() );
	}

	public function test_the_message_lists_valid_slugs_sorted_and_stays_under_the_engine_limit(): void {
		$entries = array();
		for ( $i = 0; $i < 80; $i++ ) {
			$entries[] = array(
				'slug'  => sprintf( 'zz-%02d', $i ),
				'color' => '#000000',
				'name'  => 'Test',
			);
		}
		$this->palette_with( array( 'palette' => $entries ) );

		$result  = $this->evaluate( self::block( 'core/paragraph', 'textColor', 'no-such-slug' ) );
		$message = $result->message();

		$this->assertSame( Result::MODE_BLOCK, $result->mode() );
		$this->assertLessThanOrEqual( 500, strlen( $message ), 'The engine keeps 500 bytes of a refusal.' );
		$this->assertStringContainsString( 'The list is cut:', $message );

		$this->assertSame( 1, preg_match( '/Valid color slugs: ([^.]*)\./', $message, $found ) );
		$listed = explode( ', ', $found[1] );
		$this->assertLessThanOrEqual( 60, count( $listed ) );
		$sorted = $listed;
		sort( $sorted, SORT_STRING );
		$this->assertSame( $sorted, $listed, 'The listed slugs are sorted.' );
	}

	public function test_the_message_lists_the_valid_slugs_of_the_gradients_list_for_a_gradient(): void {
		$result = $this->evaluate( self::block( 'core/group', 'gradient', 'no-such-slug' ) );

		$this->assertStringContainsString( 'Valid gradient slugs: ', $result->message() );
		$this->assertStringContainsString( self::CUSTOM_GRADIENT, $result->message() );
	}

	public function test_the_message_names_the_field_and_every_valid_color_slug_when_there_are_few(): void {
		$result = $this->evaluate( self::block( 'core/paragraph', 'textColor', 'no-such-slug' ) );

		$this->assertStringContainsString( 'The post_content field', $result->message() );
		$this->assertStringContainsString( 'Valid color slugs: ', $result->message() );
		$this->assertStringContainsString( self::CUSTOM_COLOR, $result->message() );
		$this->assertStringNotContainsString( 'The list is cut', $result->message() );
	}
}
