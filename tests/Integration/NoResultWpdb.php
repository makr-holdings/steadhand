<?php
/**
 * A wpdb stand-in whose query() succeeds but leaves last_result without rows, for the "no result" case of CheckedRead.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Real MySQL never leaves last_result unset after a statement that ran, so a test cannot reach the "no result" branch through the database.
 * This object is built without its constructor (no connection), and its query() reports success with a non-array last_result. The test
 * swaps it in for $GLOBALS['wpdb'] only around one call to CheckedRead::rows(), and puts the real object back in a finally block.
 */
final class NoResultWpdb extends \wpdb {

	/**
	 * Reports that the statement ran, and leaves last_result as a value that is not an array.
	 *
	 * @param string $query The statement; not used.
	 * @return int
	 */
	public function query( $query ) {
		$this->last_error  = '';
		$this->last_result = 'not-an-array';

		return 1;
	}
}
