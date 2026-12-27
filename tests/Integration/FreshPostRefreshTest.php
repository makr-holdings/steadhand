<?php
/**
 * FreshPost::refresh() drops the post's own cached meta, not only its object, when the cache entry under the ID holds another post.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Pipeline\FreshPost;

/**
 * The refresh of a post whose cache entry is another post's object.
 */
final class FreshPostRefreshTest extends PostWriteTestCase {

	use ReadFaults;

	/**
	 * Removes the cache entries this class poisoned, then the fixtures of the base class.
	 */
	protected function tearDown(): void {
		$this->clear_faults();
		parent::tearDown();
	}

	/**
	 * A foreign object under the ID is removed, and the stale meta cached under the ID is removed too, so the next read of the post's meta
	 * goes to the database. Clean-up of the other post alone would leave the stale meta in place.
	 */
	public function test_refresh_drops_the_stale_meta_of_an_id_whose_cache_entry_holds_another_post(): void {
		$first = $this->admin_post();
		$other = $this->admin_post();
		update_post_meta( $first, 'steadhand_check', 'stored' );

		$this->poison( $first, 'posts', get_post( $other ) );
		wp_cache_set( $first, array( 'steadhand_check' => array( 'stale' ) ), 'post_meta' );
		$this->assertSame( 'stale', get_post_meta( $first, 'steadhand_check', true ), 'Control: the cached meta is the stale value.' );

		$this->assertTrue( FreshPost::refresh( array( $first ) ) );

		$this->assertSame( $first, (int) get_post( $first )->ID, 'The object under the ID is the post itself after the refresh.' );
		$this->assertSame( 'stored', get_post_meta( $first, 'steadhand_check', true ), 'The stale meta is dropped and the stored value is read.' );
	}

	/**
	 * The number of clean_post_cache actions fired while $work runs, and the post IDs they named.
	 *
	 * @param callable $work The work to run.
	 * @return int[]
	 */
	private function cleaned_during( callable $work ): array {
		$cleaned  = array();
		$listener = static function ( $post_id ) use ( &$cleaned ): void {
			$cleaned[] = (int) $post_id;
		};

		add_action( 'clean_post_cache', $listener );
		try {
			$work();
		} finally {
			remove_action( 'clean_post_cache', $listener );
		}

		return $cleaned;
	}

	/**
	 * A forget() call drops the object and the meta of each post and fires no clean_post_cache action, so a read tool changes nothing that
	 * other code listens for. refresh() on the same post does fire the action (the control), so the difference is real.
	 */
	public function test_forget_fires_no_clean_post_cache_action_and_drops_both_cache_entries(): void {
		$post = $this->admin_post();
		update_post_meta( $post, 'steadhand_check', 'stored' );
		get_post( $post );
		get_post_meta( $post, 'steadhand_check', true );
		$this->assertNotFalse( wp_cache_get( $post, 'posts' ), 'Control: the object is cached.' );
		$this->assertNotFalse( wp_cache_get( $post, 'post_meta' ), 'Control: the meta is cached.' );

		$last_changed = wp_cache_get_last_changed( 'posts' );
		$cleaned      = $this->cleaned_during( fn() => $this->assertTrue( FreshPost::forget( array( $post ) ) ) );

		$this->assertSame( array(), $cleaned, 'forget() fires no clean_post_cache action.' );
		$this->assertSame( $last_changed, wp_cache_get_last_changed( 'posts' ), 'forget() leaves the posts last-changed value alone.' );
		$this->assertFalse( wp_cache_get( $post, 'posts' ), 'The object entry is dropped.' );
		$this->assertFalse( wp_cache_get( $post, 'post_meta' ), 'The meta entry is dropped.' );

		$control = $this->cleaned_during( fn() => $this->assertTrue( FreshPost::refresh( array( $post ) ) ) );
		$this->assertContains( $post, $control, 'Control: refresh() fires clean_post_cache for the post.' );
	}

	/**
	 * A forget() call returns false and forgets nothing while the cache invalidation is suspended, as refresh() refuses.
	 */
	public function test_forget_is_refused_and_keeps_the_cache_while_invalidation_is_suspended(): void {
		$post = $this->admin_post();
		get_post( $post );
		$this->assertNotFalse( wp_cache_get( $post, 'posts' ), 'Control: the object is cached.' );

		wp_suspend_cache_invalidation( true );
		try {
			$this->assertFalse( FreshPost::forget( array( $post ) ) );
		} finally {
			wp_suspend_cache_invalidation( false );
		}

		$this->assertNotFalse( wp_cache_get( $post, 'posts' ), 'A refused forget() leaves the cache entry in place.' );
		$this->assertTrue( FreshPost::forget( array( 0, -1 ) ), 'Values that are not positive IDs need nothing and are true.' );
	}
}
