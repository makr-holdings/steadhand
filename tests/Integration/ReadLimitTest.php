<?php
/**
 * The per-minute limit on the get-rendered calls of each agent (ReadLimit, RateLimitedRead, SPEC §6.1).
 *
 * The counter is one options row per agent. Each test that sets its state writes the row directly with SQL (never with
 * update_option(), so the options cache is not part of it), and reads it the same way. The window is the current minute, read
 * from the clock as ReadLimit reads it. A test that sets the count to the limit writes the current window, so the next call is
 * in the same window as the count.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Pipeline\ReadLimit;

/**
 * Covers the refusal, the count, the window, the filter, the fail-closed paths, the statements of a call, the skipped calls
 * (refused before the limit, and check() alone), other abilities, and the cleanup on uninstall.
 */
final class ReadLimitTest extends ReadToolTestCase {

	use LogRows;

	private const TOOL_NAME   = 'steadhand-get-rendered';
	private const POST_TOOL   = 'steadhand-get-post';
	private const FILTER      = 'steadhand_render_limit_per_minute';
	private const REFUSAL     = 'This agent has rendered too many pages in the last minute. Wait a minute, then try again.';
	private const UNAVAILABLE = 'A guardrail could not check this call, so it was refused.';
	private const TAG         = 'steadhand:read_limit';

	/**
	 * Filters this class adds, as [hook, callback], removed in tearDown().
	 *
	 * @var array<int, array{0: string, 1: callable}>
	 */
	private array $filters = array();

	/**
	 * A page the administrator owns, rendered by the agent in most tests.
	 *
	 * @var int
	 */
	private int $page = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->act_as_agent();
		$this->page = $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Read limit page',
				'post_content' => '<!-- wp:paragraph --><p>READ-LIMIT-PAGE</p><!-- /wp:paragraph -->',
			)
		);
	}

	protected function tearDown(): void {
		foreach ( $this->filters as $filter ) {
			remove_filter( $filter[0], $filter[1], PHP_INT_MAX );
		}
		$this->filters = array();

		parent::tearDown();
	}

	/**
	 * Adds a filter for this test only.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 */
	private function filter( string $hook, callable $callback ): void {
		add_filter( $hook, $callback, PHP_INT_MAX, 2 );
		$this->filters[] = array( $hook, $callback );
	}

	/**
	 * The name of an agent's counter row.
	 *
	 * @param int $agent Agent user ID.
	 */
	private function counter( int $agent ): string {
		return 'steadhand_render_count_' . $agent;
	}

	/**
	 * The current window, as ReadLimit computes it.
	 */
	private function window(): int {
		return (int) floor( time() / 60 );
	}

	/**
	 * The window one minute after the current one. A row stored in it counts as the current window, because a later stored window is
	 * kept (ReadLimit), so a test that seeds it does not depend on the minute turning over while it runs.
	 */
	private function later(): int {
		return $this->window() + 1;
	}

	/**
	 * Writes an agent's counter row directly. Used to set the state a test starts from.
	 *
	 * @param int    $agent Agent user ID.
	 * @param string $value Stored value.
	 */
	private function set_counter( int $agent, string $value ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = %s", $this->counter( $agent ), $value, $value ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- The table is $wpdb->options; a test fixture.
	}

	/**
	 * The stored row of an agent's counter, or null when there is none. Read from the table, never through get_option().
	 *
	 * @param int $agent Agent user ID.
	 * @return array{option_value: string, autoload: string}|null
	 */
	private function counter_row( int $agent ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $this->counter( $agent ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- The table is $wpdb->options; a test fixture.

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Calls get-rendered for the fixture page as the current agent and returns the tool result.
	 */
	private function render(): array {
		return $this->tool_result( self::TOOL_NAME, array( 'id' => $this->page ) );
	}

	/**
	 * The stored value after the given number of calls in a fresh window: the window and the count.
	 *
	 * @param int $agent Agent user ID.
	 */
	private function count_of( int $agent ): int {
		$row = $this->counter_row( $agent );
		$this->assertNotNull( $row, 'The counter row exists.' );

		return (int) explode( ':', (string) $row['option_value'] )[1];
	}

	/**
	 * The thirtieth call is allowed and the thirty-first is refused, with the code, the text and a blocked change-log row. The count
	 * starts at 29 in the current window, so the next call is the thirtieth.
	 */
	public function test_the_thirtieth_call_is_allowed_and_the_thirty_first_is_refused(): void {
		$agent = get_current_user_id();
		$later = $this->later();
		$this->set_counter( $agent, $later . ':29' );

		$thirtieth = $this->render();
		$this->assertFalse( $thirtieth['isError'], 'The thirtieth call in the minute is within the default limit.' );

		$thirty_first = $this->render();
		$this->assertTrue( $thirty_first['isError'], 'The thirty-first call in the minute is refused.' );
		$this->assertSame( self::REFUSAL, $this->refusal_text( $thirty_first ) );
		$this->assertSame( 'steadhand_guardrail_blocked', $this->refusal_code( $thirty_first ) );

		$this->assertSame( $later . ':31', $this->counter_row( $agent )['option_value'], 'The refused call is counted too.' );

		$log = $this->latest_row( $agent );
		$this->assertSame( 'steadhand/get-rendered', $log['ability'] );
		$this->assertSame( 'blocked', $log['result'], 'The refusal is logged as blocked.' );
		$this->assertSame( self::REFUSAL, $log['message'] );
	}

	/**
	 * Each call in the minute counts one more, from a fresh row.
	 */
	public function test_each_call_in_a_minute_counts_one(): void {
		$agent = get_current_user_id();

		$this->render();
		$this->render();

		$this->assertSame( $this->window() . ':2', $this->counter_row( $agent )['option_value'] );
	}

	/**
	 * One agent at its limit does not stop another agent.
	 */
	public function test_another_agent_is_not_affected(): void {
		$first  = get_current_user_id();
		$second = $this->make_agent();
		$this->set_counter( $first, $this->later() . ':30' );

		$this->assertTrue( $this->render()['isError'], 'The first agent is at its limit.' );

		wp_set_current_user( $second );
		$this->assertFalse( $this->render()['isError'], 'The second agent has its own count.' );
		$this->assertSame( $this->window() . ':1', $this->counter_row( $second )['option_value'] );
	}

	/**
	 * A count from an older window starts again at 1 in the current window.
	 */
	public function test_a_new_window_starts_the_count_again(): void {
		$agent = get_current_user_id();
		$this->set_counter( $agent, ( $this->window() - 1 ) . ':30' );

		$this->assertFalse( $this->render()['isError'], 'A count from an earlier minute does not carry over.' );
		$this->assertSame( $this->window() . ':1', $this->counter_row( $agent )['option_value'] );
	}

	/**
	 * A count of 5 with a filter of '5' refuses the next call (6 is over 5). The filter gives a limit of 6 or more when the call
	 * should pass.
	 */
	public function test_the_filter_sets_the_limit(): void {
		$agent = get_current_user_id();
		$this->filter( self::FILTER, static fn(): string => '5' );
		$this->set_counter( $agent, $this->later() . ':5' );

		$this->assertTrue( $this->render()['isError'], 'The digit string 5 is the limit, so the sixth call is refused.' );
	}

	/**
	 * A whole-number limit from the filter is used.
	 */
	public function test_a_whole_number_from_the_filter_is_the_limit(): void {
		$agent = get_current_user_id();
		$this->filter( self::FILTER, static fn(): int => 10 );
		$this->set_counter( $agent, $this->later() . ':9' );

		$this->assertFalse( $this->render()['isError'], 'The tenth call is within a limit of 10.' );
		$this->assertTrue( $this->render()['isError'], 'The eleventh call is refused.' );
	}

	/**
	 * A filter value that is not a whole number from 1 to 600 gives the default of 30, and so does a filter that throws. Each value
	 * is tried from a count of 5, which would be refused under a limit of 5 and allowed under the default.
	 *
	 * Each case is the filter, the stored count the call starts from, and whether the call is refused under the default. The 601 case
	 * starts at 40: a valid 600 would allow it, so the refusal shows the default was used.
	 *
	 * @return array<string, array{0: callable, 1: int, 2: bool}>
	 * @throws \RuntimeException Not thrown: one filter value throws it, and the test gives the default.
	 */
	public static function invalid_filter_values(): array {
		return array(
			'zero'          => array( static fn(): int => 0, 5, false ),
			'negative'      => array( static fn(): int => -3, 5, false ),
			'above the cap' => array( static fn(): int => 601, 40, true ),
			'a float'       => array( static fn(): float => 2.0, 5, false ),
			'a word'        => array( static fn(): string => 'abc', 5, false ),
			'a null'        => array( static fn(): mixed => null, 5, false ),
			'a boolean'     => array( static fn(): bool => true, 5, false ),
			'a throw'       => array( static fn(): int => throw new \RuntimeException( 'A filter that throws.' ), 5, false ),
		);
	}

	/**
	 * Each invalid value gives the default limit of 30.
	 *
	 * @dataProvider invalid_filter_values
	 * @param callable $value   The filter callback.
	 * @param int      $count   The stored count the call starts from.
	 * @param bool     $refused Whether the default refuses the call from that count.
	 */
	public function test_an_invalid_filter_value_gives_the_default( callable $value, int $count, bool $refused ): void {
		$agent = get_current_user_id();
		$this->filter( self::FILTER, $value );
		$this->set_counter( $agent, $this->later() . ':' . $count );

		$this->assertSame( $refused, $this->render()['isError'], 'The default limit of 30 applies.' );
	}

	/**
	 * The largest valid limit, 600, is accepted.
	 */
	public function test_the_largest_valid_limit_is_accepted(): void {
		$agent = get_current_user_id();
		$this->filter( self::FILTER, static fn(): int => 600 );
		$this->set_counter( $agent, $this->later() . ':599' );

		$this->assertFalse( $this->render()['isError'], 'The 600th call is within the limit.' );
		$this->assertTrue( $this->render()['isError'], 'The 601st call is refused.' );
	}

	/**
	 * A counter write that fails refuses the call, with the text of a guard that could not check.
	 */
	public function test_a_counter_write_that_fails_refuses_the_call(): void {
		$agent = get_current_user_id();
		$later = $this->later();
		$this->set_counter( $agent, $later . ':3' );
		$this->fail_statements( 'INSERT' );

		$result = $this->render();

		$this->assertTrue( $result['isError'], 'The call is refused when the count cannot be written, although the row is under the limit.' );
		$this->assertSame( self::UNAVAILABLE, $this->refusal_text( $result ) );
		$this->assertSame( 'steadhand_guardrail_blocked', $this->refusal_code( $result ) );
		$this->assertSame( $later . ':3', $this->counter_row( $agent )['option_value'], 'The failed write leaves the row as it was.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'], 'The refusal is logged as blocked.' );
	}

	/**
	 * A throw inside the count (here, from the query filter, on the write) refuses the call: admit() fails closed.
	 */
	public function test_a_throw_while_counting_refuses_the_call(): void {
		$agent = get_current_user_id();
		$later = $this->later();
		$this->set_counter( $agent, $later . ':3' );
		$this->filter(
			'query',
			static function ( mixed $query ): mixed {
				if ( is_string( $query ) && str_contains( $query, self::TAG ) && str_contains( $query, 'INSERT' ) ) {
					throw new \RuntimeException( 'A throw while counting.' );
				}

				return $query;
			}
		);

		$result = $this->render();

		$this->assertTrue( $result['isError'], 'A throw while counting refuses the call.' );
		$this->assertSame( self::UNAVAILABLE, $this->refusal_text( $result ) );
		$this->assertSame( $later . ':3', $this->counter_row( $agent )['option_value'], 'Nothing was written.' );
	}

	/**
	 * A read-back that shows an older window than the current one refuses the call, although the stored row is fine.
	 */
	public function test_a_read_back_of_an_older_window_refuses_the_call(): void {
		$agent = get_current_user_id();
		$this->set_counter( $agent, $this->later() . ':3' );
		$older = $this->window() - 5;
		$this->filter(
			'query',
			static function ( mixed $query ) use ( $older ): mixed {
				if ( is_string( $query ) && str_contains( $query, 'SELECT /* ' . self::TAG ) ) {
					return "SELECT '" . $older . ":1' AS option_value";
				}

				return $query;
			}
		);

		$result = $this->render();

		$this->assertTrue( $result['isError'], 'A read back of an older window refuses the call.' );
		$this->assertSame( self::UNAVAILABLE, $this->refusal_text( $result ) );
	}

	/**
	 * A read-back that fails refuses the call too. The write before it had already counted the call.
	 */
	public function test_a_read_back_that_fails_refuses_the_call(): void {
		$agent = get_current_user_id();
		$later = $this->later();
		$this->set_counter( $agent, $later . ':3' );
		$this->fail_statements( 'SELECT' );

		$result = $this->render();

		$this->assertTrue( $result['isError'], 'The call is refused when the count cannot be read back.' );
		$this->assertSame( self::UNAVAILABLE, $this->refusal_text( $result ) );
		$this->assertSame( $later . ':4', $this->counter_row( $agent )['option_value'], 'The write before the failed read went through.' );
	}

	/**
	 * Stored values that do not have the shape <window>:<count>. {W} is the current window and {W+1} the next one.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function malformed_values(): array {
		return array(
			'a word'                       => array( 'garbage' ),
			'a count that is not a number' => array( '{W}:abc' ),
			'no count'                     => array( '{W}:' ),
			'no window'                    => array( ':4' ),
			'three parts'                  => array( '{W}:2:3' ),
			'a leading space'              => array( ' {W}:2' ),
		);
	}

	/**
	 * A malformed value refuses the call, and the row is left as it was: the statement does not reset it, so it does not let a call
	 * through.
	 *
	 * @dataProvider malformed_values
	 * @param string $shape The stored value, with {W} and {W+1} for the windows.
	 */
	public function test_a_malformed_stored_value_refuses_the_call( string $shape ): void {
		$agent = get_current_user_id();
		$value = str_replace( array( '{W+1}', '{W}' ), array( (string) ( $this->window() + 1 ), (string) $this->window() ), $shape );
		$this->set_counter( $agent, $value );

		$result = $this->render();

		$this->assertTrue( $result['isError'], 'A value that does not have the expected shape refuses the call.' );
		$this->assertSame( self::UNAVAILABLE, $this->refusal_text( $result ) );
		$this->assertSame( $value, $this->counter_row( $agent )['option_value'], 'The malformed value is left as it was.' );
	}

	/**
	 * A row for an earlier window is started again at 1 in the current window: the normal new minute, and a clock that was behind.
	 */
	public function test_an_earlier_window_is_reset_to_one(): void {
		$agent = get_current_user_id();
		$this->set_counter( $agent, ( $this->window() - 5 ) . ':99' );

		$this->assertFalse( $this->render()['isError'], 'A count from an earlier window does not carry over.' );
		$this->assertSame( $this->window() . ':1', $this->counter_row( $agent )['option_value'] );
	}

	/**
	 * A later stored window (a clock that was ahead) is kept, and its count goes on by one: it under the limit is allowed.
	 */
	public function test_a_later_window_under_the_limit_is_allowed_and_counted_in_place(): void {
		$agent = get_current_user_id();
		$later = $this->later();
		$this->set_counter( $agent, $later . ':5' );

		$this->assertFalse( $this->render()['isError'], 'A later window under the limit is allowed.' );
		$this->assertSame( $later . ':6', $this->counter_row( $agent )['option_value'], 'The later window is kept and counted in place.' );
	}

	/**
	 * A later stored window at the limit refuses the call and is not reset, so a server with a clock behind cannot reset the count.
	 */
	public function test_a_later_window_at_the_limit_is_refused_and_not_reset(): void {
		$agent = get_current_user_id();
		$later = $this->later();
		$this->set_counter( $agent, $later . ':30' );

		$this->assertTrue( $this->render()['isError'], 'A later window at the limit refuses the call.' );
		$this->assertSame( $later . ':31', $this->counter_row( $agent )['option_value'], 'The later window is kept, not reset to 1.' );
	}

	/**
	 * The row is never autoloaded, and get_option() is never called for it.
	 */
	public function test_the_row_is_not_autoloaded_and_get_option_is_never_used(): void {
		$name    = $this->counter( get_current_user_id() );
		$calls   = 0;
		$counter = static function ( mixed $pre ) use ( &$calls ): mixed {
			++$calls;
			return $pre;
		};
		$this->filter( 'pre_option_' . $name, $counter );

		$this->render();

		$this->assertSame( 'no', $this->counter_row( get_current_user_id() )['autoload'], 'The row is stored with autoload off.' );
		$this->assertSame( 0, $calls, 'get_option() is not called for the counter.' );
	}

	/**
	 * One allowed call makes exactly two statements against the counter: the one write and the one read back.
	 */
	public function test_an_allowed_call_makes_two_statements_for_the_counter(): void {
		$count   = 0;
		$counter = static function ( mixed $query ) use ( &$count ): mixed {
			if ( is_string( $query ) && str_contains( $query, self::TAG ) ) {
				++$count;
			}
			return $query;
		};
		$this->filter( 'query', $counter );

		$this->assertFalse( $this->render()['isError'] );

		$this->assertSame( 2, $count, 'One write and one read back.' );
	}

	/**
	 * A call refused by the permission check does not count: the agent has no read capability.
	 */
	public function test_a_call_refused_by_permission_does_not_count(): void {
		$agent = $this->make_agent( array( 'steadhand_read' => false ) );
		wp_set_current_user( $agent );

		$this->assertTrue( $this->render()['isError'], 'Without the read capability the call is refused.' );
		$this->assertNull( $this->counter_row( $agent ), 'A refused call writes no counter row.' );
	}

	/**
	 * A call refused by the object check does not count: a trashed post is not one the agent may read.
	 */
	public function test_a_call_refused_by_the_object_check_does_not_count(): void {
		$agent   = get_current_user_id();
		$trashed = $this->admin_post(
			array(
				'post_status' => 'trash',
				'post_title'  => 'Trashed page',
			)
		);

		$this->assertTrue( $this->tool_result( self::TOOL_NAME, array( 'id' => $trashed ) )['isError'], 'A trashed post is refused by the object check.' );
		$this->assertNull( $this->counter_row( $agent ), 'An object refusal writes no counter row.' );

		$this->assertFalse( $this->render()['isError'], 'The positive control: a readable post is allowed.' );
		$this->assertNotNull( $this->counter_row( $agent ) );
	}

	/**
	 * The permission check alone does not count: forty permission checks write nothing, and the execute step counts once.
	 */
	public function test_the_permission_check_alone_does_not_count(): void {
		$agent   = get_current_user_id();
		$ability = wp_get_ability( 'steadhand/get-rendered' );
		$this->assertNotNull( $ability, 'The fixture: the ability is registered.' );

		for ( $i = 0; $i < 40; $i++ ) {
			$ability->check_permissions( array( 'id' => $this->page ) );
		}

		$this->assertNull( $this->counter_row( $agent ), 'The checks wrote no counter row.' );

		$ability->execute( array( 'id' => $this->page ) );

		$this->assertSame( $this->window() . ':1', $this->counter_row( $agent )['option_value'], 'One execute counts once.' );
	}

	/**
	 * Another read ability is not limited, and it keeps no counter. A get-post call is allowed past the render limit.
	 */
	public function test_other_read_abilities_are_not_limited(): void {
		$agent = get_current_user_id();
		$this->set_counter( $agent, $this->window() . ':30' );

		$result = $this->tool_result( self::POST_TOOL, array( 'id' => $this->page ) );

		$this->assertFalse( $result['isError'], 'get-post is not limited by the render limit.' );
		$this->assertSame( $this->window() . ':30', $this->counter_row( $agent )['option_value'], 'get-post does not touch the render counter.' );
	}

	/**
	 * Uninstall removes the counter rows of every agent and no other option.
	 */
	public function test_uninstall_removes_the_counter_rows_only(): void {
		global $wpdb;

		$other = $this->make_agent();
		$this->set_counter( get_current_user_id(), $this->window() . ':1' );
		$this->set_counter( $other, $this->window() . ':2' );
		update_option( 'steadhand_read_limit_test_keep', 'kept' );

		ReadLimit::uninstall();

		$this->assertNull( $this->counter_row( get_current_user_id() ) );
		$this->assertNull( $this->counter_row( $other ) );
		$this->assertSame( 'kept', get_option( 'steadhand_read_limit_test_keep' ), 'Another option is not touched.' );
		delete_option( 'steadhand_read_limit_test_keep' );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'steadhand\\_%\\_count\\_%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- A fixed statement in a test.
	}

	/**
	 * The uninstall.php file calls the cleanup, so the rows are removed when the plugin is deleted.
	 */
	public function test_uninstall_php_removes_the_counter_rows(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A test reads the plugin's own file.

		$this->assertStringContainsString( '\\Steadhand\\Pipeline\\ReadLimit::uninstall();', $source );
	}

	/**
	 * The filter is documented in docs/HOOKS.md under its own name.
	 */
	public function test_the_filter_is_documented_in_hooks_md(): void {
		$hooks = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/HOOKS.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A test reads the plugin's own file.

		$this->assertStringContainsString( '### `' . self::FILTER . '`', $hooks );
	}

	/**
	 * Makes every statement that contains the given keyword fail, for the rest of the test. The statement is replaced by one that the
	 * database rejects, so the write or the read fails the way a real database error does.
	 *
	 * @param string $keyword The statement's first word, INSERT or SELECT.
	 */
	private function fail_statements( string $keyword ): void {
		$this->filter(
			'query',
			static function ( mixed $query ) use ( $keyword ): mixed {
				if ( is_string( $query ) && str_contains( $query, self::TAG ) && str_starts_with( ltrim( $query ), $keyword ) ) {
					return 'SELECT steadhand_no_such_column FROM steadhand_no_such_table';
				}
				return $query;
			}
		);
	}
}
