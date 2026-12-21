<?php
/**
 * A Customizer stub is a live post for permissions (SPEC section 14.1).
 *
 * WordPress's Customizer makes an auto-draft stub for a menu's new page, and publishes it when the changeset is published, with no
 * person opening it. A post with a _customize_changeset_uuid row is therefore treated as live: a draft, pending or auto-draft post
 * with that marker needs steadhand_publish for every write that a plain draft would need steadhand_write_drafts for. The tests
 * cover the agent that holds steadhand_write_drafts only, and the agent that also holds steadhand_publish.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Registry as GuardrailRegistry;
use Steadhand\Guardrails\Result;
use Steadhand\MetaCaps;
use Steadhand\Plugin;

/**
 * The marker is '_customize_changeset_uuid'. Negative cases come first.
 */
final class CustomizerDraftTest extends TrashTestCase {

	use ImageBytes;

	private const MARKER     = '_customize_changeset_uuid';
	private const UPDATE     = 'steadhand/update-post';
	private const EDIT       = 'steadhand/edit-blocks';
	private const TERMS      = 'steadhand/set-post-terms';
	private const FEATURED   = 'steadhand/set-featured-image';
	private const UPLOAD     = 'steadhand/upload-media';
	private const UNDO       = 'steadhand/undo-change';
	private const FORBIDDEN  = 'steadhand_forbidden';
	private const PARAGRAPH  = "<!-- wp:paragraph -->\n<p>Old</p>\n<!-- /wp:paragraph -->";
	private const NEW_BLOCK  = "<!-- wp:paragraph -->\n<p>Agent</p>\n<!-- /wp:paragraph -->";
	private const PUBLISH_ON = 'This post is a draft that WordPress publishes with a Customizer change. Changing it needs the steadhand_publish capability, which this agent does not hold. Nothing was changed.';

	/**
	 * An agent with steadhand_write_drafts (from its role), steadhand_media and steadhand_trash, but not steadhand_publish.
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
	 * A post owned by the administrator, with a menu-style body, and the Customizer marker unless $marker is null.
	 *
	 * @param string      $status Status.
	 * @param string|null $marker Marker value, or null for no marker.
	 */
	private function stub( string $status = 'draft', ?string $marker = null ): int {
		$post = $this->admin_post(
			array(
				'post_status'  => $status,
				'post_title'   => 'Menu page',
				'post_content' => self::PARAGRAPH,
			)
		);
		if ( null !== $marker ) {
			add_post_meta( $post, self::MARKER, $marker );
		}

		return $post;
	}

	/**
	 * A post tag, for the terms tests.
	 */
	private function tag(): int {
		return (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Stub tag',
			)
		);
	}

	/**
	 * A JPEG in the media library, for the featured image tests.
	 */
	private function image(): int {
		return (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	/**
	 * What the stored post holds, for the checks that a refused call changed nothing.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>
	 */
	private function snapshot( int $post_id ): array {
		$post  = get_post( $post_id );
		$terms = wp_get_object_terms( $post_id, 'post_tag', array( 'fields' => 'ids' ) );
		$ids   = is_array( $terms ) ? array_map( 'intval', $terms ) : array();
		sort( $ids );

		return array(
			'status'  => (string) $post->post_status,
			'title'   => (string) $post->post_title,
			'content' => (string) $post->post_content,
			'name'    => (string) $post->post_name,
			'thumb'   => (int) get_post_thumbnail_id( $post_id ),
			'terms'   => $ids,
			'marker'  => metadata_exists( 'post', $post_id, self::MARKER ),
		);
	}

	/**
	 * The change-to-make calls a draft-only agent must be refused on a marked post. Each one is a single write.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, array<string, mixed>>
	 */
	private function update_changes( int $post_id ): array {
		return array(
			'title'   => array(
				'id'    => $post_id,
				'title' => 'Agent title',
			),
			'content' => array(
				'id'      => $post_id,
				'content' => 'Agent content',
			),
			'slug'    => array(
				'id'   => $post_id,
				'slug' => 'agent-slug',
			),
			'status'  => array(
				'id'     => $post_id,
				'status' => 'pending',
			),
		);
	}

	/**
	 * Asserts that a draft-only agent is refused on each update-post change, and that the post is unchanged.
	 *
	 * @param string $status Status of the marked post.
	 */
	private function assert_update_refused_for( string $status ): void {
		$this->draft_only();
		$post   = $this->stub( $status, wp_generate_uuid4() );
		$before = $this->snapshot( $post );

		foreach ( $this->update_changes( $post ) as $change => $args ) {
			$result = $this->execute_ability( self::UPDATE, $args );
			$this->assert_refused( $result, self::FORBIDDEN );
			$this->assertSame( $before, $this->snapshot( $post ), "The $change change must change nothing in a marked $status." );
		}
	}

	public function test_a_draft_only_agent_cannot_update_a_marked_draft(): void {
		$this->assert_update_refused_for( 'draft' );
	}

	public function test_a_draft_only_agent_cannot_update_a_marked_pending_post(): void {
		$this->assert_update_refused_for( 'pending' );
	}

	public function test_a_draft_only_agent_cannot_update_a_marked_auto_draft(): void {
		$this->assert_update_refused_for( 'auto-draft' );
	}

	public function test_the_update_refusal_on_a_marked_draft_names_the_publish_capability_without_the_changeset(): void {
		$this->draft_only();
		$post = $this->stub( 'draft', wp_generate_uuid4() );

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			)
		);

		$this->assert_refused( $result, self::FORBIDDEN, self::PUBLISH_ON );
		$this->assertStringNotContainsString( (string) get_post_meta( $post, self::MARKER, true ), $result->get_error_message() );
	}

	public function test_a_draft_only_agent_cannot_edit_the_blocks_of_a_marked_draft(): void {
		$this->draft_only();
		$post   = $this->stub( 'draft', wp_generate_uuid4() );
		$before = $this->snapshot( $post );

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'append',
						'markup' => self::NEW_BLOCK,
					),
				),
			)
		);

		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( $before, $this->snapshot( $post ) );
	}

	public function test_a_draft_only_agent_cannot_set_the_terms_of_a_marked_draft(): void {
		$this->draft_only();
		$post   = $this->stub( 'draft', wp_generate_uuid4() );
		$before = $this->snapshot( $post );

		$result = $this->execute_ability(
			self::TERMS,
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => array( $this->tag() ),
			)
		);

		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( $before, $this->snapshot( $post ) );
	}

	public function test_a_draft_only_agent_cannot_set_the_featured_image_of_a_marked_draft(): void {
		$this->draft_only();
		$post   = $this->stub( 'draft', wp_generate_uuid4() );
		$before = $this->snapshot( $post );

		$result = $this->execute_ability(
			self::FEATURED,
			array(
				'id'       => $post,
				'media_id' => $this->image(),
			)
		);

		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( $before, $this->snapshot( $post ), 'The thumbnail must not change.' );
	}

	public function test_a_draft_only_agent_cannot_upload_an_image_into_a_marked_draft(): void {
		$this->draft_only();
		$post        = $this->stub( 'draft', wp_generate_uuid4() );
		$attachments = $this->attachment_ids();

		$result = $this->execute_ability(
			self::UPLOAD,
			array(
				'filename'    => 'stub-parent.jpg',
				'data_base64' => base64_encode( $this->encode_image( 'jpeg' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test fixture: base64 is how the ability receives an image.
				'parent'      => $post,
			)
		);

		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( $attachments, $this->attachment_ids(), 'Nothing may be stored.' );
	}

	public function test_a_draft_only_agent_cannot_trash_a_marked_draft(): void {
		$this->draft_only();
		$post   = $this->stub( 'draft', wp_generate_uuid4() );
		$before = $this->snapshot( $post );

		$result = $this->trash( $post );

		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( $before, $this->snapshot( $post ) );
	}

	public function test_a_draft_only_agent_cannot_restore_its_own_trashed_post_that_carries_the_marker(): void {
		$this->draft_only();
		$post = $this->stub( 'draft' );
		$this->assertIsArray( $this->trash( $post ), 'The draft-only agent may trash an ordinary draft.' );

		// The marker is added while the post is in the trash, so the trash itself is the agent's own.
		add_post_meta( $post, self::MARKER, wp_generate_uuid4() );

		$result = $this->restore( $post );

		$this->assert_refused(
			$result,
			self::FORBIDDEN,
			'Restoring a draft that WordPress publishes with a Customizer change needs steadhand_publish as well as steadhand_trash, and this agent does not hold steadhand_publish. Nothing was changed.'
		);
		$this->assertSame( 'trash', get_post_status( $post ), 'The post stays in the trash.' );
	}

	public function test_a_draft_only_agent_cannot_undo_its_earlier_change_once_the_post_has_the_marker(): void {
		$agent = $this->draft_only();
		$post  = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Before',
			)
		);
		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			)
		);
		$entry = (int) $this->latest_row( $agent )['id'];

		add_post_meta( $post, self::MARKER, wp_generate_uuid4() );

		$result = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );

		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( 'Agent title', get_post( $post )->post_title, 'The undo must change nothing.' );
	}

	public function test_a_marker_with_an_empty_value_still_refuses(): void {
		$this->draft_only();
		$post = $this->stub( 'draft', '' );
		$this->assertTrue( metadata_exists( 'post', $post, self::MARKER ), 'The empty row must exist for this test to mean anything.' );
		$before = $this->snapshot( $post );

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			)
		);

		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( $before, $this->snapshot( $post ) );
	}

	public function test_a_marker_added_after_the_first_check_is_honoured_by_the_writer_check(): void {
		$this->draft_only();
		$post = $this->stub( 'draft' );

		// The guardrails run after the permission check has passed the unmarked draft, and before execute() checks it again.
		add_action(
			'steadhand_register_guardrails',
			static function ( GuardrailRegistry $registry ) use ( $post ): void {
				$registry->add(
					new FakeRule(
						'zz/mark-late',
						static function ( Context $context ) use ( $post ): Result {
							unset( $context );
							add_post_meta( $post, self::MARKER, wp_generate_uuid4() );

							return Result::allow();
						}
					)
				);
			}
		);
		$callbacks = $this->callbacks_for( self::UPDATE );
		$args      = array(
			'id'    => $post,
			'title' => 'Agent title',
		);

		$this->assertTrue( $callbacks['permission_callback']( $args ), 'The unmarked draft passes the permission check.' );
		$result = $callbacks['execute_callback']( $args );

		$this->assertWPError( $result );
		$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
		$this->assertSame( 'Menu page', get_post( $post )->post_title, 'The marker added mid-call must stop the write.' );
	}

	public function test_a_publisher_can_change_a_marked_draft_and_its_status_stays_draft(): void {
		$this->publisher();
		$post = $this->stub( 'draft', wp_generate_uuid4() );

		$updated = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Publisher title',
			)
		);

		$this->assertIsArray( $updated );
		$this->assertSame( 'Publisher title', get_post( $post )->post_title );
		$this->assertSame( 'draft', get_post_status( $post ), 'A change to the title must not publish the stub.' );
	}

	public function test_a_publisher_can_edit_the_blocks_terms_and_image_of_a_marked_draft(): void {
		$this->publisher();
		$post  = $this->stub( 'draft', wp_generate_uuid4() );
		$tag   = $this->tag();
		$image = $this->image();

		$this->assertIsArray(
			$this->execute_ability(
				self::EDIT,
				array(
					'id'         => $post,
					'operations' => array(
						array(
							'op'     => 'append',
							'markup' => self::NEW_BLOCK,
						),
					),
				)
			)
		);
		$this->assertIsArray(
			$this->execute_ability(
				self::TERMS,
				array(
					'id'       => $post,
					'taxonomy' => 'post_tag',
					'terms'    => array( $tag ),
				)
			)
		);
		$this->assertIsArray(
			$this->execute_ability(
				self::FEATURED,
				array(
					'id'       => $post,
					'media_id' => $image,
				)
			)
		);

		$this->assertSame( 'draft', get_post_status( $post ) );
		$this->assertSame( $image, get_post_thumbnail_id( $post ) );
	}

	public function test_a_publisher_can_trash_and_restore_a_marked_draft_and_it_comes_back_as_a_draft(): void {
		$this->publisher();
		$post = $this->stub( 'draft', wp_generate_uuid4() );

		$this->assertIsArray( $this->trash( $post ) );
		$this->assertIsArray( $this->restore( $post ) );

		$this->assertSame( 'draft', get_post_status( $post ) );
		$this->assertSame( self::PARAGRAPH, get_post( $post )->post_content );
	}

	public function test_a_draft_only_agent_can_still_change_an_unmarked_draft(): void {
		$this->draft_only();
		$post = $this->stub( 'draft' );
		$tag  = $this->tag();

		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			)
		);
		$this->assertIsArray(
			$this->execute_ability(
				self::EDIT,
				array(
					'id'         => $post,
					'operations' => array(
						array(
							'op'     => 'append',
							'markup' => self::NEW_BLOCK,
						),
					),
				)
			)
		);
		$this->assertIsArray(
			$this->execute_ability(
				self::TERMS,
				array(
					'id'       => $post,
					'taxonomy' => 'post_tag',
					'terms'    => array( $tag ),
				)
			)
		);
		$this->assertIsArray(
			$this->execute_ability(
				self::FEATURED,
				array(
					'id'       => $post,
					'media_id' => $this->image(),
				)
			)
		);
		$this->assertIsArray( $this->trash( $post ) );
		$this->assertIsArray( $this->restore( $post ) );

		$this->assertSame( 'draft', get_post_status( $post ) );
		$this->assertSame( 'Agent title', get_post( $post )->post_title );
	}

	public function test_a_post_whose_marker_was_removed_is_an_ordinary_draft_again(): void {
		$this->draft_only();
		$post = $this->stub( 'draft', wp_generate_uuid4() );

		delete_post_meta( $post, self::MARKER );

		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			)
		);
		$this->assertIsArray( $this->trash( $post ) );
		$this->assertSame( 'trash', get_post_status( $post ) );
	}

	public function test_edit_capability_for_asks_for_publish_on_a_marked_draft_like_post_and_the_status_rule_otherwise(): void {
		$marked = $this->stub( 'draft', wp_generate_uuid4() );
		$empty  = $this->stub( 'draft', '' );
		$plain  = $this->stub( 'draft' );
		$auto   = $this->stub( 'auto-draft', wp_generate_uuid4() );
		$live   = $this->stub( 'publish', wp_generate_uuid4() );

		$this->assertSame( Capabilities::PUBLISH, MetaCaps::edit_capability_for( get_post( $marked ) ) );
		$this->assertSame( Capabilities::PUBLISH, MetaCaps::edit_capability_for( get_post( $empty ) ) );
		$this->assertSame( Capabilities::PUBLISH, MetaCaps::edit_capability_for( get_post( $auto ) ) );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $plain ) ) );
		$this->assertSame( Capabilities::PUBLISH, MetaCaps::edit_capability_for( get_post( $live ) ) );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability( 'draft' ), 'The status-only rule is unchanged.' );
	}

	/**
	 * Attachment IDs, for the upload tests.
	 *
	 * @return int[]
	 */
	private function attachment_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'fields'      => 'ids',
					'numberposts' => -1,
				)
			)
		);
	}

	/**
	 * The registered callbacks for an ability, as the registry builds them.
	 *
	 * @param string $name Ability name.
	 * @return array<string, callable>
	 */
	private function callbacks_for( string $name ): array {
		$registry = ( new Plugin() )->registry();

		foreach ( $registry->abilities() as $ability ) {
			if ( $ability->name() === $name ) {
				return $registry->args_for( $ability );
			}
		}

		$this->fail( "No ability named $name." );
	}
}
