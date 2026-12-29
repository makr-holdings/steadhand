<?php
/**
 * A read ability that has a per-minute limit on the calls each agent may make (SPEC §6.1).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Pipeline;

defined( 'ABSPATH' ) || exit;

/**
 * An ability that implements this interface is counted by ReadLimit once per call that the pipeline runs (after its permission
 * and object checks have allowed the call, and before its execute step). A call past the limit is refused, and logged as blocked.
 *
 * The key names the counter and the filter: the agent's count is stored in the row steadhand_<key>_count_<user ID>, and the limit
 * is set by the filter steadhand_<key>_limit_per_minute. Use lowercase letters, digits and single underscores.
 */
interface RateLimitedRead {

	/**
	 * Returns the key that names this ability's counter and its filter.
	 *
	 * @return string
	 */
	public function read_limit_key(): string;

	/**
	 * Returns the calls per minute an agent may make when the filter does not set a valid limit.
	 *
	 * @return int
	 */
	public function default_read_limit(): int;
}
