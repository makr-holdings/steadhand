<?php
/**
 * Term IDs are confirmed against their stored rows before a term is assigned (set-post-terms). A term whose row is gone, while its object
 * is still in the object cache, is refused as not a term of the taxonomy. A failed read of the stored rows refuses the call, and nothing is
 * written. The rows are read in one checked read per check, however many terms the call sends.
 *
 * Each negative test first shows that its fault really happened (a counter on the statement), so a pass cannot come from another cause.
 * Every filter added is removed in the test that adds it.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * The term-row checks of set-post-terms: see the file comment.
 */
final class TermStoredRowsBatchTest extends PostWriteTestCase {

	private const TERMS = 'steadhand/set-post-terms';
	private const ROWS  = 'steadhand:term_rows';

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
	 * A draft, made by the administrator, with the given tags.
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
				"SELECT tt.term_id FROM {$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id", // phpcs:ignore WordPress.PHP.DontExtract,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table names.
				$post,
				'post_tag'
			)
		);

		return array_map( 'intval', $ids );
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
	 * Counts the statements that read the stored term rows while the work runs.
	 *
	 * @param callable $work The work to run.
	 * @return int
	 */
	private function term_row_reads( callable $work ): int {
		$reads = 0;
		$hook  = static function ( $query ) use ( &$reads ) {
			if ( str_contains( (string) $query, self::ROWS ) ) {
				++$reads;
			}

			return $query;
		};

		add_filter( 'query', $hook, 0 );
		try {
			$work();
		} finally {
			remove_filter( 'query', $hook, 0 );
		}

		return $reads;
	}

	/**
	 * A tag whose term row and taxonomy row are deleted from the table, while its object stays in the object cache, is refused as not a term
	 * of the taxonomy. Nothing is assigned. The control: a healthy tag is assigned.
	 */
	public function test_a_term_deleted_from_the_table_but_still_cached_is_refused_as_not_a_term(): void {
		global $wpdb;

		$this->act_as_agent();
		$control = $this->tag( 'Stored control' );
		$post    = $this->draft_with( array() );
		$this->assertIsArray( $this->set_terms( $post, array( $control ), 'add' ), 'Control: a healthy term is assigned.' );

		$gone = $this->tag( 'Deleted behind cache' );
		get_term( $gone, 'post_tag' );
		$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => $gone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A term removed behind the cache, on purpose.
		$wpdb->delete( $wpdb->terms, array( 'term_id' => $gone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A term removed behind the cache, on purpose.
		$this->assertInstanceOf( \WP_Term::class, get_term( $gone, 'post_tag' ), 'The deleted term is still returned from the object cache.' );

		$target = $this->draft_with( array() );
		$result = $this->set_terms( $target, array( $gone ), 'add' );

		$this->assertInstanceOf( \WP_Error::class, $result, 'A term with no stored row is refused.' );
		$this->assertSame( 'steadhand_invalid_input', $result->get_error_code(), 'It is refused as not a term of the taxonomy.' );
		$this->assertSame( array(), $this->table_ids( $target ), 'Nothing was assigned.' );
	}

	/**
	 * A failed read of the stored term rows refuses the call, and nothing is written. The fault is shown to happen by the count of reads.
	 */
	public function test_a_blanked_read_of_the_stored_term_rows_refuses_the_call_and_writes_nothing(): void {
		$this->act_as_agent();
		$control = $this->tag( 'Blank control' );
		$post    = $this->draft_with( array() );
		$this->assertIsArray( $this->set_terms( $post, array( $control ), 'add' ), 'Control: a healthy term is assigned.' );

		$term   = $this->tag( 'Blank target' );
		$target = $this->draft_with( array() );
		$reads  = 0;
		$hook   = static function ( $query ) use ( &$reads ) {
			if ( str_contains( (string) $query, self::ROWS ) ) {
				++$reads;
			}

			return $query;
		};
		add_filter( 'query', $hook, 0 );
		$this->rewrite_marked_reads( self::ROWS, 1, null, '' );
		try {
			$result = $this->set_terms( $target, array( $term ), 'add' );
		} finally {
			remove_all_filters( 'query' );
		}

		$this->assertGreaterThan( 0, $reads, 'The fault must have reached the stored term rows.' );
		$this->assertInstanceOf( \WP_Error::class, $result, 'A failed read of the stored rows refuses the call.' );
		$this->assertSame( 'steadhand_error', $result->get_error_code(), 'The refusal is the generic read error.' );
		$this->assertSame( array(), $this->table_ids( $target ), 'Nothing was assigned.' );
	}

	/**
	 * The stored rows of all the terms of a call are read in one checked read per check: the count of reads does not grow with the number of
	 * terms sent.
	 */
	public function test_the_stored_term_rows_are_read_once_per_check_however_many_terms_a_call_sends(): void {
		$this->act_as_agent();
		$one_term = $this->tag( 'Batch one' );
		$first    = $this->draft_with( array() );
		$one      = $this->term_row_reads(
			fn() => $this->set_terms( $first, array( $one_term ), 'add' )
		);

		$three = array( $this->tag( 'Batch two' ), $this->tag( 'Batch three' ), $this->tag( 'Batch four' ) );
		$many  = $this->draft_with( array() );
		$count = $this->term_row_reads(
			fn() => $this->set_terms( $many, $three, 'add' )
		);

		$this->assertGreaterThan( 0, $one, 'The control reads the stored term rows.' );
		$this->assertSame( $one, $count, 'Three terms cost the same number of reads as one.' );
		sort( $three );
		$this->assertSame( $three, $this->table_ids( $many ), 'Every term is assigned.' );
	}
}
