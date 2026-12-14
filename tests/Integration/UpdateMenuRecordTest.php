<?php
/**
 * Tests for the record update-menu keeps between its snapshot and its write: a call whose item (or, for a move, whose touched rows) differs
 * from the state the snapshot saved is refused with steadhand_refused_content_changed, and nothing is written. A call that changes nothing,
 * a move that touches no changed row, and an add are not refused.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Log\SnapshotStore;
use Steadhand\Pipeline\MenuRules;

/**
 * The stale-record tests change the state directly with WordPress's own functions between snapshot() and execute(), on one ability object
 * inside the pipeline's call context (as_update_menu_write()). Pipeline tests run the ordinary call through the registered callbacks.
 */
final class UpdateMenuRecordTest extends MenuWriteTestCase {

	/**
	 * The refusal text the writer gives when the menu changed during a call. Same text as MenuWriter::changed().
	 */
	private const CHANGED = 'The menu changed while this call was running, so nothing was changed. Call steadhand/get-menu again, then send the change again.';

	/**
	 * How many times wp_delete_post() ran (before_delete_post fires inside it).
	 *
	 * @var int
	 */
	private int $deletes = 0;

	/**
	 * Counts permanent deletes, which no test may make.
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
	 * No test may permanently delete a post.
	 */
	protected function tearDown(): void {
		$this->assertSame( 0, $this->deletes, 'update-menu must never call wp_delete_post().' );
		parent::tearDown();
	}

	/**
	 * Makes the current user an agent with steadhand_menus and steadhand_publish, and returns its ID.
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
	 * The arguments of a call on a classic menu.
	 *
	 * @param int                  $menu The menu.
	 * @param string               $op   The operation.
	 * @param array<string, mixed> $more Further fields.
	 * @return array<string, mixed>
	 */
	private function args( int $menu, string $op, array $more = array() ): array {
		return array_merge(
			array(
				'kind' => 'classic',
				'menu' => $menu,
				'op'   => $op,
			),
			$more
		);
	}

	/**
	 * A classic menu with three published top-level links, A, B and C, at positions 1, 2 and 3.
	 *
	 * @return array{menu: int, a: int, b: int, c: int}
	 */
	private function three(): array {
		$menu = $this->classic_menu( 'Record ' . wp_generate_password( 6, false ) );

		return array(
			'menu' => $menu,
			'a'    => $this->custom_item( $menu, 'Alpha', 'https://example.com/alpha', 0, 1 ),
			'b'    => $this->custom_item( $menu, 'Beta', 'https://example.com/beta', 0, 2 ),
			'c'    => $this->custom_item( $menu, 'Gamma', 'https://example.com/gamma', 0, 3 ),
		);
	}

	/**
	 * The three-link menu with B hidden by the agent through the pipeline, so show has a hidden item Steadhand hid.
	 *
	 * @return array{menu: int, a: int, b: int, c: int}
	 */
	private function three_with_b_hidden(): array {
		$fixture = $this->three();
		$this->menu_agent();
		$hidden = $this->execute_ability( self::UPDATE, $this->args( $fixture['menu'], 'hide', array( 'item' => $fixture['b'] ) ) );
		$this->assertIsArray( $hidden, 'The fixture hide must succeed.' );
		$this->assertSame( 'draft', get_post( $fixture['b'] )->post_status, 'The fixture item must be hidden.' );

		return $fixture;
	}

	/**
	 * The menu's rows as the rules read them, in flat order: ID, parent, order, status and raw title. Read uncached.
	 *
	 * @param int $menu The menu.
	 * @return array<int, array{0: int, 1: int, 2: int, 3: string, 4: string}>
	 */
	private function menu_rows( int $menu ): array {
		return array_map(
			static fn( array $row ): array => array( $row['id'], $row['parent'], $row['order'], $row['status'], (string) $row['post']->post_title ),
			MenuRules::items_raw( $this->menu_term( $menu ) )
		);
	}

	/**
	 * The item's state as the snapshot saves it for update, hide and show: menu, status, title, parent and order.
	 *
	 * @param int $item The item.
	 * @return array{menu: int, status: string, title: string, parent: int, order: int}
	 */
	private function item_state( int $item ): array {
		$state = MenuRules::fresh_state( $item );
		$this->assertIsArray( $state, 'The item must be readable.' );

		return array(
			'menu'   => $state['menu'],
			'status' => $state['status'],
			'title'  => $state['title'],
			'parent' => $state['parent'],
			'order'  => $state['order'],
		);
	}

	/**
	 * Runs snapshot() on the ability object inside the pipeline's call context.
	 *
	 * @param object               $ability The ability object.
	 * @param array<string, mixed> $input   The input.
	 * @return array<string, mixed>
	 */
	private function snapshot_call( object $ability, array $input ): array {
		return $this->as_update_menu_write( fn(): array => $ability->snapshot( $input ) );
	}

	/**
	 * Runs execute() on the ability object inside the pipeline's call context.
	 *
	 * @param object               $ability The ability object.
	 * @param array<string, mixed> $input   The input.
	 * @return mixed
	 */
	private function execute_call( object $ability, array $input ): mixed {
		return $this->as_update_menu_write( fn(): mixed => $ability->execute( $input ) );
	}

	/**
	 * The saved state of the snapshot the latest change-log row of an agent names.
	 *
	 * @param int $agent The agent's user ID.
	 * @return array<string, mixed>
	 */
	private function saved_state_of_latest_call( int $agent ): array {
		$row      = $this->latest_row( $agent );
		$snapshot = SnapshotStore::find( (int) $row['snapshot_id'] );
		$this->assertIsArray( $snapshot, 'The call must name a saved snapshot.' );

		return $snapshot['state'];
	}

	// ---------------------------------------------------------------------------------------------------------------------------------
	// A state that changes between the snapshot and the write is refused, and nothing is written.
	// ---------------------------------------------------------------------------------------------------------------------------------

	/**
	 * An update whose item's title changed after the snapshot is refused, and the change made in between stays as it was left.
	 */
	public function test_update_is_refused_when_the_title_changed_after_the_snapshot(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args(
			$fixture['menu'],
			'update',
			array(
				'item'  => $fixture['a'],
				'title' => 'Alpha new',
			)
		);

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'         => $fixture['a'],
				'post_title' => 'Changed directly',
			)
		);
		$before = $this->menu_rows( $fixture['menu'] );

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_content_changed', self::CHANGED );
		$this->assertSame( $before, $this->menu_rows( $fixture['menu'] ), 'The refused update writes nothing.' );
		$this->assertSame( 'Changed directly', get_post( $fixture['a'] )->post_title );
	}

	/**
	 * A hide whose item's title changed after the snapshot is refused: the item is still published, and nothing is written.
	 */
	public function test_hide_is_refused_when_the_item_changed_after_the_snapshot(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args( $fixture['menu'], 'hide', array( 'item' => $fixture['a'] ) );

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'         => $fixture['a'],
				'post_title' => 'Changed directly',
			)
		);
		$before = $this->menu_rows( $fixture['menu'] );

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_content_changed', self::CHANGED );
		$this->assertSame( $before, $this->menu_rows( $fixture['menu'] ), 'The refused hide writes nothing.' );
		$this->assertSame( 'publish', get_post( $fixture['a'] )->post_status, 'The item stays visible.' );
	}

	/**
	 * A show whose item changed after the snapshot is refused. The change is a parent, which leaves the hide record valid, so the
	 * record comparison is what refuses it. The item stays hidden and nothing is written.
	 */
	public function test_show_is_refused_when_the_parent_changed_after_the_snapshot(): void {
		$fixture = $this->three_with_b_hidden();
		$ability = $this->update_menu_ability();
		$input   = $this->args( $fixture['menu'], 'show', array( 'item' => $fixture['b'] ) );

		$this->snapshot_call( $ability, $input );
		update_post_meta( $fixture['b'], MenuRules::PARENT_META, $fixture['a'] );
		$before = $this->menu_rows( $fixture['menu'] );

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_content_changed', self::CHANGED );
		$this->assertSame( $before, $this->menu_rows( $fixture['menu'] ), 'The refused show writes nothing.' );
		$this->assertSame( 'draft', get_post( $fixture['b'] )->post_status, 'The item stays hidden.' );
	}

	/**
	 * A move whose touched row's order changed after the snapshot is refused, and the change made in between stays as it was left.
	 */
	public function test_move_is_refused_when_a_touched_row_changed_after_the_snapshot(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args(
			$fixture['menu'],
			'move',
			array(
				'item'   => $fixture['c'],
				'parent' => 0,
				'after'  => 0,
			)
		);

		$this->snapshot_call( $ability, $input );
		// B is a row the move changes, so this change is one the plan no longer matches.
		wp_update_post(
			array(
				'ID'         => $fixture['b'],
				'menu_order' => 10,
			)
		);
		$before = $this->menu_rows( $fixture['menu'] );

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_content_changed', self::CHANGED );
		$this->assertSame( $before, $this->menu_rows( $fixture['menu'] ), 'The refused move writes nothing.' );
	}

	// ---------------------------------------------------------------------------------------------------------------------------------
	// A call with no change in between succeeds as it did before, and the pipeline's record is the state before the call.
	// ---------------------------------------------------------------------------------------------------------------------------------

	/**
	 * Each of the four operations, with a snapshot and then an execute on nothing changed in between, succeeds and changes the menu, with no
	 * record warning.
	 */
	public function test_each_operation_succeeds_with_nothing_changed_between_snapshot_and_execute(): void {
		$fixture = $this->three_with_b_hidden();
		$this->menu_agent();
		$ability = $this->update_menu_ability();

		$cases = array(
			'update' => $this->args(
				$fixture['menu'],
				'update',
				array(
					'item'  => $fixture['a'],
					'title' => 'Alpha new',
				)
			),
			'hide'   => $this->args( $fixture['menu'], 'hide', array( 'item' => $fixture['c'] ) ),
			'show'   => $this->args( $fixture['menu'], 'show', array( 'item' => $fixture['b'] ) ),
			'move'   => $this->args(
				$fixture['menu'],
				'move',
				array(
					'item'   => $fixture['c'],
					'parent' => 0,
					'after'  => 0,
				)
			),
		);

		foreach ( $cases as $op => $input ) {
			$this->snapshot_call( $ability, $input );
			$output = $this->execute_call( $ability, $input );

			$this->assertIsArray( $output, "A $op with nothing changed in between must succeed." );
			$this->assertTrue( $output['changed'], "A $op must change the menu." );
			$this->assertNotContains( self::NO_RECORD, $output['warnings'], "A $op must not warn about a record." );
		}
	}

	/**
	 * Through the registered callbacks, an ordinary update succeeds, and the snapshot row it saves holds the item's state before the call.
	 * The other operations have their own tests below (hide, show and move).
	 */
	public function test_an_update_through_the_pipeline_saves_the_state_before_the_call(): void {
		$fixture = $this->three();
		$agent   = $this->menu_agent();
		$before  = $this->item_state( $fixture['a'] );

		$output = $this->execute_ability(
			self::UPDATE,
			$this->args(
				$fixture['menu'],
				'update',
				array(
					'item'  => $fixture['a'],
					'title' => 'Alpha new',
				)
			)
		);

		$this->assertIsArray( $output );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( $before, $this->saved_state_of_latest_call( $agent ) );
	}

	/**
	 * A hide through the pipeline saves the state before the call, with the item still published.
	 */
	public function test_a_hide_through_the_pipeline_saves_the_state_before_the_call(): void {
		$fixture = $this->three();
		$agent   = $this->menu_agent();
		$before  = $this->item_state( $fixture['a'] );

		$output = $this->execute_ability( self::UPDATE, $this->args( $fixture['menu'], 'hide', array( 'item' => $fixture['a'] ) ) );

		$this->assertIsArray( $output );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( $before, $this->saved_state_of_latest_call( $agent ) );
	}

	/**
	 * A show through the pipeline saves the state before the call, with the item still hidden.
	 */
	public function test_a_show_through_the_pipeline_saves_the_state_before_the_call(): void {
		$fixture = $this->three_with_b_hidden();
		$agent   = $this->menu_agent();
		$before  = $this->item_state( $fixture['b'] );

		$output = $this->execute_ability( self::UPDATE, $this->args( $fixture['menu'], 'show', array( 'item' => $fixture['b'] ) ) );

		$this->assertIsArray( $output );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( $before, $this->saved_state_of_latest_call( $agent ) );
	}

	/**
	 * A move through the pipeline saves the parent before the call and the old order of each row the call changes.
	 */
	public function test_a_move_through_the_pipeline_saves_the_parent_and_the_old_orders(): void {
		$fixture = $this->three();
		$agent   = $this->menu_agent();
		$before  = $this->menu_rows( $fixture['menu'] );

		$output = $this->execute_ability(
			self::UPDATE,
			$this->args(
				$fixture['menu'],
				'move',
				array(
					'item'   => $fixture['c'],
					'parent' => 0,
					'after'  => 0,
				)
			)
		);
		$after  = $this->menu_rows( $fixture['menu'] );

		$this->assertIsArray( $output );
		$this->assertTrue( $output['changed'] );

		// The rows whose order the move changed, with the order each had before. The record holds exactly these.
		$changed = array();
		foreach ( $before as $row ) {
			foreach ( $after as $now ) {
				if ( $now[0] === $row[0] && $now[2] !== $row[2] ) {
					$changed[ $row[0] ] = $row[2];
				}
			}
		}
		$this->assertNotEmpty( $changed, 'The move must change some order.' );

		$saved = $this->saved_state_of_latest_call( $agent );
		$this->assertSame( $fixture['menu'], $saved['menu'] );
		$this->assertSame( 0, $saved['parent'], 'The item was at the top level before the move.' );
		// Both maps are sorted by ID first. The JSON round trip keeps the IDs and orders as integers, so === holds; if it did not, the
		// assertion would fail rather than pass on a loose match.
		ksort( $changed );
		$orders = $saved['orders'];
		ksort( $orders );
		$this->assertSame( $changed, $orders );
	}

	// ---------------------------------------------------------------------------------------------------------------------------------
	// A call that changes nothing is not refused by the record.
	// ---------------------------------------------------------------------------------------------------------------------------------

	/**
	 * A hide of an item that someone else already hid, after the snapshot, changes nothing and is not refused.
	 */
	public function test_a_hide_of_an_item_someone_else_already_hid_is_not_refused(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args( $fixture['menu'], 'hide', array( 'item' => $fixture['a'] ) );

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'          => $fixture['a'],
				'post_status' => 'draft',
			)
		);

		$output = $this->execute_call( $ability, $input );

		$this->assertIsArray( $output, 'A hide that changes nothing is not refused.' );
		$this->assertFalse( $output['changed'] );
		$this->assertSame( array(), $output['warnings'] );
	}

	/**
	 * A show of an item that is already published, after a change to its title, changes nothing and is not refused.
	 */
	public function test_a_show_of_a_visible_item_is_not_refused_after_a_change(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args( $fixture['menu'], 'show', array( 'item' => $fixture['a'] ) );

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'         => $fixture['a'],
				'post_title' => 'Changed directly',
			)
		);

		$output = $this->execute_call( $ability, $input );

		$this->assertIsArray( $output, 'A show that changes nothing is not refused.' );
		$this->assertFalse( $output['changed'] );
	}

	/**
	 * A move to the place the item already has, after a change to the title of the sibling it follows, changes nothing and is not refused.
	 */
	public function test_a_move_to_where_the_item_already_is_is_not_refused_after_a_related_change(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args(
			$fixture['menu'],
			'move',
			array(
				'item'   => $fixture['c'],
				'parent' => 0,
				'after'  => $fixture['b'],
			)
		);

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'         => $fixture['b'],
				'post_title' => 'Changed directly',
			)
		);

		$output = $this->execute_call( $ability, $input );

		$this->assertIsArray( $output, 'A move that changes nothing is not refused.' );
		$this->assertFalse( $output['changed'] );
	}

	/**
	 * An update to the title the item has by the time of the write changes nothing and is not refused, after the item's title changed in
	 * between to that title.
	 */
	public function test_an_update_to_the_title_the_item_already_has_is_not_refused(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args(
			$fixture['menu'],
			'update',
			array(
				'item'  => $fixture['a'],
				'title' => 'Alpha 2',
			)
		);

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'         => $fixture['a'],
				'post_title' => 'Alpha 2',
			)
		);

		$output = $this->execute_call( $ability, $input );

		$this->assertIsArray( $output, 'An update to the title the item has changes nothing and is not refused.' );
		$this->assertFalse( $output['changed'] );
	}

	/**
	 * Ordinary no-change calls through the pipeline, one per operation, are not refused.
	 */
	public function test_ordinary_no_change_calls_through_the_pipeline_are_not_refused(): void {
		$fixture = $this->three_with_b_hidden();
		$this->menu_agent();

		$calls = array(
			'hide an item already hidden' => $this->args( $fixture['menu'], 'hide', array( 'item' => $fixture['b'] ) ),
			'show an item already shown'  => $this->args( $fixture['menu'], 'show', array( 'item' => $fixture['a'] ) ),
			'move to where it already is' => $this->args(
				$fixture['menu'],
				'move',
				array(
					'item'   => $fixture['c'],
					'parent' => 0,
					'after'  => $fixture['b'],
				)
			),
			'update to the same title'    => $this->args(
				$fixture['menu'],
				'update',
				array(
					'item'  => $fixture['a'],
					'title' => 'Alpha',
				)
			),
		);

		foreach ( $calls as $label => $input ) {
			$output = $this->execute_ability( self::UPDATE, $input );

			$this->assertIsArray( $output, "No-change call not refused: $label." );
			$this->assertFalse( $output['changed'], "No-change call changes nothing: $label." );
		}
	}

	// ---------------------------------------------------------------------------------------------------------------------------------
	// What the record does not cover, and what keeps its code.
	// ---------------------------------------------------------------------------------------------------------------------------------

	/**
	 * A move whose touched rows did not change, while a row the plan does not touch did, still succeeds: the record covers the rows the
	 * plan changes and the item's parent only.
	 */
	public function test_a_move_still_succeeds_when_an_untouched_row_changed_after_the_snapshot(): void {
		$fixture   = $this->three();
		$untouched = $this->custom_item( $fixture['menu'], 'Delta', 'https://example.com/delta', 0, 4 );
		$this->menu_agent();
		$ability = $this->update_menu_ability();

		// C goes after A: B and C change order, and A and Delta do not.
		$input = $this->args(
			$fixture['menu'],
			'move',
			array(
				'item'   => $fixture['c'],
				'parent' => 0,
				'after'  => $fixture['a'],
			)
		);

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'         => $untouched,
				'post_title' => 'Delta changed',
			)
		);

		$output = $this->execute_call( $ability, $input );

		$this->assertIsArray( $output, 'A row the move does not touch does not refuse it.' );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( 'Delta changed', get_post( $untouched )->post_title );
	}

	/**
	 * A hide that a visible child refuses keeps that refusal when the item also changed after the snapshot: the existing refusal comes first.
	 */
	public function test_an_existing_refusal_keeps_its_code_when_the_item_also_changed(): void {
		$menu   = $this->classic_menu( 'Nested ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$this->custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args( $menu, 'hide', array( 'item' => $parent ) );

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'         => $parent,
				'post_title' => 'Changed directly',
			)
		);

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_has_children' );
	}

	/**
	 * An update to an empty title on a custom link keeps its refusal when the item also changed after the snapshot.
	 */
	public function test_an_update_refusal_keeps_its_code_when_the_item_also_changed(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args(
			$fixture['menu'],
			'update',
			array(
				'item'  => $fixture['a'],
				'title' => '',
			)
		);

		$this->snapshot_call( $ability, $input );
		wp_update_post(
			array(
				'ID'         => $fixture['a'],
				'post_title' => 'Changed directly',
			)
		);

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_title_required' );
	}

	/**
	 * After a refused stale call on one ability object, an ordinary call on the same object is not refused: the record does not leak.
	 */
	public function test_a_refused_stale_call_does_not_refuse_the_next_call_on_the_same_object(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();

		$stale = $this->args(
			$fixture['menu'],
			'update',
			array(
				'item'  => $fixture['a'],
				'title' => 'Alpha new',
			)
		);
		$this->snapshot_call( $ability, $stale );
		wp_update_post(
			array(
				'ID'         => $fixture['a'],
				'post_title' => 'Changed directly',
			)
		);
		$this->assert_refused( $this->execute_call( $ability, $stale ), 'steadhand_refused_content_changed', self::CHANGED );

		$ordinary = $this->args(
			$fixture['menu'],
			'update',
			array(
				'item'  => $fixture['a'],
				'title' => 'Alpha again',
			)
		);
		$this->snapshot_call( $ability, $ordinary );
		$output = $this->execute_call( $ability, $ordinary );

		$this->assertIsArray( $output, 'An ordinary call on the same object is not refused.' );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( 'Alpha again', get_post( $fixture['a'] )->post_title );
	}

	/**
	 * Makes the snapshot table look missing, so SnapshotStore::save() returns 0 and saves no row. The same filter the snapshot tests use.
	 */
	private function make_snapshots_missing(): void {
		$this->on(
			'query',
			static function ( string $query ): string {
				return str_starts_with( $query, 'SHOW TABLES LIKE' ) && str_contains( $query, 'snapshots' )
					? "SHOW TABLES LIKE 'steadhand_no_such_table'"
					: $query;
			}
		);
	}

	/**
	 * A nested update-menu call on the same ability object, made from a listener that get-menu runs during an outer update, cannot disarm
	 * the outer call's comparison. The outer update is refused, the nested hide is its own write, and the outer rename is not stored.
	 */
	public function test_a_nested_call_on_the_same_object_does_not_disarm_the_outer_comparison(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$outer   = $this->args(
			$fixture['menu'],
			'update',
			array(
				'item'  => $fixture['a'],
				'title' => 'Alpha new',
			)
		);
		$inner   = $this->args( $fixture['menu'], 'hide', array( 'item' => $fixture['b'] ) );

		$this->snapshot_call( $ability, $outer );
		wp_update_post(
			array(
				'ID'         => $fixture['a'],
				'post_title' => 'Changed directly',
			)
		);

		// The outer update reads get-menu's list (listed_order()) before it compares, and that read runs this filter. The nested call is
		// made once, inside the outer call, on the same object.
		$ran = false;
		$this->on(
			'wp_get_nav_menu_items',
			function ( array $items ) use ( $ability, $inner, &$ran ): array {
				if ( ! $ran ) {
					$ran = true;
					$this->snapshot_call( $ability, $inner );
					$this->execute_call( $ability, $inner );
				}

				return $items;
			},
			10,
			3
		);

		$result = $this->execute_call( $ability, $outer );

		$this->assertTrue( $ran, 'The nested call must run during the outer call.' );
		$this->assert_refused( $result, 'steadhand_refused_content_changed', self::CHANGED );
		$this->assertSame( 'Changed directly', get_post( $fixture['a'] )->post_title, 'The outer rename must not be stored.' );
		$this->assertSame( 'draft', get_post( $fixture['b'] )->post_status, 'The nested hide is its own write and stays.' );
	}

	/**
	 * A snapshot whose save returned 0 (the table is missing, so no row is saved) still keeps its record: a change made before the write is
	 * refused, as it is when the save returns a row ID.
	 */
	public function test_a_snapshot_whose_save_returned_zero_is_still_compared(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args(
			$fixture['menu'],
			'update',
			array(
				'item'  => $fixture['a'],
				'title' => 'Alpha new',
			)
		);

		$this->make_snapshots_missing();
		$snapshot = $this->snapshot_call( $ability, $input );
		$this->assertSame( 0, $snapshot['id'], 'The save must have returned 0.' );

		wp_update_post(
			array(
				'ID'         => $fixture['a'],
				'post_title' => 'Changed directly',
			)
		);

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_content_changed', self::CHANGED );
		$this->assertSame( 'Changed directly', get_post( $fixture['a'] )->post_title );
	}

	/**
	 * The record the ability object kept for its snapshot, read by reflection on the private property. The property is what execute()
	 * takes at its start, so this is the state that call would compare with.
	 *
	 * @param object $ability The ability object the snapshot was taken on.
	 * @return array<string, mixed>|null
	 */
	private function kept_record( object $ability ): ?array {
		$property = new \ReflectionProperty( $ability, 'record' );

		return $property->getValue( $ability );
	}

	/**
	 * A show that an existing refusal stops (its parent is hidden) keeps that refusal when the record is stale. The child's parent is changed
	 * after the snapshot to another hidden item, which is the existing refusal, and the record holds the old parent, so it differs. The
	 * child's modified time does not move (a parent meta write), so hide_recorded() still passes. A comparison placed before the existing
	 * refusals would report steadhand_refused_content_changed here, and this test would fail.
	 */
	public function test_a_show_refusal_keeps_its_code_under_a_stale_record(): void {
		$menu   = $this->classic_menu( 'Show ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$queued = $this->draft_custom_item( $menu, 'Queued', 'https://example.com/queued', 0, 3 );
		$this->menu_agent();
		$hidden = $this->execute_ability( self::UPDATE, $this->args( $menu, 'hide', array( 'item' => $child ) ) );
		$this->assertIsArray( $hidden, 'The fixture hide must succeed.' );
		$ability = $this->update_menu_ability();
		$input   = $this->args( $menu, 'show', array( 'item' => $child ) );

		$this->snapshot_call( $ability, $input );
		$kept = $this->kept_record( $ability );
		$this->assertIsArray( $kept, 'The first snapshot must keep a record.' );
		$this->assertSame( $parent, $kept['parent'], 'The record holds the child under its parent.' );

		// The child's parent moves to the hidden item (the existing refusal), without touching the child's post.
		update_post_meta( $child, MenuRules::PARENT_META, $queued );

		// A fresh snapshot of the changed state, on a second object, is not the record the first object kept.
		$second = $this->update_menu_ability();
		$this->snapshot_call( $second, $input );
		$fresh = $this->kept_record( $second );
		$this->assertIsArray( $fresh, 'The fresh snapshot must keep a record.' );
		$this->assertNotEquals( $kept, $fresh, 'The record is stale: the state it holds differs from the state now.' );
		$this->assertSame( $queued, $fresh['parent'] );

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_hidden_parent' );
		$this->assertSame( 'draft', get_post( $child )->post_status, 'The refused show writes nothing.' );
	}

	/**
	 * A move that an existing refusal stops (its new parent is hidden with the moved item published under it) keeps that refusal when the
	 * record is stale. The move changes the orders of three rows, so its record has orders. After the snapshot, B's order (a row the plan
	 * changes) is moved up to 10, so the orders the plan gives now differ from the record, and the tree stays consistent so the move is still
	 * valid; a fresh snapshot at that point proves the record is stale. Then the new parent is hidden, which is the existing refusal. A
	 * comparison placed before the existing refusals would see a state that differs from the record (after the hide the plan is refused and
	 * has no orders at all), report steadhand_refused_content_changed, and this test would fail.
	 */
	public function test_a_move_refusal_keeps_its_code_under_a_stale_record(): void {
		$fixture = $this->three();
		$this->menu_agent();
		$ability = $this->update_menu_ability();
		$input   = $this->args(
			$fixture['menu'],
			'move',
			array(
				'item'   => $fixture['a'],
				'parent' => $fixture['c'],
				'after'  => 0,
			)
		);

		$this->snapshot_call( $ability, $input );
		$kept = $this->kept_record( $ability );
		$this->assertIsArray( $kept, 'The first snapshot must keep a record.' );
		$this->assertNotEmpty( $kept['orders'], 'This move changes the order of rows, so its record holds orders.' );
		$this->assertSame( 0, $kept['parent'], 'The record holds the moved item at the top level.' );

		// B is a row the plan changes. Its order moves to 10, which keeps the tree consistent, so the move is still valid, but the orders the
		// plan gives differ from the record.
		wp_update_post(
			array(
				'ID'         => $fixture['b'],
				'menu_order' => 10,
			)
		);

		$second = $this->update_menu_ability();
		$this->snapshot_call( $second, $input );
		$fresh = $this->kept_record( $second );
		$this->assertIsArray( $fresh, 'The fresh snapshot must keep a record.' );
		$this->assertNotEquals( $kept, $fresh, 'The record is stale: the state it holds differs from the state now.' );
		$this->assertNotSame( $kept['orders'], $fresh['orders'], 'The orders the plan gives now differ from the record.' );

		// The new parent is hidden, which is the existing refusal, with the moved item published under it.
		wp_update_post(
			array(
				'ID'          => $fixture['c'],
				'post_status' => 'draft',
			)
		);
		$before = $this->menu_rows( $fixture['menu'] );

		$result = $this->execute_call( $ability, $input );

		$this->assert_refused( $result, 'steadhand_refused_hidden_parent' );
		$this->assertSame( $before, $this->menu_rows( $fixture['menu'] ), 'The refused move writes nothing.' );
	}
}
