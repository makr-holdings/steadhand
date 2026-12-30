<?php
/**
 * The color-slug guardrail through the real write abilities: create-post, update-post and edit-blocks are refused with an unknown
 * slug and accept a palette slug, and the undo of a change whose earlier text holds an unknown slug still works.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Guardrails\Presets;
use WP_Theme_JSON_Data;

/**
 * Negative tests first: a refused call stores nothing, and its log row is blocked and names the rule.
 */
final class ColorSlugsWriteTest extends PostWriteTestCase {

	private const CREATE = 'steadhand/create-post';
	private const UPDATE = 'steadhand/update-post';
	private const EDIT   = 'steadhand/edit-blocks';
	private const UNDO   = 'steadhand/undo-change';

	/** A color slug the palette gets in setUp(), through core's theme data (the wp_theme_json_data_theme filter), which core merges on every version. */
	private const GOOD = 'brand-ink';

	/**
	 * Palette filters this test adds, removed by tearDown().
	 *
	 * @var callable[]
	 */
	private array $palette_filters = array();

	protected function setUp(): void {
		parent::setUp();

		$hook = static function ( WP_Theme_JSON_Data $data ): WP_Theme_JSON_Data {
			$data->update_with(
				array(
					'version'  => 3,
					'settings' => array(
						'color' => array(
							'palette' => array(
								array(
									'slug'  => self::GOOD,
									'color' => '#123456',
									'name'  => 'Brand ink',
								),
							),
						),
					),
				)
			);

			return $data;
		};
		add_filter( 'wp_theme_json_data_theme', $hook );
		$this->palette_filters[] = $hook;
		wp_clean_theme_json_cache();
	}

	protected function tearDown(): void {
		foreach ( $this->palette_filters as $hook ) {
			remove_filter( 'wp_theme_json_data_theme', $hook );
		}
		$this->palette_filters = array();
		wp_clean_theme_json_cache();
		parent::tearDown();
	}

	/**
	 * A core paragraph whose text colour is the given slug.
	 *
	 * @param string $slug The slug.
	 */
	private static function paragraph( string $slug ): string {
		return '<!-- wp:paragraph {"textColor":"' . $slug . '"} -->' . "\n<p>Text</p>\n" . '<!-- /wp:paragraph -->';
	}

	/**
	 * Number of posts in the database, of any status.
	 */
	private function post_count(): int {
		return count(
			get_posts(
				array(
					'post_type'   => 'post',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);
	}

	/**
	 * Sets the preset state for the rest of the test.
	 *
	 * @param bool $on Whether the Color slugs preset is on.
	 */
	private function set_preset( bool $on ): void {
		Presets::save(
			array(
				Presets::RANK_MATH   => true,
				Presets::COLOR_SLUGS => $on,
			)
		);
	}

	public function test_create_post_with_an_unknown_slug_is_refused_nothing_is_stored_and_the_row_names_the_rule(): void {
		$agent  = $this->act_as_agent();
		$before = $this->post_count();
		$rows   = $this->count_rows( $agent );

		$code = $this->refusal_code(
			$this->execute_ability(
				self::CREATE,
				array(
					'title'   => 'Colored',
					'content' => self::paragraph( 'no-such-slug' ),
				)
			)
		);

		$this->assertSame( 'steadhand_guardrail_blocked', $code );
		$this->assertSame( $before, $this->post_count() );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ) );
		$row = $this->latest_row( $agent );
		$this->assertSame( 'blocked', $row['result'] );
		$this->assertStringContainsString( 'steadhand/color-slugs', $row['guardrail_notes'] );
	}

	public function test_create_post_with_a_palette_slug_is_stored(): void {
		$agent = $this->act_as_agent();

		$result = $this->execute_ability(
			self::CREATE,
			array(
				'title'   => 'Colored',
				'content' => self::paragraph( self::GOOD ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'ok', $this->latest_row( $agent )['result'] );
	}

	public function test_update_post_with_an_unknown_slug_is_refused_and_the_post_is_unchanged(): void {
		$post   = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::paragraph( self::GOOD ),
			)
		);
		$agent  = $this->act_as_agent();
		$before = $this->row( $post );

		$code = $this->refusal_code(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'      => $post,
					'content' => self::paragraph( 'no-such-slug' ),
				)
			)
		);

		$this->assertSame( 'steadhand_guardrail_blocked', $code );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertStringContainsString( 'steadhand/color-slugs', $this->latest_row( $agent )['guardrail_notes'] );
	}

	public function test_update_post_with_a_palette_slug_is_stored(): void {
		$post = $this->admin_post( array( 'post_status' => 'draft' ) );
		$this->act_as_agent();

		$this->execute_ability(
			self::UPDATE,
			array(
				'id'      => $post,
				'content' => self::paragraph( self::GOOD ),
			)
		);

		$this->assertStringContainsString( 'textColor":"' . self::GOOD . '"', get_post( $post )->post_content );
	}

	public function test_edit_blocks_with_an_unknown_slug_is_refused_and_the_post_is_unchanged(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::paragraph( self::GOOD ),
			)
		);
		$this->act_as_agent();
		$before = $this->row( $post );

		$code = $this->refusal_code(
			$this->execute_ability(
				self::EDIT,
				array(
					'id'         => $post,
					'operations' => array(
						array(
							'op'     => 'replace',
							'path'   => '0',
							'name'   => 'core/paragraph',
							'markup' => self::paragraph( 'no-such-slug' ),
						),
					),
				)
			)
		);

		$this->assertSame( 'steadhand_guardrail_blocked', $code );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_edit_blocks_with_a_palette_slug_is_stored(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::paragraph( 'no-such-slug-already-stored' ),
			)
		);
		$this->act_as_agent();

		$this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '0',
						'name'   => 'core/paragraph',
						'markup' => self::paragraph( self::GOOD ),
					),
				),
			)
		);

		$this->assertStringContainsString( 'textColor":"' . self::GOOD . '"', get_post( $post )->post_content );
	}

	public function test_with_the_preset_off_an_unknown_slug_is_stored(): void {
		$this->set_preset( false );
		$post = $this->admin_post( array( 'post_status' => 'draft' ) );
		$this->act_as_agent();

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'      => $post,
				'content' => self::paragraph( 'no-such-slug' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertStringContainsString( 'no-such-slug', get_post( $post )->post_content );
	}

	/**
	 * A change whose earlier text holds an unknown slug is undone. The undo restores the stored text without the content rules, so
	 * the restored text is not refused.
	 */
	public function test_undo_of_a_change_whose_earlier_text_has_an_unknown_slug_still_works(): void {
		$post  = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Before',
				'post_content' => self::paragraph( 'no-such-slug' ),
			)
		);
		$agent = $this->act_as_agent();

		$this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'After',
			)
		);
		$entry = (int) $this->latest_row( $agent )['id'];

		$result = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'Before', get_post( $post )->post_title );
		$this->assertStringContainsString( 'no-such-slug', get_post( $post )->post_content );
	}

	/**
	 * A post whose stored content already holds an unknown slug, on one block, and a valid slug on another.
	 */
	private function post_with_stored_unknown_slug(): int {
		$content = self::paragraph( 'no-such-slug' ) . "\n\n" . self::paragraph( self::GOOD );

		return $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => $content,
			)
		);
	}

	public function test_edit_blocks_on_another_block_succeeds_when_the_stored_slug_is_untouched(): void {
		$post = $this->post_with_stored_unknown_slug();
		$this->act_as_agent();

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => self::paragraph( self::GOOD ),
					),
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertStringContainsString( 'textColor":"no-such-slug"', get_post( $post )->post_content, 'The untouched block keeps its stored slug.' );
	}

	public function test_edit_blocks_append_succeeds_on_a_post_with_a_stored_unknown_slug(): void {
		$post = $this->post_with_stored_unknown_slug();
		$this->act_as_agent();

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'append',
						'markup' => self::paragraph( self::GOOD ),
					),
				),
			)
		);

		$this->assertIsArray( $result );
	}

	public function test_update_post_that_resends_the_stored_unknown_slug_succeeds(): void {
		$post = $this->post_with_stored_unknown_slug();
		$this->act_as_agent();

		$unrelated = "<!-- wp:paragraph -->\n<p>Unrelated</p>\n<!-- /wp:paragraph -->";

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'      => $post,
				'content' => self::paragraph( 'no-such-slug' ) . "\n\n" . self::paragraph( self::GOOD ) . "\n\n" . $unrelated,
			)
		);

		$this->assertIsArray( $result );
	}

	public function test_a_new_unknown_slug_on_a_post_with_a_stored_one_is_still_refused(): void {
		$post = $this->post_with_stored_unknown_slug();
		$this->act_as_agent();
		$before = $this->row( $post );

		$code = $this->refusal_code(
			$this->execute_ability(
				self::EDIT,
				array(
					'id'         => $post,
					'operations' => array(
						array(
							'op'     => 'replace',
							'path'   => '1',
							'name'   => 'core/paragraph',
							'markup' => self::paragraph( 'a-brand-new-unknown' ),
						),
					),
				)
			)
		);

		$this->assertSame( 'steadhand_guardrail_blocked', $code );
		$this->assertSame( $before, $this->row( $post ) );
	}

	/**
	 * Known limit (SPEC §6.2): a stored slug is tolerated for the kind it was stored under, so an agent may copy it to another block
	 * of the same post. This test documents that limit.
	 */
	public function test_a_stored_slug_may_be_copied_to_another_block_of_the_same_post_known_limit(): void {
		$post = $this->post_with_stored_unknown_slug();
		$this->act_as_agent();

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => self::paragraph( 'no-such-slug' ),
					),
				),
			)
		);

		$this->assertIsArray( $result );
	}

	public function test_a_stored_slug_on_another_post_is_not_tolerated(): void {
		$this->post_with_stored_unknown_slug();
		$other = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::paragraph( self::GOOD ),
			)
		);
		$this->act_as_agent();

		$code = $this->refusal_code(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'      => $other,
					'content' => self::paragraph( 'no-such-slug' ),
				)
			)
		);

		$this->assertSame( 'steadhand_guardrail_blocked', $code );
	}
}
