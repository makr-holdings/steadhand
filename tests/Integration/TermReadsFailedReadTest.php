<?php
/**
 * The term reads Steadhand checks: a failed read of a post's stored terms, or of their count, refuses the call and changes nothing.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\SetPostTerms;
use Steadhand\Abilities\TermReader;
use Steadhand\Admin\UndoHandler;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\Pipeline;

/**
 * Covers TermReader's checked reads (SPEC §5 set-post-terms and get-post-terms, §7 undo). Each failure is made with a query filter
 * that blanks the statement Steadhand marks with a comment, so the read fails the way a failed database read does: query() returns
 * false and last_result keeps what it had. Every refusal test checks that the post's terms are the same afterwards.
 *
 * The marked reads of one set-post-terms call, in order: the snapshot's (1), the call's own (2), the writer's before the write (3)
 * and the writer's read-back (4). The count is read before each of them, with its own marker.
 */
final class TermReadsFailedReadTest extends PostWriteTestCase {

	private const TERMS   = 'steadhand/set-post-terms';
	private const UNDO    = 'steadhand/undo-change';
	private const GET     = 'steadhand/get-post-terms';
	private const IDS     = 'steadhand:assigned_terms';
	private const COUNT   = 'steadhand:assigned_count';
	private const GENERIC = 'steadhand_error';

	/**
	 * Removes the filters and actions this file adds, and the admin request state the admin undo sets.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'get_object_terms' );
		remove_all_filters( 'wp_get_object_terms' );
		remove_all_actions( 'set_object_terms' );
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tearDown();
	}

	/**
	 * A new tag, and its ID.
	 *
	 * @param string $name Tag name.
	 */
	private function tag( string $name ): int {
		return (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => $name,
			)
		);
	}

	/**
	 * A draft, made by the administrator, with the given tags. The agent is set as the current user by the caller.
	 *
	 * @param int[] $ids Tag IDs.
	 */
	private function draft_with( array $ids ): int {
		$post = $this->admin_post( array( 'post_status' => 'draft' ) );
		wp_set_object_terms( $post, $ids, 'post_tag', false );

		return $post;
	}

	/**
	 * The post's tag IDs, read straight from the table, ascending.
	 *
	 * @param int $post Post ID.
	 * @return int[]
	 */
	private function table_ids( int $post ): array {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the assignment the test compares.
			$wpdb->prepare(
				"SELECT tt.term_id FROM {$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table names.
				$post,
				'post_tag'
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * The change-log row with this ID, read from the table.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>
	 */
	private function log_row( int $id ): array {
		global $wpdb;

		$table = Schema::table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the change-log table directly.
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed.
			ARRAY_A
		);

		$this->assertIsArray( $row, "Log row $id must exist." );

		return $row;
	}

	/**
	 * Calls set-post-terms as the current user.
	 *
	 * @param int    $post  Post ID.
	 * @param int[]  $terms Tag IDs.
	 * @param string $mode  Mode.
	 */
	private function set_terms( int $post, array $terms, string $mode ): mixed {
		return $this->execute_ability(
			self::TERMS,
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => $terms,
				'mode'     => $mode,
			)
		);
	}

	/**
	 * A set-post-terms change made as the agent, and the change-log entry it wrote.
	 *
	 * @param int   $agent Agent user ID.
	 * @param int   $post  Post ID.
	 * @param int[] $terms Tag IDs.
	 */
	private function agent_change( int $agent, int $post, array $terms ): int {
		$this->assertIsArray( $this->set_terms( $post, $terms, 'replace' ), 'The change must go through.' );

		return (int) $this->latest_row( $agent )['id'];
	}

	/**
	 * Asserts a refusal with its code and status, and that the post still has the terms it had.
	 *
	 * @param mixed  $result Result.
	 * @param string $code   Expected code.
	 * @param int    $status Expected HTTP status.
	 * @param int    $post   Post ID.
	 * @param int[]  $before The terms the post had before the call.
	 */
	private function assert_refused_unchanged( mixed $result, string $code, int $status, int $post, array $before ): void {
		$this->assertSame( $code, $this->refusal_code( $result ) );
		$this->assertSame( $status, $result->get_error_data()['status'] );
		$this->assertSame( $before, $this->table_ids( $post ), 'A refused call must change nothing.' );
	}

	/**
	 * A query filter's replacement that runs an unrelated read first, so that last_result holds rows, and then blanks the statement.
	 * A reader that trusted last_result would return those rows.
	 */
	private function blank_leaving_rows(): callable {
		return static function (): string {
			global $wpdb;

			$wpdb->get_results( "SELECT ID FROM {$wpdb->posts} ORDER BY ID LIMIT 3" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: an unrelated read to leave rows in last_result.

			return '';
		};
	}

	/**
	 * The admin's undo of an entry, through UndoHandler, as the current user. Returns the redirect URL.
	 *
	 * @param int $entry Change-log entry ID.
	 */
	private function submit_undo( int $entry ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'action'   => UndoHandler::ACTION,
			'entry'    => (string) $entry,
			'_wpnonce' => wp_create_nonce( UndoHandler::NONCE_PREFIX . $entry ),
		);
		$_REQUEST                  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture: the request the handler reads.

		$logger = new DbLogger();

		return ( new UndoHandler( new Pipeline( $logger ), $logger ) )->process();
	}

	/**
	 * The undo code in a redirect URL.
	 *
	 * @param string $url Redirect URL.
	 */
	private function code_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return (string) ( $query['undo'] ?? '' );
	}

	/**
	 * Each mode, with a blanked read of the stored IDs for the whole call: refused, nothing written, and the log row is an error.
	 */
	public function test_a_blanked_read_of_the_stored_terms_refuses_every_mode_and_changes_nothing(): void {
		$agent = $this->act_as_agent();
		$cases = array(
			'add'     => 'mine',
			'remove'  => 'first',
			'replace' => 'mine',
		);

		foreach ( $cases as $mode => $sent ) {
			$first = $this->tag( "First $mode" );
			$mine  = $this->tag( "Mine $mode" );
			$post  = $this->draft_with( array( $first ) );

			$this->rewrite_marked_reads( self::IDS, 1, null, '' );
			$result = $this->set_terms( $post, array( 'first' === $sent ? $first : $mine ), $mode );
			remove_all_filters( 'query' );

			$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
			$row = $this->latest_row( $agent );
			$this->assertSame( Entry::RESULT_ERROR, $row['result'], "$mode: the refusal is logged as an error." );
			$this->assertSame( 0, (int) $row['undoable'], "$mode: the refused call is not undoable." );
		}
	}

	/**
	 * A blanked read that leaves stale rows behind is not trusted, for the call's own read alone and for every read.
	 */
	public function test_a_blanked_read_that_leaves_stale_rows_is_not_trusted(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Stale first' );
		$mine  = $this->tag( 'Stale mine' );

		$post = $this->draft_with( array( $first ) );
		$this->rewrite_marked_reads( self::IDS, 2, null, $this->blank_leaving_rows() );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );
		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );

		$post = $this->draft_with( array( $first ) );
		$this->rewrite_marked_reads( self::IDS, 1, null, $this->blank_leaving_rows() );
		$result = $this->set_terms( $post, array( $mine ), 'replace' );
		remove_all_filters( 'query' );
		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
	}

	/**
	 * Rows of another shape are a failed read: a row without a term_id column, and a term_id that is not a digit string, or is 0.
	 */
	public function test_rows_of_another_shape_are_a_failed_read(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Shape first' );
		$mine  = $this->tag( 'Shape mine' );

		foreach ( array( "SELECT 'x' AS other_column", "SELECT 'abc' AS term_id", "SELECT '0' AS term_id" ) as $statement ) {
			$post = $this->draft_with( array( $first ) );
			$this->rewrite_marked_reads( self::IDS, 1, null, $statement );
			$result = $this->set_terms( $post, array( $mine ), 'add' );
			remove_all_filters( 'query' );

			$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
		}
	}

	/**
	 * The reads are checked in TermReader itself: with the connection not ready, both the count and the IDs are errors. The
	 * ability is not run here, because the change log could not be written with the connection down.
	 */
	public function test_term_reads_are_errors_when_the_connection_is_not_ready(): void {
		global $wpdb;

		$post     = $this->draft_with( array( $this->tag( 'Not ready' ) ) );
		$previous = $wpdb->ready;

		$wpdb->ready = false; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture: makes query() fail before it runs.
		try {
			$ids   = TermReader::assigned_ids( $post, 'post_tag' );
			$count = TermReader::assigned_count( $post, 'post_tag' );
		} finally {
			$wpdb->ready = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the fixture above.
		}

		$this->assertWPError( $ids );
		$this->assertWPError( $count );

		// Control: the same reads work once the connection is ready again.
		$this->assertCount( 1, TermReader::assigned_ids( $post, 'post_tag' ) );
		$this->assertSame( 1, TermReader::assigned_count( $post, 'post_tag' ) );
	}

	/**
	 * The count read blanked: each mode is refused, and nothing is written.
	 */
	public function test_a_blanked_count_read_refuses_every_mode_and_changes_nothing(): void {
		$this->act_as_agent();
		foreach ( array( 'add', 'remove', 'replace' ) as $mode ) {
			$first = $this->tag( "Count first $mode" );
			$mine  = $this->tag( "Count mine $mode" );
			$post  = $this->draft_with( array( $first ) );

			$this->rewrite_marked_reads( self::COUNT, 1, null, '' );
			$result = $this->set_terms( $post, array( $mine ), $mode );
			remove_all_filters( 'query' );

			$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
		}
	}

	/**
	 * With the reads working, a post with 501 tags is refused as too many, so the checked count does not change the guard.
	 */
	public function test_a_post_with_501_terms_is_refused_as_too_many_when_the_reads_work(): void {
		$this->act_as_agent();
		$ids = array();
		for ( $i = 1; $i <= 501; $i++ ) {
			$ids[] = $this->tag( "Bulk $i" );
		}
		sort( $ids, SORT_NUMERIC );
		$post  = $this->draft_with( $ids );
		$extra = $this->tag( 'Extra' );

		$result = $this->set_terms( $post, array( $extra ), 'add' );

		$this->assertSame( 'steadhand_refused_too_many_terms', $this->refusal_code( $result ) );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $ids, $this->table_ids( $post ), 'A refused call must change nothing.' );
	}

	/**
	 * The writer's own read before the write is blanked, and the call fails before anything is written.
	 */
	public function test_a_blanked_read_at_the_writers_check_refuses_and_writes_nothing(): void {
		$agent = $this->act_as_agent();
		$first = $this->tag( 'Writer first' );
		$mine  = $this->tag( 'Writer mine' );
		$post  = $this->draft_with( array( $first ) );

		$this->rewrite_marked_reads( self::IDS, 3, 3, '' );
		$result = $this->set_terms( $post, array( $mine ), 'replace' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
		$this->assertSame( Entry::RESULT_ERROR, $this->latest_row( $agent )['result'] );
	}

	/**
	 * The writer's read-back after the write is blanked: partial, with the write as asked, because the write did happen.
	 */
	public function test_a_blanked_read_back_after_the_write_is_partial(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Back first' );
		$mine  = $this->tag( 'Back mine' );
		$post  = $this->draft_with( array( $first ) );

		$this->rewrite_marked_reads( self::IDS, 4, 4, '' );
		$result = $this->set_terms( $post, array( $mine ), 'replace' );
		remove_all_filters( 'query' );

		$this->assertSame( 'steadhand_update_partial', $this->refusal_code( $result ) );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertSame( array( $mine ), $this->table_ids( $post ), 'The write happened; only the read-back failed.' );
	}

	/**
	 * Only the snapshot's read is blanked. The write is refused, because the before state was not read, even though the reads
	 * that follow work.
	 */
	public function test_a_blanked_snapshot_read_alone_refuses_the_write(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Snapshot first' );
		$mine  = $this->tag( 'Snapshot mine' );
		$post  = $this->draft_with( array( $first ) );

		$this->rewrite_marked_reads( self::IDS, 1, 1, '' );
		$result = $this->set_terms( $post, array( $mine ), 'replace' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
	}

	/**
	 * Hides a term from WordPress's reads of the post's terms: a get_object_terms filter that drops the term from the answer.
	 * Steadhand's stored-row read still sees the term, so the two reads disagree.
	 *
	 * @param int $term Term ID.
	 */
	private function hide_term( int $term ): void {
		$hidden = array( $term, (int) get_term( $term, 'post_tag' )->term_taxonomy_id );

		add_filter(
			'get_object_terms',
			static function ( $terms ) use ( $hidden ) {
				return array_values(
					array_filter(
						(array) $terms,
						static fn( $value ): bool => ! in_array( (int) ( is_object( $value ) ? $value->term_id : $value ), $hidden, true )
					)
				);
			}
		);
	}

	/**
	 * WordPress reports no terms while the stored rows hold one: the reads disagree, so TermReader refuses with the disagreement code.
	 */
	public function test_a_core_answer_that_is_empty_while_the_rows_exist_is_a_disagreement(): void {
		$first = $this->tag( 'Empty first' );
		$post  = $this->draft_with( array( $first ) );

		add_filter( 'get_object_terms', static fn() => array() );

		$result = TermReader::assigned_ids( $post, 'post_tag' );
		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_refused_terms_disagree', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'Call steadhand-get-post-terms again before you send the change again.', $result->get_error_message() );
	}

	/**
	 * A filter that hides a term from WordPress refuses add, remove and replace before any write, in each mode. The refusal is
	 * logged as an error, because it is found at execute time.
	 */
	public function test_a_term_hidden_by_a_filter_refuses_add_remove_and_replace_and_changes_nothing(): void {
		$agent  = $this->act_as_agent();
		$hidden = $this->tag( 'Hidden' );
		$mine   = $this->tag( 'Mine hidden' );
		$this->hide_term( $hidden );

		$cases = array(
			'add'     => $mine,
			'remove'  => $hidden,
			'replace' => $mine,
		);

		foreach ( $cases as $mode => $sent ) {
			$post   = $this->draft_with( array( $hidden ) );
			$result = $this->set_terms( $post, array( $sent ), $mode );

			$this->assert_refused_unchanged( $result, 'steadhand_refused_terms_disagree', 409, $post, array( $hidden ) );
			$this->assertSame( Entry::RESULT_ERROR, $this->latest_row( $agent )['result'], "$mode: the refusal is logged as an error." );
		}
	}

	/**
	 * A filter that adds a term WordPress reports, which the stored rows do not hold: the reads disagree, and the add is refused.
	 */
	public function test_a_filter_that_adds_a_term_refuses_the_write_and_changes_nothing(): void {
		$agent = $this->act_as_agent();
		$first = $this->tag( 'Added first' );
		$extra = $this->tag( 'Added extra' );
		$mine  = $this->tag( 'Added mine' );
		$post  = $this->draft_with( array( $first ) );

		add_filter(
			'get_object_terms',
			static function ( $terms ) use ( $extra ) {
				return array_merge( (array) $terms, array( $extra ) );
			}
		);

		$result = $this->set_terms( $post, array( $mine ), 'add' );

		$this->assert_refused_unchanged( $result, 'steadhand_refused_terms_disagree', 409, $post, array( $first ) );
		$this->assertSame( Entry::RESULT_ERROR, $this->latest_row( $agent )['result'] );
	}

	/**
	 * Core's own read of the post's terms fails while the stored rows read cleanly, in add mode. The read is blanked where core
	 * asks for the post's objects, and the add is refused before any write.
	 */
	public function test_a_core_read_that_fails_while_the_stored_rows_work_refuses_the_add(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Core fails first' );
		$mine  = $this->tag( 'Core fails mine' );
		$post  = $this->draft_with( array( $first ) );
		$blank = $this->blank_leaving_rows();

		add_filter(
			'query',
			static function ( $query ) use ( $post, $blank ) {
				return str_contains( (string) $query, 'tr.object_id IN' ) && str_contains( (string) $query, (string) $post ) ? $blank() : $query;
			}
		);

		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );

		$this->assertWPError( $result, 'The blanked core read must refuse the add.' );
		$this->assertSame( array( $first ), $this->table_ids( $post ), 'A refused call must change nothing.' );
	}

	/**
	 * A term row whose terms row is gone (an orphan term_taxonomy row) is seen by neither read, so WordPress and the stored rows
	 * agree: add, remove and replace work, and the change is undoable.
	 */
	public function test_an_orphan_term_taxonomy_row_does_not_stop_a_change_on_a_post_with_a_real_tag(): void {
		global $wpdb;

		$this->act_as_agent();
		$real   = $this->tag( 'Real beside orphan' );
		$orphan = $this->tag( 'Orphan term' );
		$post   = $this->draft_with( array( $real, $orphan ) );

		// The terms row goes; the term_taxonomy row and the relationship stay.
		$wpdb->delete( $wpdb->terms, array( 'term_id' => $orphan ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: makes the orphan.
		clean_term_cache( $orphan, 'post_tag' );

		$added = $this->tag( 'Added beside orphan' );
		$this->assertIsArray( $this->set_terms( $post, array( $added ), 'add' ), 'An add must work beside an orphan.' );
		$this->assertContains( $added, $this->table_ids( $post ) );

		$this->assertIsArray( $this->set_terms( $post, array( $real ), 'remove' ), 'A remove must work beside an orphan.' );
		$this->assertIsArray( $this->set_terms( $post, array( $added ), 'replace' ), 'A replace must work beside an orphan.' );
	}

	/**
	 * A taxonomy whose only term is an orphan reads as no terms: neither the count nor the IDs see it, so the add goes through.
	 */
	public function test_a_post_whose_only_term_is_an_orphan_reads_as_no_terms_and_the_add_goes_through(): void {
		global $wpdb;

		$this->act_as_agent();
		$orphan = $this->tag( 'Only orphan' );
		$post   = $this->draft_with( array( $orphan ) );
		$wpdb->delete( $wpdb->terms, array( 'term_id' => $orphan ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: makes the orphan.
		clean_term_cache( $orphan, 'post_tag' );

		$this->assertSame( 0, TermReader::assigned_count( $post, 'post_tag' ) );
		$this->assertSame( array(), TermReader::assigned_ids( $post, 'post_tag' ) );

		$mine = $this->tag( 'Mine after orphan' );
		$this->assertIsArray( $this->set_terms( $post, array( $mine ), 'add' ) );
	}

	/**
	 * The stored rows read cleanly and give no row while the count says one, and WordPress reports one term: the reads disagree, and the
	 * call is refused with the disagreement code, before any write.
	 */
	public function test_clean_stored_rows_with_no_row_while_the_count_says_one_are_refused(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Count says one' );
		$mine  = $this->tag( 'Count says mine' );
		$post  = $this->draft_with( array( $first ) );

		$this->rewrite_marked_reads( self::IDS, 1, null, 'SELECT 1 AS term_id FROM DUAL WHERE 1 = 0' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, 'steadhand_refused_terms_disagree', 409, $post, array( $first ) );
	}

	/**
	 * The snapshot's count read alone fails: nothing is written, because the before state was not checked, even though the reads
	 * work again at execute time. Kills a snapshot that does not keep its error.
	 */
	public function test_a_blanked_count_read_in_the_snapshot_alone_refuses_the_write(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Snap count first' );
		$mine  = $this->tag( 'Snap count mine' );
		$post  = $this->draft_with( array( $first ) );

		$this->rewrite_marked_reads( self::COUNT, 1, 1, '' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
	}

	/**
	 * The execute-time count read alone fails: refused, and nothing written. Kills "execute() count error treated as 0".
	 */
	public function test_a_blanked_count_read_in_execute_alone_refuses_the_write(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Exec count first' );
		$mine  = $this->tag( 'Exec count mine' );
		$post  = $this->draft_with( array( $first ) );

		$this->rewrite_marked_reads( self::COUNT, 2, 2, '' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
	}

	/**
	 * The execute-time IDs read alone fails: refused, and nothing written. Kills "execute() ID error treated as []".
	 */
	public function test_a_blanked_ids_read_in_execute_alone_refuses_the_write(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Exec ids first' );
		$mine  = $this->tag( 'Exec ids mine' );
		$post  = $this->draft_with( array( $first ) );

		$this->rewrite_marked_reads( self::IDS, 2, 2, '' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
	}

	/**
	 * On a post with no terms, a blanked count at execute() must refuse: read as 0, it would match the empty IDs and the write would go
	 * through. Kills "execute() count error treated as 0" on its own, without the count-against-IDs check.
	 */
	public function test_a_blanked_count_in_execute_on_a_post_with_no_terms_refuses_the_write(): void {
		$this->act_as_agent();
		$mine = $this->tag( 'Empty post count' );
		$post = $this->draft_with( array() );

		$this->rewrite_marked_reads( self::COUNT, 2, 2, '' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array() );
	}

	/**
	 * On a post with no terms, a blanked IDs read at execute() must refuse: read as an empty list, it would match a count of 0 and
	 * the write would go through. Kills "execute() ID error treated as []" on its own.
	 */
	public function test_a_blanked_ids_read_in_execute_on_a_post_with_no_terms_refuses_the_write(): void {
		$this->act_as_agent();
		$mine = $this->tag( 'Empty post ids' );
		$post = $this->draft_with( array() );

		$this->rewrite_marked_reads( self::IDS, 2, 2, '' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array() );
	}

	/**
	 * A third party's WP_Error from either core read keeps its own code and text out of the result and the change log: the call is
	 * steadhand_error (500) with Steadhand's text, and the post's terms are unchanged.
	 */
	public function test_a_third_party_error_from_a_terms_filter_is_steadhand_error_and_leaks_nothing(): void {
		$agent = $this->act_as_agent();
		$first = $this->tag( 'Leak first' );
		$mine  = $this->tag( 'Leak mine' );
		$post  = $this->draft_with( array( $first ) );

		foreach ( array( 'get_object_terms', 'wp_get_object_terms' ) as $filter ) {
			add_filter( $filter, static fn() => new \WP_Error( 'probe_boom', 'Probe boom from a plugin' ) );
			$result = $this->set_terms( $post, array( $mine ), 'add' );
			remove_all_filters( $filter );

			$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
			$this->assertStringNotContainsString( 'probe', strtolower( $result->get_error_message() ), $filter );
			$this->assertStringNotContainsString( 'probe', strtolower( (string) wp_json_encode( $this->latest_row( $agent ) ) ), $filter );
		}
	}

	/**
	 * A change that lands after the call's reads and just before the writer's own read of the terms, so that WordPress's read and the
	 * stored rows both see it: the writer refuses with the content-changed code, and the other term is kept.
	 */
	public function test_a_change_just_before_the_writers_read_is_content_changed_and_keeps_the_other_term(): void {
		$this->act_as_agent();
		$first   = $this->tag( 'Writer first' );
		$extra   = $this->tag( 'Writer extra' );
		$mine    = $this->tag( 'Writer mine' );
		$post    = $this->draft_with( array( $first ) );
		$reads   = 0;
		$changed = false;

		add_filter(
			'query',
			static function ( $query ) use ( &$reads, &$changed, $post, $extra ) {
				$text = (string) $query;
				if ( str_contains( $text, 'tr.object_id IN' ) && str_contains( $text, (string) $post ) ) {
					++$reads;
					if ( 3 === $reads && ! $changed ) {
						$changed = true;
						wp_set_object_terms( $post, array( $extra ), 'post_tag', true );
					}
				}

				return $query;
			}
		);

		$result = $this->set_terms( $post, array( $mine ), 'replace' );
		remove_all_filters( 'query' );

		$this->assertTrue( $changed, 'The change must land before the writer reads the terms.' );
		$this->assertSame( 'steadhand_refused_content_changed', $this->refusal_code( $result ) );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( array( min( $first, $extra ), max( $first, $extra ) ), $this->table_ids( $post ), 'The other term must be kept.' );
	}

	/**
	 * The snapshot's reads, WordPress's list and the stored rows, both empty while the count says one: the snapshot refuses and nothing
	 * is written. Kills a snapshot that skips its count-against-IDs check.
	 */
	public function test_a_count_of_one_with_empty_reads_in_the_snapshot_alone_refuses_the_write(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Snap empty first' );
		$mine  = $this->tag( 'Snap empty mine' );
		$post  = $this->draft_with( array( $first ) );
		$calls = 0;

		add_filter(
			'wp_get_object_terms',
			static function ( $terms ) use ( &$calls ) {
				++$calls;

				return 1 === $calls ? array() : $terms;
			}
		);
		$this->rewrite_marked_reads( self::IDS, 1, 1, 'SELECT 1 AS term_id FROM DUAL WHERE 1 = 0' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'wp_get_object_terms' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
	}

	/**
	 * The call's own reads at execute(), WordPress's list and the stored rows, both empty while the count says one: the call refuses and
	 * nothing is written. Kills an execute() that skips its count-against-IDs check.
	 */
	public function test_a_count_of_one_with_empty_reads_in_execute_alone_refuses_the_write(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Exec empty first' );
		$mine  = $this->tag( 'Exec empty mine' );
		$post  = $this->draft_with( array( $first ) );
		$calls = 0;

		add_filter(
			'wp_get_object_terms',
			static function ( $terms ) use ( &$calls ) {
				++$calls;

				return 2 === $calls ? array() : $terms;
			}
		);
		$this->rewrite_marked_reads( self::IDS, 2, 2, 'SELECT 1 AS term_id FROM DUAL WHERE 1 = 0' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'wp_get_object_terms' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
	}

	/**
	 * One ability object: a refused call, then a good call with the same object. The second works, so nothing from the first call's
	 * refusal is kept on the object.
	 */
	public function test_one_ability_object_works_again_after_a_refused_call(): void {
		$this->act_as_agent();
		$first    = $this->tag( 'Reset first' );
		$mine     = $this->tag( 'Reset mine' );
		$post     = $this->draft_with( array( $first ) );
		$ability  = new SetPostTerms();
		$pipeline = new Pipeline( new DbLogger() );
		$input    = array(
			'id'       => $post,
			'taxonomy' => 'post_tag',
			'terms'    => array( $mine ),
			'mode'     => 'add',
		);

		$this->rewrite_marked_reads( self::COUNT, 1, 1, '' );
		$failed = $pipeline->run( $ability, $input );
		remove_all_filters( 'query' );

		$this->assertWPError( $failed );
		$this->assertSame( array( $first ), $this->table_ids( $post ), 'The refused call changes nothing.' );

		$good = $pipeline->run( $ability, $input );

		$this->assertIsArray( $good, 'The same object must work once the reads work again.' );
		$this->assertSame( array( min( $first, $mine ), max( $first, $mine ) ), $this->table_ids( $post ) );
	}

	/**
	 * A real SQL error on the stored-IDs read (an invalid statement, not a blank) is refused the same way.
	 */
	public function test_an_sql_error_on_the_stored_ids_read_refuses_the_write(): void {
		$this->act_as_agent();
		$first = $this->tag( 'Sql error first' );
		$mine  = $this->tag( 'Sql error mine' );
		$post  = $this->draft_with( array( $first ) );

		$this->rewrite_marked_reads( self::IDS, 1, null, 'SELECT steadhand_no_such_column FROM steadhand_no_such_table' );
		$result = $this->set_terms( $post, array( $mine ), 'add' );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $first ) );
	}

	/**
	 * Row shapes that are not term IDs are a failed read, at the reader level: a non-digit term_id, a missing column, a count row
	 * that is not a number, and more rows than the cap.
	 */
	public function test_rows_that_are_not_term_ids_or_counts_are_failed_reads_at_the_reader(): void {
		$post = $this->draft_with( array() );

		$this->rewrite_marked_reads( self::IDS, 1, null, "SELECT 'x' AS term_id FROM DUAL" );
		$this->assertWPError( TermReader::assigned_ids( $post, 'post_tag' ), 'A non-digit term_id.' );
		remove_all_filters( 'query' );

		$this->rewrite_marked_reads( self::IDS, 1, null, 'SELECT 1 AS other FROM DUAL' );
		$this->assertWPError( TermReader::assigned_ids( $post, 'post_tag' ), 'A missing term_id column.' );
		remove_all_filters( 'query' );

		$this->rewrite_marked_reads( self::COUNT, 1, null, "SELECT 'a' AS total FROM DUAL" );
		$this->assertWPError( TermReader::assigned_count( $post, 'post_tag' ), 'A count that is not a number.' );
		remove_all_filters( 'query' );

		$union = implode( ' UNION ALL ', array_map( static fn( int $n ): string => "SELECT $n AS term_id FROM DUAL", range( 1, 501 ) ) );
		$this->rewrite_marked_reads( self::IDS, 1, null, $union );
		$error = TermReader::assigned_ids( $post, 'post_tag' );
		$this->assertWPError( $error, 'More rows than the cap, all distinct.' );
		$this->assertSame( 'steadhand_error', $error->get_error_code() );
		remove_all_filters( 'query' );
	}

	/**
	 * When the names WordPress returns for the change are fewer than the stored IDs, the change still stands, and the output says so
	 * in one warning. The names are withheld only after the write, so the change itself is unaffected.
	 */
	public function test_a_short_names_read_after_the_change_adds_a_warning_and_keeps_the_change(): void {
		$this->act_as_agent();
		$mine = $this->tag( 'Named after write' );
		$post = $this->draft_with( array() );

		$wrote = false;
		add_action(
			'set_object_terms',
			static function () use ( &$wrote ) {
				$wrote = true;
			}
		);
		add_filter(
			'get_object_terms',
			static function ( $terms ) use ( &$wrote ) {
				$objects = array_filter( (array) $terms, 'is_object' );

				return $wrote && count( $objects ) === count( (array) $terms ) && array() !== $objects ? array() : $terms;
			}
		);

		$output = $this->set_terms( $post, array( $mine ), 'add' );

		$this->assertIsArray( $output, 'The change itself must go through.' );
		$this->assertSame( array( $mine ), $this->table_ids( $post ), 'The term is stored.' );
		$this->assertContains( "WordPress did not return the names of all of this post's terms, so the terms list here is shorter than term_ids.", $output['warnings'] );
		$this->assertLessThanOrEqual( 10, count( $output['warnings'] ) );
	}

	/**
	 * Undo with a disagreement between WordPress and the stored rows at the undo's own read: refused, nothing written, and the entry
	 * is not marked undone.
	 */
	public function test_an_undo_with_a_disagreement_is_refused_and_changes_nothing(): void {
		$agent = $this->act_as_agent();
		$one   = $this->tag( 'Undo disagree one' );
		$two   = $this->tag( 'Undo disagree two' );
		$post  = $this->draft_with( array( $one ) );
		$entry = $this->agent_change( $agent, $post, array( $one, $two ) );

		$this->hide_term( $two );
		$result = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );
		remove_all_filters( 'get_object_terms' );

		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_refused_terms_disagree', $this->refusal_code( $result ) );
		$this->assertSame( array( $one, $two ), $this->table_ids( $post ), 'A refused undo must change nothing.' );
	}

	/**
	 * The undo of a terms change, with its count read blanked: refused, nothing written, and the entry is not marked undone.
	 */
	public function test_an_undo_with_a_blanked_count_read_is_refused_and_changes_nothing(): void {
		$agent = $this->act_as_agent();
		$one   = $this->tag( 'Undo one' );
		$two   = $this->tag( 'Undo two' );
		$post  = $this->draft_with( array( $one ) );
		$entry = $this->agent_change( $agent, $post, array( $two ) );

		$this->rewrite_marked_reads( self::COUNT, 1, null, '' );
		$result = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $two ) );
		$this->assertSame( 0, (int) $this->log_row( $entry )['undone_by'], 'The entry is not marked undone.' );
	}

	/**
	 * The undo of a terms change, with the stored IDs blanked: refused, nothing written, and the entry is not marked undone.
	 */
	public function test_an_undo_with_a_blanked_read_of_the_stored_terms_is_refused_and_changes_nothing(): void {
		$agent = $this->act_as_agent();
		$one   = $this->tag( 'Undo ids one' );
		$two   = $this->tag( 'Undo ids two' );
		$post  = $this->draft_with( array( $one ) );
		$entry = $this->agent_change( $agent, $post, array( $two ) );

		$this->rewrite_marked_reads( self::IDS, 1, null, '' );
		$result = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );
		remove_all_filters( 'query' );

		$this->assert_refused_unchanged( $result, self::GENERIC, 500, $post, array( $two ) );
		$this->assertSame( 0, (int) $this->log_row( $entry )['undone_by'], 'The entry is not marked undone.' );
	}

	/**
	 * The administrator's undo of a terms change, with the count read blanked: refused, nothing written. The notice is the one
	 * steadhand_error gives, which says the post should be checked.
	 */
	public function test_the_administrators_undo_with_a_blanked_count_read_is_refused_and_changes_nothing(): void {
		$agent = $this->act_as_agent();
		$one   = $this->tag( 'Admin one' );
		$two   = $this->tag( 'Admin two' );
		$post  = $this->draft_with( array( $one ) );
		$entry = $this->agent_change( $agent, $post, array( $two ) );

		wp_set_current_user( $this->admin_id() );
		$this->rewrite_marked_reads( self::COUNT, 1, null, '' );
		$url = $this->submit_undo( $entry );
		remove_all_filters( 'query' );

		$this->assertSame( UndoHandler::code_for( self::GENERIC ), $this->code_of( $url ) );
		$this->assertSame( array( $two ), $this->table_ids( $post ), 'A refused undo must change nothing.' );
		$this->assertSame( 0, (int) $this->log_row( $entry )['undone_by'], 'The entry is not marked undone.' );
	}

	/**
	 * The administrator's undo with WordPress and the stored rows disagreeing: refused, nothing written, and the entry is not marked.
	 * The notice is the generic failure, because the disagreement is not a refusal the administrator can act on directly.
	 */
	public function test_the_administrators_undo_with_a_disagreement_is_refused_and_changes_nothing(): void {
		$agent = $this->act_as_agent();
		$one   = $this->tag( 'Admin disagree one' );
		$two   = $this->tag( 'Admin disagree two' );
		$post  = $this->draft_with( array( $one ) );
		$entry = $this->agent_change( $agent, $post, array( $two ) );

		wp_set_current_user( $this->admin_id() );
		$this->hide_term( $two );
		$url = $this->submit_undo( $entry );
		remove_all_filters( 'get_object_terms' );

		$this->assertSame( UndoHandler::code_for( 'steadhand_refused_terms_disagree' ), $this->code_of( $url ) );
		$this->assertSame( 'failed', $this->code_of( $url ) );
		$this->assertSame( array( $two ), $this->table_ids( $post ), 'A refused undo must change nothing.' );
		$this->assertSame( 0, (int) $this->log_row( $entry )['undone_by'], 'The entry is not marked undone.' );
	}

	/**
	 * The administrator's undo of a terms change, with the stored IDs blanked: refused, nothing written.
	 */
	public function test_the_administrators_undo_with_a_blanked_read_of_the_stored_terms_is_refused_and_changes_nothing(): void {
		$agent = $this->act_as_agent();
		$one   = $this->tag( 'Admin ids one' );
		$two   = $this->tag( 'Admin ids two' );
		$post  = $this->draft_with( array( $one ) );
		$entry = $this->agent_change( $agent, $post, array( $two ) );

		wp_set_current_user( $this->admin_id() );
		$this->rewrite_marked_reads( self::IDS, 1, null, '' );
		$url = $this->submit_undo( $entry );
		remove_all_filters( 'query' );

		$this->assertSame( UndoHandler::code_for( self::GENERIC ), $this->code_of( $url ) );
		$this->assertSame( array( $two ), $this->table_ids( $post ), 'A refused undo must change nothing.' );
		$this->assertSame( 0, (int) $this->log_row( $entry )['undone_by'], 'The entry is not marked undone.' );
	}

	/**
	 * Get-post-terms with the count read blanked: an error, not a total of zero.
	 */
	public function test_get_post_terms_with_a_blanked_count_read_is_an_error(): void {
		$this->act_as_agent();
		$post = $this->draft_with( array( $this->tag( 'Get one' ), $this->tag( 'Get two' ) ) );

		$this->rewrite_marked_reads( self::COUNT, 1, null, '' );
		$result = $this->execute_ability( self::GET, array( 'id' => $post ) );
		remove_all_filters( 'query' );

		$this->assertSame( self::GENERIC, $this->refusal_code( $result ) );
		$this->assertSame( 500, $result->get_error_data()['status'] );
	}

	/**
	 * Get-post-terms when the list read fails and the count works: the count is the stored total and the list is what WordPress
	 * returns. An empty list is not made into an error, so the total can differ from the list length; the list is not invented.
	 */
	public function test_get_post_terms_with_a_failed_list_read_returns_the_count_with_the_list_WordPress_gives(): void {
		$this->act_as_agent();
		$post = $this->draft_with( array( $this->tag( 'Listed one' ), $this->tag( 'Listed two' ) ) );

		add_filter( 'wp_get_object_terms', static fn() => array() );
		$output = $this->execute_ability( self::GET, array( 'id' => $post ) );
		remove_all_filters( 'wp_get_object_terms' );

		$this->assertIsArray( $output );
		$entry = null;
		foreach ( $output['taxonomies'] as $taxonomy ) {
			if ( 'post_tag' === $taxonomy['taxonomy'] ) {
				$entry = $taxonomy;
			}
		}
		$this->assertNotNull( $entry );
		$this->assertSame( 2, $entry['total'] );
		$this->assertCount( 0, $entry['terms'] );
	}

	/**
	 * Get-post-terms with the reads working: the list and the total agree. The control for the two tests above.
	 */
	public function test_get_post_terms_with_the_reads_working_lists_the_terms_and_the_total(): void {
		$this->act_as_agent();
		$one  = $this->tag( 'Shown one' );
		$two  = $this->tag( 'Shown two' );
		$post = $this->draft_with( array( $one, $two ) );

		$output = $this->execute_ability( self::GET, array( 'id' => $post ) );
		$this->assertIsArray( $output );

		$entry = null;
		foreach ( $output['taxonomies'] as $taxonomy ) {
			if ( 'post_tag' === $taxonomy['taxonomy'] ) {
				$entry = $taxonomy;
			}
		}

		$this->assertNotNull( $entry );
		$this->assertSame( 2, $entry['total'] );
		$this->assertCount( 2, $entry['terms'] );
		$this->assertFalse( $entry['truncated'] );
	}

	/**
	 * The change and the undo with the reads working: the happy path, end to end.
	 */
	public function test_a_terms_change_and_its_undo_with_the_reads_working_go_through(): void {
		$agent = $this->act_as_agent();
		$one   = $this->tag( 'Happy one' );
		$two   = $this->tag( 'Happy two' );
		$post  = $this->draft_with( array( $one ) );

		$entry = $this->agent_change( $agent, $post, array( $two ) );
		$this->assertSame( array( $two ), $this->table_ids( $post ) );

		$undo = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );
		$this->assertIsArray( $undo, 'The undo must go through.' );
		$this->assertSame( array( $one ), $this->table_ids( $post ) );
	}
}
