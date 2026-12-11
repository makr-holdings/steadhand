<?php
/**
 * Fresh reads in steadhand/update-menu: a link target, a term or a child changed behind the object cache must be seen as it is now,
 * by the ability's check and by the writer's own check, so that the call refuses and publishes nothing.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\MenuRules;

/**
 * Each negative test primes the object cache by reading the post, term or child, changes the row behind the cache with $wpdb (no cache
 * clear, as another request would), then runs the ability as a menu agent. The positive controls use fresh, published targets, so a
 * refusal of everything cannot pass them.
 *
 * Which fix each test depends on is said in its docblock. A test that is refused by an earlier check (the pipeline's own fresh read of
 * the item and post_id, which is on main already) passes without the changes of this file; its docblock says so.
 */
final class MenuFreshTest extends MenuWriteTestCase {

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
	 * A call of the ability for a hide or a show.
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
	 * A call of the ability that adds a published post as a post link.
	 *
	 * @param int $menu The menu.
	 * @param int $post The post.
	 */
	private function add_post( int $menu, int $post ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'kind'    => 'classic',
				'menu'    => $menu,
				'op'      => 'add',
				'type'    => 'post',
				'post_id' => $post,
			)
		);
	}

	/**
	 * A published post link to a post, with the stored title given.
	 *
	 * @param int    $menu  The menu.
	 * @param int    $post  The linked post.
	 * @param string $title The stored title.
	 */
	private function post_item( int $menu, int $post, string $title = '' ): int {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'post',
				'menu-item-object-id' => $post,
				'menu-item-title'     => $title,
				'menu-item-status'    => 'publish',
			)
		);
		$this->assertIsInt( $item, 'The post item fixture must be created.' );

		return $item;
	}

	/**
	 * Changes a post's status in the table only. The object cache keeps the value it had.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  The new status.
	 */
	private function status_behind_cache( int $post_id, string $status ): void {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
			$wpdb->posts,
			array( 'post_status' => $status ),
			array( 'ID' => $post_id )
		);
	}

	/**
	 * Deletes a term's rows from the table only. The object cache keeps the term it had.
	 *
	 * @param int $term_id Term ID.
	 */
	private function term_deleted_behind_cache( int $term_id ): void {
		global $wpdb;

		$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => $term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
		$wpdb->delete( $wpdb->terms, array( 'term_id' => $term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
	}

	/**
	 * The number of menu items of any status, read from the posts.
	 */
	private function item_count(): int {
		return count(
			get_posts(
				array(
					'post_type'        => 'nav_menu_item',
					'post_status'      => 'any',
					'numberposts'      => -1,
					'fields'           => 'ids',
					'suppress_filters' => true,
				)
			)
		);
	}

	/**
	 * Runs a call with the object cache invalidation suspended, and switches it back on afterwards.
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
	 * Show: a post link hidden by Steadhand, whose post is made a draft behind the cache, is refused, and the item stays hidden.
	 * Depends on the fresh read in link_is_published(): the cached copy says publish.
	 */
	public function test_show_refuses_a_linked_post_set_to_draft_behind_the_cache(): void {
		$menu = $this->classic_menu( 'Fresh draft ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Fresh draft page' ) );
		$item = $this->post_item( $menu, $post );
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );

		get_post( $post );
		$this->status_behind_cache( $post, 'draft' );

		$this->assert_refused( $this->call( $menu, 'show', $item ), 'steadhand_refused_link_target' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
	}

	/**
	 * Show: a post link whose post is trashed behind the cache is refused. Depends on the same fresh read as the draft case.
	 */
	public function test_show_refuses_a_linked_post_trashed_behind_the_cache(): void {
		$menu = $this->classic_menu( 'Fresh trash ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Fresh trash page' ) );
		$item = $this->post_item( $menu, $post );
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );

		get_post( $post );
		$this->status_behind_cache( $post, 'trash' );

		$this->assert_refused( $this->call( $menu, 'show', $item ), 'steadhand_refused_link_target' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
	}

	/**
	 * Show: a taxonomy link whose term is deleted behind the cache is refused. Depends on the term cache being dropped in
	 * link_is_published(): without that, get_term() returns the cached term.
	 */
	public function test_show_refuses_a_linked_term_deleted_behind_the_cache(): void {
		$menu = $this->classic_menu( 'Fresh term ' . wp_generate_password( 6, false ) );
		$term = wp_insert_term( 'Fresh category ' . wp_generate_password( 6, false ), 'category' );
		$this->assertIsArray( $term, 'The term fixture must be created.' );
		$term_id = (int) $term['term_id'];
		$item    = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'taxonomy',
				'menu-item-object'    => 'category',
				'menu-item-object-id' => $term_id,
				'menu-item-status'    => 'publish',
			)
		);
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );

		get_term( $term_id );
		$this->term_deleted_behind_cache( $term_id );

		$this->assert_refused( $this->call( $menu, 'show', $item ), 'steadhand_refused_link_target' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
	}

	/**
	 * Positive control for show: a fresh, published post link that Steadhand hid is shown.
	 */
	public function test_show_publishes_a_post_link_whose_post_is_published(): void {
		$menu = $this->classic_menu( 'Fresh control ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Control page' ) );
		$item = $this->post_item( $menu, $post );
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );

		$this->assertIsArray( $this->call( $menu, 'show', $item ) );
		$this->assertSame( 'publish', $this->raw_row( $item )->post_status );
	}

	/**
	 * Positive control for add: a fresh, published post is added as a published post link.
	 */
	public function test_add_publishes_a_post_link_whose_post_is_published(): void {
		$menu = $this->classic_menu( 'Fresh add control ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Add control page' ) );
		$this->menu_agent();

		$output = $this->add_post( $menu, $post );

		$this->assertIsArray( $output, 'A published post must be added.' );
		$this->assertSame( $post, $output['item']['object_id'] );
		$this->assertFalse( $output['item']['hidden'], 'The new item must be published.' );
	}

	/**
	 * Add: a post set to draft behind the cache is refused with the generic text, and no item is created. The pipeline already makes the
	 * post_id fresh before the check on main, so this passes without this change too; it guards that path.
	 */
	public function test_add_refuses_a_post_set_to_draft_behind_the_cache(): void {
		$menu = $this->classic_menu( 'Fresh add ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Add draft page' ) );
		$this->menu_agent();
		get_post( $post );
		$this->status_behind_cache( $post, 'draft' );
		$before = $this->item_count();

		$this->assert_generic( $this->add_post( $menu, $post ) );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
	}

	/**
	 * Add, writer level: the post is made a draft after the ability's check and before the publish, by a hook on the row insert. The
	 * writer's publish check reads the post fresh and leaves the new item as the hidden draft it is. It must not be published. Depends on
	 * the check in MenuWriter::finish_add(): without it the item is published.
	 */
	public function test_add_leaves_the_item_hidden_when_its_post_is_unpublished_after_the_ability_check(): void {
		$menu = $this->classic_menu( 'Fresh writer ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Writer page' ) );
		$this->menu_agent();
		get_post( $post );

		$this->on(
			'wp_add_nav_menu_item',
			function () use ( $post ): void {
				$this->status_behind_cache( $post, 'draft' );
			},
			10,
			2
		);

		$result = $this->add_post( $menu, $post );

		$this->assertWPError( $result, 'The add must not report success.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertStringContainsString( 'left hidden', $result->get_error_message() );
		$item = (int) ( $result->get_error_data()['item'] ?? 0 );
		$this->assertGreaterThan( 0, $item, 'The error must name the item that was created.' );
		$this->assertNotSame( 'publish', $this->raw_row( $item )->post_status, 'The new item must not be published.' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status );
	}

	/**
	 * Rename to an empty title: the linked post is a draft behind the cache, so the empty title (which means the post's own title) is
	 * refused and the stored title is kept. Depends on the fresh read in linked_post_publishable(): the cached copy says publish.
	 */
	public function test_rename_to_an_empty_title_is_refused_when_the_linked_post_is_a_draft_behind_the_cache(): void {
		$menu = $this->classic_menu( 'Fresh rename ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Rename page' ) );
		$item = $this->post_item( $menu, $post, 'Stored title' );
		$this->menu_agent();
		get_post( $post );
		$this->status_behind_cache( $post, 'draft' );

		$this->assert_refused( $this->rename( $menu, $item, '' ), 'steadhand_refused_link_target' );
		$this->assertSame( 'Stored title', $this->raw_row( $item )->post_title, 'The title must not change.' );
	}

	/**
	 * Hide, the child published behind the cache before the call: the cached copy of the child says draft, the row says publish, and the
	 * hide is refused as the visible-child rule says. A regression guard, not a proof of a change: the child's status is taken from the
	 * row (WP_Query builds each post from its table row, not from the cache), so the refusal holds on main too.
	 */
	public function test_hide_refuses_a_parent_whose_child_was_published_behind_the_cache(): void {
		$menu   = $this->classic_menu( 'Fresh child ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->draft_custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		get_post( $child );
		$this->status_behind_cache( $child, 'publish' );

		$this->assert_refused( $this->call( $menu, 'hide', $parent ), 'steadhand_refused_has_children' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent must stay visible.' );
	}

	/**
	 * Hide, writer level: the child is published by a hook on the parent's status write, after the ability's check. The writer's tree
	 * check finds it, puts the parent back to publish and reports a partial failure. A regression guard: the child's status is read from
	 * the row, so this holds on main too. The fresh parent read in MenuRules::visible_child() is what the moved-child test below proves.
	 */
	public function test_hide_is_put_back_when_a_child_is_published_between_the_check_and_the_write(): void {
		$menu   = $this->classic_menu( 'Fresh tree ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->draft_custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		get_post( $child );

		$this->on(
			'transition_post_status',
			function ( mixed $new_status, mixed $old_status, mixed $post ) use ( $parent, $child ): void {
				unset( $old_status );
				if ( 'draft' === $new_status && $post instanceof \WP_Post && $parent === (int) $post->ID ) {
					$this->status_behind_cache( $child, 'publish' );
				}
			},
			10,
			3
		);

		$result = $this->call( $menu, 'hide', $parent );

		$this->assertWPError( $result, 'The hide must not report success.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent must be put back to visible.' );
	}

	/**
	 * Hide, the reverse of the case above: the cached copy of the child says publish, and the row says draft. The hide must succeed. A
	 * regression guard: the status comes from the row, so this passes on main too.
	 */
	public function test_hide_succeeds_when_a_child_is_a_draft_in_the_row_but_published_in_the_cache(): void {
		$menu   = $this->classic_menu( 'Fresh reverse ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		get_post( $child );
		$this->status_behind_cache( $child, 'draft' );

		$result = $this->call( $menu, 'hide', $parent );

		$this->assertIsArray( $result, 'A child that is a draft in the row does not block the hide.' );
		$this->assertSame( 'draft', $this->raw_row( $parent )->post_status );
	}

	/**
	 * Hide, the child moved out of the parent behind the cache: the cached parent link of the child still says the parent, but the row
	 * says the child is at the top level. The hide must succeed. Depends on the fresh parent read in MenuRules::visible_child(): the rows
	 * list the child under the parent, because the parent link is read through the cache, so without that read the hide is refused.
	 * This is the one stale read in the child check that the fresh state fixes: the child's status and title were never stale in the rows.
	 */
	public function test_hide_succeeds_when_a_child_was_moved_out_of_the_parent_behind_the_cache(): void {
		global $wpdb;

		$menu   = $this->classic_menu( 'Fresh moved ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		get_post_meta( $child, MenuRules::PARENT_META, true );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
			$wpdb->postmeta,
			array( 'meta_value' => '0' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A value of 0, not a meta query.
			array(
				'post_id'  => $child,
				'meta_key' => MenuRules::PARENT_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The stored key, changed on purpose.
			)
		);

		$result = $this->call( $menu, 'hide', $parent );

		$this->assertIsArray( $result, 'A child that is no longer under the parent does not block the hide.' );
		$this->assertSame( 'draft', $this->raw_row( $parent )->post_status );
	}

	/**
	 * Hide, the child moved in under the parent behind the cache: the child is published and was at the top level, its cached parent link
	 * still says top level, and the row says it is now under the parent. The hide must be refused as the visible-child rule refuses, and
	 * the parent must stay published. The rows do not list the child under the parent (their parent link is cached), so this depends on
	 * the fresh query in MenuRules::fresh_child_ids(), which the hide check and the writer's tree check both use.
	 */
	public function test_hide_refuses_a_parent_whose_published_child_was_moved_under_it_behind_the_cache(): void {
		global $wpdb;

		$menu   = $this->classic_menu( 'Fresh moved in ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child' );
		$this->menu_agent();
		get_post_meta( $child, MenuRules::PARENT_META, true ); // Primes the cached parent link: top level.

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
			$wpdb->postmeta,
			array( 'meta_value' => (string) $parent ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The stored parent link, changed on purpose.
			array(
				'post_id'  => $child,
				'meta_key' => MenuRules::PARENT_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The stored key, changed on purpose.
			)
		);

		$this->assert_refused( $this->call( $menu, 'hide', $parent ), 'steadhand_refused_has_children' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent must stay visible.' );
	}

	/**
	 * Suspended cache invalidation: show and add are refused with the generic text and change nothing. The pipeline's own fresh read of
	 * the item and post_id refuses both on main, so this passes without this change too; it guards the path.
	 */
	public function test_with_the_object_cache_suspended_show_and_add_refuse_and_change_nothing(): void {
		$menu = $this->classic_menu( 'Fresh suspended ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Suspended page' ) );
		$item = $this->post_item( $menu, $post );
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );
		$other  = $this->admin_post( array( 'post_title' => 'Suspended other page' ) );
		$before = $this->item_count();

		$this->assert_generic( $this->suspended( fn(): mixed => $this->call( $menu, 'show', $item ) ) );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );

		$this->assert_generic( $this->suspended( fn(): mixed => $this->add_post( $menu, $other ) ) );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
		$this->assertFalse( (bool) ( $GLOBALS['_wp_suspend_cache_invalidation'] ?? false ), 'The suspension must be switched off again.' );
	}
}
