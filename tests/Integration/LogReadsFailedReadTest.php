<?php
/**
 * The change-log and snapshot reads that Steadhand checks: a read that did not run cleanly is never taken for an empty result, and a
 * row that is not the one asked for is never returned.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\UndoHandler;
use Steadhand\Guardrails\Engine;
use Steadhand\Guardrails\Rules\DailyWriteLimit;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Log\Schema;
use Steadhand\Log\SnapshotStore;
use Steadhand\Pipeline\Pipeline;

/**
 * Covers the checked reads of the change log (DbLogger) and the snapshots table (SnapshotStore). Each failure is made with a query
 * filter that blanks the statement Steadhand marks with a comment, so the read fails the way a failed database read does: query()
 * returns false and last_result keeps the rows of the read before it. Several tests first run another read, so that last_result holds
 * other rows, which is the case the old reads returned as their own. The filters are removed by PostWriteTestCase::tearDown().
 */
final class LogReadsFailedReadTest extends PostWriteTestCase {

	private const WRITE    = 'steadhand/probe-write';
	private const UPDATE   = 'steadhand/update-post';
	private const TERMS    = 'steadhand/set-post-terms';
	private const UNDO     = 'steadhand/undo-change';
	private const GET      = 'steadhand/get-change-log';
	private const UNAVAIL  = 'steadhand_log_unavailable';
	private const COUNT    = 'steadhand:log_count';
	private const REFUSED  = 'steadhand:log_refusals';
	private const PAGE_CNT = 'steadhand:log_page_count';
	private const PAGE     = 'steadhand:log_page */';
	private const ROW      = 'steadhand:log_row';
	private const USERS    = 'steadhand:log_users';
	private const SNAPSHOT = 'steadhand:snapshot_row';

	/** An ID no change-log or snapshot row has. */
	private const MISSING_ID = 987654321;

	/**
	 * The filter that makes the admin undo's wp_die() throw, so a refusal is caught by the test.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $die_filter = null;

	protected function setUp(): void {
		parent::setUp();

		// A test double: the message is never printed, and a test that expects a refusal catches the exception.
		$handler          = static function ( $message ): void {
			throw new \WPDieException( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- See the comment above.
		};
		$this->die_filter = static fn() => $handler;
		add_filter( 'wp_die_handler', $this->die_filter, PHP_INT_MAX );
	}

	protected function tearDown(): void {
		if ( null !== $this->die_filter ) {
			remove_filter( 'wp_die_handler', $this->die_filter, PHP_INT_MAX );
		}
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_METHOD'] );

		parent::tearDown();
	}

	/**
	 * Runs one successful read of another statement, so that last_result holds its rows when the next read is blanked.
	 *
	 * @param string $sql Statement.
	 */
	private function leave_rows_of( string $sql ): void {
		global $wpdb;

		$wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixture read of another statement, so that last_result holds its rows.
	}

	/**
	 * A draft with a title, made by the administrator, and its ID.
	 *
	 * @param string $title Post title.
	 */
	private function titled_draft( string $title ): int {
		return $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => $title,
			)
		);
	}

	/**
	 * Calls update-post as the current user, to set a post's title.
	 *
	 * @param int    $post  Post ID.
	 * @param string $title New title.
	 */
	private function retitle( int $post, string $title ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => $title,
			)
		);
	}

	/**
	 * A post_tag term named "Agent tag", and its ID.
	 */
	private function agent_tag(): int {
		return (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Agent tag',
			)
		);
	}

	/**
	 * Adds one change-log row for a user, at the current time.
	 *
	 * @param int    $user_id User ID.
	 * @param string $result  Result.
	 * @param string $message Message.
	 */
	private function row_for( int $user_id, string $result = Entry::RESULT_OK, string $message = '' ): int {
		return $this->insert_row(
			array(
				'user_id' => $user_id,
				'ability' => self::WRITE,
				'result'  => $result,
				'message' => $message,
			)
		);
	}

	/**
	 * Saves one terms state inside a real write, as an agent (the write probe needs a Steadhand capability), and returns the
	 * snapshot's row ID.
	 *
	 * @param int $post  Post ID.
	 * @param int $terms Term ID to put in the state.
	 */
	private function save_snapshot( int $post, int $terms ): int {
		$this->act_as_agent();

		return (int) $this->in_write(
			static fn(): int => SnapshotStore::save(
				SnapshotStore::KIND_POST_TERMS,
				'post',
				$post,
				array(
					'taxonomy' => 'post_tag',
					'term_ids' => array( $terms ),
				)
			)
		);
	}

	/**
	 * Sets a post's tags as the current agent with set-post-terms, and returns the change-log entry it wrote.
	 *
	 * @param int   $agent Agent user ID.
	 * @param int   $post  Post ID.
	 * @param int[] $terms Term IDs.
	 */
	private function agent_terms_change( int $agent, int $post, array $terms ): int {
		wp_set_current_user( $agent );
		$this->execute_ability(
			self::TERMS,
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => $terms,
				'mode'     => 'replace',
			)
		);

		return (int) $this->latest_row( $agent )['id'];
	}

	/**
	 * The post's tag IDs, read straight from the table, ascending.
	 *
	 * @param int $post Post ID.
	 * @return int[]
	 */
	private function tag_ids( int $post ): array {
		$ids = array_map( 'intval', (array) wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) ) );
		sort( $ids, SORT_NUMERIC );

		return $ids;
	}

	/**
	 * Submits the administrator's undo form for an entry, through UndoHandler::process(), and returns the outcome code the redirect
	 * carries, or 'died' when the refusal ends in wp_die().
	 *
	 * @param int $entry Entry ID.
	 */
	private function admin_undo( int $entry ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'action'   => UndoHandler::ACTION,
			'entry'    => (string) $entry,
			'_wpnonce' => wp_create_nonce( UndoHandler::NONCE_PREFIX . $entry ),
		);
		$_REQUEST                  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture: the request the handler reads.

		$logger  = new DbLogger();
		$handler = new UndoHandler( new Pipeline( $logger ), $logger );
		try {
			$url = $handler->process();
		} catch ( \WPDieException ) {
			return 'died';
		}

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return (string) ( $query['undo'] ?? '' );
	}

	/**
	 * Count reads that are not one whole number: two rows, no row, a text total, a negative total, and a failing statement.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function counts_that_are_not_one_whole_number(): array {
		return array(
			'two rows'          => array( 'SELECT 0 AS total FROM DUAL UNION ALL SELECT 0 AS total FROM DUAL' ),
			'no row'            => array( 'SELECT 0 AS total FROM DUAL WHERE 1 = 0' ),
			'text total'        => array( "SELECT 'a' AS total FROM DUAL" ),
			'negative total'    => array( 'SELECT -1 AS total FROM DUAL' ),
			'failing statement' => array( 'SELECT * FROM a_table_that_does_not_exist' ),
		);
	}

	/**
	 * A count that cannot be read is PHP_INT_MAX, so a limit refuses. The earlier read left a total of 0 in last_result.
	 */
	public function test_count_recent_is_php_int_max_when_the_count_is_blanked_after_a_zero_count(): void {
		$agent = $this->make_agent();
		$this->leave_rows_of( 'SELECT 0 AS total' );
		$this->rewrite_marked_reads( self::COUNT, 1, null, '' );

		$this->assertSame( PHP_INT_MAX, ( new DbLogger() )->count_recent( $agent, array( self::WRITE ), 60 ) );
	}

	/**
	 * The earlier read left a small total of 3 in last_result; the blanked count must not be that number.
	 */
	public function test_count_recent_is_php_int_max_when_the_count_is_blanked_after_a_small_count(): void {
		$agent = $this->make_agent();
		$this->leave_rows_of( 'SELECT 3 AS total' );
		$this->rewrite_marked_reads( self::COUNT, 1, null, '' );

		$this->assertSame( PHP_INT_MAX, ( new DbLogger() )->count_recent( $agent, array( self::WRITE ), 60 ) );
	}

	/**
	 * The count of a clean read is the number of rows it counts, so the blanked cases above are the only ones that refuse.
	 */
	public function test_count_recent_counts_the_rows_when_the_read_is_clean(): void {
		$agent = $this->make_agent();
		$this->row_for( $agent );
		$this->row_for( $agent );
		$this->leave_rows_of( 'SELECT 3 AS total' );

		$this->assertSame( 2, ( new DbLogger() )->count_recent( $agent, array( self::WRITE ), 60 ) );
	}

	/**
	 * A count read that is not one whole number is PHP_INT_MAX, whatever the statement returns.
	 *
	 * @dataProvider counts_that_are_not_one_whole_number
	 * @param string $statement What the count read is replaced with.
	 */
	public function test_count_recent_is_php_int_max_when_the_count_is_not_one_whole_number( string $statement ): void {
		$agent = $this->make_agent();
		$this->row_for( $agent );
		$this->leave_rows_of( 'SELECT 3 AS total' );
		$this->rewrite_marked_reads( self::COUNT, 1, null, $statement );

		$this->assertSame( PHP_INT_MAX, ( new DbLogger() )->count_recent( $agent, array( self::WRITE ), 60 ) );
	}

	/**
	 * Through the real guardrails, an agent's write is refused by the rate limit and the daily write limit when the count cannot
	 * be read, and the post is unchanged. A clean count before the blank lets the same write through.
	 */
	public function test_an_agent_write_is_refused_by_the_rate_limit_when_the_count_cannot_be_read(): void {
		$this->act_as_agent();
		$post = $this->titled_draft( 'Before title' );

		// The control: with a clean count, the same kind of write goes through.
		$this->assertIsArray( $this->retitle( $post, 'Clean title' ), 'A clean count lets the write through.' );

		$this->rewrite_marked_reads( self::COUNT, 1, null, '' );
		$result = $this->retitle( $post, 'Blanked title' );

		$this->assertSame( 'steadhand_guardrail_blocked', $this->refusal_code( $result ) );
		$this->assertSame(
			'This agent has made too many changes in the last minute. Wait a minute, then try again.',
			$result->get_error_message(),
			'The rate limit rule is the one that refused.'
		);
		$this->assertSame( 'Clean title', get_post( $post )->post_title, 'A refused write changes nothing.' );
	}

	/**
	 * The daily write limit alone, run through the pipeline, refuses the write when its count cannot be read.
	 */
	public function test_an_agent_write_is_refused_by_the_daily_write_limit_when_the_count_cannot_be_read(): void {
		$agent = $this->make_agent();
		wp_set_current_user( $agent );
		$probe  = new WriteProbeAbility();
		$engine = new Engine( array( new DailyWriteLimit( new DbLogger(), static fn(): array => array( self::WRITE ) ) ), array() );
		$this->rewrite_marked_reads( self::COUNT, 1, null, '' );

		$result = ( new Pipeline( new DbLogger(), $engine ) )->run( $probe, array( 'title' => 'x' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_guardrail_blocked', $result->get_error_code() );
		$this->assertSame(
			sprintf( 'This agent has reached its limit of %d changes in 24 hours, so nothing was changed. Try again later.', DailyWriteLimit::DEFAULT_LIMIT ),
			$result->get_error_message(),
			'The daily write limit rule is the one that refused.'
		);
		$this->assertFalse( $probe->executed, 'A write whose count cannot be read does not run.' );
	}

	/**
	 * With the refusal count blanked, a refusal is still stored: the row count grows by one, log() returns true, and no marker row is
	 * written. An unreadable count never makes a refusal disappear from the audit log.
	 */
	public function test_a_refusal_is_stored_and_no_marker_is_written_when_the_refusal_count_is_blanked(): void {
		$agent = $this->make_agent();
		for ( $i = 0; $i < DbLogger::REFUSALS_PER_MINUTE + 1; $i++ ) {
			$this->row_for( $agent, Entry::RESULT_BLOCKED, 'earlier refusal' );
		}
		$this->rewrite_marked_reads( self::REFUSED, 1, null, '' );
		$before = $this->count_rows( $agent );

		$stored = ( new DbLogger() )->log( new Entry( $agent, 'Test agent', self::WRITE, Entry::RESULT_BLOCKED, 'refused call' ) );

		$this->assertTrue( $stored );
		$this->assertSame( $before + 1, $this->count_rows( $agent ), 'The refusal is stored.' );
		$this->assertSame( 'refused call', $this->latest_row( $agent )['message'], 'The newest row is the refusal, not a marker.' );
	}

	/**
	 * The control for the test above: with a clean count past the limit, the same refusal is dropped, which is the throttle working.
	 */
	public function test_a_refusal_past_the_limit_is_dropped_when_the_count_is_clean(): void {
		$agent = $this->make_agent();
		for ( $i = 0; $i < DbLogger::REFUSALS_PER_MINUTE + 1; $i++ ) {
			$this->row_for( $agent, Entry::RESULT_BLOCKED, 'earlier refusal' );
		}
		$before = $this->count_rows( $agent );

		$this->assertTrue( ( new DbLogger() )->log( new Entry( $agent, 'Test agent', self::WRITE, Entry::RESULT_BLOCKED, 'refused call' ) ) );
		$this->assertSame( $before, $this->count_rows( $agent ), 'The clean count past the limit drops the refusal.' );
	}

	/**
	 * The page count is blanked: query() returns steadhand_log_unavailable, not an empty page.
	 */
	public function test_query_is_unavailable_when_the_page_count_is_blanked(): void {
		$agent = $this->make_agent();
		$this->row_for( $agent );
		$this->rewrite_marked_reads( self::PAGE_CNT, 1, null, '' );

		$result = ( new DbLogger() )->query( $agent, array(), 1, 10 );

		$this->assertWPError( $result );
		$this->assertSame( self::UNAVAIL, $result->get_error_code() );
	}

	/**
	 * The page read is blanked after a clean count, so last_result holds the count row. The stale rows are not returned.
	 */
	public function test_query_is_unavailable_when_the_page_is_blanked_with_stale_rows_in_last_result(): void {
		$agent = $this->make_agent();
		$this->row_for( $agent, Entry::RESULT_OK, 'present' );
		$this->rewrite_marked_reads( self::PAGE, 1, null, '' );

		$result = ( new DbLogger() )->query( $agent, array(), 1, 10 );

		$this->assertWPError( $result );
		$this->assertSame( self::UNAVAIL, $result->get_error_code() );
	}

	/**
	 * The page statement selects rows without the expected columns: the page is not used.
	 */
	public function test_query_is_unavailable_when_the_page_rows_lack_the_expected_columns(): void {
		$agent = $this->make_agent();
		$this->row_for( $agent );
		$table = Schema::table();
		$this->rewrite_marked_reads( self::PAGE, 1, null, "SELECT /* steadhand:log_page */ id FROM {$table} ORDER BY id DESC LIMIT 1" );

		$result = ( new DbLogger() )->query( $agent, array(), 1, 10 );

		$this->assertWPError( $result );
		$this->assertSame( self::UNAVAIL, $result->get_error_code() );
	}

	/**
	 * A clean read of an empty log is the empty result, and it is not unavailable.
	 */
	public function test_query_is_empty_when_the_count_is_read_cleanly_as_zero(): void {
		$agent = $this->make_agent();

		$this->assertSame(
			array(
				'items' => array(),
				'total' => 0,
			),
			( new DbLogger() )->query( $agent, array(), 1, 10 )
		);
	}

	/**
	 * The query_all() call refuses the same way when its count is blanked.
	 */
	public function test_query_all_is_unavailable_when_the_page_count_is_blanked(): void {
		$agent = $this->make_agent();
		$this->row_for( $agent );
		$this->rewrite_marked_reads( self::PAGE_CNT, 1, null, '' );

		$result = ( new DbLogger() )->query_all( array(), 1, 10 );

		$this->assertWPError( $result );
		$this->assertSame( self::UNAVAIL, $result->get_error_code() );
	}

	/**
	 * The query_all() call refuses when its page read is blanked after a clean count.
	 */
	public function test_query_all_is_unavailable_when_the_page_is_blanked(): void {
		$agent = $this->make_agent();
		$this->row_for( $agent );
		$this->rewrite_marked_reads( self::PAGE, 1, null, '' );

		$result = ( new DbLogger() )->query_all( array(), 1, 10 );

		$this->assertWPError( $result );
		$this->assertSame( self::UNAVAIL, $result->get_error_code() );
	}

	/**
	 * The query_all() call refuses when its page rows lack user_id and agent_label, which it selects.
	 */
	public function test_query_all_is_unavailable_when_the_page_rows_lack_user_and_label(): void {
		$agent = $this->make_agent();
		$this->row_for( $agent );
		$table = Schema::table();
		$this->rewrite_marked_reads( self::PAGE, 1, null, "SELECT /* steadhand:log_page */ id, created_at, ability, object_type, object_id, result, message, guardrail_notes, undoable, undone_by, '' AS input FROM {$table} ORDER BY id DESC LIMIT 1" );

		$result = ( new DbLogger() )->query_all( array(), 1, 10 );

		$this->assertWPError( $result );
		$this->assertSame( self::UNAVAIL, $result->get_error_code() );
	}

	/**
	 * The steadhand/get-change-log ability returns steadhand_log_unavailable to the agent when the page read is blanked.
	 */
	public function test_get_change_log_returns_steadhand_log_unavailable_when_the_page_is_blanked(): void {
		$agent = $this->make_agent();
		wp_set_current_user( $agent );
		$this->row_for( $agent );
		$this->rewrite_marked_reads( self::PAGE, 1, null, '' );

		$result = $this->execute_ability( self::GET, array() );

		$this->assertWPError( $result );
		$this->assertSame( self::UNAVAIL, $this->refusal_code( $result ) );
	}

	/**
	 * The find() call returns null when its read is blanked right after a successful read of another row. The stale row is not returned.
	 */
	public function test_find_is_null_when_the_read_is_blanked_after_another_row_was_read(): void {
		$agent = $this->make_agent();
		$first = $this->row_for( $agent, Entry::RESULT_OK, 'first' );
		$other = $this->row_for( $agent, Entry::RESULT_OK, 'other' );
		$this->rewrite_marked_reads( self::ROW, 2, 2, '' );
		$logger = new DbLogger();

		$this->assertSame( $first, $logger->find( $first, $agent )['id'], 'The first read is clean.' );
		$this->assertNull( $logger->find( $other, $agent ), 'The blanked read must not return the first row.' );
	}

	/**
	 * The find_any() call returns null in the same case.
	 */
	public function test_find_any_is_null_when_the_read_is_blanked_after_another_row_was_read(): void {
		$agent = $this->make_agent();
		$first = $this->row_for( $agent, Entry::RESULT_OK, 'first' );
		$other = $this->row_for( $agent, Entry::RESULT_OK, 'other' );
		$this->rewrite_marked_reads( self::ROW, 2, 2, '' );
		$logger = new DbLogger();

		$this->assertSame( $first, $logger->find_any( $first )['id'], 'The first read is clean.' );
		$this->assertNull( $logger->find_any( $other ), 'The blanked read must not return the first row.' );
	}

	/**
	 * The find() call returns null when the statement selects a different row's ID, even though the read ran cleanly.
	 */
	public function test_find_is_null_when_the_statement_selects_another_rows_id(): void {
		$agent = $this->make_agent();
		$first = $this->row_for( $agent, Entry::RESULT_OK, 'first' );
		$other = $this->row_for( $agent, Entry::RESULT_OK, 'other' );
		$table = Schema::table();
		$this->rewrite_marked_reads( self::ROW, 1, 1, "SELECT /* steadhand:log_row */ * FROM {$table} WHERE id = {$first} AND user_id = {$agent}" );

		$this->assertNull( ( new DbLogger() )->find( $other, $agent ) );
	}

	/**
	 * The find_any() call returns null when the statement selects a different row's ID.
	 */
	public function test_find_any_is_null_when_the_statement_selects_another_rows_id(): void {
		$agent = $this->make_agent();
		$first = $this->row_for( $agent, Entry::RESULT_OK, 'first' );
		$other = $this->row_for( $agent, Entry::RESULT_OK, 'other' );
		$table = Schema::table();
		$this->rewrite_marked_reads( self::ROW, 1, 1, "SELECT /* steadhand:log_row */ * FROM {$table} WHERE id = {$first}" );

		$this->assertNull( ( new DbLogger() )->find_any( $other ) );
	}

	/**
	 * The find() call with a clean read returns the row asked for, so the checks above are the only reason for a null.
	 */
	public function test_find_returns_the_row_asked_for_when_the_read_is_clean(): void {
		$agent = $this->make_agent();
		$first = $this->row_for( $agent, Entry::RESULT_OK, 'first' );
		$other = $this->row_for( $agent, Entry::RESULT_OK, 'other' );
		$this->leave_rows_of( 'SELECT 3 AS total' );

		$this->assertSame( $other, ( new DbLogger() )->find( $other, $agent )['id'] );
		$this->assertSame( 'first', ( new DbLogger() )->find( $first, $agent )['message'] );
	}

	/**
	 * The complete() call returns false when its read-back is blanked. The row was updated, but the outcome cannot be confirmed.
	 */
	public function test_complete_is_false_when_its_read_back_is_blanked(): void {
		$agent  = $this->make_agent();
		$logger = new DbLogger();
		$id     = $logger->begin( new Entry( $agent, 'Test agent', self::WRITE, Entry::RESULT_OK, '' ) );
		$this->assertGreaterThan( 0, $id );
		$this->rewrite_marked_reads( self::ROW, 1, 1, '' );

		$this->assertFalse( $logger->complete( $id, new Entry( $agent, 'Test agent', self::WRITE, Entry::RESULT_OK, 'done' ) ) );
	}

	/**
	 * The users() call returns an empty list when its read is blanked.
	 */
	public function test_users_is_empty_when_the_read_is_blanked(): void {
		$agent = $this->make_agent();
		$this->row_for( $agent );
		$this->rewrite_marked_reads( self::USERS, 1, null, '' );

		$this->assertSame( array(), ( new DbLogger() )->users() );
	}

	/**
	 * The users() call skips every value that is not a positive whole number.
	 */
	public function test_users_skips_values_that_are_not_positive_whole_numbers(): void {
		$this->rewrite_marked_reads(
			self::USERS,
			1,
			null,
			"SELECT /* steadhand:log_users */ '0' AS user_id FROM DUAL UNION ALL SELECT 'x' AS user_id FROM DUAL UNION ALL SELECT '7' AS user_id FROM DUAL"
		);

		$this->assertSame( array( 7 ), ( new DbLogger() )->users() );
	}

	/**
	 * SnapshotStore::find() returns null when its read is blanked right after a successful find of another snapshot.
	 */
	public function test_snapshot_find_is_null_when_the_read_is_blanked_after_another_snapshot_was_read(): void {
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		$first = $this->save_snapshot( $post, 3 );
		$other = $this->save_snapshot( $post, 7 );
		$this->rewrite_marked_reads( self::SNAPSHOT, 2, 2, '' );

		$this->assertSame( $first, SnapshotStore::find( $first )['id'], 'The first read is clean.' );
		$this->assertNull( SnapshotStore::find( $other ), 'The blanked read must not return the first snapshot.' );
	}

	/**
	 * SnapshotStore::find() returns null when the statement selects a different snapshot's ID.
	 */
	public function test_snapshot_find_is_null_when_the_statement_selects_another_snapshots_id(): void {
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		$first = $this->save_snapshot( $post, 3 );
		$other = $this->save_snapshot( $post, 7 );
		$table = Schema::snapshots_table();
		$this->rewrite_marked_reads( self::SNAPSHOT, 1, 1, "SELECT /* steadhand:snapshot_row */ * FROM {$table} WHERE id = {$first}" );

		$this->assertNull( SnapshotStore::find( $other ) );
		$this->assertNull( SnapshotStore::find( self::MISSING_ID ) );
	}

	/**
	 * The agent's undo of a post text change is refused, with nothing changed and the entry unmarked, when the log-row read is blanked.
	 */
	public function test_agent_undo_is_refused_and_changes_nothing_when_the_log_row_read_is_blanked(): void {
		$agent = $this->act_as_agent();
		$post  = $this->titled_draft( 'Before title' );
		$this->retitle( $post, 'Agent title' );
		$entry = (int) $this->latest_row( $agent )['id'];
		$this->rewrite_marked_reads( self::ROW, 1, null, '' );

		$result = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );

		$this->assertWPError( $result );
		$this->assertSame( 'Agent title', get_post( $post )->post_title, 'A refused undo changes nothing.' );
		$this->assertSame( 0, (int) $this->stored( $entry )['undone_by'], 'A refused undo does not mark the entry.' );
	}

	/**
	 * The agent's undo of a term change is refused, with the terms unchanged and the entry unmarked, when the snapshot read is blanked.
	 */
	public function test_agent_undo_is_refused_and_changes_nothing_when_the_snapshot_read_is_blanked(): void {
		$agent = $this->act_as_agent();
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		$tag   = $this->agent_tag();
		$entry = $this->agent_terms_change( $agent, $post, array( $tag ) );
		$this->rewrite_marked_reads( self::SNAPSHOT, 1, null, '' );

		$result = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );

		$this->assertWPError( $result );
		$this->assertSame( array( $tag ), $this->tag_ids( $post ), 'A refused undo changes no terms.' );
		$this->assertSame( 0, (int) $this->stored( $entry )['undone_by'], 'A refused undo does not mark the entry.' );
	}

	/**
	 * The administrator's undo of a post text change is refused, with nothing changed, when the log-row read is blanked.
	 */
	public function test_admin_undo_is_refused_and_changes_nothing_when_the_log_row_read_is_blanked(): void {
		$agent = $this->act_as_agent();
		$post  = $this->titled_draft( 'Before title' );
		$this->retitle( $post, 'Agent title' );
		$entry = (int) $this->latest_row( $agent )['id'];
		$this->rewrite_marked_reads( self::ROW, 1, null, '' );
		wp_set_current_user( $this->admin_id() );

		$code = $this->admin_undo( $entry );

		$this->assertSame( 'forbidden', $code, 'The administrator undo must be refused.' );
		$this->assertSame( 'Agent title', get_post( $post )->post_title, 'A refused undo changes nothing.' );
		$this->assertSame( 0, (int) $this->stored( $entry )['undone_by'], 'A refused undo does not mark the entry.' );
	}

	/**
	 * The administrator's undo of a term change is refused, with the terms unchanged, when the snapshot read is blanked.
	 */
	public function test_admin_undo_is_refused_and_changes_nothing_when_the_snapshot_read_is_blanked(): void {
		$agent = $this->act_as_agent();
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		$tag   = $this->agent_tag();
		$entry = $this->agent_terms_change( $agent, $post, array( $tag ) );
		$this->rewrite_marked_reads( self::SNAPSHOT, 1, null, '' );
		wp_set_current_user( $this->admin_id() );

		$code = $this->admin_undo( $entry );

		$this->assertSame( 'not_undoable', $code, 'The administrator undo must be refused.' );
		$this->assertSame( array( $tag ), $this->tag_ids( $post ), 'A refused undo changes no terms.' );
		$this->assertSame( 0, (int) $this->stored( $entry )['undone_by'], 'A refused undo does not mark the entry.' );
	}

	public function test_a_checked_read_leaves_no_rows_behind_for_a_later_read(): void {
		global $wpdb;

		$this->assertSame( array( array( 'total' => '3' ) ), \Steadhand\Log\CheckedRead::rows( 'SELECT 3 AS total' ) );
		$this->assertSame( array(), $wpdb->last_result, 'A clean checked read clears last_result.' );

		// A blanked read after another query: the other query's rows are not returned, and are not left behind either.
		$this->rewrite_marked_reads( 'steadhand:test_blank', 1, null, '' );
		$wpdb->get_results( 'SELECT 7 AS total' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leaves rows in last_result for the blanked read to find.
		$this->assertNotSame( array(), $wpdb->last_result );
		$this->assertNull( \Steadhand\Log\CheckedRead::rows( 'SELECT /* steadhand:test_blank */ 1 AS total' ) );
		$this->assertSame( array(), $wpdb->last_result, 'A failed checked read clears last_result.' );
	}
}
