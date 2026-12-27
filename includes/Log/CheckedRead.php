<?php
/**
 * A checked database read, shared by the reads that must not take a failed read for an empty result.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Runs one prepared read and returns its rows only when the read ran cleanly. Steadhand's checked reads all use it (the change log,
 * snapshots, agent identity, the grant guard, the IP allowlist, the media parent, the post confirmation in FreshPost, terms, the trash
 * rules, menus, the slug and the edit lock, among others), so a failed read is never taken for an empty or an unrelated result.
 *
 * The statement runs with wpdb's errors suppressed, so the database's own error text is never printed. A failed read gets one line in
 * the PHP error log, and the caller gets null. The line holds only fixed text, a reason category and the caller's class and method (a
 * closure is named by the fixed text {closure}, never by its own name). It never holds the statement, the database's error text, any data or the table prefix. See log_failure() and the filter
 * steadhand_log_failed_reads.
 *
 * The check is needed because $wpdb->query() returns false on paths that set no error: a query filter that blanks the
 * statement, and a connection that is not ready. On those paths the get_* helpers return the rows of an earlier query, or an
 * empty list. So a read is clean only when query() did not return false, last_error is empty and last_result is an array.
 *
 * The rows are copied out first, and then $wpdb->flush() clears last_result and the other fields of the read, on every path,
 * so no later read that does not check can pick up these rows. Error output is suppressed while the read runs, and the
 * previous setting is restored.
 */
final class CheckedRead {

	/**
	 * The line written for a failed read. Fixed text, one reason category, and the caller. Written in English on purpose: it is a log
	 * line for the site's administrator, not interface text. The result is not used: some callers carry on, fall back or retry, so the
	 * line does not say that the call was refused.
	 */
	private const LINE = 'Steadhand: a database read did not complete (%1$s) in %2$s. The result was not used.';

	/**
	 * The fixed method name written for a closure. A closure's own name is never written.
	 */
	private const CLOSURE = '{closure}';

	/**
	 * A class name with its namespace, as debug_backtrace() gives it. Anything else (an anonymous class, whose name holds a file path) fails it.
	 */
	private const CALLER_CLASS = '~^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z~';

	/**
	 * A method or plain function name as debug_backtrace() gives it. A closure's name does not match this; see caller_name().
	 */
	private const CALLER_FUNCTION = '~^[A-Za-z_][A-Za-z0-9_]*\z~';

	/**
	 * Failure keys already written in this request, as "reason\0caller". Keeps one failing table from flooding the log.
	 *
	 * @var array<string, true>
	 */
	private static array $logged_failures = array();

	/**
	 * Whether log_failure() is running. A failed read made while it runs (from the filter, for example) returns null at once and is not logged.
	 *
	 * @var bool
	 */
	private static bool $logging = false;

	/**
	 * Runs a prepared read and returns its rows as associative arrays, or null when the read did not run cleanly.
	 *
	 * @param mixed $prepared The statement from $wpdb->prepare(); null or '' is a failed read.
	 * @return array<int, array<string, mixed>>|null The rows, or null when the read did not run cleanly.
	 */
	public static function rows( mixed $prepared ): ?array {
		global $wpdb;

		if ( ! is_string( $prepared ) || '' === $prepared ) {
			self::log_failure( 'no statement' );
			return null;
		}

		$previous = $wpdb->suppress_errors( true );
		try {
			$wpdb->last_error = '';
			$ran              = $wpdb->query( $prepared ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The caller prepared the statement; query() is called here so that its return value and last_error can be checked before the rows are read.
			$reason           = self::failure_reason( $ran );
			if ( null !== $reason ) {
				self::log_failure( $reason );
				return null;
			}

			return array_map( 'get_object_vars', $wpdb->last_result );
		} finally {
			$wpdb->flush();
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * The reason a read did not run cleanly, or null when it did. The database's error text is read here only to tell that it is not
	 * empty; it is never returned or logged.
	 *
	 * @param mixed $ran What query() returned.
	 * @return string|null One of the reason categories, or null for a clean read.
	 */
	private static function failure_reason( mixed $ran ): ?string {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			return 'database error';
		}

		if ( false === $ran ) {
			return 'not run';
		}

		if ( ! is_array( $wpdb->last_result ) ) {
			return 'no result';
		}

		return null;
	}

	/**
	 * Writes the failed-read line for a reason, once per distinct reason and caller in this request, when the filter allows it.
	 *
	 * It runs only on a failure path. The caller is the first frame outside this class. Its class and method are written only when both
	 * are plain code identifiers (a class with a namespace, and a method or a closure, which is written as {closure}); an anonymous class, a plain function or anything else
	 * is written as "unknown caller". A closure is written as {closure} in place of its name, since PHP names closures in a form that
	 * changes between versions; the class that the closure belongs to is still required.
	 *
	 * A failed read made while this runs (from the filter, for example) returns null at once: it is not logged and the filter is not
	 * called again. A Throwable raised while logging is caught here, so the read still returns null.
	 *
	 * @param string $reason One reason category.
	 */
	private static function log_failure( string $reason ): void {
		if ( self::$logging ) {
			return;
		}

		self::$logging = true;
		try {
			// Three frames: this method, rows() (or the caller of it), and the caller of rows().
			$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 3 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Runs only on the failure path, to name the caller; the arguments are not kept.
			$caller = self::caller_name( $frames );

			$key = $reason . "\0" . $caller;
			if ( isset( self::$logged_failures[ $key ] ) || ! self::log_enabled() ) {
				return;
			}

			self::$logged_failures[ $key ] = true;

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Deliberate: a failed read must leave a trace in the site's PHP error log. The line is fixed text, a reason and a code identifier only.
			error_log( sprintf( self::LINE, $reason, $caller ) );
		} catch ( \Throwable ) {
			// A logging problem never changes what the read returns, so nothing is done here.
			return;
		} finally {
			self::$logging = false;
		}
	}

	/**
	 * Names the caller from the frames of log_failure(): the first frame whose class is not this one. A frame whose function name
	 * contains "{closure" (PHP's name for a closure, in either of its forms) is written with the fixed method {closure}; its own name
	 * is never used.
	 *
	 * @param array<int, array<string, mixed>> $frames The frames from debug_backtrace().
	 * @return string "Class::method", or "unknown caller".
	 */
	private static function caller_name( array $frames ): string {
		foreach ( $frames as $frame ) {
			if ( ( $frame['class'] ?? '' ) === self::class ) {
				continue;
			}

			$class    = $frame['class'] ?? null;
			$function = $frame['function'] ?? null;
			if ( ! is_string( $class ) || ! is_string( $function ) ) {
				return 'unknown caller';
			}

			if ( 1 !== preg_match( self::CALLER_CLASS, $class ) ) {
				return 'unknown caller';
			}

			if ( str_contains( $function, '{closure' ) ) {
				return $class . '::' . self::CLOSURE;
			}

			if ( 1 !== preg_match( self::CALLER_FUNCTION, $function ) ) {
				return 'unknown caller';
			}

			return $class . '::' . $function;
		}

		return 'unknown caller';
	}

	/**
	 * Whether the failed-read line is wanted. Applies the filter steadhand_log_failed_reads, which is evaluated only on a failure path.
	 * Only exactly false turns the line off; any other value, including a value that is not a bool, leaves it on. A callback that throws
	 * leaves it on too, so a broken filter never silences the record.
	 *
	 * @return bool
	 */
	private static function log_enabled(): bool {
		try {
			$enabled = apply_filters( 'steadhand_log_failed_reads', true );
		} catch ( \Throwable ) {
			return true;
		}

		return false !== $enabled;
	}
}
