<?php
/**
 * Tests for what steadhand/update-menu returns for an item that get-menu does not list (its linked object is trashed or missing, or a
 * filter leaves it out). Its output carries only the item's own stored label and no address, and nothing from the linked object, from a
 * filter, or from the change log. The negative tests come first. The control shows that a listed item's output is unchanged.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\MenuReader;
use Steadhand\Capabilities;
use Steadhand\Pipeline\MenuRules;

/**
 * Each test runs the ability through the pipeline, as a dedicated agent with steadhand_menus and steadhand_publish.
 */
final class UpdateMenuUnlistedItemTest extends MenuWriteTestCase {

	/**
	 * The ability the tests call.
	 */
	protected const ABILITY = 'steadhand/update-menu';

	/**
	 * The read ability the control compares with.
	 */
	private const READ = 'steadhand/get-menu';

	/**
	 * The linked page's title, and its slug. Neither may reach an output for an unlisted item.
	 */
	private const SECRET_TITLE = 'Quarry Secret Title';

	/**
	 * The linked page's slug.
	 */
	private const SECRET_SLUG = 'quarry-secret-title';

	/**
	 * Pretty permalinks, so that a trashed page's address carries its trashed slug, as it does on a live site.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->permalinks( '/%postname%/' );
	}

	/**
	 * Restores plain permalinks.
	 */
	protected function tearDown(): void {
		$this->permalinks( '' );
		parent::tearDown();
	}

	/**
	 * Sets the permalink structure and flushes the rules.
	 *
	 * @param string $structure The structure, or '' for plain.
	 */
	private function permalinks( string $structure ): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( $structure );
		$wp_rewrite->flush_rules();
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
	 * A call of the ability with a menu, an operation and an item, plus any extra fields.
	 *
	 * @param int                  $menu  The menu.
	 * @param string               $op    The operation.
	 * @param int                  $item  The item.
	 * @param array<string, mixed> $extra Fields the operation takes beyond kind, menu, op and item.
	 * @return mixed
	 */
	private function call( int $menu, string $op, int $item, array $extra = array() ): mixed {
		return $this->execute_ability(
			self::ABILITY,
			array_merge(
				array(
					'kind' => 'classic',
					'menu' => $menu,
					'op'   => $op,
					'item' => $item,
				),
				$extra
			)
		);
	}

	/**
	 * A page with the secret title and slug, in the given status. Returns its ID.
	 *
	 * @param string $status Post status.
	 */
	private function secret_page( string $status = 'publish' ): int {
		return $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => $status,
				'post_title'  => self::SECRET_TITLE,
				'post_name'   => self::SECRET_SLUG,
			)
		);
	}

	/**
	 * A published (or given status) item linked to a page, with the given own label ('' for none). Returns the item's ID, and checks
	 * that the stored title is the label.
	 *
	 * @param int    $menu   Menu term ID.
	 * @param int    $page   The linked page.
	 * @param string $label  The item's own label, or '' for none.
	 * @param string $status Item status.
	 * @param int    $parent_item Parent item, or 0.
	 */
	private function page_item( int $menu, int $page, string $label = '', string $status = 'publish', int $parent_item = 0 ): int {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $page,
				'menu-item-title'     => $label,
				'menu-item-status'    => $status,
				'menu-item-parent-id' => $parent_item,
				'menu-item-position'  => 0,
			)
		);
		$this->assertIsInt( $item, 'The page item fixture must be created.' );
		$this->assertSame( $label, $this->raw_row( $item )->post_title, 'The fixture stores the label it was given.' );

		return $item;
	}

	/**
	 * Asserts that no part of the secret page, nor a trashed-slug marker, appears in the JSON of the value.
	 *
	 * @param mixed  $value The value to encode.
	 * @param string $where What the value is, for the message.
	 */
	private function assert_no_secret( mixed $value, string $where ): void {
		$json = (string) wp_json_encode( $value );

		$this->assertStringNotContainsStringIgnoringCase( 'quarry', $json, "The secret title or slug appeared in $where." );
		$this->assertStringNotContainsString( '__trashed', $json, "A trashed-slug marker appeared in $where." );
		$this->assertStringNotContainsString( 'example.com', $json, "A link address appeared in $where." );
	}

	/**
	 * Asserts that an output's item is the item's own stored label (or '') with no address, and its position is 0.
	 *
	 * @param array<string, mixed> $result The output.
	 * @param int                  $item   The item.
	 * @param string               $label  The expected title.
	 */
	private function assert_own_label_only( array $result, int $item, string $label ): void {
		$this->assertSame( $item, $result['item']['id'] );
		$this->assertSame( $label, $result['item']['title'], 'The title must be the item\'s own stored label.' );
		$this->assertSame( '', $result['item']['url'], 'An unlisted item gets no address.' );
		$this->assertSame( 0, $result['item']['order'] );
	}

	/**
	 * The entry of one item in get-menu's list of a menu, read as the agent reads it.
	 *
	 * @param int $menu The menu.
	 * @param int $item The item.
	 * @return array<string, mixed>|null
	 */
	private function get_menu_entry( int $menu, int $item ): ?array {
		$output = $this->execute_ability(
			self::READ,
			array(
				'kind' => 'classic',
				'id'   => $menu,
			)
		);
		$this->assertIsArray( $output, 'get-menu must answer.' );

		foreach ( $output['items'] as $entry ) {
			if ( (int) $entry['id'] === $item ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * An item linked to a trashed page, with no label, is hidden. The output's title and url are '' and the page's title, slug and
	 * trashed marker appear nowhere in the output, or in the change log row the call wrote.
	 */
	public function test_hide_of_an_unlabelled_item_linked_to_a_trashed_page_returns_no_derived_title_or_address(): void {
		$menu = $this->classic_menu( 'Trashed hide ' . wp_generate_password( 6, false ) );
		$page = $this->secret_page();
		$item = $this->page_item( $menu, $page );
		wp_trash_post( $page );

		$agent  = $this->menu_agent();
		$result = $this->call( $menu, 'hide', $item );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['item']['hidden'] );
		$this->assert_own_label_only( $result, $item, '' );
		$this->assert_no_secret( $result, 'the output' );
		$this->assert_no_secret( $this->latest_row( $agent ), 'the change log row' );
	}

	/**
	 * A show of an item the agent hid while its page was live, after the page was trashed, is refused, and the refusal reveals nothing.
	 */
	public function test_show_of_an_item_whose_page_was_trashed_reveals_nothing_in_the_refusal(): void {
		$menu = $this->classic_menu( 'Trashed show ' . wp_generate_password( 6, false ) );
		$page = $this->secret_page();
		$item = $this->page_item( $menu, $page );
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );

		wp_trash_post( $page );
		$result = $this->call( $menu, 'show', $item );

		if ( is_array( $result ) ) {
			$this->assertFalse( $result['item']['hidden'] );
			$this->assert_own_label_only( $result, $item, '' );
		} else {
			$this->assertWPError( $result );
		}
		$this->assert_no_secret( $result instanceof \WP_Error ? array( $result->get_error_code(), $result->get_error_message(), $result->get_error_data() ) : $result, 'the show output' );
	}

	/**
	 * A move of an unlabelled item linked to a trashed page: its output has no title from the page and no address.
	 */
	public function test_move_of_an_unlabelled_item_linked_to_a_trashed_page_returns_no_derived_title_or_address(): void {
		$menu   = $this->classic_menu( 'Trashed move ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Visible parent', 'https://example.com/parent' );
		$page   = $this->secret_page();
		$item   = $this->page_item( $menu, $page );
		wp_trash_post( $page );

		$agent  = $this->menu_agent();
		$result = $this->call(
			$menu,
			'move',
			$item,
			array(
				'parent' => $parent,
				'after'  => 0,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( $parent, $result['item']['parent'] );
		$this->assert_own_label_only( $result, $item, '' );
		$this->assert_no_secret( $result, 'the move output' );
		$this->assert_no_secret( $this->latest_row( $agent ), 'the change log row' );
	}

	/**
	 * A title on an unlabelled item linked to a trashed page is refused, because the item could not be put back. The refusal reveals nothing.
	 */
	public function test_title_on_an_unlabelled_item_linked_to_a_trashed_page_is_refused_and_reveals_nothing(): void {
		$menu = $this->classic_menu( 'Trashed title ' . wp_generate_password( 6, false ) );
		$page = $this->secret_page();
		$item = $this->page_item( $menu, $page );
		wp_trash_post( $page );

		$this->menu_agent();
		$result = $this->call( $menu, 'update', $item, array( 'title' => 'Fresh label' ) );

		$this->assertWPError( $result );
		$this->assert_no_secret( array( $result->get_error_code(), $result->get_error_message(), $result->get_error_data() ), 'the refusal' );
	}

	/**
	 * A title on an item with its own label, linked to a trashed page, is allowed: the output has the new label and no address.
	 */
	public function test_title_on_a_labelled_item_linked_to_a_trashed_page_returns_the_new_label_and_no_address(): void {
		$menu = $this->classic_menu( 'Trashed label ' . wp_generate_password( 6, false ) );
		$page = $this->secret_page();
		$item = $this->page_item( $menu, $page, 'Label' );
		wp_trash_post( $page );

		$agent  = $this->menu_agent();
		$result = $this->call( $menu, 'update', $item, array( 'title' => 'Renamed' ) );

		$this->assertIsArray( $result );
		$this->assert_own_label_only( $result, $item, 'Renamed' );
		$this->assert_no_secret( $result, 'the output' );
		$this->assert_no_secret( $this->latest_row( $agent ), 'the change log row' );
	}

	/**
	 * An item with its own label 'Label', linked to a trashed page: hide returns the label and no address.
	 */
	public function test_hide_of_a_labelled_item_linked_to_a_trashed_page_returns_its_label_and_no_address(): void {
		$menu = $this->classic_menu( 'Labelled hide ' . wp_generate_password( 6, false ) );
		$page = $this->secret_page();
		$item = $this->page_item( $menu, $page, 'Label' );
		wp_trash_post( $page );

		$this->menu_agent();
		$result = $this->call( $menu, 'hide', $item );

		$this->assertIsArray( $result );
		$this->assert_own_label_only( $result, $item, 'Label' );
		$this->assert_no_secret( $result, 'the output' );
	}

	/**
	 * An unlabelled item linked to a page that was deleted permanently: hide returns no title, no address, and no notice or error.
	 */
	public function test_hide_of_an_unlabelled_item_linked_to_a_deleted_page_derives_nothing(): void {
		$menu = $this->classic_menu( 'Deleted page ' . wp_generate_password( 6, false ) );
		$page = $this->secret_page();
		$item = $this->page_item( $menu, $page );
		// Core removes the menu items of a deleted post through its own delete hooks, so the row is removed directly, which
		// leaves the item linked to a page that no longer exists, as a missing object does.
		global $wpdb;
		$wpdb->delete( $wpdb->posts, array( 'ID' => $page ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A missing linked object.
		clean_post_cache( $page );
		$this->assertNotNull( get_post( $item ), 'The item must still exist.' );

		$this->menu_agent();
		$result = $this->call( $menu, 'hide', $item );

		$this->assertIsArray( $result );
		$this->assert_own_label_only( $result, $item, '' );
		$this->assert_no_secret( $result, 'the output' );
	}

	/**
	 * An unlabelled item linked to a term that was deleted: hide returns no title, no address, and no notice or error.
	 */
	public function test_hide_of_an_unlabelled_item_linked_to_a_deleted_term_derives_nothing(): void {
		$menu = $this->classic_menu( 'Deleted term ' . wp_generate_password( 6, false ) );
		$term = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Quarry Secret Term',
				'slug'     => self::SECRET_SLUG,
			)
		);
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'taxonomy',
				'menu-item-object'    => 'category',
				'menu-item-object-id' => $term,
				'menu-item-title'     => '',
				'menu-item-status'    => 'publish',
				'menu-item-position'  => 0,
			)
		);
		$this->assertIsInt( $item );
		// As for a page, the term row is removed directly, so the item is left linked to a term that does not exist.
		global $wpdb;
		$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => $term ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A missing linked object.
		$wpdb->delete( $wpdb->terms, array( 'term_id' => $term ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A missing linked object.
		clean_term_cache( $term, 'category' );
		$this->assertFalse( (bool) get_term( $term, 'category' ), 'The term must be gone.' );
		$this->assertNotNull( get_post( $item ), 'The item must still exist.' );

		$this->menu_agent();
		$result = $this->call( $menu, 'hide', $item );

		$this->assertIsArray( $result );
		$this->assert_own_label_only( $result, $item, '' );
		$this->assert_no_secret( $result, 'the output' );
	}

	/**
	 * A filter on wp_get_nav_menu_items removes an item linked to a private page with a secret title. hide returns no title from the page,
	 * no permalink, and nothing else of the page.
	 */
	public function test_hide_of_an_item_a_filter_removes_reveals_neither_the_private_title_nor_its_address(): void {
		$menu = $this->classic_menu( 'Filtered ' . wp_generate_password( 6, false ) );
		$page = $this->secret_page( 'private' );
		$item = $this->page_item( $menu, $page );
		$this->on(
			'wp_get_nav_menu_items',
			static fn( array $items ): array => array_values(
				array_filter( $items, static fn( $entry ): bool => (int) $entry->ID !== $item )
			),
			10,
			3
		);

		$agent  = $this->menu_agent();
		$result = $this->call( $menu, 'hide', $item );

		$this->assertIsArray( $result );
		$this->assert_own_label_only( $result, $item, '' );
		$this->assert_no_secret( $result, 'the output' );
		$this->assert_no_secret( $this->latest_row( $agent ), 'the change log row' );
	}

	/**
	 * A the_title and a wp_setup_nav_menu_item filter that return a marker: the marker is not in the output of an unlisted item.
	 */
	public function test_a_title_filter_marker_is_not_in_the_output_of_an_unlisted_item(): void {
		$menu = $this->classic_menu( 'Marker ' . wp_generate_password( 6, false ) );
		$page = $this->secret_page();
		$item = $this->page_item( $menu, $page );
		wp_trash_post( $page );
		$this->on(
			'the_title',
			static fn(): string => 'MARKER-THE-TITLE',
			10,
			2
		);
		$this->on(
			'wp_setup_nav_menu_item',
			static function ( mixed $setup ): mixed {
				if ( $setup instanceof \WP_Post ) {
					$setup->title = 'MARKER-SETUP';
				}

				return $setup;
			}
		);

		$this->menu_agent();
		$result = $this->call( $menu, 'hide', $item );

		$this->assertIsArray( $result );
		$this->assert_own_label_only( $result, $item, '' );
		$this->assertStringNotContainsString( 'MARKER', (string) wp_json_encode( $result ) );
	}

	/**
	 * Control: a listed item's output is what get-menu lists for it, with the title and address get-menu shows. A hide of a live page item
	 * (its title comes from the page) and of a custom link both match get-menu's entry.
	 */
	public function test_control_a_listed_items_output_equals_get_menus_entry(): void {
		$menu   = $this->classic_menu( 'Control ' . wp_generate_password( 6, false ) );
		$page   = $this->secret_page();
		$linked = $this->page_item( $menu, $page );
		$custom = $this->custom_item( $menu, 'Plain', 'https://example.com/plain' );

		$this->menu_agent();

		foreach ( array( $linked, $custom ) as $item ) {
			$result = $this->call( $menu, 'hide', $item );
			$this->assertIsArray( $result );

			$entry = $this->get_menu_entry( $menu, $item );
			$this->assertNotNull( $entry, 'get-menu must list the item.' );
			$this->assertSame( $entry, $result['item'] );
		}

		$this->assertSame( self::SECRET_TITLE, $this->get_menu_entry( $menu, $linked )['title'], 'The listed page item shows its page title, as before.' );
	}

	/**
	 * The builder reads only the row and the stored meta it is given: a hand-made draft row with a label gives the label, the stored
	 * type, object and parent, order 0, and no address.
	 */
	public function test_stored_item_builds_from_the_row_and_the_stored_meta_only(): void {
		$row = new \WP_Post(
			(object) array(
				'ID'          => 41,
				'post_type'   => 'nav_menu_item',
				'post_status' => 'draft',
				'post_title'  => 'Label',
				'menu_order'  => 7,
			)
		);

		$item = MenuReader::stored_item(
			$row,
			array(
				'_menu_item_type'      => 'post_type',
				'_menu_item_object'    => 'page',
				'_menu_item_object_id' => '12',
				MenuRules::PARENT_META => '5',
			)
		);

		$this->assertSame(
			array(
				'id'          => 41,
				'title'       => 'Label',
				'url'         => '',
				'type'        => 'post_type',
				'object'      => 'page',
				'object_id'   => 12,
				'parent'      => 5,
				'order'       => 0,
				'target'      => '',
				'classes'     => array(),
				'description' => '',
				'hidden'      => true,
			),
			$item
		);
		$this->assertSame( array_keys( MenuReader::item_schema()['properties'] ), array_keys( $item ) );
	}

	/**
	 * The builder gives a custom link the same mapping as get-menu, cuts an over-long label, and clamps a parent and meta values that
	 * are not what they should be, without a notice.
	 */
	public function test_stored_item_maps_a_custom_link_clamps_values_and_gives_no_address(): void {
		$row = new \WP_Post(
			(object) array(
				'ID'          => 42,
				'post_type'   => 'nav_menu_item',
				'post_status' => 'publish',
				'post_title'  => str_repeat( 'a', 1500 ),
				'menu_order'  => 3,
			)
		);

		$item = MenuReader::stored_item(
			$row,
			array(
				'_menu_item_type'      => 'custom',
				'_menu_item_object'    => 'custom',
				'_menu_item_object_id' => '42',
				MenuRules::PARENT_META => '-1',
				'_menu_item_url'       => 'https://example.com/secret',
			)
		);

		$this->assertSame( '', $item['object'] );
		$this->assertSame( 0, $item['object_id'] );
		$this->assertSame( 0, $item['parent'] );
		$this->assertSame( '', $item['url'] );
		$this->assertFalse( $item['hidden'] );
		$this->assertSame( str_repeat( 'a', 1000 ), $item['title'] );

		$odd = MenuReader::stored_item( $row, array( MenuRules::PARENT_META => array( '3' ) ) );
		$this->assertSame( 0, $odd['parent'] );
		$this->assertSame( '', $odd['type'] );
	}
}
