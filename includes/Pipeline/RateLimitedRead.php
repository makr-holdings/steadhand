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
 * The key names the agent's counter: the count is stored in the row steadhand_<key>_count_<user ID>. Use lowercase letters, digits
 * and single underscores. The filter that sets the limit is named by read_limit_filter(), which returns its full name as a literal,
 * so a search for the name finds the ability.
 */
interface RateLimitedRead {

	/**
	 * Returns the key that names this ability's counter and its filter.
	 *
	 * @return string
	 */
	public function read_limit_key(): string;

	/**
	 * Returns the name of the filter that sets this ability's limit. The name is a literal in the ability's code, so it can be found
	 * by searching for it, and it is documented in docs/HOOKS.md.
	 *
	 * @return string
	 */
	public function read_limit_filter(): string;

	/**
	 * Returns the calls per minute an agent may make when the filter does not set a valid limit.
	 *
	 * @return int
	 */
	public function default_read_limit(): int;
}
