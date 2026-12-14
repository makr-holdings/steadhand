<?php
/**
 * The update-menu ability while core's cache invalidation is suspended: every operation is refused before anything is written, and an add of a
 * custom link is not stored as a draft behind the refusal.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Log\Entry;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\MenuRules;
use Steadhand\Pipeline\MenuWriter;

/**
 * While wp_suspend_cache_invalidation() is on, a post cannot be made fresh, so Steadhand refuses every post write and every menu
 * write that depends on a fresh read. A custom-link add has no post to make fresh, so it needs its own guard: without one, the
 * item is stored as a draft and the call then fails, leaving a hidden row behind. Each test checks the table, not the cache.
 */
final class UpdateMenuSuspendedTest extends MenuWriteTestCase {

	/**
	 * The name of the get-menu ability.
	 */
	private const READ = 'steadhand/get-menu';

	/**
	 * The agent that may change menus and publish in them.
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
	 * The arguments of an update-menu call on a classic menu.
	 *
	 * @param int                  $menu The menu.
	 * @param array<string, mixed> $more The operation and its fields.
	 * @return array<string, mixed>
	 */
	private function args( int $menu, array $more ): array {
		return array_merge(
			array(
				'kind' => 'classic',
				'menu' => $menu,
			),
			$more
		);
	}

	/**
	 * An add of a custom link.
	 *
	 * @param int    $menu   The menu.
	 * @param string $title  The title.
	 * @param int    $parent_item The parent item, or 0.
	 */
	private function add_custom( int $menu, string $title, int $parent_item = 0 ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			$this->args(
				$menu,
				array(
					'op'     => 'add',
					'type'   => 'custom',
					'url'    => 'https://example.com/' . sanitize_title( $title ),
					'title'  => $title,
					'parent' => $parent_item,
				)
			)
		);
	}

	/**
	 * An add of a published post as a post link.
	 *
	 * @param int $menu The menu.
	 * @param int $post The post.
	 */
	private function add_post( int $menu, int $post ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			$this->args(
				$menu,
				array(
					'op'      => 'add',
					'type'    => 'post',
					'post_id' => $post,
				)
			)
		);
	}

	/**
	 * A hide, show or update of one item, or a move of one item after another.
	 *
	 * @param int                  $menu The menu.
	 * @param array<string, mixed> $more The operation and its fields.
	 */
	private function change( int $menu, array $more ): mixed {
		return $this->execute_ability( self::UPDATE, $this->args( $menu, $more ) );
	}

	/**
	 * Runs a call with the object cache invalidation suspended, and switches it off again whatever happens.
	 *
	 * @param callable $work The call.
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
	 * Makes sure the test does not leave the suspension on, even when a test fails.
	 */
	protected function tearDown(): void {
		wp_suspend_cache_invalidation( false );
		parent::tearDown();
	}

	/**
	 * The number of nav_menu_item rows of any status in the table.
	 */
	private function item_rows(): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the menu's rows from the table, uncached, on purpose.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is WordPress's own.
				'nav_menu_item'
			)
		);
	}

	/**
	 * The state of a menu in the table: the item IDs of its term relationships, and each item's status, read uncached.
	 *
	 * @param int $menu Menu term ID.
	 * @return array<int, string> Item ID => post status.
	 */
	private function menu_state( int $menu ): array {
		global $wpdb;

		$term = $this->menu_term( $menu );
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the menu's rows from the table, uncached, on purpose.
			$wpdb->prepare(
				"SELECT p.ID, p.post_status FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = %d ORDER BY p.ID", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table names are WordPress's own.
				$term->term_taxonomy_id
			),
			ARRAY_A
		);

		$state = array();
		foreach ( (array) $rows as $row ) {
			$state[ (int) $row['ID'] ] = (string) $row['post_status'];
		}

		return $state;
	}

	/**
	 * The latest change-log row of a user for update-menu, as stored.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, mixed>
	 */
	private function latest_menu_row( int $user_id ): array {
		global $wpdb;

		$table = Schema::table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the menu's rows from the table, uncached, on purpose.
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d AND ability = %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed.
				$user_id,
				self::UPDATE
			),
			ARRAY_A
		);
		$this->assertIsArray( $row, 'The call must have a change-log row.' );

		return $row;
	}

	/**
	 * A custom-link add at the top level, while suspended, is refused with the generic text and stores no item. Without the guard the
	 * item is stored as a draft, the call then fails, and the draft stays in the menu with no hidden keys.
	 */
	public function test_suspended_custom_add_at_the_top_level_is_refused_and_stores_no_item(): void {
		$menu = $this->classic_menu( 'Suspended top ' . wp_generate_password( 6, false ) );
		$this->menu_agent();
		$rows_before  = $this->item_rows();
		$state_before = $this->menu_state( $menu );

		$result = $this->suspended( fn(): mixed => $this->add_custom( $menu, 'Suspended link' ) );

		$this->assert_generic( $result );
		$this->assertSame( $rows_before, $this->item_rows(), 'A refused add must leave no nav_menu_item row, of any status.' );
		$this->assertSame( $state_before, $this->menu_state( $menu ), 'The menu must be unchanged.' );
		$this->assertFalse( (bool) ( $GLOBALS['_wp_suspend_cache_invalidation'] ?? false ), 'The suspension must be switched off again.' );
	}

	/**
	 * The same add under a published parent, while suspended, is refused the same way and stores no item.
	 */
	public function test_suspended_custom_add_under_a_parent_is_refused_and_stores_no_item(): void {
		$menu        = $this->classic_menu( 'Suspended parent ' . wp_generate_password( 6, false ) );
		$parent_item = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$this->menu_agent();
		$rows_before  = $this->item_rows();
		$state_before = $this->menu_state( $menu );

		$result = $this->suspended( fn(): mixed => $this->add_custom( $menu, 'Suspended child', $parent_item ) );

		$this->assert_generic( $result );
		$this->assertSame( $rows_before, $this->item_rows(), 'A refused add under a parent must leave no nav_menu_item row, of any status.' );
		$this->assertSame( $state_before, $this->menu_state( $menu ), 'The menu must be unchanged.' );
	}

	/**
	 * Every other operation is refused generically while suspended, and changes nothing: a post add, an update, a hide, a show and a
	 * move. Some already refuse on the item's fresh read; this pins the rule for each.
	 */
	public function test_suspended_post_add_update_hide_show_and_move_are_refused_and_change_nothing(): void {
		$menu  = $this->classic_menu( 'Suspended ops ' . wp_generate_password( 6, false ) );
		$post  = $this->admin_post( array( 'post_title' => 'Suspended ops page' ) );
		$first = $this->custom_item( $menu, 'First', 'https://example.com/first' );
		$after = $this->custom_item( $menu, 'After', 'https://example.com/after' );
		$shown = $this->custom_item( $menu, 'Hidden one', 'https://example.com/hidden' );
		$this->menu_agent();
		$this->assertIsArray(
			$this->change(
				$menu,
				array(
					'op'   => 'hide',
					'item' => $shown,
				)
			)
		);
		$state_before = $this->menu_state( $menu );
		$rows_before  = $this->item_rows();

		$this->assert_generic( $this->suspended( fn(): mixed => $this->add_post( $menu, $post ) ) );
		$this->assert_generic(
			$this->suspended(
				fn(): mixed => $this->change(
					$menu,
					array(
						'op'    => 'update',
						'item'  => $first,
						'title' => 'Renamed',
					)
				)
			)
		);
		$this->assert_generic(
			$this->suspended(
				fn(): mixed => $this->change(
					$menu,
					array(
						'op'   => 'hide',
						'item' => $first,
					)
				)
			)
		);
		$this->assert_generic(
			$this->suspended(
				fn(): mixed => $this->change(
					$menu,
					array(
						'op'   => 'show',
						'item' => $shown,
					)
				)
			)
		);
		$this->assert_generic(
			$this->suspended(
				fn(): mixed => $this->change(
					$menu,
					array(
						'op'     => 'move',
						'item'   => $first,
						'parent' => 0,
						'after'  => $after,
					)
				)
			)
		);

		$this->assertSame( $rows_before, $this->item_rows(), 'No row may be added or removed.' );
		$this->assertSame( $state_before, $this->menu_state( $menu ), 'Every item must keep its status and place.' );
		$this->assertFalse( (bool) ( $GLOBALS['_wp_suspend_cache_invalidation'] ?? false ), 'The suspension must be switched off again.' );
	}

	/**
	 * With an invalid parent (not an item of this menu), a suspended add is refused with the generic text, not the parent's validation
	 * message: the object check (UpdateMenu::authorize_object()) refuses first, before the ability's own input rules run.
	 */
	public function test_suspended_add_with_an_invalid_parent_gets_the_generic_refusal_first(): void {
		$menu = $this->classic_menu( 'Suspended order ' . wp_generate_password( 6, false ) );
		$this->menu_agent();
		$rows_before = $this->item_rows();

		$result = $this->suspended( fn(): mixed => $this->add_custom( $menu, 'Orphan link', self::MISSING_ID ) );

		$this->assert_generic( $result );
		$this->assertSame( $rows_before, $this->item_rows(), 'A refused add must leave no nav_menu_item row.' );
	}

	/**
	 * MenuWriter::add() refuses on its own while suspended, inside a write, even when the caller's own check passes: no row is stored.
	 */
	public function test_the_writer_refuses_an_add_while_suspended_and_stores_no_row(): void {
		$menu = $this->classic_menu( 'Suspended writer ' . wp_generate_password( 6, false ) );
		$this->custom_item( $menu, 'Existing', 'https://example.com/existing' );
		$this->menu_agent();
		$term        = $this->menu_term( $menu );
		$rows        = MenuRules::items_fresh( $term );
		$max_order   = max( array_column( $rows, 'order' ) );
		$rows_before = $this->item_rows();

		$result = $this->suspended(
			fn(): mixed => $this->in_write(
				fn(): mixed => MenuWriter::add(
					$term,
					array(
						'type'      => 'custom',
						'object'    => 'custom',
						'object_id' => 0,
						'url'       => 'https://example.com/writer',
						'title'     => 'Writer link',
						'parent'    => 0,
						'position'  => 0,
					),
					array(
						'count'     => count( $rows ),
						'max_order' => $max_order,
					),
					static fn(): bool => true
				),
				Capabilities::MENUS
			)
		);

		$this->assert_refused( $result, 'steadhand_forbidden', 'Not found, or this agent may not access it.' );
		$this->assertSame( $rows_before, $this->item_rows(), 'The writer must store no row while suspended.' );
	}

	/**
	 * With the suspension off, the same custom-link add publishes the item, and get-menu lists it.
	 */
	public function test_not_suspended_custom_add_publishes_the_item_and_get_menu_lists_it(): void {
		$menu = $this->classic_menu( 'Suspended off ' . wp_generate_password( 6, false ) );
		$this->menu_agent();

		$result = $this->add_custom( $menu, 'Plain link' );

		$this->assertIsArray( $result );
		$item = (int) $result['item']['id'];
		$this->assertSame( 'publish', $this->raw_row( $item )->post_status );
		foreach ( MenuRules::HIDDEN_KEYS as $key ) {
			$this->assertSame( 0, $this->rows_of( $item, $key ), "Publishing the added item must remove $key." );
		}

		$read = $this->execute_ability(
			self::READ,
			array(
				'kind' => 'classic',
				'id'   => $menu,
			)
		);
		$this->assertIsArray( $read );
		$titles = array_column( $read['items'], 'title' );
		$this->assertContains( 'Plain link', $titles, 'get-menu must list the added item.' );
	}

	/**
	 * After a suspended refusal, with the suspension off, the same call succeeds once, and only one item is created.
	 */
	public function test_after_a_suspended_refusal_the_same_add_succeeds_once_the_suspension_is_off(): void {
		$menu = $this->classic_menu( 'Suspended retry ' . wp_generate_password( 6, false ) );
		$this->menu_agent();
		$rows_before = $this->item_rows();

		$this->assert_generic( $this->suspended( fn(): mixed => $this->add_custom( $menu, 'Retry link' ) ) );
		$this->assertSame( $rows_before, $this->item_rows(), 'The refusal must leave nothing behind.' );

		$result = $this->add_custom( $menu, 'Retry link' );

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', $this->raw_row( (int) $result['item']['id'] )->post_status );
		$this->assertSame( $rows_before + 1, $this->item_rows(), 'Exactly one item must be created.' );
	}

	/**
	 * The change log of a suspended add: a blocked entry, with the generic text, and no created item ID.
	 */
	public function test_the_change_log_of_a_suspended_add_is_refused_and_names_no_item(): void {
		$menu = $this->classic_menu( 'Suspended log ' . wp_generate_password( 6, false ) );
		$user = $this->menu_agent();

		$this->assert_generic( $this->suspended( fn(): mixed => $this->add_custom( $menu, 'Logged link' ) ) );

		$row = $this->latest_menu_row( $user );
		$this->assertSame( Entry::RESULT_BLOCKED, $row['result'], 'The suspended add must be logged as blocked, as a suspended hide is.' );
		$this->assertSame( 'Not found, or this agent may not access it.', $row['message'] );
		$this->assertSame( 0, (int) $row['object_id'], 'The log must name no created item.' );
	}

	/**
	 * Suspended custom-link adds are blocked before the guardrails, so they do not count toward the per-minute write limit. With the limit
	 * set to 1, two refused adds leave the next normal add allowed.
	 */
	public function test_suspended_custom_adds_do_not_use_up_the_rate_limit(): void {
		$menu = $this->classic_menu( 'Suspended rate ' . wp_generate_password( 6, false ) );
		$this->menu_agent();
		$this->on( 'steadhand_rate_limit_per_minute', static fn(): int => 1, 10, 2 );

		$this->assert_generic( $this->suspended( fn(): mixed => $this->add_custom( $menu, 'Refused one' ) ) );
		$this->assert_generic( $this->suspended( fn(): mixed => $this->add_custom( $menu, 'Refused two' ) ) );

		$result = $this->add_custom( $menu, 'Allowed link' );

		$this->assertIsArray( $result, 'A normal add after two refused suspended adds must not hit the rate limit.' );
		$this->assertSame( 'publish', $this->raw_row( (int) $result['item']['id'] )->post_status );
	}

	/**
	 * The agent that holds steadhand_menus and steadhand_read, and not steadhand_publish. The asserts check the grants, so a test that
	 * uses it cannot pass for a reason other than the one it names.
	 */
	private function menu_agent_without_publish(): void {
		$this->act_as_agent( array( Capabilities::MENUS => true ) );

		$user = wp_get_current_user();
		$this->assertTrue( Capabilities::user_has( $user, Capabilities::MENUS ), 'The agent must hold steadhand_menus.' );
		$this->assertTrue( Capabilities::user_has( $user, Capabilities::READ ), 'The agent must hold steadhand_read.' );
		$this->assertFalse( Capabilities::user_has( $user, Capabilities::PUBLISH ), 'The agent must not hold steadhand_publish.' );
	}

	/**
	 * While suspended, the caller who lacks steadhand_publish gets the generic refusal for a custom-link add at the top level, not the
	 * publish refusal: the suspension is the reason for the refusal, so the text must not name a capability the caller lacks. No row is added.
	 */
	public function test_suspended_custom_add_without_publish_gets_the_generic_refusal(): void {
		$menu = $this->classic_menu( 'Suspended no publish ' . wp_generate_password( 6, false ) );
		$this->menu_agent_without_publish();
		$rows_before = $this->item_rows();

		$result = $this->suspended( fn(): mixed => $this->add_custom( $menu, 'Suspended no publish link' ) );

		$this->assert_generic( $result );
		$this->assertStringNotContainsString( 'steadhand_publish', $result->get_error_message(), 'The refusal must not name steadhand_publish while suspended.' );
		$this->assertSame( $rows_before, $this->item_rows(), 'A refused add must leave no nav_menu_item row, of any status.' );
	}

	/**
	 * The same caller and call with the suspension off gets the publish refusal, so the generic refusal above is not a removal of the
	 * named one. No row is added.
	 */
	public function test_custom_add_without_publish_still_gets_the_publish_refusal_when_not_suspended(): void {
		$menu = $this->classic_menu( 'Unsuspended no publish ' . wp_generate_password( 6, false ) );
		$this->menu_agent_without_publish();
		$rows_before = $this->item_rows();

		$result = $this->add_custom( $menu, 'Unsuspended no publish link' );

		$this->assertWPError( $result, 'The call must be refused.' );
		$this->assertSame( 'steadhand_forbidden', $result->get_error_code() );
		$this->assertStringContainsString( 'steadhand_publish', $result->get_error_message(), 'The refusal must name steadhand_publish when not suspended.' );
		$this->assertSame( $rows_before, $this->item_rows(), 'A refused add must leave no nav_menu_item row, of any status.' );
	}
}
