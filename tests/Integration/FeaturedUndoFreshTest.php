<?php
/**
 * A featured-image change that is undone, or a featured image set directly, must check the image it restores (or sets) on its
 * stored row, not on a cached copy. The image and its parent are made fresh before the check, so an image or a parent trashed in
 * another request is refused.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\UndoEntry;
use Steadhand\Capabilities;
use Steadhand\Log\DbLogger;
use Steadhand\Pipeline\MediaWriter;
use Steadhand\Pipeline\Pipeline;

/**
 * Covers Ability::fresh_post_ids() for set-featured-image (the new image's parent) and for the undo of a featured-image change
 * (the before-state's image and its parent), in both undo paths. The fixture changes the row with the database alone, so the
 * object cache still holds the copy the call would have used.
 */
final class FeaturedUndoFreshTest extends PostWriteTestCase {

	private const FEATURED  = 'steadhand/set-featured-image';
	private const UNDO      = 'steadhand/undo-change';
	private const NOT_FOUND = 'Not found, or this agent may not access it.';

	/**
	 * An image attached to the given parent (0 for none).
	 *
	 * @param int $parent_id Parent post ID.
	 */
	private function image( int $parent_id = 0 ): int {
		return (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $parent_id );
	}

	/**
	 * A draft whose featured image is $before, changed by the agent to $sent. Returns the post, the entry, and the agent.
	 *
	 * @param int $before The image the post has before the change.
	 * @param int $sent   The image the agent sets.
	 * @return array{post: int, entry: int, agent: int}
	 */
	private function featured_change( int $before, int $sent ): array {
		$agent = $this->act_as_agent( array( Capabilities::MEDIA => true ) );
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		set_post_thumbnail( $post, $before );

		$this->execute_ability(
			self::FEATURED,
			array(
				'id'       => $post,
				'media_id' => $sent,
			)
		);

		return array(
			'post'  => $post,
			'entry' => (int) $this->latest_row( $agent )['id'],
			'agent' => $agent,
		);
	}

	/**
	 * Sets a row's status in the table only. The object cache keeps the post as it was, as it would after another request.
	 *
	 * @param int    $id     Post ID.
	 * @param string $status Status to store.
	 */
	private function status_behind_cache( int $id, string $status ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
	}

	/**
	 * Asserts the generic refusal a missing or unreadable image gets from the object check.
	 *
	 * @param mixed $result Result.
	 */
	private function assert_generic( mixed $result ): void {
		$this->assertWPError( $result, 'The call must be refused.' );
		$this->assertSame( 'steadhand_forbidden', $result->get_error_code() );
		$this->assertSame( self::NOT_FOUND, $result->get_error_message() );
	}

	/**
	 * The administrator's undo of an entry, through the same pipeline call the admin screen makes.
	 *
	 * @param int $entry Change-log entry ID.
	 * @return mixed
	 */
	private function admin_undo( int $entry ): mixed {
		wp_set_current_user( $this->admin_id() );

		return ( new Pipeline( new DbLogger() ) )->run_admin( new UndoEntry( new DbLogger() ), array( 'id' => $entry ) );
	}

	public function test_the_agent_undo_refuses_when_the_image_to_restore_was_trashed_behind_the_cache(): void {
		$old    = $this->image();
		$new    = $this->image();
		$change = $this->featured_change( $old, $new );
		get_post( $old );
		$this->status_behind_cache( $old, 'trash' );

		$this->assert_generic( $this->execute_ability( self::UNDO, array( 'id' => $change['entry'] ) ) );

		$this->assertSame( $new, MediaWriter::stored_thumbnail( $change['post'] ), 'The featured image must be unchanged.' );
		$this->assertSame( 0, (int) $this->stored( $change['entry'] )['undone_by'], 'The entry must not be marked undone.' );
	}

	public function test_the_administrator_undo_refuses_when_the_image_to_restore_was_trashed_behind_the_cache(): void {
		$old    = $this->image();
		$new    = $this->image();
		$change = $this->featured_change( $old, $new );
		get_post( $old );
		$this->status_behind_cache( $old, 'trash' );

		$result = $this->admin_undo( $change['entry'] );

		$this->assertWPError( $result, 'The administrator undo must be refused.' );
		$this->assertSame( 'steadhand_refused_not_undoable', $result->get_error_code() );
		$this->assertSame( $new, MediaWriter::stored_thumbnail( $change['post'] ), 'The featured image must be unchanged.' );
		$this->assertSame( 0, (int) $this->stored( $change['entry'] )['undone_by'], 'The entry must not be marked undone.' );
	}

	public function test_the_agent_undo_refuses_when_the_parent_of_the_image_to_restore_was_trashed_behind_the_cache(): void {
		$parent = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$old    = $this->image( $parent );
		$new    = $this->image();
		$change = $this->featured_change( $old, $new );
		get_post( $parent );
		$this->status_behind_cache( $parent, 'trash' );

		$this->assert_generic( $this->execute_ability( self::UNDO, array( 'id' => $change['entry'] ) ) );

		$this->assertSame( $new, MediaWriter::stored_thumbnail( $change['post'] ), 'The featured image must be unchanged.' );
		$this->assertSame( 0, (int) $this->stored( $change['entry'] )['undone_by'], 'The entry must not be marked undone.' );
	}

	public function test_set_featured_image_refuses_an_image_whose_parent_was_trashed_behind_the_cache(): void {
		$parent = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$image  = $this->image( $parent );
		$this->act_as_agent( array( Capabilities::MEDIA => true ) );
		$post   = $this->admin_post( array( 'post_status' => 'draft' ) );
		$before = (int) get_post_thumbnail_id( $post );
		get_post( $parent );
		$this->status_behind_cache( $parent, 'trash' );

		$this->assert_generic(
			$this->execute_ability(
				self::FEATURED,
				array(
					'id'       => $post,
					'media_id' => $image,
				)
			)
		);

		$this->assertSame( $before, (int) get_post_thumbnail_id( $post ), 'The featured image must be unchanged.' );
	}

	public function test_an_undo_of_an_image_whose_parent_is_still_a_draft_is_not_refused_by_the_parent_check(): void {
		$parent = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$old    = $this->image( $parent );
		$new    = $this->image();
		$change = $this->featured_change( $old, $new );

		$this->assertIsArray( $this->execute_ability( self::UNDO, array( 'id' => $change['entry'] ) ) );
		$this->assertSame( $old, MediaWriter::stored_thumbnail( $change['post'] ) );
	}
}
