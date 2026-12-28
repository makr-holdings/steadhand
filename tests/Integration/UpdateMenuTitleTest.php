<?php
/**
 * Tests for the title rules of steadhand/update-menu: an empty title on a post or taxonomy link, the refusals an empty title and a
 * stored title that cannot be put back meet, the rule that previous.title always restores the stored title, and the refused characters.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;

/**
 * Each test runs the ability through the pipeline as a dedicated agent with steadhand_menus and steadhand_publish.
 */
final class UpdateMenuTitleTest extends MenuWriteTestCase {

	/**
	 * The ability the tests call.
	 */
	protected const ABILITY = 'steadhand/update-menu';

	/**
	 * A custom post type that is registered but not allowed by Steadhand.
	 */
	private const TYPE_NOT_ALLOWED = 'sh_menu_title_nope';

	/**
	 * How many times wp_delete_post() ran.
	 *
	 * @var int
	 */
	private int $deletes = 0;

	/**
	 * Counts permanent deletes, which tearDown() checks.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->on(
			'before_delete_post',
			function (): void {
				++$this->deletes;
			},
			10,
			2
		);
	}

	/**
	 * Checks that no permanent delete happened.
	 */
	protected function tearDown(): void {
		if ( post_type_exists( self::TYPE_NOT_ALLOWED ) ) {
			unregister_post_type( self::TYPE_NOT_ALLOWED );
		}
		$this->assertSame( 0, $this->deletes, 'update-menu must never call wp_delete_post().' );
		parent::tearDown();
	}

	/**
	 * Makes the current user a menu agent, and returns its ID.
	 */
	private function menu_agent(): int {
		return $this->act_as_agent(
			array(
				Capabilities::MENUS   => true,
				Capabilities::PUBLISH => true,
			)
		);
	}

	/**
	 * A post link to a published post, with the given stored title ('' follows the post's title). Returns the item's ID.
	 *
	 * @param int    $menu  The menu.
	 * @param int    $post  The linked post.
	 * @param string $title The stored title.
	 */
	private function post_link( int $menu, int $post, string $title ): int {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'post',
				'menu-item-object-id' => $post,
				'menu-item-title'     => $title,
				'menu-item-status'    => 'publish',
			)
		);
		$this->assertIsInt( $item, 'The post link fixture must be created.' );

		return $item;
	}

	/**
	 * The arguments of an update of an item's title.
	 *
	 * @param int    $menu  The menu.
	 * @param int    $item  The item.
	 * @param string $title The title.
	 * @return array<string, mixed>
	 */
	private function rename_args( int $menu, int $item, string $title ): array {
		return array(
			'kind'  => 'classic',
			'menu'  => $menu,
			'op'    => 'update',
			'item'  => $item,
			'title' => $title,
		);
	}

	/**
	 * The arguments of an add of a custom link with the given title.
	 *
	 * @param int    $menu  The menu.
	 * @param string $title The title.
	 * @return array<string, mixed>
	 */
	private function custom_add( int $menu, string $title ): array {
		return array(
			'kind'  => 'classic',
			'menu'  => $menu,
			'op'    => 'add',
			'type'  => 'custom',
			'url'   => 'https://example.com/added',
			'title' => $title,
		);
	}

	/**
	 * The number of items in a menu, in publish or draft.
	 *
	 * @param int $menu The menu.
	 */
	private function count_items( int $menu ): int {
		return count( \Steadhand\Pipeline\MenuRules::items_raw( $this->menu_term( $menu ) ) );
	}

	/**
	 * An add of a custom link needs a title, and an empty one is refused as invalid input, with nothing created.
	 */
	public function test_an_add_of_a_custom_link_with_an_empty_title_is_refused(): void {
		$menu = $this->classic_menu( 'Empty add ' . wp_generate_password( 6, false ) );
		$this->custom_item( $menu, 'Existing', 'https://example.com/existing' );
		$this->menu_agent();

		$result = $this->execute_ability( self::ABILITY, $this->custom_add( $menu, '' ) );

		$this->assert_refused( $result, 'steadhand_invalid_input' );
		$this->assertSame( 1, $this->count_items( $menu ), 'A refused add must create no item.' );
	}

	/**
	 * An add of a post link with an empty title is allowed: the link follows the post's own title.
	 */
	public function test_an_add_of_a_post_link_with_an_empty_title_follows_the_post(): void {
		$menu = $this->classic_menu( 'Empty post ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Followed post' ) );
		$this->menu_agent();

		$output = $this->execute_ability(
			self::ABILITY,
			array(
				'kind'    => 'classic',
				'menu'    => $menu,
				'op'      => 'add',
				'type'    => 'post',
				'post_id' => $post,
				'title'   => '',
			)
		);

		$this->assertIsArray( $output );
		$this->assertSame( 'Followed post', $output['item']['title'], 'The item shows the post\'s own title.' );
		$this->assertSame( '', $this->raw_row( (int) $output['item']['id'] )->post_title, 'The stored title stays empty.' );
	}

	/**
	 * An update of a custom link to an empty title is refused with 409 and steadhand_refused_title_required, and nothing changes.
	 */
	public function test_an_update_of_a_custom_link_to_an_empty_title_is_refused_with_409(): void {
		$menu = $this->classic_menu( 'Empty custom ' . wp_generate_password( 6, false ) );
		$item = $this->custom_item( $menu, 'Kept', 'https://example.com/kept' );
		$this->menu_agent();

		$result = $this->execute_ability( self::ABILITY, $this->rename_args( $menu, $item, '' ) );

		$this->assert_refused( $result, 'steadhand_refused_title_required' );
		$this->assertSame( 409, $result->get_error_data()['status'] ?? 0 );
		$this->assertSame( 'Kept', $this->raw_row( $item )->post_title, 'A refused rename must leave the title as it was.' );
	}

	/**
	 * An update of a post link to an empty title is allowed, and the link then shows the post's title.
	 */
	public function test_an_update_of_a_post_link_to_an_empty_title_follows_the_post(): void {
		wp_set_current_user( $this->admin_id() );
		$menu = $this->classic_menu( 'Follow ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Linked page' ) );
		$item = $this->post_link( $menu, $post, 'Own title' );
		$this->menu_agent();

		$output = $this->execute_ability( self::ABILITY, $this->rename_args( $menu, $item, '' ) );

		$this->assertIsArray( $output );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( '', $this->raw_row( $item )->post_title );
		$this->assertSame( 'Linked page', $output['item']['title'] );
		$this->assertSame( 'Own title', $output['previous']['title'], 'previous.title holds the stored title, to put back.' );
	}

	/**
	 * Stored titles that the agent could not put back, markup, a non-&amp; entity, a bare &, and a title over 200 characters, make an
	 * update refused with steadhand_refused_title_not_plain, and nothing changes. The empty title of a custom link is refused the same way.
	 */
	public function test_an_update_is_refused_when_the_stored_title_cannot_be_put_back_and_nothing_changes(): void {
		wp_set_current_user( $this->admin_id() );
		$menu   = $this->classic_menu( 'Stored ' . wp_generate_password( 6, false ) );
		$stored = array(
			'markup' => '<i class="fa-home">Home</i>',
			'entity' => 'Tom &#38; Jerry',
			'bare'   => 'Tom & Jerry',
			'long'   => str_repeat( 'a', 201 ),
			'empty'  => '',
		);

		$items = array();
		foreach ( $stored as $label => $title ) {
			$items[ $label ] = $this->custom_item( $menu, '' === $title ? 'placeholder' : $title, 'https://example.com/' . $label );
			if ( '' === $title ) {
				// The fixture is made with a placeholder, because an empty custom title has to be stored by the fixture itself.
				wp_update_post(
					array(
						'ID'         => $items[ $label ],
						'post_title' => '',
					)
				);
			}
			$this->assertSame( $title, $this->raw_row( $items[ $label ] )->post_title, "The $label fixture must hold its stored title." );
		}

		$this->menu_agent();
		foreach ( $items as $label => $item ) {
			$before = $this->raw_row( $item )->post_title;

			$result = $this->execute_ability( self::ABILITY, $this->rename_args( $menu, $item, 'Renamed' ) );

			$this->assert_refused( $result, 'steadhand_refused_title_not_plain' );
			$this->assertStringContainsString( 'Appearance > Menus', $result->get_error_message(), "The $label refusal must say an administrator must rename it." );
			$this->assertSame( $before, $this->raw_row( $item )->post_title, "A refused rename of the $label title must change nothing." );
		}
	}

	/**
	 * The property that makes a rename reversible: for each kind of stored title, a rename and then a rename back with previous.title leave
	 * the stored title byte for byte as it was.
	 */
	public function test_previous_title_always_restores_the_stored_title_byte_for_byte(): void {
		wp_set_current_user( $this->admin_id() );
		$menu = $this->classic_menu( 'Round ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Linked page' ) );

		$items = array(
			'post link with an empty title' => $this->post_link( $menu, $post, '' ),
			'post link with its own title'  => $this->post_link( $menu, $post, 'Home' ),
			'custom link, plain'            => $this->custom_item( $menu, 'Plain', 'https://example.com/plain' ),
			'custom link, &amp;'            => $this->custom_item( $menu, 'Tom &amp; Jerry', 'https://example.com/tj' ),
		);

		$this->menu_agent();
		foreach ( $items as $label => $item ) {
			$original = $this->raw_row( $item )->post_title;

			$renamed = $this->execute_ability( self::ABILITY, $this->rename_args( $menu, $item, 'Renamed' ) );
			$this->assertIsArray( $renamed, "The $label rename must succeed." );
			$this->assertTrue( $renamed['changed'], "The $label rename must change the title." );

			$restored = $this->execute_ability( self::ABILITY, $this->rename_args( $menu, $item, (string) $renamed['previous']['title'] ) );
			$this->assertIsArray( $restored, "Putting back the $label title with previous.title must succeed." );
			$this->assertSame( $original, $this->raw_row( $item )->post_title, "The $label title must come back byte for byte." );
		}
	}

	/**
	 * Each refused character or form, in a title of an add, is refused as invalid input, with nothing created. The message names what
	 * is refused.
	 */
	public function test_each_refused_title_form_is_refused_and_named(): void {
		$menu = $this->classic_menu( 'Forms ' . wp_generate_password( 6, false ) );
		$this->custom_item( $menu, 'Existing', 'https://example.com/existing' );
		$this->menu_agent();

		$refused = array(
			'markup'                => '<b>Bold</b>',
			'entity &lt;'           => 'Tom &lt;b&gt;',
			'entity &#60;'          => 'Tom &#60;',
			'entity &#x3c;'         => 'Tom &#x3c;',
			'entity &nbsp;'         => 'a&nbsp;b',
			'double-encoded &lt;'   => 'Tom &amp;lt;b&amp;gt;',
			'double-encoded &#60;'  => 'Tom &amp;#60;',
			'double-encoded &#x3c;' => 'Tom &amp;#x3c;',
			'twice-encoded entity'  => 'Tom &amp;amp;lt;',
			'bare ampersand'        => 'Tom & Jerry',
			'zero-width space'      => "Zero\u{200B}width",
			'bidi override'         => "Bidi\u{202E}x",
			'bidi isolate'          => "Iso\u{2067}x",
			'byte order mark'       => "\u{FEFF}bom",
			'soft hyphen'           => "soft\u{00AD}hyphen",
			'tab'                   => "tab\there",
			'newline'               => "two\nlines",
			'C1 control'            => "C1\u{0085}x",
			'percent-encoded octet' => 'Save 100%25',
			'percent-encoded space' => 'a %20 b',
			'double space'          => 'a  b',
			'leading space'         => ' lead',
			'trailing space'        => 'trail ',
		);

		foreach ( $refused as $label => $title ) {
			$result = $this->execute_ability( self::ABILITY, $this->custom_add( $menu, $title ) );

			$this->assert_refused( $result, 'steadhand_invalid_input' );
			$this->assertStringContainsString( 'markup', $result->get_error_message(), "The message must list what is refused ($label)." );
			$this->assertStringContainsString( '&amp;', $result->get_error_message(), "The message must name the entity rule ($label)." );
		}

		// The schema's maxLength refuses a title of 201 characters before the title rules run, so its own text is what the agent sees.
		$this->assert_refused( $this->execute_ability( self::ABILITY, $this->custom_add( $menu, str_repeat( 'a', 201 ) ) ), 'steadhand_invalid_input' );

		$this->assertSame( 1, $this->count_items( $menu ), 'No refused title may create an item.' );
	}

	/**
	 * An empty title is allowed only for a published post the agent can read and that is of an allowed type. For a link to a post that is
	 * private, draft, pending, future or trashed, to a post of a type that is not allowed, and to a taxonomy, the update is refused with
	 * steadhand_refused_link_target, nothing changes, and the menu's output does not show the private post's title.
	 */
	public function test_an_empty_title_is_refused_for_a_link_that_does_not_qualify(): void {
		wp_set_current_user( $this->admin_id() );
		$menu  = $this->classic_menu( 'Qualify ' . wp_generate_password( 6, false ) );
		$later = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );

		$links = array();
		foreach ( array( 'private', 'draft', 'pending', 'future' ) as $status ) {
			// Made published, then moved to the status under test, which is how each state is reached without a create refusal.
			$post  = $this->admin_post( array( 'post_title' => "Secret $status plan" ) );
			$moved = wp_update_post(
				array(
					'ID'            => $post,
					'post_status'   => $status,
					'post_date'     => $later,
					'post_date_gmt' => $later,
				),
				true
			);
			$this->assertIsInt( $moved, "The post must move to $status." );
			$links[ $status ] = $this->post_link( $menu, $post, 'Own title' );
		}

		$trashed        = $this->admin_post( array( 'post_title' => 'Secret trashed plan' ) );
		$links['trash'] = $this->post_link( $menu, $trashed, 'Own title' );
		wp_trash_post( $trashed );

		register_post_type(
			self::TYPE_NOT_ALLOWED,
			array(
				'public'       => true,
				'map_meta_cap' => true,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		$other         = self::factory()->post->create(
			array(
				'post_type'   => self::TYPE_NOT_ALLOWED,
				'post_status' => 'publish',
				'post_title'  => 'Secret disallowed plan',
				'post_author' => $this->admin_id(),
			)
		);
		$links['type'] = $this->post_link( $menu, $other, 'Own title' );

		$term = wp_insert_term( 'Qualify ' . wp_generate_password( 6, false ), 'category' );
		$this->assertIsArray( $term );
		$links['taxonomy'] = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'taxonomy',
				'menu-item-object'    => 'category',
				'menu-item-object-id' => (int) $term['term_id'],
				'menu-item-title'     => 'Own title',
				'menu-item-status'    => 'publish',
			)
		);

		$this->menu_agent();
		foreach ( $links as $label => $item ) {
			$result = $this->execute_ability( self::ABILITY, $this->rename_args( $menu, $item, '' ) );

			$this->assert_refused( $result, 'steadhand_refused_link_target' );
			$this->assertSame( 'Own title', $this->raw_row( $item )->post_title, "An empty title on the $label link must change nothing." );
		}

		$items = wp_get_nav_menu_items( $menu );
		$shown = array_map( static fn( object $row ): string => (string) $row->title, is_array( $items ) ? $items : array() );
		$this->assertNotEmpty( $shown );
		foreach ( $shown as $title ) {
			$this->assertStringNotContainsString( 'Secret', $title, 'The menu must not show a private post\'s title.' );
		}
	}

	/**
	 * A stored empty title that the agent could not put back, because the linked post is private, makes a rename refused, and nothing
	 * changes. The published case is the one that restores: that is the property test above.
	 */
	public function test_a_rename_of_an_empty_title_whose_post_is_private_is_refused(): void {
		wp_set_current_user( $this->admin_id() );
		$menu = $this->classic_menu( 'Private empty ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Later private' ) );
		$item = $this->post_link( $menu, $post, '' );
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'private',
			)
		);
		$this->menu_agent();

		$result = $this->execute_ability( self::ABILITY, $this->rename_args( $menu, $item, 'Renamed' ) );

		$this->assert_refused( $result, 'steadhand_refused_title_not_plain' );
		$this->assertSame( '', $this->raw_row( $item )->post_title, 'The empty title must stay, since it could not be put back.' );
	}

	/**
	 * Non-standard spaces, invisible, format, private-use, unassigned and separator characters, and variation selectors are refused,
	 * as invalid input, and nothing is created. The message names the non-standard spaces.
	 */
	public function test_non_standard_spaces_and_invisible_characters_are_refused(): void {
		$menu = $this->classic_menu( 'Chars ' . wp_generate_password( 6, false ) );
		$this->custom_item( $menu, 'Existing', 'https://example.com/existing' );
		$this->menu_agent();

		$refused = array(
			'Hangul filler alone'           => "\u{3164}",
			'ideographic space alone'       => "\u{3000}",
			'no-break space alone'          => "\u{00A0}",
			'line separator'                => "A\u{2028}B",
			'paragraph separator'           => "A\u{2029}B",
			'variation selector'            => "A\u{FE0F}",
			'variation selector supplement' => "A\u{E0100}",
			'private use'                   => "A\u{E000}B",
			'unassigned'                    => "A\u{0378}B",
			'combining grapheme joiner'     => "A\u{034F}B",
			'braille blank'                 => "A\u{2800}B",
			'em space'                      => "A\u{2003}B",
		);

		foreach ( $refused as $label => $title ) {
			$result = $this->execute_ability( self::ABILITY, $this->custom_add( $menu, $title ) );

			$this->assert_refused( $result, 'steadhand_invalid_input' );
			$this->assertStringContainsString( 'non-standard spaces', $result->get_error_message(), "The message must name non-standard spaces ($label)." );
		}

		$this->assertSame( 1, $this->count_items( $menu ), 'No refused title may create an item.' );
	}

	/**
	 * Ordinary text still passes: plain ASCII, accented Latin, CJK, Arabic without joiners, and an emoji without a variation selector.
	 */
	public function test_ordinary_text_still_passes_the_character_rules(): void {
		$menu = $this->classic_menu( 'Ordinary ' . wp_generate_password( 6, false ) );
		$this->menu_agent();

		foreach ( array( 'Plain Title', 'Café à la carte', '日本語のメニュー', 'قائمة الطعام', "\u{1F355} Pizza" ) as $title ) {
			$result = $this->execute_ability( self::ABILITY, $this->custom_add( $menu, $title ) );

			$this->assertIsArray( $result, "The title \"$title\" must be accepted." );
		}
	}

	/**
	 * The plain forms the rules keep: a 200-character title, and an &amp; written as such.
	 */
	public function test_the_plain_forms_are_accepted(): void {
		$menu = $this->classic_menu( 'Plain forms ' . wp_generate_password( 6, false ) );
		$this->menu_agent();

		$amp = $this->execute_ability( self::ABILITY, $this->custom_add( $menu, 'Tom &amp; Jerry' ) );
		$this->assertIsArray( $amp );
		$this->assertSame( 'Tom &amp; Jerry', $this->raw_row( (int) $amp['item']['id'] )->post_title );

		$long = $this->execute_ability( self::ABILITY, $this->custom_add( $menu, str_repeat( 'b', 200 ) ) );
		$this->assertIsArray( $long );
	}
}
