<?php
/**
 * The object check runs before any post is made fresh, so a call the check refuses fires no clean_post_cache() action and bumps no last-changed value.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Log\Schema;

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

	public function test_refusal_while_cache_invalidation_is_suspended_keeps_its_code_and_text(): void {
		$agent = $this->full_agent();
		$post  = $this->own_draft( $agent, 'Suspended text' );

		// The same refusal text an ordinary object refusal gives: a post that does not exist.
		$missing = $this->own_draft( $agent );
		wp_delete_post( $missing, true );
		$generic = $this->update_content( $missing, 'x' );
		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $generic ) );

		$result = null;
		wp_suspend_cache_invalidation( true );
		try {
			$cleaned = $this->cleaned_during(
				function () use ( &$result, $post ): void {
					$result = $this->update_content( $post, 'Must not be written' );
				}
			);
		} finally {
			wp_suspend_cache_invalidation( false );
		}

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $generic->get_error_message(), $result->get_error_message(), 'The suspended refusal has the same text as the object refusal.' );
		$this->assertNotContains( $post, $cleaned, 'A suspended refusal fires no clean_post_cache().' );
		$this->assertSame( 'Suspended text', get_post( $post )->post_content, 'Nothing is written while the cache invalidation is suspended.' );
	}
}
