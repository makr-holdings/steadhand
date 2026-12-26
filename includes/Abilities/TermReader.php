<?php
/**
 * Shared code for the term tools: term shapes, the description rule and the term schemas.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Abilities;

use Steadhand\Log\CheckedRead;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers shared by the term tools: list-terms, get-post-terms and set-post-terms. Holds no state.
 *
 * Output rules that the term tools follow, the same as the post tools:
 * - Names and labels are plain text (entities decoded), through PostReader::plain_text().
 * - A description is plain text with tags removed, cut to MAX_DESCRIPTION_BYTES on a UTF-8 boundary.
 * - Term meta is never read or returned.
 */
final class TermReader {

	/**
	 * Largest description returned, in bytes. Longer descriptions are cut.
	 */
	public const MAX_DESCRIPTION_BYTES = 2000;

	/**
	 * Most terms get-post-terms returns for one taxonomy on one post. The rest are counted, not loaded.
	 */
	public const MAX_TERMS_PER_TAXONOMY = 500;

	/**
	 * Schema for a term reference: id, name, slug and parent term.
	 *
	 * @return array<string, mixed>
	 */
	public static function ref_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'name', 'slug', 'parent' ),
			'properties'           => array(
				'id'     => PostReader::id_schema(),
				'name'   => array( 'type' => 'string' ),
				'slug'   => array( 'type' => 'string' ),
				'parent' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
		);
	}

	/**
	 * Builds a term reference.
	 *
	 * @param \WP_Term $term Term the caller may read.
	 * @return array{id: int, name: string, slug: string, parent: int}
	 */
	public static function ref( \WP_Term $term ): array {
		return array(
			'id'     => (int) $term->term_id,
			'name'   => PostReader::plain_text( (string) $term->name ),
			'slug'   => PostReader::utf8( (string) $term->slug ),
			'parent' => (int) $term->parent,
		);
	}

	/**
	 * How many terms of one taxonomy a post has, counted in the database, with a checked read. wp_get_object_terms() cannot
	 * return a count (fields => count fails in core), and the terms themselves are not loaded for it.
	 *
	 * A failed read is a WP_Error, never 0: a count that cannot be read must not pass the 500-term guard. The read is not
	 * cached, so the count reflects the assignments made just before the call. A row that is not one row holding one
	 * digit-string count is also a failed read.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy name, already checked against the allowlist.
	 * @return int|\WP_Error
	 */
	public static function assigned_count( int $post_id, string $taxonomy ): int|\WP_Error {
		global $wpdb;

		$prepared = $wpdb->prepare(
			"SELECT /* steadhand:assigned_count */ COUNT(DISTINCT tt.term_id) AS total FROM {$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN {$wpdb->terms} AS t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND tt.taxonomy = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table names; the post ID and the taxonomy go through prepare().
			$post_id,
			$taxonomy
		);

		$rows = self::checked_rows( $prepared );
		$wpdb->flush();

		if ( null === $rows || 1 !== count( $rows ) || ! array_key_exists( 'total', $rows[0] ) || ! is_string( $rows[0]['total'] ) || 1 !== preg_match( '/^[0-9]+\z/', $rows[0]['total'] ) ) {
			return self::read_failed();
		}

		return (int) $rows[0]['total'];
	}

	/**
	 * The term IDs WordPress reports for a post in one taxonomy, ascending, with no repeats, and only once the stored rows say the
	 * same. This is the list the write is computed from, so Steadhand never writes from a set that core does not share.
	 *
	 * The object-term cache for the post is cleared first, and then two reads are made. The first is core's own,
	 * wp_get_object_terms() with fields => ids, which is what WordPress reports (and what it runs the filters on). The second is
	 * one checked direct query of the stored rows, joined to the terms table as core's read is, so an orphan term_taxonomy row
	 * with no term is not seen by either. The direct read is bounded at MAX_TERMS_PER_TAXONOMY + 1 rows; a read with more rows, a
	 * row that is not a term ID, or a read that did not run cleanly is a failed read.
	 *
	 * Refusals, both as WP_Error: a failed read of either kind, including an error that core's own read returns, is steadhand_error (500); a core list and a stored list that differ
	 * are steadhand_refused_terms_disagree (409). That covers a core read that failed (it returns an empty list) while rows exist,
	 * and a get_object_terms or wp_get_object_terms filter that hides or adds a term. Callers that need the count check it first
	 * with assigned_count().
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy name, already checked against the allowlist.
	 * @return int[]|\WP_Error
	 */
	public static function assigned_ids( int $post_id, string $taxonomy ): array|\WP_Error {
		global $wpdb;

		clean_object_term_cache( array( $post_id ), (string) get_post_type( $post_id ) );

		$core = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $core ) ) {
			// A filter's error keeps its own code and text: the caller gets Steadhand's generic failure, never the other code.
			return self::read_failed();
		}

		$prepared = $wpdb->prepare(
			"SELECT /* steadhand:assigned_terms */ tt.term_id FROM {$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN {$wpdb->terms} AS t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table names; the post ID, the taxonomy and the limit go through prepare().
			$post_id,
			$taxonomy,
			self::MAX_TERMS_PER_TAXONOMY + 1
		);

		$rows = self::checked_rows( $prepared );
		$wpdb->flush();

		if ( null === $rows || count( $rows ) > self::MAX_TERMS_PER_TAXONOMY ) {
			return self::read_failed();
		}

		$ids = array();
		foreach ( $rows as $row ) {
			// A row is one term ID: a digit string, from the term_id column, and never 0.
			if ( ! array_key_exists( 'term_id', $row ) || ! is_string( $row['term_id'] ) || 1 !== preg_match( '/^[1-9][0-9]*\z/', $row['term_id'] ) ) {
				return self::read_failed();
			}

			$ids[] = (int) $row['term_id'];
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $ids, SORT_NUMERIC );

		$reported = array_values( array_unique( array_map( 'intval', (array) $core ) ) );
		sort( $reported, SORT_NUMERIC );

		if ( $reported !== $ids ) {
			return self::disagree();
		}

		return $ids;
	}

	/**
	 * The error for a core list and a stored list that differ. Nothing has been written when it is returned: callers return it
	 * before any write, and the read-back after a write returns partial instead.
	 *
	 * @return \WP_Error
	 */
	private static function disagree(): \WP_Error {
		return new \WP_Error(
			'steadhand_refused_terms_disagree',
			__( "WordPress and the database do not agree about this post's terms, so Steadhand will not change them. Nothing was changed. Try again. Call steadhand-get-post-terms again before you send the change again. If it keeps happening, a plugin is changing the terms WordPress reports for this post, and a person must change them in WordPress.", 'steadhand' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Of the given term IDs, the ones with a stored term of the taxonomy: a term_taxonomy row with that taxonomy whose term row exists. One
	 * checked read for all of them, so a term that is cached but deleted from the database is not found. Callers refuse any ID not returned.
	 *
	 * @param int[]  $term_ids Term IDs, each a positive integer.
	 * @param string $taxonomy Taxonomy name, already checked against the allowlist.
	 * @return int[]|null The IDs that have a stored term, ascending; null when the read did not run cleanly.
	 */
	public static function stored_term_ids( array $term_ids, string $taxonomy ): ?array {
		global $wpdb;

		$term_ids = array_values( array_unique( array_map( 'intval', $term_ids ) ) );
		if ( array() === $term_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		$rows         = CheckedRead::rows(
			$wpdb->prepare(
				"SELECT /* steadhand:term_rows */ tt.term_id, tt.taxonomy FROM {$wpdb->term_taxonomy} AS tt INNER JOIN {$wpdb->terms} AS t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND tt.term_id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table names; the taxonomy and the IDs go through prepare().
				array_merge( array( $taxonomy ), $term_ids )
			)
		);
		if ( null === $rows ) {
			return null;
		}

		// The SQL compares the taxonomy case-insensitively under the database collation, so a row of 'Topic' matches 'topic'. The
		// taxonomy is therefore compared again here, exactly, as MenuRules::stored_links() does for its keys.
		$found = array();
		foreach ( $rows as $row ) {
			if ( ( $row['taxonomy'] ?? null ) !== $taxonomy ) {
				continue;
			}

			$found[] = (int) ( $row['term_id'] ?? 0 );
		}

		$found = array_values( array_unique( $found ) );
		sort( $found, SORT_NUMERIC );

		return $found;
	}

	/**
	 * The error for a term read that did not run cleanly. It is the generic error, so no database text is passed on.
	 *
	 * @return \WP_Error
	 */
	public static function read_failed(): \WP_Error {
		return new \WP_Error( 'steadhand_error', __( 'The ability failed to complete. Try again, or check the site error log.', 'steadhand' ), array( 'status' => 500 ) );
	}

	/**
	 * Runs a prepared read and returns its rows as associative arrays, or null when the read did not run cleanly. The statement is run
	 * with query() and the rows are read from last_result only after that succeeds. The check is needed because query() returns false
	 * on paths that set no error: a query filter that blanks the statement, a connection that is not ready, and a lost connection that
	 * cannot be re-opened. On those paths get_results() returns the rows of an earlier query, or an empty list, and would read as "no
	 * terms". So a read is clean only when query() did not return false, last_error is empty, and last_result is an array.
	 *
	 * @param mixed $prepared The statement from $wpdb->prepare(); null or '' is a failed read.
	 * @return array<int, array<string, mixed>>|null The rows, or null when the read did not run cleanly.
	 */
	private static function checked_rows( mixed $prepared ): ?array {
		global $wpdb;

		if ( ! is_string( $prepared ) || '' === $prepared ) {
			return null;
		}

		$wpdb->last_error = '';
		$ran              = $wpdb->query( $prepared ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The caller prepared the statement; query() is called here so that its return value and last_error can be checked before the rows are read.
		if ( false === $ran || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			return null;
		}

		return array_map( 'get_object_vars', $wpdb->last_result );
	}

	/**
	 * Plain-text description of a term, cut on a UTF-8 boundary.
	 *
	 * @param string $raw Description as stored.
	 */
	public static function description( string $raw ): string {
		return PostReader::cut_utf8( PostReader::plain_text( wp_strip_all_tags( $raw ) ), self::MAX_DESCRIPTION_BYTES );
	}
}
