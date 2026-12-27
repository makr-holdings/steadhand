<?php
/**
 * The one line that a failed checked read writes to the PHP error log (CheckedRead::rows()): its exact text, its reasons, its callers,
 * what it never holds, how often it is written, and the steadhand_log_failed_reads filter.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use ReflectionClass;
use ReflectionProperty;
use Steadhand\Log\CheckedRead;
use Steadhand\Log\DbLogger;

/**
 * The error log is pointed at a file for each test, so the lines written can be read back. The fault tests elsewhere have the line
 * switched off by tests/bootstrap.php; this class switches it on for itself in setUp(). The static memo of CheckedRead is cleared in
 * setUp() and tearDown() through reflection, so each test starts with no failure recorded.
 */
final class CheckedReadLogLineTest extends TestCase {

	/**
	 * The reason categories the line can name.
	 */
	private const NOT_RUN   = 'not run';
	private const DB_ERROR  = 'database error';
	private const NO_RESULT = 'no result';
	private const NO_STMT   = 'no statement';

	/**
	 * The callers of the reads in these tests, as the line names them.
	 */
	private const CALLER_ONE = 'Steadhand\Tests\Integration\CheckedReadLogLineTest::caller_one';
	private const CALLER_TWO = 'Steadhand\Tests\Integration\CheckedReadLogLineTest::caller_two';

	/**
	 * The caller of a read made in a closure inside a test method, and of one made in a closure of DbLogger::page_of(), as the line names them.
	 */
	private const CLOSURE_IN_TEST = 'Steadhand\Tests\Integration\CheckedReadLogLineTest::{closure}';
	private const CLOSURE_IN_LOG  = 'Steadhand\Log\DbLogger::{closure}';

	/**
	 * Log file that receives the error log for this test.
	 *
	 * @var string
	 */
	private string $log_file = '';

	/**
	 * The error_log directive as it was before the test.
	 *
	 * @var string
	 */
	private string $previous_error_log = '';

	/**
	 * Hooks this test added, as array( hook name, callable, priority ), removed in tearDown().
	 *
	 * @var array<int, array{0: string, 1: callable, 2: int}>
	 */
	private array $hooks = array();

	/**
	 * Points the error log at a fresh file and clears the memo.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->log_file           = wp_tempnam( 'steadhand-logline-' );
		$this->previous_error_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Points the error log at a file this test owns, so the line can be read back; restored in tearDown().
		$GLOBALS['steadhand_test_log_failed_reads'] = true;
		$this->clear_memo();
	}

	/**
	 * Removes this test's hooks, restores the error log and deletes its file.
	 */
	protected function tearDown(): void {
		foreach ( $this->hooks as $hook ) {
			remove_filter( $hook[0], $hook[1], $hook[2] );
		}
		$this->hooks = array();

		$GLOBALS['steadhand_test_log_failed_reads'] = false;
		ini_set( 'error_log', $this->previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the value read in setUp().
		$this->clear_memo();

		if ( '' !== $this->log_file && file_exists( $this->log_file ) ) {
			wp_delete_file( $this->log_file );
		}

		parent::tearDown();
	}

	/**
	 * A clean read writes no line, and returns the rows it always returned.
	 */
	public function test_a_clean_read_writes_no_line(): void {
		$filter_calls = 0;
		$this->add_hook(
			'steadhand_log_failed_reads',
			static function ( $enabled ) use ( &$filter_calls ) {
				++$filter_calls;
				return $enabled;
			},
			20
		);

		$rows = CheckedRead::rows( 'SELECT 1 AS n' );

		$this->assertSame( array( array( 'n' => '1' ) ), $rows );
		$this->assertSame( array(), $this->log_lines() );
		$this->assertSame( 0, $filter_calls, 'The filter is not called on a clean read.' );
	}

	/**
	 * A statement that query() does not run (here, blanked by a query filter, with no error text) gives the "not run" line.
	 */
	public function test_a_statement_that_does_not_run_gives_the_not_run_line(): void {
		$this->blank_statements_with( 'STMTMARK_9c1e' );

		$this->assertNull( $this->caller_one( "SELECT 'LITERALVALUE_7f3a' AS v /* STMTMARK_9c1e */ FROM {$this->prefix()}options" ) );

		$this->assertSame( array( $this->expected( self::NOT_RUN, self::CALLER_ONE ) ), $this->log_lines() );
	}

	/**
	 * A statement the database rejects gives the "database error" line, and the database's own text is not in the line.
	 */
	public function test_a_database_error_gives_the_database_error_line_without_the_database_text(): void {
		$this->assertNull( $this->caller_one( "SELECT steadhand_nocol_5d2 FROM {$this->prefix()}steadhand_notable_5d2" ) );

		$lines = $this->log_lines();
		$this->assertSame( array( $this->expected( self::DB_ERROR, self::CALLER_ONE ) ), $lines );
		$this->assertStringNotContainsString( 'steadhand_notable_5d2', $lines[0] );
		$this->assertStringNotContainsString( 'steadhand_nocol_5d2', $lines[0] );
		$this->assertStringNotContainsString( $this->prefix(), $lines[0] );
	}

	/**
	 * A query that reports success but leaves last_result without rows gives the "no result" line.
	 */
	public function test_a_read_without_a_result_gives_the_no_result_line(): void {
		global $wpdb;

		$real = $wpdb;
		$wpdb = ( new ReflectionClass( NoResultWpdb::class ) )->newInstanceWithoutConstructor(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swapped for one call only, and restored in the finally below.
		try {
			$rows = $this->caller_one( 'SELECT 1 AS n' );
		} finally {
			$wpdb = $real; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the database object swapped above.
		}

		$this->assertNull( $rows );
		$this->assertSame( array( $this->expected( self::NO_RESULT, self::CALLER_ONE ) ), $this->log_lines() );
	}

	/**
	 * A missing statement (null or an empty string) gives the "no statement" line.
	 */
	public function test_a_missing_statement_gives_the_no_statement_line(): void {
		$this->assertNull( $this->caller_one( null ) );

		$this->assertSame( array( $this->expected( self::NO_STMT, self::CALLER_ONE ) ), $this->log_lines() );
	}

	/**
	 * A call that reaches CheckedRead through call_user_func has no class frame as its caller, so the line says "unknown caller".
	 */
	public function test_a_caller_without_a_class_is_named_unknown(): void {
		$this->assertNull( call_user_func( array( CheckedRead::class, 'rows' ), null ) );

		$this->assertSame( array( $this->expected( self::NO_STMT, 'unknown caller' ) ), $this->log_lines() );
	}

	/**
	 * The statement text, its marker comment, its literal and the table prefix never reach the line, for the not-run case.
	 */
	public function test_the_line_never_holds_the_statement_or_the_prefix(): void {
		$this->blank_statements_with( 'STMTMARK_9c1e' );

		$this->caller_one( "SELECT 'LITERALVALUE_7f3a' AS v /* STMTMARK_9c1e */ FROM {$this->prefix()}options" );

		$content = (string) file_get_contents( $this->log_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the test's own log file.
		$this->assertStringNotContainsString( 'LITERALVALUE_7f3a', $content );
		$this->assertStringNotContainsString( 'STMTMARK_9c1e', $content );
		$this->assertStringNotContainsString( 'SELECT', $content );
		$this->assertStringNotContainsString( $this->prefix(), $content );
	}

	/**
	 * The same failure twice in one request writes one line.
	 */
	public function test_the_same_failure_twice_writes_one_line(): void {
		$this->caller_one( null );
		$this->caller_one( '' );

		$this->assertSame( array( $this->expected( self::NO_STMT, self::CALLER_ONE ) ), $this->log_lines() );
	}

	/**
	 * Two different callers each write their own line, and so does one caller with two reasons.
	 */
	public function test_two_callers_and_two_reasons_each_write_a_line(): void {
		$this->blank_statements_with( 'STMTMARK_9c1e' );

		$this->caller_one( 'SELECT 1 /* STMTMARK_9c1e */' );
		$this->caller_two( 'SELECT 1 /* STMTMARK_9c1e */' );
		$this->caller_one( null );

		$this->assertSame(
			array(
				$this->expected( self::NOT_RUN, self::CALLER_ONE ),
				$this->expected( self::NOT_RUN, self::CALLER_TWO ),
				$this->expected( self::NO_STMT, self::CALLER_ONE ),
			),
			$this->log_lines()
		);
	}

	/**
	 * A filter that returns false switches the line off, and the read still returns null.
	 */
	public function test_a_filter_returning_false_writes_no_line(): void {
		$this->add_hook( 'steadhand_log_failed_reads', static fn(): bool => false, 20 );

		$this->assertNull( $this->caller_one( null ) );

		$this->assertSame( array(), $this->log_lines() );
	}

	/**
	 * A filter that returns a value other than exactly false leaves the line on.
	 */
	public function test_a_filter_returning_a_non_bool_leaves_the_line_on(): void {
		$this->add_hook( 'steadhand_log_failed_reads', static fn(): int => 0, 20 );

		$this->caller_one( null );

		$this->assertSame( array( $this->expected( self::NO_STMT, self::CALLER_ONE ) ), $this->log_lines() );
	}

	/**
	 * A filter that throws does not reach the caller: the read still returns null. The line is still written, because a broken filter
	 * never silences the record.
	 */
	public function test_a_filter_that_throws_still_returns_null(): void {
		$this->add_hook(
			'steadhand_log_failed_reads',
			static function (): bool {
				throw new \RuntimeException( 'Test: a filter that fails.' );
			},
			20
		);

		$this->assertNull( $this->caller_one( null ) );

		$this->assertSame( array( $this->expected( self::NO_STMT, self::CALLER_ONE ) ), $this->log_lines() );
	}

	/**
	 * A failed read made in a closure inside a test method names the closure as {closure} after the class, and never its own name.
	 */
	public function test_a_closure_caller_is_named_with_the_closure_marker(): void {
		$read = function () {
			return CheckedRead::rows( null );
		};

		$this->assertNull( $read() );

		$this->assertSame( array( $this->expected( self::NO_STMT, self::CLOSURE_IN_TEST ) ), $this->log_lines() );
	}

	/**
	 * Through production code: DbLogger::page_of() makes its count read inside a closure passed to quietly(). With that statement blanked,
	 * the read fails, the log reports the change log as unavailable, and the line names DbLogger's closure.
	 */
	public function test_a_closure_read_in_the_change_log_names_dblogger_with_the_closure_marker(): void {
		$this->blank_statements_with( 'steadhand:log_page_count' );

		$result = ( new DbLogger() )->query( 1, array(), 1, 10 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'steadhand_log_unavailable', $result->get_error_code() );
		$this->assertSame( array( $this->expected( self::NOT_RUN, self::CLOSURE_IN_LOG ) ), $this->log_lines() );
	}

	/**
	 * A failed read made from the failed-read filter is not logged, and the filter is called exactly once for the outer failure. The
	 * nested reads return null, with the same reason and caller as the outer one and with a different reason, and only the outer line is written.
	 */
	public function test_a_failed_read_made_inside_the_filter_is_not_logged_and_the_filter_runs_once(): void {
		$this->blank_statements_with( 'STMTMARK_nested_4b7d' );

		$calls  = 0;
		$nested = array();
		$this->add_hook(
			'steadhand_log_failed_reads',
			function ( $enabled ) use ( &$calls, &$nested ) {
				++$calls;
				if ( 1 === $calls ) {
					$nested[] = $this->caller_one( null );
					$nested[] = CheckedRead::rows( 'SELECT 1 /* STMTMARK_nested_4b7d */' );
				}

				return $enabled;
			},
			20
		);

		$this->assertNull( $this->caller_one( null ) );

		$this->assertSame( 1, $calls, 'The filter runs once for the outer failure.' );
		$this->assertSame( array( null, null ), $nested );
		$this->assertSame( array( $this->expected( self::NO_STMT, self::CALLER_ONE ) ), $this->log_lines() );
	}

	/**
	 * A read made from one method of this class.
	 *
	 * @param mixed $statement The statement.
	 * @return array<int, array<string, mixed>>|null
	 */
	private function caller_one( mixed $statement ): ?array {
		return CheckedRead::rows( $statement );
	}

	/**
	 * A read made from a second method of this class.
	 *
	 * @param mixed $statement The statement.
	 * @return array<int, array<string, mixed>>|null
	 */
	private function caller_two( mixed $statement ): ?array {
		return CheckedRead::rows( $statement );
	}

	/**
	 * The line the test expects for a reason and caller, exactly.
	 *
	 * @param string $reason The reason category.
	 * @param string $caller The caller as the line names it.
	 */
	private function expected( string $reason, string $caller ): string {
		return sprintf( 'Steadhand: a database read did not complete (%s) in %s. The result was not used.', $reason, $caller );
	}

	/**
	 * The lines written to this test's log file, without empty ones. error_log() adds its own "[date] " prefix when it writes to a file;
	 * that prefix is removed here, so the tests compare the text that Steadhand wrote.
	 *
	 * @return string[]
	 */
	private function log_lines(): array {
		$text = (string) file_get_contents( $this->log_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the test's own log file.

		$lines = array_filter( explode( "\n", $text ), static fn( string $line ): bool => '' !== $line );

		return array_values(
			array_map(
				static fn( string $line ): string => (string) preg_replace( '/^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]]+\] /', '', $line ),
				$lines
			)
		);
	}

	/**
	 * The table prefix of the test database.
	 */
	private function prefix(): string {
		global $wpdb;

		return $wpdb->prefix;
	}

	/**
	 * Blanks each statement that contains the marker, as a failed read looks to the code that makes it.
	 *
	 * @param string $marker Text the statement must contain.
	 */
	private function blank_statements_with( string $marker ): void {
		$this->add_hook(
			'query',
			static fn( $query ): string => str_contains( (string) $query, $marker ) ? '' : (string) $query,
			10
		);
	}

	/**
	 * Adds a hook and remembers it for tearDown().
	 *
	 * @param string   $name     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 */
	private function add_hook( string $name, callable $callback, int $priority ): void {
		add_filter( $name, $callback, $priority );
		$this->hooks[] = array( $name, $callback, $priority );
	}

	/**
	 * Clears the static memo of CheckedRead, so a test starts with no failure recorded.
	 */
	private function clear_memo(): void {
		( new ReflectionProperty( CheckedRead::class, 'logged_failures' ) )->setValue( null, array() );
	}
}
