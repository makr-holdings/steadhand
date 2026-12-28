<?php
/**
 * The visibility rule for draft-like posts (MetaCaps::is_shown_through_descendants()), in three parts.
 *
 * Attachments: an attachment inherits its parent's status, so one under a draft is hidden (a visitor gets a 404) and does not make the draft
 * public. An attachment under a trashed page counts, with attachment pages on, unless that page was a draft before the trash (core's trash
 * marker), because its attachment page still loads.
 * Attachment pages on: upload, edit, undo and trash of an ordinary draft with an image stay allowed, as on main.
 *
 * The posts page: a page that is both the front page and the posts page is still the posts page.
 *
 * Restore: a draft-only agent that restores its own trashed post, which comes back as a draft, is refused when a live child is under it,
 * for a non-hierarchical post too, and when the post is the posts page. The writer's untrash() gives the same answer.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\PostWriter;
use Steadhand\Pipeline\TrashRules;

/**
 * Covers the attachment, posts-page and restore cases of the visibility rule.
 */
final class DraftShownRulesTest extends TrashTestCase {

	use ImageBytes;
	use LogRows;

	private const UPDATE          = 'steadhand/update-post';
	private const EDIT            = 'steadhand/edit-blocks';
	private const UPLOAD          = 'steadhand/upload-media';
	private const UNDO            = 'steadhand/undo-change';
	private const TRASH_ABILITY   = 'steadhand/trash-post';
	private const RESTORE_ABILITY = 'steadhand/restore-post';
	private const FORBIDDEN       = 'steadhand_forbidden';
	private const CHILDREN        = 'steadhand_refused_live_children';
	private const RESTORE_SHOWN   = 'Restoring this draft needs steadhand_publish';
	private const UNDER           = 'This draft has a page under it that is published, scheduled or private';
	private const POSTS           = "This draft is the site's posts page";

	private const PARAGRAPH = "<!-- wp:paragraph -->\n<p>Old</p>\n<!-- /wp:paragraph -->";
	private const NEW_BLOCK = "<!-- wp:paragraph -->\n<p>Agent</p>\n<!-- /wp:paragraph -->";

	protected function tearDown(): void {
		delete_option( 'wp_attachment_pages_enabled' );
		delete_option( 'page_for_posts' );
		delete_option( 'page_on_front' );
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
	 * A post or page owned by the administrator.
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
	 * An image attached to a parent the way the editor attaches one: created outside the tool, with its post_parent set.
	 *
	 * @param int $parent_id The parent.
	 */
	private function attachment_of( int $parent_id ): int {
		return $this->admin_post(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_parent'    => $parent_id,
				'post_title'     => 'Image',
				'post_mime_type' => 'image/jpeg',
			)
		);
	}

	/**
	 * Asserts that the call succeeds, and returns its result.
	 *
	 * @param string $ability The ability name.
	 * @param array  $args    The call's input.
	 */
	private function assert_allowed( string $ability, array $args ): array {
		$result = $this->execute_ability( $ability, $args );
		$this->assertIsArray( $result, "$ability must be allowed: " . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );

		return $result;
	}

	/**
	 * Asserts that the call is refused with the given code and a message that starts with $text.
	 *
	 * @param string $ability The ability name.
	 * @param array  $args    The call's input.
	 * @param string $code    The refusal code.
	 * @param string $text    The start of the message.
	 */
	private function assert_ability_refused( string $ability, array $args, string $code, string $text ): void {
		$result = $this->execute_ability( $ability, $args );

		$this->assertWPError( $result, "$ability must be refused." );
		$this->assertSame( $code, $result->get_error_code(), "$ability: refusal code." );
		$this->assertStringContainsString( $text, $result->get_error_message(), "$ability: refusal text." );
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

	/**
	 * Runs PostWriter::untrash() directly, inside a write, as the restore's writer path does.
	 *
	 * @param int $post_id The trashed post.
	 */
	private function untrash_directly( int $post_id ): mixed {
		return $this->in_write( static fn(): mixed => PostWriter::untrash( $post_id, 'draft', static fn(): bool => true ) );
	}

	/**
	 * A draft-only agent's edit of the post's title.
	 *
	 * @param int $post_id The post.
	 */
	private function retitle( int $post_id ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post_id,
				'title' => 'Agent title',
			)
		);
	}

	// ---------------------------------------------------------------------------------------------------------------------------
	// Attachments, with attachment pages on.

	/**
	 * An ordinary draft with an image uploaded by the agent can still be edited, undone and trashed, as on main.
	 */
	public function test_an_agent_can_upload_then_edit_a_draft_with_attachment_pages_on(): void {
		update_option( 'wp_attachment_pages_enabled', '1' );
		$draft = $this->page( 'draft', 'upload-then-edit' );
		$this->draft_only();

		$this->assert_allowed(
			self::UPLOAD,
			array(
				'filename'    => 'first.jpg',
				'data_base64' => base64_encode( $this->encode_image( 'jpeg' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test fixture.
				'parent'      => $draft,
			)
		);

		$this->assert_allowed(
			self::EDIT,
			array(
				'id'         => $draft,
				'operations' => array(
					array(
						'op'     => 'append',
						'markup' => self::NEW_BLOCK,
					),
				),
			)
		);
	}

	/**
	 * The agent's own first edit of a draft with an image can be undone, and a second upload with the same parent is allowed.
	 */
	public function test_an_agent_can_undo_its_own_edit_and_upload_again_to_a_draft_with_attachment_pages_on(): void {
		update_option( 'wp_attachment_pages_enabled', '1' );
		$draft = $this->page( 'draft', 'undo-then-upload' );
		$agent = $this->draft_only();
		$this->attachment_of( $draft );

		$this->assert_allowed(
			self::EDIT,
			array(
				'id'         => $draft,
				'operations' => array(
					array(
						'op'     => 'append',
						'markup' => self::NEW_BLOCK,
					),
				),
			)
		);
		$entry = (int) $this->latest_row( $agent )['id'];

		$this->assert_allowed( self::UNDO, array( 'id' => $entry ) );
		$this->assert_allowed(
			self::UPLOAD,
			array(
				'filename'    => 'second.jpg',
				'data_base64' => base64_encode( $this->encode_image( 'jpeg' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test fixture.
				'parent'      => $draft,
			)
		);
	}

	/**
	 * An image the editor attached to a draft (made outside the tool) does not lock the draft for a draft-only agent.
	 */
	public function test_an_editor_attached_image_does_not_lock_a_draft_for_a_draft_only_agent(): void {
		update_option( 'wp_attachment_pages_enabled', '1' );
		$draft = $this->page( 'draft', 'editor-attached' );
		$this->attachment_of( $draft );
		$this->draft_only();

		$this->assert_allowed(
			self::EDIT,
			array(
				'id'         => $draft,
				'operations' => array(
					array(
						'op'     => 'append',
						'markup' => self::NEW_BLOCK,
					),
				),
			)
		);
	}

	/**
	 * A draft-only agent may trash its own draft post that has an image, as on main.
	 */
	public function test_a_draft_only_agent_can_trash_its_own_draft_post_with_an_image_with_attachment_pages_on(): void {
		update_option( 'wp_attachment_pages_enabled', '1' );
		$post = $this->page( 'draft', 'draft-with-image', 0, 'post' );
		$this->attachment_of( $post );
		$this->draft_only();

		$this->assert_allowed( self::TRASH_ABILITY, array( 'id' => $post ) );
		$this->assertSame( 'trash', get_post_status( $post ) );
	}

	/**
	 * A draft under a trashed page that was published keeps its attachment's page reachable (the page's attachment loads, and its
	 * breadcrumbs print the draft), so the draft is refused, as with a live child.
	 */
	public function test_a_draft_with_an_image_under_a_trashed_published_page_is_refused(): void {
		update_option( 'wp_attachment_pages_enabled', '1' );
		$grandparent = $this->page( 'draft', 'grandparent' );
		$middle      = $this->page( 'publish', 'middle', $grandparent );
		$this->attachment_of( $middle );
		wp_trash_post( $middle );
		$this->draft_only();

		$this->assert_ability_refused(
			self::EDIT,
			array(
				'id'         => $grandparent,
				'operations' => array(
					array(
						'op'     => 'append',
						'markup' => self::NEW_BLOCK,
					),
				),
			),
			self::FORBIDDEN,
			self::UNDER
		);
	}

	// ---------------------------------------------------------------------------------------------------------------------------
	// The posts page.

	/**
	 * A draft that is both the front page and the posts page is refused to a draft-only agent: the posts page is still the posts page.
	 */
	public function test_a_draft_that_is_both_the_front_page_and_the_posts_page_is_refused(): void {
		$page = $this->page( 'draft', 'front-and-blog' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		update_option( 'page_for_posts', $page );
		$this->draft_only();

		$this->assertSame( 'posts', TrashRules::posts_page_state( $page ), 'The posts page is named even when it is also the front page.' );
		$before = get_post( $page )->post_title;
		$result = $this->retitle( $page );

		$this->assertWPError( $result );
		$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
		$this->assertStringContainsString( self::POSTS, $result->get_error_message() );
		$this->assertSame( $before, get_post( $page )->post_title, 'The title stays.' );
	}

	/**
	 * When the posts-page option cannot be read, the posts-page check refuses the draft (it does not guess that the page is not the blog).
	 */
	public function test_a_draft_is_refused_when_the_stored_posts_page_row_cannot_be_read(): void {
		$page = $this->page( 'draft', 'unreadable-blog' );
		$this->draft_only();

		$this->with_failing_query(
			'steadhand:trash_options',
			function () use ( $page ): void {
				$this->assertSame( 'unreadable', TrashRules::posts_page_state( $page ), 'A failed stored read is reported as unreadable.' );
				$result = $this->retitle( $page );
				$this->assertWPError( $result, 'The title change is refused while the stored row cannot be read.' );
				$this->assertStringContainsString( 'Steadhand cannot check', $result->get_error_message(), 'Unreadable options: the text does not name a posts page it could not confirm.' );
				$this->assertStringNotContainsString( self::POSTS, $result->get_error_message() );
			}
		);
		$this->assertSame( 'draft', get_post_status( $page ), 'The page is unchanged.' );
	}

	// ---------------------------------------------------------------------------------------------------------------------------
	// Restore of a post that comes back as a draft.

	/**
	 * A non-hierarchical post whose live child page is added after the agent trashed it is refused on restore, through the ability and
	 * through the writer.
	 */
	public function test_a_restore_of_a_post_with_a_live_child_page_is_refused_through_the_ability_and_the_writer(): void {
		$post = $this->page( 'draft', 'post-kid-page', 0, 'post' );
		$this->draft_only();
		$this->assertIsArray( $this->execute_ability( self::TRASH_ABILITY, array( 'id' => $post ) ), 'Control: the trash is allowed before the child exists.' );
		$this->page( 'publish', 'live-page-under-post', $post );

		// A non-hierarchical post is not locked by the live-children walk: its child page makes it shown, so the publish rule refuses the draft.
		$this->assert_ability_refused( self::RESTORE_ABILITY, array( 'id' => $post ), self::FORBIDDEN, self::RESTORE_SHOWN );
		$this->assertSame( 'trash', get_post_status( $post ) );
		$untrash = $this->untrash_directly( $post );
		$this->assertWPError( $untrash, 'The writer refuses the same restore.' );
		$this->assertSame( self::FORBIDDEN, $untrash->get_error_code() );
		$this->assertSame( 'trash', get_post_status( $post ) );
	}

	/**
	 * A non-hierarchical post whose live child is a post is refused on restore, through the ability and the writer.
	 */
	public function test_a_restore_of_a_post_with_a_live_child_post_is_refused_through_the_ability_and_the_writer(): void {
		$post = $this->page( 'draft', 'post-kid-post', 0, 'post' );
		$this->draft_only();
		$this->assertIsArray( $this->execute_ability( self::TRASH_ABILITY, array( 'id' => $post ) ) );
		$this->page( 'publish', 'live-post-under-post', $post, 'post' );

		$this->assert_ability_refused( self::RESTORE_ABILITY, array( 'id' => $post ), self::FORBIDDEN, self::RESTORE_SHOWN );
		$this->assertSame( 'trash', get_post_status( $post ) );
		$untrash = $this->untrash_directly( $post );
		$this->assertWPError( $untrash, 'The writer refuses the same restore.' );
		$this->assertSame( self::FORBIDDEN, $untrash->get_error_code() );
		$this->assertSame( 'trash', get_post_status( $post ) );
	}

	/**
	 * A draft-only agent trashes its own draft post that has an image, and restores it, with attachment pages on or off: the restore
	 * goes back to a draft as it did on main. The image is attached to the post, so it is the post's own attachment, which does not count.
	 */
	public function test_a_draft_only_agent_can_trash_then_restore_its_own_draft_post_with_an_image_with_attachment_pages_on_or_off(): void {
		foreach ( array( '1', '0' ) as $pages ) {
			update_option( 'wp_attachment_pages_enabled', $pages );
			$post = $this->page( 'draft', 'image-post-' . $pages, 0, 'post' );
			$this->attachment_of( $post );
			$this->draft_only();

			$this->assert_allowed( self::TRASH_ABILITY, array( 'id' => $post ) );
			$this->assert_allowed( self::RESTORE_ABILITY, array( 'id' => $post ) );
			$this->assertSame( 'draft', get_post_status( $post ), "Attachment pages $pages: the restore comes back as a draft." );

			$this->assert_allowed( self::TRASH_ABILITY, array( 'id' => $post ) );
			$this->assertSame( 'trash', get_post_status( $post ) );
			$untrash = $this->untrash_directly( $post );
			$this->assertIsArray( $untrash, "Attachment pages $pages: the writer's restore is allowed." );
			$this->assertSame( 'draft', get_post_status( $post ) );
		}
	}

	/**
	 * A draft whose trashed draft child holds an image is editable: the attachment inherits the child's pre-trash draft status, so a
	 * visitor cannot reach it and it does not make the parent public.
	 */
	public function test_a_draft_with_a_trashed_draft_child_that_holds_an_image_is_editable_with_attachment_pages_on(): void {
		update_option( 'wp_attachment_pages_enabled', '1' );
		$parent = $this->page( 'draft', 'draft-parent-trashed-child' );
		$child  = $this->page( 'draft', 'trashed-draft-child', $parent );
		$this->attachment_of( $child );
		wp_trash_post( $child );
		$this->draft_only();

		$this->assert_allowed(
			self::EDIT,
			array(
				'id'         => $parent,
				'operations' => array(
					array(
						'op'     => 'append',
						'markup' => self::NEW_BLOCK,
					),
				),
			)
		);
	}

	/**
	 * The trash marker of a trashed child is read once per walk, not once per attachment under it: a parent whose trashed draft child holds
	 * 30 images makes the same number of marker reads for one edit as a parent whose child holds one image.
	 */
	public function test_the_trash_marker_is_read_once_per_walk_whatever_the_number_of_images_under_the_trashed_child(): void {
		update_option( 'wp_attachment_pages_enabled', '1' );
		$one_image = $this->page( 'draft', 'one-image-parent' );
		$one_kid   = $this->page( 'draft', 'one-image-kid', $one_image );
		$this->attachment_of( $one_kid );
		wp_trash_post( $one_kid );

		$many = $this->page( 'draft', 'many-image-parent' );
		$kid  = $this->page( 'draft', 'many-image-kid', $many );
		for ( $i = 0; $i < 30; $i++ ) {
			$this->attachment_of( $kid );
		}
		wp_trash_post( $kid );
		$this->draft_only();

		$count_marker_reads = function ( int $post_id ): int {
			$count  = 0;
			$filter = static function ( $query ) use ( &$count ) {
				if ( str_contains( (string) $query, '_wp_trash_meta_status' ) ) {
					++$count;
				}

				return $query;
			};

			add_filter( 'query', $filter, 10, 1 );
			try {
				$this->assert_allowed(
					self::EDIT,
					array(
						'id'         => $post_id,
						'operations' => array(
							array(
								'op'     => 'append',
								'markup' => self::NEW_BLOCK,
							),
						),
					)
				);
			} finally {
				remove_filter( 'query', $filter, 10 );
			}

			return $count;
		};

		$reads_for_one  = $count_marker_reads( $one_image );
		$reads_for_many = $count_marker_reads( $many );

		$this->assertGreaterThan( 0, $reads_for_one, 'The marker is read for the trashed child.' );
		$this->assertSame( $reads_for_one, $reads_for_many, 'Thirty attachments under one trashed child read its marker as often as one does.' );
	}

	/**
	 * A draft whose trashed child holds an image is refused when the child's trash marker is missing: the status before the trash cannot
	 * be read, so the attachment counts as shown.
	 */
	public function test_a_draft_with_a_trashed_child_whose_trash_marker_is_missing_is_refused_with_attachment_pages_on(): void {
		update_option( 'wp_attachment_pages_enabled', '1' );
		$parent = $this->page( 'draft', 'draft-parent-no-marker' );
		$child  = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'trash',
				'post_name'   => 'trash-without-marker',
				'post_parent' => $parent,
			)
		);
		$this->attachment_of( $child );
		$this->draft_only();

		$this->assert_ability_refused(
			self::EDIT,
			array(
				'id'         => $parent,
				'operations' => array(
					array(
						'op'     => 'append',
						'markup' => self::NEW_BLOCK,
					),
				),
			),
			self::FORBIDDEN,
			self::UNDER
		);
	}

	/**
	 * A draft-only agent's trashed draft that the administrator then makes the posts page is refused on restore, through the ability (the
	 * core check for the posts page adds manage_options) and through the writer, which has no such check.
	 */
	public function test_a_restore_of_a_trashed_draft_that_became_the_posts_page_is_refused_through_the_ability_and_the_writer(): void {
		$post = $this->page( 'draft', 'became-blog' );
		$this->draft_only();
		$this->assertIsArray( $this->execute_ability( self::TRASH_ABILITY, array( 'id' => $post ) ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $post );

		$result = $this->execute_ability( self::RESTORE_ABILITY, array( 'id' => $post ) );
		$this->assertWPError( $result, 'The restore is refused.' );
		$this->assertSame( 'trash', get_post_status( $post ) );

		$this->assertWPError( $this->untrash_directly( $post ), 'The writer refuses the restore of the posts page for a draft-only agent.' );
		$this->assertSame( 'trash', get_post_status( $post ) );
	}
}
