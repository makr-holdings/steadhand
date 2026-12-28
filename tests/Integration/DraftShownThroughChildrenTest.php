<?php
/**
 * A draft-like post with a live descendant is refused to a draft-only agent (MetaCaps::is_shown_through_descendants()).
 *
 * Core's breadcrumbs print each ancestor's title whatever the ancestor's status (wp-includes/blocks/breadcrumbs.php, the ancestors' loop
 * in block_core_breadcrumbs_get_hierarchical_post_type_breadcrumbs()), so a draft parent's title is public on every published child.
 * The site's posts page is printed too: the blog page shows its title (breadcrumbs.php, the is_home branch), and single posts take a label from it (breadcrumbs.php, the post type archive label).
 * So a draft, pending or auto-draft post in either place needs steadhand_publish for any change, as a live post does.
 *
 * The negative cases come first. Each refused call is checked for an unchanged post, and the allowed cases show where the rule stops.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\MetaCaps;

/**
 * Covers the abilities that change a post, a parent or an attachment, with a page tree and with a post tree.
 */
final class DraftShownThroughChildrenTest extends TrashTestCase {

	use ImageBytes;
	use LogRows;

	private const UPDATE          = 'steadhand/update-post';
	private const EDIT            = 'steadhand/edit-blocks';
	private const TERMS           = 'steadhand/set-post-terms';
	private const FEATURED        = 'steadhand/set-featured-image';
	private const UPLOAD          = 'steadhand/upload-media';
	private const UNDO            = 'steadhand/undo-change';
	private const TRASH_ABILITY   = 'steadhand/trash-post';
	private const RESTORE_ABILITY = 'steadhand/restore-post';
	private const FORBIDDEN       = 'steadhand_forbidden';

	/** The code of the live-children refusal, which a trash or restore keeps (PostWriter::live_children_refusal()). */
	private const CHILDREN = 'steadhand_refused_live_children';

	/** The start of the refusal for a draft with a page under it (MetaCaps::is_shown_through_descendants(), PostFields). */
	private const UNDER = 'This draft has a page under it that is published, scheduled or private';

	/** The start of the refusal for the posts page. */
	private const POSTS = "This draft is the site's posts page";

	/** The text of the query the descendant walk runs (TrashRules::children_rows()). */
	private const CHILDREN_QUERY = 'SELECT ID, post_type, post_status, post_parent FROM';

	private const PARAGRAPH = "<!-- wp:paragraph -->\n<p>Old</p>\n<!-- /wp:paragraph -->";
	private const NEW_BLOCK = "<!-- wp:paragraph -->\n<p>Agent</p>\n<!-- /wp:paragraph -->";

	protected function tearDown(): void {
		delete_option( 'page_for_posts' );
		delete_option( 'show_on_front' );
		parent::tearDown();
	}

	/**
	 * An agent with steadhand_media and steadhand_trash, and steadhand_write_drafts from its role, but not steadhand_publish.
	 */
	private function draft_only(): int {
		return $this->act_as_agent(
			array(
				Capabilities::MEDIA => true,
				Capabilities::TRASH => true,
			)
		);
	}

	/**
	 * The same agent, also holding steadhand_publish.
	 */
	private function publisher(): int {
		return $this->act_as_agent(
			array(
				Capabilities::MEDIA   => true,
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
	}

	/**
	 * A page, or a post when $type is 'post', owned by the administrator.
	 *
	 * @param string $status    Status.
	 * @param string $slug      Slug.
	 * @param int    $parent_id Parent ID, or 0.
	 * @param string $type      Post type.
	 */
	private function page( string $status, string $slug, int $parent_id = 0, string $type = 'page' ): int {
		return $this->admin_post(
			array(
				'post_type'    => $type,
				'post_status'  => $status,
				'post_name'    => $slug,
				'post_title'   => 'Title of ' . $slug,
				'post_content' => self::PARAGRAPH,
				'post_parent'  => $parent_id,
			)
		);
	}

	/**
	 * The page tree of the negative cases: a draft parent with a published child, which a draft-only agent may not change.
	 *
	 * @param string $status The parent's status.
	 * @return int[] The parent and the child.
	 */
	private function draft_with_live_child( string $status = 'draft' ): array {
		$parent = $this->page( $status, 'draft-parent' );
		$child  = $this->page( 'publish', 'live-kid', $parent );

		return array( $parent, $child );
	}

	/**
	 * What the stored post holds, for the checks that a refused call changed nothing.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>
	 */
	private function snapshot( int $post_id ): array {
		$post = get_post( $post_id );

		return array(
			'status'  => (string) $post->post_status,
			'title'   => (string) $post->post_title,
			'content' => (string) $post->post_content,
			'name'    => (string) $post->post_name,
			'thumb'   => (int) get_post_thumbnail_id( $post_id ),
		);
	}

	/**
	 * The number of attachments in the database, in any status.
	 */
	private function attachment_count(): int {
		return count(
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);
	}

	/**
	 * Asserts that the call is refused with the given code and a message that starts with $text, and that the post is unchanged.
	 *
	 * @param string $ability The ability name.
	 * @param array  $args    The call's input.
	 * @param int    $post_id The post the call changes.
	 * @param string $code    The refusal code.
	 * @param string $text    The start of the message.
	 */
	private function assert_refused_unchanged( string $ability, array $args, int $post_id, string $code = self::FORBIDDEN, string $text = self::UNDER ): void {
		$before = $this->snapshot( $post_id );
		$result = $this->execute_ability( $ability, $args );

		$this->assertWPError( $result, "$ability must be refused." );
		$this->assertSame( $code, $result->get_error_code(), "$ability: refusal code." );
		$this->assertStringContainsString( $text, $result->get_error_message(), "$ability: refusal text." );
		$this->assertSame( $before, $this->snapshot( $post_id ), "$ability must change nothing." );
	}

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

	// ---------------------------------------------------------------------------------------------------------------------------
	// Negative cases.

	/**
	 * The title and the content of a draft parent, and of a pending parent, are refused to a draft-only agent.
	 */
	public function test_a_draft_only_agent_cannot_change_the_title_or_content_of_a_draft_parent_with_a_live_child(): void {
		foreach ( array( 'draft', 'pending' ) as $status ) {
			list( $parent ) = $this->draft_with_live_child( $status );
			$this->draft_only();

			$title = array(
				'id'    => $parent,
				'title' => 'Agent title',
			);
			$this->assert_refused_unchanged( self::UPDATE, $title, $parent );

			$content = array(
				'id'      => $parent,
				'content' => self::NEW_BLOCK,
			);
			$this->assert_refused_unchanged( self::UPDATE, $content, $parent );
		}
	}

	/**
	 * A draft grandparent with a published grandchild, through a draft middle page, is refused as well, for both drafts.
	 */
	public function test_a_draft_grandparent_with_a_published_grandchild_through_a_draft_middle_page_is_refused(): void {
		$grand  = $this->page( 'draft', 'grand' );
		$middle = $this->page( 'draft', 'middle', $grand );
		$this->page( 'publish', 'grandkid', $middle );
		$this->draft_only();

		$grand_args = array(
			'id'    => $grand,
			'title' => 'Agent title',
		);
		$this->assert_refused_unchanged( self::UPDATE, $grand_args, $grand );

		$middle_args = array(
			'id'    => $middle,
			'title' => 'Agent title',
		);
		$this->assert_refused_unchanged( self::UPDATE, $middle_args, $middle );
	}

	/**
	 * A scheduled or a private child is live too, so it refuses the change.
	 */
	public function test_a_scheduled_or_private_child_refuses_a_text_change_of_its_draft_parent(): void {
		foreach ( array( 'future', 'private' ) as $status ) {
			$parent = $this->page( 'draft', 'parent-' . $status );
			$this->page( $status, 'kid-' . $status, $parent );
			$this->draft_only();

			$args = array(
				'id'    => $parent,
				'title' => 'Agent title',
			);
			$this->assert_refused_unchanged( self::UPDATE, $args, $parent );
		}
	}

	/**
	 * The edit-blocks ability is refused too.
	 */
	public function test_a_draft_only_agent_cannot_edit_the_blocks_of_a_draft_parent_with_a_live_child(): void {
		list( $parent ) = $this->draft_with_live_child();
		$this->draft_only();

		$args = array(
			'id'         => $parent,
			'operations' => array(
				array(
					'op'     => 'append',
					'markup' => self::NEW_BLOCK,
				),
			),
		);
		$this->assert_refused_unchanged( self::EDIT, $args, $parent );
	}

	/**
	 * Setting the terms of a draft post with a published post under it is refused. The type is 'post', a non-hierarchical type: the
	 * rule covers every type.
	 */
	public function test_a_draft_only_agent_cannot_set_the_terms_of_a_draft_post_with_a_live_child(): void {
		$parent = $this->page( 'draft', 'draft-post', 0, 'post' );
		$this->page( 'publish', 'live-post', $parent, 'post' );
		$tag = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Agent tag',
			)
		);
		$this->draft_only();

		$args = array(
			'id'       => $parent,
			'taxonomy' => 'post_tag',
			'terms'    => array( $tag ),
		);
		$this->assert_refused_unchanged( self::TERMS, $args, $parent );
		$this->assertSame( array(), wp_get_object_terms( $parent, 'post_tag', array( 'fields' => 'ids' ) ), 'No term is assigned.' );
	}

	/**
	 * The featured image of a draft parent is refused.
	 */
	public function test_a_draft_only_agent_cannot_set_the_featured_image_of_a_draft_parent_with_a_live_child(): void {
		list( $parent ) = $this->draft_with_live_child();
		$image          = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->draft_only();

		$args = array(
			'id'       => $parent,
			'media_id' => $image,
		);
		$this->assert_refused_unchanged( self::FEATURED, $args, $parent );
	}

	/**
	 * Uploading an image into a draft parent is refused, and no attachment is made.
	 */
	public function test_a_draft_only_agent_cannot_upload_an_image_into_a_draft_parent_with_a_live_child(): void {
		list( $parent ) = $this->draft_with_live_child();
		$this->draft_only();
		$before   = $this->snapshot( $parent );
		$attached = $this->attachment_count();

		$result = $this->execute_ability(
			self::UPLOAD,
			array(
				'filename'    => 'parent.jpg',
				'data_base64' => base64_encode( $this->encode_image( 'jpeg' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test fixture: base64 is how the ability receives an image.
				'parent'      => $parent,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
		$this->assertStringContainsString( 'parent post has a page under it', $result->get_error_message() );
		$this->assertSame( $before, $this->snapshot( $parent ) );
		$this->assertSame( $attached, $this->attachment_count(), 'The refused upload makes no attachment.' );
	}

	/**
	 * Trashing a draft parent with a live child keeps the more specific live-children refusal.
	 */
	public function test_a_draft_only_agent_cannot_trash_a_draft_parent_with_a_live_child(): void {
		list( $parent ) = $this->draft_with_live_child();
		$this->draft_only();

		$args = array( 'id' => $parent );
		$this->assert_refused_unchanged( self::TRASH_ABILITY, $args, $parent, self::CHILDREN, 'This page has child pages' );
	}

	/**
	 * Restoring the agent's own trashed draft is refused once a published child is under it: the restore puts the slug back, and the
	 * live-children refusal names it.
	 */
	public function test_a_draft_only_agent_cannot_restore_its_own_trashed_draft_once_a_live_child_is_under_it(): void {
		$parent = $this->page( 'draft', 'trashed-parent' );
		$this->draft_only();
		$this->assertIsArray( $this->execute_ability( self::TRASH_ABILITY, array( 'id' => $parent ) ), 'The draft has no child yet, so the trash is allowed.' );
		$this->page( 'publish', 'later-kid', $parent );

		$result = $this->execute_ability( self::RESTORE_ABILITY, array( 'id' => $parent ) );

		$this->assertWPError( $result );
		$this->assertSame( self::CHILDREN, $result->get_error_code() );
		$this->assertSame( 'trash', get_post_status( $parent ), 'The post stays in the trash.' );
	}

	/**
	 * Undo of an agent's text change to a draft is refused once a published page is under the draft.
	 */
	public function test_a_draft_only_agent_cannot_undo_a_text_change_to_a_draft_that_gained_a_live_child(): void {
		$parent = $this->page( 'draft', 'undo-parent' );
		$agent  = $this->draft_only();

		$change = array(
			'id'    => $parent,
			'title' => 'Agent title',
		);
		$this->assertIsArray( $this->execute_ability( self::UPDATE, $change ), 'The change is made before the child exists.' );
		$entry = (int) $this->latest_row( $agent )['id'];
		$this->page( 'publish', 'undo-kid', $parent );

		$this->assert_refused_unchanged( self::UNDO, array( 'id' => $entry ), $parent );
	}

	/**
	 * The site's posts page: a draft page set as page_for_posts is shown on the blog page, so a draft-only agent cannot change it, with no
	 * child at all.
	 */
	public function test_a_draft_only_agent_cannot_change_a_draft_that_is_the_posts_page(): void {
		$posts = $this->page( 'draft', 'blog' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $posts );
		$this->draft_only();

		$args = array(
			'id'    => $posts,
			'title' => 'Agent title',
		);
		$this->assert_refused_unchanged( self::UPDATE, $args, $posts, self::FORBIDDEN, self::POSTS );
	}

	/**
	 * A draft whose descendants cannot be read is refused to a draft-only agent, and nothing is written. The walk reads the children
	 * table, and a failed read is treated as a live child.
	 */
	public function test_a_failed_children_read_refuses_a_draft_only_agent_on_a_draft_with_no_child(): void {
		$parent = $this->page( 'draft', 'unread-parent' );
		$this->draft_only();
		$before = $this->snapshot( $parent );

		$this->with_failing_query(
			self::CHILDREN_QUERY,
			function () use ( $parent ): void {
				$result = $this->execute_ability(
					self::UPDATE,
					array(
						'id'    => $parent,
						'title' => 'Agent title',
					)
				);

				$this->assertWPError( $result, 'A failed read must refuse.' );
				$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
			}
		);

		$this->assertSame( $before, $this->snapshot( $parent ) );
	}

	// ---------------------------------------------------------------------------------------------------------------------------
	// The rule itself, and the allowed cases.

	/**
	 * The rule asks for steadhand_publish only where a draft-like post has a live descendant or is the posts page.
	 */
	public function test_edit_capability_for_asks_for_publish_on_a_draft_with_a_live_descendant_only(): void {
		list( $parent ) = $this->draft_with_live_child();
		$grand          = $this->page( 'draft', 'grand-only' );
		$middle         = $this->page( 'draft', 'middle-only', $grand );
		$this->page( 'draft', 'draft-kid', $middle );
		$trashed_parent = $this->page( 'draft', 'trashed-kid-parent' );
		$this->page( 'trash', 'trashed-kid', $trashed_parent );
		$drafts_only = $this->page( 'pending', 'drafts-only' );
		$this->page( 'auto-draft', 'auto-kid', $drafts_only );
		$plain = $this->page( 'draft', 'plain' );

		$this->assertSame( Capabilities::PUBLISH, MetaCaps::edit_capability_for( get_post( $parent ) ) );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $grand ) ), 'A draft grandparent with only draft descendants.' );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $middle ) ) );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $trashed_parent ) ), 'A trashed child is not live.' );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $drafts_only ) ) );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $plain ) ) );
	}

	/**
	 * A draft with no child, a draft whose only child is a draft, and a draft whose child is trashed stay changeable by the draft-only agent.
	 */
	public function test_a_draft_only_agent_can_still_change_a_draft_with_no_live_child(): void {
		$alone = $this->page( 'draft', 'alone' );

		$drafts = $this->page( 'draft', 'drafts-parent' );
		$this->page( 'draft', 'draft-child', $drafts );

		$trashed = $this->page( 'draft', 'trashed-parent-kid' );
		$this->page( 'trash', 'trashed-child', $trashed );

		$this->draft_only();

		foreach ( array( $alone, $drafts, $trashed ) as $post_id ) {
			$out = $this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post_id,
					'title' => 'Agent title',
				)
			);

			$this->assertIsArray( $out, 'A draft-only agent may change a draft with no live descendant.' );
			$this->assertSame( 'Agent title', get_post( $post_id )->post_title );
		}
	}

	/**
	 * An agent with steadhand_publish may change the draft parent, and it stays a draft.
	 */
	public function test_a_publisher_may_change_a_draft_parent_with_a_live_child_and_it_stays_a_draft(): void {
		list( $parent ) = $this->draft_with_live_child();
		$this->publisher();

		$out = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $parent,
				'title' => 'Publisher title',
			)
		);

		$this->assertIsArray( $out );
		$this->assertSame( 'draft', get_post_status( $parent ) );
		$this->assertSame( 'Publisher title', get_post( $parent )->post_title );
	}

	/**
	 * The breadcrumbs of the published child show the draft parent's title to a logged-out visitor: the reason for the rule. The test
	 * is skipped when the breadcrumbs block is not in this WordPress.
	 */
	public function test_the_breadcrumbs_of_a_published_child_print_the_draft_parents_title(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'core/breadcrumbs' ) ) {
			$this->markTestSkipped( 'The core/breadcrumbs block is not registered in this WordPress.' );
		}

		list( , $child ) = $this->draft_with_live_child();
		$this->set_permalink_structure( '/%postname%/' );

		$agent = get_current_user_id();
		wp_set_current_user( 0 );
		$this->go_to( get_permalink( $child ) );
		$block = new \WP_Block(
			array(
				'blockName' => 'core/breadcrumbs',
				'attrs'     => array(),
			),
			array(
				'postId'   => $child,
				'postType' => 'page',
			)
		);

		$html = $block->render();
		wp_set_current_user( $agent );

		$this->assertStringContainsString( 'Title of draft-parent', $html, 'A visitor sees the draft parent in the breadcrumbs.' );
	}
}
