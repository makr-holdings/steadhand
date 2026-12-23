<?php
/**
 * The term reads Steadhand checks: a failed read of a post's stored terms, or of their count, refuses the call and changes nothing.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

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
	 * A failed read through TermReader is an error, and a filter cannot make it an empty list: core's own read returns an empty
	 * list on a failure, and that is not what Steadhand's check reads. A get_object_terms filter that empties the answer does not
	 * change the IDs the check reads.
	 */
	public function test_a_filter_that_empties_the_object_terms_answer_does_not_change_the_checked_ids(): void {
		$first = $this->tag( 'Empty first' );
		$post  = $this->draft_with( array( $first ) );

		add_filter( 'get_object_terms', static fn() => array() );

		$this->assertSame( array( $first ), TermReader::assigned_ids( $post, 'post_tag' ) );
		$this->assertSame( 1, TermReader::assigned_count( $post, 'post_tag' ) );
	}

	/**
	 * A get_object_terms filter that hides a term from WordPress's own reads does not hide it from the write path. The hidden term
	 * is kept by an add and by a remove of another term.
	 */
	public function test_a_filter_that_hides_a_term_does_not_hide_it_from_the_write_path(): void {
		$this->act_as_agent();
		$hidden = $this->tag( 'Hidden' );
		$other  = $this->tag( 'Other' );
		$added  = $this->tag( 'Added' );
		$post   = $this->draft_with( array( $hidden, $other ) );

		$hidden_ids = array( $hidden, (int) get_term( $hidden, 'post_tag' )->term_taxonomy_id );
		add_filter(
			'get_object_terms',
			static function ( $terms ) use ( $hidden_ids ) {
				return array_values(
					array_filter(
						(array) $terms,
						static fn( $term ): bool => ! in_array( (int) ( is_object( $term ) ? $term->term_id : $term ), $hidden_ids, true )
					)
				);
			}
		);

		$this->assertSame( array( min( $hidden, $other ), max( $hidden, $other ) ), TermReader::assigned_ids( $post, 'post_tag' ), 'Control: the checked read sees the hidden term.' );

		$added_result = $this->set_terms( $post, array( $added ), 'add' );
		$this->assertIsArray( $added_result, 'An add goes through with a hidden term.' );
		$this->assertContains( $hidden, $this->table_ids( $post ), 'An add keeps the hidden term.' );

		$removed_result = $this->set_terms( $post, array( $other ), 'remove' );
		$this->assertIsArray( $removed_result, 'A remove of another term goes through with a hidden term.' );
		$expected = array( $hidden, $added );
		sort( $expected, SORT_NUMERIC );
		$this->assertSame( $expected, $this->table_ids( $post ), 'The hidden term is kept, and only the removed one is gone.' );
	}

	/**
	 * A remove of the hidden term itself. Steadhand's check sees the term and computes the removal, but WordPress's own
	 * wp_set_object_terms() builds its delete list from the filtered read, so it does not delete the term. The read-back sees
	 * the term still there, and the call reports a partial change rather than a success. Nothing is reported that did not happen.
	 */
	public function test_a_remove_of_a_term_a_filter_hides_is_reported_partial_and_not_as_done(): void {
		$this->act_as_agent();
		$hidden = $this->tag( 'Gone hidden' );
		$other  = $this->tag( 'Gone other' );
		$post   = $this->draft_with( array( $hidden, $other ) );

		$hidden_ids = array( $hidden, (int) get_term( $hidden, 'post_tag' )->term_taxonomy_id );
		add_filter(
			'get_object_terms',
			static function ( $terms ) use ( $hidden_ids ) {
				return array_values(
					array_filter(
						(array) $terms,
						static fn( $term ): bool => ! in_array( (int) ( is_object( $term ) ? $term->term_id : $term ), $hidden_ids, true )
					)
				);
			}
		);

		$result = $this->set_terms( $post, array( $hidden ), 'remove' );

		$this->assertSame( 'steadhand_update_partial', $this->refusal_code( $result ) );
		$this->assertSame( array( min( $hidden, $other ), max( $hidden, $other ) ), $this->table_ids( $post ), 'The filter hides the term from WordPress, so WordPress does not delete it.' );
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
	 * Get-post-terms when the list read fails and the count works: an error, not an empty list with a total above zero.
	 */
	public function test_get_post_terms_with_a_failed_list_read_is_an_error(): void {
		$this->act_as_agent();
		$post = $this->draft_with( array( $this->tag( 'Listed one' ), $this->tag( 'Listed two' ) ) );

		add_filter( 'wp_get_object_terms', static fn() => array() );
		$result = $this->execute_ability( self::GET, array( 'id' => $post ) );
		remove_all_filters( 'wp_get_object_terms' );

		$this->assertSame( self::GENERIC, $this->refusal_code( $result ) );
		$this->assertSame( 500, $result->get_error_data()['status'] );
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
