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

use Steadhand\Abilities\TermReader;

/**
 * The term-row checks of set-post-terms: see the file comment.
 */
final class TermStoredRowsBatchTest extends PostWriteTestCase {
	use ReadFaults;

	private const TERMS = 'steadhand/set-post-terms';
	private const ROWS  = 'steadhand:term_rows';

	/**
	 * Removes the query filters and the taxonomy this file registers.
	 */
	protected function tearDown(): void {
		$this->clear_faults();
		remove_all_filters( 'get_term' );
		foreach ( array( 'topic', 'Topic' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}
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

	/**
	 * A get_term filter that swaps the term asked for, as a translation plugin can, is refused: the term it returns has a stored row, so only
	 * the ID-and-taxonomy check of get_term() refuses it. Nothing is written. The swap is shown to happen first.
	 */
	public function test_a_get_term_filter_that_swaps_the_term_is_refused_and_nothing_is_written(): void {
		$this->act_as_agent();
		$asked = $this->tag( 'Asked for' );
		$other = $this->tag( 'Swapped in' );
		$post  = $this->draft_with( array() );

		$swap = static function ( $term ) use ( $asked, $other ) {
			return $term instanceof \WP_Term && $asked === (int) $term->term_id ? \WP_Term::get_instance( $other, 'post_tag' ) : $term;
		};
		add_filter( 'get_term', $swap, 10, 1 );
		try {
			$this->assertSame( $other, (int) get_term( $asked, 'post_tag' )->term_id, 'The fault: the filter swaps the term.' );
			$result = $this->set_terms( $post, array( $asked ), 'add' );
		} finally {
			remove_filter( 'get_term', $swap, 10 );
		}

		$this->assertInstanceOf( \WP_Error::class, $result, 'A swapped term is refused.' );
		$this->assertSame( 'steadhand_invalid_input', $result->get_error_code(), 'It is refused as not the term asked for.' );
		$this->assertStringContainsString( 'of the taxonomy post_tag', $result->get_error_message(), 'The ability\'s own check refuses it, not the writer.' );
		$this->assertSame( array(), $this->table_ids( $post ), 'Nothing was assigned.' );
	}

	/**
	 * A taxonomy name that differs from the stored one only in case is refused. The SQL compares taxonomies case-insensitively, so the stored
	 * row of 'Topic' matches 'topic'; the taxonomy is compared exactly in PHP. Nothing is written.
	 */
	public function test_a_term_of_a_taxonomy_that_differs_only_in_case_is_refused_and_nothing_is_written(): void {
		register_taxonomy( 'topic', 'post', array( 'public' => true ) );
		register_taxonomy( 'Topic', 'post', array( 'public' => false ) );
		$secret = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'Topic',
				'name'     => 'Secret',
			)
		);
		$this->act_as_agent();
		$post = $this->admin_post( array( 'post_status' => 'draft' ) );

		$result = $this->execute_ability(
			self::TERMS,
			array(
				'id'       => $post,
				'taxonomy' => 'topic',
				'terms'    => array( $secret ),
				'mode'     => 'add',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result, 'A term of the other taxonomy is refused.' );
		$this->assertSame( 'steadhand_invalid_input', $result->get_error_code(), 'It is refused as not a term of the taxonomy.' );
		$this->assertStringContainsString( 'of the taxonomy topic', $result->get_error_message(), 'The ability\'s own check refuses it, not the writer.' );
		global $wpdb;
		// The case-insensitive match is the one under test, so both spellings are counted. The post's default category is not counted.
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the assignment the test compares.
			$wpdb->prepare( "SELECT tt.term_id FROM {$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s", $post, 'topic' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table names.
		);
		$this->assertSame( array(), $rows, 'Nothing was assigned to either spelling of the taxonomy.' );
	}

	/**
	 * Only the ability's own stored-row read fails: the writer's read is healthy. The call is refused as the read gives it, and nothing is
	 * written. The count of blanked reads shows the fault happened.
	 */
	public function test_a_blanked_stored_row_read_in_the_ability_alone_refuses_the_call(): void {
		$this->act_as_agent();
		$term = $this->tag( 'Ability read' );
		$post = $this->draft_with( array() );

		$blanked = 0;
		$this->blank_shape( self::ROWS, 'Steadhand\Abilities\SetPostTerms', 'validate_input', null, $blanked );
		$result = $this->set_terms( $post, array( $term ), 'add' );

		$this->assertGreaterThan( 0, $blanked, 'The fault must have reached the ability\'s stored-row read.' );
		$this->assertInstanceOf( \WP_Error::class, $result, 'A failed read in the ability refuses the call.' );
		$this->assertSame( 'steadhand_error', $result->get_error_code(), 'The refusal is the generic read error.' );
		$this->assertSame( array(), $this->table_ids( $post ), 'Nothing was assigned.' );
	}

	/**
	 * The stored term row is deleted, but the taxonomy row and the cached term are left: the get_term() check passes from the cache, and only
	 * the stored-row check refuses it. Nothing is written.
	 */
	public function test_a_term_whose_terms_row_alone_is_deleted_is_refused_by_the_stored_row_check(): void {
		global $wpdb;

		$this->act_as_agent();
		$gone = $this->tag( 'Terms row only' );
		get_term( $gone, 'post_tag' );
		$wpdb->delete( $wpdb->terms, array( 'term_id' => $gone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A term row removed behind the cache, on purpose; the taxonomy row stays.
		$this->assertInstanceOf( \WP_Term::class, get_term( $gone, 'post_tag' ), 'The cached term still passes get_term().' );

		$post   = $this->draft_with( array() );
		$result = $this->set_terms( $post, array( $gone ), 'add' );

		$this->assertInstanceOf( \WP_Error::class, $result, 'A term with no terms row is refused.' );
		$this->assertSame( 'steadhand_invalid_input', $result->get_error_code(), 'It is refused as not a term of the taxonomy.' );
		$this->assertStringContainsString( 'of the taxonomy post_tag', $result->get_error_message(), 'The ability\'s own stored-row check refuses it, not the writer.' );
		$this->assertSame( array(), $this->table_ids( $post ), 'Nothing was assigned.' );
	}

	/**
	 * The stored-row check compares the taxonomy exactly, in PHP: the SQL alone would match the row of 'Topic' for 'topic'. Asked for the other
	 * spelling, the check finds no term. The control, with the spelling of the row, finds it.
	 */
	public function test_the_stored_row_check_compares_the_taxonomy_exactly(): void {
		register_taxonomy( 'topic', 'post', array( 'public' => true ) );
		register_taxonomy( 'Topic', 'post', array( 'public' => false ) );
		$secret = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'Topic',
				'name'     => 'Secret',
			)
		);

		$this->assertSame( array( $secret ), TermReader::stored_term_ids( array( $secret ), 'Topic' ), 'Control: the row of its own taxonomy is found.' );
		$this->assertSame( array(), TermReader::stored_term_ids( array( $secret ), 'topic' ), 'A row of the other spelling is not a term of this taxonomy.' );
	}
}
