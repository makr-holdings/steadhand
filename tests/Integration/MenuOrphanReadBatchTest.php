<?php
/**
 * The orphan mark of a menu item on the rows a decision uses (MenuRules::items_fresh()). The mark is read with a checked read of the item's
 * meta rows, together with the parent link, so a failed meta cache fill cannot hide it, and a failed checked read marks every item as an
 * orphan: each caller of items_fresh() refuses an orphan, so the refusal is the safe answer.
 *
 * Each negative test first shows that its fault really happened (a counter on the statement), so a pass cannot come from another cause.
 * Every filter added is removed by clear_faults().
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Pipeline\MenuRules;

/**
 * The orphan mark on the fresh rows of a menu.
 */
final class MenuOrphanReadBatchTest extends MenuWriteTestCase {

	use ReadFaults;

	protected function tearDown(): void {
		$this->clear_faults();
		parent::tearDown();
	}

	/**
	 * Writes an orphan mark straight into the table, with the item's cached meta cleared, so no cache holds it.
	 *
	 * @param int $item The item.
	 */
	private function orphan_in_table_only( int $item ): void {
		global $wpdb;

		$row = array(
			'post_id'    => $item,
			'meta_key'   => MenuRules::ORPHANED_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A fixed core key.
			'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A fixed value.
		);
		$wpdb->insert( $wpdb->postmeta, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A mark written behind the cache, on purpose.
		wp_cache_delete( $item, 'post_meta' );
	}

	/**
	 * The row of an item in a list of rows, or null.
	 *
	 * @param array<int, array<string, mixed>> $rows The rows.
	 * @param int                              $id   The item.
	 * @return array<string, mixed>|null
	 */
	private function orphan_row( array $rows, int $id ): ?array {
		foreach ( $rows as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Control: a mark in the table is read by items_fresh(), and an item without one is not an orphan.
	 */
	public function test_control_items_fresh_reads_a_stored_orphan_mark_and_no_mark_is_not_an_orphan(): void {
		$menu  = $this->classic_menu( 'Orphan read control ' . wp_generate_password( 6, false ) );
		$plain = $this->custom_item( $menu, 'Plain', 'https://example.com/plain' );
		$mark  = $this->custom_item( $menu, 'Marked', 'https://example.com/marked' );
		$this->orphan_in_table_only( $mark );

		$rows = MenuRules::items_fresh( $this->menu_term( $menu ) );

		$this->assertTrue( $this->orphan_row( $rows, $mark )['orphaned'], 'The stored mark is read.' );
		$this->assertFalse( $this->orphan_row( $rows, $plain )['orphaned'], 'An item with no mark is not an orphan.' );
	}

	/**
	 * The meta cache fill of items_fresh() is blanked, so the cache holds nothing for the items. The orphan mark in the table is still
	 * read, through the checked read, and the item is an orphan.
	 */
	public function test_a_blanked_meta_cache_fill_does_not_hide_a_stored_orphan_mark(): void {
		global $wpdb;

		$menu = $this->classic_menu( 'Orphan read fill ' . wp_generate_password( 6, false ) );
		$item = $this->custom_item( $menu, 'Marked', 'https://example.com/fill' );
		$this->orphan_in_table_only( $item );

		$reads = 0;
		$this->blank_shape( "FROM $wpdb->postmeta WHERE post_id IN", MenuRules::class, 'items_fresh', '', $reads );
		$rows = MenuRules::items_fresh( $this->menu_term( $menu ) );
		$this->clear_faults();

		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the meta cache fill.' );
		$this->assertTrue( $this->orphan_row( $rows, $item )['orphaned'], 'The checked read of the mark is not hidden by the failed cache fill.' );
	}

	/**
	 * A failed checked read of the links marks every item as an orphan and as having no readable parent, so each caller refuses it: nothing is
	 * taken for top level or for an unmarked item.
	 */
	public function test_a_failed_checked_read_of_the_links_marks_every_item_as_an_orphan(): void {
		$menu = $this->classic_menu( 'Orphan read blank ' . wp_generate_password( 6, false ) );
		$item = $this->custom_item( $menu, 'Plain', 'https://example.com/blank' );
		$this->assertFalse( $this->orphan_row( MenuRules::items_fresh( $this->menu_term( $menu ) ), $item )['orphaned'], 'Control: a plain item is not an orphan.' );

		$reads = 0;
		$this->blank_shape( 'steadhand:menu_links', '', '', null, $reads );
		$rows = MenuRules::items_fresh( $this->menu_term( $menu ) );
		$this->clear_faults();

		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the checked read.' );
		$row = $this->orphan_row( $rows, $item );
		$this->assertTrue( $row['orphaned'], 'An unreadable link is refused as an orphan.' );
		$this->assertSame( -1, $row['parent'], 'An unreadable parent link is not top level.' );
	}
}
