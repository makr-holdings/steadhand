<?php
/**
 * The daily write cap guardrail: writes in 24 hours per agent, over every write ability, counted from the change log.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\Registry;
use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Result;
use Steadhand\Guardrails\Rules\DailyWriteLimit;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\Pipeline;
use Steadhand\Plugin;

/**
 * Covers SPEC §6.1 (daily write cap). The change-log rows are written directly, so the count is what the table holds. Rows
 * are written in bulk so that the real default of 1000 can be reached in a test.
 */
final class DailyWriteLimitRuleTest extends LogTestCase {

	private const WRITE = 'steadhand/probe-write';

	private const MESSAGE = 'This agent has reached its limit of 1000 changes in 24 hours, so nothing was changed. Try again later.';

	/**
	 * Adds write rows for a user in bulk, all at the same time.
	 *
	 * @param int    $user_id     User ID.
	 * @param int    $count       How many rows.
	 * @param string $result      Result of each row.
	 * @param string $ability     Ability of each row.
	 * @param int    $seconds_ago How long ago each row was created, in seconds.
	 */
	private function bulk( int $user_id, int $count, string $result = Entry::RESULT_OK, string $ability = self::WRITE, int $seconds_ago = 7200 ): void {
		global $wpdb;

		$table   = Schema::table();
		$created = gmdate( 'Y-m-d H:i:s', time() - $seconds_ago );

		for ( $done = 0; $done < $count; $done += 500 ) {
			$chunk  = min( 500, $count - $done );
			$values = array_fill( 0, $chunk, '(%s, %d, %s, %s, %s, %s, %s)' );
			$args   = array();
			for ( $i = 0; $i < $chunk; $i++ ) {
				array_push( $args, $created, $user_id, $ability, $result, '{}', '', '' );
			}

			// The table name is fixed and the placeholders are built from counts; every value is bound by prepare().
			$sql = "INSERT INTO {$table} (created_at, user_id, ability, result, input, message, guardrail_notes) VALUES " . implode( ', ', $values ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See the comment above.
			$wpdb->query( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture written straight to the change-log table.
		}
	}

	/**
	 * Runs the rule for a write by this user, with the probe's write names.
	 *
	 * @param int $user_id User ID.
	 */
	private function evaluate( int $user_id ): Result {
		$rule = new DailyWriteLimit( new DbLogger(), static fn(): array => array( self::WRITE ) );

		return $rule->evaluate( new Context( self::WRITE, 'steadhand_write_drafts', $user_id, array(), 'post', 0 ) );
	}

	/**
	 * The names of the write abilities the real registry has, so a new write ability is covered without a change here.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function write_ability_names(): array {
		$cases = array();
		foreach ( ( new Registry( new Pipeline( new SpyLogger() ) ) )->write_names() as $name ) {
			$cases[ $name ] = array( $name );
		}

		return $cases;
	}

	public function test_the_rule_has_the_documented_id(): void {
		$this->assertSame( 'steadhand/daily-write-limit', ( new DailyWriteLimit( new DbLogger(), static fn(): array => array() ) )->id() );
	}

	public function test_it_runs_right_after_the_rate_limit(): void {
		$ids = array_map(
			static fn( $rule ): string => $rule->id(),
			( new Plugin() )->engine()->built_in_rules()
		);

		$this->assertSame( 'steadhand/rate-limit', $ids[0] );
		$this->assertSame( 'steadhand/daily-write-limit', $ids[1], 'The daily write cap is the second rule, so the cheap per-minute refusal comes first.' );
	}

	public function test_the_write_names_of_the_registry_include_uploads(): void {
		$names = ( new Registry( new Pipeline( new SpyLogger() ) ) )->write_names();

		$this->assertContains( 'steadhand/upload-media', $names, 'Uploads are writes, so they count toward the daily cap.' );
	}

	/**
	 * At the real default: the 999th write in a day passes, and the 1000th call is refused.
	 */
	public function test_the_999th_write_passes_and_the_1000th_is_refused_at_the_default(): void {
		$user = self::factory()->user->create();

		$this->bulk( $user, 999 );
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode(), 'With 999 writes recorded, the next one may proceed.' );

		$this->bulk( $user, 1 );
		$blocked = $this->evaluate( $user );
		$this->assertSame( Result::MODE_BLOCK, $blocked->mode(), 'With 1000 writes recorded, the next call is refused.' );
		$this->assertSame( self::MESSAGE, $blocked->message() );
	}

	public function test_rows_older_than_24_hours_do_not_count(): void {
		$user = self::factory()->user->create();

		$this->bulk( $user, 1000, Entry::RESULT_OK, self::WRITE, 90000 );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode() );
	}

	public function test_rows_just_inside_24_hours_count(): void {
		$user = self::factory()->user->create();

		$this->bulk( $user, 1000, Entry::RESULT_OK, self::WRITE, 86000 );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $user )->mode() );
	}

	public function test_blocked_rows_do_not_count(): void {
		$user = self::factory()->user->create();

		$this->bulk( $user, 1000, Entry::RESULT_BLOCKED );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode() );
	}

	public function test_errors_and_fixed_writes_count(): void {
		$user = self::factory()->user->create();

		$this->bulk( $user, 500, Entry::RESULT_ERROR );
		$this->bulk( $user, 500, Entry::RESULT_FIXED );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $user )->mode() );
	}

	public function test_another_agents_writes_do_not_count(): void {
		$user  = self::factory()->user->create();
		$other = self::factory()->user->create();

		$this->bulk( $other, 1000 );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode() );
	}

	public function test_read_rows_do_not_count(): void {
		$user = self::factory()->user->create();

		$this->bulk( $user, 1000, Entry::RESULT_OK, 'steadhand/get-site-info' );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode() );
	}

	/**
	 * Every write ability's rows count, so a write ability that the cap missed fails here. The list comes from the registry.
	 *
	 * @dataProvider write_ability_names
	 *
	 * @param string $ability A write ability.
	 */
	public function test_rows_of_every_write_ability_count( string $ability ): void {
		$names = ( new Registry( new Pipeline( new SpyLogger() ) ) )->write_names();
		add_filter( 'steadhand_daily_write_limit', static fn(): int => 2 );
		$rule = new DailyWriteLimit( new DbLogger(), static fn(): array => $names );
		$user = self::factory()->user->create();

		$this->bulk( $user, 1, Entry::RESULT_OK, $ability );
		$this->assertSame( Result::MODE_ALLOW, $rule->evaluate( new Context( self::WRITE, 'steadhand_write_drafts', $user, array(), 'post', 0 ) )->mode(), "One $ability row leaves room." );

		$this->bulk( $user, 1, Entry::RESULT_OK, $ability );
		$this->assertSame( Result::MODE_BLOCK, $rule->evaluate( new Context( self::WRITE, 'steadhand_write_drafts', $user, array(), 'post', 0 ) )->mode(), "Two $ability rows reach the limit of 2." );
	}

	/**
	 * Values the filter may return that are not a whole number from 1 to 10000 fall back to 1000. The probe is one below the
	 * fallback limit, so a fallback is visible as a pass.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function values_that_fall_back_to_the_default(): array {
		return array(
			'zero'               => array( 0 ),
			'negative'           => array( -1 ),
			'text'               => array( 'abc' ),
			'above range'        => array( 10001 ),
			'string above range' => array( '10001' ),
			'null'               => array( null ),
			'float'              => array( 12.5 ),
			'array'              => array( array( 5 ) ),
		);
	}

	/**
	 * A filter value outside the accepted range falls back to the default.
	 *
	 * @dataProvider values_that_fall_back_to_the_default
	 *
	 * @param mixed $value What the filter returns.
	 */
	public function test_a_filter_value_outside_the_accepted_range_falls_back_to_1000( mixed $value ): void {
		add_filter( 'steadhand_daily_write_limit', static fn(): mixed => $value );
		$user = self::factory()->user->create();

		$this->bulk( $user, 999 );
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode() );

		$this->bulk( $user, 1 );
		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $user )->mode() );
	}

	public function test_a_limit_of_1_is_accepted(): void {
		add_filter( 'steadhand_daily_write_limit', static fn(): int => 1 );
		$user = self::factory()->user->create();

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode(), 'With no writes recorded, the first one may proceed.' );

		$this->bulk( $user, 1 );
		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $user )->mode() );
	}

	public function test_a_limit_of_10000_is_accepted_and_10001_is_not(): void {
		add_filter( 'steadhand_daily_write_limit', static fn(): int => 10000 );
		$user = self::factory()->user->create();

		$this->bulk( $user, 9999 );
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode() );

		$this->bulk( $user, 1 );
		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $user )->mode() );
	}

	public function test_a_digit_string_filter_value_is_used_and_named_in_the_refusal(): void {
		add_filter( 'steadhand_daily_write_limit', static fn(): string => '5' );
		$user = self::factory()->user->create();

		$this->bulk( $user, 5 );
		$blocked = $this->evaluate( $user );

		$this->assertSame( Result::MODE_BLOCK, $blocked->mode() );
		$this->assertSame(
			'This agent has reached its limit of 5 changes in 24 hours, so nothing was changed. Try again later.',
			$blocked->message()
		);
	}

	public function test_a_throwing_filter_falls_back_to_1000(): void {
		add_filter(
			'steadhand_daily_write_limit',
			static function (): int {
				throw new \RuntimeException( 'Filter failed.' );
			}
		);
		$user = self::factory()->user->create();

		$this->bulk( $user, 999 );
		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $user )->mode() );

		$this->bulk( $user, 1 );
		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $user )->mode() );
	}

	/**
	 * A count that cannot be read refuses the call. The count returns PHP_INT_MAX when the query fails.
	 */
	public function test_a_failed_count_blocks_the_call(): void {
		$user  = self::factory()->user->create();
		$table = Schema::table();
		add_filter(
			'query',
			static function ( string $query ) use ( $table ): string {
				return str_starts_with( $query, 'SELECT COUNT(*) FROM ' . $table )
					? str_replace( 'FROM ' . $table, 'FROM ' . $table . '_missing', $query )
					: $query;
			}
		);

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $user )->mode(), 'A count that cannot be read fails closed.' );
	}
}
