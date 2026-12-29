<?php
/**
 * The object check runs before any post is made fresh, so a call the check refuses fires no clean_post_cache() action and bumps no last-changed value.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\PostReader;
use Steadhand\Admin\UndoEntry;
use Steadhand\Capabilities;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\Pipeline;

/**
 * Integration tests for the order of the object check and the cache refresh.
 */
final class RefreshAfterCheckTest extends PostWriteTestCase {

	use MenuFixtures;

	/** The theme location the menu fixtures expect the class to define. */
	private const LOCATION = 'steadhand_primary';

	/** A one-pixel PNG, for the upload that a refused parent stops. */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

	/** The paragraph an edit-blocks call writes. */
	private const PARAGRAPH = '<!-- wp:paragraph --><p>Agent wrote</p><!-- /wp:paragraph -->';

	/**
	 * Runs $work, and returns the post IDs that clean_post_cache() named while it ran.
	 *
	 * @param callable $work The work to run.
	 * @return int[]
	 */
	private function cleaned_during( callable $work ): array {
		$cleaned  = array();
		$listener = static function ( $post_id ) use ( &$cleaned ): void {
			$cleaned[] = (int) $post_id;
		};

		add_action( 'clean_post_cache', $listener );
		try {
			$work();
		} finally {
			remove_action( 'clean_post_cache', $listener );
		}

		return $cleaned;
	}

	/**
	 * Runs a call that must be refused, and asserts that the refusal fires no clean_post_cache() for the given posts and leaves
	 * the posts' last-changed value alone. The refusal must be a Steadhand one (steadhand_ code). The code is returned, so a test
	 * can say which refusal it expects.
	 *
	 * @param int[]    $posts    The posts the check reads.
	 * @param callable $call     The call, which returns the ability's result.
	 * @param string   $expected The refusal's code.
	 * @param bool     $bumps    Whether the last-changed value may change. A refusal after the object check has allowed the call may
	 *                           still bump it, through the refresh of an item the check allowed; then only the posts count.
	 * @return string The refusal's code.
	 */
	private function assert_refused_quietly( array $posts, callable $call, string $expected = 'steadhand_forbidden', bool $bumps = false ): string {
		$last_changed = wp_cache_get_last_changed( 'posts' );
		$result       = null;
		$cleaned      = $this->cleaned_during(
			static function () use ( $call, &$result ): void {
				$result = $call();
			}
		);

		$code = $this->refusal_code( $result );
		$this->assertSame( $expected, $code, 'The call must be refused with its own code.' );
		foreach ( $posts as $post ) {
			$this->assertNotContains( $post, $cleaned, "A refused call must not clean the cache of post $post." );
		}
		if ( ! $bumps ) {
			$this->assertSame( $last_changed, wp_cache_get_last_changed( 'posts' ), 'A refused call must not change the posts last-changed value.' );
		}

		return $code;
	}

	/**
	 * A draft the given user authored, so that the user may edit it.
	 *
	 * @param int    $author  Author ID.
	 * @param string $content Post content.
	 */
	private function own_draft( int $author, string $content = 'Own text' ): int {
		return self::factory()->post->create(
			array(
				'post_author'  => $author,
				'post_status'  => 'draft',
				'post_title'   => 'Own draft',
				'post_content' => $content,
			)
		);
	}

	/**
	 * Calls update-post on a post with new content, as the current user.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content New content.
	 * @return mixed
	 */
	private function update_content( int $post_id, string $content ): mixed {
		return $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'      => $post_id,
				'content' => $content,
			)
		);
	}

	/**
	 * An agent with every Steadhand capability, so that a refusal is the object check's and not a capability's.
	 */
	private function full_agent(): int {
		return $this->act_as_agent( array_fill_keys( Capabilities::all(), true ) );
	}

	/**
	 * The newest change-log entry of a user on a post.
	 *
	 * @param int $user    User ID.
	 * @param int $post_id Post ID.
	 */
	private function latest_entry( int $user, int $post_id ): int {
		global $wpdb;

		$table = Schema::table();

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d AND object_id = %d ORDER BY id DESC LIMIT 1", $user, $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the test's own change-log row.
	}

	/**
	 * A post of an administrator that is in the trash. No agent may reach it through an object check, so a call on it is refused by
	 * the object check itself, after the post's cache would have been refreshed before this change.
	 */
	private function trashed_admin_post(): int {
		$post = $this->admin_post(
			array(
				'post_status'  => 'publish',
				'post_content' => 'Admin text',
			)
		);
		wp_trash_post( $post );
		$this->assertSame( 'trash', get_post( $post )->post_status, 'Control: the fixture is in the trash.' );

		return $post;
	}

	public function test_update_post_refused_at_the_object_check_fires_no_clean_and_bumps_no_last_changed(): void {
		$post = $this->trashed_admin_post();
		$this->full_agent();

		$this->assert_refused_quietly(
			array( $post ),
			fn() => $this->update_content( $post, 'agent wrote' )
		);
		$this->assertSame( 'Admin text', get_post( $post )->post_content, 'The refused call writes nothing.' );
	}

	public function test_edit_blocks_refused_at_the_object_check_fires_no_clean_and_bumps_no_last_changed(): void {
		$post = $this->trashed_admin_post();
		$this->full_agent();

		$this->assert_refused_quietly(
			array( $post ),
			fn() => $this->execute_ability(
				'steadhand/edit-blocks',
				array(
					'id'         => $post,
					'operations' => array(
						array(
							'op'     => 'replace',
							'path'   => '1',
							'name'   => 'core/paragraph',
							'markup' => self::PARAGRAPH,
						),
					),
				)
			)
		);
	}

	public function test_set_post_terms_refused_at_the_object_check_fires_no_clean_and_bumps_no_last_changed(): void {
		$post = $this->trashed_admin_post();
		$tag  = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Refused tag',
			)
		);
		$this->full_agent();

		$this->assert_refused_quietly(
			array( $post ),
			fn() => $this->execute_ability(
				'steadhand/set-post-terms',
				array(
					'id'       => $post,
					'taxonomy' => 'post_tag',
					'terms'    => array( $tag ),
				)
			)
		);
	}

	public function test_set_featured_image_refused_at_the_object_check_fires_no_clean_for_the_post_or_the_image(): void {
		$post  = $this->trashed_admin_post();
		$media = wp_insert_attachment(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_title'     => 'Refused image',
				'post_mime_type' => 'image/png',
				'post_author'    => $this->admin_id(),
			),
			false
		);
		update_attached_file( $media, 'refused.png' );
		$this->full_agent();

		$this->assert_refused_quietly(
			array( $post, $media ),
			fn() => $this->execute_ability(
				'steadhand/set-featured-image',
				array(
					'id'       => $post,
					'media_id' => $media,
				)
			)
		);
	}

	public function test_upload_media_into_a_refused_parent_fires_no_clean_for_the_parent(): void {
		$post = $this->trashed_admin_post();
		$this->full_agent();

		$this->assert_refused_quietly(
			array( $post ),
			fn() => $this->execute_ability(
				'steadhand/upload-media',
				array(
					'filename'    => 'refused.png',
					'data_base64' => self::PNG,
					'parent'      => $post,
				)
			)
		);
	}

	public function test_trash_post_refused_at_the_object_check_fires_no_clean_and_bumps_no_last_changed(): void {
		$post = $this->trashed_admin_post();
		$this->full_agent();

		$this->assert_refused_quietly( array( $post ), fn() => $this->execute_ability( 'steadhand/trash-post', array( 'id' => $post ) ) );
		$this->assertSame( 'trash', get_post( $post )->post_status, 'The refused call leaves the trashed post as it was.' );
	}

	public function test_restore_post_of_another_users_trash_fires_no_clean_and_bumps_no_last_changed(): void {
		$post = $this->trashed_admin_post();
		$this->full_agent();

		$this->assert_refused_quietly( array( $post ), fn() => $this->execute_ability( 'steadhand/restore-post', array( 'id' => $post ) ) );
		$this->assertSame( 'trash', get_post( $post )->post_status, 'The refused call restores nothing.' );
	}

	public function test_a_refused_restore_of_the_callers_own_trash_fires_no_clean(): void {
		// The trash record names this agent, so the restore's own-trash check reads the trash rules (TrashRules::own_trash()) before its
		// draft check refuses: the agent lost steadhand_write_drafts after trashing its own draft, so the restore would make a draft.
		$agent = $this->full_agent();
		$post  = $this->own_draft( $agent, 'Own trash text' );
		$this->assertIsArray( $this->execute_ability( 'steadhand/trash-post', array( 'id' => $post ) ), 'Control: the agent trashes its own draft.' );
		$this->assertSame( 'trash', get_post( $post )->post_status, 'Control: the post is in the trash.' );

		// A user-level false overrides the role's grant. The current user is reloaded (through user 0), since wp_set_current_user() keeps a
		// copy of the same user as it is.
		get_userdata( $agent )->add_cap( Capabilities::WRITE_DRAFTS, false );
		wp_set_current_user( 0 );
		wp_set_current_user( $agent );
		$this->assertFalse( Capabilities::user_has( wp_get_current_user(), Capabilities::WRITE_DRAFTS ), 'Control: the agent no longer holds steadhand_write_drafts.' );

		$this->assert_refused_quietly( array( $post ), fn() => $this->execute_ability( 'steadhand/restore-post', array( 'id' => $post ) ) );
		$this->assertSame( 'trash', get_post( $post )->post_status, 'The refused restore leaves the post in the trash.' );
	}

	public function test_update_menu_show_of_a_link_to_a_post_the_agent_cannot_read_fires_no_clean_for_the_post(): void {
		// The item is hidden by Steadhand while its post is readable; then the post is trashed, so the show's link check refuses it
		// after the object check has allowed the item. That check must not clean the linked post's cache.
		$menu = $this->classic_menu( 'Show refresh ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Linked post',
			)
		);
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => get_post_type( $post ),
				'menu-item-object-id' => $post,
				'menu-item-status'    => 'publish',
			)
		);
		$this->assertIsInt( $item, 'The post link fixture must be created.' );
		$this->full_agent();
		$this->assertIsArray(
			$this->execute_ability(
				'steadhand/update-menu',
				array(
					'kind' => 'classic',
					'menu' => $menu,
					'op'   => 'hide',
					'item' => $item,
				)
			),
			'Control: the hide that precedes the show succeeds.'
		);
		wp_trash_post( $post );

		$this->assert_refused_quietly(
			array( $post ),
			fn() => $this->execute_ability(
				'steadhand/update-menu',
				array(
					'kind' => 'classic',
					'menu' => $menu,
					'op'   => 'show',
					'item' => $item,
				)
			),
			'steadhand_refused_link_target',
			true
		);
		$this->assertSame( 'draft', get_post( $item )->post_status, 'The refused show leaves the item hidden.' );
	}

	public function test_update_menu_add_of_a_trashed_post_fires_no_clean_for_the_post(): void {
		$menu = $this->classic_menu( 'Refresh menu' );
		$post = $this->trashed_admin_post();
		$this->full_agent();

		$this->assert_refused_quietly(
			array( $post ),
			fn() => $this->execute_ability(
				'steadhand/update-menu',
				array(
					'kind'    => 'classic',
					'menu'    => $menu,
					'op'      => 'add',
					'type'    => 'post',
					'post_id' => $post,
				)
			)
		);
	}

	public function test_undo_change_refused_at_the_object_check_fires_no_clean_and_bumps_no_last_changed(): void {
		$agent = $this->full_agent();
		$post  = $this->own_draft( $agent );
		$this->update_content( $post, 'Agent change' );
		$entry = $this->latest_entry( $agent, $post );
		$this->assertGreaterThan( 0, $entry, 'Control: the agent logged its change.' );

		// The post is moved to the trash after the agent's change, so the undo's object check refuses it.
		wp_set_current_user( $this->admin_id() );
		wp_trash_post( $post );
		wp_set_current_user( $agent );

		$this->assert_refused_quietly( array( $post ), fn() => $this->execute_ability( 'steadhand/undo-change', array( 'id' => $entry ) ) );
		$this->assertSame( 'trash', get_post( $post )->post_status, 'The refused undo restores nothing.' );
		$this->assertSame( 'Agent change', get_post( $post )->post_content, 'The refused undo restores nothing.' );
	}

	public function test_an_allowed_update_still_fires_clean_post_cache_for_the_post(): void {
		$agent = $this->full_agent();
		$post  = $this->own_draft( $agent );

		$last_changed = wp_cache_get_last_changed( 'posts' );
		$cleaned      = $this->cleaned_during(
			fn() => $this->assertIsArray( $this->update_content( $post, 'Allowed' ) )
		);

		$this->assertContains( $post, $cleaned, 'Control: an allowed call makes the post fresh, as before.' );
		$this->assertNotSame( $last_changed, wp_cache_get_last_changed( 'posts' ), 'Control: the refresh bumps the last-changed value.' );
		$this->assertSame( 'Allowed', get_post( $post )->post_content );
	}

	public function test_a_stale_cached_object_that_would_allow_is_refused_when_the_stored_row_refuses(): void {
		$this->full_agent();
		$post = self::factory()->post->create(
			array(
				'post_author'  => $this->admin_id(),
				'post_status'  => 'draft',
				'post_content' => 'Stored text',
			)
		);
		$this->assertSame( 'draft', get_post( $post )->post_status, 'Control: the cached object is a draft, which the agent may edit.' );

		// The stored row is now in the trash; the object cache still holds the draft.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the row changes behind the cache.

		$result = $this->update_content( $post, 'Must not be written' );

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ), 'The stored row is trashed, so the cached draft does not allow the call.' );
		$this->assertSame( 'Stored text', $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post ) ), 'Nothing is written.' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the stored row.
	}

	public function test_a_stale_cached_object_that_would_refuse_is_allowed_when_the_stored_row_allows(): void {
		$this->full_agent();
		$post = self::factory()->post->create(
			array(
				'post_author'  => $this->admin_id(),
				'post_status'  => 'trash',
				'post_content' => 'Stored text',
			)
		);
		wp_trash_post( $post );
		$this->assertSame( 'trash', get_post( $post )->post_status, 'Control: the cached object is trashed, which refuses the call.' );

		// The stored row is a draft again; the object cache still holds the trashed copy.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the row changes behind the cache.
		$this->assertSame( 'trash', get_post( $post )->post_status, 'Control: the object cache still holds the trashed copy.' );

		$result = $this->update_content( $post, 'Written from the row' );

		$this->assertIsArray( $result, 'The stored row allows the agent, so the stale cached copy does not refuse the call.' );
		$this->assertSame( 'Written from the row', get_post( $post )->post_content );
	}

	/**
	 * Runs a permission callback alone, as the MCP layer does first, and returns its answer. Nothing is executed.
	 *
	 * @param string               $name  Ability name.
	 * @param array<string, mixed> $input Input.
	 * @return mixed True, or the refusal.
	 */
	private function permission_of( string $name, array $input ): mixed {
		$registry = ( new \Steadhand\Plugin() )->registry();

		foreach ( $registry->abilities() as $ability ) {
			if ( $ability->name() === $name ) {
				return $registry->args_for( $ability )['permission_callback']( $input );
			}
		}

		$this->fail( "No ability named $name." );
	}

	/**
	 * The menu term ID core reports for an item, from its term cache (wp_get_object_terms()). Zero when none.
	 *
	 * @param int $item Item ID.
	 */
	private function core_menu_of( int $item ): int {
		$ids = wp_get_object_terms( $item, 'nav_menu', array( 'fields' => 'ids' ) );

		return is_array( $ids ) && 1 === count( $ids ) ? (int) reset( $ids ) : 0;
	}

	/**
	 * The menu term ID an item's term rows name, read straight from the database. Zero when none or more than one.
	 *
	 * @param int $item Item ID.
	 */
	private function stored_menu_of( int $item ): int {
		global $wpdb;

		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT tt.term_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = 'nav_menu'", $item ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the stored rows the test changed behind the cache.

		return 1 === count( $ids ) ? (int) $ids[0] : 0;
	}

	/**
	 * Moves an item's term row from one menu to another, with no cache clean: the core cache keeps the old menu.
	 *
	 * @param int $item Item ID.
	 * @param int $from Menu term ID the row names now.
	 * @param int $to   Menu term ID the row should name.
	 */
	private function move_membership( int $item, int $from, int $to ): void {
		global $wpdb;

		$from_tt = (int) get_term( $from, 'nav_menu' )->term_taxonomy_id;
		$to_tt   = (int) get_term( $to, 'nav_menu' )->term_taxonomy_id;
		$moved   = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the row changes behind the cache.
			$wpdb->term_relationships,
			array( 'term_taxonomy_id' => $to_tt ),
			array(
				'object_id'        => $item,
				'term_taxonomy_id' => $from_tt,
			)
		);
		$this->assertSame( 1, $moved, 'The membership row must move.' );
	}

	/**
	 * The input of a hide of an item in a classic menu.
	 *
	 * @param int $menu Menu term ID.
	 * @param int $item Item ID.
	 * @return array<string, mixed>
	 */
	private function hide_input( int $menu, int $item ): array {
		return array(
			'kind' => 'classic',
			'menu' => $menu,
			'op'   => 'hide',
			'item' => $item,
		);
	}

	/**
	 * The result of the newest change-log entry of a user, read from the table.
	 *
	 * @param int $user User ID.
	 */
	private function newest_log_result( int $user ): string {
		global $wpdb;

		$table = Schema::table();

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT result FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT 1", $user ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the test's own change-log row.
	}

	/**
	 * A navigation block holding links to a post, in the shape the editor saves. A link renders only inside a navigation block, and
	 * only with a label: core prints the label attribute, not the post's title, and a link to a post renders only when the post is
	 * published.
	 *
	 * @param int $post  Post ID.
	 * @param int $links How many links to the post the navigation block holds.
	 */
	private function navigation_link_to( int $post, int $links = 1 ): string {
		$link = '<!-- wp:navigation-link {"label":"Linked","type":"post","kind":"post-type","id":' . $post . ',"url":"https://example.com/linked/"} /-->';

		return '<!-- wp:navigation -->' . str_repeat( $link, $links ) . '<!-- /wp:navigation -->';
	}

	public function test_a_menu_the_cache_names_but_the_stored_row_does_not_is_refused_at_the_permission_callback(): void {
		$from = $this->classic_menu( 'Stale membership from' );
		$to   = $this->classic_menu( 'Stale membership to' );
		$item = $this->custom_item( $to, 'Moved item', 'https://example.com/moved' );
		$this->assertSame( $to, $this->core_menu_of( $item ), 'Control: core reads the item in the second menu, and caches that.' );

		$this->move_membership( $item, $to, $from );
		$this->assertSame( $to, $this->core_menu_of( $item ), 'Control: core still reads the cached menu after the row moved.' );
		$this->assertSame( $from, $this->stored_menu_of( $item ), 'Control: the stored row names the first menu.' );

		$agent = $this->full_agent();

		$last    = wp_cache_get_last_changed( 'posts' );
		$cleaned = $this->cleaned_during(
			function () use ( &$result, $to, $item ): void {
				$result = $this->permission_of( 'steadhand/update-menu', $this->hide_input( $to, $item ) );
			}
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ), 'The stored row says the item is in another menu, so the cached menu does not allow the hide.' );
		$this->assertNotContains( $item, $cleaned, 'A refused call must not clean the item.' );
		$this->assertSame( $last, wp_cache_get_last_changed( 'posts' ), 'A refused call must not change the posts last-changed value.' );
		$this->assertSame( 'blocked', $this->newest_log_result( $agent ), 'The refusal is logged as blocked.' );
		$this->assertSame( 'publish', get_post( $item )->post_status, 'The refused hide leaves the item visible.' );
	}

	public function test_a_menu_the_cache_does_not_name_but_the_stored_row_does_is_allowed_at_the_permission_callback(): void {
		$from = $this->classic_menu( 'Fresh membership from' );
		$to   = $this->classic_menu( 'Fresh membership to' );
		$item = $this->custom_item( $to, 'Stored item', 'https://example.com/stored' );
		$this->assertSame( $to, $this->core_menu_of( $item ), 'Control: core caches the second menu.' );

		$this->move_membership( $item, $to, $from );
		$this->assertSame( $to, $this->core_menu_of( $item ), 'Control: the cached answer is the second menu.' );

		$this->full_agent();
		$this->assertTrue(
			$this->permission_of( 'steadhand/update-menu', $this->hide_input( $from, $item ) ),
			'The stored row names the menu the agent names, so the call is allowed, whatever the cache says.'
		);
		$result = $this->execute_ability( 'steadhand/update-menu', $this->hide_input( $from, $item ) );
		$this->assertIsArray( $result, 'The allowed hide succeeds.' );
		$this->assertSame( 'draft', get_post( $item )->post_status, 'The hide took effect.' );
	}

	public function test_an_allowed_permission_check_makes_the_post_fresh_without_execute(): void {
		$agent = $this->full_agent();
		$post  = $this->own_draft( $agent, 'Before' );

		$last_changed = wp_cache_get_last_changed( 'posts' );
		$cleaned      = $this->cleaned_during(
			fn() => $this->assertTrue(
				$this->permission_of(
					'steadhand/update-post',
					array(
						'id'      => $post,
						'content' => 'Allowed',
					)
				)
			)
		);

		$this->assertContains( $post, $cleaned, 'The allowed check makes the post fresh (refresh() after the object check), before any execute runs.' );
		$this->assertNotSame( $last_changed, wp_cache_get_last_changed( 'posts' ), 'The allowed check bumps the posts last-changed value.' );
		$this->assertSame( 'Before', get_post( $post )->post_content, 'The permission check writes nothing.' );
	}

	public function test_a_navigation_link_to_an_unreadable_post_repeated_fifty_times_cleans_nothing(): void {
		$agent = $this->full_agent();
		$post  = $this->trashed_admin_post();
		$draft = $this->own_draft( $agent, $this->navigation_link_to( $post, 50 ) );

		$last_changed = wp_cache_get_last_changed( 'posts' );
		$cleaned      = $this->cleaned_during(
			fn() => $this->assertIsArray( $this->execute_ability( 'steadhand/get-rendered', array( 'id' => $draft ) ), 'Control: the agent reads its own draft.' )
		);

		$this->assertNotContains( $post, $cleaned, 'A post the agent cannot read is not cleaned, however many links name it.' );
		$this->assertSame( array(), array_values( array_filter( $cleaned, static fn( int $id ): bool => $id === $post ) ), 'clean_post_cache() runs zero times for the unreadable post.' );
		$this->assertSame( $last_changed, wp_cache_get_last_changed( 'posts' ), 'The render leaves the posts last-changed value alone.' );
	}

	public function test_a_readable_linked_post_is_rendered_from_its_stored_row_when_the_cache_is_stale(): void {
		$agent  = $this->full_agent();
		$linked = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Stored title',
			)
		);
		$draft  = $this->own_draft( $agent, $this->navigation_link_to( $linked ) );

		// The cache holds a draft copy of a post that is published in the stored row. Core's status check reads the cache, so
		// the link is printed only when the cached copy is dropped and the stored row is read again.
		$stale              = clone get_post( $linked );
		$stale->post_status = 'draft';
		wp_cache_set( $linked, $stale, 'posts' );
		$this->assertSame( 'draft', get_post( $linked )->post_status, 'Control: the cache holds the draft copy.' );

		$html = $this->execute_ability( 'steadhand/get-rendered', array( 'id' => $draft ) )['html'] ?? '';

		$this->assertStringContainsString( 'Linked', $html, 'The readable, published post is linked, as its stored row says.' );
	}

	/**
	 * Every ability that names a post in its input and writes, for the suspension test.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function post_naming_writes(): array {
		return array(
			'update-post'        => array( 'steadhand/update-post' ),
			'edit-blocks'        => array( 'steadhand/edit-blocks' ),
			'set-post-terms'     => array( 'steadhand/set-post-terms' ),
			'set-featured-image' => array( 'steadhand/set-featured-image' ),
			'upload-media'       => array( 'steadhand/upload-media' ),
			'trash-post'         => array( 'steadhand/trash-post' ),
			'restore-post'       => array( 'steadhand/restore-post' ),
			'update-menu'        => array( 'steadhand/update-menu' ),
			'undo-change'        => array( 'steadhand/undo-change' ),
		);
	}

	/**
	 * Builds a valid call of one post-naming write for the agent, before the cache is suspended.
	 *
	 * @param string $ability Ability name.
	 * @return array{0: int[], 1: callable} The posts the call names, and the call.
	 */
	private function suspension_case( string $ability ): array {
		$agent = $this->full_agent();
		$post  = $this->own_draft( $agent, self::PARAGRAPH );

		switch ( $ability ) {
			case 'steadhand/update-post':
				return array(
					array( $post ),
					fn() => $this->execute_ability(
						$ability,
						array(
							'id'      => $post,
							'content' => 'Must not be written',
						)
					),
				);

			case 'steadhand/edit-blocks':
				return array(
					array( $post ),
					fn() => $this->execute_ability(
						$ability,
						array(
							'id'         => $post,
							'operations' => array(
								array(
									'op'     => 'replace',
									'path'   => '1',
									'name'   => 'core/paragraph',
									'markup' => self::PARAGRAPH,
								),
							),
						)
					),
				);

			case 'steadhand/set-post-terms':
				$tag = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );

				return array(
					array( $post ),
					fn() => $this->execute_ability(
						$ability,
						array(
							'id'       => $post,
							'taxonomy' => 'post_tag',
							'terms'    => array( $tag ),
						)
					),
				);

			case 'steadhand/set-featured-image':
				$media = $this->unattached_image();

				return array(
					array( $post, $media ),
					fn() => $this->execute_ability(
						$ability,
						array(
							'id'       => $post,
							'media_id' => $media,
						)
					),
				);

			case 'steadhand/upload-media':
				return array(
					array( $post ),
					fn() => $this->execute_ability(
						$ability,
						array(
							'filename'    => 'suspended.png',
							'data_base64' => self::PNG,
							'parent'      => $post,
						)
					),
				);

			case 'steadhand/trash-post':
				return array( array( $post ), fn() => $this->execute_ability( $ability, array( 'id' => $post ) ) );

			case 'steadhand/restore-post':
				// The agent trashes its own draft, so the restore is one the agent may make: only the suspension refuses it.
				$trashed = $this->own_draft( $agent, 'Own trash text' );
				$this->assertIsArray( $this->execute_ability( 'steadhand/trash-post', array( 'id' => $trashed ) ), 'Control: the agent trashes its own draft.' );
				$this->assertSame( 'trash', get_post( $trashed )->post_status, 'Control: the draft is in the trash.' );

				return array( array( $trashed ), fn() => $this->execute_ability( $ability, array( 'id' => $trashed ) ) );

			case 'steadhand/update-menu':
				$menu = $this->classic_menu( 'Suspended menu' );
				$item = $this->custom_item( $menu, 'Suspended item', 'https://example.com/suspended' );

				return array( array( $item ), fn() => $this->execute_ability( $ability, $this->hide_input( $menu, $item ) ) );

			case 'steadhand/undo-change':
				$this->update_content( $post, 'Agent change' );
				$entry = $this->latest_entry( $agent, $post );

				return array( array( $post ), fn() => $this->execute_ability( $ability, array( 'id' => $entry ) ) );
		}

		$this->fail( "No suspension case for $ability." );
	}

	/**
	 * An image of an administrator with no parent, for a featured-image call.
	 */
	private function unattached_image(): int {
		$media = wp_insert_attachment(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_title'     => 'Unattached image',
				'post_mime_type' => 'image/png',
				'post_author'    => $this->admin_id(),
			),
			false
		);
		update_attached_file( $media, 'unattached.png' );

		return $media;
	}

	/**
	 * A post-naming write refused while cache invalidation is suspended keeps the object refusal's code and text, fires no clean
	 * for the posts it names, and writes nothing.
	 *
	 * @dataProvider post_naming_writes
	 *
	 * @param string $ability Ability name.
	 */
	public function test_refusal_while_cache_invalidation_is_suspended_keeps_its_code_and_text( string $ability ): void {
		[ $posts, $call ] = $this->suspension_case( $ability );
		$before           = $this->stored_state( $posts );

		$result = null;
		wp_suspend_cache_invalidation( true );
		try {
			$cleaned = $this->cleaned_during(
				static function () use ( $call, &$result ): void {
					$result = $call();
				}
			);
		} finally {
			wp_suspend_cache_invalidation( false );
		}

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ), "$ability: the suspended call is refused with the object refusal's code." );
		$this->assertSame( PostReader::not_found()->get_error_message(), $result->get_error_message(), "$ability: the suspended refusal has the generic object refusal's text." );
		foreach ( $posts as $post ) {
			$this->assertNotContains( $post, $cleaned, "$ability: a suspended refusal fires no clean_post_cache() for post $post." );
		}
		$this->assertSame( $before, $this->stored_state( $posts ), "$ability: nothing is written while cache invalidation is suspended." );
	}

	/**
	 * The stored state a write would change, read from the tables: the named posts' rows, their meta and term rows, and the row
	 * counts of the posts, meta and term tables. Read from the database, never through the object cache.
	 *
	 * @param int[] $posts Post IDs the call names.
	 * @return array<string, mixed>
	 */
	private function stored_state( array $posts ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The test reads the stored rows directly, and the IDs are cast to integers.
		$ids = implode( ',', array_map( 'intval', $posts ) );

		$state = array(
			'posts'  => $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE ID IN ($ids) ORDER BY ID", ARRAY_A ),
			'meta'   => $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ($ids) ORDER BY meta_id", ARRAY_A ),
			'terms'  => $wpdb->get_results( "SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN ($ids) ORDER BY object_id, term_taxonomy_id", ARRAY_A ),
			'counts' => array(
				$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ),
				$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" ),
				$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_relationships}" ),
			),
		);
		// phpcs:enable

		return $state;
	}

	public function test_undo_of_a_terms_change_refused_at_the_object_check_fires_no_clean(): void {
		$agent = $this->full_agent();
		$post  = $this->own_draft( $agent );

		$tag = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Undone tag',
			)
		);
		$this->assertIsArray(
			$this->execute_ability(
				'steadhand/set-post-terms',
				array(
					'id'       => $post,
					'taxonomy' => 'post_tag',
					'terms'    => array( $tag ),
				)
			),
			'Control: the agent assigns the tag.'
		);
		$entry = $this->latest_entry( $agent, $post );
		$this->assertGreaterThan( 0, $entry, 'Control: the terms change is logged.' );

		wp_set_current_user( $this->admin_id() );
		wp_trash_post( $post );
		wp_set_current_user( $agent );

		$this->assert_refused_quietly( array( $post ), fn() => $this->execute_ability( 'steadhand/undo-change', array( 'id' => $entry ) ) );
		$this->assertTrue( has_term( $tag, 'post_tag', $post ), 'The refused undo leaves the tag assigned.' );
	}

	public function test_undo_of_a_featured_image_change_refused_at_the_object_check_fires_no_clean_for_the_post_or_either_image(): void {
		$agent  = $this->full_agent();
		$post   = $this->own_draft( $agent );
		$before = $this->unattached_image();
		$after  = $this->unattached_image();
		set_post_thumbnail( $post, $before );
		$this->assertIsArray(
			$this->execute_ability(
				'steadhand/set-featured-image',
				array(
					'id'       => $post,
					'media_id' => $after,
				)
			),
			'Control: the agent sets the image.'
		);
		$entry = $this->latest_entry( $agent, $post );
		$this->assertGreaterThan( 0, $entry, 'Control: the image change is logged.' );

		wp_set_current_user( $this->admin_id() );
		wp_trash_post( $post );
		wp_set_current_user( $agent );

		$this->assert_refused_quietly( array( $post, $before, $after ), fn() => $this->execute_ability( 'steadhand/undo-change', array( 'id' => $entry ) ) );
		$this->assertSame( (string) $after, get_post_meta( $post, '_thumbnail_id', true ), 'The refused undo leaves the new image in place.' );
	}

	public function test_the_administrators_undo_of_a_post_the_agent_changed_then_trashed_fires_no_clean(): void {
		$agent = $this->full_agent();
		$post  = $this->own_draft( $agent, 'Before admin undo' );
		$this->update_content( $post, 'Agent change' );
		$entry = $this->latest_entry( $agent, $post );
		$this->assertGreaterThan( 0, $entry, 'Control: the agent logged its change.' );

		wp_set_current_user( $this->admin_id() );
		wp_trash_post( $post );

		$last_changed = wp_cache_get_last_changed( 'posts' );
		$result       = null;
		$cleaned      = $this->cleaned_during(
			function () use ( &$result, $entry ): void {
				$result = ( new Pipeline( new DbLogger() ) )->run_admin( new UndoEntry( new DbLogger() ), array( 'id' => $entry ) );
			}
		);

		$this->assertWPError( $result, 'The administrator\'s undo of a trashed post is refused.' );
		$this->assertStringStartsWith( 'steadhand_', $result->get_error_code() );
		$this->assertNotContains( $post, $cleaned, 'A refused administrator undo must not clean the post.' );
		$this->assertSame( $last_changed, wp_cache_get_last_changed( 'posts' ), 'A refused administrator undo must not change the posts last-changed value.' );
		$this->assertSame( 'Agent change', get_post( $post )->post_content, 'The refused undo restores nothing.' );
	}
}
