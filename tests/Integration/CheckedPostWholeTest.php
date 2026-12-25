<?php
/**
 * FreshPost::checked_post() compares every core column only when $whole is true. The default compares the light columns, so a cached
 * copy that differs only in a column the light check does not read (the title) is used as it is; a whole read replaces it with the
 * stored row. A difference in a light column is replaced by the stored row in both forms.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Pipeline\FreshPost;

/**
 * The default and the whole-row forms of the checked post read.
 */
final class CheckedPostWholeTest extends PostWriteTestCase {

	use ReadFaults;

	/**
	 * Removes the cache entries this class poisoned, then the fixtures of the base class.
	 */
	protected function tearDown(): void {
		$this->clear_faults();
		parent::tearDown();
	}

	/**
	 * A default call returns the cached copy when only a non-light column (the title) differs from the stored row: it is not a mismatch. The
	 * whole read returns the stored row, with the stored title.
	 */
	public function test_a_default_read_keeps_a_cached_copy_that_differs_only_in_a_non_light_column_and_a_whole_read_replaces_it(): void {
		$post = $this->admin_post( array( 'post_title' => 'Stored title' ) );

		$stale             = clone get_post( $post );
		$stale->post_title = 'Stale cached title';
		wp_cache_set( $post, $stale, 'posts' );

		$default = FreshPost::checked_post( $post );
		$this->assertSame( 'Stale cached title', $default->post_title, 'A default read is not a mismatch for a title only: the cached copy is returned as it is.' );

		$whole = FreshPost::checked_post( $post, true );
		$this->assertSame( 'Stored title', $whole->post_title, 'A whole read replaces the cached copy with the stored row.' );
	}

	/**
	 * A cached copy that differs in a light column (the status) is replaced by the stored row, in the default form too.
	 */
	public function test_a_default_read_replaces_a_cached_copy_that_differs_in_a_light_column(): void {
		$post = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Stored title',
			)
		);

		$stale              = clone get_post( $post );
		$stale->post_status = 'publish';
		wp_cache_set( $post, $stale, 'posts' );

		$default = FreshPost::checked_post( $post );
		$this->assertSame( 'draft', $default->post_status, 'A default read replaces a cached copy that differs in a light column with the stored row.' );
	}

	/**
	 * A default read of a cached copy that differs in a light column gives the stored row, and the cache is not changed by the read.
	 */
	public function test_a_read_does_not_change_the_cached_copy(): void {
		$post = $this->admin_post( array( 'post_title' => 'Stored title' ) );

		$stale             = clone get_post( $post );
		$stale->post_title = 'Stale cached title';
		wp_cache_set( $post, $stale, 'posts' );

		FreshPost::checked_post( $post, true );
		$this->assertSame( 'Stale cached title', get_post( $post )->post_title, 'A checked read leaves the cache entry as it is.' );
	}
}
