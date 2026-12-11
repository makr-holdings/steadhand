<?php
/**
 * The menu rows that update-menu decides on are read from the database, not through the query or meta caches: a parent link or an
 * orphan mark changed behind the cache must be seen by the ability's check and by the writer's own check.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\MenuRules;
use Steadhand\Pipeline\MenuWriter;

/**
 * Each negative test builds the menu, reads its rows with MenuRules::items_raw() (which primes the meta cache, as the stale case needs),
 * changes one row behind the cache with $wpdb (no cache clear, as another request would), then runs the ability as a menu agent and
 * asserts the refusal with nothing changed. Each stale case is named for the row it changes. The positive controls use the same
 * operations on fresh data, so a refusal of everything cannot pass them.
 */
final class MenuRowsFreshTest extends MenuWriteTestCase {

	/**
	 * Makes the current user the menu agent: it may change menus and publish in them.
	 */
	private function menu_agent(): void {
		$this->act_as_agent(
			array(
				Capabilities::MENUS   => true,
				Capabilities::PUBLISH => true,
			)
		);
	}

	/**
	 * A call of the ability, for a menu.
	 *
	 * @param array<string, mixed> $args The input, without kind.
	 */
	private function call( array $args ): mixed {
		return $this->execute_ability( self::UPDATE, array( 'kind' => 'classic' ) + $args );
	}

	/**
	 * A top-level chain of published items, each under the one before it, with the given number of levels. Returns the last item.
	 *
	 * @param int $menu   The menu.
	 * @param int $levels The number of items in the chain.
	 */
	private function chain( int $menu, int $levels ): int {
		$parent = 0;
		for ( $i = 1; $i <= $levels; ++$i ) {
			$parent = $this->custom_item( $menu, "Chain $i", "https://example.com/chain-$i", $parent );
		}

		return $parent;
	}

	/**
	 * Replaces a post meta value in the table only. The object cache keeps the value it had.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param string $value   The stored value.
	 */
	private function meta_behind_cache( int $post_id, string $key, string $value ): void {
		global $wpdb;

		// A change made behind the cache, on purpose: the rows are written with $wpdb, and the cache is not cleared.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$wpdb->delete(
			$wpdb->postmeta,
			array(
				'post_id'  => $post_id,
				'meta_key' => $key,
			)
		);
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $post_id,
				'meta_key'   => $key,
				'meta_value' => $value,
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	}

	/**
	 * Sets an item's stored parent in the table only.
	 *
	 * @param int $item_id   Item ID.
	 * @param int $parent_id Parent item ID, or 0 for the top level.
	 */
	private function parent_behind_cache( int $item_id, int $parent_id ): void {
		$this->meta_behind_cache( $item_id, MenuRules::PARENT_META, (string) $parent_id );
	}

	/**
	 * Changes an item's status in the table only. The object cache keeps the value it had.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  The new status.
	 */
	private function status_behind_cache( int $post_id, string $status ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
	}

	/**
	 * The number of menu items of any status, read from the table.
	 */
	private function item_count(): int {
		global $wpdb;

		// A constant count, read from the table on purpose.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A constant query.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'nav_menu_item'" );
	}

	/**
	 * The row of an item in a menu's rows, or null.
	 *
	 * @param array<int, array{id: int, parent: int, order: int, status: string, orphaned: bool, post: \WP_Post}> $rows The rows.
	 * @param int                                                                                                 $id   The item.
	 */
	private function row_of( array $rows, int $id ): ?array {
		foreach ( $rows as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Runs a call with the object cache invalidation suspended, and switches it back on afterwards.
	 *
	 * @param callable $work The work.
	 */
	private function suspended( callable $work ): mixed {
		wp_suspend_cache_invalidation( true );
		try {
			return $work();
		} finally {
			wp_suspend_cache_invalidation( false );
		}
	}

	/**
	 * Add under a parent whose stored chain is too deep for a new level, changed behind the cache. The cache says the parent is at the
	 * top level, so the rows would allow the add; the stored chain (four levels above the parent, so the new item would be the fifth)
	 * refuses it. Depends on the depth check in UpdateMenu::add(), which reads the rows.
	 *
	 * What this distinguishes: the parent's own link is the row that changed. The writer's parent-state comparison reads that row fresh and
	 * already refuses a changed parent (steadhand_refused_content_changed), with or without the fix. So this test tells the two apart
	 * only by the refusal code, which is the ability's menu-depth code with the fix. The ancestor form below is the real proof.
	 */
	public function test_add_refuses_a_parent_whose_chain_is_too_deep_behind_the_cache(): void {
		$menu   = $this->classic_menu( 'Rows depth add ' . wp_generate_password( 6, false ) );
		$deep   = $this->chain( $menu, 3 );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$term   = $this->menu_term( $menu );
		MenuRules::items_raw( $term );
		$this->parent_behind_cache( $parent, $deep );
		$before = $this->item_count();
		$this->menu_agent();

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'add',
				'type'   => 'custom',
				'url'    => 'https://example.com/new',
				'title'  => 'New',
				'parent' => $parent,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_menu_depth' );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
	}

	/**
	 * Positive control for the add above, the other way round: a parent moved to the top level behind the cache takes an add. The cache
	 * says the parent is four levels deep; the stored parent is none, so the add is allowed. Fails without the fix (the cached chain
	 * refuses it).
	 */
	public function test_add_is_allowed_under_a_parent_moved_to_the_top_level_behind_the_cache(): void {
		$menu   = $this->classic_menu( 'Rows depth moved up ' . wp_generate_password( 6, false ) );
		$deep   = $this->chain( $menu, 3 );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent', $deep );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->parent_behind_cache( $parent, 0 );
		$before = $this->item_count();
		$this->menu_agent();

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'add',
				'type'   => 'custom',
				'url'    => 'https://example.com/new',
				'title'  => 'New',
				'parent' => $parent,
			)
		);

		$this->assertIsArray( $result, 'The add must succeed: the parent is at the top level.' );
		$this->assertSame( $before + 1, $this->item_count(), 'The add must create one item.' );
	}

	/**
	 * Add under a parent marked as orphaned (not yet saved to a menu) by a mark added behind the cache. The rows say the parent is not
	 * orphaned, so only a read of the stored mark refuses the add. Depends on the orphan check in UpdateMenu::add().
	 */
	public function test_add_refuses_a_parent_marked_orphaned_behind_the_cache(): void {
		$menu   = $this->classic_menu( 'Rows orphan add ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->meta_behind_cache( $parent, MenuRules::ORPHANED_META, '1' );
		$before = $this->item_count();
		$this->menu_agent();

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'add',
				'type'   => 'custom',
				'url'    => 'https://example.com/new',
				'title'  => 'New',
				'parent' => $parent,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_unsupported_item' );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
	}

	/**
	 * Move under a new parent whose stored chain is too deep, changed behind the cache. The item and its subtree would be deeper than
	 * four levels there; the rows, which say the parent is at the top level, would allow it. Depends on the depth in MenuRules::plan_move(),
	 * which reads the rows.
	 *
	 * What this distinguishes: the new parent's own link is the row that changed, and the move's state comparison reads the new parent
	 * fresh, so without the fix this is refused as steadhand_refused_content_changed too. The test tells the two apart only by the
	 * refusal code. The writer's plan read is proved by test_writer_move_refuses_a_plan_that_became_too_deep_after_the_ability_read.
	 */
	public function test_move_refuses_a_new_parent_whose_chain_is_too_deep_behind_the_cache(): void {
		$menu   = $this->classic_menu( 'Rows depth move ' . wp_generate_password( 6, false ) );
		$deep   = $this->chain( $menu, 3 );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$moved  = $this->custom_item( $menu, 'Moved', 'https://example.com/moved' );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->parent_behind_cache( $parent, $deep );
		$this->menu_agent();

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'move',
				'item'   => $moved,
				'parent' => $parent,
				'after'  => 0,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_menu_depth' );
		$this->assertSame( 0, (int) get_post_meta( $moved, MenuRules::PARENT_META, true ), 'The item must stay at the top level.' );
	}

	/**
	 * Move under one of the item's own descendants, which became its child behind the cache. The rows call the new parent a top-level
	 * item, so they allow the move, which would make a loop of two items. The stored link refuses it (invalid input), and nothing changes.
	 * Depends on the cycle check in MenuRules::plan_move(), which reads the rows.
	 *
	 * What this distinguishes: the new parent's own link changed, and the move's state comparison reads that row fresh, so without the
	 * fix this is refused as steadhand_refused_content_changed too. The test tells the two apart only by the refusal code
	 * (steadhand_invalid_input). The cycle is not rejected by the writer's plan read here; the state check comes first.
	 */
	public function test_move_refuses_a_new_parent_that_became_its_child_behind_the_cache(): void {
		$menu    = $this->classic_menu( 'Rows cycle move ' . wp_generate_password( 6, false ) );
		$moved   = $this->custom_item( $menu, 'Moved', 'https://example.com/moved' );
		$becomes = $this->custom_item( $menu, 'Becomes child', 'https://example.com/child' );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->parent_behind_cache( $becomes, $moved );
		$this->menu_agent();

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'move',
				'item'   => $moved,
				'parent' => $becomes,
				'after'  => 0,
			)
		);

		$this->assert_refused( $result, 'steadhand_invalid_input' );
		$this->assertSame( $moved, (int) get_post_meta( $becomes, MenuRules::PARENT_META, true ), 'The stored link must be the one the test made.' );
		$this->assertSame( 0, (int) get_post_meta( $moved, MenuRules::PARENT_META, true ), 'The moved item must stay at the top level.' );
	}

	/**
	 * Show of a hidden item whose parent chain became a loop behind the cache. The rows call the chain fine, so the show would proceed and
	 * publish an item in a loop; the stored links make the depth undefined, and the show is refused as an unsupported item. Depends on the
	 * depth check in UpdateMenu::show(), which reads the rows.
	 */
	public function test_show_refuses_an_item_whose_parent_chain_loops_behind_the_cache(): void {
		$menu   = $this->classic_menu( 'Rows loop show ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		$this->assertIsArray(
			$this->call(
				array(
					'menu' => $menu,
					'op'   => 'hide',
					'item' => $child,
				)
			),
			'The child fixture must be hidden by Steadhand.'
		);
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->parent_behind_cache( $parent, $child );

		$result = $this->call(
			array(
				'menu' => $menu,
				'op'   => 'show',
				'item' => $child,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_unsupported_item' );
		$this->assertSame( 'draft', $this->raw_row( $child )->post_status, 'The child must stay hidden.' );
	}

	/**
	 * Positive control: an add under a parent whose chain is one level short of the cap, read fresh, still succeeds.
	 */
	public function test_positive_add_under_a_parent_one_level_short_of_the_cap_succeeds(): void {
		$menu   = $this->classic_menu( 'Rows positive add ' . wp_generate_password( 6, false ) );
		$parent = $this->chain( $menu, 3 );
		$this->menu_agent();

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'add',
				'type'   => 'custom',
				'url'    => 'https://example.com/new',
				'title'  => 'New',
				'parent' => $parent,
			)
		);

		$this->assertIsArray( $result, 'An add that makes the fourth level must succeed.' );
	}

	/**
	 * Positive control: a move under a shallow, visible parent, with nothing changed behind the cache, succeeds.
	 */
	public function test_positive_move_under_a_fresh_shallow_parent_succeeds(): void {
		$menu   = $this->classic_menu( 'Rows positive move ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$moved  = $this->custom_item( $menu, 'Moved', 'https://example.com/moved' );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->menu_agent();

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'move',
				'item'   => $moved,
				'parent' => $parent,
				'after'  => 0,
			)
		);

		$this->assertIsArray( $result, 'The move must succeed.' );
		$this->assertSame( $parent, (int) get_post_meta( $moved, MenuRules::PARENT_META, true ), 'The item must be under the parent.' );
	}

	/**
	 * Compares items_fresh() with items_raw(): a parent link changed behind a primed cache. items_raw() still returns the cached parent, and
	 * items_fresh() returns the stored one.
	 */
	public function test_items_fresh_returns_the_stored_parent_where_items_raw_returns_the_cached_one(): void {
		$menu   = $this->classic_menu( 'Rows unit parent ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$other  = $this->custom_item( $menu, 'Other', 'https://example.com/other' );
		$item   = $this->custom_item( $menu, 'Item', 'https://example.com/item', $parent );
		$term   = $this->menu_term( $menu );
		MenuRules::items_raw( $term );
		$this->parent_behind_cache( $item, $other );

		$this->assertSame( $parent, $this->row_of( MenuRules::items_raw( $term ), $item )['parent'], 'items_raw() keeps the cached parent.' );
		$this->assertSame( $other, $this->row_of( MenuRules::items_fresh( $term ), $item )['parent'], 'items_fresh() reads the stored parent.' );
	}

	/**
	 * Reads an orphan mark that was added behind a primed cache: items_fresh() sees it, items_raw() does not.
	 */
	public function test_items_fresh_reads_an_orphan_mark_added_behind_the_cache(): void {
		$menu = $this->classic_menu( 'Rows unit orphan ' . wp_generate_password( 6, false ) );
		$item = $this->custom_item( $menu, 'Item', 'https://example.com/item' );
		$term = $this->menu_term( $menu );
		MenuRules::items_raw( $term );
		$this->meta_behind_cache( $item, MenuRules::ORPHANED_META, '1' );

		$this->assertFalse( $this->row_of( MenuRules::items_raw( $term ), $item )['orphaned'], 'items_raw() keeps the cached mark.' );
		$this->assertTrue( $this->row_of( MenuRules::items_fresh( $term ), $item )['orphaned'], 'items_fresh() reads the stored mark.' );
	}

	/**
	 * Reads the stored parent while core's cache invalidation is suspended: items_fresh() does not depend on it.
	 */
	public function test_items_fresh_reads_the_stored_parent_while_the_cache_invalidation_is_suspended(): void {
		$menu   = $this->classic_menu( 'Rows unit suspended ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$other  = $this->custom_item( $menu, 'Other', 'https://example.com/other' );
		$item   = $this->custom_item( $menu, 'Item', 'https://example.com/item', $parent );
		$term   = $this->menu_term( $menu );
		MenuRules::items_raw( $term );
		$this->parent_behind_cache( $item, $other );

		$rows = $this->suspended( fn(): array => MenuRules::items_fresh( $term ) );

		$this->assertSame( $other, $this->row_of( $rows, $item )['parent'], 'items_fresh() reads the stored parent while suspended.' );
	}

	/**
	 * Reads a post's status from the table even when core would split the query, as it does on a persistent object cache:
	 * then the posts come from the object cache. The status changed behind the cache must be seen. Fails if the split is not switched off.
	 */
	public function test_items_fresh_reads_post_status_from_the_table_when_core_would_split_the_query(): void {
		$menu = $this->classic_menu( 'Rows unit split ' . wp_generate_password( 6, false ) );
		$item = $this->custom_item( $menu, 'Item', 'https://example.com/item' );
		$term = $this->menu_term( $menu );
		MenuRules::items_raw( $term );
		$this->status_behind_cache( $item, 'draft' );
		$this->on( 'split_the_query', static fn(): bool => true );

		$this->assertSame( 'draft', $this->row_of( MenuRules::items_fresh( $term ), $item )['status'], 'items_fresh() reads the stored status.' );
	}

	/**
	 * Guard: items_fresh() takes a fixed number of queries whatever the size of the menu. A 30-item menu costs as much as a 3-item one,
	 * and no item costs a query of its own. This would also hold for items_raw(), so it is a guard, not a proof of the fix.
	 */
	public function test_items_fresh_costs_the_same_number_of_queries_for_a_small_and_a_large_menu(): void {
		global $wpdb;

		$small = $this->classic_menu( 'Rows count small ' . wp_generate_password( 6, false ) );
		for ( $i = 1; $i <= 3; ++$i ) {
			$this->custom_item( $small, "Small $i", "https://example.com/small-$i" );
		}
		$large = $this->classic_menu( 'Rows count large ' . wp_generate_password( 6, false ) );
		for ( $i = 1; $i <= 30; ++$i ) {
			$this->custom_item( $large, "Large $i", "https://example.com/large-$i" );
		}

		$before = $wpdb->num_queries;
		$this->assertCount( 3, MenuRules::items_fresh( $this->menu_term( $small ) ) );
		$small_count = $wpdb->num_queries - $before;

		$before = $wpdb->num_queries;
		$this->assertCount( 30, MenuRules::items_fresh( $this->menu_term( $large ) ) );
		$large_count = $wpdb->num_queries - $before;

		$this->assertSame( $small_count, $large_count, "items_fresh() ran $small_count queries for 3 items and $large_count for 30." );
		$this->assertLessThanOrEqual( 6, $large_count, "items_fresh() ran $large_count queries for a menu of 30 items." );
	}

	/**
	 * Runs $change when the nth item query of the menu runs inside the given MenuWriter method, once. The query's own pre_get_posts
	 * fires before the query cache is read, so a change made there is seen by a fresh read and missed by a cached one. The ability's
	 * reads are not inside that method, so the hook acts only on the writer's read.
	 *
	 * @param string   $method The MenuWriter method whose read is hooked, such as 'add' or 'move'.
	 * @param int      $nth    Which item query in that method runs the change (1 for the first).
	 * @param callable $change The change, made with $wpdb.
	 */
	private function change_at_writer_read( string $method, int $nth, callable $change ): void {
		$seen = 0;
		$this->on(
			'pre_get_posts',
			function ( \WP_Query $query ) use ( $method, $nth, $change, &$seen ): void {
				if ( 'nav_menu_item' !== $query->get( 'post_type' ) || empty( $query->get( 'tax_query' ) ) ) {
					return;
				}

				if ( ! $this->called_from_writer( $method ) ) {
					return;
				}

				++$seen;
				if ( $seen === $nth ) {
					$change();
				}
			}
		);
	}

	/**
	 * Whether the code running is inside the given MenuWriter method, per the call stack.
	 *
	 * @param string $method The method name.
	 */
	private function called_from_writer( string $method ): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
			if ( isset( $frame['class'], $frame['function'] ) && MenuWriter::class === $frame['class'] && $method === $frame['function'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Writer, add: after the ability read the menu, the last item's order is raised behind the cache, so the menu's largest order (which
	 * the ability's check and the writer's check both use) differs. The writer's own read is fresh and refuses with the changed refusal,
	 * and nothing is created. A cached read in the writer would see the old order and insert the item. Fails when MenuWriter::add() reads
	 * items_raw(): the query cache and the post cache are primed here by items_raw(), so the cached read keeps the old order.
	 */
	public function test_writer_add_refuses_when_the_menu_changed_after_the_ability_read(): void {
		$menu = $this->classic_menu( 'Rows writer add ' . wp_generate_password( 6, false ) );
		$this->custom_item( $menu, 'First', 'https://example.com/first' );
		$last = $this->custom_item( $menu, 'Last', 'https://example.com/last' );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$before = $this->item_count();
		$this->menu_agent();
		$this->change_at_writer_read(
			'add',
			1,
			function () use ( $last ): void {
				global $wpdb;

				$wpdb->update( $wpdb->posts, array( 'menu_order' => 50 ), array( 'ID' => $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
			}
		);

		$result = $this->call(
			array(
				'menu'  => $menu,
				'op'    => 'add',
				'type'  => 'custom',
				'url'   => 'https://example.com/new',
				'title' => 'New',
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_content_changed' );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
	}

	/**
	 * Writer, move: after the ability planned the move, an ancestor of the new parent gets a deeper parent behind the cache, so the new
	 * parent would be too deep. The writer's own plan, made on its read of the rows, must refuse it and nothing moves. The item's
	 * own row and the new parent are checked by fresh state first, and the ancestor is not one of them, so only the plan's read decides.
	 * Fails when MenuWriter::move() reads items_raw(): the meta was primed by the ability's read, so the cached parent is the old one.
	 */
	public function test_writer_move_refuses_a_plan_that_became_too_deep_after_the_ability_read(): void {
		$menu   = $this->classic_menu( 'Rows writer move ' . wp_generate_password( 6, false ) );
		$deep   = $this->chain( $menu, 3 );
		$top    = $this->custom_item( $menu, 'Top', 'https://example.com/top' );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent', $top );
		$moved  = $this->custom_item( $menu, 'Moved', 'https://example.com/moved' );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->menu_agent();
		$this->change_at_writer_read( 'move', 1, fn() => $this->parent_behind_cache( $top, $deep ) );

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'move',
				'item'   => $moved,
				'parent' => $parent,
				'after'  => 0,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_menu_depth' );
		$this->assertSame( 0, (int) get_post_meta( $moved, MenuRules::PARENT_META, true ), 'The item must stay at the top level.' );
	}

	/**
	 * Writer, move, after the write: the move is done, and then a row the plan does not change (an ancestor of the new parent) gets a
	 * different parent behind the cache. The after-write comparison reads the menu fresh; it finds the row not as planned and reports a
	 * partial failure. A cached re-read keeps the planned value and reports success. Fails when the after-write read uses items_raw().
	 * This is the second item query in MenuWriter::move(): the first is the plan's read, and the change runs just before the second.
	 */
	public function test_writer_move_reports_a_partial_failure_when_an_unplanned_row_changes_before_the_after_write_read(): void {
		$menu   = $this->classic_menu( 'Rows writer after ' . wp_generate_password( 6, false ) );
		$deep   = $this->chain( $menu, 3 );
		$top    = $this->custom_item( $menu, 'Top', 'https://example.com/top' );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent', $top );
		$moved  = $this->custom_item( $menu, 'Moved', 'https://example.com/moved' );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->menu_agent();
		$this->change_at_writer_read( 'move', 2, fn() => $this->parent_behind_cache( $top, $deep ) );

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'move',
				'item'   => $moved,
				'parent' => $parent,
				'after'  => 0,
			)
		);

		$this->assert_refused( $result, 'steadhand_update_partial' );
	}

	/**
	 * Add under a parent whose ANCESTOR was re-parented deeper behind the cache. The parent's own row does not change, so the writer's
	 * parent-state comparison passes, and only the ability's depth check on fresh rows refuses the add. Without the fix the cached
	 * parent link of the ancestor keeps the parent at depth 2, the add goes through, and the item is inserted four levels too deep.
	 * This is the real proof for the depth check: it fails when the ability reads items_raw().
	 */
	public function test_add_refuses_a_parent_whose_ancestor_was_re_parented_behind_the_cache(): void {
		$menu   = $this->classic_menu( 'Rows ancestor add ' . wp_generate_password( 6, false ) );
		$deep   = $this->chain( $menu, 3 );
		$top    = $this->custom_item( $menu, 'Top', 'https://example.com/top' );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent', $top );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->parent_behind_cache( $top, $deep );
		$before = $this->item_count();
		$this->menu_agent();

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'add',
				'type'   => 'custom',
				'url'    => 'https://example.com/new',
				'title'  => 'New',
				'parent' => $parent,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_menu_depth' );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
	}

	/**
	 * Writer, add: the ancestor of the parent is re-parented deeper after the ability's read and before the writer's. The writer's own
	 * fresh rows say the new level is too deep, and it refuses with the changed code. Without the writer's depth check the parent state
	 * still matches and the item is inserted. Fails when the depth check is removed from MenuWriter::add().
	 */
	public function test_writer_add_refuses_when_an_ancestor_was_re_parented_after_the_ability_read(): void {
		$menu   = $this->classic_menu( 'Rows writer ancestor add ' . wp_generate_password( 6, false ) );
		$deep   = $this->chain( $menu, 3 );
		$top    = $this->custom_item( $menu, 'Top', 'https://example.com/top' );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent', $top );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$before = $this->item_count();
		$this->menu_agent();
		$this->change_at_writer_read( 'add', 1, fn() => $this->parent_behind_cache( $top, $deep ) );

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'add',
				'type'   => 'custom',
				'url'    => 'https://example.com/new',
				'title'  => 'New',
				'parent' => $parent,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_content_changed' );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
	}

	/**
	 * Writer, add: the parent becomes an orphan (not yet saved to a menu) after the ability's read and before the writer's. The writer's
	 * fresh rows show the mark and refuse with the changed code. Without the writer's orphan check the parent state still matches and the
	 * item is inserted. Fails when the orphan check is removed from MenuWriter::add().
	 */
	public function test_writer_add_refuses_when_the_parent_became_an_orphan_after_the_ability_read(): void {
		$menu   = $this->classic_menu( 'Rows writer orphan add ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$before = $this->item_count();
		$this->menu_agent();
		$this->change_at_writer_read( 'add', 1, fn() => $this->meta_behind_cache( $parent, MenuRules::ORPHANED_META, '1' ) );

		$result = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'add',
				'type'   => 'custom',
				'url'    => 'https://example.com/new',
				'title'  => 'New',
				'parent' => $parent,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_content_changed' );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
	}

	/**
	 * Writer, show: the item's parent link is changed into a loop after the ability's read and before the writer's show check. The
	 * writer's fresh rows give the item no depth and it refuses with the changed code; the item stays a draft. Without the writer's show
	 * check the write goes ahead, and the tree check after it sees a visible parent and keeps the loop. Fails when the depth check is
	 * removed from MenuWriter::set_status() for a publish.
	 */
	public function test_writer_show_refuses_when_the_parent_chain_loops_after_the_ability_read(): void {
		$menu   = $this->classic_menu( 'Rows writer loop show ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		$this->assertIsArray(
			$this->call(
				array(
					'menu' => $menu,
					'op'   => 'hide',
					'item' => $child,
				)
			),
			'The child fixture must be hidden by Steadhand.'
		);
		MenuRules::items_raw( $this->menu_term( $menu ) );
		$this->change_at_writer_read( 'set_status', 1, fn() => $this->parent_behind_cache( $parent, $child ) );

		$result = $this->call(
			array(
				'menu' => $menu,
				'op'   => 'show',
				'item' => $child,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_content_changed' );
		$this->assertSame( 'draft', $this->raw_row( $child )->post_status, 'The child must stay hidden.' );
	}

	/**
	 * Cap: items_fresh() returns at most MAX_ITEMS + 1 rows, so a menu of MAX_ITEMS + 2 items is read as MAX_ITEMS + 1. Fails when the
	 * query is not capped (the posts_per_page of MAX_ITEMS + 1 is what keeps the read bounded).
	 */
	public function test_items_fresh_returns_at_most_max_items_plus_one_rows(): void {
		$menu = $this->classic_menu( 'Rows cap read ' . wp_generate_password( 6, false ) );
		for ( $i = 1; $i <= MenuRules::MAX_ITEMS + 2; ++$i ) {
			$this->custom_item( $menu, "Item $i", "https://example.com/cap-$i" );
		}

		$this->assertCount( MenuRules::MAX_ITEMS + 1, MenuRules::items_fresh( $this->menu_term( $menu ) ) );
	}

	/**
	 * Cap, a guard: a menu of MAX_ITEMS + 1 items is refused as too large by add and by move, and nothing is created or moved. It passes
	 * without the cap too, because the count check sees the full menu and refuses; test_items_fresh_returns_at_most_max_items_plus_one_rows
	 * is the proof of the cap.
	 */
	public function test_add_and_move_are_refused_as_too_large_above_the_cap(): void {
		$menu  = $this->classic_menu( 'Rows cap refuse ' . wp_generate_password( 6, false ) );
		$first = 0;
		for ( $i = 1; $i <= MenuRules::MAX_ITEMS + 1; ++$i ) {
			$id = $this->custom_item( $menu, "Item $i", "https://example.com/refuse-$i" );
			if ( 1 === $i ) {
				$first = $id;
			}
		}
		$before = $this->item_count();
		$this->menu_agent();

		$added = $this->call(
			array(
				'menu'  => $menu,
				'op'    => 'add',
				'type'  => 'custom',
				'url'   => 'https://example.com/new',
				'title' => 'New',
			)
		);
		$this->assert_refused( $added, 'steadhand_refused_menu_too_large' );

		$moved = $this->call(
			array(
				'menu'   => $menu,
				'op'     => 'move',
				'item'   => $first,
				'parent' => 0,
				'after'  => 0,
			)
		);
		$this->assert_refused( $moved, 'steadhand_refused_menu_too_large' );

		$this->assertSame( $before, $this->item_count(), 'A refused call must create no item.' );
	}

	/**
	 * Adds published items to a menu behind the ability's read, the way another request would: wp_insert_post() and the menu term, with
	 * no cache clear in between. Used to take a menu past MAX_ITEMS during a writer's read.
	 *
	 * @param int $menu  The menu.
	 * @param int $count How many items to add.
	 */
	private function grow_menu_behind_cache( int $menu, int $count ): void {
		for ( $i = 1; $i <= $count; ++$i ) {
			$id = wp_insert_post(
				array(
					'post_type'   => 'nav_menu_item',
					'post_status' => 'publish',
					'post_title'  => "Grown $i",
					'menu_order'  => 1000 + $i,
				)
			);
			wp_set_object_terms( (int) $id, $menu, 'nav_menu' );
		}
	}

	/**
	 * Writer, show: after the ability's read the menu grows past MAX_ITEMS, and the writer's fresh read (taken before the write) refuses
	 * with the changed code. The item stays a draft and no status write happens. Without the writer's count check the show is written and
	 * the item is published on a menu over the cap. Fails when the count check is removed from MenuWriter::set_status().
	 */
	public function test_writer_show_refuses_when_the_menu_grew_past_the_cap_after_the_ability_read(): void {
		$menu = $this->classic_menu( 'Rows writer cap show ' . wp_generate_password( 6, false ) );
		$a    = $this->custom_item( $menu, 'A', 'https://example.com/a' );
		$b    = $this->custom_item( $menu, 'B', 'https://example.com/b', $a );
		$this->menu_agent();
		$this->assertIsArray(
			$this->call(
				array(
					'menu' => $menu,
					'op'   => 'hide',
					'item' => $b,
				)
			),
			'The item fixture must be hidden by Steadhand.'
		);
		$term = $this->menu_term( $menu );
		MenuRules::items_raw( $term );
		$this->change_at_writer_read( 'set_status', 1, fn() => $this->grow_menu_behind_cache( (int) $term->term_id, MenuRules::MAX_ITEMS ) );

		$result = $this->call(
			array(
				'menu' => $menu,
				'op'   => 'show',
				'item' => $b,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_content_changed' );
		$this->assertSame( 'draft', $this->raw_row( $b )->post_status, 'The item must stay hidden.' );
	}

	/**
	 * Writer, hide: after the ability's read the menu grows past MAX_ITEMS. The writer's fresh read, taken before the status write, refuses
	 * with the changed code: the item stays published and no status write happens (no status transition for the item). Without the writer's
	 * count check the hide is written, and tree_error() puts it back with the visible-child text, which is wrong at the cap. Fails when the
	 * count check is removed from MenuWriter::set_status().
	 */
	public function test_writer_hide_refuses_when_the_menu_grew_past_the_cap_after_the_ability_read(): void {
		$menu = $this->classic_menu( 'Rows writer cap hide ' . wp_generate_password( 6, false ) );
		$item = $this->custom_item( $menu, 'Item', 'https://example.com/item' );
		$term = $this->menu_term( $menu );
		MenuRules::items_raw( $term );
		$this->menu_agent();
		$transitions = 0;
		$this->on(
			'transition_post_status',
			function ( string $to_status, string $from_status, \WP_Post $post ) use ( $item, &$transitions ): void {
				unset( $to_status, $from_status );
				if ( $post->ID === $item ) {
					++$transitions;
				}
			},
			10,
			3
		);
		$this->change_at_writer_read( 'set_status', 1, fn() => $this->grow_menu_behind_cache( (int) $term->term_id, MenuRules::MAX_ITEMS ) );

		$result = $this->call(
			array(
				'menu' => $menu,
				'op'   => 'hide',
				'item' => $item,
			)
		);

		$this->assert_refused( $result, 'steadhand_refused_content_changed' );
		$this->assertSame( 'publish', $this->raw_row( $item )->post_status, 'The item must stay published.' );
		$this->assertSame( 0, $transitions, 'No status write may happen on the item.' );
	}
}
