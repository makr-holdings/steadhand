<?php
/**
 * The classic menu item reads confirm the item against its stored row (FreshPost::confirmed_post() and checked_post(), SPEC §14.1):
 * the writer's fresh state (MenuRules::fresh_state()), the update-menu permission check, and the read back after a write.
 *
 * A confirmation read that is blanked, or that returns another row or a row that differs, must refuse the item. Each negative test
 * first shows that its fault really happened (a counter on the statement), so a pass cannot come from another cause.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\UpdateMenu;
use Steadhand\Capabilities;
use Steadhand\Pipeline\FreshPost;
use Steadhand\Pipeline\MenuRules;
use Steadhand\Plugin;

/**
 * Every query filter this class adds is removed by tearDown(), so later reads are honest again.
 */
final class MenuItemStoredRowTest extends MenuWriteTestCase {

	private const POST_CHECK = 'steadhand:post_check';
	private const POST_ROW   = 'steadhand:post_row';

	/**
	 * Core's columns of the posts table, in schema order.
	 */
	private const CORE_COLUMNS = array( 'ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count' );

	/**
	 * The query filters this class adds.
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	/**
	 * Removes the query filters this class added, then the fixtures of the base class.
	 */
	protected function tearDown(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();

		parent::tearDown();
	}

	/**
	 * Removes the query filters this class added, so the reads that follow are honest again.
	 */
	private function clear_faults(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();
	}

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
	 * Calls the permission callback of update-menu with the arguments, as the pipeline does, and returns what it answered.
	 *
	 * @param array<string, mixed> $args Input.
	 * @return mixed
	 */
	private function permission_of( array $args ): mixed {
		$registry  = ( new Plugin() )->registry();
		$callbacks = $registry->args_for( $this->update_menu_ability() );

		return $callbacks['permission_callback']( $args );
	}

	/**
	 * A call of the ability that renames an item.
	 *
	 * @param int    $menu  The menu.
	 * @param int    $item  The item.
	 * @param string $title The new title.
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
	 * The arguments of an update-menu rename, for the permission callback.
	 *
	 * @param int $menu The menu.
	 * @param int $item The item.
	 * @return array<string, mixed>
	 */
	private function rename_args( int $menu, int $item ): array {
		return array(
			'kind'  => 'classic',
			'menu'  => $menu,
			'op'    => 'update',
			'item'  => $item,
			'title' => 'PERMISSION-TITLE',
		);
	}

	/**
	 * The stored title of a post, read straight from the table.
	 *
	 * @param int $post_id Post ID.
	 */
	private function stored_title( int $post_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM $wpdb->posts WHERE ID = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table; an uncached read on purpose.
	}

	/**
	 * Blanks every statement that contains the marker, and counts them. The query returns false, as a failed read does.
	 *
	 * @param string $marker Text the statement contains.
	 * @param int    $count  Incremented for each blanked statement.
	 */
	private function blank_and_count( string $marker, int &$count ): void {
		$hook = static function ( $query ) use ( $marker, &$count ): string {
			if ( ! str_contains( (string) $query, $marker ) ) {
				return (string) $query;
			}

			++$count;

			return '';
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Replaces every statement that contains the marker with the given one, and counts them.
	 *
	 * @param string $marker      Text the statement contains.
	 * @param string $replacement The statement to run instead.
	 * @param int    $count       Incremented for each replaced statement.
	 */
	private function rewrite_and_count( string $marker, string $replacement, int &$count ): void {
		$hook = static function ( $query ) use ( $marker, $replacement, &$count ): string {
			if ( ! str_contains( (string) $query, $marker ) ) {
				return (string) $query;
			}

			++$count;

			return $replacement;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Blanks the whole-row statement only when it is the confirmation read of read_back(), the read back after a write. The
	 * statement that fresh_state() makes inside the same call is not blanked, so the only failing read is the read back.
	 *
	 * @param int $count Incremented for each blanked statement.
	 */
	private function blank_the_read_back_only( int &$count ): void {
		$hook = static function ( $query ) use ( &$count ): string {
			if ( ! str_contains( (string) $query, self::POST_ROW ) || ! self::called_from_read_back() ) {
				return (string) $query;
			}

			++$count;

			return '';
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Whether the code running is the confirmation of UpdateMenu::read_back(), per the call stack: the innermost confirmed_post() is called
	 * from read_back() itself, not from MenuRules::fresh_state().
	 */
	private static function called_from_read_back(): bool {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
		foreach ( $frames as $index => $frame ) {
			if ( FreshPost::class === ( $frame['class'] ?? '' ) && 'confirmed_post' === ( $frame['function'] ?? '' ) ) {
				$caller = $frames[ $index + 1 ] ?? array();

				return UpdateMenu::class === ( $caller['class'] ?? '' ) && 'read_back' === ( $caller['function'] ?? '' );
			}
		}

		return false;
	}

	/**
	 * The whole-row statement FreshPost runs for a post, with some columns replaced by an expression.
	 *
	 * @param int                   $id       Post ID.
	 * @param array<string, string> $replaced Column => SQL expression that stands for it.
	 */
	private function whole_row_statement( int $id, array $replaced = array() ): string {
		global $wpdb;

		$columns = array();
		foreach ( self::CORE_COLUMNS as $column ) {
			$columns[] = $replaced[ $column ] ?? $column;
		}

		return 'SELECT /* steadhand:post_row */ ' . implode( ', ', $columns ) . " FROM $wpdb->posts WHERE ID = $id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, in a statement the test rewrites on purpose.
	}

	/**
	 * A published, linked-in menu item with a stored title, primed in the object cache.
	 *
	 * @param int    $menu  The menu.
	 * @param string $title The stored title.
	 */
	private function primed_item( int $menu, string $title ): int {
		$item = $this->custom_item( $menu, $title, 'https://example.com/' . sanitize_title( $title ) );
		clean_post_cache( $item );
		get_post( $item );

		return $item;
	}

	public function test_fresh_state_returns_the_state_of_a_healthy_item(): void {
		$menu = $this->classic_menu( 'Stored row healthy ' . wp_generate_password( 6, false ) );
		$item = $this->primed_item( $menu, 'HEALTHY-ITEM' );

		$state = MenuRules::fresh_state( $item );
		$this->assertIsArray( $state, 'Control: the state of a healthy item is returned.' );
		$this->assertSame( $item, $state['id'] );
		$this->assertSame( $menu, $state['menu'] );
		$this->assertSame( 'HEALTHY-ITEM', $state['title'] );
	}

	public function test_fresh_state_is_null_when_the_whole_row_confirmation_read_is_blanked(): void {
		$menu = $this->classic_menu( 'Stored row blanked ' . wp_generate_password( 6, false ) );
		$item = $this->primed_item( $menu, 'BLANKED-ITEM' );
		$this->assertIsArray( MenuRules::fresh_state( $item ), 'Control: the item reads before the fault.' );

		$blanked = 0;
		$this->blank_and_count( self::POST_ROW, $blanked );
		$state = MenuRules::fresh_state( $item );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the whole-row read.' );
		$this->assertNull( $state, 'fresh_state() refuses a healthy item whose whole-row read is blanked: the item cannot be confirmed.' );
		$this->clear_faults();
		$this->assertIsArray( MenuRules::fresh_state( $item ), 'Control: the item reads once the fault is removed.' );
	}

	public function test_fresh_state_is_null_when_the_confirmation_read_returns_a_row_that_differs(): void {
		$menu = $this->classic_menu( 'Stored row differs ' . wp_generate_password( 6, false ) );
		$item = $this->primed_item( $menu, 'DIFFERING-ITEM' );

		$rewritten = 0;
		$this->rewrite_and_count( self::POST_ROW, $this->whole_row_statement( $item, array( 'post_title' => "'X' AS post_title" ) ), $rewritten );
		$state = MenuRules::fresh_state( $item );
		$this->assertGreaterThan( 0, $rewritten, 'The fault must really have happened at the whole-row read.' );
		$this->assertNull( $state, 'fresh_state() refuses an item whose confirmation read returns a title that differs from the stored row.' );
		$this->assertSame( 'DIFFERING-ITEM', $this->stored_title( $item ), 'Control: the stored title is not the one the read returned.' );
		$this->clear_faults();
		$this->assertIsArray( MenuRules::fresh_state( $item ), 'Control: the item reads once the fault is removed.' );
	}

	public function test_fresh_state_is_null_when_the_confirmation_read_returns_another_items_row(): void {
		global $wpdb;

		$menu  = $this->classic_menu( 'Stored row other ' . wp_generate_password( 6, false ) );
		$item  = $this->primed_item( $menu, 'ASKED-ITEM' );
		$other = $this->custom_item( $menu, 'OTHER-ITEM', 'https://example.com/other' );

		$rewritten = 0;
		$this->rewrite_and_count( self::POST_ROW, "SELECT /* steadhand:post_row */ * FROM $wpdb->posts WHERE ID = $other", $rewritten ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, in a statement the test rewrites on purpose.
		$state = MenuRules::fresh_state( $item );
		$this->assertGreaterThan( 0, $rewritten, 'The fault must really have happened at the whole-row read.' );
		$this->assertNull( $state, 'fresh_state() refuses an item whose confirmation read returns another item\'s row.' );
		$this->clear_faults();
		$this->assertIsArray( MenuRules::fresh_state( $item ), 'Control: the item reads once the fault is removed.' );
	}

	public function test_permission_refuses_an_item_whose_light_confirmation_read_is_blanked_and_allows_a_healthy_one(): void {
		$menu = $this->classic_menu( 'Stored row permission ' . wp_generate_password( 6, false ) );
		$item = $this->primed_item( $menu, 'PERMISSION-ITEM' );
		$this->menu_agent();

		$this->assertTrue( $this->permission_of( $this->rename_args( $menu, $item ) ), 'Control: the permission allows a healthy item.' );

		$blanked = 0;
		$this->blank_and_count( self::POST_CHECK, $blanked );
		$allowed = $this->permission_of( $this->rename_args( $menu, $item ) );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the light confirmation read.' );
		$this->assertNotSame( true, $allowed, 'The permission check refuses an item whose stored row cannot be read.' );
		$this->clear_faults();
		$this->assertTrue( $this->permission_of( $this->rename_args( $menu, $item ) ), 'Control: the permission allows the item once the fault is removed.' );
	}

	public function test_a_rename_whose_confirmation_read_is_blanked_makes_no_write(): void {
		$menu = $this->classic_menu( 'Stored row rename ' . wp_generate_password( 6, false ) );
		$item = $this->primed_item( $menu, 'STORED-ITEM-TITLE' );
		$this->menu_agent();

		$blanked = 0;
		$this->blank_and_count( self::POST_ROW, $blanked );
		$result = $this->rename( $menu, $item, 'AGENT-ITEM-TITLE' );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the whole-row read.' );
		$this->assertWPError( $result, 'A rename whose item cannot be confirmed is refused.' );
		$this->assertSame( 'STORED-ITEM-TITLE', $this->stored_title( $item ), 'The stored title is unchanged.' );

		// Control: the same rename succeeds on honest reads.
		$this->clear_faults();
		$this->assertIsArray( $this->rename( $menu, $item, 'AGENT-ITEM-TITLE' ), 'Control: the rename succeeds on honest reads.' );
		$this->assertSame( 'AGENT-ITEM-TITLE', $this->stored_title( $item ) );
	}

	public function test_a_read_back_that_cannot_confirm_the_item_reports_a_partial_result(): void {
		$menu = $this->classic_menu( 'Stored row read back ' . wp_generate_password( 6, false ) );
		$item = $this->primed_item( $menu, 'READ-BACK-ITEM' );
		$this->menu_agent();

		$blanked = 0;
		$this->blank_the_read_back_only( $blanked );
		$result = $this->rename( $menu, $item, 'WRITTEN-ITEM-TITLE' );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the read back.' );
		$this->clear_faults();
		$this->assertWPError( $result, 'A call whose read back cannot confirm the item does not report success.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertSame( 'WRITTEN-ITEM-TITLE', $this->stored_title( $item ), 'The write itself happened: the partial result says so.' );
	}
}
