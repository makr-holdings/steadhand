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
use Steadhand\Pipeline\TrashRules;

/**
 * Covers update-post, trash-post, restore-post and the writer, with pretty permalinks and pages. The negative cases come first.
 */
final class DraftParentLiveChildrenTest extends TrashTestCase {

	private const UPDATE_TOOL    = 'steadhand-update-post';
	private const UNDO_TOOL      = 'steadhand-undo-change';
	private const UPDATE_ABILITY = 'steadhand/update-post';

	/** The code and text of the refusal (PostWriter::live_children_refusal()). */
	private const CODE    = 'steadhand_refused_live_children';
	private const REFUSED = 'This page has child pages that are published, scheduled or private, or that WordPress may publish with a Customizer change. Changing its slug, trashing or restoring it would change their addresses. That needs the publish permission. Nothing was changed.';

	/** The number of posts the descendant walk visits before it refuses (TrashRules::MAX_DESCENDANTS). */
	private const CAP = 1000;

	/** The start of the children query the walk runs (TrashRules::children_rows()). */
	private const CHILDREN_QUERY = 'SELECT ID, post_type, post_status, post_parent FROM';

	protected function setUp(): void {
		parent::setUp();

		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Removes the options and the permalink structure the tests set.
	 */
	protected function tearDown(): void {
		foreach ( array( 'sh-public-child', 'sh-odd-parent' ) as $status ) {
			unset( $GLOBALS['wp_post_statuses'][ $status ] );
		}
		if ( post_type_exists( 'sh_hier_child' ) ) {
			unregister_post_type( 'sh_hier_child' );
		}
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
	 * A draft parent with a live child is refused for every change to a draft-only agent (MetaCaps::is_shown_through_descendants()). An agent
	 * with steadhand_publish may change the title, the content and the excerpt, and may send the post's own slug.
	 */
	public function test_a_publisher_may_change_the_text_and_the_same_slug_of_a_draft_parent_with_a_live_child(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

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
	 * A non-hierarchical post with a published post under it is a draft with a live descendant too, so a draft-only agent needs publish
	 * for it. The rule covers every type: the breadcrumbs of a hierarchical child print a non-hierarchical parent's title as well.
	 */
	public function test_a_publisher_may_change_the_slug_of_a_non_hierarchical_draft_with_a_published_child(): void {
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
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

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

	/**
	 * A publisher agent trashes its own draft parent while a page is published under it, then restores it. The restore lock asks
	 * steadhand_publish on the agent's own trash (PostWriter::restore_locked()), so the restore goes through: the slug comes back and
	 * the child keeps its status, slug and parent. Before the fix the lock asked the native publish_post check, which MetaCaps refuses
	 * for every trashed post, so this restore was always refused.
	 */
	public function test_a_publisher_restores_its_own_trashed_draft_parent_with_a_published_child(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$child_before = (array) get_post( $child );
		$this->assertIsArray( $this->trash( $parent ), 'The publisher trashes its own draft parent.' );

		$result = $this->restore( $parent );

		$this->assertIsArray( $result, 'The publisher restores its own trash, so the restore is not refused.' );
		$this->assertSame( 'draft', $this->status_of( $parent ) );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name, 'The slug comes back.' );
		$this->assert_serves( '/draft-parent/kid/', $child );

		$child_after = (array) get_post( $child );
		foreach ( array( 'post_status', 'post_name', 'post_parent', 'post_title', 'post_modified' ) as $field ) {
			$this->assertSame( $child_before[ $field ], $child_after[ $field ], "The child's $field is unchanged." );
		}
	}

	/**
	 * A publisher agent trashes a published parent with a published child, then restores it: it comes back published, with its slug
	 * and the child's address, and the child is unchanged.
	 */
	public function test_a_publisher_restores_its_own_trashed_published_parent_with_a_published_child(): void {
		$parent = $this->page( 'publish', 'live-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ), 'The publisher trashes its own published parent.' );

		$result = $this->restore( $parent );

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', $result['status'] );
		$this->assertSame( 'publish', $this->status_of( $parent ) );
		$this->assertSame( 'live-parent', (string) get_post( $parent )->post_name );
		$this->assertSame( 'publish', $this->status_of( $child ) );
		$this->assertSame( 'kid', (string) get_post( $child )->post_name );
		$this->assertSame( $parent, (int) get_post( $child )->post_parent );
		$this->assert_serves( '/live-parent/kid/', $child );
	}

	/**
	 * An agent without steadhand_publish trashes its own childless draft page, then an administrator publishes a child under it. The
	 * restore is still refused with the live-children code, over MCP and through the ability, and the page stays in the trash.
	 */
	public function test_a_non_publisher_is_still_refused_the_restore_of_its_own_trash_with_a_published_child(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$agent  = $this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );
		$this->page( 'publish', 'kid', $parent );
		$state = $this->state( $parent );

		$this->assert_refused_over_mcp( $this->tool_result( self::RESTORE_TOOL, array( 'id' => $parent ) ) );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'], 'The MCP refusal is logged as blocked.' );
		$this->assert_refused( $this->restore( $parent ), self::CODE, self::REFUSED );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'], 'The ability refusal is logged as blocked.' );
		$this->assertSame( 'trash', $this->status_of( $parent ) );
		$this->assertSame( $state, $this->state( $parent ), 'The refused restores change nothing.' );
	}

	/**
	 * A publisher trashes a draft parent with a published child, then loses steadhand_publish before the restore. The restore is refused
	 * with the live-children code, and the page stays in the trash.
	 */
	public function test_losing_steadhand_publish_between_trash_and_restore_refuses_the_restore(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'publish', 'kid', $parent );
		$agent = $this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );

		get_userdata( $agent )->add_cap( Capabilities::PUBLISH, false );
		wp_set_current_user( 0 );
		wp_set_current_user( $agent );
		$state = $this->state( $parent );

		$this->assert_refused( $this->restore( $parent ), self::CODE, self::REFUSED );
		$this->assertSame( 'trash', $this->status_of( $parent ) );
		$this->assertSame( $state, $this->state( $parent ) );
	}

	/**
	 * Makes Steadhand's slug check unable to verify a slug, for every call until the filter is removed: each wp_unique_post_slug() call
	 * removes every filter on that hook, which takes Steadhand's recorder of core's answers with it, so the answer is unverified. That is
	 * a plugin that strips the slug filters, and it is the same outcome as a failed read of the posts table for the check. The filter
	 * puts itself back, so the strip lasts across the pre-write check and the write. Call remove_all_filters( 'wp_unique_post_slug' ) to end it.
	 */
	private function strip_slug_checks(): void {
		$strip = static function ( string $slug ) use ( &$strip ): string {
			remove_all_filters( 'wp_unique_post_slug' );
			add_filter( 'wp_unique_post_slug', $strip, 1, 4 );

			return $slug;
		};
		$this->on( 'wp_unique_post_slug', $strip, 1, 4 );
	}

	/**
	 * A publisher restores a draft parent with a published child while the slug check cannot be verified. Keeping the slug would need
	 * that check, so the restore would leave the page with no slug and break the child's address. It is refused before anything is
	 * written: the page stays in the trash with its markers, the child's address is unchanged, and a second restore with working reads
	 * succeeds.
	 */
	public function test_a_publisher_restore_with_a_live_child_whose_slug_cannot_be_checked_is_refused_and_nothing_is_written(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$agent  = $this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );
		$state  = $this->state( $parent );
		$before = get_permalink( $child );

		$this->strip_slug_checks();
		$this->assert_refused( $this->restore( $parent ), 'steadhand_update_failed' );
		$this->assertSame( 'error', $this->latest_row( $agent )['result'], 'The pre-check refusal is logged as error.' );

		$this->assertSame( 'trash', $this->status_of( $parent ) );
		$this->assertSame( $state, $this->state( $parent ), 'The refused restore changes no field and keeps the trash markers.' );
		$this->assertSame( $before, get_permalink( $child ), 'The child keeps its address.' );

		remove_all_filters( 'wp_unique_post_slug' );
		$result = $this->restore( $parent );
		$this->assertIsArray( $result, 'With the check working again, the same restore succeeds.' );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * Control: the same unverifiable slug on a page with no live child keeps the existing behaviour. The restore goes through, the
	 * page comes back with no slug, and the warning says so.
	 */
	public function test_a_publisher_restore_with_no_live_child_and_an_unverifiable_slug_keeps_the_existing_empty_slug_warning(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );

		$this->strip_slug_checks();
		$result = $this->restore( $parent );
		remove_all_filters( 'wp_unique_post_slug' );

		$this->assertIsArray( $result );
		$this->assertSame( '', $result['slug'] );
		clean_post_cache( $parent );
		$this->assertSame( '', (string) get_post( $parent )->post_name );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertStringContainsString( 'was not kept, so the post has no slug', $result['warnings'][0] );
	}

	/**
	 * A publisher restores a draft parent with a published child after another page has taken its slug. The restore keeps the rule for a
	 * taken slug: the parent comes back as a draft with the suffixed slug, the call succeeds, and the warning says the slug was saved as
	 * the suffixed one. The child's address follows the parent's new slug; this is the behaviour as it is, not a change to it.
	 */
	public function test_a_publisher_restore_with_a_live_child_whose_slug_was_taken_meanwhile_gets_the_suffixed_slug(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );
		$this->page( 'publish', 'draft-parent' );

		$result = $this->restore( $parent );

		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( 'draft-parent-2', $result['slug'] );
		$this->assertSame( 'draft-parent-2', (string) get_post( $parent )->post_name );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertStringContainsString( 'The slug was saved as', $result['warnings'][0] );
		$this->assertSame( 'publish', $this->status_of( $child ) );
		$this->assertSame( 'kid', (string) get_post( $child )->post_name, 'The child itself is unchanged.' );
	}

	/**
	 * A publisher cannot restore a page with a live child that someone else trashed. The own-trash check refuses it with the generic
	 * refusal, and the page stays in the trash. The writer refuses it the same way.
	 */
	public function test_a_publisher_cannot_restore_a_page_with_a_live_child_that_someone_else_trashed(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'publish', 'kid', $parent );
		wp_set_current_user( $this->admin_id() );
		wp_trash_post( $parent );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$state = $this->state( $parent );

		$this->assert_generic( $this->restore( $parent ) );
		$this->assert_generic(
			$this->in_write( static fn(): mixed => PostWriter::untrash( $parent, 'draft', static fn(): bool => true ), Capabilities::TRASH )
		);
		$this->assertSame( 'trash', $this->status_of( $parent ) );
		$this->assertSame( $state, $this->state( $parent ), 'Nothing changes.' );
	}

	/** The marker of Steadhand's verifying read of the held slug (PostWriter::slug_taken()). */
	private const HELD_READ = '/* steadhand:held_slug */';

	/**
	 * Runs $work and returns how many held-slug reads it made. The reads whose 1-based number is in $blank are blanked by the query
	 * filter: query() returns false at once, with no error, as for an empty statement. Error suppression and $wpdb->last_error are
	 * restored afterwards.
	 *
	 * @param int[]    $blank Numbers of the reads to blank.
	 * @param callable $work  The code to run.
	 * @return int
	 */
	private function count_held_reads( array $blank, callable $work ): int {
		global $wpdb;

		$previous_error    = $wpdb->last_error;
		$previous_suppress = $wpdb->suppress_errors( true );
		$seen              = 0;
		$rewrite           = static function ( $query ) use ( $blank, &$seen ) {
			if ( ! str_contains( (string) $query, self::HELD_READ ) ) {
				return $query;
			}

			++$seen;

			return in_array( $seen, $blank, true ) ? '' : $query;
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
	 * The number of held-slug reads one restore makes: the pre-check makes as many as the write does, so the count of a restore that
	 * is not blanked is twice that. A childless control page is restored for the count.
	 *
	 * @return int
	 */
	private function held_reads_per_restore(): int {
		$control = $this->page( 'draft', 'restore-count' );
		$this->assertIsArray( $this->trash( $control ), 'The control is trashed.' );

		$total = $this->count_held_reads( array(), fn() => $this->restore( $control ) );
		$this->assertGreaterThan( 0, $total, 'The restore makes held-slug reads, or the test checks nothing.' );
		$this->assertSame( 0, $total % 2, 'The pre-check and the write make the same number of reads.' );

		return intdiv( $total, 2 );
	}

	/**
	 * Stores an option value in the options table only, so the object cache keeps the value it had (as TrashOptionsFreshTest does).
	 *
	 * @param string $name  Option name.
	 * @param string $value Value.
	 */
	private function stored_behind_cache( string $name, string $value ): void {
		global $wpdb;

		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $value,
				'autoload'     => 'yes',
			)
		);
	}

	/**
	 * A publisher restores a draft parent with a published child, and the slug the write stores is lost: the first held-slug read of the
	 * write is blanked, after the pre-check has passed. The backstop reports steadhand_update_partial. The page is restored as a draft with
	 * no slug, its child is unchanged, and the call is logged with the result the change log gives a partial error.
	 */
	public function test_a_slug_lost_during_the_write_with_a_live_child_is_a_partial_error_and_the_page_stays_restored(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$agent  = $this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );
		$per_restore = $this->held_reads_per_restore();

		$out   = null;
		$count = $this->count_held_reads(
			array( $per_restore + 1 ),
			function () use ( &$out, $parent ): void {
				$out = $this->restore( $parent );
			}
		);

		$this->assertSame( 2 * $per_restore, $count, 'The pre-check and the write both ran.' );
		$this->assert_refused( $out, 'steadhand_update_partial' );
		$this->assertSame( 'draft', $this->status_of( $parent ), 'The page is restored, not put back in the trash.' );
		clean_post_cache( $parent );
		$this->assertSame( '', (string) get_post( $parent )->post_name, 'The page has no slug.' );
		$this->assertSame( 'publish', $this->status_of( $child ) );
		$this->assertSame( 'error', $this->latest_row( $agent )['result'], 'The partial error is logged as error.' );
	}

	/**
	 * A publisher restores a live parent with a published child, and a plugin lowers the restore to pending. The restore's slug is
	 * checked before the write, for the live status it asks for, so the blanked first held-slug read refuses the restore before anything
	 * is written: the page stays in the trash, with its slug and status, and nothing is lowered.
	 */
	public function test_a_live_restore_lowered_to_pending_is_refused_before_the_write_when_its_slug_cannot_be_checked(): void {
		$parent = $this->page( 'publish', 'live-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );
		$trashed_slug = (string) get_post( $parent )->post_name;
		$lowered      = 0;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( $parent, &$lowered ): array {
				if ( (int) ( $postarr['ID'] ?? 0 ) === $parent && 'publish' === ( $data['post_status'] ?? '' ) ) {
					++$lowered;
					$data['post_status'] = 'pending';
				}

				return $data;
			},
			10,
			2
		);

		$out  = null;
		$seen = $this->count_held_reads(
			array( 1 ),
			function () use ( &$out, $parent ): void {
				$out = $this->restore( $parent );
			}
		);

		$this->assertGreaterThan( 0, $seen, 'Control: the blanked read was made.' );
		$this->assert_refused( $out, 'steadhand_refused_slug_unchecked' );
		$this->assertSame( 0, $lowered, 'Nothing was written, so the lowering save never ran.' );
		$this->assertSame( 'trash', $this->status_of( $parent ) );
		clean_post_cache( $parent );
		$this->assertSame( $trashed_slug, (string) get_post( $parent )->post_name, 'The page keeps the slug it had in the trash.' );
		$this->assertSame( 'publish', $this->status_of( $child ) );
	}

	/**
	 * The partial path, kept covered: the restore's own check passes, a plugin lowers the restore to pending, and the held-slug read made
	 * during the write is blanked. The write then loses the slug, and the backstop reports steadhand_update_partial.
	 */
	public function test_a_live_restore_lowered_to_pending_whose_slug_is_lost_during_the_write_is_a_partial_error(): void {
		$parent = $this->page( 'publish', 'live-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( $parent ): array {
				if ( (int) ( $postarr['ID'] ?? 0 ) === $parent && 'publish' === ( $data['post_status'] ?? '' ) ) {
					$data['post_status'] = 'pending';
				}

				return $data;
			},
			10,
			2
		);

		$out  = null;
		$seen = $this->count_held_reads(
			array( 2 ),
			function () use ( &$out, $parent ): void {
				$out = $this->restore( $parent );
			}
		);

		$this->assertGreaterThan( 1, $seen, 'Control: the check and the write both read.' );
		$this->assert_refused( $out, 'steadhand_update_partial' );
		$this->assertSame( 'pending', $this->status_of( $parent ) );
		clean_post_cache( $parent );
		$this->assertSame( '', (string) get_post( $parent )->post_name, 'The page has no slug.' );
		$this->assertSame( 'publish', $this->status_of( $child ) );
	}

	/**
	 * Control for the backstop: a publisher restores a draft page with no child, and the same slug loss happens. Nothing is refused and
	 * nothing is partial: the restore succeeds with no slug, and the warning says so, as it did before the backstop.
	 */
	public function test_a_slug_lost_during_the_write_with_no_live_child_still_succeeds_with_the_warning(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );
		$per_restore = $this->held_reads_per_restore();

		$out = null;
		$this->count_held_reads(
			array( $per_restore + 1 ),
			function () use ( &$out, $parent ): void {
				$out = $this->restore( $parent );
			}
		);

		$this->assertIsArray( $out, 'Without a live child the restore is not partial.' );
		$this->assertSame( '', $out['slug'] );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertStringContainsString( 'was not kept, so the post has no slug', $out['warnings'][0] );
	}

	/**
	 * A publisher's live restore of a published parent with a published child is refused when its slug cannot be verified, as any live
	 * restore is (the slug check runs before the write for a live status). The post stays in the trash with its trash slug, and the
	 * child is untouched. Before the live-status check, this restore went through with the slug it had; that is the case the check now
	 * refuses rather than store unverified.
	 */
	public function test_a_live_restore_with_a_live_child_is_refused_when_the_slug_cannot_be_verified(): void {
		$parent = $this->page( 'publish', 'live-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $parent ) );
		$trashed = get_post( $parent );

		$this->strip_slug_checks();
		$result = $this->restore( $parent );
		remove_all_filters( 'wp_unique_post_slug' );

		$this->assertInstanceOf( \WP_Error::class, $result, 'The live restore is refused.' );
		$this->assertSame( 'steadhand_refused_slug_unchecked', $result->get_error_code() );
		$this->assertSame( 'trash', get_post_status( $parent ) );
		$this->assertSame( $trashed->post_name, get_post( $parent )->post_name, 'The trash slug is unchanged.' );
		$this->assertSame( 'publish', get_post_status( $child ) );
	}

	/**
	 * The pre-check reloads the trash-rule options before its walk. The attachment-pages setting is changed behind the cache: the cache
	 * says it is off, the table says it is on. With it on, the attachment child is live, so the walk refuses the restore. The check is
	 * reached only because the first held-slug read is blanked. Without the reload, the stale value would let the restore through.
	 */
	public function test_the_pre_check_reloads_the_options_before_it_walks(): void {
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
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		update_option( 'wp_attachment_pages_enabled', '0' );
		$this->assertIsArray( $this->trash( $parent ), 'With attachment pages off the attachment is not live, so the trash goes through.' );
		get_option( 'wp_attachment_pages_enabled' );
		$this->stored_behind_cache( 'wp_attachment_pages_enabled', '1' );
		$state = $this->state( $parent );

		$out = null;
		$this->count_held_reads(
			array( 1 ),
			function () use ( &$out, $parent ): void {
				$out = $this->restore( $parent );
			}
		);

		$this->assert_refused( $out, 'steadhand_update_failed' );
		$this->assertSame( $state, $this->state( $parent ), 'The refused restore changes nothing.' );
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
		$agent  = $this->act_as_agent( array( Capabilities::PUBLISH => true ) );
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
	// pending saves: core blanks a pending slug for a caller that may not publish, so the stored slug is pinned
	// ----------------------------------------------------------------------------------------------------------------------

	/**
	 * A paragraph block with the given text.
	 *
	 * @param string $text The text.
	 */
	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * A draft-only agent moves a draft parent with a published child to pending without sending a slug. Core would blank the slug, so
	 * the stored slug is pinned and the child's address stays.
	 */
	public function test_a_pending_save_of_a_draft_parent_with_a_live_child_keeps_its_slug(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $parent,
				'status' => 'pending',
			)
		);

		$this->assertSame( 'pending', $out['status'] );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * Another plugin saves the same page again from save_post during the agent's write, as pending. Core blanks the slug in that
	 * nested save, so the pin must stay armed for the whole write: the slug and the child's address are unchanged afterwards.
	 */
	public function test_a_nested_pending_save_from_a_save_post_listener_keeps_the_slug(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$nested   = false;
		$listener = static function ( int $post_id ) use ( &$nested ): void {
			if ( $nested ) {
				return;
			}
			$nested = true;
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'pending',
				)
			);
		};

		add_action( 'save_post_page', $listener, 10, 1 );
		try {
			$out = $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'    => $parent,
					'title' => 'Renamed parent',
				)
			);
		} finally {
			remove_action( 'save_post_page', $listener, 10 );
		}

		$this->assertTrue( $nested, 'The nested save must have run.' );
		$this->assertSame( 'Renamed parent', $out['title'] );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * A title edit of a pending parent, whose slug an administrator set, keeps the slug and the child's address.
	 */
	public function test_a_title_edit_of_a_pending_parent_keeps_its_slug(): void {
		wp_set_current_user( $this->admin_id() );
		$parent = $this->page( 'pending', 'pending-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $parent,
				'title' => 'Edited title',
			)
		);

		$this->assertSame( 'Edited title', (string) get_post( $parent )->post_title );
		$this->assertSame( 'pending-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/pending-parent/kid/', $child );
	}

	/**
	 * An edit of the blocks of a pending parent keeps the slug and the child's address.
	 */
	public function test_edit_blocks_on_a_pending_parent_keeps_its_slug(): void {
		wp_set_current_user( $this->admin_id() );
		$parent = $this->page( 'pending', 'pending-parent' );
		wp_update_post(
			array(
				'ID'           => $parent,
				'post_content' => self::paragraph( 'One' ) . "\n\n" . self::paragraph( 'Two' ),
			)
		);
		$child = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$this->output_of(
			'steadhand-edit-blocks',
			array(
				'id'         => $parent,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => self::paragraph( 'Changed' ),
					),
				),
			)
		);

		$this->assertStringContainsString( 'Changed', (string) get_post( $parent )->post_content );
		$this->assertSame( 'pending-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/pending-parent/kid/', $child );
	}

	/**
	 * The agent's text undo of a draft parent's title, made before the child existed, runs after the parent is pending and the child is
	 * published. The undo keeps the slug and the child's address.
	 */
	public function test_an_agent_text_undo_on_a_pending_parent_keeps_its_slug(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$agent  = $this->act_as_agent( array( Capabilities::PUBLISH => true ) );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $parent,
				'title' => 'Agent title',
			)
		);
		$entry = $this->last_entry_of( $agent );

		wp_set_current_user( $this->admin_id() );
		wp_update_post(
			array(
				'ID'          => $parent,
				'post_status' => 'pending',
			)
		);
		$child = $this->page( 'publish', 'kid', $parent );
		wp_set_current_user( $agent );

		$this->output_of( self::UNDO_TOOL, array( 'id' => $entry ) );

		$this->assertSame( 'Fixture post', (string) get_post( $parent )->post_title );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * Sending the slug the post already has, with a pending status, succeeds and keeps the slug.
	 */
	public function test_resending_the_stored_slug_with_pending_succeeds_and_keeps_it(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $parent,
				'status' => 'pending',
				'slug'   => 'draft-parent',
			)
		);

		$this->assertSame( 'draft-parent', $out['slug'] );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * A pending status with a different slug is still refused, and nothing changes.
	 */
	public function test_a_different_slug_with_pending_is_still_refused(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$this->assert_refused_over_mcp(
			$this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'     => $parent,
					'status' => 'pending',
					'slug'   => 'moved-parent',
				)
			)
		);
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assertSame( 'draft', $this->status_of( $parent ) );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * A pending save of a draft parent with no live child, that sends no slug, keeps the stored slug. Core would blank it for a caller
	 * who may not publish; SPEC §5 says a call changes only the fields it sends.
	 */
	public function test_a_pending_save_without_a_slug_keeps_the_stored_slug(): void {
		$parent = $this->page( 'draft', 'lonely-parent' );
		$this->act_as_agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $parent,
				'status' => 'pending',
			)
		);

		$this->assertSame( 'pending', $out['status'] );
		$this->assertSame( 'lonely-parent', (string) get_post( $parent )->post_name );
	}

	/**
	 * Negative: a drafts-only agent's pending save that sends no slug does not move or blank the stored slug.
	 */
	public function test_a_drafts_only_agent_cannot_move_or_blank_a_slug_by_saving_without_one(): void {
		$parent = $this->page( 'draft', 'held-slug' );
		$this->act_as_agent();

		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $parent,
				'status' => 'pending',
			)
		);

		$this->assertSame( 'held-slug', (string) get_post( $parent )->post_name );
	}

	// ----------------------------------------------------------------------------------------------------------------------
	// live statuses, trashed nodes, the walk's reads, and the detail
	// ----------------------------------------------------------------------------------------------------------------------

	/**
	 * Registers a public status for one test, removed in tearDown().
	 *
	 * @param string $status The status name.
	 */
	private function register_public_status( string $status ): void {
		register_post_status(
			$status,
			array(
				'label'                     => $status,
				'public'                    => true,
				'internal'                  => false,
				'protected'                 => false,
				'private'                   => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
			)
		);
	}

	/**
	 * A child in a status a plugin registers as public is live, so it refuses the slug change.
	 */
	public function test_a_child_in_a_custom_public_status_refuses_the_slug_change(): void {
		$this->register_public_status( 'sh-public-child' );
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'sh-public-child', 'kid', $parent );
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
	 * A live grandchild below a trashed child refuses the slug change of the draft parent: the walk goes through trashed nodes.
	 */
	public function test_a_live_grandchild_below_a_trashed_child_refuses_the_slug_change(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$kid    = $this->page( 'trash', 'kid', $parent );
		$this->page( 'publish', 'grandkid', $kid );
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
	 * A child that a pre_get_posts filter would hide from WP_Query (a readable-only query) still refuses: the walk reads the table directly.
	 */
	public function test_a_private_child_is_counted_even_when_a_filter_hides_it_from_queries(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'private', 'hidden', $parent );
		$this->on(
			'pre_get_posts',
			static function ( \WP_Query $query ): \WP_Query {
				$query->set( 'perm', 'readable' );

				return $query;
			}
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
	 * A published child of another hierarchical type carries the parent's slug in its address, so it refuses the slug change.
	 */
	public function test_a_child_of_another_hierarchical_type_refuses_the_slug_change(): void {
		register_post_type(
			'sh_hier_child',
			array(
				'public'       => true,
				'hierarchical' => true,
				'map_meta_cap' => true,
				'supports'     => array( 'title', 'page-attributes' ),
			)
		);
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->admin_post(
			array(
				'post_type'   => 'sh_hier_child',
				'post_status' => 'publish',
				'post_name'   => 'other-kid',
				'post_parent' => $parent,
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

		unregister_post_type( 'sh_hier_child' );
	}

	/**
	 * A parent in a status the object check does not accept, with a live child, gets the generic refusal, not the live-children text.
	 */
	public function test_the_live_children_detail_is_given_only_when_that_rule_is_the_reason(): void {
		$this->register_public_status( 'sh-odd-parent' );
		$parent = $this->page( 'sh-odd-parent', 'odd-parent' );
		$this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$result = $this->execute_ability(
			self::UPDATE_ABILITY,
			array(
				'id'   => $parent,
				'slug' => 'moved-parent',
			)
		);

		$this->assert_generic( $result );
		$this->assertSame( 'odd-parent', (string) get_post( $parent )->post_name );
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

	// ----------------------------------------------------------------------------------------------------------------------------
	// A failed children read (TrashRules::children_rows())
	// ----------------------------------------------------------------------------------------------------------------------------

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
	 * Runs $work while only the $nth query that contains $needle fails; the others run as normal. Asserts that exactly $nth such
	 * queries ran, so the failing one was really reached. Error suppression and $wpdb->last_error are restored afterwards.
	 *
	 * @param string   $needle The text a query contains to be counted.
	 * @param int      $nth    Which matching query fails, counted from 1.
	 * @param callable $work   The code to run.
	 */
	private function with_nth_query_failing( string $needle, int $nth, callable $work ): void {
		global $wpdb;

		$previous_error    = $wpdb->last_error;
		$previous_suppress = $wpdb->suppress_errors( true );
		$seen              = 0;
		$rewrite           = static function ( $query ) use ( $needle, $nth, &$seen ) {
			if ( ! str_contains( (string) $query, $needle ) ) {
				return $query;
			}

			++$seen;

			return $seen === $nth ? 'SELECT steadhand_missing_column FROM steadhand_missing_table' : $query;
		};

		add_filter( 'query', $rewrite );
		try {
			$work();
		} finally {
			remove_filter( 'query', $rewrite );
			$wpdb->suppress_errors( $previous_suppress );
			$wpdb->last_error = $previous_error;
		}

		$this->assertSame( $nth, $seen, "The walk must reach query $nth of the children reads, or the failure tested is not the one meant." );
	}

	/**
	 * A draft page with no children has no live child. While the children query fails, the walk must say it has one, so the caller
	 * refuses. The control runs first, with the read working.
	 */
	public function test_has_live_children_is_true_while_the_children_query_fails(): void {
		$parent = $this->page( 'draft', 'lonely-parent' );
		$post   = get_post( $parent );

		$this->assertFalse( TrashRules::has_live_children( $post ), 'Control: a draft page with no children has no live child.' );

		$this->with_failing_query(
			self::CHILDREN_QUERY,
			function () use ( $post ): void {
				$this->assertTrue( TrashRules::has_live_children( $post ), 'A failed children read is treated as a live child, not as no children.' );
			}
		);
	}

	/**
	 * A draft-only agent may change the slug of a draft parent whose only child is a draft, because that child is not live. With the
	 * children query failing, the same change is refused, and nothing is written. The control is a separate, identical fixture.
	 */
	public function test_a_slug_change_of_a_draft_parent_with_only_a_draft_child_is_refused_while_the_children_query_fails(): void {
		$control = $this->page( 'draft', 'control-parent' );
		$this->page( 'draft', 'control-kid', $control );
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'draft', 'draft-kid', $parent );
		$this->act_as_agent();

		$this->assertSame(
			'moved-control',
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $control,
					'slug' => 'moved-control',
				)
			)['slug'],
			'Control: with the read working, a draft-only child does not block the slug change.'
		);

		$before = $this->state( $parent );
		$this->with_failing_query(
			self::CHILDREN_QUERY,
			function () use ( $parent ): void {
				$result = $this->tool_result(
					self::UPDATE_TOOL,
					array(
						'id'   => $parent,
						'slug' => 'moved-parent',
					)
				);

				$this->assertTrue( $result['isError'], 'While the children read fails, the slug change must be refused.' );
				$this->assert_refused_over_mcp( $result );
			}
		);

		$this->assertSame( $before, $this->state( $parent ), 'The refused call changes nothing in the database.' );
		$this->assertSame( 'draft-parent', $this->state( $parent )['name'], 'The parent keeps its slug.' );
	}

	/**
	 * A draft-only agent that may trash (TRASH granted, no publish permission) cannot trash a draft parent with no live children while
	 * the children query fails. The writer refuses on its own. The control, with the read working, trashes the page.
	 */
	public function test_trash_of_a_draft_parent_with_no_live_children_is_refused_while_the_children_query_fails(): void {
		$control = $this->page( 'draft', 'control-trash-parent' );
		$this->act_as_agent( array( Capabilities::TRASH => true ) );

		$control_result = $this->in_write( static fn(): mixed => PostWriter::trash( $control, static fn(): bool => true ), Capabilities::TRASH );
		$this->assertNotInstanceOf( \WP_Error::class, $control_result, 'Control: with the read working, a draft parent with no children can be trashed.' );
		$this->assertSame( 'trash', $this->status_of( $control ) );

		$parent = $this->page( 'draft', 'draft-trash-parent' );
		$before = $this->state( $parent );
		$this->with_failing_query(
			self::CHILDREN_QUERY,
			function () use ( $parent ): void {
				$result = $this->in_write( static fn(): mixed => PostWriter::trash( $parent, static fn(): bool => true ), Capabilities::TRASH );

				$this->assert_refused( $result, self::CODE, self::REFUSED );
			}
		);

		$this->assertSame( $before, $this->state( $parent ), 'The refused trash changes nothing in the database.' );
		$this->assertSame( 'draft', $this->status_of( $parent ) );
	}

	/**
	 * A draft parent with a trashed child that has no children of its own has no live descendant. Only the second level's query fails,
	 * so the failure is found one level below the parent, and the walk still says it has a live child.
	 */
	public function test_a_failed_read_of_the_second_level_is_treated_as_a_live_child(): void {
		$parent = $this->page( 'draft', 'two-level-parent' );
		$this->page( 'trash', 'trashed-kid', $parent );
		$post = get_post( $parent );

		$this->assertFalse( TrashRules::has_live_children( $post ), 'Control: a trashed child with no children of its own is not live.' );

		$this->with_nth_query_failing(
			self::CHILDREN_QUERY,
			2,
			function () use ( $post ): void {
				$this->assertTrue( TrashRules::has_live_children( $post ), 'A failed read of the second level is treated as a live child.' );
			}
		);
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
	 * Runs an unrelated read before the test's own, so that $wpdb->last_result holds that read's rows. A later read that query() does
	 * not run would then hand these rows back.
	 *
	 * @param string $sql The statement.
	 */
	private function earlier_read( string $sql ): void {
		global $wpdb;

		$wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixed test statement, run only to set the rows that a later read would wrongly reuse.
	}

	/**
	 * A blanked children read, after an earlier read that returned no rows, is a failed read: the page with a published child is
	 * treated as having a live child, not as having none. get_option() is read first, so its own query does not replace the rows.
	 */
	public function test_a_blanked_children_read_after_an_empty_read_is_treated_as_a_live_child(): void {
		$parent = $this->page( 'draft', 'blank-parent' );
		$this->page( 'publish', 'blank-kid', $parent );
		$post = get_post( $parent );
		get_option( 'wp_attachment_pages_enabled' );

		$this->earlier_read( "SELECT ID FROM {$GLOBALS['wpdb']->posts} WHERE 1 = 0" );
		$this->with_blanked_query(
			self::CHILDREN_QUERY,
			function () use ( $post ): void {
				$this->assertTrue( TrashRules::has_live_children( $post ), 'A blanked children read is a failed read, so the page has a live child.' );
			}
		);
	}

	/**
	 * With the rows of an earlier read still in $wpdb->last_result, a blanked children read must not hand those rows back. The result is
	 * a failed read, so the page is treated as having a live child, and no PHP warning is raised about the rows' missing columns.
	 */
	public function test_a_blanked_children_read_after_a_read_with_rows_is_a_failed_read_without_a_warning(): void {
		$parent = $this->page( 'draft', 'stale-parent' );
		$this->page( 'trash', 'stale-kid', $parent );
		$post = get_post( $parent );
		get_option( 'wp_attachment_pages_enabled' );

		$this->earlier_read( "SELECT ID FROM {$GLOBALS['wpdb']->posts} WHERE ID = $parent" );
		$this->with_blanked_query(
			self::CHILDREN_QUERY,
			function () use ( $post ): void {
				$this->assertTrue( TrashRules::has_live_children( $post ), 'A blanked children read must not reuse an earlier read\'s rows.' );
			}
		);
	}

	/**
	 * An agent without steadhand_publish trashes its own childless draft page and restores it. With the children read failing, the
	 * restore is refused and the page stays in the trash. The refusal comes from the ability's object check, which runs before the
	 * writer. The control restores a separate, identical page.
	 */
	public function test_restore_of_a_childless_trashed_draft_is_refused_while_the_children_read_fails(): void {
		$control = $this->page( 'draft', 'restore-control' );
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$this->assertIsArray( $this->trash( $control ), 'The agent trashes the childless control page.' );
		$this->assertIsArray( $this->restore( $control ), 'Control: with the read working, the childless page is restored.' );
		$this->assertSame( 'draft', $this->status_of( $control ) );

		$parent = $this->page( 'draft', 'restore-parent' );
		$this->assertIsArray( $this->trash( $parent ), 'The agent trashes the childless page.' );
		$this->assertSame( 'trash', $this->status_of( $parent ) );
		$before = $this->state( $parent );

		$this->with_failing_query(
			self::CHILDREN_QUERY,
			function () use ( $parent ): void {
				$this->assert_refused( $this->restore( $parent ), self::CODE, self::REFUSED );
			}
		);

		$this->assertSame( 'trash', $this->status_of( $parent ), 'The page stays in the trash.' );
		$this->assertSame( $before, $this->state( $parent ), 'The refused restore changes nothing in the database.' );
	}

	/**
	 * With the connection not ready, query() returns false before it runs anything and sets no error, so get_results() would return the
	 * rows of an earlier query. The walk treats that failed read as a live child. $wpdb->ready is restored in finally.
	 */
	public function test_a_children_read_on_a_connection_that_is_not_ready_is_treated_as_a_live_child(): void {
		global $wpdb;

		$parent = $this->page( 'draft', 'not-ready-parent' );
		$post   = get_post( $parent );
		$this->assertFalse( TrashRules::has_live_children( $post ), 'Control: a childless draft page has no live child.' );

		$previous_ready = $wpdb->ready;
		$wpdb->ready    = false;
		try {
			$this->assertTrue( TrashRules::has_live_children( $post ), 'A read on a connection that is not ready is a failed read, so the page has a live child.' );
		} finally {
			$wpdb->ready = $previous_ready;
		}
	}

	// ----------------------------------------------------------------------------------------------------------------------------
	// Drafts-only writer twins. The tool layer refuses these agents before the writer runs, so these call the writer directly inside a
	// write, with the agent holding steadhand_write_drafts only. They are the only tests that reach the slug pin (PostWriter::save()) for
	// a locked draft-like parent: with the pin removed or the hierarchical test dropped from locked(), they fail.

	/**
	 * A drafts-only write that moves a draft parent with a published child to pending, without a slug, keeps the stored slug.
	 */
	public function test_a_drafts_only_writer_save_to_pending_keeps_the_slug_of_a_draft_parent_with_a_live_child(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$result = $this->in_write( static fn(): mixed => PostWriter::update( $parent, array( 'post_status' => 'pending' ), static fn(): bool => true ) );

		$this->assertSame( $parent, $result );
		$this->assertSame( 'pending', get_post_status( $parent ) );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * A drafts-only write whose save_post listener saves the page again as pending keeps the slug through the nested save.
	 */
	public function test_a_drafts_only_writer_nested_pending_save_keeps_the_slug(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$nested   = false;
		$listener = static function ( int $post_id ) use ( &$nested ): void {
			if ( $nested ) {
				return;
			}
			$nested = true;
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'pending',
				)
			);
		};

		add_action( 'save_post_page', $listener, 10, 1 );
		try {
			$this->in_write( static fn(): mixed => PostWriter::update( $parent, array( 'post_title' => 'Renamed parent' ), static fn(): bool => true ) );
		} finally {
			remove_action( 'save_post_page', $listener, 10 );
		}

		$this->assertTrue( $nested, 'The nested save must have run.' );
		$this->assertSame( 'Renamed parent', (string) get_post( $parent )->post_title );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * A drafts-only title write to a pending parent, whose slug an administrator set, keeps the slug and the child's address.
	 */
	public function test_a_drafts_only_writer_title_edit_of_a_pending_parent_keeps_its_slug(): void {
		wp_set_current_user( $this->admin_id() );
		$parent = $this->page( 'pending', 'pending-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$this->in_write( static fn(): mixed => PostWriter::update( $parent, array( 'post_title' => 'Edited title' ), static fn(): bool => true ) );

		$this->assertSame( 'Edited title', (string) get_post( $parent )->post_title );
		$this->assertSame( 'pending-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/pending-parent/kid/', $child );
	}

	/**
	 * A drafts-only block write (PostWriter::splice()) to a pending parent keeps the slug and the child's address.
	 */
	public function test_a_drafts_only_writer_splice_on_a_pending_parent_keeps_its_slug(): void {
		wp_set_current_user( $this->admin_id() );
		$parent = $this->page( 'pending', 'pending-parent' );
		wp_update_post(
			array(
				'ID'           => $parent,
				'post_content' => self::paragraph( 'One' ) . "\n\n" . self::paragraph( 'Two' ),
			)
		);
		$child = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$stored  = (string) get_post( $parent )->post_content;
		$written = self::paragraph( 'Changed' );
		$result  = $this->in_write(
			static fn(): mixed => PostWriter::splice(
				$parent,
				hash( 'sha256', $stored ),
				array(
					array(
						'type' => 'sent',
						'text' => $written,
					),
				),
				hash( 'sha256', $written ),
				static fn(): bool => true
			)
		);

		$this->assertSame( $parent, $result );
		$this->assertStringContainsString( 'Changed', (string) get_post( $parent )->post_content );
		$this->assertSame( 'pending-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/pending-parent/kid/', $child );
	}

	/**
	 * A drafts-only undo (a writer restore of the title written before the child existed) to a pending parent keeps the slug.
	 */
	public function test_a_drafts_only_writer_undo_on_a_pending_parent_keeps_its_slug(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->act_as_agent();
		$this->in_write( static fn(): mixed => PostWriter::update( $parent, array( 'post_title' => 'Agent title' ), static fn(): bool => true ) );

		wp_set_current_user( $this->admin_id() );
		wp_update_post(
			array(
				'ID'          => $parent,
				'post_status' => 'pending',
			)
		);
		$child = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$this->in_write( static fn(): mixed => PostWriter::update( $parent, array( 'post_title' => 'Fixture post' ), static fn(): bool => true ) );

		$this->assertSame( 'Fixture post', (string) get_post( $parent )->post_title );
		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * A drafts-only write that sends the stored slug with pending keeps the slug.
	 */
	public function test_a_drafts_only_writer_resend_of_the_stored_slug_with_pending_keeps_it(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent();

		$this->in_write(
			static fn(): mixed => PostWriter::update(
				$parent,
				array(
					'post_status' => 'pending',
					'post_name'   => 'draft-parent',
				),
				static fn(): bool => true
			)
		);

		$this->assertSame( 'draft-parent', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/draft-parent/kid/', $child );
	}

	/**
	 * The writer does not pin a non-hierarchical post's slug (locked() is for hierarchical types), so the writer moves it. The tool
	 * refuses the same change for a draft-only agent before the writer runs (publish is needed, see the shown-through tests).
	 */
	public function test_a_drafts_only_writer_moves_the_slug_of_a_non_hierarchical_draft_with_a_published_child(): void {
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

		$result = $this->in_write( static fn(): mixed => PostWriter::update( $parent, array( 'post_name' => 'moved-post' ), static fn(): bool => true ) );

		$this->assertSame( $parent, $result );
		$this->assertSame( 'moved-post', (string) get_post( $parent )->post_name );
	}

	/**
	 * A slug is pinned for the call's own pass only. A pending post that a save_post listener publishes inside the agent's write gets
	 * WordPress's unique slug, so two live posts do not share one address.
	 */
	public function test_a_listener_that_publishes_a_pending_post_inside_the_write_gets_a_unique_slug(): void {
		$live    = $this->page( 'publish', 'clash' );
		$pending = $this->page( 'pending', 'x' );
		$this->store_slug( $pending, 'clash' );
		$this->act_as_agent();

		$done     = false;
		$listener = static function ( int $id ) use ( &$done, $pending ): void {
			if ( $done || $id !== $pending || 'pending' !== get_post_status( $id ) ) {
				return;
			}
			$done = true;
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'publish',
				)
			);
		};
		add_action( 'save_post', $listener, 10, 1 );
		try {
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'    => $pending,
					'title' => 'Retitled',
				)
			);
		} finally {
			remove_action( 'save_post', $listener, 10 );
		}

		$this->assertSame( 'publish', get_post_status( $pending ) );
		$this->assertSame( 'clash-2', (string) get_post( $pending )->post_name );
		$this->assertSame( 'clash', (string) get_post( $live )->post_name );
	}

	/**
	 * A live post's slug that a save_post listener sets inside the agent's write is kept, as the listener set it.
	 */
	public function test_a_listener_that_sets_a_live_slug_inside_the_write_is_not_reverted(): void {
		$post = $this->page( 'publish', 'mine' );
		$this->act_as_agent( array( 'steadhand_publish' => true ) );

		$done     = false;
		$listener = static function ( int $id ) use ( &$done, $post ): void {
			if ( $done || $id !== $post ) {
				return;
			}
			$done = true;
			wp_update_post(
				array(
					'ID'        => $id,
					'post_name' => 'by-plugin',
				)
			);
		};
		add_action( 'save_post', $listener, 10, 1 );
		try {
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'    => $post,
					'title' => 'Retitled',
				)
			);
		} finally {
			remove_action( 'save_post', $listener, 10 );
		}

		$this->assertSame( 'by-plugin', (string) get_post( $post )->post_name );
	}

	/**
	 * A slug that a wp_insert_post_data filter sets on a live post is not reverted by the pin.
	 */
	public function test_a_filter_that_sets_a_live_slug_is_not_reverted(): void {
		$post = $this->page( 'publish', 'mine' );
		$this->act_as_agent( array( 'steadhand_publish' => true ) );

		$filter = static function ( array $data, array $postarr ) use ( $post ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $post ) {
				$data['post_name'] = 'from-filter';
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $filter, 999, 2 );
		try {
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'    => $post,
					'title' => 'Retitled',
				)
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $filter, 999 );
		}

		$this->assertSame( 'from-filter', (string) get_post( $post )->post_name );
	}

	/**
	 * A pending post that starts pending, and whose save sends only a title, keeps its stored slug.
	 */
	public function test_a_pending_post_keeps_its_slug_when_only_its_title_is_sent(): void {
		$post = $this->page( 'pending', 'x' );
		$this->store_slug( $post, 'waiting' );
		$this->act_as_agent();

		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $post,
				'title' => 'Retitled',
			)
		);

		$this->assertSame( 'waiting', (string) get_post( $post )->post_name );
	}

	/**
	 * Writes a post's stored slug straight to its row. Core blanks a pending post's slug when it is written by a caller who may not
	 * publish, so a fixture that needs a stored slug on a pending post sets it here.
	 *
	 * @param int    $post The post ID.
	 * @param string $slug The stored slug.
	 */
	private function store_slug( int $post, string $slug ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a test fixture stores the slug core would blank.
		$wpdb->update( $wpdb->posts, array( 'post_name' => $slug ), array( 'ID' => $post ) );
		clean_post_cache( $post );
	}

	/**
	 * Another plugin's wp_insert_post_data filter sets a new slug during a title-only save of a draft parent with a published child.
	 * Core did not blank the slug, so the pin does not undo the filter: the new slug is stored.
	 */
	public function test_a_slug_another_filter_sets_during_a_title_save_of_a_draft_parent_is_kept(): void {
		$parent = $this->page( 'draft', 'draft-parent' );
		$this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$filter = static function ( array $data, array $postarr ) use ( $parent ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $parent ) {
				$data['post_name'] = 'filter-slug';
			}

			return $data;
		};

		add_filter( 'wp_insert_post_data', $filter, 99, 2 );
		try {
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'    => $parent,
					'title' => 'Filtered title',
				)
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $filter, 99 );
		}

		$this->assertSame( 'Filtered title', (string) get_post( $parent )->post_title );
		$this->assertSame( 'filter-slug', (string) get_post( $parent )->post_name );
	}

	/**
	 * The same filter on a title-only save of a pending parent, by an agent with steadhand_publish. The parent is not locked for that
	 * caller and core did not blank the slug, so the filter's slug is stored and the child's address moves with it, as for any publisher.
	 */
	public function test_a_slug_another_filter_sets_during_a_title_save_of_a_pending_parent_is_kept_for_a_publisher(): void {
		wp_set_current_user( $this->admin_id() );
		$parent = $this->page( 'pending', 'pending-parent' );
		$child  = $this->page( 'publish', 'kid', $parent );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$filter = static function ( array $data, array $postarr ) use ( $parent ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $parent ) {
				$data['post_name'] = 'filter-slug';
			}

			return $data;
		};

		add_filter( 'wp_insert_post_data', $filter, 99, 2 );
		try {
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'    => $parent,
					'title' => 'Filtered pending title',
				)
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $filter, 99 );
		}

		$this->assertSame( 'Filtered pending title', (string) get_post( $parent )->post_title );
		$this->assertSame( 'filter-slug', (string) get_post( $parent )->post_name );
		$this->assert_serves( '/filter-slug/kid/', $child );
	}
}
