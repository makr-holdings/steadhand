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
		// The write's own before-revision may be saved (SPEC section 7), but it holds the stored text, never the text the call sent.
		$this->assertStringNotContainsString( 'Agent title', $this->revision_text( $post ) );

		// A refusal found at the write step is an error row: the call started, and nothing changed.
		$logged = $this->latest_row( $agent );
		$this->assertSame( Entry::RESULT_ERROR, $logged['result'] );
		$this->assertSame( 'post', $logged['object_type'] );
		$this->assertSame( $post, (int) $logged['object_id'] );
		$this->assertSame( '0', (string) $logged['undoable'] );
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
		$this->assertSame( 'Agent title', $this->row( $post )['post_title'] );
	}
}
