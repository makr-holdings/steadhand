<?php
/**
 * Read faults for the identity and log-read batch tests: a statement blanked by its text and caller, a leftover value, and a cache entry
 * that holds another object.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * A blanked statement returns '' from the query filter, as a failed read looks to the code that makes it. A leftover is the last result
 * of the wpdb object, which a blanked statement leaves in place (wpdb::query() flushes only after it has run the statement), so a read that
 * does not check takes it as its answer. Every filter and cache entry added through this trait is removed by clear_faults().
 */
trait ReadFaults {

	/**
	 * The query filters this test added.
	 *
	 * @var callable[]
	 */
	private array $fault_hooks = array();

	/**
	 * Cache entries this test poisoned, as array( ID, group ).
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $poisoned = array();

	/**
	 * Blanks each statement that contains the fragment, and counts them. With an owner, the statement is blanked only while a frame of
	 * $owner::$method is on the call stack, so the fault reaches one caller and no other.
	 *
	 * @param string   $fragment Text the statement must contain.
	 * @param string   $owner    Class of the caller, or '' for any caller.
	 * @param string   $method   Method of the caller.
	 * @param int|null $leftover When set, the value of the single leftover row the wpdb object keeps (for a get_var() read).
	 * @param int      $count    Incremented for each blanked statement.
	 */
	private function blank_shape( string $fragment, string $owner, string $method, ?string $leftover, int &$count ): void {
		global $wpdb;

		$hook = function ( $query ) use ( $fragment, $owner, $method, $leftover, &$count, $wpdb ) {
			$query = (string) $query;
			if ( ! str_contains( $query, $fragment ) || ( '' !== $owner && ! self::in_method( $owner, $method ) ) ) {
				return $query;
			}

			++$count;
			if ( null !== $leftover ) {
				// An empty leftover is an empty result, as a meta read that returns nothing gives; any other is one row with that value.
				$wpdb->last_result = '' === $leftover ? array() : array( (object) array( 'n' => $leftover ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fault: the leftover row an earlier query would have left.
			}

			return '';
		};

		add_filter( 'query', $hook );
		$this->fault_hooks[] = $hook;
	}

	/**
	 * Adds a query filter this test removes in clear_faults(). The filter returns the statement it is given, or a replacement.
	 *
	 * @param callable $hook The filter.
	 */
	private function add_fault_hook( callable $hook ): void {
		add_filter( 'query', $hook );
		$this->fault_hooks[] = $hook;
	}

	/**
	 * Replaces a cached object of an ID with another object, so a read by that ID returns the other one. Removed in clear_faults().
	 *
	 * @param int    $id    The ID whose cache entry is replaced.
	 * @param string $group Cache group: 'users', 'posts', 'terms' or 'comment'.
	 * @param object $with  The object the cache returns for that ID.
	 */
	private function poison( int $id, string $group, object $with ): void {
		wp_cache_set( $id, $with, $group );
		$this->poisoned[] = array( $id, $group );
	}

	/**
	 * Removes every query filter this test added and every cache entry it poisoned.
	 */
	private function clear_faults(): void {
		foreach ( $this->fault_hooks as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->fault_hooks = array();

		foreach ( $this->poisoned as $entry ) {
			wp_cache_delete( $entry[0], $entry[1] );
		}
		$this->poisoned = array();
	}

	/**
	 * Whether a frame of the given class and method is on the call stack.
	 *
	 * @param string $owner  Class name.
	 * @param string $method Method name.
	 */
	private static function in_method( string $owner, string $method ): bool {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
		foreach ( $frames as $frame ) {
			if ( ( $frame['class'] ?? '' ) === $owner && ( $frame['function'] ?? '' ) === $method ) {
				return true;
			}
		}

		return false;
	}
}
