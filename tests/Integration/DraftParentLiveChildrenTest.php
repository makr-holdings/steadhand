<?php
/**
 * A draft or pending page with a published child must not move that child's address (SPEC section 5).
 *
 * A child page's URL contains the slugs of all its ancestors, whatever their status. So changing the slug of a draft parent, trashing
 * it or restoring it would move the URL of every live descendant. A draft-only agent may edit such a parent, so the write is refused
 * unless the caller may write live posts. The rule is in PostWriter, and the abilities refuse early with the same answer.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\CreatePost;
use Steadhand\Admin\UndoEntry;
use Steadhand\Capabilities;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Pipeline\Pipeline;
use Steadhand\Pipeline\PostWriter;

/**
 * Covers update-post, trash-post, restore-post and the writer, with pretty permalinks and pages. The negative cases come first.
 */
final class DraftParentLiveChildrenTest extends TrashTestCase {

	private const UPDATE_TOOL = 'steadhand-update-post';
	private const UNDO_TOOL   = 'steadhand-undo-change';

	/** The code and text of the refusal (PostWriter::live_children_refusal()). */
	private const CODE    = 'steadhand_refused_live_children';
	private const REFUSED = 'This page has published child pages. Changing its slug, trashing or restoring it would change their addresses. That needs the publish permission. Nothing was changed.';

	/** The number of posts the descendant walk visits before it refuses (TrashRules::MAX_DESCENDANTS). */
	private const CAP = 1000;

	protected function setUp(): void {
		parent::setUp();

		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Removes the options and the permalink structure the tests set.
	 */
	protected function tearDown(): void {
		delete_option( 'wp_attachment_pages_enabled' );
		delete_option( 'page_on_front' );
		delete_option( 'show_on_front' );
		$this->set_permalink_structure( '' );

		parent::tearDown();
	}

	/**
	 * A page owned by the fixture administrator.
	 *
	 * @param string $status Status.
	 * @param string $slug   Slug.
	 * @param int    $parent_id Parent page ID, or 0.
	 */
	private function page( string $status, string $slug, int $parent_id = 0 ): int {
		return $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => $status,
				'post_name'   => $slug,
				'post_parent' => $parent_id,
			)
		);
	}

	/**
	 * Asserts that a logged-out visitor who asks for $path is served the post $expected: not a 404, and that post is the queried object.
	 *
	 * @param string $path     The path, with a leading and trailing slash.
	 * @param int    $expected The post.
	 */
	private function assert_serves( string $path, int $expected ): void {
		$agent = get_current_user_id();
		wp_set_current_user( 0 );
		$this->go_to( home_url( $path ) );
		wp_set_current_user( $agent );

		$this->assertFalse( is_404(), "A visitor asking for $path must not get a 404." );
		$this->assertSame( $expected, get_queried_object_id(), "A visitor asking for $path must get the child page." );
	}

	/**
	 * Asserts that a logged-out visitor who asks for $path gets a 404.
	 *
	 * @param string $path The path, with a leading and trailing slash.
	 */
	private function assert_not_found( string $path ): void {
		$agent = get_current_user_id();
		wp_set_current_user( 0 );
		$this->go_to( home_url( $path ) );
		wp_set_current_user( $agent );

		$this->assertTrue( is_404(), "A visitor asking for $path must get a 404." );
	}

	/**
	 * Asserts a refusal from an MCP call: its text and its code.
	 *
	 * @param array<string, mixed> $result Tool result.
	 */
	private function assert_refused_over_mcp( array $result ): void {
		$this->assertSame( self::CODE, $this->refusal_code( $result ) );
		$this->assertSame( self::REFUSED, $this->refusal_text( $result ) );
	}

	/**
	 * The ID of the change-log row the agent wrote last.
	 *
	 * @param int $agent Agent user ID.
	 */
	private function last_entry_of( int $agent ): int {
		return (int) $this->latest_row( $agent )['id'];
	}

	// ----------------------------------------------------------------------------------------------------------------------------
	// update-post
	// ----------------------------------------------------------------------------------------------------------------------------

	/**
	 * A draft-only agent cannot change the slug of a draft parent with a published child. The slug and the child's URL stay.
	 */
	public function test_a_draft_only_agent_cannot_change_the_slug_of_a_draft_parent_with_a_published_child(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$agent  = $this->act_as_agent();

		$result = $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $parent,
				'slug' => 'moved-parent',
			)
		);

		$this->assertTrue( $result['isError'] );
		$this->assert_refused_over_mcp( $result );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name, 'The parent keeps its slug.' );
		$this->assertSame( 'draft', $this->status_of( $parent ) );
		$this->assert_serves( '/draft-parent/kid/', $child );
		$this->assert_not_found( '/moved-parent/kid/' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'], 'The refusal is logged as blocked, as a protected page is.' );
	}

	/**
	 * A pending parent is refused in the same way.
	 */
	public function test_a_pending_parent_with_a_published_child_cannot_change_its_slug(): void {
		// Core keeps a pending page's slug only for an author who may publish, so the fixture is made by the administrator.
		wp_set_current_user( $this->admin_id() );
		$parent = $this->page( 'pending', 'pending-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$result = $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $parent,
				'slug' => 'moved-parent',
			)
		);

		$this->assert_refused_over_mcp( $result );
		$this->assertSame( 'pending-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/pending-parent/kid/', $child );
	}

	/**
	 * A grandchild that is published refuses the slug change of a draft grandparent, through a draft child.
	 */
	public function test_a_published_grandchild_refuses_the_slug_change_of_a_draft_grandparent(): void {
		$grand = $this->page( 'draft', 'grand' );
		$kid   = $this->page( 'draft', 'kid', $grand );
		$child = $this->page( 'publish', 'grandkid', $kid );
		$this->act_as_agent();

		$result = $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $grand,
				'slug' => 'moved-grand',
			)
		);

		$this->assert_refused_over_mcp( $result );
		$this->assertSame( 'grand', (string) get_post( $grand )->post_name );
		$this->assert_serves( '/grand/kid/grandkid/', $child );
	}

	/**
	 * A scheduled child and a private child each refuse the slug change.
	 */
	public function test_a_scheduled_child_refuses_the_slug_change_of_its_draft_parent(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->admin_post(
			array(
				'post_type'     => 'page',
				'post_status'   => 'future',
				'post_name'     => 'later',
				'post_parent'   => $parent,
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->act_as_agent();

		$this->assert_refused_over_mcp(
			$this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-parent',
				)
			)
		);
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
	}

	/**
	 * A private child refuses the slug change of its draft parent.
	 */
	public function test_a_private_child_refuses_the_slug_change_of_its_draft_parent(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'private', 'hidden', $parent );
		$this->act_as_agent();

		$this->assert_refused_over_mcp(
			$this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-parent',
				)
			)
		);
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
	}

	/**
	 * Children that are not live do not count: a draft, a pending page and a trashed page each leave the slug change allowed.
	 */
	public function test_children_that_are_not_live_do_not_block_a_slug_change(): void {
		$this->act_as_agent();

		$parent = $this->page( 'draft', 'parent-a' );
		$this->page( 'draft', 'kid-a', $parent );
		$this->assertSame(
			'moved-a',
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-a',
				)
			)['slug']
		);

		$parent = $this->page( 'draft', 'parent-b' );
		$this->page( 'pending', 'kid-b', $parent );
		$this->assertSame(
			'moved-b',
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-b',
				)
			)['slug']
		);

		$parent  = $this->page( 'draft', 'parent-c' );
		$trashed = $this->page( 'trash', 'kid-c', $parent );
		$this->assertSame( 'trash', $this->status_of( $trashed ) );
		$this->assertSame(
			'moved-c',
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-c',
				)
			)['slug']
		);
	}

	/**
	 * Changing the title, the content or the excerpt of a draft parent with a live child stays allowed, and so does sending its own slug.
	 */
	public function test_text_changes_and_the_same_slug_stay_allowed_for_a_draft_parent_with_a_live_child(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'      => $parent,
				'title'   => 'New title',
				'content' => 'New content',
				'excerpt' => 'New excerpt',
			)
		);
		$this->assertTrue( $out['changed'] );
		$this->assertSame( 'New title', (string) get_post( $parent )->post_title );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $parent,
				'slug'  => 'draft-parent',
				'title' => 'Newer title',
			)
		);
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assertSame( 'Newer title', (string) get_post( $parent )->post_title );

		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * A post of a type that is not hierarchical is not affected, even with a published post under it.
	 */
	public function test_a_non_hierarchical_post_with_a_published_child_can_change_its_slug(): void {
		$parent = $this->admin_post(
			array(
				'post_type'   => 'post',
				'post_status' => 'draft',
				'post_name'   => 'draft-post',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_name'   => 'child-post',
				'post_parent' => $parent,
			)
		);
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $parent,
				'slug' => 'moved-post',
			)
		);

		$this->assertSame( 'moved-post', $out['slug'] );
	}

	/**
	 * A slug change that would move a child's address is granted to an agent that holds steadhand_publish, and the child's URL moves.
	 * This is the granted behaviour: an agent that may publish may move a live address.
	 */
	public function test_an_agent_with_steadhand_publish_may_change_the_slug_and_the_child_moves(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $parent,
				'slug' => 'moved-parent',
			)
		);

		$this->assertSame( 'moved-parent', $out['slug'] );
		$this->assert_not_found( '/draft-parent/kid/' );
		$this->assert_serves( '/moved-parent/kid/', $child );
	}

	/**
	 * An attachment under a draft page does not block a slug change while attachment pages are off, because its file URL does not
	 * depend on the parent. With attachment pages on, its page URL is built from the parent's permalink, so it blocks the change.
	 */
	public function test_an_attachment_blocks_the_slug_change_only_while_attachment_pages_are_on(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		wp_insert_attachment(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'application/pdf',
				'post_title'     => 'Spec',
				'post_author'    => $this->admin_id(),
				'post_parent'    => $parent,
			),
			false,
			$parent
		);
		$this->act_as_agent();

		update_option( 'wp_attachment_pages_enabled', '0' );
		$this->assertSame(
			'moved-off',
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-off',
				)
			)['slug']
		);

		update_option( 'wp_attachment_pages_enabled', '1' );
		$this->assert_refused_over_mcp(
			$this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-on',
				)
			)
		);
		$this->assertSame( 'moved-off', (string) get_post( $parent )->post_name );
	}

	/**
	 * A tree with more descendants than the walk visits is refused, even when none of them is live.
	 */
	public function test_a_tree_larger_than_the_walk_limit_is_refused(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		for ( $i = 1; $i <= self::CAP + 1; $i++ ) {
			self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => 'draft',
					'post_parent' => $parent,
					'post_author' => $this->admin_id(),
				)
			);
		}
		$this->act_as_agent();

		$this->assert_refused_over_mcp(
			$this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-parent',
				)
			)
		);
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
	}

	/**
	 * A refused slug change saves no revision, so the call leaves no trace on the post.
	 */
	public function test_a_refused_slug_change_saves_no_revision_and_changes_no_field(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();
		$before    = $this->row( $parent );
		$revisions = $this->revision_ids( $parent );

		$this->assert_refused_over_mcp(
			$this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $parent,
					'slug' => 'moved-parent',
				)
			)
		);

		$this->assertSame( $before, $this->row( $parent ) );
		$this->assertSame( $revisions, $this->revision_ids( $parent ) );
	}

	// ----------------------------------------------------------------------------------------------------------------------
	// trash-post
	// ----------------------------------------------------------------------------------------------------------------------------

	/**
	 * A draft-only agent that holds steadhand_trash cannot trash a draft parent with a published child. The parent stays a draft
	 * with its slug, and the child's URL stays.
	 */
	public function test_trash_of_a_draft_parent_with_a_published_child_is_refused(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$agent  = $this->act_as_agent( array( Capabilities::TRASH => true ) );

		$result = $this->tool_result( self::TRASH_TOOL, array( 'id' => $parent ) );

		$this->assert_refused_over_mcp( $result );
		$this->assertSame( 'draft', $this->status_of( $parent ) );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );
	}

	/**
	 * The writer refuses the trash on its own, with the caller's check passing, and nothing is written.
	 */
	public function test_the_writer_refuses_a_trash_of_a_draft_parent_with_a_published_child(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$before = $this->state( $parent );

		$result = $this->in_write( static fn(): mixed => PostWriter::trash( $parent, static fn(): bool => true ), Capabilities::TRASH );

		$this->assert_refused( $result, self::CODE, self::REFUSED );
		$this->assertSame( $before, $this->state( $parent ) );
	}

	// ----------------------------------------------------------------------------------------------------------------------------
	// restore-post
	// ----------------------------------------------------------------------------------------------------------------------------

	/**
	 * The agent trashes its draft parent while it has no children. An administrator then publishes a child under the trashed page.
	 * The agent's restore would put the slug back and move the child's address, so it is refused. The child's URL is unchanged.
	 */
	public function test_restore_of_the_agents_own_trash_with_a_published_child_is_refused(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->assertSame( 'draft', $this->status_of( $parent ) );
		$this->assertIsArray( $this->trash( $parent ), 'The agent trashes the childless draft parent.' );

		$child  = $this->page( 'publish', 'kid', $parent );
		$before = get_permalink( $child );
		$state  = $this->state( $parent );

		$result = $this->restore( $parent );

		$this->assert_refused( $result, self::CODE, self::REFUSED );
		$this->assertSame( 'trash', $this->status_of( $parent ) );
		$this->assertSame( $state, $this->state( $parent ) );
		$this->assertSame( $before, get_permalink( $child ), 'The child keeps its address.' );
		$this->assert_serves( '/draft-parent__trashed/kid/', $child );
	}

	/**
	 * The writer refuses the restore on its own, with the caller's check passing, and nothing is written.
	 */
	public function test_the_writer_refuses_a_restore_with_a_published_child(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->trash( $parent );
		$this->page( 'publish', 'kid', $parent );
		$before = $this->state( $parent );

		$result = $this->in_write(
			static fn(): mixed => PostWriter::untrash( $parent, 'draft', static fn(): bool => true ),
			Capabilities::TRASH
		);

		$this->assert_refused( $result, self::CODE, self::REFUSED );
		$this->assertSame( $before, $this->state( $parent ) );
	}

	// ----------------------------------------------------------------------------------------------------------------------
	// the writer, directly
	// ----------------------------------------------------------------------------------------------------------------------

	/**
	 * The writer refuses a slug change with the caller's check passing, so no ability can skip the rule.
	 */
	public function test_the_writer_refuses_a_slug_change_with_the_caller_check_passing(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();
		$before = $this->state( $parent );

		$result = $this->in_write(
			static fn(): mixed => PostWriter::update( $parent, array( 'post_name' => 'moved-parent' ), static fn(): bool => true )
		);

		$this->assert_refused( $result, self::CODE, self::REFUSED );
		$this->assertSame( $before, $this->state( $parent ) );
	}

	/**
	 * The writer lets a text-only update through, so the rule is about the slug only.
	 */
	public function test_the_writer_allows_a_text_only_update_of_the_same_parent(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$result = $this->in_write(
			static fn(): mixed => PostWriter::update( $parent, array( 'post_title' => 'Writer title' ), static fn(): bool => true )
		);

		$this->assertSame( $parent, $result );
		$this->assertSame( 'Writer title', (string) get_post( $parent )->post_title );
	}

	// ----------------------------------------------------------------------------------------------------------------------
	// the change log
	// ----------------------------------------------------------------------------------------------------------------------

	/**
	 * The refusal is logged with the same result as a protected page's refusal (blocked, from the object check).
	 */
	public function test_the_refusal_is_logged_with_the_same_result_as_a_protected_page_refusal(): void {
		$front = $this->page( 'draft', 'front-page' );
		$child = $this->page( 'publish', 'kid', $front );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		$agent = $this->act_as_agent( array( Capabilities::TRASH => true ) );

		$this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $front,
				'slug' => 'moved-front',
			)
		);
		$this->assertSame( Entry::RESULT_BLOCKED, $this->latest_row( $agent )['result'] );

		// Trashing the front page is refused by the protected-page rule, which is logged the same way.
		$this->assertSame( 'steadhand_refused_protected_page', $this->refusal_code( $this->tool_result( self::TRASH_TOOL, array( 'id' => $front ) ) ) );
		$this->assertSame( Entry::RESULT_BLOCKED, $this->latest_row( $agent )['result'] );
		$this->assertSame( 'front-page', (string) get_post( $front )->post_name );
		$this->assert_serves( '/front-page/kid/', $child );
	}

	// ----------------------------------------------------------------------------------------------------------------------
	// undo
	// ----------------------------------------------------------------------------------------------------------------------

	/**
	 * A change that sets a slug is never undoable (UpdatePost marks it undoable only when it sets no status, slug or date), so undo-change
	 * refuses an agent's slug change even when the child came after it. Undo writes the title, content and excerpt only, so it could not
	 * move a slug either way. The refusal is the existing "not undoable" one, and nothing changes.
	 */
	public function test_undo_of_a_slug_change_is_refused_as_not_undoable_and_moves_no_address(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$agent  = $this->act_as_agent();
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $parent,
				'slug'  => 'moved-parent',
				'title' => 'Agent title',
			)
		);
		$entry = $this->last_entry_of( $agent );

		$child      = $this->page( 'publish', 'kid', $parent );
		$before_url = get_permalink( $child );

		$result = $this->tool_result( self::UNDO_TOOL, array( 'id' => $entry ) );

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'Steadhand cannot undo this change', $this->refusal_text( $result ) );
		$this->assertSame( 'moved-parent', (string) get_post( $parent )->post_name );
		$this->assertSame( 'Agent title', (string) get_post( $parent )->post_title );
		$this->assertSame( $before_url, get_permalink( $child ) );
		$this->assert_serves( '/moved-parent/kid/', $child );
	}

	/**
	 * A text-only change is undone with a live child, as before.
	 */
	public function test_undo_of_a_text_change_with_a_live_child_is_allowed(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$agent  = $this->act_as_agent();
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $parent,
				'title' => 'Agent title',
			)
		);
		$entry = $this->last_entry_of( $agent );
		$child = $this->page( 'publish', 'kid', $parent );

		$this->output_of( self::UNDO_TOOL, array( 'id' => $entry ) );

		$this->assertSame( 'Fixture post', (string) get_post( $parent )->post_title );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * The administrator's undo of a text-only change is allowed, with the child live. The administrator's undo of a slug change is refused
	 * with the same not-undoable refusal, and nothing changes.
	 */
	public function test_the_administrators_undo_is_allowed_for_text_and_refused_for_a_slug_change(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$agent  = $this->act_as_agent();
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $parent,
				'title' => 'Agent title',
			)
		);
		$text_entry = $this->last_entry_of( $agent );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $parent,
				'slug' => 'moved-parent',
			)
		);
		$slug_entry = $this->last_entry_of( $agent );
		$child      = $this->page( 'publish', 'kid', $parent );
		$pipeline   = new Pipeline( new DbLogger() );

		wp_set_current_user( $this->admin_id() );

		$slug = $pipeline->run_admin( new UndoEntry( new DbLogger() ), array( 'id' => $slug_entry ) );
		$this->assertWPError( $slug );
		$this->assertSame( 'steadhand_refused_not_undoable', $slug->get_error_code() );
		$this->assertSame( 'moved-parent', (string) get_post( $parent )->post_name );

		$text = $pipeline->run_admin( new UndoEntry( new DbLogger() ), array( 'id' => $text_entry ) );
		$this->assertIsArray( $text, 'The administrator may undo a text-only change with a live child.' );
		$this->assertSame( 'Fixture post', (string) get_post( $parent )->post_title );
		$this->assert_serves( '/moved-parent/kid/', $child );
	}

	// ----------------------------------------------------------------------------------------------------------------------
	// create-post
	// ----------------------------------------------------------------------------------------------------------------------

	/**
	 * Create-post cannot set a parent, so an agent cannot create a page under a parent. A parent sent is refused by the schema.
	 */
	public function test_create_post_cannot_set_a_parent(): void {
		$parent = $this->page( 'publish', 'live-parent' );
		$this->act_as_agent();
		$count = $this->post_row_count();

		$properties = ( new CreatePost() )->input_schema()['properties'];
		$this->assertArrayNotHasKey( 'post_parent', $properties );
		$this->assertArrayNotHasKey( 'parent', $properties );

		$result = $this->execute_ability(
			'steadhand/create-post',
			array(
				'title'       => 'Child',
				'content'     => 'Text',
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( $count, $this->post_row_count() );
		$this->assertSame( 0, (int) get_post( $parent )->post_parent );
	}
}
