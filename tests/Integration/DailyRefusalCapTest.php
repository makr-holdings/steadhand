<?php
/**
 * The daily cap on stored refusals: past DbLogger::REFUSALS_PER_DAY in a rolling day, a refused call is counted in one daily marker
 * row per user instead of being stored.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\GetSiteInfo;
use Steadhand\Abilities\UndoRules;
use Steadhand\Capabilities;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\Pipeline;

/**
 * Covers the daily cap. A small cap is injected through the constructor, so the tests do not write 1,000 rows. The daily marker row's
 * text is repeated here on purpose: a test that reads the constant back would not notice a change to the text.
 */
final class DailyRefusalCapTest extends PostWriteTestCase {

	/** The daily marker's message, as stored. */
	private const DAILY = 'This user reached the daily limit of logged refused calls. Further refused calls are counted here and not logged.';

	/** The per-minute marker's message, as stored. */
	private const MINUTE = 'Further refused calls from this user are not being logged for up to a minute.';

	/** The cap used by most tests. */
	private const CAP = 5;

	/**
	 * A logger with the given daily cap.
	 *
	 * @param int $cap Refused calls stored per user per rolling day.
	 */
	private function capped( int $cap = self::CAP ): DbLogger {
		return new DbLogger( DbLogger::PRUNE_BATCH, DbLogger::PRUNE_MAX_BATCHES, $cap );
	}

	/**
	 * Logs refused calls for one user with the given logger.
	 *
	 * @param DbLogger             $logger Logger.
	 * @param int                  $user   User ID.
	 * @param int                  $times  How many refusals.
	 * @param array<string, mixed> $input  Input of each refusal.
	 */
	private function refuse_with( DbLogger $logger, int $user, int $times, array $input = array() ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, "refusal $i", $input ) ) );
		}
	}

	/**
	 * Every daily marker row of one user, oldest first.
	 *
	 * @param int $user_id User ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function daily_markers( int $user_id ): array {
		global $wpdb;

		$table = Schema::table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the change-log table directly.
			$wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND message = %s ORDER BY id ASC", $user_id, self::DAILY ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed.
			ARRAY_A
		);
	}

	/**
	 * How many rows of one user carry a given message.
	 *
	 * @param int    $user_id User ID.
	 * @param string $message Message.
	 */
	private function count_messages( int $user_id, string $message ): int {
		global $wpdb;

		$table = Schema::table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the change-log table directly.
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND message = %s", $user_id, $message ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed.
		);
	}

	/**
	 * Inserts a row straight into the table, with its age set.
	 *
	 * @param array<string, mixed> $fields    Column values.
	 * @param int                  $hours_ago How many hours before now the row was created.
	 */
	private function aged_row( array $fields, int $hours_ago ): int {
		return $this->insert_row(
			array_merge(
				array(
					'created_at'  => gmdate( 'Y-m-d H:i:s', time() - $hours_ago * HOUR_IN_SECONDS ),
					'agent_label' => 'Test agent',
				),
				$fields
			)
		);
	}

	public function test_at_the_cap_the_next_refusal_is_counted_and_not_stored(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP );
		$this->assertSame( self::CAP, $this->count_rows( $user ), 'Below the cap every refusal is stored.' );
		$this->assertSame( array(), $this->daily_markers( $user ) );

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'the sixth' ) ), 'The sixth refusal is handled.' );

		$this->assertSame( self::CAP + 1, $this->count_rows( $user ), 'Only the daily marker is added. The sixth refusal has no row of its own.' );
		$markers = $this->daily_markers( $user );
		$this->assertCount( 1, $markers, 'Exactly one daily marker row exists.' );
		$this->assertSame( '{"dropped":1}', $markers[0]['input'], 'The first call past the cap is counted: the marker holds 1.' );
		$this->assertSame( Entry::RESULT_BLOCKED, $markers[0]['result'] );
		$this->assertSame( 'steadhand/get-site-info', $markers[0]['ability'] );
		$this->assertSame( 'Test agent', $markers[0]['agent_label'] );
		$this->assertSame( 0, $this->count_messages( $user, 'the sixth' ), 'The sixth refusal\'s own message is not stored.' );
	}

	public function test_further_refusals_raise_the_marker_count_and_store_no_rows(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP + 1 );
		$before = $this->count_rows( $user );

		$this->refuse_with( $logger, $user, 4, array( 'title' => 'DISTINCT_INPUT_LATER' ) );

		$this->assertSame( $before, $this->count_rows( $user ), 'Four more refusals store no rows.' );
		$markers = $this->daily_markers( $user );
		$this->assertCount( 1, $markers, 'Still one marker row.' );
		$this->assertSame( '{"dropped":5}', $markers[0]['input'], 'The count rose by one for each call: the first and four more.' );
		$this->assertStringNotContainsString( 'DISTINCT_INPUT_LATER', $markers[0]['input'], 'The marker carries no input of a dropped call.' );
	}

	public function test_another_users_refusals_are_not_counted_against_this_user(): void {
		$first  = self::factory()->user->create();
		$second = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $first, self::CAP + 1 );

		$this->assertTrue( $logger->log( $this->entry( $second, Entry::RESULT_BLOCKED, 'second user' ) ) );

		$this->assertSame( 1, $this->count_rows( $second ), 'The other user\'s refusal is stored.' );
		$this->assertSame( array(), $this->daily_markers( $second ), 'The other user has no marker.' );
	}

	public function test_refusals_older_than_a_day_do_not_count_towards_the_cap(): void {
		$user = self::factory()->user->create();
		for ( $i = 0; $i < self::CAP; $i++ ) {
			$this->aged_row(
				array(
					'user_id' => $user,
					'result'  => Entry::RESULT_BLOCKED,
					'message' => 'old refusal',
				),
				25
			);
		}
		$logger = $this->capped();

		$this->refuse_with( $logger, $user, self::CAP );
		$this->assertSame( self::CAP * 2, $this->count_rows( $user ), 'Five refusals from yesterday do not count: all five new ones are stored.' );
		$this->assertSame( array(), $this->daily_markers( $user ) );

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );
		$this->assertSame( self::CAP * 2 + 1, $this->count_rows( $user ) );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $user )[0]['input'] );
	}

	public function test_a_daily_marker_older_than_a_day_is_not_reused(): void {
		$user = self::factory()->user->create();

		// A marker a day old: not in the window, so it is not reused.
		$this->aged_row(
			array(
				'user_id' => $user,
				'result'  => Entry::RESULT_BLOCKED,
				'message' => self::DAILY,
				'input'   => '{"dropped":7}',
			),
			25
		);
		$logger = $this->capped();

		$this->refuse_with( $logger, $user, self::CAP );
		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$markers = $this->daily_markers( $user );
		$this->assertCount( 2, $markers, 'A new marker is made; the old one is kept.' );
		$this->assertSame( '{"dropped":7}', $markers[0]['input'], 'The old marker is not counted into.' );
		$this->assertSame( '{"dropped":1}', $markers[1]['input'], 'The new marker starts at 1.' );
	}

	public function test_ok_and_error_rows_are_stored_over_the_cap_and_do_not_count_towards_it(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		for ( $i = 0; $i < self::CAP; $i++ ) {
			$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_OK, "ok $i" ) ) );
			$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_ERROR, "error $i" ) ) );
		}
		$this->assertSame( self::CAP * 2, $this->count_rows( $user ) );

		$this->refuse_with( $logger, $user, self::CAP );
		$this->assertSame( self::CAP * 3, $this->count_rows( $user ), 'Five refusals are stored: the ok and error rows do not count.' );

		$this->refuse_with( $logger, $user, 1 );
		$before = $this->count_rows( $user );
		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_OK, 'ok over the cap' ) ) );
		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_ERROR, 'error over the cap' ) ) );

		$this->assertSame( $before + 2, $this->count_rows( $user ), 'An ok row and an error row are stored while the user is over the cap.' );
		$this->assertSame( Entry::RESULT_ERROR, $this->latest_row( $user )['result'] );
		$this->assertCount( 1, $this->daily_markers( $user ), 'The ok and error rows do not change the marker.' );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $user )[0]['input'] );
	}

	/**
	 * A refused call whose stored input has the shape of the marker's count, or of a summary, is an ordinary refusal. The increment must
	 * not reach it.
	 */
	public function test_a_refusal_whose_input_looks_like_the_marker_is_not_the_marker(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$spoofs = array(
			array( 'dropped' => 5 ),
			array(
				'dropped' => 5,
				'extra'   => 1,
			),
			array( 'dropped' => '5' ),
		);

		$ids = array();
		foreach ( $spoofs as $input ) {
			$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'refused', $input ) ) );
			$ids[] = (int) $this->latest_row( $user )['id'];
		}
		// A refused call with a large input is stored as a summary, which has its own shape.
		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'refused', array( 'body' => str_repeat( 'e', 3000 ) ) ) ) );
		$ids[] = (int) $this->latest_row( $user )['id'];
		$this->refuse_with( $logger, $user, self::CAP - count( $ids ) );
		$this->assertSame( self::CAP, $this->count_rows( $user ), 'Every spoof row is stored, and the cap is reached.' );

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		foreach ( $ids as $i => $id ) {
			$row = $this->stored( $id );
			$this->assertSame( 'refused', $row['message'], "Spoof row $i keeps its own message." );
			$this->assertSame( Entry::RESULT_BLOCKED, $row['result'] );
		}
		$this->assertSame( '{"dropped":5}', $this->stored( $ids[0] )['input'], 'The row with {"dropped":5} is not incremented.' );
		$this->assertSame( '{"dropped":5,"extra":1}', $this->stored( $ids[1] )['input'] );
		$this->assertSame( '{"dropped":"5"}', $this->stored( $ids[2] )['input'] );
		$markers = $this->daily_markers( $user );
		$this->assertCount( 1, $markers, 'The dropped call starts a marker of its own.' );
		$this->assertSame( '{"dropped":1}', $markers[0]['input'] );
	}

	/**
	 * With the count unreadable, the refusal is stored as usual. The control is the same call with a clean count, in the test above.
	 */
	public function test_an_unreadable_refusal_count_stores_the_refusal_as_usual(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP );
		$this->rewrite_marked_reads( 'steadhand:log_refusals', 1, null, '' );
		$before = $this->count_rows( $user );

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'refused call' ) ) );

		$this->assertSame( $before + 1, $this->count_rows( $user ), 'The refusal is stored.' );
		$this->assertSame( 'refused call', $this->latest_row( $user )['message'], 'The newest row is the refusal, not a marker.' );
		$this->assertSame( array(), $this->daily_markers( $user ) );
	}

	/**
	 * Without the daily cap reached, the per-minute throttle works as it did before this change: 60 rows, one minute marker, and no daily
	 * marker.
	 */
	public function test_the_per_minute_throttle_still_applies_below_the_daily_cap(): void {
		$user   = self::factory()->user->create();
		$logger = new DbLogger();
		for ( $i = 0; $i < DbLogger::REFUSALS_PER_MINUTE + 1; $i++ ) {
			$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, "refusal $i" ) ) );
		}

		$this->assertSame( DbLogger::REFUSALS_PER_MINUTE + 1, $this->count_rows( $user ), '60 refusals and one minute marker.' );
		$this->assertSame( 1, $this->count_messages( $user, self::MINUTE ) );
		$this->assertSame( array(), $this->daily_markers( $user ), 'No daily marker below the daily cap.' );
	}

	/**
	 * Through the pipeline: a refused call that the agent keeps making stops adding rows at the cap, and the marker counts them.
	 */
	public function test_repeated_refused_calls_through_the_pipeline_stop_adding_rows_at_the_cap(): void {
		$agent = $this->make_agent( array( Capabilities::READ => false ) );
		wp_set_current_user( $agent );
		$pipeline = new Pipeline( $this->capped( 3 ) );

		for ( $i = 0; $i < 6; $i++ ) {
			$result = $pipeline->run( new GetSiteInfo(), array() );
			$this->assertWPError( $result );
		}

		$this->assertSame( 4, $this->count_rows( $agent ), 'Three refusals and one daily marker.' );
		$markers = $this->daily_markers( $agent );
		$this->assertCount( 1, $markers );
		$this->assertSame( '{"dropped":3}', $markers[0]['input'], 'Refusals four to six are counted.' );
	}

	/**
	 * The daily marker is not undoable, and it is not counted by the write limits, which count the write abilities' ok, fixed and error rows.
	 */
	public function test_the_daily_marker_cannot_be_undone_and_is_not_counted_by_the_write_limits(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		// A write ability, so that the write limits would count the row if it counted refusals.
		$write = new Entry( $user, 'Test agent', 'steadhand/update-post', Entry::RESULT_BLOCKED, 'refused' );
		for ( $i = 0; $i < self::CAP; $i++ ) {
			$this->assertTrue( $logger->log( $write ) );
		}
		$this->assertTrue( $logger->log( $write ), 'The sixth refusal is counted in the marker.' );

		$marker = $this->daily_markers( $user );
		$this->assertCount( 1, $marker );
		$id  = (int) $marker[0]['id'];
		$row = $logger->find( $id, $user );
		$this->assertIsArray( $row );
		$this->assertFalse( UndoRules::structurally_eligible( $row ), 'The marker is not an undoable change.' );
		$this->assertFalse( $logger->mark_undone( $id, $user, 99999 ), 'The marker cannot be marked as undone.' );

		$this->assertSame( 0, $logger->count_recent( $user, array( 'steadhand/update-post' ), HOUR_IN_SECONDS ), 'The write limits do not count the marker.' );
	}

	/**
	 * A count that cannot be updated makes log() return false, and nothing throws. The dropped call is not stored either.
	 */
	public function test_a_failed_marker_update_returns_false_and_throws_nothing(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP );
		$this->refuse_with( $logger, $user, 2 );
		$this->assertSame( '{"dropped":2}', $this->daily_markers( $user )[0]['input'] );
		$before = $this->count_rows( $user );

		$this->rewrite_marked_reads( 'steadhand:log_dropped', 1, null, '' );

		$this->assertFalse( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'blanked update' ) ) );
		$this->assertSame( $before, $this->count_rows( $user ), 'Nothing is stored.' );
		$this->assertSame( '{"dropped":2}', $this->daily_markers( $user )[0]['input'], 'The count is unchanged.' );
	}

	/**
	 * With no marker in the window and the insert failing, log() returns false, nothing throws, and no marker is written.
	 */
	public function test_a_failed_marker_insert_returns_false_and_throws_nothing(): void {
		global $wpdb;

		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP );
		$before = $this->count_rows( $user );

		$table = Schema::table();
		$this->rewrite_marked_reads( 'INSERT INTO `' . $table . '`', 1, null, '' );

		$this->assertFalse( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'no marker can be written' ) ) );
		$this->assertSame( $before, $this->count_rows( $user ) );
		$this->assertSame(
			0,
			(int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the change-log table directly.
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND message = %s", $user, self::DAILY ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed.
			)
		);
	}

	/**
	 * The daily window is a day. Refusals from two to twenty-three hours ago are inside it, so they count and the next call is dropped.
	 */
	public function test_refusals_from_hours_ago_count_towards_the_daily_cap(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		for ( $i = 0; $i < self::CAP; $i++ ) {
			$this->aged_row(
				array(
					'user_id' => $user,
					'result'  => Entry::RESULT_BLOCKED,
					'message' => 'earlier refusal',
				),
				2 + $i
			);
		}
		$before = $this->count_rows( $user );

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'next' ) ) );

		$this->assertSame( $before + 1, $this->count_rows( $user ), 'Only the marker is added: the refusal is counted, not stored.' );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $user )[0]['input'] );
	}

	/**
	 * Each user has its own marker. A dropped call of one user raises only that user's marker.
	 */
	public function test_a_dropped_call_raises_only_its_own_users_marker(): void {
		$first  = self::factory()->user->create();
		$second = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $first, self::CAP + 1 );
		$this->refuse_with( $logger, $second, self::CAP + 1 );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $first )[0]['input'] );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $second )[0]['input'] );

		$this->refuse_with( $logger, $first, 2 );

		$this->assertSame( '{"dropped":3}', $this->daily_markers( $first )[0]['input'], 'The caller\'s marker rises.' );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $second )[0]['input'], 'The other user\'s marker does not.' );
		$this->assertCount( 1, $this->daily_markers( $first ) );
	}

	/**
	 * A row with the exact daily message and an input of another shape is not the marker, and is not changed.
	 */
	public function test_a_row_with_the_daily_message_and_another_input_is_not_changed(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$decoy  = $this->insert_row(
			array(
				'user_id' => $user,
				'result'  => Entry::RESULT_BLOCKED,
				'message' => self::DAILY,
				'input'   => '{"x":1}',
			)
		);
		$this->refuse_with( $logger, $user, self::CAP - 1 );

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$this->assertSame( '{"x":1}', $this->stored( $decoy )['input'], 'The row of another input shape is not changed.' );
		$markers = $this->daily_markers( $user );
		$this->assertCount( 2, $markers, 'A new marker is started instead.' );
		$this->assertSame( '{"dropped":1}', $markers[1]['input'] );
	}

	/**
	 * A row whose message is the daily sentence padded with trailing spaces (the form a 2,000-byte cut can leave) compares equal in SQL, under
	 * the column's collation. It is not the marker: PHP compares the message exactly, so the padded row is not changed.
	 */
	public function test_a_padded_decoy_message_is_not_taken_for_the_marker(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$decoy  = $this->insert_row(
			array(
				'user_id' => $user,
				'result'  => Entry::RESULT_BLOCKED,
				'message' => self::DAILY . str_repeat( ' ', 40 ),
				'input'   => '{"dropped":9}',
			)
		);
		$this->refuse_with( $logger, $user, self::CAP - 1 );

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$this->assertSame( '{"dropped":9}', $this->stored( $decoy )['input'], 'The padded decoy keeps its count.' );
		$this->assertSame( self::DAILY . str_repeat( ' ', 40 ), $this->stored( $decoy )['message'] );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $user )[ count( $this->daily_markers( $user ) ) - 1 ]['input'], 'A new marker starts at 1.' );
	}

	/**
	 * With two markers in the window, the newer one is the one that rises.
	 */
	public function test_the_newer_of_two_markers_is_the_one_that_rises(): void {
		$user = self::factory()->user->create();
		$this->insert_row(
			array(
				'user_id' => $user,
				'result'  => Entry::RESULT_BLOCKED,
				'message' => self::DAILY,
				'input'   => '{"dropped":1}',
			)
		);
		$newer = $this->insert_row(
			array(
				'user_id' => $user,
				'result'  => Entry::RESULT_BLOCKED,
				'message' => self::DAILY,
				'input'   => '{"dropped":4}',
			)
		);
		for ( $i = 0; $i < 3; $i++ ) {
			$this->insert_row(
				array(
					'user_id' => $user,
					'result'  => Entry::RESULT_BLOCKED,
					'message' => 'filler',
				)
			);
		}

		$this->assertTrue( $this->capped()->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$this->assertSame( '{"dropped":5}', $this->stored( $newer )['input'], 'The newer marker rises.' );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $user )[0]['input'], 'The older marker keeps its count.' );
	}

	/**
	 * The candidate limit is MARKER_CANDIDATES (5). With four newer padded decoys, the real marker is still among the candidates and rises.
	 */
	public function test_four_newer_decoys_do_not_hide_the_real_marker(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP + 1 );
		$marker = (int) $this->daily_markers( $user )[0]['id'];
		for ( $i = 0; $i < 4; $i++ ) {
			$this->insert_row(
				array(
					'user_id' => $user,
					'result'  => Entry::RESULT_BLOCKED,
					'message' => self::DAILY . str_repeat( ' ', 40 ),
					'input'   => '{"dropped":9}',
				)
			);
		}

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$this->assertSame( '{"dropped":2}', $this->stored( $marker )['input'], 'The real marker is the fifth candidate and rises.' );
		$this->assertCount( 1, array_filter( $this->daily_markers( $user ), static fn( array $r ): bool => '{"dropped":2}' === $r['input'] ) );
	}

	/**
	 * The candidate limit: with five newer padded decoys, the real marker is not among the candidates, so a new marker is started. The old
	 * one keeps its count. This is the documented limit.
	 */
	public function test_five_newer_decoys_are_the_candidate_limit(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP + 1 );
		$marker = (int) $this->daily_markers( $user )[0]['id'];
		for ( $i = 0; $i < 5; $i++ ) {
			$this->insert_row(
				array(
					'user_id' => $user,
					'result'  => Entry::RESULT_BLOCKED,
					'message' => self::DAILY . str_repeat( ' ', 40 ),
					'input'   => '{"dropped":9}',
				)
			);
		}

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$this->assertSame( '{"dropped":1}', $this->stored( $marker )['input'], 'The real marker is beyond the candidate limit and keeps its count.' );
		$this->assertSame( '{"dropped":1}', $this->daily_markers( $user )[ count( $this->daily_markers( $user ) ) - 1 ]['input'], 'A new marker is started.' );
	}

	/**
	 * When the confirmed row changes nothing (it went away between the two statements), a new marker is started with a count of 1.
	 */
	public function test_when_the_update_changes_no_row_a_new_marker_is_started(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP + 1 );
		$marker = (int) $this->daily_markers( $user )[0]['id'];

		$this->rewrite_marked_reads(
			'steadhand:log_dropped',
			1,
			null,
			static fn( string $query ): string => str_replace( ' AND input REGEXP', ' AND 1 = 0 AND input REGEXP', $query )
		);

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$markers = $this->daily_markers( $user );
		$this->assertCount( 2, $markers, 'A second marker is started.' );
		$this->assertSame( '{"dropped":1}', $this->stored( $marker )['input'], 'The confirmed row is unchanged.' );
		$this->assertSame( '{"dropped":1}', $markers[1]['input'] );
	}

	/**
	 * A dropped call past the cap, with a marker in the window, runs three statements, all tagged: the count of the window, the candidate
	 * read and the UPDATE.
	 */
	public function test_a_dropped_call_past_the_cap_runs_three_statements(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP + 1 );

		$seen = array();
		$hook = static function ( $query ) use ( &$seen ) {
			if ( str_contains( (string) $query, 'steadhand:' ) ) {
				$seen[] = (string) $query;
			}
			return $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$this->assertCount( 3, $seen, 'Three tagged statements: the count, the candidate read and the UPDATE.' );
	}

	/**
	 * Newest means the newest created_at, then the highest id. Here the marker with the lower id was written later, so it is the newer one.
	 */
	public function test_the_marker_newer_by_created_at_wins_even_with_the_lower_id(): void {
		$user = self::factory()->user->create();

		// Written first, so it has the lower id; the marker below is written after it.
		$later = $this->insert_row(
			array(
				'user_id' => $user,
				'result'  => Entry::RESULT_BLOCKED,
				'message' => self::DAILY,
				'input'   => '{"dropped":4}',
			)
		);
		for ( $i = 0; $i < 3; $i++ ) {
			$this->insert_row(
				array(
					'user_id' => $user,
					'result'  => Entry::RESULT_BLOCKED,
					'message' => 'filler',
				)
			);
		}
		$earlier_id = $this->aged_row(
			array(
				'user_id' => $user,
				'result'  => Entry::RESULT_BLOCKED,
				'message' => self::DAILY,
				'input'   => '{"dropped":1}',
			),
			1
		);
		$this->assertLessThan( $earlier_id, $later, 'The newer marker has the lower id.' );

		$this->assertTrue( $this->capped()->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$this->assertSame( '{"dropped":5}', $this->stored( $later )['input'], 'The marker newer by created_at rises.' );
		$this->assertSame( '{"dropped":1}', $this->stored( $earlier_id )['input'], 'The higher-id marker keeps its count.' );
	}

	/**
	 * Five newer rows with the padded daily message and an ordinary input (the kind a refusal can really store) do not hide the real marker:
	 * the input shape in SQL leaves them out of the candidates. No row is added.
	 */
	public function test_five_newer_padded_decoys_with_an_ordinary_input_do_not_hide_the_marker(): void {
		$user   = self::factory()->user->create();
		$logger = $this->capped();
		$this->refuse_with( $logger, $user, self::CAP + 1 );
		$marker = (int) $this->daily_markers( $user )[0]['id'];
		for ( $i = 0; $i < 5; $i++ ) {
			$this->insert_row(
				array(
					'user_id' => $user,
					'result'  => Entry::RESULT_BLOCKED,
					'message' => self::DAILY . str_repeat( ' ', 40 ),
					'input'   => '{"title":"x"}',
				)
			);
		}
		$before = $this->count_rows( $user );

		$this->assertTrue( $logger->log( $this->entry( $user, Entry::RESULT_BLOCKED, 'over' ) ) );

		$this->assertSame( $before, $this->count_rows( $user ), 'No row is added.' );
		$this->assertSame( '{"dropped":2}', $this->stored( $marker )['input'], 'The real marker rises.' );
	}
}
