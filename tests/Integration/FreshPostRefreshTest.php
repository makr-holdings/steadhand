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
}
