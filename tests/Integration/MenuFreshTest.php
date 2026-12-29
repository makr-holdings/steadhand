<?php
/**
 * Fresh reads in steadhand/update-menu: a link target, a term or a child changed behind the object cache must be seen as it is now,
 * by the ability's check and by the writer's own check, so that the call refuses and publishes nothing.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\UpdateMenu;
use Steadhand\Capabilities;
use Steadhand\Pipeline\MenuRules;
use Steadhand\Pipeline\MenuWriter;

/**
 * Each negative test primes the object cache by reading the post, term or child, changes the row behind the cache with $wpdb (no cache
 * clear, as another request would), then runs the ability as a menu agent. The positive controls use fresh, published targets, so a
 * refusal of everything cannot pass them.
 *
 * Which code each test depends on is said in its docblock. A test that is refused by an earlier check (the pipeline's own fresh read of
 * the item and post_id) does not depend on the ability's own fresh reads; its docblock says so.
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
	 * Depends on the fresh read in linked_post_publishable(), which link_is_published() calls: the cached copy says publish.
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
	 * Add: a post set to draft behind the cache is refused with the generic text, and no item is created. The pipeline makes the
	 * post_id fresh before the check, so this does not depend on the ability's own fresh reads; it guards that path.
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
	 * Hide, the child published behind the cache during the hide: the row says publish, and the hide must be refused as the visible-child
	 * rule says. A guard, not a proof of the fresh query: the rows-only rule also passes here, because the menu-rows cache is not seen
	 * stale on this path (the hide's own state read clears the terms version the rows cache is keyed on). The moved-in test is the proof.
	 */
	public function test_hide_refuses_a_parent_whose_child_was_published_behind_the_cache(): void {
		$menu   = $this->classic_menu( 'Fresh child ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->draft_custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		$this->prime_menu_rows_during_hide(
			$this->menu_term( $menu ),
			$parent,
			fn() => $this->status_behind_cache( $child, 'publish' )
		);

		$this->assert_refused( $this->call( $menu, 'hide', $parent ), 'steadhand_refused_has_children' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent must stay visible.' );
	}

	/**
	 * Hide, writer level: the child is published by a hook on the parent's status write, after the ability's check. The writer's tree
	 * check finds it, puts the parent back to publish and reports a partial failure. A regression guard: the parent's own status write
	 * changes the posts' cache version, so the writer's menu read is a fresh query and sees the child as published.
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
	 * Hide, the reverse of the case above: the child is published when the hide starts and the row then says draft. The hide must succeed.
	 * A guard: the rows-only rule also passes it, for the same reason as the test above.
	 */
	public function test_hide_succeeds_when_a_child_is_a_draft_in_the_row_but_published_in_the_cache(): void {
		$menu   = $this->classic_menu( 'Fresh reverse ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		$this->menu_agent();
		$this->prime_menu_rows_during_hide(
			$this->menu_term( $menu ),
			$parent,
			fn() => $this->status_behind_cache( $child, 'draft' )
		);

		$result = $this->call( $menu, 'hide', $parent );

		$this->assertIsArray( $result, 'A child that is a draft in the row does not block the hide.' );
		$this->assertSame( 'draft', $this->raw_row( $parent )->post_status );
	}

	/**
	 * Hide, the child moved out of the parent behind the cache: the cached parent link of the child still says the parent, but the row
	 * says the child is at the top level. The hide must succeed. Depends on the fresh parent read in MenuRules::visible_child(): the rows
	 * list the child under the parent, because the parent link is read through the cache, so without that read the hide is refused.
	 * The child's parent link is read fresh by visible_child(); the rows read it through the object cache.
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
	 * Hide, the published child is also in another menu. It is under the parent and visible in this menu, so the hide is refused as the
	 * visible-child rule says. The child has no single menu in its state (fresh_state()'s menu is 0 for an item in several menus), so
	 * this depends on the membership read from its terms (the checked read in MenuRules::visible_child()). With the old comparison of the state's menu the child
	 * is not counted, the parent is hidden, and the child would show at the top level.
	 */
	public function test_hide_refuses_a_parent_whose_published_child_is_also_in_another_menu(): void {
		$menu   = $this->classic_menu( 'Fresh multi ' . wp_generate_password( 6, false ) );
		$other  = $this->classic_menu( 'Fresh other ' . wp_generate_password( 6, false ) );
		$parent = $this->custom_item( $menu, 'Parent', 'https://example.com/parent' );
		$child  = $this->custom_item( $menu, 'Child', 'https://example.com/child', $parent );
		wp_set_object_terms( $child, array( $menu, $other ), 'nav_menu' );
		$this->menu_agent();

		$this->assert_refused( $this->call( $menu, 'hide', $parent ), 'steadhand_refused_has_children' );
		$this->assertSame( 'publish', $this->raw_row( $parent )->post_status, 'The parent must stay visible.' );
	}

	/**
	 * A hide of a parent costs the same number of queries whatever the number of its draft children. Two menus of the same shape hold
	 * a parent each; one parent has no children and the other has 20 drafts. A warm-up hide runs first, so the first call's cache fills
	 * do not count. A read made for each child would add one query per child, so the counts would differ.
	 */
	public function test_hiding_a_parent_runs_the_same_queries_whatever_the_number_of_draft_children(): void {
		global $wpdb;

		$warm_menu = $this->classic_menu( 'Fresh warm ' . wp_generate_password( 6, false ) );
		$warm      = $this->custom_item( $warm_menu, 'Warm', 'https://example.com/warm' );
		$bare_menu = $this->classic_menu( 'Fresh bare ' . wp_generate_password( 6, false ) );
		$bare      = $this->custom_item( $bare_menu, 'Bare parent', 'https://example.com/bare' );
		$full_menu = $this->classic_menu( 'Fresh full ' . wp_generate_password( 6, false ) );
		$full      = $this->custom_item( $full_menu, 'Full parent', 'https://example.com/full' );
		for ( $i = 1; $i <= 20; ++$i ) {
			$this->draft_custom_item( $full_menu, "Draft $i", "https://example.com/draft-$i", $full );
		}
		$this->menu_agent();

		$this->assertIsArray( $this->call( $warm_menu, 'hide', $warm ), 'The warm-up hide must succeed.' );

		$hide_counting = function ( int $menu, int $item ) use ( $wpdb ): int {
			$before = $wpdb->num_queries;
			$result = $this->call( $menu, 'hide', $item );
			$count  = $wpdb->num_queries - $before;
			$this->assertIsArray( $result, 'The hide must succeed: no child is visible.' );

			return $count;
		};

		$bare_count = $hide_counting( $bare_menu, $bare );
		$full_count = $hide_counting( $full_menu, $full );

		$this->assertSame( $bare_count, $full_count, "A hide with no children ran $bare_count queries and one with 20 draft children ran $full_count." );
	}

	/**
	 * Rename to an empty title, writer level: the linked post is published when the ability checks, and a hook makes it a draft during
	 * the writer's own read of the item (MenuWriter::current()). The writer repeats the link check for an empty title, so the rename is
	 * refused and the stored title stays. Without that repeat the empty title would be stored. Depends on the writer's closure in
	 * UpdateMenu::update().
	 */
	public function test_rename_to_an_empty_title_is_refused_when_the_linked_post_is_unpublished_during_the_writers_read(): void {
		$menu = $this->classic_menu( 'Fresh writer rename ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Writer rename page' ) );
		$item = $this->post_item( $menu, $post, 'Stored title' );
		$this->menu_agent();
		get_post( $post );
		$this->unpublish_in_writer_read( $item, $post );

		$this->assert_generic( $this->rename( $menu, $item, '' ) );
		$this->assertSame( 'Stored title', $this->raw_row( $item )->post_title, 'The title must not change.' );
	}

	/**
	 * Show, writer level: the linked post is published when the ability checks, and a hook makes it a draft during the writer's own read
	 * of the item. The writer repeats the link check on the fresh target, so the show is refused and the item stays hidden. Depends on the
	 * link check in the show closure of UpdateMenu::show().
	 */
	public function test_show_is_refused_when_the_linked_post_is_unpublished_during_the_writers_read(): void {
		$menu = $this->classic_menu( 'Fresh writer show ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Writer show page' ) );
		$item = $this->post_item( $menu, $post );
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );
		get_post( $post );
		$this->unpublish_in_writer_read( $item, $post );

		$this->assert_generic( $this->call( $menu, 'show', $item ) );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
	}

	/**
	 * Add, the linked post is unpublished after the ability has checked it and before the writer's check, by a hook on the menu's item
	 * query (the rows read in execute(), which runs with the query filters off, but still fires pre_get_posts). With the writer's fresh
	 * read the add is refused and no item is created. Without that read the writer checks the cached publish, inserts the item, and
	 * leaves it hidden. Depends on the refresh in the add closure of UpdateMenu::add().
	 */
	public function test_add_creates_no_item_when_the_post_is_unpublished_during_the_menus_read(): void {
		$menu = $this->classic_menu( 'Fresh rows add ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Rows add page' ) );
		$this->menu_agent();
		get_post( $post );

		$done = false;
		$this->on(
			'pre_get_posts',
			function ( \WP_Query $query ) use ( $post, &$done ): void {
				if ( ! $done && 'nav_menu_item' === $query->get( 'post_type' ) && $this->called_from_execute() ) {
					$done = true;
					$this->status_behind_cache( $post, 'draft' );
				}
			},
			10,
			1
		);
		$before = $this->item_count();

		$this->assert_generic( $this->add_post( $menu, $post ) );
		$this->assertTrue( $done, 'The hook must have run during the menu read.' );
		$this->assertSame( $before, $this->item_count(), 'A refused add must create no item.' );
	}

	/**
	 * Show, the stored taxonomy: the item stores category, and the object it links to is a tag term. The term exists, but not in the
	 * taxonomy the item stores, so the link is not published and the show is refused. Depends on get_term() being given the stored
	 * taxonomy in UpdateMenu::link_is_published(); without it the tag is found and the show succeeds.
	 */
	public function test_show_is_refused_when_the_linked_term_exists_only_in_another_taxonomy(): void {
		$menu = $this->classic_menu( 'Fresh taxonomy ' . wp_generate_password( 6, false ) );
		$tag  = wp_insert_term( 'Fresh tag ' . wp_generate_password( 6, false ), 'post_tag' );
		$this->assertIsArray( $tag, 'The tag fixture must be created.' );
		$item = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'taxonomy',
				'menu-item-object'    => 'category',
				'menu-item-object-id' => (int) $tag['term_id'],
				'menu-item-status'    => 'publish',
			)
		);
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );

		$this->assert_refused( $this->call( $menu, 'show', $item ), 'steadhand_refused_link_target' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
	}

	/**
	 * Caches the menu's rows during the call, then runs $change. The hook is on clean_object_term_cache, which first fires when the
	 * pipeline makes the parent fresh before its object check (clean_post_cache() calls clean_object_term_cache()). The rows read
	 * afterwards is not stale: every call makes the item fresh before it reads the rows, and clean_post_cache() ends by changing the
	 * posts' last_changed key, so the menu query misses the query cache and builds each post from its table row. So the rows-only rule
	 * passes the tests that use this helper. The helper is kept as a path that exercises the hide with a change made during it.
	 *
	 * @param \WP_Term $menu      The menu.
	 * @param int      $parent_id The parent item the hide is for.
	 * @param callable $change    Makes the change behind the cache.
	 */
	private function prime_menu_rows_during_hide( \WP_Term $menu, int $parent_id, callable $change ): void {
		$done = false;
		$this->on(
			'clean_object_term_cache',
			function ( mixed $object_ids ) use ( $menu, $parent_id, $change, &$done ): void {
				if ( ! $done && in_array( $parent_id, array_map( 'intval', (array) $object_ids ), true ) ) {
					$done = true;
					MenuRules::items_raw( $menu );
					$change();
				}
			},
			10,
			2
		);
	}

	/**
	 * Makes the linked post a draft behind the cache during the writer's own read of the item, once. The hook is on clean_post_cache and
	 * acts only when the cleaning comes from MenuWriter::current(), which reads the item fresh before its checks.
	 *
	 * @param int $item The menu item.
	 * @param int $post The item's linked post.
	 */
	private function unpublish_in_writer_read( int $item, int $post ): void {
		$done = false;
		$this->on(
			'clean_post_cache',
			function ( int $post_id ) use ( $item, $post, &$done ): void {
				if ( ! $done && $item === $post_id && $this->called_from_writer_current() ) {
					$done = true;
					$this->status_behind_cache( $post, 'draft' );
				}
			},
			10,
			1
		);
	}

	/**
	 * Whether the code running is inside MenuWriter::current(), per the call stack.
	 */
	private function called_from_writer_current(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
			if ( isset( $frame['class'], $frame['function'] ) && MenuWriter::class === $frame['class'] && 'current' === $frame['function'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the code running is inside UpdateMenu::execute(), per the call stack. The pipeline's guardrail reads run before execute(),
	 * so a hook limited to this stack acts on the menu read the ability's own execute makes, and on no earlier read.
	 */
	private function called_from_execute(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
			if ( isset( $frame['class'], $frame['function'] ) && UpdateMenu::class === $frame['class'] && 'execute' === $frame['function'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Suspended cache invalidation: show and add are refused with the generic text and change nothing. The pipeline's own fresh read of
	 * the item and post_id refuses both, so this does not depend on the ability's own fresh reads; it guards the path.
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
