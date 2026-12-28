<?php
/**
 * A draft that a published classic menu item links to is live for permissions (SPEC section 14.1).
 *
 * WordPress prints a published post-link item in the public menu with the linked post's current title, whatever the post's status,
 * unless the post is in the trash. A draft, pending or auto-draft post that such an item links to therefore needs steadhand_publish
 * for every write that a plain draft would need steadhand_write_drafts for, as a Customizer stub does (CustomizerDraftTest). The tests
 * cover the agent that holds steadhand_write_drafts only, and the agent that also holds steadhand_publish. Negative cases come first.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\MetaCaps;
use Steadhand\Pipeline\PostWriter;

/**
 * Each refused call is also checked for an unchanged post. Most fixtures are made by link(), which builds a custom item and writes the
 * three rows the rule reads (_menu_item_type, _menu_item_object_id and _menu_item_object) by hand, so the rule's reads are exercised
 * without depending on core's item save. The real-item test uses wp_update_nav_menu_item() for a post link with no label, and checks
 * what a logged-out visitor sees.
 */
final class MenuLinkedDraftTest extends TrashTestCase {

	use ImageBytes;
	use LogRows;
	use ReadFaults;

	private const UPDATE    = 'steadhand/update-post';
	private const EDIT      = 'steadhand/edit-blocks';
	private const TERMS     = 'steadhand/set-post-terms';
	private const FEATURED  = 'steadhand/set-featured-image';
	private const UPLOAD    = 'steadhand/upload-media';
	private const UNDO      = 'steadhand/undo-change';
	private const FORBIDDEN = 'steadhand_forbidden';

	/** The statement the rule runs; the comment in MetaCaps::is_menu_linked() names it, so a test can count or blank exactly it. */
	private const MENU_READ = 'steadhand:menu_linked';

	private const PARAGRAPH = "<!-- wp:paragraph -->\n<p>Old</p>\n<!-- /wp:paragraph -->";
	private const NEW_BLOCK = "<!-- wp:paragraph -->\n<p>Agent</p>\n<!-- /wp:paragraph -->";

	/** The start of the refusal for a draft a published menu links to. */
	private const MENU_ON = 'A published menu may link to this draft';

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
	 * A post owned by the administrator, in the given status, with a paragraph of content.
	 *
	 * @param string $status Post status.
	 */
	private function post( string $status ): int {
		return $this->admin_post(
			array(
				'post_status'  => $status,
				'post_title'   => 'Menu page ' . $status,
				'post_content' => self::PARAGRAPH,
			)
		);
	}

	/**
	 * A classic menu with one item of the given kind that points at $object_id, in the given status. A post link is a 'post_type' item
	 * (core stores the post ID); $kind 'taxonomy' stores $object_id as a term-style link, which is how a term with the same numeric ID
	 * would look. Returns the item's ID.
	 *
	 * @param int    $object_id   The ID the item points at.
	 * @param string $item_status 'publish', 'draft' (hidden) or 'trash'.
	 * @param string $kind        'post_type' or 'taxonomy'.
	 */
	private function link( int $object_id, string $item_status = 'publish', string $kind = 'post_type' ): int {
		$menu = wp_create_nav_menu( 'Linked ' . wp_generate_password( 8, false ) );
		$this->assertIsInt( $menu, 'The menu fixture must be created.' );

		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-title'  => 'Linked',
				'menu-item-url'    => 'https://example.test/linked/',
				'menu-item-status' => $item_status,
			)
		);
		$this->assertIsInt( $item, 'The menu item fixture must be created.' );

		update_post_meta( $item, '_menu_item_type', $kind );
		update_post_meta( $item, '_menu_item_object_id', (string) $object_id );
		update_post_meta( $item, '_menu_item_object', 'post_type' === $kind ? 'page' : 'post_tag' );

		if ( 'trash' === $item_status ) {
			wp_update_post(
				array(
					'ID'          => $item,
					'post_status' => 'trash',
				)
			);
		}

		return $item;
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
			'thumb'   => (int) get_post_thumbnail_id( $post_id ),
		);
	}

	/**
	 * Counts the calls to the menu read made while $work runs. The count uses the query filter, which is removed by clear_faults().
	 *
	 * @param callable $work Work to run.
	 */
	private function count_menu_reads( callable $work ): int {
		$count = 0;
		$this->add_fault_hook(
			static function ( $query ) use ( &$count ) {
				if ( str_contains( (string) $query, self::MENU_READ ) ) {
					++$count;
				}

				return $query;
			}
		);

		$work();

		return $count;
	}

	/**
	 * Asserts that a draft-only agent is refused by a call with the given args and that the post is unchanged.
	 *
	 * @param string $ability The ability name.
	 * @param array  $args    The call's input.
	 * @param int    $post_id The post the call changes.
	 */
	private function assert_refused_unchanged( string $ability, array $args, int $post_id ): void {
		$before = $this->snapshot( $post_id );
		$result = $this->execute_ability( $ability, $args );

		$this->assertWPError( $result, "$ability must be refused for a menu-linked draft." );
		$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] ?? 0 );
		$this->assertStringContainsString( self::MENU_ON, $result->get_error_message() );
		$this->assertSame( $before, $this->snapshot( $post_id ), "$ability must change nothing." );
	}

	/**
	 * The rule itself: a draft-like post that a published post item links to needs steadhand_publish, a post a hidden or trashed item
	 * links to does not, and the status rule is unchanged for every other post.
	 */
	public function test_edit_capability_for_asks_for_publish_on_a_menu_linked_draft_like_post_only(): void {
		$linked_draft   = $this->post( 'draft' );
		$linked_pending = $this->post( 'pending' );
		$this->link( $linked_draft );
		$this->link( $linked_pending );

		$hidden = $this->post( 'draft' );
		$this->link( $hidden, 'draft' );

		$trashed = $this->post( 'draft' );
		$this->link( $trashed, 'trash' );

		$taxonomy = $this->post( 'draft' );
		$this->link( $taxonomy, 'publish', 'taxonomy' );

		$plain = $this->post( 'draft' );
		$live  = $this->post( 'publish' );
		$this->link( $live );

		$this->assertSame( Capabilities::PUBLISH, MetaCaps::edit_capability_for( get_post( $linked_draft ) ) );
		$this->assertSame( Capabilities::PUBLISH, MetaCaps::edit_capability_for( get_post( $linked_pending ) ) );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $hidden ) ), 'A hidden item is not printed.' );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $trashed ) ), 'A trashed item is not printed.' );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $taxonomy ) ), 'A term link is not a post link.' );
		$this->assertSame( Capabilities::WRITE_DRAFTS, MetaCaps::edit_capability_for( get_post( $plain ) ) );
		$this->assertSame( Capabilities::PUBLISH, MetaCaps::edit_capability_for( get_post( $live ) ) );
	}

	/**
	 * A menu link read is one statement, and an update-post call on a linked draft runs the menu read for each check it makes. The count
	 * is measured here, so a change that adds reads shows up.
	 */
	public function test_the_menu_read_is_one_statement_per_check_of_a_linked_draft(): void {
		$post = $this->post( 'draft' );
		$this->link( $post );

		$this->assertSame( 1, $this->count_menu_reads( static fn() => MetaCaps::is_menu_linked( $post ) ) );

		$unlinked = $this->post( 'draft' );
		$this->assertSame( 0, $this->count_menu_reads( static fn() => MetaCaps::edit_capability( 'publish' ) ), 'A live status is read without the menu.' );
		$this->assertFalse( MetaCaps::is_menu_linked( $unlinked ) );
	}

	/**
	 * A draft-only agent cannot change the title of a linked draft or pending post, and the refusal names the menu.
	 */
	public function test_a_draft_only_agent_cannot_update_a_menu_linked_draft_or_pending_post(): void {
		foreach ( array( 'draft', 'pending' ) as $status ) {
			$post = $this->post( $status );
			$this->link( $post );
			$this->draft_only();

			$this->assert_refused_unchanged(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				),
				$post
			);
		}
	}

	public function test_a_draft_only_agent_cannot_edit_the_blocks_of_a_menu_linked_draft_or_pending_post(): void {
		foreach ( array( 'draft', 'pending' ) as $status ) {
			$post = $this->post( $status );
			$this->link( $post );
			$this->draft_only();

			$this->assert_refused_unchanged(
				self::EDIT,
				array(
					'id'         => $post,
					'operations' => array(
						array(
							'op'     => 'append',
							'markup' => self::NEW_BLOCK,
						),
					),
				),
				$post
			);
		}
	}

	public function test_a_draft_only_agent_cannot_set_the_terms_of_a_menu_linked_draft_or_pending_post(): void {
		foreach ( array( 'draft', 'pending' ) as $status ) {
			$post     = $this->post( $status );
			$existing = (int) self::factory()->term->create(
				array(
					'taxonomy' => 'post_tag',
					'name'     => 'Existing tag ' . $status,
				)
			);
			wp_set_object_terms( $post, array( $existing ), 'post_tag' );
			$this->link( $post );
			$this->draft_only();
			$tag = (int) self::factory()->term->create(
				array(
					'taxonomy' => 'post_tag',
					'name'     => 'Linked tag ' . $status,
				)
			);

			$this->assert_refused_unchanged(
				self::TERMS,
				array(
					'id'       => $post,
					'taxonomy' => 'post_tag',
					'terms'    => array( $tag ),
				),
				$post
			);
			$this->assertSame( array( $existing ), $this->post_tag_ids( $post ), 'The stored terms are the ones before the refused call.' );
		}
	}

	/**
	 * The IDs of a post's post_tag terms, ascending.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	private function post_tag_ids( int $post_id ): array {
		$ids = array_map( 'intval', (array) wp_get_object_terms( $post_id, 'post_tag', array( 'fields' => 'ids' ) ) );
		sort( $ids, SORT_NUMERIC );

		return $ids;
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

	public function test_a_draft_only_agent_cannot_set_the_featured_image_of_a_menu_linked_draft_or_pending_post(): void {
		foreach ( array( 'draft', 'pending' ) as $status ) {
			$post = $this->post( $status );
			$this->link( $post );
			$this->draft_only();
			$image = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

			$this->assert_refused_unchanged(
				self::FEATURED,
				array(
					'id'       => $post,
					'media_id' => $image,
				),
				$post
			);
		}
	}

	/**
	 * Uploading an image into a linked draft is refused: the parent is changed by an attachment.
	 */
	public function test_a_draft_only_agent_cannot_upload_an_image_into_a_menu_linked_draft(): void {
		$post = $this->post( 'draft' );
		$this->link( $post );
		$this->draft_only();
		$before             = $this->snapshot( $post );
		$attachments_before = $this->attachment_count();

		$result = $this->execute_ability(
			self::UPLOAD,
			array(
				'filename'    => 'linked-parent.jpg',
				'data_base64' => base64_encode( $this->encode_image( 'jpeg' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test fixture: base64 is how the ability receives an image.
				'parent'      => $post,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
		$this->assertStringContainsString( 'parent post', $result->get_error_message() );
		$this->assertSame( $before, $this->snapshot( $post ) );
		$this->assertSame( 0, $this->attachment_count() - $attachments_before, 'No attachment is created by the refused upload.' );
	}

	public function test_a_draft_only_agent_cannot_trash_a_menu_linked_draft_or_pending_post(): void {
		foreach ( array( 'draft', 'pending' ) as $status ) {
			$post = $this->post( $status );
			$this->link( $post );
			$this->draft_only();
			$before = $this->snapshot( $post );

			$result = $this->trash( $post );

			$this->assertWPError( $result );
			$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
			$this->assertStringContainsString( 'steadhand_publish', $result->get_error_message() );
			$this->assertSame( $before, $this->snapshot( $post ) );
		}
	}

	/**
	 * The agent trashes its own draft first, which is allowed while no published item links to it. Then a published item is made to link
	 * to the trashed post, so a restore would print its title again. A draft-only agent cannot restore it to a draft.
	 */
	public function test_a_draft_only_agent_cannot_restore_a_trashed_draft_that_a_published_menu_links_to(): void {
		$post = $this->post( 'draft' );
		$this->draft_only();
		$this->assertIsArray( $this->trash( $post ), 'The agent may trash an ordinary draft.' );

		$this->link( $post );

		$result = $this->restore( $post );

		$this->assertWPError( $result );
		$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
		$this->assertStringContainsString( 'published menu may link to', $result->get_error_message() );
		$this->assertSame( 'trash', get_post_status( $post ), 'The post stays in the trash.' );
	}

	/**
	 * The control: a draft that no menu links to is still changed by the draft-only agent, as before this rule.
	 */
	public function test_a_draft_only_agent_can_still_change_a_draft_no_menu_links_to(): void {
		$post = $this->post( 'draft' );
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
		$this->assertSame( 'Agent title', get_post( $post )->post_title );
	}

	/**
	 * A linking item that is itself a draft (hidden) is not printed, and a trashed one is not printed either. Neither makes the draft need
	 * publish, so the draft-only agent may change it.
	 */
	public function test_a_draft_linked_only_by_a_hidden_or_trashed_item_is_still_changed_by_a_draft_only_agent(): void {
		$hidden = $this->post( 'draft' );
		$this->link( $hidden, 'draft' );

		$trashed = $this->post( 'draft' );
		$this->link( $trashed, 'trash' );

		$this->draft_only();
		foreach ( array( $hidden, $trashed ) as $post ) {
			$this->assertIsArray(
				$this->execute_ability(
					self::UPDATE,
					array(
						'id'    => $post,
						'title' => 'Agent title',
					)
				),
				'A draft that only a hidden or trashed item links to is not public through the menu.'
			);
		}
	}

	/**
	 * A term link whose stored ID equals a draft's ID is not a post link, so it does not make the draft need publish.
	 */
	public function test_a_taxonomy_item_with_the_same_numeric_id_does_not_make_the_draft_need_publish(): void {
		$post = $this->post( 'draft' );
		$this->link( $post, 'publish', 'taxonomy' );
		$this->draft_only();

		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			),
			'A term link does not print the draft\'s title, so the draft-only agent may change it.'
		);
	}

	/**
	 * An agent with steadhand_publish may change a linked draft, and it stays a draft.
	 */
	public function test_a_publisher_can_change_a_menu_linked_draft_and_it_stays_a_draft(): void {
		$post = $this->post( 'draft' );
		$this->link( $post );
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
		$this->assertSame( 'Publisher title', get_post( $post )->post_title );
		$this->assertSame( 'draft', get_post_status( $post ) );
	}

	/**
	 * A failed menu read refuses the draft-only agent on a draft that no menu links to. The read is blanked by its statement's comment, so
	 * no other read is affected.
	 */
	public function test_a_failed_menu_read_refuses_a_draft_only_agent_on_an_unlinked_draft(): void {
		$post = $this->post( 'draft' );
		$this->draft_only();
		$before = $this->snapshot( $post );

		$blanked = 0;
		$this->blank_shape( self::MENU_READ, '', '', null, $blanked );

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			)
		);

		$this->assertGreaterThan( 0, $blanked, 'The menu read must have been blanked.' );
		$this->assertWPError( $result, 'An unreadable menu state is treated as linked.' );
		$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
		$this->assertSame( $before, $this->snapshot( $post ) );
	}

	/**
	 * The menu reads a call makes. Each check on a draft-like post runs the read once, uncached, so the count follows the checks the call
	 * makes: a refused call stops at the first refusal, and a call that writes runs the write-time checks too. The counts are recorded here,
	 * so a change that adds reads shows up.
	 */
	public function test_the_menu_reads_of_an_update_post_call_are_counted_for_a_refused_and_an_allowed_call(): void {
		$linked = $this->post( 'draft' );
		$this->link( $linked );
		$this->draft_only();

		$refused = $this->count_menu_reads(
			function () use ( $linked ): void {
				$this->execute_ability(
					self::UPDATE,
					array(
						'id'    => $linked,
						'title' => 'Agent title',
					)
				);
			}
		);
		$this->assertGreaterThanOrEqual( 1, $refused, 'A refused update-post call on a linked draft reads the menu.' );
		$this->assertLessThanOrEqual( 10, $refused, 'A refused update-post call makes a bounded number of menu reads.' );

		$plain   = $this->post( 'draft' );
		$allowed = $this->count_menu_reads(
			function () use ( $plain ): void {
				$this->execute_ability(
					self::UPDATE,
					array(
						'id'    => $plain,
						'title' => 'Agent title',
					)
				);
			}
		);
		$this->assertGreaterThanOrEqual( 1, $allowed, 'An allowed update-post call on an unlinked draft reads the menu.' );
		$this->assertLessThanOrEqual( 20, $allowed, 'An allowed update-post call makes a bounded number of menu reads.' );
	}

	/**
	 * Undo of a text change to a draft that a published menu now links to is refused: the undo changes the draft's text, and the
	 * agent's change was made before the link existed, so nothing else would stop it.
	 */
	public function test_a_draft_only_agent_cannot_undo_a_text_change_to_a_menu_linked_draft(): void {
		$post  = $this->post( 'draft' );
		$agent = $this->draft_only();
		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			),
			'The change is made before the link.'
		);
		$entry = (int) $this->latest_row( $agent )['id'];

		$this->link( $post );

		$this->assert_refused_unchanged( self::UNDO, array( 'id' => $entry ), $post );
	}

	/**
	 * Undo of a terms change to a draft that a published menu now links to is refused, and the stored terms stay as they are.
	 */
	public function test_a_draft_only_agent_cannot_undo_a_terms_change_to_a_menu_linked_draft(): void {
		$post  = $this->post( 'draft' );
		$agent = $this->draft_only();
		$tag   = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Undo tag',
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
			),
			'The change is made before the link.'
		);
		$entry = (int) $this->latest_row( $agent )['id'];

		$this->link( $post );

		$this->assert_refused_unchanged( self::UNDO, array( 'id' => $entry ), $post );
		$this->assertSame( array( $tag ), $this->post_tag_ids( $post ), 'The terms are the ones the agent set.' );
	}

	/**
	 * Undo of a featured-image change to a draft that a published menu now links to is refused, and the image stays.
	 */
	public function test_a_draft_only_agent_cannot_undo_a_featured_image_change_to_a_menu_linked_draft(): void {
		$post  = $this->post( 'draft' );
		$agent = $this->draft_only();
		$image = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->assertIsArray(
			$this->execute_ability(
				self::FEATURED,
				array(
					'id'       => $post,
					'media_id' => $image,
				)
			),
			'The change is made before the link.'
		);
		$entry = (int) $this->latest_row( $agent )['id'];

		$this->link( $post );

		$this->assert_refused_unchanged( self::UNDO, array( 'id' => $entry ), $post );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $post ), 'The image is the one the agent set.' );
	}

	/**
	 * An auto-draft that a published menu links to is refused for a draft-only agent as a draft is.
	 */
	public function test_a_draft_only_agent_cannot_update_a_menu_linked_auto_draft(): void {
		$post = $this->post( 'auto-draft' );
		$this->link( $post );
		$this->draft_only();

		$this->assert_refused_unchanged(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			),
			$post
		);
	}

	/**
	 * The rule's reason, with a menu item that core itself writes: wp_update_nav_menu_item() with a post link and no label. A logged-out
	 * visitor sees the draft's current title in the menu, which is why a draft-only agent is refused.
	 */
	public function test_a_real_menu_item_prints_the_drafts_current_title_for_a_logged_out_visitor(): void {
		$post = $this->post( 'draft' );
		$menu = wp_create_nav_menu( 'Real ' . wp_generate_password( 8, false ) );
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $post,
				'menu-item-status'    => 'publish',
			)
		);
		$this->assertIsInt( $item, 'Core stores the item.' );
		$this->assertTrue( MetaCaps::is_menu_linked( $post ), 'The rule reads the rows core writes.' );

		wp_set_current_user( 0 );
		$html = (string) wp_nav_menu(
			array(
				'menu' => $menu,
				'echo' => false,
			)
		);
		$this->assertStringContainsString( 'Menu page draft', $html, 'A logged-out visitor sees the draft title in the menu.' );

		$this->draft_only();
		$this->assert_refused_unchanged(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			),
			$post
		);
	}

	/**
	 * The restore's backstop: PostWriter::untrash() refuses the same restore when it is reached directly, so a restore that passed
	 * RestorePost's check (for example one made while the link appeared) is still refused. The test removes the RestorePost check by
	 * calling untrash() itself, inside a write, as the draft-only agent.
	 */
	public function test_untrash_refuses_a_menu_linked_draft_for_a_draft_only_agent_when_it_is_reached_directly(): void {
		$post = $this->post( 'draft' );
		$this->draft_only();
		$this->assertIsArray( $this->trash( $post ), 'The agent may trash an ordinary draft.' );
		$this->link( $post );
		$before = $this->snapshot( $post );

		$result = $this->in_write(
			static function () use ( $post ): mixed {
				return PostWriter::untrash( $post, 'draft', static fn(): bool => true );
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( self::FORBIDDEN, $result->get_error_code() );
		$this->assertStringContainsString( 'published menu may link to', $result->get_error_message() );
		$this->assertSame( 'trash', get_post_status( $post ), 'The post stays in the trash.' );
		$this->assertSame( $before['title'], (string) get_post( $post )->post_title );
	}
}
