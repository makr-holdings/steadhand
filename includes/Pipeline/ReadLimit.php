<?php
/**
 * The per-minute limit on the calls of a read ability that asks for one (RateLimitedRead), counted per agent (SPEC §6.1).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Pipeline;

use Steadhand\Log\CheckedRead;

defined( 'ABSPATH' ) || exit;

/**
 * Counts an agent's calls of one read ability in a fixed one-minute window, in one row of the options table.
 *
 * The row is steadhand_<key>_count_<user ID>, stored with autoload off, and its value is <window>:<count>, where the window is
 * floor( time() / 60 ). One statement (INSERT ... ON DUPLICATE KEY UPDATE) either creates the row, or moves its count on by one
 * when its window is the current one or a later one, or starts the count again at 1 when the stored window is older. A stored
 * window that is later than the current one is kept as it is, so a server whose clock runs behind another's never moves the row
 * back, and two servers with skewed clocks cannot reset each other. The count is then read back with a checked read, straight
 * from the table, so the options cache is never used. A call is allowed only when the count it reads back is at most the limit.
 *
 * Consequence of the rule: after a clock is set backwards, an agent stays at the count of the later window until the clock
 * catches up with it. That fails closed, and it ends by itself. Two calls that run at the same moment cannot both pass when the limit
 * is already reached, because each call's own increment happens before its read.
 *
 * Fail closed. The call is refused when the write fails, when the read fails, when the stored value does not have the shape
 * <digits>:<digits> (a value someone edited is left as it is by the statement, so the read refuses it too), and when the window
 * read back is older than the current one (which the statement never leaves). A refused call is still counted, because the increment is in the same statement as the
 * window check.
 *
 * The limit is set by the filter the ability names (read_limit_filter()), with the same rules as the write rate limit: a whole number
 * from 1 to 600 (a digit string is accepted), otherwise the ability's default; a filter that throws gives the default.
 *
 * Known limit: the window is fixed, so an agent may make up to twice the limit in a short span across a window boundary (the
 * end of one minute and the start of the next).
 */
final class ReadLimit {

	/** Highest limit the filter may set, in calls per minute. */
	public const MAX_LIMIT = 600;

	/** Length of the fixed window, in seconds. */
	private const WINDOW_SECONDS = 60;

	/** The shape of a stored value: a window, a colon and a count, both digits. */
	private const SHAPE = '/^(\d+):(\d+)\z/';

	/**
	 * Admits one call of an ability, or refuses it. Counts the call in the same statement that checks the window.
	 *
	 * @param RateLimitedRead $ability The ability being called.
	 * @param int             $user_id The agent making the call.
	 * @return bool|\WP_Error True when the call is within the limit. Otherwise the refusal: the limit was reached, or the count
	 *                        could not be made or read (steadhand_guardrail_blocked, 422, the same refusal a guard that cannot check
	 *                        gives).
	 */
	public static function admit( RateLimitedRead $ability, int $user_id ): bool|\WP_Error {
		try {
			return self::count_and_compare( $ability, $user_id );
		} catch ( \Throwable ) {
			return self::unavailable();
		}
	}

	/**
	 * The body of admit(). A throw from it is refused by admit().
	 *
	 * @param RateLimitedRead $ability The ability being called.
	 * @param int             $user_id The agent making the call.
	 * @return bool|\WP_Error
	 */
	private static function count_and_compare( RateLimitedRead $ability, int $user_id ): bool|\WP_Error {
		global $wpdb;

		$limit  = self::limit( $ability, $user_id );
		$window = (int) floor( time() / self::WINDOW_SECONDS );
		$name   = self::option_name( $ability, $user_id );
		$table  = $wpdb->options;

		// One statement. The update keeps a later stored window and adds one to its count, starts an older window again at 1, and leaves a
		// value of another shape as it is, so the read below refuses it. The values are bound again in the update clause, because
		// VALUES() is deprecated from MySQL 8.0.20.
		$sql = $wpdb->prepare(
			'INSERT /* steadhand:read_limit */ INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) '
			. 'ON DUPLICATE KEY UPDATE option_value = IF( option_value REGEXP %s, '
			. 'IF( CAST( SUBSTRING_INDEX( option_value, %s, 1 ) AS UNSIGNED ) >= %d, '
			. 'CONCAT( SUBSTRING_INDEX( option_value, %s, 1 ), %s, CAST( CAST( SUBSTRING_INDEX( option_value, %s, -1 ) AS UNSIGNED ) + 1 AS CHAR ) ), %s ), '
			. 'option_value )',
			$table,
			$name,
			$window . ':1',
			'no',
			'^[0-9]+:[0-9]+$',
			':',
			$window,
			':',
			':',
			':',
			$window . ':1'
		);

		$previous = $wpdb->suppress_errors( true );
		try {
			$wpdb->last_error = '';
			$written          = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared above; the count must not come from the object cache.
		} finally {
			$wpdb->flush();
			$wpdb->suppress_errors( $previous );
		}

		if ( false === $written ) {
			return self::unavailable();
		}

		$rows = CheckedRead::rows(
			$wpdb->prepare( 'SELECT /* steadhand:read_limit */ option_value FROM %i WHERE option_name = %s', $table, $name )
		);

		if ( null === $rows || 1 !== count( $rows ) ) {
			return self::unavailable();
		}

		$value = (string) ( $rows[0]['option_value'] ?? '' );
		if ( 1 !== preg_match( self::SHAPE, $value, $parts ) || (int) $parts[1] < $window ) {
			return self::unavailable();
		}

		if ( (int) $parts[2] > $limit ) {
			return new \WP_Error(
				'steadhand_guardrail_blocked',
				/* translators: A refusal: the agent has reached its per-minute limit for rendering pages. */
				__( 'This agent has rendered too many pages in the last minute. Wait a minute, then try again.', 'steadhand' ),
				array( 'status' => 422 )
			);
		}

		return true;
	}

	/**
	 * Deletes every counter row. Called by uninstall.php.
	 */
	public static function uninstall(): void {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall removes the rows of this site's options table.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is $wpdb->options.
				$wpdb->esc_like( 'steadhand_' ) . '%' . $wpdb->esc_like( '_count_' ) . '%'
			)
		);
	}

	/**
	 * The name of an agent's counter row for this ability.
	 *
	 * @param RateLimitedRead $ability The ability.
	 * @param int             $user_id The agent.
	 */
	private static function option_name( RateLimitedRead $ability, int $user_id ): string {
		return 'steadhand_' . $ability->read_limit_key() . '_count_' . $user_id;
	}

	/**
	 * The calls per minute allowed for this agent and this ability.
	 *
	 * @param RateLimitedRead $ability The ability.
	 * @param int             $user_id The agent.
	 * @return int
	 */
	private static function limit( RateLimitedRead $ability, int $user_id ): int {
		$default = $ability->default_read_limit();

		try {
			$limit = apply_filters( $ability->read_limit_filter(), $default, $user_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.NotLowercase,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The name comes from the ability (read_limit_filter()), a literal listed in docs/HOOKS.md.
		} catch ( \Throwable ) {
			return $default;
		}

		if ( is_string( $limit ) && 1 === preg_match( '/^\d+\z/', $limit ) ) {
			$limit = (int) $limit;
		}

		if ( ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_LIMIT ) {
			return $default;
		}

		return $limit;
	}

	/**
	 * The refusal when the count could not be written or read, or does not match the window. The same code and text as a guard
	 * that cannot check a call (Pipeline's guard_unavailable()).
	 */
	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'steadhand_guardrail_blocked', __( 'A guardrail could not check this call, so it was refused.', 'steadhand' ), array( 'status' => 422 ) );
	}
}
