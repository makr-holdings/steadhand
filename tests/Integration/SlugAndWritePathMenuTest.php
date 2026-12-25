<?php
/**
 * Menu reads from the batch: the parent link of an item is the one core's get_post_meta() reads, and a rename that changed nothing
 * says so when its item cannot be read back.
 *
 * Each negative test first shows that its fault really happened, so a pass cannot come from another cause. The faults are removed
 * before the control that follows them.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\UpdateMenu;
use Steadhand\Capabilities;
use Steadhand\Pipeline\MenuRules;

/**
 * Covers MenuRules::fresh_state() with an upper-cased duplicate of the parent key, and update-menu's rename to the same title when the
 * read back fails.
 */
final class SlugAndWritePathMenuTest extends MenuWriteTestCase {

	use BlanksReads;

	private const POST_ROW = 'steadhand:post_row';

	/**
	 * Removes the query filter this class added, so later reads are honest again.
	 */
	protected function tearDown(): void {
		$this->stop_blanking();

		parent::tearDown();
	}

	/**
	 * An item-agent with the menu and publish capabilities, for update-menu.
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
	 * A call of update-menu that renames an item to a title.
	 *
	 * @param int    $menu  The menu.
	 * @param int    $item  The item.
	 * @param string $title The title.
	 */
	private function rename( int $menu, int $item, string $title ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'kind'  => 'classic',
				'menu'  => $menu,
				'op'    => 'update',
				'item'  => $item,
				'title' => $title,
			)
		);
	}

	/**
	 * Replaces the parent-link rows of an item with the given rows, in the order given, so the first one has the lowest meta ID.
	 *
	 * @param int   $item Item post ID.
	 * @param array $rows The rows, each with a meta key and a value.
	 */
	private function set_parent_rows( int $item, array $rows ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.SlowDBQuery -- Test fixture: the parent rows are set directly, in an order the meta IDs keep.

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN (%s, %s)", $item, MenuRules::PARENT_META, MenuRules::ORPHANED_META ) );

		foreach ( $rows as $row ) {
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $item,
					'meta_key'   => $row['key'],
					'meta_value' => $row['value'],
				)
			);
		}

		// phpcs:enable

		wp_cache_delete( $item, 'post_meta' );
	}

	/**
	 * Control for the parent link: an item whose parent row has the exact key reads its parent.
	 */
	public function test_control_the_parent_link_is_read_from_the_exact_key(): void {
		$menu   = $this->classic_menu( 'Exact key control ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'EXACT-PARENT', 'https://example.com/exact-parent' );
		$child  = $this->custom_item( $menu, 'EXACT-CHILD', 'https://example.com/exact-child', $parent );

		$this->assertSame( $parent, MenuRules::fresh_state( $child )['parent'] );
	}

	/**
	 * A row whose key is the parent key in upper case is not the parent link: core's get_post_meta() matches the key exactly, and
	 * the database's collation does not. The row comes first by meta ID, so an unexact match would read the other item as the parent.
	 */
	public function test_an_upper_cased_duplicate_parent_key_is_not_read_as_the_parent_link(): void {
		$menu   = $this->classic_menu( 'Exact key ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'REAL-PARENT', 'https://example.com/real-parent' );
		$other  = $this->custom_item( $menu, 'OTHER-TOP', 'https://example.com/other-top' );
		$child  = $this->custom_item( $menu, 'KEY-CHILD', 'https://example.com/key-child', $parent );

		$this->set_parent_rows(
			$child,
			array(
				array(
					'key'   => strtoupper( MenuRules::PARENT_META ),
					'value' => (string) $other,
				),
				array(
					'key'   => MenuRules::PARENT_META,
					'value' => (string) $parent,
				),
			)
		);
		$this->assertSame( $parent, (int) get_post_meta( $child, MenuRules::PARENT_META, true ), 'Core reads the exact key: the real parent.' );

		$state = MenuRules::fresh_state( $child );
		$this->assertNotNull( $state );
		$this->assertSame( $parent, $state['parent'], 'The upper-cased row is not the parent link.' );

		$parents = array();
		foreach ( MenuRules::items_fresh( $this->menu_term( $menu ) ) as $row ) {
			$parents[ $row['id'] ] = $row['parent'];
		}
		$this->assertSame( $parent, $parents[ $child ] ?? null, 'The bulk read agrees with the single read.' );
	}

	/**
	 * Control for the rename: a rename to the title the item has, with the read back working, changes nothing and succeeds.
	 */
	public function test_control_a_rename_to_the_same_title_succeeds_when_the_read_back_works(): void {
		$menu = $this->classic_menu( 'Rename control ' . wp_generate_password( 6, false ) );
		$item = $this->custom_item( $menu, 'SAME-TITLE', 'https://example.com/same-title' );
		$this->menu_agent();

		$result = $this->rename( $menu, $item, 'SAME-TITLE' );

		$this->assertIsArray( $result, 'Control: the no-op rename succeeds on honest reads.' );
		$this->assertFalse( $result['changed'] );
	}

	/**
	 * A rename to the title the item already has changes nothing. When the item cannot be read back, the failure says the call made
	 * no change, as the no-op hide does, and not that the item was changed.
	 */
	public function test_a_rename_to_the_same_title_whose_read_back_fails_does_not_say_it_was_changed(): void {
		$menu = $this->classic_menu( 'Rename no-op ' . wp_generate_password( 6, false ) );
		$item = $this->custom_item( $menu, 'NO-OP-TITLE', 'https://example.com/no-op-title' );
		$this->menu_agent();

		$this->blank_reads_from( self::POST_ROW, UpdateMenu::class, 'read_back' );
		$result  = $this->rename( $menu, $item, 'NO-OP-TITLE' );
		$blanked = $this->blanked;
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the read back.' );
		$this->assertWPError( $result, 'A read back that cannot confirm the item is reported.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertStringNotContainsString( 'was changed', $result->get_error_message(), 'A rename that changed nothing does not say it changed the item.' );
		$this->assertStringContainsString( 'This call made no change', $result->get_error_message() );
		$this->assertSame( 'NO-OP-TITLE', (string) get_post( $item )->post_title, 'The title is unchanged.' );

		$this->assertIsArray( $this->rename( $menu, $item, 'NO-OP-TITLE' ), 'Control: the no-op rename succeeds once the fault is removed.' );
	}
}
