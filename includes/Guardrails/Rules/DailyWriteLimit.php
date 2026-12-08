<?php
/**
 * Caps how many writes an agent may make in 24 hours.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Guardrails\Rules;

use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Result;
use Steadhand\Guardrails\Rule;
use Steadhand\Log\DbLogger;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks a write when the agent has already made the limit's worth of writes in the last 24 hours (SPEC §6.1).
 *
 * Counts the change-log rows the agent made to the write abilities, with result ok, fixed or error, the same rows and the
 * same callable the per-minute rate limit uses. Uploads are write abilities, so they count too. Refused calls do not count.
 * The limit is 1000 unless the steadhand_daily_write_limit filter gives a whole number from 1 to 10000. It can be tuned but
 * never turned off. If the count cannot be read, the call is refused: DbLogger::count_recent() returns PHP_INT_MAX then.
 */
final class DailyWriteLimit implements Rule {

	/** Default and fallback limit, in writes in 24 hours. */
	public const DEFAULT_LIMIT = 1000;

	/** Highest limit the filter may set. */
	public const MAX_LIMIT = 10000;

	/** Length of the window, in seconds. */
	private const WINDOW_SECONDS = 86400;

	/**
	 * Returns the names of the write abilities.
	 *
	 * @var callable
	 */
	private $write_abilities;

	/**
	 * Constructor.
	 *
	 * @param DbLogger $log             Change log to count from.
	 * @param callable $write_abilities Returns the names of the write abilities. Called only when a write is checked.
	 */
	public function __construct( private DbLogger $log, callable $write_abilities ) {
		$this->write_abilities = $write_abilities;
	}

	/**
	 * Returns the rule's ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'steadhand/daily-write-limit';
	}

	/**
	 * Refuses the call when the agent is at its daily limit.
	 *
	 * @param Context $context The call.
	 * @return Result
	 */
	public function evaluate( Context $context ): Result {
		$abilities = array_values( (array) ( $this->write_abilities )() );
		$count     = $this->log->count_recent( $context->user_id, $abilities, self::WINDOW_SECONDS );
		$limit     = $this->limit( $context->user_id );

		if ( $count >= $limit ) {
			return Result::block(
				sprintf(
					/* translators: %d: the number of changes an agent may make in 24 hours. */
					__( 'This agent has reached its limit of %d changes in 24 hours, so nothing was changed. Try again later.', 'steadhand' ),
					$limit
				)
			);
		}

		return Result::allow();
	}

	/**
	 * The writes in 24 hours allowed for this user.
	 *
	 * @param int $user_id Agent user ID.
	 * @return int
	 */
	private function limit( int $user_id ): int {
		try {
			$limit = apply_filters( 'steadhand_daily_write_limit', self::DEFAULT_LIMIT, $user_id );
		} catch ( \Throwable ) {
			return self::DEFAULT_LIMIT;
		}

		if ( is_string( $limit ) && 1 === preg_match( '/^\d+\z/', $limit ) ) {
			$limit = (int) $limit;
		}

		if ( ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_LIMIT ) {
			return self::DEFAULT_LIMIT;
		}

		return $limit;
	}
}
