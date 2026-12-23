<?php
/**
 * An agent's undo when one change-log read fails: the edit lock always applies to the post the undo changes, and every outcome is
 * one of a few known ones.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Log\DbLogger;
use Steadhand\Log\Schema;

/**
 * The undo reads its change-log row several times: once for the guardrails, once for the direct call, once for the write and once
 * for the read-back of its own row. These tests fail exactly one of those reads, for each position in turn, and check the outcome.
 * A failed read that names no post used to let the edit lock pass; the undo now refuses before it writes.
 */
final class UndoSingleFailedReadTest extends PostWriteTestCase {

	private const UNDO         = 'steadhand/undo-change';
	private const UPDATE       = 'steadhand/update-post';
	private const TERMS        = 'steadhand/set-post-terms';
	private const ROW          = 'steadhand:log_row';
	private const MISSING_READ = 'SELECT * FROM a_table_that_does_not_exist';
	private const INCOMPLETE   = 'steadhand_log_incomplete';

	private const BEFORE_TITLE = 'Before title';
	private const AFTER_TITLE  = 'Agent title';

	/**
	 * A block paragraph, the way the editor saves one.
	 *
	 * @param string $text Paragraph text.
	 */
	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * A new post_tag term with a unique name, and its ID. Each sweep run makes its own terms.
	 *
	 * @param string $name Tag name.
	 */
	private function tag( string $name ): int {
		return (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => $name . ' ' . bin2hex( random_bytes( 4 ) ),
			)
		);
	}

	/**
	 * Gives the post's edit lock to an administrator who is not the agent, as a live lock.
	 *
	 * @param int $post Post ID.
	 */
	private function lock_by_an_administrator( int $post ): void {
		$holder = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_post_meta( $post, '_edit_lock', time() . ':' . $holder );
	}

	/**
	 * Builds one case: a draft that the agent changed, with an optional live lock. For 'text' the change is the title and content;
	 * for 'terms' it is the post's tags.
	 *
	 * @param string $kind   'text' or 'terms'.
	 * @param bool   $locked Whether an administrator holds the post's edit lock.
	 * @return array{post: int, entry: int, agent: int, before: mixed, after: mixed}
	 */
	private function make_case( string $kind, bool $locked ): array {
		if ( 'terms' === $kind ) {
			$first  = $this->tag( 'First' );
			$second = $this->tag( 'Second' );
			$post   = $this->admin_post( array( 'post_status' => 'draft' ) );
			wp_set_object_terms( $post, array( $first ), 'post_tag', false );
			$agent = $this->act_as_agent();
			$this->execute_ability(
				self::TERMS,
				array(
					'id'       => $post,
					'taxonomy' => 'post_tag',
					'terms'    => array( $second ),
					'mode'     => 'replace',
				)
			);
			$before = array( array( $first ) );
			$after  = array( array( $second ) );
		} else {
			$post  = $this->admin_post(
				array(
					'post_status'  => 'draft',
					'post_title'   => self::BEFORE_TITLE,
					'post_content' => self::paragraph( 'Before' ),
				)
			);
			$agent = $this->act_as_agent();
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'      => $post,
					'title'   => self::AFTER_TITLE,
					'content' => self::paragraph( 'After' ),
				)
			);
			$before = array( self::BEFORE_TITLE, self::paragraph( 'Before' ) );
			$after  = array( self::AFTER_TITLE, self::paragraph( 'After' ) );
		}

		$entry = (int) $this->latest_row( $agent )['id'];
		if ( $locked ) {
			$this->lock_by_an_administrator( $post );
		}

		return array(
			'post'   => $post,
			'entry'  => $entry,
			'agent'  => $agent,
			'before' => $before,
			'after'  => $after,
		);
	}

	/**
	 * The state an undo changes: the text of the post, or its tag IDs.
	 *
	 * @param string $kind 'text' or 'terms'.
	 * @param int    $post Post ID.
	 * @return array<int, mixed>
	 */
	private function state( string $kind, int $post ): array {
		if ( 'terms' === $kind ) {
			$ids = array_map( 'intval', (array) wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) ) );
			sort( $ids, SORT_NUMERIC );

			return array( $ids );
		}

		$row = get_post( $post );

		return array( $row->post_title, $row->post_content );
	}

	/**
	 * Runs the agent's undo once. When $nth is given, only that read of the change-log row is changed: it is blanked, or replaced
	 * by $replacement. Every other read is left alone. Returns the result and how many row reads the undo made.
	 *
	 * @param int      $agent       Agent user ID.
	 * @param int      $entry       Entry ID.
	 * @param int|null $nth         Which read to change (1 is the first), or null to change none.
	 * @param string   $replacement Statement to run instead, or '' for a blanked read.
	 * @return array{result: mixed, reads: int}
	 */
	private function undo( int $agent, int $entry, ?int $nth, string $replacement ): array {
		wp_set_current_user( $agent );

		$reads = 0;
		$hook  = static function ( $query ) use ( &$reads, $nth, $replacement ) {
			if ( ! str_contains( (string) $query, self::ROW ) ) {
				return $query;
			}

			++$reads;

			return $nth === $reads ? $replacement : $query;
		};

		add_filter( 'query', $hook );
		try {
			$result = $this->execute_ability( self::UNDO, array( 'id' => $entry ) );
		} finally {
			remove_filter( 'query', $hook );
		}

		return array(
			'result' => $result,
			'reads'  => $reads,
		);
	}

	/**
	 * Classifies one undo run against its case. Returns 'refused', 'incomplete' or 'success' when the state is what that outcome
	 * requires; anything else returns a 'VIOLATION' text that names what is wrong.
	 *
	 * @param string $kind   'text' or 'terms'.
	 * @param array  $scenario   The case, from make_case().
	 * @param mixed  $result The undo's result.
	 * @param bool   $locked Whether the case was locked.
	 */
	private function classify( string $kind, array $scenario, mixed $result, bool $locked ): string {
		$post         = $scenario['post'];
		$marked       = (int) $this->stored( $scenario['entry'] )['undone_by'] > 0;
		$restored     = $this->state( $kind, $post ) === $scenario['before'];
		$changed_back = $this->state( $kind, $post ) === $scenario['after'];

		// The undo's own completed row must never be ok with no object.
		$last = $this->latest_row( $scenario['agent'] );
		if ( in_array( (string) $last['result'], array( 'ok', 'fixed' ), true ) && ( 'post' !== (string) $last['object_type'] || (int) $last['object_id'] !== $post ) ) {
			return 'VIOLATION: a completed row without its post: ' . $last['object_type'] . ' ' . $last['object_id'];
		}

		if ( ! is_wp_error( $result ) ) {
			if ( $locked ) {
				return 'VIOLATION: the lock did not refuse the undo';
			}
			if ( ! $restored || ! $marked ) {
				return 'VIOLATION: success without the restore or the mark';
			}

			return 'success';
		}

		if ( self::INCOMPLETE === $result->get_error_code() ) {
			if ( $locked ) {
				return 'VIOLATION: incomplete under a lock';
			}
			if ( ! $restored || ! $marked ) {
				return 'VIOLATION: incomplete without the undo applied';
			}

			return 'incomplete';
		}

		if ( $marked || ! $changed_back ) {
			return 'VIOLATION: refused (' . $result->get_error_code() . ') but the state or the mark changed';
		}

		return 'refused';
	}

	/**
	 * Runs the sweep: one undo with no failure, to count its change-log row reads, and then, for each position from 1 to that count
	 * plus 14, one undo with that read blanked and one with it replaced by a missing table. Every run is on a fresh case.
	 *
	 * @param string $kind   'text' or 'terms'.
	 * @param bool   $locked Whether the case is locked.
	 * @return array{reads: int, outcomes: array<string, string>}
	 */
	private function sweep( string $kind, bool $locked ): array {
		$first = $this->make_case( $kind, $locked );
		$count = $this->undo( $first['agent'], $first['entry'], null, '' );
		$reads = $count['reads'];
		$this->assertGreaterThan( 0, $reads, 'The undo reads its change-log row.' );

		$outcomes = array();

		$replacements = array(
			'blank'   => '',
			'missing' => self::MISSING_READ,
		);
		foreach ( $replacements as $label => $replacement ) {
			for ( $n = 1; $n <= $reads + 14; $n++ ) {
				$scenario = $this->make_case( $kind, $locked );
				$run      = $this->undo( $scenario['agent'], $scenario['entry'], $n, $replacement );
				$result   = $this->classify( $kind, $scenario, $run['result'], $locked );

				$outcomes[ "$label:$n" ] = $result;
			}
		}

		return array(
			'reads'    => $reads,
			'outcomes' => $outcomes,
		);
	}

	/**
	 * Asserts that no run broke a rule, and returns the outcomes counted.
	 *
	 * @param array<string, string> $outcomes Outcome of each run.
	 * @return array<string, int>
	 */
	private function tally( array $outcomes ): array {
		$counts = array();
		foreach ( $outcomes as $where => $outcome ) {
			$this->assertFalse( str_starts_with( $outcome, 'VIOLATION' ), "Run $where: $outcome" );
			$key            = str_starts_with( $outcome, 'refused' ) ? 'refused' : $outcome;
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		}

		return $counts;
	}

	public function test_a_text_undo_under_a_live_lock_is_refused_whichever_single_log_row_read_fails(): void {
		$sweep = $this->sweep( 'text', true );

		$this->assertSame( array( 'refused' => count( $sweep['outcomes'] ) ), $this->tally( $sweep['outcomes'] ), 'Every run is refused by the lock.' );
	}

	public function test_a_terms_undo_under_a_live_lock_is_refused_whichever_single_log_row_read_fails(): void {
		$sweep = $this->sweep( 'terms', true );

		$this->assertSame( array( 'refused' => count( $sweep['outcomes'] ) ), $this->tally( $sweep['outcomes'] ), 'Every run is refused by the lock.' );
	}

	public function test_a_text_undo_without_a_lock_has_only_the_known_outcomes_for_every_single_read_failure(): void {
		$sweep  = $this->sweep( 'text', false );
		$counts = $this->tally( $sweep['outcomes'] );

		$this->assertGreaterThan( 0, $counts['success'] ?? 0, 'Some run succeeds: the sweep is not vacuous.' );
		$this->assertGreaterThan( 0, $counts['refused'] ?? 0, 'Some run is refused: the sweep is not vacuous.' );
		$this->assertSame( array_sum( $counts ), count( $sweep['outcomes'] ) );
	}

	public function test_a_terms_undo_without_a_lock_has_only_the_known_outcomes_for_every_single_read_failure(): void {
		$sweep  = $this->sweep( 'terms', false );
		$counts = $this->tally( $sweep['outcomes'] );

		$this->assertGreaterThan( 0, $counts['success'] ?? 0, 'Some run succeeds: the sweep is not vacuous.' );
		$this->assertGreaterThan( 0, $counts['refused'] ?? 0, 'Some run is refused: the sweep is not vacuous.' );
		$this->assertSame( array_sum( $counts ), count( $sweep['outcomes'] ) );
	}

	/**
	 * The find() read must refuse a row whose user is not the asked user, even when the ID is right. Without the user check in one_row()
	 * this read would return the agent's row.
	 */
	public function test_find_returns_null_when_the_row_names_another_users_id(): void {
		$agent = $this->make_agent();
		$row   = $this->insert_row( array( 'user_id' => $agent ) );
		$table = Schema::table();
		$this->rewrite_marked_reads( self::ROW, 1, 1, "SELECT /* steadhand:log_row */ id, 987654321 AS user_id FROM {$table} WHERE id = {$row}" );

		$this->assertNull( ( new DbLogger() )->find( $row, $agent ) );
	}
}
