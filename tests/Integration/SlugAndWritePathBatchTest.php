<?php
/**
 * Slugs and write-path reads from the batch: a cache entry that holds another post's object, the reads update-post makes before
 * a change, the merge source of a save, and the capability mapping of a locked user.
 *
 * Each negative test first shows that its fault really happened (a counter, or the object the cache returns), so a pass cannot come
 * from another cause. The faults are removed by clear_faults() before the control that follows them.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\UpdatePost;
use Steadhand\Agents;
use Steadhand\Capabilities;
use Steadhand\Pipeline\FreshPost;
use Steadhand\Pipeline\PostWriter;
use Steadhand\Roles;

/**
 * Covers FreshPost::refresh() with a foreign object under an ID, the execute-time and keeps/refuse reads of update-post, the
 * stored_differs() read, the merge of an update whose cached excerpt is wrong, the revision and template checks, and the
 * capability mapping of a locked user (MetaCaps::map()).
 */
final class SlugAndWritePathBatchTest extends TrashTestCase {

	use BlanksReads;
	use ReadFaults;

	private const UPDATE_TOOL    = 'steadhand-update-post';
	private const UPDATE_ABILITY = 'steadhand/update-post';

	/**
	 * Removes the query filters and cache entries this class added, then the fixtures of the base class.
	 */
	protected function tearDown(): void {
		$this->stop_blanking();
		$this->clear_faults();

		parent::tearDown();
	}

	/**
	 * A published post with the given title and excerpt, by the fixture administrator.
	 *
	 * @param string $title   Title.
	 * @param string $excerpt Excerpt.
	 */
	private function published( string $title, string $excerpt = '' ): int {
		return $this->admin_post(
			array(
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_excerpt' => $excerpt,
			)
		);
	}

	/**
	 * A copy of a post's object with one property changed, as a cache entry that holds another object would.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $property Property name.
	 * @param string $value    New value.
	 */
	private function copy_with( int $post_id, string $property, string $value ): \WP_Post {
		$copy = clone get_post( $post_id );

		$copy->$property = $value;

		return $copy;
	}

	/**
	 * The stored value of a post field, read from the table itself.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $column  Column name, one of the post's own columns.
	 */
	private function stored_column( int $post_id, string $column ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table name and a column name fixed by the test; the ID is prepared.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT $column FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	}

	/**
	 * A control for the slug guard: a live post given a slug another live post uses gets core's suffix when core's read works.
	 */
	public function test_control_a_live_slug_change_to_a_taken_slug_gets_the_suffix_when_core_read_works(): void {
		$this->published( 'dupe-target' );
		$mine = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'my-own-slug',
			)
		);
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'dupe-target',
			)
		);

		$this->assertSame( 'dupe-target-2', (string) get_post( $mine )->post_name );
		$this->assertSame( 'dupe-target-2', $out['slug'] );
	}

	/**
	 * FreshPost::refresh() drops the ID's own entry. Key A holds post B's object, so only the entry under A can make get_post( A )
	 * return B; the refresh must remove it, and the next read goes to the database.
	 */
	public function test_refresh_removes_an_entry_that_holds_another_posts_object(): void {
		$a = $this->published( 'Refresh A' );
		$b = $this->published( 'Refresh B' );
		$this->poison( $a, 'posts', get_post( $b ) );
		$this->assertSame( $b, (int) get_post( $a )->ID, 'The fault: key A returns post B before the refresh.' );

		$this->assertTrue( FreshPost::refresh( array( $a ) ) );

		$this->assertSame( $a, (int) get_post( $a )->ID, 'After the refresh, get_post() of the ID is the ID asked for.' );
		$this->assertSame( 'Refresh A', get_post( $a )->post_title );
		$this->assertSame( 'Refresh B', get_post( $b )->post_title, 'The other post is not changed.' );
	}

	/**
	 * Control for the refresh: an entry that holds the ID's own object is dropped and reloaded.
	 */
	public function test_control_refresh_reloads_an_entry_that_holds_the_same_post(): void {
		$a = $this->published( 'Own entry' );
		$this->poison( $a, 'posts', $this->copy_with( $a, 'post_title', 'Stale copy' ) );

		$this->assertTrue( FreshPost::refresh( array( $a ) ) );

		$this->assertSame( 'Own entry', get_post( $a )->post_title );
	}

	/**
	 * Update-post reads the stored row before it decides what changes. The read is blanked only when it is made by execute(), so
	 * the fault reaches the one read that must be confirmed. The call must be refused and nothing written.
	 */
	public function test_an_update_whose_stored_row_cannot_be_read_before_the_change_is_refused(): void {
		$post = $this->published( 'Before change' );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$this->blank_reads_from( 'steadhand:post_row', UpdatePost::class, 'execute' );
		$result  = $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'    => $post,
				'title' => 'After change',
			)
		);
		$blanked = $this->blanked;
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the read before the change.' );
		$this->assertTrue( $result['isError'], 'A row that cannot be confirmed is refused.' );
		$this->assertSame( 'Before change', $this->stored_column( $post, 'post_title' ), 'Nothing is written.' );
	}

	/**
	 * Control for the read before the change: with the row readable, the same call changes the title.
	 */
	public function test_control_an_update_with_a_readable_row_changes_the_title(): void {
		$post = $this->published( 'Before change' );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $post,
				'title' => 'After change',
			)
		);

		$this->assertTrue( $out['changed'] );
		$this->assertSame( 'After change', $this->stored_column( $post, 'post_title' ) );
	}

	/**
	 * A post whose stored row cannot be confirmed is refused by update-post before any write. The failed read is not taken for a site that
	 * keeps too few revisions: the call changes nothing, saves no revision and gives no revision warning. The undo paths still use
	 * keeps_enough_revisions() directly, and a row that cannot be read is still not counted there.
	 */
	public function test_a_post_whose_row_cannot_be_read_does_not_count_as_keeping_enough_revisions(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );
		$this->on( 'wp_revisions_to_keep', static fn(): int => 5, 10, 2 );

		$post = $this->published( 'Revisions' );
		$this->blank_reads_from( 'steadhand:post_check', UpdatePost::class, 'keeps_enough_revisions' );
		$kept    = UpdatePost::keeps_enough_revisions( $post );
		$blanked = $this->blanked;
		$this->stop_blanking();

		$this->assertFalse( $kept, 'A row that cannot be confirmed does not count as keeping enough revisions.' );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened.' );
		$this->assertTrue( UpdatePost::keeps_enough_revisions( $post ), 'Control: the same post keeps enough revisions when its row reads.' );

		// Control: a healthy call on a second post changes it and saves a revision.
		$control = $this->published( 'Control' );
		$healthy = $this->tool_result(
			'steadhand-update-post',
			array(
				'id'    => $control,
				'title' => 'Changed',
			)
		);
		$this->assertFalse( $healthy['isError'], 'Control: a healthy call changes the post.' );
		$this->assertNotSame( array(), $this->revision_ids( $control ), 'Control: a healthy call saves a revision.' );

		// The fault is in the confirmation the write path makes before the revision check. The call is refused, and nothing is written.
		$before    = $this->published( 'Before' );
		$revisions = $this->revision_ids( $before );
		$this->blank_reads_from( 'steadhand:post_check', UpdatePost::class, 'snapshot' );
		$result  = $this->tool_result(
			'steadhand-update-post',
			array(
				'id'    => $before,
				'title' => 'After',
			)
		);
		$refused = $this->blanked;
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $refused, 'The fault must really have happened in the revision check\'s confirmation.' );
		$this->assertTrue( $result['isError'], 'A post whose row cannot be confirmed is refused.' );
		$this->assertStringNotContainsString( 'too few revisions', (string) ( $result['content'][0]['text'] ?? '' ) );
		$this->assertSame( 'Before', $this->stored_column( $before, 'post_title' ), 'The title is not written.' );
		$this->assertSame( $revisions, $this->revision_ids( $before ), 'No revision is saved.' );
	}

	/**
	 * The template check reads the post through the confirmed row. A post whose row cannot be read is refused with the generic
	 * refusal, and the template refusal is not given on an unconfirmed object.
	 */
	public function test_the_template_check_refuses_an_unconfirmed_post_with_the_generic_refusal(): void {
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $page, '_wp_page_template', 'steadhand-missing-template.php' );

		$control = UpdatePost::refuse_before_write( $page );
		$this->assertWPError( $control );
		$this->assertSame( 'steadhand_refused_invalid_template', $control->get_error_code(), 'Control: the template is missing.' );

		$this->blank_reads_from( 'steadhand:post_check', UpdatePost::class, 'refuse_before_write' );
		$refusal = UpdatePost::refuse_before_write( $page );
		$blanked = $this->blanked;
		$this->stop_blanking();

		$this->assertWPError( $refusal );
		$this->assertSame( 'steadhand_forbidden', $refusal->get_error_code(), 'A row that cannot be confirmed gets the generic refusal.' );
		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened.' );
	}

	/**
	 * The stored_differs() check compares what was sent with the stored row. A cache entry that holds the sent value does not hide a
	 * difference from the row.
	 */
	public function test_stored_differs_is_not_hidden_by_a_cache_entry_that_holds_the_sent_title(): void {
		$post = $this->published( 'Stored title' );
		$this->poison( $post, 'posts', $this->copy_with( $post, 'post_title', 'Sent title' ) );
		$this->assertSame( 'Sent title', get_post( $post )->post_title, 'The fault: the cache entry holds the sent title.' );

		$this->assertTrue( PostWriter::stored_differs( $post, array( 'post_title' => 'Sent title' ) ), 'The row holds another title, so it differs.' );

		$this->clear_faults();
		$this->assertFalse( PostWriter::stored_differs( $post, array( 'post_title' => 'Stored title' ) ), 'Control: the stored title is the one stored.' );
		$this->assertTrue( PostWriter::stored_differs( $post, array( 'post_title' => 'Sent title' ) ) );
	}

	/**
	 * A save that sends only the title keeps the stored excerpt, although the cached object holds another excerpt. The save merges
	 * from the stored row, because the write reads it fresh and confirmed first.
	 */
	public function test_an_update_of_only_the_title_keeps_the_stored_excerpt_when_the_cached_excerpt_is_wrong(): void {
		$post = $this->published( 'Title before', 'Stored excerpt' );
		$this->poison( $post, 'posts', $this->copy_with( $post, 'post_excerpt', 'Cached excerpt' ) );
		$this->assertSame( 'Cached excerpt', get_post( $post )->post_excerpt, 'The fault: the cache entry holds another excerpt.' );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $post,
				'title' => 'Title after',
			)
		);
		$this->clear_faults();

		$this->assertSame( 'Stored excerpt', $this->stored_column( $post, 'post_excerpt' ), 'The stored excerpt is not replaced by the cached one.' );
		$this->assertSame( 'Title after', $this->stored_column( $post, 'post_title' ) );
		$this->assertSame( 'Title after', $out['title'] );
	}

	/**
	 * A user with no roles whose stored map holds the agent role is a locked agent (Lockdown refuses it). The capability mapping
	 * gives it no answer of core's, so an author who could edit its own draft with the map's edit_posts cannot.
	 */
	public function test_a_locked_user_with_no_roles_gets_no_post_capability_from_core(): void {
		// Inside the probe the agent role is unregistered, so WP_User finds no role for the stored key: the user has no roles, but
		// its stored map holds the agent role, and Lockdown treats that user as locked. The probe's own agent is not affected, and the
		// role is registered again before the probe returns.
		$role = wp_roles()->roles[ Roles::ROLE ] ?? null;
		$this->assertIsArray( $role, 'The agent role must be registered before the test.' );

		$user  = $this->user_with_caps(
			array(
				Roles::ROLE  => true,
				'edit_posts' => true,
			)
		);
		$post  = $this->draft_by( $user );
		$agent = $this->act_as_agent();

		$locked = $this->inside(
			self::UPDATE_ABILITY,
			function () use ( $user, $post, $role ): bool {
				remove_role( Roles::ROLE );
				try {
					$this->assertSame( array(), ( new \WP_User( $user ) )->roles, 'Fault: the user has no role.' );

					return $this->may_edit_as( $user, $post );
				} finally {
					add_role( Roles::ROLE, $role['name'], $role['capabilities'] );
					// The user objects read while the role was missing are cached without it, so they are read again.
					clean_user_cache( $user );
					clean_user_cache( get_current_user_id() );
				}
			},
			true
		);
		// wp_set_current_user() keeps the object it has for the same ID, so the user is cleared first.
		wp_set_current_user( 0 );
		wp_set_current_user( $agent );
		$this->assertFalse( (bool) $locked, 'A locked user is not given edit_post by core.' );

		// Control: without the agent key the same user is a healthy non-agent, and core's answer stands.
		update_user_meta( $user, $this->caps_key(), array( 'edit_posts' => true ) );
		clean_user_cache( $user );
		$healthy = $this->inside( self::UPDATE_ABILITY, fn(): bool => $this->may_edit_as( $user, $post ), true );
		// wp_set_current_user() keeps the object it has for the same ID, so the user is cleared first.
		wp_set_current_user( 0 );
		wp_set_current_user( $agent );
		$this->assertTrue( (bool) $healthy, 'Control: a healthy non-agent keeps core\'s answer.' );
	}

	/**
	 * Control for the mapping: a healthy non-agent with a role keeps core's answer for its own draft.
	 */
	public function test_control_a_healthy_non_agent_keeps_core_answer_for_its_own_draft(): void {
		$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$post  = $this->draft_by( $user );
		$agent = $this->act_as_agent();

		$answer = $this->inside( self::UPDATE_ABILITY, fn(): bool => $this->may_edit_as( $user, $post ), true );
		wp_set_current_user( $agent );

		$this->assertTrue( (bool) $answer, 'Core lets an editor edit its own draft, and Steadhand does not change that.' );
	}

	/**
	 * A user with no roles whose stored map cannot be read is a locked agent too: a map that cannot be read is not taken for a
	 * healthy non-agent. The fault reaches only the map read of the check.
	 */
	public function test_a_user_whose_stored_map_cannot_be_read_is_refused_the_post_capability(): void {
		$user  = $this->user_with_caps( array( 'edit_posts' => true ) );
		$post  = $this->draft_by( $user );
		$agent = $this->act_as_agent();

		$probe = $this->inside(
			self::UPDATE_ABILITY,
			function () use ( $user, $post ): array {
				$control = $this->may_edit_as( $user, $post );

				$this->blank_reads_from( 'steadhand:agent_maps', Agents::class, 'stored_agent_role', 'rows' );
				$refused = $this->may_edit_as( $user, $post );
				$blanked = $this->blanked;
				$this->stop_blanking();

				return array(
					'control' => $control,
					'refused' => $refused,
					'blanked' => $blanked,
				);
			},
			true
		);
		wp_set_current_user( $agent );

		$this->assertTrue( $probe['control'], 'Control: with the map readable, core lets the author edit its own draft.' );
		$this->assertFalse( $probe['refused'], 'A map that cannot be read locks the user, so core\'s answer is not given.' );
		$this->assertGreaterThan( 0, $probe['blanked'], 'The fault must really have happened.' );
	}

	/**
	 * The user's meta key for its capability map on this site.
	 */
	private function caps_key(): string {
		global $wpdb;

		return $wpdb->prefix . 'capabilities';
	}

	/**
	 * A user with the given capability map and no roles.
	 *
	 * @param array<string, bool> $caps Capability map.
	 */
	private function user_with_caps( array $caps ): int {
		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$user->set_role( '' );
		update_user_meta( $user->ID, $this->caps_key(), $caps );
		clean_user_cache( $user->ID );

		return (int) $user->ID;
	}

	/**
	 * A draft post by the given author.
	 *
	 * @param int $author Author ID.
	 */
	private function draft_by( int $author ): int {
		return (int) self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);
	}

	/**
	 * Whether the given user may edit the post, asked as that user from inside a call.
	 *
	 * @param int $user User ID.
	 * @param int $post Post ID.
	 */
	private function may_edit_as( int $user, int $post ): bool {
		$previous = get_current_user_id();
		wp_set_current_user( $user );
		$answer = current_user_can( 'edit_post', $post );
		wp_set_current_user( $previous );

		return $answer;
	}
}
