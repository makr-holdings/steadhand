<?php
/**
 * A class with __wakeup(), so a test can see whether an unserialize instantiated it.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * A class with __wakeup(), so a test can see whether an unserialize instantiated it.
 */
final class TrashOptionsWakeupProbe {

	/**
	 * How many times __wakeup() ran.
	 *
	 * @var int
	 */
	public static int $wakeups = 0;

	/**
	 * A post ID, so the serialized object carries one.
	 *
	 * @var int
	 */
	public int $id = 12;

	/**
	 * Counts the call.
	 */
	public function __wakeup(): void {
		++self::$wakeups;
	}
}
