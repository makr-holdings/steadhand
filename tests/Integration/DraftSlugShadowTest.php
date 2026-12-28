<?php
/**
 * A draft, pending or auto-draft post must not take a slug that a published post uses (SPEC section 5).
 *
 * WordPress makes a slug unique only for a live status, so a draft keeps any slug it is given. A draft-only agent could then
 * shadow a live URL. PostWriter holds a slug the save sets on such a post to the one WordPress gives a published post, and
 * restore-post does the same when WordPress brings a trashed draft back under a slug another post now uses.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\PostWriter;

/**
 * Covers create-post, update-post and restore-post with a taken slug, the cases the rule must not touch, and the rule's limits.
 */
final class DraftSlugShadowTest extends TrashTestCase {

	private const CREATE_TOOL = 'steadhand-create-post';
	private const UPDATE_TOOL = 'steadhand-update-post';

	/** The start of the warning WordPress's slug rule gives (PostFields::slug_warning()). */
	private const SLUG_WARNING = 'The slug was saved as';

	protected function setUp(): void {
		parent::setUp();

		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Sets the permalink structure and rewrite rules, as the other permalink tests do.
	 *
	 * @param string $structure The structure.
	 */
	private function set_structure( string $structure ): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( $structure );
		$wp_rewrite->flush_rules();
	}

	protected function tearDown(): void {
		$this->set_structure( '' );
		foreach ( array( 'sh_flat_public', 'sh_flat_private' ) as $type ) {
			if ( post_type_exists( $type ) ) {
				unregister_post_type( $type );
			}
		}

		parent::tearDown();
	}

	/**
	 * A published post owned by the fixture administrator, with the given slug.
	 *
	 * @param string               $slug   The slug.
	 * @param array<string, mixed> $fields Other fields.
	 */
	private function published( string $slug, array $fields = array() ): int {
		return $this->admin_post(
			array_merge(
				array(
					'post_name'   => $slug,
					'post_status' => 'publish',
				),
				$fields
			)
		);
	}

	/**
	 * Asserts that a visitor who asks for $path is served the post $expected: not a 404, and that post is the queried object.
	 *
	 * @param int    $expected The published post's ID.
	 * @param string $path     The path, with a leading and trailing slash.
	 */
	private function assert_serves( int $expected, string $path ): void {
		wp_set_current_user( 0 );
		$this->go_to( home_url( $path ) );

		$this->assertFalse( is_404(), "A visitor asking for $path must not get a 404." );
		$this->assertSame( $expected, get_queried_object_id(), "A visitor asking for $path must get the published post." );
	}

	/**
	 * The slug warnings in a call's warnings. An update that sets a slug also carries the metadata warning, so tests count only these.
	 *
	 * @param string[] $warnings The warnings.
	 * @return string[]
	 */
	private function slug_warnings( array $warnings ): array {
		return array_values(
			array_filter(
				$warnings,
				static fn( string $warning ): bool => str_contains( $warning, self::SLUG_WARNING ) || str_contains( $warning, 'was not kept' )
			)
		);
	}

	/**
	 * The number of callbacks on a filter hook, at every priority.
	 *
	 * @param string $hook The hook name.
	 */
	private function callbacks_on( string $hook ): int {
		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ] ) ) {
			return 0;
		}

		$total = 0;
		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			$total += count( $callbacks );
		}

		return $total;
	}

	/**
	 * A draft-only agent creates a draft with the slug of a published post. The draft must keep out of the live URL.
	 */
	public function test_a_draft_only_agent_cannot_take_a_published_slug_on_create(): void {
		// Older than the draft, so the order of the two rows is fixed and not left to the clock.
		$live = $this->published(
			'shadow-me',
			array(
				'post_date'     => '2001-01-01 00:00:00',
				'post_date_gmt' => '2001-01-01 00:00:00',
			)
		);
		$this->act_as_agent();

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Shadow',
				'slug'  => 'shadow-me',
			)
		);

		$this->assertSame( 'shadow-me-2', $out['slug'] );
		$this->assertSame( 'shadow-me-2', (string) get_post( $out['id'] )->post_name, 'The stored slug is the output slug.' );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertStringContainsString( self::SLUG_WARNING, $out['warnings'][0] );
		$this->assert_serves( $live, '/shadow-me/' );
	}

	/**
	 * An older draft page is given the slug of a live page. The draft is the lower ID, so get_page_by_path() would return it.
	 */
	public function test_an_older_draft_page_cannot_take_a_published_page_slug_on_update(): void {
		$draft = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$live  = $this->published( 'shadow-page', array( 'post_type' => 'page' ) );
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'shadow-page',
			)
		);

		$this->assertSame( 'shadow-page-2', $out['slug'] );
		$this->assertSame( 'shadow-page-2', (string) get_post( $draft )->post_name );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
		$this->assertStringContainsString( self::SLUG_WARNING, $this->slug_warnings( $out['warnings'] )[0] );
		$page = get_page_by_path( 'shadow-page' );
		$this->assertSame( $live, $page instanceof \WP_Post ? (int) $page->ID : 0, 'The live page keeps its path.' );
		$this->assert_serves( $live, '/shadow-page/' );
	}

	/**
	 * A pending post that keeps its slug (an agent that may publish, updating a draft to pending) is held the same way. For
	 * create-post, core blanks the slug of a pending post whose author may not publish it, so nothing is stored to clash.
	 */
	public function test_a_draft_moved_to_pending_by_an_agent_that_may_publish_cannot_take_a_published_slug(): void {
		$live  = $this->published( 'held-slug' );
		$draft = $this->admin_post( array( 'post_status' => 'draft' ) );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'status' => 'pending',
				'slug'   => 'held-slug',
			)
		);

		$this->assertSame( 'pending', (string) get_post( $draft )->post_status );
		$this->assertSame( 'held-slug-2', $out['slug'] );
		$this->assertSame( 'held-slug-2', (string) get_post( $draft )->post_name );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
		$this->assertStringContainsString( self::SLUG_WARNING, $this->slug_warnings( $out['warnings'] )[0] );
		$this->assert_serves( $live, '/held-slug/' );
	}

	/**
	 * Control for the pending case: core blanks the slug of a pending create by an author who may not publish, so there is
	 * no slug to shadow. The write stores no slug and says so.
	 */
	public function test_core_blanks_the_slug_of_a_pending_create_so_no_slug_is_stored(): void {
		$live = $this->published( 'held-slug' );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Pending create',
				'status' => 'pending',
				'slug'   => 'held-slug',
			)
		);

		$this->assertSame( '', (string) get_post( $out['id'] )->post_name, 'WordPress stores no slug for a pending create.' );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
		$this->assertStringContainsString( 'was not kept', $this->slug_warnings( $out['warnings'] )[0] );
		$this->assert_serves( $live, '/held-slug/' );
	}

	/**
	 * Hierarchical types compare within the same parent only. The same slug under another parent is kept as sent; under the
	 * same parent it is made unique.
	 */
	public function test_a_page_slug_is_made_unique_only_under_the_same_parent(): void {
		$parent_a = $this->admin_post(
			array(
				'post_type' => 'page',
				'post_name' => 'parent-a',
			)
		);
		$parent_b = $this->admin_post(
			array(
				'post_type' => 'page',
				'post_name' => 'parent-b',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'child-slug',
				'post_parent' => $parent_a,
			)
		);
		$under_b = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent_b,
			)
		);
		$under_a = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent_a,
			)
		);
		$this->act_as_agent();

		$other_parent = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $under_b,
				'slug' => 'child-slug',
			)
		);
		$this->assertSame( 'child-slug', $other_parent['slug'], 'Another parent is not a clash.' );
		$this->assertSame( array(), $this->slug_warnings( $other_parent['warnings'] ) );

		$same_parent = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $under_a,
				'slug' => 'child-slug',
			)
		);
		$this->assertSame( 'child-slug-2', $same_parent['slug'], 'The same parent is a clash.' );
		$this->assertCount( 1, $this->slug_warnings( $same_parent['warnings'] ) );
	}

	/**
	 * A slug that no post uses is stored exactly as sent, with no warning.
	 */
	public function test_a_unique_slug_is_stored_exactly_as_sent_with_no_warning(): void {
		$this->act_as_agent();

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Fresh',
				'slug'  => 'steadhand-fresh-slug-xyz',
			)
		);

		$this->assertSame( 'steadhand-fresh-slug-xyz', $out['slug'] );
		$this->assertSame( 'steadhand-fresh-slug-xyz', (string) get_post( $out['id'] )->post_name );
		$this->assertSame( array(), $out['warnings'] );
	}

	/**
	 * An update that re-sends the post's own slug changes nothing and warns of nothing.
	 */
	public function test_resending_the_posts_own_slug_changes_nothing_and_warns_nothing(): void {
		$this->act_as_agent();
		$created = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Mine',
				'slug'  => 'own-slug-here',
			)
		);

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $created['id'],
				'slug' => 'own-slug-here',
			)
		);

		$this->assertFalse( $out['changed'] );
		$this->assertSame( 'own-slug-here', $out['slug'] );
		$this->assertSame( array(), $out['warnings'] );
	}

	/**
	 * An update that sends only the content does not touch the slug, even when the slug is one a live post uses. The slug is
	 * set in the database directly, as it would be on a site where the draft was made before the live post.
	 */
	public function test_an_update_that_sends_only_content_does_not_touch_a_taken_slug(): void {
		$this->published( 'taken-by-live' );
		$draft = $this->admin_post( array( 'post_status' => 'draft' ) );

		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_name' => 'taken-by-live' ), array( 'ID' => $draft ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets the stored slug a draft from before the live post would have; no API writes it.
		clean_post_cache( $draft );
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'      => $draft,
				'content' => 'Only the content changes.',
			)
		);

		$this->assertSame( 'taken-by-live', (string) get_post( $draft )->post_name, 'A slug the call did not send is not changed.' );
		$this->assertSame( 'taken-by-live', $out['slug'] );
		$this->assertSame( array(), $out['warnings'] );
	}

	/**
	 * An agent that may publish, publishing with a taken slug, gets core's suffix and the warning, as before.
	 */
	public function test_an_agent_that_may_publish_gets_the_usual_suffix_and_warning(): void {
		$this->published( 'shadow-me' );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Published',
				'status' => 'publish',
				'slug'   => 'shadow-me',
			)
		);

		$this->assertSame( 'shadow-me-2', $out['slug'] );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertStringContainsString( self::SLUG_WARNING, $out['warnings'][0] );
	}

	/**
	 * WordPress makes a feed name unique for a published post, so it is made unique for a draft too.
	 */
	public function test_a_reserved_feed_slug_is_made_unique_for_a_draft(): void {
		$this->act_as_agent();

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Feed name',
				'slug'  => 'feed',
			)
		);

		$this->assertSame( 'feed-2', $out['slug'] );
		$this->assertCount( 1, $out['warnings'] );
	}

	/**
	 * The guard acts on the post being written only. A draft that a save hook creates during the write keeps the slug it is given.
	 */
	public function test_a_draft_saved_by_a_hook_during_the_write_keeps_its_slug(): void {
		$this->published( 'hook-slug' );
		$this->act_as_agent();

		$nested = 0;
		$fired  = false;
		$this->on(
			'save_post',
			static function ( int $post_id, \WP_Post $post ) use ( &$nested, &$fired ): void {
				unset( $post_id );

				if ( $fired || 'Target' !== $post->post_title ) {
					return;
				}

				$fired  = true;
				$nested = self::factory()->post->create(
					array(
						'post_status' => 'draft',
						'post_name'   => 'hook-slug',
						'post_title'  => 'Nested',
					)
				);
			},
			10,
			2
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Target',
				'slug'  => 'hook-slug',
			)
		);

		$this->assertTrue( $fired, 'Control: the hook ran during the write.' );
		$this->assertSame( 'hook-slug-2', $out['slug'], 'The target is held to the unique slug.' );
		$this->assertSame( 'hook-slug', (string) get_post( $nested )->post_name, 'Another post saved during the write is not changed.' );
	}

	/**
	 * Trashed draft 'foo' comes back under 'foo' after an administrator publishes another post with that slug. The restored
	 * draft must not take the live URL, and the agent is told the slug changed.
	 */
	public function test_a_restored_draft_does_not_take_a_slug_a_published_post_now_uses(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'foo',
			)
		);
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->trash( $draft );
		$live = $this->published( 'foo' );

		$result = $this->restore( $draft );

		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( 'foo-2', $result['slug'] );
		$this->assertSame( 'foo-2', (string) get_post( $draft )->post_name );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertStringContainsString( self::SLUG_WARNING, $result['warnings'][0] );
		$this->assert_serves( $live, '/foo/' );
	}

	/**
	 * Control for the restore: a restored draft whose slug nothing else uses keeps it, with no warning.
	 */
	public function test_a_restored_draft_keeps_its_slug_when_no_live_post_uses_it(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'quiet-slug',
			)
		);
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->trash( $draft );

		$result = $this->restore( $draft );

		$this->assertSame( 'quiet-slug', $result['slug'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	/**
	 * Neither the slug guard nor the restore leaves a wp_insert_post_data filter behind.
	 */
	public function test_no_slug_filter_is_left_attached_after_a_write_or_a_restore(): void {
		$this->published( 'left-behind' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-slug-x',
			)
		);
		$this->act_as_agent( array( Capabilities::TRASH => true ) );

		$before = $this->callbacks_on( 'wp_insert_post_data' );

		$this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Clash',
				'slug'  => 'left-behind',
			)
		);
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'left-behind',
			)
		);
		$this->trash( $draft );
		$this->restore( $draft );

		$this->assertSame( $before, $this->callbacks_on( 'wp_insert_post_data' ), 'Every filter this call added is removed.' );
	}

	/**
	 * Removes the publish capability from an agent, after the test has used it.
	 *
	 * @param int $agent Agent user ID.
	 */
	private function without_publish( int $agent ): void {
		get_userdata( $agent )->add_cap( Capabilities::PUBLISH, false );
		wp_set_current_user( 0 );
		wp_set_current_user( $agent );
	}

	/**
	 * A draft-only agent creates a root page with the slug of a live post. WordPress resolves a root page path before a post name,
	 * and a draft page is not skipped on that path, so the draft would take the live post's URL.
	 */
	public function test_a_draft_root_page_cannot_take_the_path_of_a_live_post_on_create(): void {
		$live = $this->published( 'path-clash' );
		$this->act_as_agent();

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'post_type' => 'page',
				'title'     => 'Clash page',
				'slug'      => 'path-clash',
			)
		);

		$this->assertSame( 'path-clash-2', $out['slug'] );
		$this->assertSame( 'path-clash-2', (string) get_post( $out['id'] )->post_name );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
		$this->assert_serves( $live, '/path-clash/' );
	}

	/**
	 * The same through update-post on a root draft page.
	 */
	public function test_a_draft_root_page_cannot_take_the_path_of_a_live_post_on_update(): void {
		$draft = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$live  = $this->published( 'path-clash-update' );
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'path-clash-update',
			)
		);

		$this->assertSame( 'path-clash-update-2', $out['slug'] );
		$this->assertSame( 'path-clash-update-2', (string) get_post( $draft )->post_name );
		$this->assert_serves( $live, '/path-clash-update/' );
	}

	/**
	 * A draft child page is checked against the flat types too. Under a verbose structure WordPress reads a child's path as
	 * parent/slug with no status clause, so a draft child page could take a live post's address. The child gets a suffix.
	 */
	public function test_a_child_draft_page_cannot_take_the_slug_of_a_live_post(): void {
		$parent = $this->published( 'path-parent', array( 'post_type' => 'page' ) );
		$this->published( 'path-child-clash' );
		$child = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent,
			)
		);
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $child,
				'slug' => 'path-child-clash',
			)
		);

		$this->assertSame( 'path-child-clash-2', (string) get_post( $child )->post_name );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
	}

	/**
	 * Under /%author%/%postname%/, a page named after the author has a draft child page x. A visitor's /<author>/x/ is the live post,
	 * and the draft child must not take that path. (A category structure does not route in the test environment: core registers no
	 * category permastruct there, so no rule matches the URL.)
	 */
	public function test_a_draft_child_page_cannot_take_a_live_posts_path_under_an_author_structure(): void {
		$this->set_structure( '/%author%/%postname%/' );
		$live     = $this->published( 'x' );
		$nicename = (string) get_userdata( $this->admin_id() )->user_nicename;
		$parent   = $this->published( $nicename, array( 'post_type' => 'page' ) );
		$child    = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent,
			)
		);
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $child,
				'slug' => 'x',
			)
		);

		$this->assertNotSame( 'x', (string) get_post( $child )->post_name );
		$this->assertSame( 'x-2', $out['slug'] );
		$this->assert_serves( $live, '/' . $nicename . '/x/' );
	}

	/**
	 * A plugin filter at the default priority copies the save's arguments, token included, into another draft during the target's
	 * save. Each save that carries the token is held, so the target is held to the unique slug, and so is the copy.
	 */
	public function test_a_plugin_copy_of_the_save_does_not_stop_the_target_being_held(): void {
		$this->published( 'copy-slug' );
		$this->act_as_agent();

		$copied = false;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr, array $unsanitized ) use ( &$copied ): array {
				unset( $postarr );

				if ( $copied || 'Target' !== ( $data['post_title'] ?? '' ) ) {
					return $data;
				}

				$copied             = true;
				$copy               = $unsanitized;
				$copy['post_title'] = 'Copy';
				wp_insert_post( $copy, true );

				return $data;
			},
			10,
			3
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Target',
				'slug'  => 'copy-slug',
			)
		);

		$this->assertTrue( $copied, 'Control: the copy was made during the target save.' );
		$this->assertSame( 'copy-slug-3', (string) get_post( $out['id'] )->post_name, 'The copy holds copy-slug-2, so the target gets the next one.' );
	}

	/**
	 * On a restore, a plugin saves the same post from the untrash_post action, before WordPress's own restore save. The restored
	 * draft must still be held to the unique slug.
	 */
	public function test_a_plugin_save_inside_untrash_post_does_not_stop_the_restore_being_held(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'foo-u',
			)
		);
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->trash( $draft );
		$live = $this->published( 'foo-u' );

		$saved = false;
		$this->on(
			'untrash_post',
			static function ( int $post_id ) use ( &$saved ): void {
				if ( $saved ) {
					return;
				}

				$saved = true;
				wp_update_post( array( 'ID' => $post_id ) );
			},
			10,
			2
		);

		$result = $this->restore( $draft );

		$this->assertTrue( $saved, 'Control: the plugin saved the post during the restore.' );
		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( 'foo-u-2', (string) get_post( $draft )->post_name );
		$this->assertCount( 1, $this->slug_warnings( $result['warnings'] ) );
		$this->assert_serves( $live, '/foo-u/' );
	}

	/**
	 * A slug that never settles (a filter that always changes it, for pages) is stored with no slug, and the call says so.
	 */
	public function test_a_slug_that_never_settles_is_stored_empty_and_warned(): void {
		$this->on(
			'wp_unique_post_slug',
			static function ( string $slug, int $id, string $status, string $type ): string {
				unset( $id, $status );

				return 'page' === $type ? $slug . 'z' : $slug;
			},
			10,
			4
		);
		$this->act_as_agent();

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'post_type' => 'page',
				'title'     => 'Never settles',
				'slug'      => 'never-settles',
			)
		);

		$this->assertSame( '', (string) get_post( $out['id'] )->post_name );
		$this->assertSame( '', $out['slug'] );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
		$this->assertStringContainsString( 'was not kept, so the post has no slug', $this->slug_warnings( $out['warnings'] )[0] );
	}

	/**
	 * A draft root page is held against a public post type that is not hierarchical, and not against a non-public one.
	 */
	public function test_a_draft_root_page_is_held_against_a_public_flat_type_only(): void {
		register_post_type(
			'sh_flat_public',
			array(
				'public'       => true,
				'map_meta_cap' => true,
			)
		);
		register_post_type(
			'sh_flat_private',
			array(
				'public'       => false,
				'map_meta_cap' => true,
			)
		);
		$this->admin_post(
			array(
				'post_type' => 'sh_flat_public',
				'post_name' => 'flat-x',
			)
		);
		$this->admin_post(
			array(
				'post_type' => 'sh_flat_private',
				'post_name' => 'flat-y',
			)
		);
		$this->act_as_agent();

		$held = $this->output_of(
			self::CREATE_TOOL,
			array(
				'post_type' => 'page',
				'title'     => 'Held',
				'slug'      => 'flat-x',
			)
		);
		$kept = $this->output_of(
			self::CREATE_TOOL,
			array(
				'post_type' => 'page',
				'title'     => 'Kept',
				'slug'      => 'flat-y',
			)
		);

		$this->assertSame( 'flat-x-2', $held['slug'] );
		$this->assertSame( 'flat-y', $kept['slug'] );
		$this->assertSame( array(), $this->slug_warnings( $kept['warnings'] ) );
	}

	/**
	 * A save hook's nested insert of a draft with the same slug, made during the target's save by a filter at the default priority,
	 * is not the target. The target is still held to the unique slug, and the nested draft keeps the slug it asked for.
	 */
	public function test_a_nested_insert_during_the_target_save_does_not_change_the_target(): void {
		$this->published( 'nested-slug' );
		$this->act_as_agent();

		$nested = 0;
		$fired  = false;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$nested, &$fired ): array {
				unset( $postarr );

				if ( $fired || 'Target' !== ( $data['post_title'] ?? '' ) ) {
					return $data;
				}

				$fired  = true;
				$nested = self::factory()->post->create(
					array(
						'post_status' => 'draft',
						'post_name'   => 'nested-slug',
						'post_title'  => 'Nested',
					)
				);

				return $data;
			},
			10,
			2
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Target',
				'slug'  => 'nested-slug',
			)
		);

		$this->assertTrue( $fired, 'Control: the nested insert ran during the target save.' );
		$this->assertSame( 'nested-slug-2', (string) get_post( $out['id'] )->post_name, 'The target is held to the unique slug.' );
		$this->assertSame( 'nested-slug', (string) get_post( $nested )->post_name, 'The nested draft keeps the slug it asked for.' );
	}

	/**
	 * An auto-draft is a draft-like status, so an update that sets a taken slug on it is held to the unique one.
	 */
	public function test_an_update_of_an_auto_draft_cannot_take_a_published_slug(): void {
		$live = $this->published( 'shadow-auto' );
		$auto = $this->admin_post( array( 'post_status' => 'auto-draft' ) );
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $auto,
				'slug' => 'shadow-auto',
			)
		);

		$this->assertSame( 'shadow-auto-2', $out['slug'] );
		$this->assertSame( 'shadow-auto-2', (string) get_post( $auto )->post_name );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
		$this->assert_serves( $live, '/shadow-auto/' );
	}

	/**
	 * A live post the agent trashed is restored after the agent loses publish, so it comes back as a draft, under a slug another
	 * live post now uses. The draft must be held to the unique slug.
	 */
	public function test_a_live_post_restored_as_a_draft_does_not_take_a_slug_another_live_post_now_uses(): void {
		$agent = $this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
				Capabilities::TRASH   => true,
			)
		);
		$was   = $this->published( 'came-back' );
		$this->trash( $was );
		$this->without_publish( $agent );
		$other = $this->published( 'came-back' );

		$result = $this->restore( $was );

		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( 'came-back-2', $result['slug'] );
		$this->assertCount( 1, $this->slug_warnings( $result['warnings'] ) );
		$this->assert_serves( $other, '/came-back/' );
	}

	/**
	 * Under a permalink structure that starts with %postname%, a numeric slug could be a year, so core makes it unique for a
	 * published post. The same applies to a draft.
	 */
	public function test_a_numeric_slug_that_clashes_with_a_date_archive_is_suffixed_for_a_draft(): void {
		$this->act_as_agent();

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Year',
				'slug'  => '2024',
			)
		);

		$this->assertSame( '2024-2', $out['slug'] );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
	}

	/**
	 * A trash whose marker record cannot be stored is rolled back. If the rollback's untrash gives the post another slug, the post is
	 * out of the trash but not as it was, so the call must say so and must not say that nothing was changed. The marker failure is
	 * forced with core's update_post_metadata filter, and the live post that takes the slug is made during that same call.
	 */
	public function test_a_trash_rollback_that_changes_the_slug_says_so(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'rollback-slug',
			)
		);
		$this->act_as_agent( array( Capabilities::TRASH => true ) );

		$forced = false;
		$this->on(
			'update_post_metadata',
			static function ( mixed $check, int $object_id, string $meta_key ) use ( &$forced, $draft ): mixed {
				if ( $forced || $draft !== $object_id || PostWriter::TRASH_TIME_META !== $meta_key ) {
					return $check;
				}

				$forced = true;
				self::factory()->post->create(
					array(
						'post_status' => 'publish',
						'post_name'   => 'rollback-slug',
					)
				);

				return false;
			},
			10,
			5
		);

		$result = $this->trash( $draft );

		$this->assertTrue( $forced, 'Control: the marker write was made to fail.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertStringNotContainsString( 'nothing was changed', $result->get_error_message() );
		$this->assertSame( 'draft', $this->status_of( $draft ) );
		$this->assertSame( 'rollback-slug-2', (string) get_post( $draft )->post_name );
	}

	/*
	 * A failed read behind the held slug. Core's uniqueness reads (wp_unique_post_slug()) all start with CORE_READ, and Steadhand's
	 * verifying read (PostWriter::slug_taken()) carries CHECK_READ, a comment that no other statement in the plugin or core has, so
	 * each needle fails only the read it names.
	 */

	/** The start of every read core's wp_unique_post_slug() makes. */
	private const CORE_READ = 'SELECT post_name FROM';

	/** The marker in Steadhand's verifying read of the held slug (PostWriter::slug_taken()). */
	private const CHECK_READ = '/* steadhand:held_slug */';

	/**
	 * Runs $work while every query that contains $needle fails, as a read the database refuses does. Error suppression and
	 * $wpdb->last_error are restored afterwards.
	 *
	 * @param string   $needle The text a failing query contains.
	 * @param callable $work   The code to run.
	 */
	private function with_failing_query( string $needle, callable $work ): void {
		global $wpdb;

		$previous_error    = $wpdb->last_error;
		$previous_suppress = $wpdb->suppress_errors( true );
		$rewrite           = static function ( $query ) use ( $needle ) {
			return str_contains( (string) $query, $needle ) ? 'SELECT steadhand_missing_column FROM steadhand_missing_table' : $query;
		};

		add_filter( 'query', $rewrite );
		try {
			$work();
		} finally {
			remove_filter( 'query', $rewrite );
			$wpdb->suppress_errors( $previous_suppress );
			$wpdb->last_error = $previous_error;
		}
	}

	/**
	 * Runs $work while every query that contains $needle is blanked by the query filter. query() then returns false at once, with no
	 * error set, as it does for an empty statement. Error suppression and $wpdb->last_error are restored afterwards.
	 *
	 * @param string   $needle The text a blanked query contains.
	 * @param callable $work   The code to run.
	 */
	private function with_blanked_query( string $needle, callable $work ): void {
		global $wpdb;

		$previous_error    = $wpdb->last_error;
		$previous_suppress = $wpdb->suppress_errors( true );
		$blank             = static function ( $query ) use ( $needle ) {
			return str_contains( (string) $query, $needle ) ? '' : $query;
		};

		add_filter( 'query', $blank );
		try {
			$work();
		} finally {
			remove_filter( 'query', $blank );
			$wpdb->suppress_errors( $previous_suppress );
			$wpdb->last_error = $previous_error;
		}
	}

	/**
	 * The post_name stored for a post, read from the table itself. Call it outside a failing wrapper.
	 *
	 * @param int $post_id Post ID.
	 */
	private function stored_slug_of( int $post_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table name and a prepared %d.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_name FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	}

	/**
	 * A draft-only agent updates a draft to the slug of a published post while core's uniqueness read fails. Core then reads the slug
	 * as free, so only Steadhand's verifying read stands between the draft and the live URL. The draft keeps its stored slug.
	 */
	public function test_a_draft_keeps_its_stored_slug_when_core_read_fails_on_update(): void {
		$draft   = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$control = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'control-draft',
			)
		);
		$this->published( 'taken-slug' );
		$this->act_as_agent();

		// Control: with working reads the same update is suffixed, so the slug really is taken.
		$control_out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $control,
				'slug' => 'taken-slug',
			)
		);
		$this->assertSame( 'taken-slug-2', $control_out['slug'] );

		$out = array();
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$out, $draft ): void {
				$out = $this->output_of(
					self::UPDATE_TOOL,
					array(
						'id'   => $draft,
						'slug' => 'taken-slug',
					)
				);
			}
		);

		$this->assertSame( 'my-draft', $out['slug'] );
		$this->assertSame( 'my-draft', $this->stored_slug_of( $draft ) );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
	}

	/**
	 * The same as the test above, with core's read blanked by the query filter instead of failing with an error.
	 */
	public function test_a_draft_keeps_its_stored_slug_when_core_read_is_blanked_on_update(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$this->published( 'taken-slug' );
		$this->act_as_agent();

		$out = array();
		$this->with_blanked_query(
			self::CORE_READ,
			function () use ( &$out, $draft ): void {
				$out = $this->output_of(
					self::UPDATE_TOOL,
					array(
						'id'   => $draft,
						'slug' => 'taken-slug',
					)
				);
			}
		);

		$this->assertSame( 'my-draft', $out['slug'] );
		$this->assertSame( 'my-draft', $this->stored_slug_of( $draft ) );
	}

	/**
	 * A draft-only agent creates a draft with the slug of a published post while core's read fails. The draft is stored with no slug,
	 * as the fallback gives a new post, and the call says so.
	 */
	public function test_a_new_draft_has_no_slug_when_core_read_fails_on_create(): void {
		$live = $this->published( 'taken-slug' );
		$this->act_as_agent();

		// Control: with working reads the create is suffixed.
		$control = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Control',
				'slug'  => 'taken-slug',
			)
		);
		$this->assertSame( 'taken-slug-2', $control['slug'] );

		$out = array();
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$out ): void {
				$out = $this->output_of(
					self::CREATE_TOOL,
					array(
						'title' => 'Failing create',
						'slug'  => 'taken-slug',
					)
				);
			}
		);

		$this->assertSame( '', $out['slug'] );
		$this->assertSame( '', $this->stored_slug_of( $out['id'] ) );
		$warnings = $this->slug_warnings( $out['warnings'] );
		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'was not kept, so the post has no slug', $warnings[0] );
		$this->assert_serves( $live, '/taken-slug/' );
	}

	/**
	 * A draft-only agent creates a root draft page with the slug of a published post, the cross-type case in flat_types(). Core's
	 * check for a page reads only pages, and its check for the post type reads only posts, so with core's read failing the page
	 * would take the post's path. The page must not be stored with that slug.
	 */
	public function test_a_draft_root_page_is_not_stored_at_a_published_post_slug_when_core_read_fails(): void {
		$live = $this->published( 'taken-slug' );
		$this->act_as_agent();

		// Control: with working reads the page is suffixed.
		$control = $this->output_of(
			self::CREATE_TOOL,
			array(
				'post_type' => 'page',
				'title'     => 'Control page',
				'slug'      => 'taken-slug',
			)
		);
		$this->assertSame( 'taken-slug-2', $control['slug'] );

		$out = array();
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$out ): void {
				$out = $this->output_of(
					self::CREATE_TOOL,
					array(
						'post_type' => 'page',
						'title'     => 'Failing page',
						'slug'      => 'taken-slug',
					)
				);
			}
		);

		$this->assertNotSame( 'taken-slug', $out['slug'] );
		$this->assertSame( '', $this->stored_slug_of( $out['id'] ) );
		$this->assert_serves( $live, '/taken-slug/' );
	}

	/**
	 * Core's reads work, but Steadhand's verifying read fails, for a slug that is really free. The verifying read cannot show that the
	 * slug is free, so the draft keeps its stored slug. Both ways of failing are tried, with a working control for each.
	 */
	public function test_a_free_slug_is_not_taken_when_steadhand_read_fails(): void {
		foreach ( array( 'failing', 'blanked' ) as $mode ) {
			$draft   = $this->admin_post(
				array(
					'post_status' => 'draft',
					'post_name'   => "$mode-kept",
				)
			);
			$control = $this->admin_post(
				array(
					'post_status' => 'draft',
					'post_name'   => "$mode-control",
				)
			);
			$this->act_as_agent();

			$out  = array();
			$work = function () use ( &$out, $draft, $mode ): void {
				$out = $this->output_of(
					self::UPDATE_TOOL,
					array(
						'id'   => $draft,
						'slug' => "$mode-free",
					)
				);
			};
			if ( 'failing' === $mode ) {
				$this->with_failing_query( self::CHECK_READ, $work );
			} else {
				$this->with_blanked_query( self::CHECK_READ, $work );
			}

			$this->assertSame( "$mode-kept", $out['slug'], "[$mode] The draft keeps its stored slug." );
			$this->assertSame( "$mode-kept", $this->stored_slug_of( $draft ), "[$mode] The stored slug is unchanged." );

			// Control: the same update with working reads takes the free slug.
			$control_out = $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $control,
					'slug' => "$mode-free-control",
				)
			);
			$this->assertSame( "$mode-free-control", $control_out['slug'], "[$mode] Control: the free slug is kept with working reads." );
			$this->assertSame( array(), $this->slug_warnings( $control_out['warnings'] ), "[$mode] Control: no slug warning." );
		}
	}

	/**
	 * A title-only update of an existing draft, with both reads failing. The update does not send a slug, so the slug guard does not
	 * run and the stored slug stays as it is. The title is saved.
	 */
	public function test_a_title_only_update_keeps_the_slug_when_both_reads_fail(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'kept-slug',
				'post_title'  => 'Old title',
			)
		);
		$this->published( 'taken-slug' );
		$this->act_as_agent();

		$out = array();
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$out, $draft ): void {
				$this->with_failing_query(
					self::CHECK_READ,
					function () use ( &$out, $draft ): void {
						$out = $this->output_of(
							self::UPDATE_TOOL,
							array(
								'id'    => $draft,
								'title' => 'New title',
							)
						);
					}
				);
			}
		);

		$this->assertSame( 'kept-slug', $out['slug'] );
		$this->assertSame( 'kept-slug', $this->stored_slug_of( $draft ) );
		clean_post_cache( $draft );
		$this->assertSame( 'New title', (string) get_post( $draft )->post_title );
	}

	/**
	 * A draft-only agent restores its own trashed draft, whose slug a published post now uses, while core's read fails. WordPress
	 * keeps the desired slug on the trashed row as "foo__trashed", so the fallback must not store that marker as the slug: the
	 * restored draft has no slug, and the published post keeps its address.
	 */
	public function test_a_restored_draft_does_not_take_a_slug_when_core_read_fails(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'foo',
			)
		);
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->trash( $draft );
		$live = $this->published( 'foo' );

		$result = null;
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$result, $draft ): void {
				$result = $this->restore( $draft );
			}
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( '', $result['slug'] );
		$this->assertSame( '', $this->stored_slug_of( $draft ) );
		$this->assert_serves( $live, '/foo/' );
	}

	/**
	 * The same restore, with core's read blanked by the query filter instead of failing with an error. It checks that the restore
	 * returns, and stores no slug, when the read is blanked. It does not check the flush() calls: this test still passes with them
	 * removed. test_a_draft_page_with_a_live_child_does_not_loop_when_core_read_is_blanked() is the one that needs them.
	 */
	public function test_a_restored_draft_does_not_take_a_slug_when_core_read_is_blanked(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'foo',
			)
		);
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->trash( $draft );
		$live = $this->published( 'foo' );

		$result = null;
		$this->with_blanked_query(
			self::CORE_READ,
			function () use ( &$result, $draft ): void {
				$result = $this->restore( $draft );
			}
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( '', $result['slug'] );
		$this->assertSame( '', $this->stored_slug_of( $draft ) );
		$this->assert_serves( $live, '/foo/' );
	}

	/**
	 * A wp_unique_post_slug filter that keeps the requested slug, as a multilingual plugin may, is not overridden while the reads work.
	 * Steadhand verifies core's own answer, which was taken before the filter ran, so the draft gets the slug the filter returned.
	 */
	public function test_a_wp_unique_post_slug_filter_that_keeps_the_slug_is_not_overridden_when_reads_work(): void {
		$this->published( 'shared-slug' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$this->on(
			'wp_unique_post_slug',
			static fn( string $slug, int $id, string $status, string $type, int $post_parent, string $original ): string => $original,
			10,
			6
		);
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'shared-slug',
			)
		);
		$this->assertSame( 'shared-slug', $out['slug'] );
		$this->assertSame( 'shared-slug', $this->stored_slug_of( $draft ) );
		$this->assertSame( array(), $this->slug_warnings( $out['warnings'] ) );

		$created = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Shared',
				'slug'  => 'shared-slug',
			)
		);
		$this->assertSame( 'shared-slug', $created['slug'] );
		$this->assertSame( array(), $this->slug_warnings( $created['warnings'] ) );
	}

	/**
	 * A pre_wp_unique_post_slug filter that keeps the requested slug short-circuits core before any read. Core records no answer,
	 * so there is nothing to verify, and the draft gets the slug as sent, as it did before this check.
	 */
	public function test_a_pre_wp_unique_post_slug_filter_that_keeps_the_slug_is_not_overridden_when_reads_work(): void {
		$this->published( 'shared-slug' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$this->on(
			'pre_wp_unique_post_slug',
			static fn( mixed $override, string $slug ): string => $slug,
			10,
			2
		);
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'shared-slug',
			)
		);
		$this->assertSame( 'shared-slug', $out['slug'] );
		$this->assertSame( 'shared-slug', $this->stored_slug_of( $draft ) );
		$this->assertSame( array(), $this->slug_warnings( $out['warnings'] ) );

		$created = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title' => 'Shared',
				'slug'  => 'shared-slug',
			)
		);
		$this->assertSame( 'shared-slug', $created['slug'] );
		$this->assertSame( array(), $this->slug_warnings( $created['warnings'] ) );
	}

	/**
	 * The same keeping wp_unique_post_slug filter, with core's read failing. Core's answer is then the free slug, the filter keeps it,
	 * and Steadhand's read of core's answer finds the published post. The draft must not take the published slug.
	 */
	public function test_a_wp_unique_post_slug_filter_does_not_make_a_draft_take_a_slug_when_core_read_fails(): void {
		$this->published( 'shared-slug' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$this->on(
			'wp_unique_post_slug',
			static fn( string $slug, int $id, string $status, string $type, int $post_parent, string $original ): string => $original,
			10,
			6
		);
		$this->act_as_agent();

		$out = array();
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$out, $draft ): void {
				$out = $this->output_of(
					self::UPDATE_TOOL,
					array(
						'id'   => $draft,
						'slug' => 'shared-slug',
					)
				);
			}
		);

		$this->assertSame( 'my-draft', $out['slug'] );
		$this->assertSame( 'my-draft', $this->stored_slug_of( $draft ) );
	}

	/**
	 * A draft page with a published child, updated by a draft-only agent to a slug another page uses, with core's read blanked. Steadhand's
	 * children read (locked()) leaves a row in $wpdb->last_result, and core's blanked get_var() would read that row as "taken" on every
	 * pass of its suffix loop. The call must return, and the page keeps its slug. The write is the writer's (PostWriter::update()), inside a write. The query filter counts core's blanked reads and
	 * throws after 200, so a regression fails fast instead of looping.
	 */
	public function test_a_draft_page_with_a_live_child_does_not_loop_when_core_read_is_blanked(): void {
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'draft-parent',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'live-child',
				'post_parent' => $parent,
			)
		);
		$this->published( 'taken-page', array( 'post_type' => 'page' ) );
		$this->act_as_agent();

		$blanked = 0;
		$guard   = static function ( $query ) use ( &$blanked ) {
			if ( ! str_contains( (string) $query, self::CORE_READ ) ) {
				return $query;
			}

			++$blanked;
			if ( $blanked > 200 ) {
				throw new \RuntimeException( 'Core read blanked more than 200 times: the suffix loop is not ending.' );
			}

			return '';
		};

		// The writer is called directly inside a write. The tool layer refuses a draft-only agent's slug change before the writer runs, so
		// only the writer reaches the pin (PostWriter::save()), which is where core's blanked read matters.
		add_filter( 'query', $guard, 10, 1 );
		try {
			$this->in_write(
				static fn(): mixed => PostWriter::update( $parent, array( 'post_name' => 'taken-page' ), static fn(): bool => true )
			);
		} finally {
			remove_filter( 'query', $guard, 10 );
		}

		$this->assertLessThanOrEqual( 200, $blanked );
		$this->assertSame( 'draft-parent', $this->stored_slug_of( $parent ) );
	}

	/**
	 * Restores the second of two trashed drafts of one slug while core's read fails. The second is named foo__trashed-2 on the table, and
	 * its desired slug is foo, which a published post uses. The fallback must store no slug and not the trash name.
	 */
	public function test_a_restore_of_a_second_trashed_draft_stores_no_trash_name_when_core_read_fails(): void {
		$first  = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'foo',
			)
		);
		$second = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'foo',
			)
		);
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->trash( $first );
		$this->trash( $second );
		$this->assertSame( 'foo__trashed-2', $this->stored_slug_of( $second ), 'Control: core names the second trashed draft with a suffix.' );
		$live = $this->published( 'foo' );

		$result = null;
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$result, $second ): void {
				$result = $this->restore( $second );
			}
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( '', $result['slug'] );
		$this->assertSame( '', $this->stored_slug_of( $second ) );
		$this->assert_serves( $live, '/foo/' );
	}

	/**
	 * The verifying read and the fresh re-read of the post both fail for an existing draft. Nothing is taken, but the post is stored with
	 * no slug, and the call says it was not kept. This documents the exception in unchanged_slug(). A query filter blanks the verifying
	 * read and then the next read of the post row, once per held save, so both held saves (slug_would_change() and the guard) see the
	 * same failures.
	 */
	public function test_an_existing_draft_loses_its_slug_when_the_verifying_read_and_the_re_read_both_fail(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$this->published( 'taken-slug' );
		$this->act_as_agent();

		$stage  = 0;
		$filter = static function ( $query ) use ( &$stage ) {
			$query = (string) $query;
			if ( 0 === $stage && str_contains( $query, self::CHECK_READ ) ) {
				$stage = 1;

				return '';
			}

			if ( 1 === $stage && str_contains( $query, 'SELECT * FROM' ) && str_contains( $query, 'WHERE ID = ' ) ) {
				$stage = 0;

				return '';
			}

			return $query;
		};

		add_filter( 'query', $filter, 10, 1 );
		try {
			$out = $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $draft,
					'slug' => 'taken-slug',
				)
			);
		} finally {
			remove_filter( 'query', $filter, 10 );
		}

		$this->assertSame( '', $out['slug'] );
		$this->assertSame( '', $this->stored_slug_of( $draft ) );
		$warnings = $this->slug_warnings( $out['warnings'] );
		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'was not kept, so the post has no slug', $warnings[0] );
	}

	/**
	 * A pending post, updated by a draft-only agent to a taken slug, while core's read fails. Core blanks the slug of a pending post
	 * whose author may not publish it, so the draft-only control is '' with working reads too: this case does not reach the held slug.
	 * The publishing caller variant below does.
	 */
	public function test_a_pending_post_of_a_draft_only_agent_is_not_given_a_taken_slug_when_core_read_fails(): void {
		// Created as the administrator: core blanks a pending post's slug at creation when the current user may not publish.
		wp_set_current_user( $this->admin_id() );
		$pending = $this->admin_post(
			array(
				'post_status' => 'pending',
				'post_name'   => 'my-pending',
			)
		);
		$control = $this->admin_post(
			array(
				'post_status' => 'pending',
				'post_name'   => 'control-pending',
			)
		);
		$this->published( 'taken-slug' );
		$this->act_as_agent();

		$control_out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $control,
				'slug' => 'taken-slug',
			)
		);
		$this->assertSame( '', $control_out['slug'], 'Control: core blanks a pending slug for an author who may not publish.' );

		$out = array();
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$out, $pending ): void {
				$out = $this->output_of(
					self::UPDATE_TOOL,
					array(
						'id'   => $pending,
						'slug' => 'taken-slug',
					)
				);
			}
		);

		$this->assertSame( '', $out['slug'] );
		$this->assertSame( '', $this->stored_slug_of( $pending ) );
	}

	/**
	 * A pending post updated by a caller that may publish keeps the slug it is given, so the held slug applies. With core's read failing,
	 * the post keeps its stored slug. The control, with working reads, is suffixed.
	 */
	public function test_a_pending_post_of_a_publishing_caller_does_not_take_a_taken_slug_when_core_read_fails(): void {
		// Created as the administrator: core blanks a pending post's slug at creation when the current user may not publish.
		wp_set_current_user( $this->admin_id() );
		$pending = $this->admin_post(
			array(
				'post_status' => 'pending',
				'post_name'   => 'my-pending',
			)
		);
		$control = $this->admin_post(
			array(
				'post_status' => 'pending',
				'post_name'   => 'control-pending',
			)
		);
		$this->published( 'taken-slug' );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$control_out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $control,
				'slug' => 'taken-slug',
			)
		);
		$this->assertSame( 'taken-slug-2', $control_out['slug'] );

		$out = array();
		$this->with_failing_query(
			self::CORE_READ,
			function () use ( &$out, $pending ): void {
				$out = $this->output_of(
					self::UPDATE_TOOL,
					array(
						'id'   => $pending,
						'slug' => 'taken-slug',
					)
				);
			}
		);

		$this->assertSame( 'my-pending', $out['slug'] );
		$this->assertSame( 'my-pending', $this->stored_slug_of( $pending ) );
	}

	/**
	 * A caller that may publish updates a draft's slug to one a published post uses, with working reads. The draft is suffixed, as it
	 * was before the verifying read existed.
	 */
	public function test_a_publishing_caller_gets_the_usual_suffix_on_a_draft_slug_update(): void {
		$this->published( 'taken-slug' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'taken-slug',
			)
		);

		$this->assertSame( 'taken-slug-2', $out['slug'] );
		$this->assertSame( 'taken-slug-2', $this->stored_slug_of( $draft ) );
		$this->assertCount( 1, $this->slug_warnings( $out['warnings'] ) );
	}

	/**
	 * Returns a wp_unique_post_slug_is_bad_flat_slug callback that runs $nested once, for the call it is on, and says the slug is not bad.
	 * The guard stops $nested's own call from running it again. $nested receives the slug the outer call is checking.
	 *
	 * @param callable $nested The code to run inside the outer call's flat check.
	 * @return \Closure
	 */
	private function nested_bad_flat_slug_callback( callable $nested ): \Closure {
		$inside = false;

		return static function ( bool $bad, string $slug ) use ( &$inside, $nested ): bool {
			unset( $bad );

			if ( $inside ) {
				return false;
			}

			$inside = true;
			try {
				$nested( $slug );
			} finally {
				$inside = false;
			}

			return false;
		};
	}

	/**
	 * Runs $work while only the $failing-th query that contains $needle fails with an SQL error, from the query filter, so that one read of
	 * core's fails and the others run. Returns how many matching queries ran, so a test can show that the failing one was reached.
	 *
	 * @param string   $needle  The text the failing query contains.
	 * @param int      $failing The position, from 1, of the one matching query to fail.
	 * @param callable $work    The code to run.
	 * @return int The number of matching queries that ran.
	 */
	private function with_one_failing_query( string $needle, int $failing, callable $work ): int {
		global $wpdb;

		$seen              = 0;
		$previous_error    = $wpdb->last_error;
		$previous_suppress = $wpdb->suppress_errors( true );
		$rewrite           = static function ( $query ) use ( $needle, $failing, &$seen ) {
			if ( ! str_contains( (string) $query, $needle ) ) {
				return $query;
			}

			++$seen;

			return $seen === $failing ? 'SELECT steadhand_missing_column FROM steadhand_missing_table' : $query;
		};

		add_filter( 'query', $rewrite );
		try {
			$work();
		} finally {
			remove_filter( 'query', $rewrite );
			$wpdb->suppress_errors( $previous_suppress );
			$wpdb->last_error = $previous_error;
		}

		return $seen;
	}

	/**
	 * A nested call from a bad-flat-slug callback asks for a slug that is taken in the outer call's type but free in the nested call's
	 * type. The nested answer differs from the outer one, so it must not be verified in the outer call's place. With working reads the
	 * draft gets the suffix it gets without the callback. It fails on a recorder that takes the first call's answer whatever that call's
	 * arguments are.
	 */
	public function test_a_nested_wp_unique_post_slug_call_with_other_arguments_does_not_change_the_answer_when_reads_work(): void {
		$this->published( 'taken-slug' );
		$draft  = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$ran    = 0;
		$nested = static function () use ( &$ran ): void {
			++$ran;
			wp_unique_post_slug( 'taken-slug', 0, 'publish', 'steadhand_free_type', 0 );
		};
		$this->on( 'wp_unique_post_slug_is_bad_flat_slug', $this->nested_bad_flat_slug_callback( $nested ), 10, 2 );
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'taken-slug',
			)
		);

		$this->assertGreaterThan( 0, $ran, 'The nested call ran.' );
		$this->assertSame( 'taken-slug-2', $out['slug'] );
		$this->assertSame( 'taken-slug-2', $this->stored_slug_of( $draft ) );
	}

	/**
	 * A nested call with identical arguments, from the same bad-flat-slug callback, while only the outer call's read fails. The first
	 * core read of the held check is the outer call's: the callback runs after it, so the nested call's read comes second. The outer
	 * call's answer is then the free slug and the nested call's answer is the suffixed one. Both are verified, so held_slug() refuses
	 * the candidate and the draft keeps its stored slug. It fails on a recorder that verifies only the first matching answer, the nested one,
	 * and returns the outer call's unverified slug.
	 *
	 * The test calls held_slug() directly, by reflection, because the update path calls it more than once and a later call, with working
	 * reads, would store the suffixed slug whatever the first call decided.
	 */
	public function test_a_nested_call_with_identical_arguments_does_not_let_a_draft_take_a_slug_when_only_the_outer_read_fails(): void {
		$this->published( 'taken-slug' );
		$draft  = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$nested = static function ( string $slug ) use ( $draft ): void {
			wp_unique_post_slug( $slug, $draft, 'publish', 'post', 0 );
		};
		$this->on( 'wp_unique_post_slug_is_bad_flat_slug', $this->nested_bad_flat_slug_callback( $nested ), 10, 2 );

		$held = new \ReflectionMethod( \Steadhand\Pipeline\PostWriter::class, 'held_slug' );
		$held->setAccessible( true );

		$result = '';
		$seen   = $this->with_one_failing_query(
			self::CORE_READ,
			1,
			function () use ( &$result, $held, $draft ): void {
				$result = (string) $held->invoke( null, 'taken-slug', $draft, 'post', 0 );
			}
		);

		$this->assertGreaterThanOrEqual( 2, $seen, 'The failing read (the outer call\'s) was reached, and the nested call\'s read ran after it.' );
		$this->assertSame( 'my-draft', $result );
	}

	/**
	 * A bad-flat-slug callback that calls apply_filters( 'wp_unique_post_slug', ... ) with one argument, as another plugin may do. With
	 * working reads the draft gets the usual suffix and the save succeeds. It fails on a recorder that needs all six arguments, because the
	 * recorder then throws ArgumentCountError.
	 */
	public function test_a_callback_that_applies_wp_unique_post_slug_with_one_argument_does_not_break_the_save(): void {
		$this->published( 'taken-slug' );
		$draft   = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$applied = static function (): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Another plugin's call, which the test reproduces.
			apply_filters( 'wp_unique_post_slug', 'anything' );
		};
		$this->on( 'wp_unique_post_slug_is_bad_flat_slug', $this->nested_bad_flat_slug_callback( $applied ), 10, 2 );
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'taken-slug',
			)
		);

		$this->assertSame( 'taken-slug-2', $out['slug'] );
		$this->assertSame( 'taken-slug-2', $this->stored_slug_of( $draft ) );
	}

	/**
	 * A pre_wp_unique_post_slug callback that makes a nested call with identical arguments, then removes every wp_unique_post_slug
	 * filter, Steadhand's recorder included, and returns null, so core reads. Only the outer call's read fails. The nested call's read
	 * runs before the outer one (it is made inside the pre callback), so the outer read is the second. The nested call's answer is
	 * recorded by the outer recorder before it is removed, but the outer recorder is gone when the outer call ends. So the outer call is
	 * unverified and held_slug() refuses the held slug. Without the check that the recorder is still in place, the nested answer would
	 * be verified in the outer call's place, and the draft would take the published slug.
	 */
	public function test_a_pre_callback_that_removes_the_recorder_after_a_nested_call_does_not_let_a_draft_take_a_slug_when_the_outer_read_fails(): void {
		global $wp_filter;

		$this->published( 'taken-slug' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$hook  = $wp_filter['wp_unique_post_slug'] ?? null;
		$saved = $hook instanceof \WP_Hook ? $hook->callbacks : array();

		$inside = false;
		$this->on(
			'pre_wp_unique_post_slug',
			static function ( mixed $override, string $slug, int $post_id, string $post_status, string $post_type, int $post_parent ) use ( &$inside ): mixed {
				if ( $inside ) {
					return $override;
				}

				$inside = true;
				try {
					wp_unique_post_slug( $slug, $post_id, $post_status, $post_type, $post_parent );
				} finally {
					$inside = false;
				}

				remove_all_filters( 'wp_unique_post_slug' );

				return null;
			},
			10,
			6
		);

		$held = new \ReflectionMethod( \Steadhand\Pipeline\PostWriter::class, 'held_slug' );
		$held->setAccessible( true );

		$result = '';
		try {
			$seen = $this->with_one_failing_query(
				self::CORE_READ,
				2,
				function () use ( &$result, $held, $draft ): void {
					$result = (string) $held->invoke( null, 'taken-slug', $draft, 'post', 0 );
				}
			);
		} finally {
			foreach ( $saved as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					add_filter( 'wp_unique_post_slug', $callback['function'], $priority, $callback['accepted_args'] );
				}
			}
		}

		$this->assertGreaterThanOrEqual( 2, $seen, 'The failing read (the outer call\'s) was reached: the nested call\'s read ran first.' );
		$this->assertNotSame( 'taken-slug', $result, 'The published slug is not taken.' );
		$this->assertSame( 'my-draft', $result );
	}

	/**
	 * A pre_wp_unique_post_slug callback removes every wp_unique_post_slug filter, so no answer is recorded, and returns null, so core
	 * reads. With core's read failing, nothing is verified, and the draft must not take the published slug. The hook is restored
	 * afterwards, so later tests see the filters they had before.
	 */
	public function test_a_pre_callback_that_removes_the_slug_filters_does_not_let_a_draft_take_a_slug_when_core_read_fails(): void {
		$this->published( 'taken-slug' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$hook  = $GLOBALS['wp_filter']['wp_unique_post_slug'] ?? null;
		$saved = $hook instanceof \WP_Hook ? $hook->callbacks : array();
		$this->on(
			'pre_wp_unique_post_slug',
			static function ( mixed $override ): mixed {
				unset( $override );
				remove_all_filters( 'wp_unique_post_slug' );

				return null;
			},
			10,
			6
		);
		$this->act_as_agent();

		$out = array();
		try {
			$this->with_failing_query(
				self::CORE_READ,
				function () use ( &$out, $draft ): void {
					$out = $this->output_of(
						self::UPDATE_TOOL,
						array(
							'id'   => $draft,
							'slug' => 'taken-slug',
						)
					);
				}
			);
		} finally {
			foreach ( $saved as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					add_filter( 'wp_unique_post_slug', $callback['function'], $priority, $callback['accepted_args'] );
				}
			}
		}

		$this->assertSame( 'my-draft', $out['slug'] );
		$this->assertSame( 'my-draft', $this->stored_slug_of( $draft ) );
	}

	/**
	 * A wp_unique_post_slug filter that returns '' with working reads. The held loop takes the empty answer on its first pass and settles
	 * on '' on the next, so the draft is stored with no slug and the call says it was not kept. main's held_slug() gives the same '' for
	 * this filter. A control: it passes without the fix too, so it guards the behaviour rather than the fix.
	 */
	public function test_a_wp_unique_post_slug_filter_that_returns_empty_stores_no_slug_as_main_does(): void {
		$this->published( 'taken-slug' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
			)
		);
		$this->on(
			'wp_unique_post_slug',
			static fn(): string => '',
			10,
			6
		);
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $draft,
				'slug' => 'taken-slug',
			)
		);

		$this->assertSame( '', $out['slug'] );
		$this->assertSame( '', $this->stored_slug_of( $draft ) );
		$warnings = $this->slug_warnings( $out['warnings'] );
		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'was not kept, so the post has no slug', $warnings[0] );
	}
}
