<?php
/**
 * Blanks the statements of one read, only when the read is made from one caller, so a test can make that read fail and nothing else.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * A blanked statement returns '' from the query filter, which is how a failed read looks to the code that makes it. The class using
 * this trait must call stop_blanking() in tearDown() (or before a control), so later reads are honest again.
 */
trait BlanksReads {

	/**
	 * Statements blanked by the current filter.
	 *
	 * @var int
	 */
	private int $blanked = 0;

	/**
	 * The query filter added by blank_reads_from(), or null.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $blank_hook = null;

	/**
	 * Blanks each statement that contains the marker, when a frame of $via is called from $owner::$method, and counts them.
	 *
	 * @param string $marker The text the statement must contain.
	 * @param string $owner  The class of the caller.
	 * @param string $method The method of the caller.
	 * @param string $via    The function that runs the statement, whose caller must be $owner::$method.
	 */
	private function blank_reads_from( string $marker, string $owner, string $method, string $via = 'confirmed_post' ): void {
		$this->blanked    = 0;
		$this->blank_hook = function ( $query ) use ( $marker, $owner, $method, $via ) {
			$query = (string) $query;
			if ( ! str_contains( $query, $marker ) || ! self::called_from( $via, $owner, $method ) ) {
				return $query;
			}

			++$this->blanked;

			return '';
		};
		add_filter( 'query', $this->blank_hook );
	}

	/**
	 * Removes the query filter added by blank_reads_from().
	 */
	private function stop_blanking(): void {
		if ( null !== $this->blank_hook ) {
			remove_filter( 'query', $this->blank_hook );
			$this->blank_hook = null;
		}
	}

	/**
	 * Whether a frame of the given function is called from $owner::$method, per the call stack.
	 *
	 * @param string $via    The function name of the frame.
	 * @param string $owner  The class of the caller.
	 * @param string $method The method of the caller.
	 */
	private static function called_from( string $via, string $owner, string $method ): bool {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
		foreach ( $frames as $index => $frame ) {
			if ( ( $frame['function'] ?? '' ) !== $via ) {
				continue;
			}

			$caller = $frames[ $index + 1 ] ?? array();
			if ( ( $caller['class'] ?? '' ) === $owner && ( $caller['function'] ?? '' ) === $method ) {
				return true;
			}
		}

		return false;
	}
}
