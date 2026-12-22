<?php
/**
 * Refuses to change a post while someone else is editing it in WordPress.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Guardrails\Rules;

use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Result;
use Steadhand\Guardrails\Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks a write to a post that another user has open in the block editor right now.
 *
 * Reads the _edit_lock meta that core writes when a user opens a post ("<timestamp>:<user id>"). A lock counts when its
 * timestamp is within the wp_check_post_lock_window filter's window (core's filter, 150 seconds by default) and its
 * user is someone other than the agent. A lock held by the agent, a stale lock, a malformed lock and a lock with user
 * 0 do not block. The refusal does not name the other user.
 *
 * The lock is read two ways: through get_post_meta(), and straight from the postmeta table with a checked read. The
 * post is locked if either source has a live lock. A lock the checked read cannot make out (the read failed) refuses the
 * write, so a database fault cannot read as "no lock". Core's read can be blanked or served from cache, and the direct read
 * is what catches that.
 *
 * Older WordPress wrote a lock with the timestamp only. For that format the user is read from _edit_last, and every source
 * of _edit_last must name the agent. A fresh timestamp-only lock blocks unless it does, so a missing holder fails safe.
 *
 * The definition of a live lock is in is_locked(), which the administrator's undo uses as well. The exemptions above (the
 * agent's own lock, user 0, and _edit_last naming the agent) are the agent's alone, so they are kept here and not in is_locked().
 */
final class EditLock implements Rule {

	/** Default window, in seconds, the same as core's. */
	public const DEFAULT_WINDOW = 150;

	/** Longest window the filter may set, in seconds. */
	public const MAX_WINDOW = 3600;

	/**
	 * Returns the rule's ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'steadhand/edit-lock';
	}

	/**
	 * Whether the post has a live edit lock, held by anyone. A lock is live when its timestamp is inside the window, judged as
	 * evaluate() judges it. The holder is not considered: a lock of the administrator's own session, a lock held by user 0 and a
	 * timestamp-only lock are all live. Callers that exempt a holder do it themselves. A lock that cannot be read counts as held,
	 * so the answer is true.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_locked( int $post_id ): bool {
		$sources = self::sources( $post_id );
		if ( null === $sources ) {
			return true;
		}

		foreach ( $sources['locks'] as $lock ) {
			if ( null !== self::parse( $lock ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Refuses the call when another user holds a live edit lock on the post, or when the lock cannot be read.
	 *
	 * @param Context $context The call.
	 * @return Result
	 */
	public function evaluate( Context $context ): Result {
		if ( 'post' !== $context->object_type || $context->object_id <= 0 ) {
			return Result::allow();
		}

		$sources = self::sources( $context->object_id );
		if ( null === $sources ) {
			return $this->unreadable();
		}

		foreach ( $sources['locks'] as $raw ) {
			$lock = self::parse( $raw );
			if ( null === $lock ) {
				continue;
			}

			if ( null !== $lock['holder'] ) {
				$holder = $lock['holder'];
				if ( $holder > 0 && $holder !== $context->user_id ) {
					return $this->refuse();
				}

				continue;
			}

			// The legacy format, timestamp only: the user is in _edit_last. Every source must name the agent, so a missing,
			// zero or other holder blocks.
			if ( ! self::last_names_agent( $sources['last'], $context->user_id ) ) {
				return $this->refuse();
			}
		}

		return Result::allow();
	}

	/**
	 * The lock meta of the post as the two sources see it, or null when the checked read failed. Each _edit_lock value is read on its
	 * own: with several rows, any live one held by another user blocks.
	 *
	 * The get_post_meta() calls run first. Their cache load runs a query that leaves rows in $wpdb->last_result, and lock_rows() flushes them
	 * after its own read, so nothing is left behind for a later blanked read of core's.
	 *
	 * @param int $post_id Post ID.
	 * @return array{locks: array<int, mixed>, last: array<int, mixed>}|null The _edit_lock values and the _edit_last values from
	 *                                                                        both sources; null when the checked read failed.
	 */
	private static function sources( int $post_id ): ?array {
		$locks = array( get_post_meta( $post_id, '_edit_lock', true ) );
		$last  = array( get_post_meta( $post_id, '_edit_last', true ) );

		$rows = self::lock_rows( $post_id );
		if ( null === $rows ) {
			return null;
		}

		foreach ( $rows as $row ) {
			if ( '_edit_lock' === $row['meta_key'] ) {
				$locks[] = $row['meta_value'];
			} elseif ( '_edit_last' === $row['meta_key'] ) {
				$last[] = $row['meta_value'];
			}
		}

		return array(
			'locks' => $locks,
			'last'  => $last,
		);
	}

	/**
	 * Reads the post's _edit_lock and _edit_last rows from the postmeta table in one checked query. The rows are flushed afterwards,
	 * so a later blanked read of core's does not take them.
	 *
	 * A row must have both columns, meta_key as a string and meta_value as a string or NULL. A NULL meta_value is read as '', which
	 * is no lock: core stores a NULL when a lock is set to null. Any other row means the statement was swapped for another one (a
	 * query filter can do that), so the read is a failure. A statement rewritten so that it returns no lock rows, whether no rows or
	 * rows with the right columns and other keys, cannot be told from a clean read with no lock; that is a known limit.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array{meta_key: string, meta_value: string}>|null The rows, or null when the read failed.
	 */
	private static function lock_rows( int $post_id ): ?array {
		global $wpdb;

		$prepared = $wpdb->prepare(
			"SELECT /* steadhand:edit_lock */ meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ( '_edit_lock', '_edit_last' )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name; the post ID goes through prepare().
			$post_id
		);

		$rows = self::checked_rows( $prepared );
		$wpdb->flush();

		if ( null === $rows ) {
			return null;
		}

		foreach ( $rows as $index => $row ) {
			if ( ! array_key_exists( 'meta_key', $row ) || ! array_key_exists( 'meta_value', $row ) || ! is_string( $row['meta_key'] ) ) {
				return null;
			}

			if ( null === $row['meta_value'] ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The row's own column from the checked read.
				$rows[ $index ]['meta_value'] = ''; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The row's own column from the checked read.
			} elseif ( ! is_string( $row['meta_value'] ) ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The row's own column from the checked read.
				return null;
			}
		}

		return $rows;
	}

	/**
	 * Runs a prepared read and returns its rows as associative arrays, or null when the read did not run cleanly. The statement is run
	 * with query() and the rows are read from last_result only after that succeeds. The check is needed because query() returns false
	 * on paths that set no error: a query filter that blanks the statement, a connection that is not ready, and a lost connection that
	 * cannot be re-opened. On those paths get_results() returns the rows of an earlier query, or an empty list, and would read as "no
	 * lock". So a read is clean only when query() did not return false, last_error is empty, and last_result is an array.
	 *
	 * @param mixed $prepared The statement from $wpdb->prepare(); null or '' is a failed read.
	 * @return array<int, array<string, mixed>>|null The rows, or null when the read did not run cleanly.
	 */
	private static function checked_rows( mixed $prepared ): ?array {
		global $wpdb;

		if ( ! is_string( $prepared ) || '' === $prepared ) {
			return null;
		}

		$wpdb->last_error = '';
		$ran              = $wpdb->query( $prepared ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The caller prepared the statement; query() is called here so that its return value and last_error can be checked before the rows are read.
		if ( false === $ran || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			return null;
		}

		return array_map( 'get_object_vars', $wpdb->last_result );
	}

	/**
	 * Whether every _edit_last value names the agent. Missing, zero, non-numeric or another user's value gives false, and so does an
	 * empty list.
	 *
	 * @param array<int, mixed> $last    The _edit_last values from every source.
	 * @param int               $user_id Agent user ID.
	 * @return bool
	 */
	private static function last_names_agent( array $last, int $user_id ): bool {
		if ( $user_id <= 0 || array() === $last ) {
			return false;
		}

		foreach ( $last as $value ) {
			if ( ! is_scalar( $value ) || (int) $value !== $user_id ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The lock, when it is live. Parsed as core's wp_check_post_lock() does (wp-admin/includes/post.php): the text before the
	 * first colon is the time, and the text after it is the user. Numeric casts make " 1700000000:5" and "1700000000:5\n" mean what
	 * core makes of them. A lock that is not a number gives 0, which is not live.
	 *
	 * @param mixed $lock The _edit_lock value.
	 * @return array{holder: int|null}|null The user the lock names, or null for the timestamp-only format; null when the lock is not live.
	 */
	private static function parse( mixed $lock ): ?array {
		if ( ! is_string( $lock ) || '' === $lock ) {
			return null;
		}

		$parts = explode( ':', $lock );
		$since = (int) $parts[0];
		if ( $since <= time() - self::window() ) {
			return null;
		}

		return array(
			'holder' => isset( $parts[1] ) ? (int) $parts[1] : null,
		);
	}

	/**
	 * The refusal for a post that someone else holds a live lock on. It does not name that user.
	 *
	 * @return Result
	 */
	private function refuse(): Result {
		return Result::block(
			__( 'Someone is editing this post in WordPress right now. Try again after they finish.', 'steadhand' )
		);
	}

	/**
	 * The refusal when the lock cannot be read. It does not say that someone is editing the post, because nobody is known to be.
	 *
	 * @return Result
	 */
	private function unreadable(): Result {
		return Result::block(
			__( 'Steadhand could not check whether someone is editing this post in WordPress. Nothing was changed. Try again.', 'steadhand' )
		);
	}

	/**
	 * The lock window in seconds, from core's filter. Anything that is not a whole number from 1 to 3600 gives the default.
	 *
	 * @return int
	 */
	public static function window(): int {
		try {
			// Core's own filter, so its name is not ours to prefix.
			$window = apply_filters( 'wp_check_post_lock_window', self::DEFAULT_WINDOW ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		} catch ( \Throwable ) {
			return self::DEFAULT_WINDOW;
		}

		if ( is_string( $window ) && 1 === preg_match( '/^\d+\z/', $window ) ) {
			$window = (int) $window;
		}

		if ( ! is_int( $window ) || $window < 1 || $window > self::MAX_WINDOW ) {
			return self::DEFAULT_WINDOW;
		}

		return $window;
	}
}
