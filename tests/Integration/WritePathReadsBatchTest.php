<?php
/**
 * The write-path reads that must not take a failed read for an empty result. Covered here: a classic menu item's parent link
 * (MenuRules::fresh_links(), through fresh_state()), the published child query (fresh_published_child_ids(), through
 * has_visible_child()), the menu comment capability (MetaCaps::map_menu_comment()), the reads update-post makes after a write
 * (UpdatePost::unsent_changed()), and the read back of a no-op hide (UpdateMenu::item_after()).
 *
 * Each negative test first shows that its fault really happened (a counter on the statement), so a pass cannot come from another
 * cause. Each fault is removed before the control that follows it.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\UpdateMenu;
use Steadhand\Abilities\UpdatePost;
use Steadhand\Capabilities;
use Steadhand\Pipeline\FreshPost;
use Steadhand\Pipeline\MenuRules;
use Steadhand\Pipeline\PostWriter;

/**
 * Every query filter and cache entry this class adds is removed by tearDown(), so later reads are honest again. It also covers the
 * failed-save read of update-post (UpdatePost::failed_update()), the stored parent links of items_fresh() (MenuRules::stored_parents()),
 * the menu term grant (MetaCaps::map_menu_term()) and the slug check of a restore (PostWriter::restored_without_slug()).
 */
final class WritePathReadsBatchTest extends MenuWriteTestCase {

	use BlanksReads;

	private const POST_ROW = 'steadhand:post_row';

	/**
	 * The query filters this class adds.
	 *
	 * @var callable[]
	 */
	private array $hooks = array();

	/**
	 * Cache entries this class poisoned, as array( ID, group ).
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $poisoned = array();

	/**
	 * Removes the query filters and cache entries this class added, then the fixtures of the base class.
	 */
	protected function tearDown(): void {
		$this->stop_blanking();
		$this->clear_faults();
		foreach ( $this->poisoned as $entry ) {
			wp_cache_delete( $entry[0], $entry[1] );
		}
		$this->poisoned = array();

		parent::tearDown();
	}

	/**
	 * Removes the query filters this class added, so the reads that follow are honest again.
	 */
	private function clear_faults(): void {
		foreach ( $this->hooks as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->hooks = array();
	}

	/**
	 * Blanks every statement the matcher accepts (the query returns false, as a failed read does), and counts them.
	 *
	 * @param callable $is_target Receives the statement, returns true for the ones to blank.
	 * @param int      $count     Incremented for each blanked statement.
	 */
	private function blank_matching( callable $is_target, int &$count ): void {
		$hook = static function ( $query ) use ( $is_target, &$count ): string {
			$query = (string) $query;
			if ( ! $is_target( $query ) ) {
				return $query;
			}

			++$count;

			return '';
		};
		add_filter( 'query', $hook );
		$this->hooks[] = $hook;
	}

	/**
	 * Whether the call stack has a frame of the given class and method.
	 *
	 * @param string $owner  Class name.
	 * @param string $method Method name.
	 */
	private static function in_stack( string $owner, string $method ): bool {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
		foreach ( $frames as $frame ) {
			if ( ( $frame['class'] ?? '' ) === $owner && ( $frame['function'] ?? '' ) === $method ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the innermost frame of one class and method is called from another method, per the call stack.
	 *
	 * @param string $inner_owner  Class of the inner call.
	 * @param string $inner_method Method of the inner call.
	 * @param string $outer_owner  Class of the caller.
	 * @param string $outer_method Method of the caller.
	 */
	private static function innermost_called_from( string $inner_owner, string $inner_method, string $outer_owner, string $outer_method ): bool {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
		foreach ( $frames as $index => $frame ) {
			if ( ( $frame['class'] ?? '' ) === $inner_owner && ( $frame['function'] ?? '' ) === $inner_method ) {
				$caller = $frames[ $index + 1 ] ?? array();

				return ( $caller['class'] ?? '' ) === $outer_owner && ( $caller['function'] ?? '' ) === $outer_method;
			}
		}

		return false;
	}

	/**
	 * Whether a statement reads the parent links of one item: it names the stored parent meta key and has the item's ID as the value.
	 * The checked read and the cached read of a menu's children both match it.
	 *
	 * @param int $item_id The parent item's ID.
	 */
	private function is_children_query_of( int $item_id ): callable {
		return static fn( string $query ): bool => str_contains( $query, '_menu_item_menu_item_parent' ) && 1 === preg_match( '/meta_value\s*=\s*\'' . $item_id . '\'/', $query );
	}

	/**
	 * The menu agent: it may change menus and publish in them.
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
	 * A call of update-menu that renames an item.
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
	 * A call of update-menu that hides or shows an item.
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
	 * A call of update-menu that moves an item to the top level, first in the menu.
	 *
	 * @param int $menu The menu.
	 * @param int $item The item.
	 */
	private function move_to_top( int $menu, int $item ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'kind'   => 'classic',
				'menu'   => $menu,
				'op'     => 'move',
				'item'   => $item,
				'parent' => 0,
				'after'  => 0,
			)
		);
	}

	/**
	 * The stored parent link of an item, read straight from the meta table.
	 *
	 * @param int $item Item post ID.
	 */
	private function stored_parent( int $item ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $item, MenuRules::PARENT_META ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table; an uncached read on purpose.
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
	 * A published parent with one published child, both in the menu. The child's parent link is the parent.
	 *
	 * @param int    $menu  The menu.
	 * @param string $child The child's title.
	 * @return int[] The parent and the child.
	 */
	private function parent_and_child( int $menu, string $child ): array {
		$parent = $this->custom_item( $menu, 'Parent of ' . $child, 'https://example.com/parent-' . sanitize_title( $child ) );
		$item   = $this->custom_item( $menu, $child, 'https://example.com/' . sanitize_title( $child ), $parent );
		clean_post_cache( $parent );
		clean_post_cache( $item );
		get_post( $parent );
		get_post( $item );

		return array( $parent, $item );
	}

	/**
	 * The caps map_meta_cap gives for edit_comment on a comment, inside a write call of update-menu. The Steadhand comment mapping applies
	 * in any running Steadhand call (MetaCaps::map() does not check is_menu_call() for comments), so this helper only sets the call up
	 * as a menu write. The caps are array( 'exist' ) when the mapping leaves core's answer alone.
	 *
	 * @param int $user    The agent.
	 * @param int $comment The comment.
	 * @return string[]
	 */
	private function mapped_comment_caps( int $user, int $comment ): array {
		return (array) $this->as_update_menu_write(
			static fn(): array => (array) apply_filters( 'map_meta_cap', array( 'exist' ), 'edit_comment', $user, array( $comment ) )
		);
	}

	/**
	 * An approved comment on a post.
	 *
	 * @param int $post_id The post.
	 */
	private function comment_on( int $post_id ): int {
		return (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $post_id,
				'comment_content'      => 'A comment for the write-path batch',
				'comment_approved'     => '1',
				'comment_author'       => 'Batch Tester',
				'comment_author_email' => 'batch-tester@example.test',
			)
		);
	}

	public function test_a_rename_of_a_child_whose_parent_link_cannot_be_read_makes_no_write(): void {
		$menu  = $this->classic_menu( 'Batch parent rename ' . wp_generate_password( 6, false ) );
		$child = $this->parent_and_child( $menu, 'PARENT-RENAME-CHILD' )[1];
		$this->menu_agent();

		$this->assertIsArray( $this->rename( $menu, $child, 'PARENT-RENAME-HEALTHY' ), 'Control: the rename succeeds on honest reads.' );

		$blanked = 0;
		$this->blank_matching( static fn( string $query ): bool => str_contains( $query, 'steadhand:menu_item_links' ), $blanked );
		$result = $this->rename( $menu, $child, 'PARENT-RENAME-BLANKED' );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the parent link read.' );
		$this->assertWPError( $result, 'A rename whose parent link cannot be read is refused.' );
		$this->assertSame( 'PARENT-RENAME-HEALTHY', $this->stored_title( $child ), 'Nothing is written: the title is unchanged.' );

		$this->clear_faults();
		$this->assertIsArray( $this->rename( $menu, $child, 'PARENT-RENAME-AFTER' ), 'Control: the rename succeeds once the fault is removed.' );
	}

	public function test_a_hide_of_a_child_whose_parent_link_cannot_be_read_makes_no_write(): void {
		$menu  = $this->classic_menu( 'Batch parent hide ' . wp_generate_password( 6, false ) );
		$child = $this->parent_and_child( $menu, 'PARENT-HIDE-CHILD' )[1];
		$this->menu_agent();

		$blanked = 0;
		$this->blank_matching( static fn( string $query ): bool => str_contains( $query, 'steadhand:menu_item_links' ), $blanked );
		$result = $this->call( $menu, 'hide', $child );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the parent link read.' );
		$this->assertWPError( $result, 'A hide whose parent link cannot be read is refused.' );
		$this->assertSame( 'publish', $this->raw_row( $child )->post_status, 'Nothing is written: the child is not hidden.' );

		$this->clear_faults();
		$this->assertIsArray( $this->call( $menu, 'hide', $child ), 'Control: the hide succeeds once the fault is removed.' );
	}

	public function test_a_move_of_a_child_whose_parent_link_cannot_be_read_makes_no_write(): void {
		$menu = $this->classic_menu( 'Batch parent move ' . wp_generate_password( 6, false ) );

		// Distinct positions, so that the menu order is not ambiguous and a healthy move is allowed.
		$parent = $this->custom_item( $menu, 'MOVE-PARENT', 'https://example.com/move-parent', 0, 1 );
		$child  = $this->custom_item( $menu, 'MOVE-CHILD', 'https://example.com/move-child', $parent, 2 );
		clean_post_cache( $child );
		get_post( $child );
		$this->menu_agent();

		$blanked = 0;
		$this->blank_matching( static fn( string $query ): bool => str_contains( $query, 'steadhand:menu_item_links' ), $blanked );
		$result = $this->move_to_top( $menu, $child );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the parent link read.' );
		$this->assertWPError( $result, 'A move whose parent link cannot be read is refused.' );
		$this->assertSame( (string) $parent, $this->stored_parent( $child ), 'Nothing is written: the parent link is unchanged.' );

		$this->clear_faults();
		$this->assertIsArray( $this->move_to_top( $menu, $child ), 'Control: the move succeeds once the fault is removed.' );
		$this->assertSame( '0', $this->stored_parent( $child ), 'Control: the move is written.' );
	}

	public function test_a_hide_of_a_parent_is_refused_when_its_child_query_cannot_be_read(): void {
		$menu   = $this->classic_menu( 'Batch children ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'CHILDLESS-PARENT', 'https://example.com/childless-parent' );
		clean_post_cache( $parent );
		get_post( $parent );
		$this->menu_agent();

		$blanked = 0;
		$this->blank_matching( $this->is_children_query_of( $parent ), $blanked );
		$result = $this->call( $menu, 'hide', $parent );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the child query.' );
		$this->assertWPError( $result, 'A hide is refused when the child query cannot be read, not taken as "no children".' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'Nothing is written: the parent is not hidden.' );

		$this->clear_faults();
		$this->assertIsArray( $this->call( $menu, 'hide', $parent ), 'Control: the hide of the childless parent succeeds on honest reads.' );
		$this->assertSame( 'draft', $this->raw_row( $parent )->post_status, 'Control: the parent is hidden.' );
	}

	public function test_the_comment_capability_is_refused_when_the_comment_read_returns_another_comment(): void {
		$agent   = $this->act_as_agent();
		$post    = $this->admin_post( array( 'post_title' => 'Comment host' ) );
		$other   = $this->admin_post( array( 'post_title' => 'Other host' ) );
		$comment = $this->comment_on( $post );
		$foreign = $this->comment_on( $other );

		$this->assertSame( array( 'exist' ), $this->mapped_comment_caps( $agent, $comment ), 'Control: a healthy comment on an ordinary post keeps core\'s answer.' );

		// The object cache now holds another comment under this comment's ID.
		wp_cache_set( $comment, get_comment( $foreign ), 'comment' );
		$this->poisoned[] = array( $comment, 'comment' );

		$this->assertSame( array( 'do_not_allow' ), $this->mapped_comment_caps( $agent, $comment ), 'A comment read that returns another ID is refused.' );
	}

	public function test_the_comment_capability_is_refused_when_the_post_read_returns_another_post(): void {
		$agent   = $this->act_as_agent();
		$post    = $this->admin_post( array( 'post_title' => 'Comment post' ) );
		$other   = $this->admin_post( array( 'post_title' => 'Foreign post' ) );
		$comment = $this->comment_on( $post );

		$this->assertSame( array( 'exist' ), $this->mapped_comment_caps( $agent, $comment ), 'Control: a healthy comment on an ordinary post keeps core\'s answer.' );

		// The object cache now holds another, ordinary post under the comment's post ID, so only the ID check refuses it.
		wp_cache_set( $post, get_post( $other ), 'posts' );
		$this->poisoned[] = array( $post, 'posts' );

		$this->assertSame( array( 'do_not_allow' ), $this->mapped_comment_caps( $agent, $comment ), 'A post read that returns another ID is refused.' );
	}

	public function test_update_post_reports_a_partial_error_when_its_read_after_a_change_cannot_be_confirmed(): void {
		$post = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'UPDATE-BEFORE',
			)
		);
		$this->act_as_agent();

		$this->assertIsArray(
			$this->execute_ability(
				'steadhand/update-post',
				array(
					'id'    => $post,
					'title' => 'UPDATE-HEALTHY',
				)
			),
			'Control: the update succeeds on honest reads.'
		);

		$blanked = 0;
		$this->blank_matching(
			static fn( string $query ): bool => str_contains( $query, self::POST_ROW ) && self::in_stack( UpdatePost::class, 'unsent_changed' ),
			$blanked
		);
		$result = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'    => $post,
				'title' => 'UPDATE-BLANKED',
			)
		);
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the read after the change.' );
		$this->assertWPError( $result, 'A read after a change that cannot be confirmed is reported, not taken as unchanged.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertSame( 'UPDATE-BLANKED', $this->stored_title( $post ), 'The write itself happened: the partial error says the change was at least partly applied.' );

		$this->clear_faults();
		$this->assertIsArray(
			$this->execute_ability(
				'steadhand/update-post',
				array(
					'id'    => $post,
					'title' => 'UPDATE-AFTER',
				)
			),
			'Control: the update succeeds once the fault is removed.'
		);
	}

	public function test_a_hide_of_an_already_hidden_item_whose_read_back_fails_does_not_say_it_was_changed(): void {
		$menu = $this->classic_menu( 'Batch no-op hide ' . wp_generate_password( 6, false ) );
		$item = $this->draft_custom_item( $menu, 'ALREADY-HIDDEN', 'https://example.com/already-hidden' );
		$this->menu_agent();

		$blanked = 0;
		$this->blank_matching(
			static fn( string $query ): bool => str_contains( $query, self::POST_ROW ) && self::innermost_called_from( FreshPost::class, 'confirmed_post', UpdateMenu::class, 'read_back' ),
			$blanked
		);
		$result = $this->call( $menu, 'hide', $item );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the read back.' );
		$this->assertWPError( $result, 'A read back that cannot confirm the item is reported.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertStringNotContainsString( 'was changed', $result->get_error_message(), 'A call that changed nothing does not say it changed the item.' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item stays hidden.' );

		$this->clear_faults();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ), 'Control: the no-op hide succeeds on honest reads.' );
	}

	public function test_update_post_reports_a_partial_error_when_the_post_after_a_failed_save_cannot_be_confirmed(): void {
		$post = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'FAILED-BEFORE',
			)
		);
		$this->act_as_agent();

		// The save fails (WordPress refuses an empty post), so the call reads the post back to see what it holds. That read is blanked.
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->blank_reads_from( self::POST_ROW, UpdatePost::class, 'failed_update' );
		try {
			$result = $this->execute_ability(
				'steadhand/update-post',
				array(
					'id'    => $post,
					'title' => 'FAILED-AFTER',
				)
			);
		} finally {
			$this->stop_blanking();
			remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		}

		$this->assertGreaterThan( 0, $this->blanked, 'The fault must really have happened at the read after the failed save.' );
		$this->assertWPError( $result, 'A save that fails and a post that cannot be read back is refused.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code(), 'A post that cannot be confirmed is reported as partial, never as unchanged.' );
		$this->assertSame( 'FAILED-BEFORE', $this->stored_title( $post ), 'The failed save wrote nothing.' );
	}

	public function test_items_fresh_gives_every_item_a_parent_of_minus_one_when_the_stored_parent_links_cannot_be_read(): void {
		$menu   = $this->classic_menu( 'Batch parents ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.test/parent', 0, 1 );
		$this->custom_item( $menu, 'Child', 'https://example.test/child', $parent, 2 );
		$term = $this->menu_term( $menu );

		$this->blank_reads_from( 'steadhand:menu_links', MenuRules::class, 'items_fresh', 'stored_parents' );
		$rows = MenuRules::items_fresh( $term );
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $this->blanked, 'The fault must really have happened at the stored parent links.' );
		$this->assertCount( 2, $rows, 'Both items are listed.' );
		foreach ( $rows as $row ) {
			$this->assertSame( -1, $row['parent'], 'An unreadable parent link matches no item, so no item is taken for the top level.' );
		}
	}

	public function test_items_fresh_reads_the_stored_parent_links_through_a_checked_read(): void {
		$menu   = $this->classic_menu( 'Batch stored ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.test/parent', 0, 1 );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.test/child', $parent, 2 );
		$term   = $this->menu_term( $menu );

		$reads   = 0;
		$counter = static function ( $query ) use ( &$reads ): string {
			$query = (string) $query;
			if ( str_contains( $query, 'steadhand:menu_links' ) ) {
				++$reads;
			}

			return $query;
		};
		add_filter( 'query', $counter );
		try {
			$rows = MenuRules::items_fresh( $term );
		} finally {
			remove_filter( 'query', $counter );
		}

		$parents = array();
		foreach ( $rows as $row ) {
			$parents[ $row['id'] ] = $row['parent'];
		}

		$this->assertGreaterThan( 0, $reads, 'The parent links come from the stored rows, through a checked read, not from the meta cache.' );
		$this->assertSame( 0, $parents[ $parent ], 'The top-level item has no parent link.' );
		$this->assertSame( $parent, $parents[ $child ], 'The child is linked to its parent.' );
	}

	public function test_the_menu_grant_is_refused_when_the_term_read_returns_another_term(): void {
		$first  = $this->classic_menu( 'Batch term A ' . wp_generate_password( 6, false ) );
		$second = $this->classic_menu( 'Batch term B ' . wp_generate_password( 6, false ) );
		$user   = $this->menu_agent();

		$granted = (array) $this->as_update_menu_write(
			static fn(): array => (array) apply_filters( 'map_meta_cap', array( 'edit_theme_options' ), 'assign_term', $user, array( $first ) )
		);
		$this->assertSame( array( Capabilities::MENUS, Capabilities::PUBLISH ), array_values( $granted ), 'Control: the menu the call names is granted.' );

		// The cache holds menu B under menu A's ID, as another object would.
		wp_cache_set( $first, get_term( $second ), 'terms' );
		$this->poisoned[] = array( $first, 'terms' );
		$this->assertSame( $second, (int) get_term( $first )->term_id, 'The cache must return the other term.' );

		$caps = $this->as_update_menu_write(
			static fn(): array => (array) apply_filters( 'map_meta_cap', array( 'edit_theme_options' ), 'assign_term', $user, array( $first ) )
		);
		$this->assertSame( array( 'edit_theme_options' ), array_values( (array) $caps ), 'A term read that returns another term keeps core\'s answer, so the grant is refused.' );
	}

	public function test_restored_without_slug_takes_an_unreadable_post_as_a_lost_slug(): void {
		$page   = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$method = new \ReflectionMethod( PostWriter::class, 'restored_without_slug' );

		$this->assertFalse( $method->invoke( null, $page, 'slug', '' ), 'Control: a readable page with no live children has no lost slug.' );

		$this->blank_reads_from( self::POST_ROW, FreshPost::class, 'read', 'confirmed_post' );
		$lost = $method->invoke( null, $page, 'slug', '' );
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $this->blanked, 'The fault must really have happened at the post read.' );
		$this->assertTrue( $lost, 'A post that cannot be read is not known to have no live children, so the lost slug is reported.' );
	}
}
