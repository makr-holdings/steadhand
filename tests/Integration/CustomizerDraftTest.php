<?php
/**
 * A Customizer stub is a live post for permissions (SPEC section 14.1).
 *
 * WordPress's Customizer makes an auto-draft stub for a menu's new page, and may publish it when the changeset is published, with no
 * person opening it. A post with a _customize_changeset_uuid row, or one that a changeset lists, is therefore treated as live: a draft, pending or auto-draft post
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
use Steadhand\Log\Entry;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\PostWriter;
use Steadhand\Plugin;

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery,WordPress.NamingConventions.PrefixAllGlobals -- Test fixtures write changesets and markers straight to the tables, behind any cache, and fire core's customize_register hook.

/**
 * The marker is '_customize_changeset_uuid'. Negative cases come first.
 */
final class CustomizerDraftTest extends TrashTestCase {

	use ImageBytes;

	private const MARKER        = '_customize_changeset_uuid';
	private const UPDATE        = 'steadhand/update-post';
	private const EDIT          = 'steadhand/edit-blocks';
	private const TERMS         = 'steadhand/set-post-terms';
	private const FEATURED      = 'steadhand/set-featured-image';
	private const UPLOAD        = 'steadhand/upload-media';
	private const UNDO          = 'steadhand/undo-change';
	private const FORBIDDEN     = 'steadhand_forbidden';
	private const PARAGRAPH     = "<!-- wp:paragraph -->\n<p>Old</p>\n<!-- /wp:paragraph -->";
	private const NEW_BLOCK     = "<!-- wp:paragraph -->\n<p>Agent</p>\n<!-- /wp:paragraph -->";
	private const LIVE_CHILDREN = 'This page has child pages that are published, scheduled or private, or that WordPress may publish with a Customizer change. Changing its slug, trashing or restoring it would change their addresses. That needs the publish permission. Nothing was changed.';
	private const PUBLISH_ON    = 'WordPress may publish this post with a Customizer change. Changing it needs the steadhand_publish capability, which this agent does not hold. Nothing was changed.';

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
			'Restoring a draft that WordPress may publish with a Customizer change needs steadhand_publish as well as steadhand_trash, and this agent does not hold steadhand_publish. Nothing was changed.'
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

	public function test_a_marker_added_before_execute_is_refused_by_the_ability_recheck(): void {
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
	 * A changeset post, with its status set directly (wp_insert_post does not keep every future status). Its content is JSON, as core writes it.
	 *
	 * @param string $status  The status to store.
	 * @param string $content The post content.
	 */
	private function changeset( string $status, string $content ): int {
		global $wpdb;

		// Created with a valid body, then the stored content and status are set directly, so core's changeset filters do not
		// reject the deliberately odd bodies that some tests store.
		$id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'customize_changeset',
				'post_status'  => 'draft',
				'post_content' => '{}',
			)
		);
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'  => $status,
				'post_content' => $content,
			),
			array( 'ID' => $id )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture: stores the body and status directly.

		return $id;
	}

	/**
	 * Takes a changeset out of the unpublished set, so the next check reads no listing from it. The row stays, as a trashed changeset does.
	 *
	 * @param int $id Changeset ID.
	 */
	private function retire( int $id ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture: sets the stored status directly.
	}

	/**
	 * The changeset JSON that lists the given posts for publishing, as core stores nav_menus_created_posts.
	 *
	 * @param int ...$ids Post IDs.
	 */
	private function listing( int ...$ids ): string {
		return (string) wp_json_encode( array( 'nav_menus_created_posts' => array( 'value' => array_values( $ids ) ) ) );
	}

	/**
	 * Asserts that a draft-only agent is refused on update-post, edit-blocks and trash-post for a post, and that it changes nothing.
	 *
	 * @param int $post_id Post ID.
	 */
	private function assert_draft_only_refused( int $post_id ): void {
		$this->draft_only();
		$before = $this->snapshot( $post_id );

		$this->assert_refused(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post_id,
					'title' => 'Agent title',
				)
			),
			self::FORBIDDEN
		);
		$this->assert_refused(
			$this->execute_ability(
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
			),
			self::FORBIDDEN
		);
		$this->assert_refused( $this->trash( $post_id ), self::FORBIDDEN );
		$this->assertSame( $before, $this->snapshot( $post_id ), 'The refused calls must change nothing.' );
	}

	public function test_a_draft_listed_by_a_draft_changeset_is_a_stub_for_a_draft_only_agent(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'About',
				'post_content' => self::PARAGRAPH,
			)
		);
		$this->changeset( 'draft', $this->listing( $post ) );

		$this->assert_draft_only_refused( $post );

		$this->publisher();
		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Publisher title',
				)
			)
		);
		$this->assertSame( 'draft', get_post_status( $post ), 'The listed draft keeps its status.' );
	}

	public function test_a_draft_listed_by_a_future_or_auto_draft_changeset_is_a_stub(): void {
		foreach ( array( 'future', 'auto-draft' ) as $status ) {
			$post = $this->admin_post(
				array(
					'post_status'  => 'draft',
					'post_title'   => 'About ' . $status,
					'post_content' => self::PARAGRAPH,
				)
			);
			$this->changeset( $status, $this->listing( $post ) );

			$this->assert_draft_only_refused( $post );
		}
	}

	public function test_a_draft_listed_only_by_a_published_or_trashed_changeset_is_an_ordinary_draft(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::PARAGRAPH,
			)
		);
		$this->changeset( 'publish', $this->listing( $post ) );
		$this->changeset( 'trash', $this->listing( $post ) );

		$this->draft_only();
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
	}

	public function test_a_changeset_with_malformed_content_lists_nothing(): void {
		$malformed = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::PARAGRAPH,
			)
		);
		$this->changeset( 'draft', '{"nav_menus_created_posts":{"value":[' . $malformed );
		$this->changeset( 'draft', '7' );
		$this->changeset( 'draft', '[' . $malformed . ']' );

		$this->draft_only();
		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $malformed,
					'title' => 'Agent title',
				)
			)
		);
	}

	/**
	 * Each form core reads with wp_parse_id_list() lists the post, so a draft-only agent is refused on it.
	 */
	public function test_a_listing_value_in_any_form_core_reads_lists_the_post(): void {
		$forms = array(
			'an object with the key 1'   => '{"nav_menus_created_posts":{"value":{"1":%d}}}',
			'an object with another key' => '{"nav_menus_created_posts":{"value":{"a":%d}}}',
			'a list with a negative ID'  => '{"nav_menus_created_posts":{"value":[-%d]}}',
			'a bare ID'                  => '{"nav_menus_created_posts":{"value":%d}}',
			'a comma-separated string'   => '{"nav_menus_created_posts":{"value":"1,%d"}}',
			'a list of strings'          => '{"nav_menus_created_posts":{"value":["%d"]}}',
		);

		foreach ( $forms as $label => $template ) {
			$post = $this->admin_post(
				array(
					'post_status'  => 'draft',
					'post_content' => self::PARAGRAPH,
				)
			);
			$id   = $this->changeset( 'draft', sprintf( $template, $post ) );

			$this->assertContains( $post, (array) MetaCaps::listed_stub_ids(), "Core reads $label, so the post is listed." );
			$this->assert_draft_only_refused( $post );

			$this->retire( $id );
		}
	}

	/**
	 * A setting whose entry or value is of any other type fails closed: no draft can be told apart, so an unrelated draft is refused too.
	 */
	public function test_a_listing_of_an_unexpected_type_refuses_every_draft(): void {
		$post  = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::PARAGRAPH,
			)
		);
		$forms = array(
			'a boolean value' => '{"nav_menus_created_posts":{"value":true}}',
			'a null value'    => '{"nav_menus_created_posts":{"value":null}}',
			'a float value'   => '{"nav_menus_created_posts":{"value":1.5}}',
			'no value key'    => '{"nav_menus_created_posts":{"type":"x"}}',
			'a scalar entry'  => '{"nav_menus_created_posts":"1"}',
		);

		foreach ( $forms as $label => $content ) {
			$id = $this->changeset( 'draft', $content );

			$this->assertNull( MetaCaps::listed_stub_ids(), "A listing with $label fails closed." );
			$this->assert_draft_only_refused( $post );

			$this->retire( $id );
		}
	}

	public function test_a_changeset_list_over_the_bound_treats_every_draft_as_a_stub(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::PARAGRAPH,
			)
		);
		for ( $i = 0; $i <= MetaCaps::MAX_CHANGESETS; $i++ ) {
			$this->changeset( 'draft', '{}' );
		}

		$this->assertNull( MetaCaps::listed_stub_ids() );
		$this->draft_only();
		$this->assert_refused(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			),
			self::FORBIDDEN
		);
	}

	public function test_core_builds_a_stub_and_a_listed_draft_that_both_count(): void {
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
		wp_set_current_user( $this->admin_id() );
		$manager = new \WP_Customize_Manager();
		$menus   = new \WP_Customize_Nav_Menus( $manager );

		$stub = $menus->insert_auto_draft_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'Core stub',
			)
		);
		$this->assertInstanceOf( \WP_Post::class, $stub );
		$this->assertTrue( MetaCaps::is_customizer_stub( $stub->ID ), 'Core writes the marker on its stub.' );

		// The list is written by core's own save of the changeset, with the draft listed in nav_menus_created_posts.
		$listed = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_type'   => 'page',
				'post_title'  => 'Listed by core',
			)
		);
		do_action( 'customize_register', $manager ); // Core registers the nav menu settings on this action.
		$manager->save_changeset_post(
			array(
				'status' => 'draft',
				'data'   => array(
					'nav_menus_created_posts' => array( 'value' => array( $listed ) ),
				),
			)
		);
		$this->assertTrue( MetaCaps::is_customizer_stub( $listed ), 'A draft that a changeset lists counts as a stub.' );

		$this->draft_only();
		$this->assert_refused(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $stub->ID,
					'title' => 'Agent title',
				)
			),
			self::FORBIDDEN
		);
		$this->assert_refused(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $listed,
					'title' => 'Agent title',
				)
			),
			self::FORBIDDEN
		);
	}

	/**
	 * A child page that is a stub keeps its parent's slug and trash refused for a draft-only agent. The parent is an ordinary draft.
	 */
	public function test_a_draft_parent_with_a_stub_child_cannot_move_or_be_trashed_by_a_draft_only_agent(): void {
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'parent-page',
			)
		);
		$child  = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent,
			)
		);
		add_post_meta( $child, self::MARKER, wp_generate_uuid4() );
		$refused = 'This page has child pages that are published, scheduled or private, or that WordPress may publish with a Customizer change. Changing its slug, trashing or restoring it would change their addresses. That needs the publish permission. Nothing was changed.';

		$this->draft_only();
		$this->assert_refused(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'   => $parent,
					'slug' => 'moved-page',
				)
			),
			'steadhand_refused_live_children',
			$refused
		);
		$this->assert_refused( $this->trash( $parent ), 'steadhand_refused_live_children', $refused );
		$this->assertSame( 'parent-page', get_post( $parent )->post_name, 'The slug must not move.' );
		$this->assertSame( 'draft', get_post_status( $parent ), 'The parent must not be trashed.' );
	}

	/**
	 * A child that a changeset lists, and that carries no marker, is live for its parent's address.
	 */
	public function test_a_draft_parent_with_a_listed_unmarked_child_cannot_be_moved_by_a_draft_only_agent(): void {
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'parent-page',
			)
		);
		$child  = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent,
			)
		);
		$this->changeset( 'draft', $this->listing( $child ) );

		$this->draft_only();
		$this->assert_refused(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'   => $parent,
					'slug' => 'moved-page',
				)
			),
			'steadhand_refused_live_children',
			self::LIVE_CHILDREN
		);
		$this->assertSame( 'parent-page', get_post( $parent )->post_name, 'The slug must not move.' );
	}

	/**
	 * The agent trashed its draft parent while the child was ordinary. The child then becomes a stub, so the restore is refused.
	 */
	public function test_a_draft_only_agent_cannot_restore_its_trashed_parent_once_a_child_is_a_stub(): void {
		$this->draft_only();
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'parent-page',
			)
		);
		$child  = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent,
			)
		);
		$this->assertIsArray( $this->trash( $parent ), 'The agent may trash the parent while its child is ordinary.' );

		add_post_meta( $child, self::MARKER, wp_generate_uuid4() );
		$this->assert_refused( $this->restore( $parent ), 'steadhand_refused_live_children', self::LIVE_CHILDREN );
		$this->assertSame( 'trash', get_post_status( $parent ), 'The parent stays in the trash.' );
	}

	/**
	 * Runs $work with each query whose text contains $needle made to fail: the statement is rewritten into invalid SQL. Errors are
	 * suppressed for the run. The previous last_error and the previous suppress state are put back afterwards.
	 *
	 * @param string   $needle The text that selects the query to fail.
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
	 * Runs $work while every query that contains $needle is blanked by the query filter: query() then returns false at once, with no
	 * error set. Error suppression and $wpdb->last_error are restored afterwards.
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
	 * A blanked changeset read, with no error set, must not look like "nothing is listed": the list is null and the draft-only agent is
	 * refused. The read also runs after a read that returned rows, which must not be reused.
	 */
	public function test_a_draft_is_refused_when_the_changeset_read_is_blanked(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::PARAGRAPH,
			)
		);

		$this->draft_only();
		$this->assertSame( array(), MetaCaps::listed_stub_ids(), 'Control: with the read working, nothing is listed.' );

		$this->with_blanked_query(
			'ORDER BY post_modified_gmt DESC',
			function () use ( $post ): void {
				$this->assertNull( MetaCaps::listed_stub_ids(), 'A blanked read returns null, not the rows of an earlier query.' );
				$this->assert_draft_only_refused( $post );
			}
		);
	}

	/**
	 * A blanked marker read, with no error set, makes the post a stub, and the draft-only agent is refused.
	 */
	public function test_a_draft_is_refused_when_the_marker_read_is_blanked(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::PARAGRAPH,
			)
		);

		$this->draft_only();
		$this->assertFalse( MetaCaps::is_customizer_stub( $post ), 'Control: with the read working, an ordinary draft is not a stub.' );

		$this->with_blanked_query(
			'SELECT DISTINCT post_id FROM',
			function () use ( $post ): void {
				$this->assertTrue( MetaCaps::is_customizer_stub( $post ), 'A blanked marker read makes the post a stub.' );
				$this->assert_draft_only_refused( $post );
			}
		);
	}

	/**
	 * A failed changeset read must not look like "nothing is listed". The draft is ordinary, so the control passes with the read working.
	 */
	public function test_a_draft_is_refused_when_the_changeset_read_fails(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::PARAGRAPH,
			)
		);

		$this->draft_only();
		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Control',
				)
			),
			'With the read working, the ordinary draft may be changed.'
		);

		$this->with_failing_query(
			'ORDER BY post_modified_gmt DESC',
			function () use ( $post ): void {
				$this->assertNull( MetaCaps::listed_stub_ids(), 'A failed read returns null, not an empty list.' );
				$this->assert_draft_only_refused( $post );
			}
		);
	}

	/**
	 * A failed marker read refuses the post, which is then treated as a stub.
	 */
	public function test_a_draft_is_refused_when_the_marker_read_fails(): void {
		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => self::PARAGRAPH,
			)
		);

		$this->with_failing_query(
			'SELECT DISTINCT post_id FROM',
			function () use ( $post ): void {
				$this->assertTrue( MetaCaps::is_customizer_stub( $post ), 'A failed marker read makes the post a stub.' );
				$this->assert_draft_only_refused( $post );
			}
		);
	}

	/**
	 * The marker read for the child alone fails, so the child is a stub and its live parent is refused. The parent itself is an ordinary
	 * draft, and its own marker read succeeds, so the refusal is the live-children one.
	 */
	public function test_a_parent_with_a_draft_child_is_refused_when_the_child_marker_read_fails(): void {
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'parent-page',
			)
		);
		$child  = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent,
			)
		);

		$this->draft_only();
		$this->with_failing_query(
			'post_id IN (' . $child . ')',
			function () use ( $parent ): void {
				$this->assert_refused(
					$this->execute_ability(
						self::UPDATE,
						array(
							'id'   => $parent,
							'slug' => 'moved-page',
						)
					),
					'steadhand_refused_live_children',
					self::LIVE_CHILDREN
				);
			}
		);
		$this->assertSame( 'parent-page', get_post( $parent )->post_name, 'The slug must not move.' );
	}

	public function test_a_draft_parent_with_an_ordinary_draft_child_can_still_be_changed(): void {
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'parent-page',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $parent,
			)
		);

		$this->draft_only();
		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'   => $parent,
					'slug' => 'moved-page',
				)
			)
		);
	}

	/**
	 * The writer runs its callback on the post it reads fresh. This test supplies its own callback, which writes the marker
	 * with $wpdb (so no cache is cleared for it) and then asks MetaCaps::edit_capability_for(). It shows that the check, run on
	 * the fresh post, sees a marker written just before it. The callback is the test's own, so this does not show what
	 * UpdatePost's callback does; test_a_marker_written_after_the_ability_checks_is_refused_by_the_real_write_check() does.
	 */
	public function test_the_writer_read_refuses_a_marker_written_just_before_the_check_runs(): void {
		global $wpdb;

		$this->draft_only();
		$post = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Before',
			)
		);
		$user = wp_get_current_user();

		$result = $this->in_write(
			function () use ( $post, $user, $wpdb ) {
				return PostWriter::update(
					$post,
					array( 'post_title' => 'Writer title' ),
					static function ( \WP_Post $current ) use ( $post, $user, $wpdb ): bool {
						$wpdb->insert(
							$wpdb->postmeta,
							array(
								'post_id'    => $post,
								'meta_key'   => self::MARKER,
								'meta_value' => wp_generate_uuid4(),
							)
						); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test: a row written behind the cache.
						$needed = MetaCaps::edit_capability_for( $current );

						return null !== $needed && Capabilities::user_has( $user, $needed );
					}
				);
			},
			Capabilities::WRITE_DRAFTS
		);

		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( 'Before', get_post( $post )->post_title, 'The writer must not write.' );
	}

	/**
	 * The real path: update-post, with the marker written at the writer's own fresh read in PostWriter::update(), which is after
	 * every check the ability makes and before the callback UpdatePost passes in. The callback is UpdatePost's object check, so the
	 * refusal comes from the writer's check. The marker is written with $wpdb, right after core has cleared the post's caches.
	 */
	public function test_a_marker_written_after_the_ability_checks_is_refused_by_the_real_write_check(): void {
		global $wpdb;

		$this->draft_only();
		$post  = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Before',
				'post_content' => self::PARAGRAPH,
			)
		);
		$fired = false;
		$hook  = static function ( int $id ) use ( $post, $wpdb, &$fired ): void {
			if ( $id !== $post || $fired ) {
				return;
			}

			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Test hook: finds the writer's own read.
				if ( PostWriter::class === ( $frame['class'] ?? '' ) && 'update' === ( $frame['function'] ?? '' ) ) {
					$fired = true;
					$wpdb->insert(
						$wpdb->postmeta,
						array(
							'post_id'    => $post,
							'meta_key'   => self::MARKER,
							'meta_value' => wp_generate_uuid4(),
						)
					); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test: a row written behind the cache.

					return;
				}
			}
		};

		add_action( 'clean_post_cache', $hook, 10, 1 );
		try {
			$result = $this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			);
		} finally {
			remove_action( 'clean_post_cache', $hook, 10 );
		}

		$this->assertTrue( $fired, 'The marker must be written inside PostWriter::update(), after the ability checks.' );
		$this->assert_refused( $result, self::FORBIDDEN );
		$this->assertSame( 'Before', get_post( $post )->post_title, 'The writer must not write.' );
	}

	/**
	 * PostWriter::untrash() decides the restore on the stored marker, with an always-true caller check.
	 */
	public function test_untrash_refuses_a_draft_stub_for_an_agent_without_publish_and_allows_it_with_publish(): void {
		$this->draft_only();
		$post = $this->stub( 'draft' );
		$this->assertIsArray( $this->trash( $post ) );
		add_post_meta( $post, self::MARKER, wp_generate_uuid4() );

		$refused = $this->in_write(
			static fn () => PostWriter::untrash( $post, 'draft', static fn (): bool => true ),
			Capabilities::TRASH
		);
		$this->assert_refused( $refused, self::FORBIDDEN, 'Restoring a draft that WordPress may publish with a Customizer change needs steadhand_publish as well as steadhand_trash, and this agent does not hold steadhand_publish. Nothing was changed.' );
		$this->assertSame( 'trash', get_post_status( $post ) );

		// The restore is the trashing agent's own, so the publisher trashes its own stub and restores it.
		$this->publisher();
		$mine = $this->stub( 'draft', wp_generate_uuid4() );
		$this->assertIsArray( $this->trash( $mine ) );
		$allowed = $this->in_write(
			static fn () => PostWriter::untrash( $mine, 'draft', static fn (): bool => true ),
			Capabilities::TRASH
		);
		$this->assertIsArray( $allowed );
		$this->assertSame( 'draft', get_post_status( $mine ) );
	}

	public function test_undo_of_a_term_change_on_a_stub_is_refused_for_a_draft_only_agent_and_allowed_with_publish(): void {
		$agent = $this->draft_only();
		$post  = $this->stub( 'draft' );
		$tag   = $this->tag();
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
		$entry = (int) $this->latest_row( $agent )['id'];
		add_post_meta( $post, self::MARKER, wp_generate_uuid4() );

		$this->assert_refused( $this->execute_ability( self::UNDO, array( 'id' => $entry ) ), self::FORBIDDEN );
		$this->assertSame( array( $tag ), $this->term_ids( $post ), 'The undo must change nothing.' );

		$this->publisher();
		$stub = $this->stub( 'draft', wp_generate_uuid4() );
		$this->assertIsArray(
			$this->execute_ability(
				self::TERMS,
				array(
					'id'       => $stub,
					'taxonomy' => 'post_tag',
					'terms'    => array( $tag ),
				)
			)
		);
		$own = (int) $this->latest_row( get_current_user_id() )['id'];

		$this->assertIsArray( $this->execute_ability( self::UNDO, array( 'id' => $own ) ) );
		$this->assertSame( array(), $this->term_ids( $stub ), 'The publisher undoes its own term change on the stub.' );
		$this->assertSame( 'draft', get_post_status( $stub ) );
	}

	public function test_undo_of_a_featured_image_change_on_a_stub_is_refused_for_a_draft_only_agent_and_allowed_with_publish(): void {
		$agent = $this->draft_only();
		$post  = $this->stub( 'draft' );
		$first = $this->image();
		$this->assertIsArray(
			$this->execute_ability(
				self::FEATURED,
				array(
					'id'       => $post,
					'media_id' => $first,
				)
			)
		);
		$entry = (int) $this->latest_row( $agent )['id'];
		add_post_meta( $post, self::MARKER, wp_generate_uuid4() );

		$this->assert_refused( $this->execute_ability( self::UNDO, array( 'id' => $entry ) ), self::FORBIDDEN );
		$this->assertSame( $first, (int) get_post_thumbnail_id( $post ), 'The undo must change nothing.' );

		$this->publisher();
		$stub = $this->stub( 'draft', wp_generate_uuid4() );
		$this->assertIsArray(
			$this->execute_ability(
				self::FEATURED,
				array(
					'id'       => $stub,
					'media_id' => $this->image(),
				)
			)
		);
		$own = (int) $this->latest_row( get_current_user_id() )['id'];

		$this->assertIsArray( $this->execute_ability( self::UNDO, array( 'id' => $own ) ) );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $stub ), 'The publisher undoes the featured image on the stub.' );
	}

	public function test_a_pending_stub_can_be_trashed_and_restored_with_publish_and_comes_back_pending(): void {
		$this->publisher();
		$post = $this->stub( 'pending', wp_generate_uuid4() );

		$this->assertIsArray( $this->trash( $post ) );
		$this->assertIsArray( $this->restore( $post ) );
		$this->assertSame( 'pending', get_post_status( $post ) );
	}

	public function test_a_draft_only_agent_cannot_trash_a_pending_stub(): void {
		$this->draft_only();
		$post = $this->stub( 'pending', wp_generate_uuid4() );

		$this->assert_refused( $this->trash( $post ), self::FORBIDDEN );
		$this->assertSame( 'pending', get_post_status( $post ) );
	}

	public function test_a_pending_stub_trashed_by_a_publisher_cannot_be_restored_once_the_publisher_lacks_publish(): void {
		$this->publisher();
		$post = $this->stub( 'pending', wp_generate_uuid4() );
		$this->assertIsArray( $this->trash( $post ) );

		wp_get_current_user()->remove_cap( Capabilities::PUBLISH );
		$this->assert_refused(
			$this->restore( $post ),
			self::FORBIDDEN,
			'Restoring a draft that WordPress may publish with a Customizer change needs steadhand_publish as well as steadhand_trash, and this agent does not hold steadhand_publish. Nothing was changed.'
		);
		$this->assertSame( 'trash', get_post_status( $post ), 'The pending stub stays in the trash.' );
	}

	public function test_a_stub_that_was_live_before_its_trash_is_restored_live_by_a_publisher(): void {
		$this->publisher();
		$post = $this->stub( 'publish', wp_generate_uuid4() );

		$this->assertIsArray( $this->trash( $post ) );
		$this->assertIsArray( $this->restore( $post ) );
		$this->assertSame( 'publish', get_post_status( $post ) );
	}

	public function test_refusals_on_a_stub_write_no_revision_and_leave_no_change_recorded(): void {
		$agent     = $this->draft_only();
		$post      = $this->stub( 'draft', wp_generate_uuid4() );
		$revisions = count( wp_get_post_revisions( $post ) );
		$last      = $this->last_log_id( $agent );

		$this->assert_refused(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			),
			self::FORBIDDEN
		);
		$this->assert_refused( $this->trash( $post ), self::FORBIDDEN );

		$this->assertSame( $revisions, count( wp_get_post_revisions( $post ) ), 'A refused call saves no revision.' );
		$rows    = $this->log_rows_after( $agent, $last );
		$blocked = array_filter( $rows, static fn( array $row ): bool => Entry::RESULT_BLOCKED === $row['result'] );
		$this->assertCount( 2, $rows, 'Each of the two refused calls leaves one change-log row.' );
		$this->assertCount( 2, $blocked, 'Both rows are blocked.' );
		foreach ( $rows as $row ) {
			$this->assertNotContains( $row['result'], array( Entry::RESULT_OK, Entry::RESULT_FIXED ), 'A refused call is never logged as a change.' );
			$this->assertSame( 0, (int) $row['snapshot_id'], 'A refused call takes no snapshot.' );
		}
		$this->assertSame( 'draft', get_post_status( $post ) );
	}

	/**
	 * The ID of the agent's newest change-log row, or 0.
	 *
	 * @param int $user_id User ID.
	 */
	private function last_log_id( int $user_id ): int {
		global $wpdb;

		$table = Schema::table();

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(id), 0) FROM {$table} WHERE user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed.
	}

	/**
	 * The agent's change-log rows stored after the given ID, oldest first.
	 *
	 * @param int $user_id User ID.
	 * @param int $after   Row ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function log_rows_after( int $user_id, int $after ): array {
		global $wpdb;

		$table = Schema::table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND id > %d ORDER BY id", $user_id, $after ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed.
	}

	/**
	 * The term IDs the post has in post_tag, sorted.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	private function term_ids( int $post_id ): array {
		$ids = wp_get_object_terms( $post_id, 'post_tag', array( 'fields' => 'ids' ) );
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		sort( $ids );

		return $ids;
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

// phpcs:enable
