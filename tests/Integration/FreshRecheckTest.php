<?php
/**
 * A write checks the caller again on the post as it is read for the write. A post that changed after the caller's check, such
 * as a draft that was published behind the object cache, is refused and nothing is written.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\UndoEntry;
use Steadhand\Capabilities;
use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Registry;
use Steadhand\Guardrails\Result;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Pipeline\Pipeline;
use Steadhand\Pipeline\PostWriter;

/**
 * Covers the fix that makes every post write authorize on the uncached post, immediately before the write (SPEC section 7).
 * The fixture changes the row with the database alone, so the object cache still holds the post the caller saw.
 */
final class FreshRecheckTest extends PostWriteTestCase {

	private const UPDATE  = 'steadhand/update-post';
	private const EDIT    = 'steadhand/edit-blocks';
	private const TRASH   = 'steadhand/trash-post';
	private const RESTORE = 'steadhand/restore-post';

	/** Two paragraphs, so edit-blocks has a block to replace. */
	private const TWO = "<!-- wp:paragraph -->\n<p>One</p>\n<!-- /wp:paragraph -->\n<!-- wp:paragraph -->\n<p>Two</p>\n<!-- /wp:paragraph -->";

	/**
	 * A paragraph block with the given text.
	 *
	 * @param string $text Text.
	 */
	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * A draft owned by the current user, which must be an agent.
	 */
	private function agent_draft(): int {
		return self::factory()->post->create(
			array(
				'post_author'  => get_current_user_id(),
				'post_status'  => 'draft',
				'post_title'   => 'Draft title',
				'post_content' => self::TWO,
			)
		);
	}

	/**
	 * Sets a post's status in the row alone. The object cache keeps the post as it was, as it would after another request.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  Status to store.
	 */
	private function status_behind_cache( int $post_id, string $status ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
	}

	/**
	 * The title and content of every revision of a post, read from the table, joined. The attempted text must not be in any of them.
	 *
	 * @param int $post_id Post ID.
	 */
	private function revision_text( int $post_id ): string {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_title, post_content FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'", $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table; an uncached read on purpose.

		return implode( "\n", array_map( static fn( array $row ): string => $row['post_title'] . "\n" . $row['post_content'], $rows ) );
	}

	/**
	 * The number of trash status rows a post has, read from the table.
	 *
	 * @param int $post_id Post ID.
	 */
	private function trash_status_rows( int $post_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $post_id, '_wp_trash_meta_status' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table; an uncached read on purpose.
	}

	public function test_update_post_refuses_a_draft_published_behind_the_cache_and_writes_nothing(): void {
		$agent = $this->act_as_agent();
		$post  = $this->agent_draft();
		// A revision that already holds the row's text, so the write's before-snapshot has nothing to insert. Without it the
		// snapshot inserts a revision, and that insert cleans the cache, which hides the bug this test is about.
		wp_save_post_revision( $post );
		get_post( $post );
		$this->status_behind_cache( $post, 'publish' );
		$before    = $this->row( $post );
		$revisions = $this->revision_ids_uncached( $post );

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			)
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( $revisions, $this->revision_ids_uncached( $post ) );
		$this->assertStringNotContainsString( 'Agent title', $this->revision_text( $post ) );

		// The pipeline refuses the call before its snapshot, so the change log holds a blocked row with no snapshot.
		$logged = $this->latest_row( $agent );
		$this->assertSame( Entry::RESULT_BLOCKED, $logged['result'] );
		$this->assertSame( 'post', $logged['object_type'] );
		$this->assertSame( $post, (int) $logged['object_id'] );
		$this->assertSame( '0', (string) $logged['snapshot_id'] );
	}

	public function test_update_post_refuses_a_draft_published_behind_the_cache_when_revisions_are_off(): void {
		add_filter( 'wp_revisions_to_keep', static fn(): int => 0 );
		$this->act_as_agent();
		$post = $this->agent_draft();
		get_post( $post );
		$this->status_behind_cache( $post, 'publish' );
		$before = $this->row( $post );

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			)
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_update_post_on_a_full_revision_list_is_refused_before_any_revision_is_saved(): void {
		add_filter( 'wp_revisions_to_keep', static fn(): int => 3 );
		$agent = $this->act_as_agent();
		$post  = $this->agent_draft();
		for ( $i = 1; $i <= 3; ++$i ) {
			wp_update_post(
				array(
					'ID'         => $post,
					'post_title' => "Draft $i",
				)
			);
		}
		$this->assertCount( 3, $this->revision_ids_uncached( $post ), 'Three revisions must be stored before the call.' );

		get_post( $post );
		$this->status_behind_cache( $post, 'publish' );
		$before    = $this->row( $post );
		$revisions = $this->revision_ids_uncached( $post );

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			)
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		// A new revision would push the oldest one out of a list of three. The ID list must be the same, in the same order.
		$this->assertSame( $revisions, $this->revision_ids_uncached( $post ) );
		$this->assertSame( '0', (string) $this->latest_row( $agent )['snapshot_id'] );
	}

	public function test_every_write_ability_that_works_on_a_post_lists_its_post_ids(): void {
		// The pipeline makes these posts fresh before the object check. A write on a post that did not list its IDs would
		// decide on a cached post, so each one must say which posts it uses. A write that names no post is listed here too.
		$on_a_post = array(
			'steadhand/update-post',
			'steadhand/edit-blocks',
			'steadhand/trash-post',
			'steadhand/restore-post',
			'steadhand/set-post-terms',
			'steadhand/set-featured-image',
			'steadhand/upload-media',
			'steadhand/update-menu',
			'steadhand/undo-change',
		);
		$no_post   = array( 'steadhand/create-post', 'steadhand/update-option' );
		$overrode  = array();
		$registry  = ( new \Steadhand\Plugin() )->registry();

		foreach ( $registry->abilities() as $ability ) {
			if ( $ability->annotations()['readonly'] ) {
				continue;
			}

			$declared = ( new \ReflectionMethod( $ability, 'fresh_post_ids' ) )->getDeclaringClass()->getName();
			$lists    = \Steadhand\Abilities\Ability::class !== $declared;
			if ( $lists ) {
				$overrode[] = $ability->name();
			}

			if ( in_array( $ability->name(), $on_a_post, true ) ) {
				$this->assertTrue( $lists, $ability->name() . ' works on a post and must list its post IDs in fresh_post_ids().' );
			} else {
				$this->assertContains( $ability->name(), $no_post, $ability->name() . ' is a write that is not known to name a post. List it in one of the two lists.' );
				$this->assertFalse( $lists, $ability->name() . ' names no post and must not list post IDs.' );
			}
		}

		$this->assertEqualsCanonicalizing( $on_a_post, $overrode );
	}

	public function test_edit_blocks_refuses_a_draft_published_behind_the_cache_and_writes_nothing(): void {
		$this->act_as_agent();
		$post = $this->agent_draft();
		get_post( $post );
		$this->status_behind_cache( $post, 'publish' );
		$before = $this->row( $post );

		$result = $this->execute_ability(
			self::EDIT,
			array(
				'id'         => $post,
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

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertStringNotContainsString( 'Changed', $this->revision_text( $post ) );
	}

	public function test_trash_post_refuses_a_draft_published_behind_the_cache_and_trashes_nothing(): void {
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post = $this->agent_draft();
		get_post( $post );
		$this->status_behind_cache( $post, 'publish' );
		$before = $this->row( $post );

		$result = $this->execute_ability( self::TRASH, array( 'id' => $post ) );

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( 0, $this->trash_status_rows( $post ) );
	}

	public function test_the_update_writer_checks_the_post_it_has_just_read_and_writes_nothing_when_refused(): void {
		$this->act_as_agent();
		$post = $this->agent_draft();
		get_post( $post );
		$this->status_behind_cache( $post, 'publish' );
		$before = $this->row( $post );
		$seen   = '';

		$result = $this->in_write(
			static function () use ( $post, &$seen ): mixed {
				return PostWriter::update(
					$post,
					array( 'post_title' => 'Written' ),
					static function ( \WP_Post $fresh ) use ( &$seen ): bool {
						$seen = (string) $fresh->post_status;

						return 'draft' === $fresh->post_status;
					}
				);
			}
		);

		$this->assertSame( 'publish', $seen, 'The check must see the row as it is now, not the cached draft.' );
		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_the_update_writer_writes_nothing_when_the_check_says_no(): void {
		$this->act_as_agent();
		$post   = $this->agent_draft();
		$before = $this->row( $post );

		$result = $this->in_write(
			static fn(): mixed => PostWriter::update( $post, array( 'post_title' => 'Written' ), static fn(): bool => false )
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_the_splice_writer_checks_the_fresh_post_and_writes_nothing_when_refused(): void {
		$this->act_as_agent();
		$post   = $this->agent_draft();
		$stored = (string) get_post( $post )->post_content;
		$this->status_behind_cache( $post, 'publish' );
		$before = $this->row( $post );
		$seen   = '';
		$all    = array(
			array(
				'type'   => 'kept',
				'start'  => 0,
				'length' => strlen( $stored ),
			),
		);

		$result = $this->in_write(
			static function () use ( $post, $stored, $all, &$seen ): mixed {
				return PostWriter::splice(
					$post,
					hash( 'sha256', $stored ),
					$all,
					hash( 'sha256', $stored ),
					static function ( \WP_Post $fresh ) use ( &$seen ): bool {
						$seen = (string) $fresh->post_status;

						return 'draft' === $fresh->post_status;
					}
				);
			}
		);

		$this->assertSame( 'publish', $seen );
		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_the_trash_writer_writes_nothing_when_the_check_says_no(): void {
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post   = $this->agent_draft();
		$before = $this->row( $post );

		$result = $this->in_write( static fn(): mixed => PostWriter::trash( $post, static fn(): bool => false ) );

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( 0, $this->trash_status_rows( $post ) );
	}

	public function test_the_untrash_writer_writes_nothing_when_the_check_says_no(): void {
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post = $this->agent_draft();
		$this->assertIsArray( $this->execute_ability( self::TRASH, array( 'id' => $post ) ) );
		$before = $this->row( $post );
		$this->assertSame( 'trash', $before['post_status'] );

		$result = $this->in_write( static fn(): mixed => PostWriter::untrash( $post, 'draft', static fn(): bool => false ) );

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_the_restore_writer_writes_nothing_when_the_check_says_no(): void {
		$this->act_as_agent();
		$post    = $this->agent_draft();
		$before  = $this->row( $post );
		$current = array(
			'post_title'   => 'Draft title',
			'post_content' => self::TWO,
			'post_excerpt' => '',
		);

		$result = $this->in_write(
			static fn(): mixed => PostWriter::restore(
				$post,
				$current,
				array(
					'post_title'   => 'Restored title',
					'post_content' => 'Restored content',
					'post_excerpt' => '',
				),
				static fn(): bool => false
			)
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_update_post_on_an_unchanged_draft_still_succeeds(): void {
		$this->act_as_agent();
		$post = $this->agent_draft();

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'Agent title', $this->row( $post )['post_title'] );
	}

	public function test_update_post_by_an_agent_with_publish_on_its_own_published_post_still_succeeds(): void {
		$agent = $this->act_as_agent( array( Capabilities::PUBLISH => true ) );
		$post  = self::factory()->post->create(
			array(
				'post_author' => $agent,
				'post_status' => 'publish',
				'post_title'  => 'Live title',
			)
		);

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Live title, edited',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'Live title, edited', $this->row( $post )['post_title'] );
		$this->assertSame( 'publish', $this->row( $post )['post_status'] );
	}

	public function test_restore_post_never_brings_back_a_draft_agent_as_published_when_the_stored_status_changes(): void {
		global $wpdb;

		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post = $this->agent_draft();
		$this->assertIsArray( $this->execute_ability( self::TRASH, array( 'id' => $post ) ) );
		get_post_meta( $post, '_wp_trash_meta_status', true );
		get_post( $post );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s", 'publish', $post, '_wp_trash_meta_status' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The stored status changed behind the cache, on purpose.

		$result = $this->execute_ability( self::RESTORE, array( 'id' => $post ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( 'draft', $this->row( $post )['post_status'] );
	}

	public function test_the_administrator_undo_is_refused_when_a_lock_appears_behind_the_cache_and_writes_nothing(): void {
		global $wpdb;

		$post  = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Before title',
				'post_content' => self::paragraph( 'Before' ),
			)
		);
		$agent = $this->act_as_agent();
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

		wp_set_current_user( $this->admin_id() );
		get_post( $post );
		get_post_meta( $post, '_edit_lock', true );
		$other = $this->other_agent();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A lock written behind the cache, on purpose.
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $post,
				'meta_key'   => '_edit_lock', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Written behind the cache, on purpose.
				'meta_value' => time() . ':' . $other, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Written behind the cache, on purpose.
			)
		);

		$result = ( new Pipeline( new DbLogger() ) )->run_admin( new UndoEntry( new DbLogger() ), array( 'id' => $entry ) );

		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_refused_locked', $result->get_error_code() );
		$this->assertSame( 'Agent title', $this->row( $post )['post_title'] );
	}

	/**
	 * The IDs of a post's revisions, read from the table, oldest first.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	private function revision_ids_uncached( int $post_id ): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' ORDER BY ID", $post_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table; an uncached read on purpose.
	}

	/**
	 * Runs a callback with core's cache invalidation suspended, and switches it off again whatever happens.
	 *
	 * @param callable $work The code under test.
	 * @return mixed
	 */
	private function suspended( callable $work ): mixed {
		wp_suspend_cache_invalidation( true );
		try {
			return $work();
		} finally {
			wp_suspend_cache_invalidation( false );
		}
	}

	public function test_with_the_object_cache_suspended_update_post_refuses_a_post_published_behind_the_cache(): void {
		$this->act_as_agent();
		$post = $this->agent_draft();
		get_post( $post );
		$this->status_behind_cache( $post, 'publish' );
		$before = $this->row( $post );

		$result = $this->suspended(
			fn(): mixed => $this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			)
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertFalse( (bool) ( $GLOBALS['_wp_suspend_cache_invalidation'] ?? false ), 'The suspension must be switched off again.' );
		$draft = $this->agent_draft();
		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $draft,
					'title' => 'Agent title',
				)
			),
			'With the cache on again, an unchanged draft is written.'
		);
	}

	public function test_with_the_object_cache_suspended_edit_blocks_refuses_and_writes_nothing(): void {
		$this->act_as_agent();
		$post   = $this->agent_draft();
		$before = $this->row( $post );

		$result = $this->suspended(
			fn(): mixed => $this->execute_ability(
				self::EDIT,
				array(
					'id'         => $post,
					'operations' => array(
						array(
							'op'     => 'replace',
							'path'   => '1',
							'name'   => 'core/paragraph',
							'markup' => self::paragraph( 'Changed' ),
						),
					),
				)
			)
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_with_the_object_cache_suspended_trash_post_refuses_a_post_published_behind_the_cache(): void {
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post = $this->agent_draft();
		get_post( $post );
		$this->status_behind_cache( $post, 'publish' );
		$before = $this->row( $post );

		$result = $this->suspended( fn(): mixed => $this->execute_ability( self::TRASH, array( 'id' => $post ) ) );

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( 0, $this->trash_status_rows( $post ) );
	}

	public function test_with_the_object_cache_suspended_restore_post_refuses_and_writes_nothing(): void {
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post = $this->agent_draft();
		$this->assertIsArray( $this->execute_ability( self::TRASH, array( 'id' => $post ) ) );
		$before = $this->row( $post );

		$result = $this->suspended( fn(): mixed => $this->execute_ability( self::RESTORE, array( 'id' => $post ) ) );

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( 'trash', $this->row( $post )['post_status'] );
	}

	public function test_with_the_object_cache_suspended_set_post_terms_refuses_and_writes_nothing(): void {
		$this->act_as_agent();
		$post = $this->agent_draft();
		$tag  = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Suspended',
			)
		);

		$result = $this->suspended(
			fn(): mixed => $this->execute_ability(
				'steadhand/set-post-terms',
				array(
					'id'       => $post,
					'taxonomy' => 'post_tag',
					'terms'    => array( $tag ),
					'mode'     => 'replace',
				)
			)
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( array(), array_map( 'intval', (array) wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) ) ) );
	}

	public function test_with_the_object_cache_suspended_set_featured_image_refuses_and_writes_nothing(): void {
		$this->act_as_agent( array( Capabilities::MEDIA => true ) );
		$post  = $this->agent_draft();
		$image = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', 0 );

		$result = $this->suspended(
			fn(): mixed => $this->execute_ability(
				'steadhand/set-featured-image',
				array(
					'id'       => $post,
					'media_id' => $image,
				)
			)
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $post ) );
	}

	/**
	 * Runs a write whose guardrail rule publishes the post in the window after the object check and before the snapshot, and then
	 * puts the stale draft back into the object cache. The rule runs as the administrator for its own publish, then as the agent again.
	 * Returns the result of the call, the revision IDs as the rule left them, and the change-log row the call wrote.
	 *
	 * @param string $ability Ability name.
	 * @param array  $args    Input.
	 * @param int    $post    Post ID.
	 * @return array{result: mixed, seen: int[]|null, row: array<string, mixed>}
	 */
	private function call_with_publish_in_the_window( string $ability, array $args, int $post ): array {
		$agent = get_current_user_id();
		$admin = $this->admin_id();
		$armed = true;
		$seen  = null;

		$rule = static function ( Context $context ) use ( &$armed, &$seen, $post, $agent, $admin ): Result {
			if ( ! $armed || $context->object_id !== $post ) {
				return Result::allow();
			}

			$armed = false;
			$stale = get_post( $post );
			wp_set_current_user( $admin );
			wp_update_post(
				array(
					'ID'          => $post,
					'post_status' => 'publish',
					'post_title'  => 'Published title',
				)
			);
			wp_set_current_user( $agent );

			// The stale draft goes back into the object cache, as another request's copy would.
			wp_cache_set( $post, $stale, 'posts' );
			$seen = self::revision_ids_in_table( $post );

			return Result::allow();
		};

		$register = static function ( Registry $registry ) use ( $rule ): void {
			$registry->add( new FakeRule( 'vendor/test-window', $rule ) );
		};
		add_action( 'steadhand_register_guardrails', $register );
		try {
			$result = $this->execute_ability( $ability, $args );
		} finally {
			remove_action( 'steadhand_register_guardrails', $register );
		}

		return array(
			'result' => $result,
			'seen'   => $seen,
			'row'    => $this->latest_row( $agent ),
		);
	}

	/**
	 * The IDs of a post's revisions, read from the table, in order. Static, for the guardrail rule.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	private static function revision_ids_in_table( int $post_id ): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' ORDER BY ID", $post_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table; an uncached read on purpose.
	}

	public function test_update_post_refused_after_a_publish_in_the_window_saves_no_revision(): void {
		add_filter( 'wp_revisions_to_keep', static fn(): int => 3 );
		$this->act_as_agent();
		$post = $this->agent_draft();
		for ( $i = 1; $i <= 3; ++$i ) {
			wp_update_post(
				array(
					'ID'         => $post,
					'post_title' => "Draft $i",
				)
			);
		}
		$this->assertCount( 3, $this->revision_ids_uncached( $post ) );
		get_post( $post );

		$run = $this->call_with_publish_in_the_window(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'Agent title',
			),
			$post
		);

		$this->assertNotNull( $run['seen'], 'The window rule must have run.' );
		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $run['result'] ) );
		$this->assertSame( $run['seen'], $this->revision_ids_uncached( $post ), 'Steadhand must save no revision after the publish.' );
		$this->assertSame( '0', (string) $run['row']['snapshot_id'] );
	}

	public function test_edit_blocks_refused_after_a_publish_in_the_window_saves_no_revision(): void {
		add_filter( 'wp_revisions_to_keep', static fn(): int => 3 );
		$this->act_as_agent();
		$post = $this->agent_draft();
		for ( $i = 1; $i <= 3; ++$i ) {
			wp_update_post(
				array(
					'ID'         => $post,
					'post_title' => "Draft $i",
				)
			);
		}
		get_post( $post );

		$run = $this->call_with_publish_in_the_window(
			self::EDIT,
			array(
				'id'         => $post,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => self::paragraph( 'Changed' ),
					),
				),
			),
			$post
		);

		$this->assertNotNull( $run['seen'], 'The window rule must have run.' );
		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $run['result'] ) );
		$this->assertSame( $run['seen'], $this->revision_ids_uncached( $post ), 'Steadhand must save no revision after the publish.' );
		$this->assertSame( '0', (string) $run['row']['snapshot_id'] );
	}

	/**
	 * A regression test of the pipeline's refusal, not of UndoChange::clean_entry_post(). Pipeline::check_object() makes the entry's
	 * posts fresh before the ability runs, and refuses while the cache invalidation is suspended, so this passes whether or not
	 * clean_entry_post() refuses too. It keeps the undo refused under suspension and writes nothing.
	 */
	public function test_with_the_object_cache_suspended_undo_change_refuses_and_writes_nothing(): void {
		$agent = $this->act_as_agent();
		$post  = $this->agent_draft();
		$this->assertIsArray(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'    => $post,
					'title' => 'Agent title',
				)
			)
		);
		$entry  = (int) $this->latest_row( $agent )['id'];
		$before = $this->row( $post );

		$result = $this->suspended(
			fn(): mixed => $this->execute_ability( 'steadhand/undo-change', array( 'id' => $entry ) )
		);

		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertSame( 'Agent title', $this->row( $post )['post_title'] );
		$this->assertIsArray(
			$this->execute_ability( 'steadhand/undo-change', array( 'id' => $entry ) ),
			'With the cache on again, the same undo is made.'
		);
	}
}
