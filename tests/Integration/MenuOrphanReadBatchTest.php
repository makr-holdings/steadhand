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

	/**
	 * The orphan mark is matched by its exact key. A row whose key is an upper-case variant of it is matched by the collation of the SQL, but
	 * it is not the mark: the item is not an orphan. The control, with the exact key, is an orphan.
	 */
	public function test_a_row_whose_key_is_an_upper_case_variant_of_the_orphan_mark_is_not_the_mark(): void {
		global $wpdb;

		$menu    = $this->classic_menu( 'Orphan key case ' . wp_generate_password( 6, false ) );
		$exact   = $this->custom_item( $menu, 'Exact', 'https://example.com/exact' );
		$variant = $this->custom_item( $menu, 'Variant', 'https://example.com/variant' );
		$this->orphan_in_table_only( $exact );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A row with an upper-case key, on purpose.
			$wpdb->postmeta,
			array(
				'post_id'    => $variant,
				'meta_key'   => strtoupper( MenuRules::ORPHANED_META ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The variant key under test.
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A fixed value.
			)
		);

		$rows = MenuRules::items_fresh( $this->menu_term( $menu ) );

		$this->assertTrue( $this->orphan_row( $rows, $exact )['orphaned'], 'Control: the exact key is the mark.' );
		$this->assertFalse( $this->orphan_row( $rows, $variant )['orphaned'], 'An upper-case variant of the key is not the mark.' );
	}

	/**
	 * Writes a parent row straight into the table, as a second row for the item.
	 *
	 * @param int $item      The item.
	 * @param int $parent_id The parent ID the row stores.
	 */
	private function insert_parent_row( int $item, int $parent_id ): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A parent row written behind the cache, on purpose.
			$wpdb->postmeta,
			array(
				'post_id'    => $item,
				'meta_key'   => MenuRules::PARENT_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A fixed core key.
				'meta_value' => (string) $parent_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The stored value under test.
			)
		);
	}

	/**
	 * With two parent rows for one item, the first by meta ID is the parent, as get_post_meta() gives it.
	 */
	public function test_with_two_parent_rows_the_first_by_meta_id_is_the_parent(): void {
		global $wpdb;

		$menu   = $this->classic_menu( 'Orphan parent rows ' . wp_generate_password( 6, false ) );
		$first  = $this->custom_item( $menu, 'First parent', 'https://example.com/first' );
		$second = $this->custom_item( $menu, 'Second parent', 'https://example.com/second' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child' );

		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the item's parent rows are replaced.
			$wpdb->postmeta,
			array(
				'post_id'  => $child,
				'meta_key' => MenuRules::PARENT_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A fixed core key.
			)
		);
		$this->insert_parent_row( $child, $first );
		$this->insert_parent_row( $child, $second );
		wp_cache_delete( $child, 'post_meta' );

		$row = $this->orphan_row( MenuRules::items_fresh( $this->menu_term( $menu ) ), $child );

		$this->assertSame( $first, $row['parent'], 'The first parent row by meta ID is the parent.' );
	}
}
