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
	 * Replaces every statement the matcher accepts with the given one (an empty string blanks it), and counts them.
	 *
	 * @param callable $is_target  Receives the statement, returns true for the ones to replace.
	 * @param string   $replacement The statement to run instead.
	 * @param int      $count       Incremented for each replaced statement.
	 */
	private function replace_matching( callable $is_target, string $replacement, int &$count ): void {
		$hook = static function ( $query ) use ( $is_target, $replacement, &$count ): string {
			if ( ! $is_target( (string) $query ) ) {
				return (string) $query;
			}

			++$count;

			return $replacement;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Whether a statement is the whole-row read of one post.
	 *
	 * @param int $id Post ID.
	 */
	private function is_whole_row_of( int $id ): callable {
		return static fn( string $query ): bool => str_contains( $query, self::POST_ROW ) && 1 === preg_match( '/WHERE ID = ' . $id . '(?!\d)/', $query );
	}

	/**
	 * Whether a statement is core's read of one item's nav_menu terms (wp_get_object_terms()).
	 *
	 * @param int $item_id Item post ID.
	 */
	private function is_core_term_read_of( int $item_id ): callable {
		return static fn( string $query ): bool => str_contains( $query, 'nav_menu' ) && 1 === preg_match( '/tr\.object_id IN \(' . $item_id . '\)/', $query );
	}

	/**
	 * Whether a statement is Steadhand's checked membership read of one item (in_member_checked()).
	 *
	 * @param int $item_id Item post ID.
	 */
	private function is_checked_term_read_of( int $item_id ): callable {
		return static fn( string $query ): bool => str_contains( $query, 'steadhand:menu_child_terms' ) && 1 === preg_match( '/tr\.object_id = ' . $item_id . '(?!\d)/', $query );
	}

	/**
	 * A call of the ability that hides or shows an item.
	 *
	 * @param int    $menu The menu.
	 * @param string $op   The operation.
	 * @param int    $item The item.
	 */
	private function call( int $menu, string $op, int $item ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'kind' => 'classic',
				'menu' => $menu,
				'op'   => $op,
				'item' => $item,
			)
		);
	}

	/**
	 * A published parent with one child, the child in the state the test sets. The parent is hidden by the test's hide call.
	 *
	 * @param int    $menu            The menu.
	 * @param string $child_title     The child's title.
	 * @param bool   $child_published Whether the child is published (true) or a draft (false).
	 * @return int[] The parent and the child.
	 */
	private function parent_with_child( int $menu, string $child_title, bool $child_published = true ): array {
		$parent = $this->custom_item( $menu, 'Parent ' . $child_title, 'https://example.com/parent-' . sanitize_title( $child_title ) );
		$child  = $child_published
			? $this->custom_item( $menu, $child_title, 'https://example.com/' . sanitize_title( $child_title ), $parent )
			: $this->draft_custom_item( $menu, $child_title, 'https://example.com/' . sanitize_title( $child_title ), $parent );
		clean_post_cache( $parent );
		clean_post_cache( $child );
		get_post( $parent );
		get_post( $child );

		return array( $parent, $child );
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

	public function test_hide_is_refused_when_the_child_whole_row_read_is_blanked(): void {
		$menu = $this->classic_menu( 'Child blanked ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'BLANKED-CHILD' );
		$this->menu_agent();

		$blanked = 0;
		$this->replace_matching( $this->is_whole_row_of( $child ), '', $blanked );
		$result = $this->call( $menu, 'hide', $parent );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the child\'s whole-row read.' );
		$this->assertWPError( $result, 'A hide is refused while a published child cannot be confirmed.' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent is not hidden.' );
	}

	public function test_hide_is_refused_when_the_child_row_read_differs(): void {
		$menu = $this->classic_menu( 'Child differs ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'DIFFERING-CHILD' );
		$this->menu_agent();

		$rewritten = 0;
		$this->replace_matching( $this->is_whole_row_of( $child ), $this->whole_row_statement( $child, array( 'post_title' => "'X' AS post_title" ) ), $rewritten );
		$result = $this->call( $menu, 'hide', $parent );
		$this->assertGreaterThan( 0, $rewritten, 'The fault must really have happened at the child\'s whole-row read.' );
		$this->assertWPError( $result, 'A hide is refused while the child\'s confirmation returns a row that differs.' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent is not hidden.' );
	}

	public function test_hide_is_refused_when_the_child_cache_holds_another_items_object(): void {
		$menu = $this->classic_menu( 'Child poisoned ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'POISONED-CHILD' );

		$other = $this->custom_item( $menu, 'Other child', 'https://example.com/other-child' );
		$this->menu_agent();

		// The child's cache entry holds the other item's object again after each clean, as a request that fills it after the fresh read would.
		$foreign = clone get_post( $other );
		$this->on(
			'clean_post_cache',
			static function ( int $post_id ) use ( $child, $foreign ): void {
				if ( $post_id === $child ) {
					wp_cache_set( $child, $foreign, 'posts' );
				}
			},
			20,
			1
		);
		wp_cache_set( $child, $foreign, 'posts' );

		$result = $this->call( $menu, 'hide', $parent );
		$this->assertWPError( $result, 'A hide is refused while the child is published, whatever its cache entry holds.' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent is not hidden.' );
	}

	public function test_hide_is_refused_when_the_child_core_term_read_is_blanked(): void {
		$menu = $this->classic_menu( 'Child core terms ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'CORE-TERMS-CHILD' );
		$this->menu_agent();

		$blanked = 0;
		$this->replace_matching( $this->is_core_term_read_of( $child ), '', $blanked );
		$result = $this->call( $menu, 'hide', $parent );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at core\'s read of the child\'s menu terms.' );
		$this->assertWPError( $result, 'A hide is refused while the child\'s menu terms cannot be read.' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent is not hidden.' );
	}

	public function test_hide_is_refused_when_the_child_checked_membership_read_is_blanked(): void {
		$menu = $this->classic_menu( 'Child checked terms ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'CHECKED-TERMS-CHILD' );
		$this->menu_agent();

		$blanked = 0;
		$this->replace_matching( $this->is_checked_term_read_of( $child ), '', $blanked );
		$result = $this->call( $menu, 'hide', $parent );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the checked membership read.' );
		$this->assertWPError( $result, 'A hide is refused while the membership of the child cannot be read.' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent is not hidden.' );
	}

	public function test_hide_succeeds_with_only_a_draft_child(): void {
		$menu = $this->classic_menu( 'Draft child ' . wp_generate_password( 6, false ) );

		list( $parent ) = $this->parent_with_child( $menu, 'DRAFT-CHILD', false );
		$this->menu_agent();

		$this->assertIsArray( $this->call( $menu, 'hide', $parent ), 'Control: a parent with only a draft child is hidden.' );
		$this->assertSame( 'draft', $this->raw_row( $parent )->post_status );
	}

	public function test_a_child_that_cannot_be_confirmed_is_ruled_out_only_by_its_stored_status(): void {
		global $wpdb;

		$menu = $this->classic_menu( 'Draft unconfirmed ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'UNCONFIRMED-CHILD' );
		$this->assertTrue( MenuRules::visible_child( $child, $parent, (int) $menu ), 'Control: the published child is visible.' );

		// Stored as draft: the checked status read rules the unconfirmed child out.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $child ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
		$blanked = 0;
		$this->replace_matching( $this->is_whole_row_of( $child ), '', $blanked );
		$this->assertFalse( MenuRules::visible_child( $child, $parent, (int) $menu ), 'A child that cannot be confirmed, stored as draft, is not visible.' );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the child\'s whole-row read.' );
		$this->clear_faults();

		// Stored as published again: an unconfirmed child cannot be ruled out, so it counts as visible.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $child ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
		$blanked = 0;
		$this->replace_matching( $this->is_whole_row_of( $child ), '', $blanked );
		$this->assertTrue( MenuRules::visible_child( $child, $parent, (int) $menu ), 'A child that cannot be confirmed and is stored as published counts as visible.' );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the child\'s whole-row read.' );
	}

	public function test_a_child_whose_stored_row_cannot_be_read_either_counts_as_visible(): void {
		$menu = $this->classic_menu( 'Unreadable child ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'UNREADABLE-CHILD' );

		$whole = 0;
		$light = 0;
		$this->replace_matching( $this->is_whole_row_of( $child ), '', $whole );
		$this->blank_and_count( 'steadhand:menu_child */', $light );
		$this->assertTrue( MenuRules::visible_child( $child, $parent, (int) $menu ), 'A child whose confirmation and stored-status reads both fail cannot be ruled out.' );
		$this->assertGreaterThan( 0, $whole, 'The fault must really have happened at the child\'s whole-row read.' );
		$this->assertGreaterThan( 0, $light, 'The fault must really have happened at the stored-status read.' );

		$result = $this->call( $menu, 'hide', $parent );
		$this->assertWPError( $result, 'The hide is refused while the child cannot be read at all.' );
		$this->clear_faults();
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent is still published.' );
	}

	public function test_a_child_that_no_longer_exists_is_not_visible(): void {
		$menu = $this->classic_menu( 'Deleted child ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'DELETED-CHILD' );
		wp_delete_post( $child, true );

		$this->assertFalse( MenuRules::visible_child( $child, $parent, (int) $menu ), 'A clean read with no row rules the child out.' );
	}

	public function test_an_unconfirmed_child_stored_as_another_type_is_ruled_out(): void {
		global $wpdb;

		$menu = $this->classic_menu( 'Other type child ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'OTHER-TYPE-CHILD' );
		$wpdb->update( $wpdb->posts, array( 'post_type' => 'post' ), array( 'ID' => $child ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.

		$blanked = 0;
		$this->replace_matching( $this->is_whole_row_of( $child ), '', $blanked );
		$this->assertFalse( MenuRules::visible_child( $child, $parent, (int) $menu ), 'A published row of another type is not a visible child.' );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the child\'s whole-row read.' );
	}

	public function test_a_stored_status_read_that_returns_another_posts_row_rules_nothing_out(): void {
		global $wpdb;

		$menu = $this->classic_menu( 'Foreign row child ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'FOREIGN-ROW-CHILD' );

		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$whole   = 0;
		$foreign = 0;
		$this->replace_matching( $this->is_whole_row_of( $child ), '', $whole );
		$this->rewrite_and_count( 'steadhand:menu_child */', "SELECT /* steadhand:menu_child */ ID, post_type, post_status FROM $wpdb->posts WHERE ID = $draft", $foreign ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, in a statement the test rewrites on purpose.
		$this->assertTrue( MenuRules::visible_child( $child, $parent, (int) $menu ), 'Another post\'s draft row cannot rule the child out.' );
		$this->assertGreaterThan( 0, $whole, 'The fault must really have happened at the child\'s whole-row read.' );
		$this->assertGreaterThan( 0, $foreign, 'The stored-status read must really have been rewritten.' );
	}

	public function test_a_published_child_that_is_only_in_another_menu_does_not_block_the_hide(): void {
		$menu  = $this->classic_menu( 'Home menu ' . wp_generate_password( 6, false ) );
		$other = $this->classic_menu( 'Other menu ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'ELSEWHERE-CHILD' );
		wp_set_object_terms( $child, array( (int) $other ), 'nav_menu' );
		$this->menu_agent();

		$this->assertIsArray( $this->call( $menu, 'hide', $parent ), 'A child that is only in another menu is not a visible child of this menu.' );
		$this->assertSame( 'draft', $this->raw_row( $parent )->post_status );
	}

	public function test_a_child_published_during_the_hide_with_its_confirmation_blanked_puts_the_parent_back(): void {
		global $wpdb;

		$menu = $this->classic_menu( 'Child during hide ' . wp_generate_password( 6, false ) );

		list( $parent, $child ) = $this->parent_with_child( $menu, 'LATE-CHILD', false );
		$this->menu_agent();

		$blanked = 0;
		$this->on(
			'transition_post_status',
			function ( mixed $new_status, mixed $old_status, mixed $post ) use ( $parent, $child, $wpdb, &$blanked ): void {
				unset( $old_status );
				if ( 'draft' === $new_status && $post instanceof \WP_Post && $parent === (int) $post->ID ) {
					$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $child ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
					$this->replace_matching( $this->is_whole_row_of( $child ), '', $blanked );
				}
			},
			10,
			3
		);

		$result = $this->call( $menu, 'hide', $parent );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened: the child\'s confirmation was blanked during the hide.' );
		$this->assertWPError( $result, 'The hide must not report success.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent must be put back to visible.' );
	}

	public function test_the_permission_check_follows_the_stored_row_when_the_cached_item_differs(): void {
		$menu = $this->classic_menu( 'Lenient permission ' . wp_generate_password( 6, false ) );
		$item = $this->primed_item( $menu, 'LENIENT-ITEM' );
		$this->menu_agent();

		// The permission path makes the item fresh first, so the wrong object is put back after each clean, as a request that fills the cache
		// after the fresh read would leave it.
		$wrong                    = clone get_post( $item );
		$wrong->post_modified_gmt = '1999-01-01 00:00:00';
		$this->on(
			'clean_post_cache',
			static function ( int $post_id ) use ( $item, $wrong ): void {
				if ( $post_id === $item ) {
					wp_cache_set( $item, $wrong, 'posts' );
				}
			},
			20,
			1
		);
		wp_cache_set( $item, $wrong, 'posts' );

		$this->assertTrue( $this->permission_of( $this->rename_args( $menu, $item ) ), 'A cached item that differs from a clean stored row is decided on the stored row, so the rename is allowed.' );
	}

	public function test_a_hide_makes_no_write_when_the_items_own_confirmation_fails(): void {
		$menu = $this->classic_menu( 'Hide own row ' . wp_generate_password( 6, false ) );
		$item = $this->primed_item( $menu, 'HIDE-OWN-ITEM' );
		$this->menu_agent();

		$blanked = 0;
		$this->replace_matching( $this->is_whole_row_of( $item ), '', $blanked );
		$result = $this->call( $menu, 'hide', $item );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the item\'s whole-row read.' );
		$this->assertWPError( $result, 'A hide of an item that cannot be confirmed is refused.' );
		$this->assertSame( 'publish', $this->raw_row( $item )->post_status, 'The item is not hidden.' );
	}
}
