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
 * The statement runs with wpdb's errors suppressed, so a failed read is not printed and writes no line to the PHP error log; the caller
 * gets null and refuses.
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
	 * Runs a prepared read and returns its rows as associative arrays, or null when the read did not run cleanly.
	 *
	 * @param mixed $prepared The statement from $wpdb->prepare(); null or '' is a failed read.
	 * @return array<int, array<string, mixed>>|null The rows, or null when the read did not run cleanly.
	 */
	public static function rows( mixed $prepared ): ?array {
		global $wpdb;

		if ( ! is_string( $prepared ) || '' === $prepared ) {
			return null;
		}

		$previous = $wpdb->suppress_errors( true );
		try {
			$wpdb->last_error = '';
			$ran              = $wpdb->query( $prepared ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The caller prepared the statement; query() is called here so that its return value and last_error can be checked before the rows are read.
			if ( false === $ran || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
				return null;
			}

			return array_map( 'get_object_vars', $wpdb->last_result );
		} finally {
			$wpdb->flush();
			$wpdb->suppress_errors( $previous );
		}
	}
}
