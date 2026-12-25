<?php
/**
 * The media rule's parent condition when the parent cannot be read: the attachment is refused until the read succeeds (SPEC §14.1).
 *
 * A failed read is made with a query filter that blanks the marked statement, and a wrong row with one that rewrites it. Each
 * rewrite is removed by restore_reads() and tearDown(), so no test leaves a filter behind.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\MediaReader;

/**
 * Covers MediaReader::parent_permits() when the stored parent row cannot be read, and the same refusal through get-media.
 */
final class MediaParentFailedReadTest extends MediaToolTestCase {

	private const GET_TOOL = 'steadhand-get-media';

	/** The comment that marks the statement reading the parent row. */
	private const MARKER = 'steadhand:media_parent';

	/**
	 * The query filters this class adds, removed by restore_reads() and tearDown().
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	/**
	 * Removes the query filters and the rule filter each test may add.
	 */
	protected function tearDown(): void {
		$this->restore_reads();
		remove_all_filters( 'steadhand_allowed_post_types' );
		parent::tearDown();
	}

	/**
	 * Whether a statement reads one of these parents' rows: the marked statement of the parent read, or core's own read of the
	 * post by ID (WP_Post::get_instance(), "WHERE ID = n LIMIT 1"). Both are matched, because the code under test may use either.
	 *
	 * @param string $query      Statement.
	 * @param int[]  $parent_ids Parent IDs.
	 */
	private function reads_a_parent( string $query, array $parent_ids ): bool {
		if ( str_contains( $query, self::MARKER ) ) {
			return true;
		}

		foreach ( $parent_ids as $parent_id ) {
			if ( 1 === preg_match( '/WHERE ID = ' . (int) $parent_id . '\b/', $query ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Blanks every read of these parents' rows. query() then returns false, sets no error and leaves the result of the
	 * previous query in place.
	 *
	 * @param int ...$parent_ids Parent IDs.
	 */
	private function blank_parent_reads( int ...$parent_ids ): void {
		$hook = function ( $query ) use ( $parent_ids ) {
			return $this->reads_a_parent( (string) $query, $parent_ids ) ? '' : $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Replaces every read of this parent's row with the given statement.
	 *
	 * @param int    $parent_id Parent ID.
	 * @param string $sql       The statement to run instead.
	 */
	private function rewrite_parent_reads( int $parent_id, string $sql ): void {
		$hook = function ( $query ) use ( $parent_id, $sql ) {
			return $this->reads_a_parent( (string) $query, array( $parent_id ) ) ? $sql : $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Counts the statements that read the parent row, and lets them run.
	 *
	 * @param int $count Receives the number of statements, by reference.
	 */
	private function count_parent_reads( int &$count ): void {
		$hook = static function ( $query ) use ( &$count ) {
			if ( str_contains( (string) $query, self::MARKER ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Removes the query filters this class added, so reads are honest again.
	 */
	private function restore_reads(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();
	}

	/**
	 * Removes a post from the object cache, so the next read of its ID goes to the database.
	 *
	 * @param int $id Post ID.
	 */
	private function forget( int $id ): void {
		clean_post_cache( $id );
		wp_cache_delete( $id, 'posts' );
	}

	/**
	 * Stores a parent ID in an attachment's row, for a parent that no post has any more.
	 *
	 * @param int $id        Attachment ID.
	 * @param int $parent_id Parent ID to store.
	 */
	private function set_parent_directly( int $id, int $parent_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_parent' => $parent_id ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Stores a parent ID that no post has, which the API cannot do.
		$this->forget( $id );
	}

	/**
	 * Reads an attachment as the rule sees it.
	 *
	 * @param int $id Attachment ID.
	 */
	private function attachment( int $id ): \WP_Post {
		$post = get_post( $id );
		$this->assertInstanceOf( \WP_Post::class, $post, 'The attachment fixture must exist.' );

		return $post;
	}

	/**
	 * A published post of the secret type, which is registered with map_meta_cap off and so is not an allowed type.
	 */
	private function secret_post(): int {
		return $this->admin_post( array( 'post_type' => self::SECRET_TYPE ) );
	}

	/**
	 * A trashed published post.
	 */
	private function trashed_post(): int {
		$id = $this->admin_post( array( 'post_status' => 'publish' ) );
		wp_trash_post( $id );

		return $id;
	}

	/**
	 * Leaves a row of an allowed post in last_result, and caches the attachment, just before a parent read is blanked. Core's
	 * get_row() then returns that leftover row for a blanked read, so a read that trusted it would permit a trashed or disallowed
	 * parent. The attachment is cached first, so its own read does not replace the leftover.
	 *
	 * @param int $attachment Attachment ID.
	 */
	private function leave_an_allowed_row_before_the_blank( int $attachment ): void {
		global $wpdb;

		$this->attachment( $attachment );
		$allowed = $this->admin_post( array( 'post_status' => 'publish' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixture read that leaves one allowed post's row in last_result for the blanked read to return.
		$wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status FROM $wpdb->posts WHERE ID = %d", $allowed ), ARRAY_A );
	}

	/**
	 * Asserts that the rule refuses an attachment under this parent, through the rule method, the within-rule check and the
	 * per-object check for the agent.
	 *
	 * @param int    $attachment Attachment ID.
	 * @param string $label       Case name, for the failure messages.
	 */
	private function assert_refused( int $attachment, string $label ): void {
		$post = $this->attachment( $attachment );

		$this->assertFalse( MediaReader::parent_permits( $post ), "$label: parent_permits() must refuse." );
		$this->assertFalse( MediaReader::within_rule( $post ), "$label: within_rule() must refuse." );
		$this->assertNull( MediaReader::readable_attachment( $attachment ), "$label: readable_attachment() must refuse." );
	}

	/**
	 * Asserts that the rule permits an attachment under this parent.
	 *
	 * @param int    $attachment Attachment ID.
	 * @param string $label       Case name, for the failure messages.
	 */
	private function assert_permitted( int $attachment, string $label ): void {
		$post = $this->attachment( $attachment );

		$this->assertTrue( MediaReader::parent_permits( $post ), "$label: parent_permits() must permit." );
		$this->assertTrue( MediaReader::within_rule( $post ), "$label: within_rule() must permit." );
	}

	public function test_a_blanked_parent_read_refuses_a_healthy_allowed_parent_when_the_cache_is_empty(): void {
		$this->act_as_agent();
		$parent     = $this->admin_post( array( 'post_status' => 'publish' ) );
		$attachment = $this->plain( 'application/pdf', $parent );
		$this->forget( $parent );

		$this->leave_an_allowed_row_before_the_blank( $attachment );
		$this->blank_parent_reads( $parent );

		$this->assert_refused( $attachment, 'A healthy published parent whose read fails' );
	}

	public function test_a_blanked_parent_read_refuses_a_trashed_parent_when_the_cache_is_empty(): void {
		$this->act_as_agent();
		$parent     = $this->trashed_post();
		$attachment = $this->plain( 'application/pdf', $parent );
		$this->forget( $parent );

		$this->leave_an_allowed_row_before_the_blank( $attachment );
		$this->blank_parent_reads( $parent );

		$this->assert_refused( $attachment, 'A trashed parent whose read fails' );
	}

	public function test_a_blanked_parent_read_refuses_a_parent_of_a_disallowed_type_when_the_cache_is_empty(): void {
		$this->act_as_agent();
		$parent     = $this->secret_post();
		$attachment = $this->plain( 'application/pdf', $parent );
		$this->forget( $parent );

		$this->leave_an_allowed_row_before_the_blank( $attachment );
		$this->blank_parent_reads( $parent );

		$this->assert_refused( $attachment, 'A parent of a disallowed type whose read fails' );
	}

	public function test_a_refusal_made_by_a_failed_read_is_not_kept_after_the_filter_is_removed(): void {
		$this->act_as_agent();
		$healthy    = $this->admin_post( array( 'post_status' => 'publish' ) );
		$healthy_at = $this->plain( 'application/pdf', $healthy );
		$trashed    = $this->trashed_post();
		$trashed_at = $this->plain( 'application/pdf', $trashed );
		$this->forget( $healthy );
		$this->forget( $trashed );

		$this->leave_an_allowed_row_before_the_blank( $healthy_at );
		$this->blank_parent_reads( $healthy, $trashed );
		$this->assert_refused( $healthy_at, 'The healthy parent while the read fails' );
		$this->assert_refused( $trashed_at, 'The trashed parent while the read fails' );
		$this->restore_reads();

		$this->forget( $healthy );
		$this->forget( $trashed );
		$this->assert_permitted( $healthy_at, 'The healthy parent once the read works again' );
		$this->assert_refused( $trashed_at, 'The trashed parent once the read works again' );
	}

	public function test_a_parent_read_that_returns_another_allowed_post_is_refused(): void {
		$this->act_as_agent();
		$other      = $this->admin_post( array( 'post_status' => 'publish' ) );
		$trashed    = $this->trashed_post();
		$attachment = $this->plain( 'application/pdf', $trashed );
		$this->forget( $trashed );

		global $wpdb;
		$this->rewrite_parent_reads( $trashed, "SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE ID = {$other}" );

		$this->assert_refused( $attachment, 'A trashed parent whose read returns another allowed post' );
	}

	public function test_a_healthy_parent_whose_read_returns_another_allowed_post_is_refused(): void {
		$this->act_as_agent();
		$healthy    = $this->admin_post( array( 'post_status' => 'publish' ) );
		$other      = $this->admin_post( array( 'post_status' => 'publish' ) );
		$attachment = $this->plain( 'application/pdf', $healthy );
		$this->forget( $healthy );

		global $wpdb;
		$this->rewrite_parent_reads( $healthy, "SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE ID = {$other}" );

		$this->assert_refused( $attachment, 'A healthy parent whose read returns a different post' );
	}

	public function test_a_parent_read_that_returns_two_rows_is_refused(): void {
		$this->act_as_agent();
		$healthy    = $this->admin_post( array( 'post_status' => 'publish' ) );
		$other      = $this->admin_post( array( 'post_status' => 'publish' ) );
		$attachment = $this->plain( 'application/pdf', $healthy );
		$this->forget( $healthy );

		global $wpdb;
		$this->rewrite_parent_reads( $healthy, "SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE ID IN ({$healthy}, {$other})" );

		$this->assert_refused( $attachment, 'A parent read that returns two rows' );
	}

	public function test_controls_with_clean_reads_and_an_empty_cache_follow_the_rule(): void {
		$this->act_as_agent();
		$published = $this->admin_post( array( 'post_status' => 'publish' ) );
		$draft     = $this->admin_post( array( 'post_status' => 'draft' ) );
		$private   = $this->admin_post( array( 'post_status' => 'private' ) );
		$trashed   = $this->trashed_post();
		$secret    = $this->secret_post();
		$gone      = $this->admin_post();
		$orphan    = $this->plain( 'application/pdf', $gone );
		wp_delete_post( $gone, true );
		// Core may clear the parent of a deleted post's children, so the stored ID is put back after the delete.
		$this->set_parent_directly( $orphan, $gone );

		$unattached = $this->plain( 'application/pdf' );

		foreach ( array( $published, $draft, $private, $trashed, $secret, $gone ) as $id ) {
			$this->forget( $id );
		}

		$this->assert_permitted( $unattached, 'Parent 0' );
		$this->assert_permitted( $orphan, 'A parent that no longer exists' );
		$this->assert_permitted( $this->plain( 'application/pdf', $published ), 'A published parent' );
		$this->assert_permitted( $this->plain( 'application/pdf', $draft ), 'A draft parent' );
		$this->assert_permitted( $this->plain( 'application/pdf', $private ), 'A private parent' );
		$this->assert_refused( $this->plain( 'application/pdf', $trashed ), 'A trashed parent' );
		$this->assert_refused( $this->plain( 'application/pdf', $secret ), 'A parent of a disallowed type' );
	}

	public function test_a_cached_parent_is_read_from_its_stored_row_too(): void {
		$parent     = $this->admin_post( array( 'post_status' => 'publish' ) );
		$attachment = $this->plain( 'application/pdf', $parent );
		$post       = $this->attachment( $attachment );

		get_post( $parent ); // Puts the parent in the object cache.

		// A cached object is not trusted without the stored row, so a cached parent is read from its row as an uncached one is.
		$reads = 0;
		$this->count_parent_reads( $reads );
		$this->assertTrue( MediaReader::parent_permits( $post ) );
		$this->assertSame( 1, $reads, 'A cached parent is read once from its stored row.' );

		$this->forget( $parent );
		$this->assertTrue( MediaReader::parent_permits( $post ) );
		$this->assertSame( 2, $reads, 'A parent that is not cached is read once from the database.' );
	}

	public function test_a_cache_entry_under_the_parent_id_with_another_post_is_not_trusted(): void {
		$healthy    = $this->admin_post( array( 'post_status' => 'publish' ) );
		$trashed    = $this->trashed_post();
		$healthy_at = $this->plain( 'application/pdf', $healthy );
		$trashed_at = $this->plain( 'application/pdf', $trashed );

		// A healthy parent whose cache entry holds the trashed post, so the stored row must decide: the parent is healthy.
		$this->forget( $healthy );
		wp_cache_set( $healthy, get_post( $trashed ), 'posts' );
		$this->assertTrue( MediaReader::parent_permits( $this->attachment( $healthy_at ) ), 'The stored row of the healthy parent decides.' );

		// A trashed parent whose cache entry holds a healthy post: the stored row decides, so the parent is trashed.
		$this->forget( $trashed );
		wp_cache_set( $trashed, get_post( $healthy ), 'posts' );
		$this->assertFalse( MediaReader::parent_permits( $this->attachment( $trashed_at ) ), 'The stored row of the trashed parent decides.' );
	}

	public function test_get_media_refuses_an_attachment_of_a_trashed_parent_when_the_parent_read_fails(): void {
		$this->act_as_agent();
		$parent     = $this->trashed_post();
		$attachment = $this->plain( 'application/pdf', $parent );
		$this->forget( $parent );

		$this->leave_an_allowed_row_before_the_blank( $attachment );
		$this->blank_parent_reads( $parent );
		$result = $this->tool_result( self::GET_TOOL, array( 'id' => $attachment ) );
		$this->restore_reads();

		$this->assertSame( self::NOT_FOUND, $this->refusal_text( $result ) );
	}

	/**
	 * Leaves an empty result in last_result, which is what a read that is not checked would take for "no such parent".
	 */
	private function leave_an_empty_result(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A fixture read that leaves an empty result behind.
		$wpdb->get_results( "SELECT ID FROM $wpdb->posts WHERE 1 = 0" );
	}

	public function test_a_blanked_parent_read_after_an_empty_result_is_not_taken_for_a_missing_parent(): void {
		$parents = array(
			'trashed'         => $this->trashed_post(),
			'disallowed type' => $this->secret_post(),
		);
		foreach ( $parents as $label => $parent ) {
			$post = $this->attachment( $this->plain( 'application/pdf', $parent ) );
			$this->forget( $parent );

			$this->leave_an_empty_result();
			$this->blank_parent_reads( $parent );
			$permits = MediaReader::parent_permits( $post );
			$this->restore_reads();

			$this->assertFalse( $permits, "A $label parent whose read is blanked after an empty result must refuse." );
		}
	}

	public function test_a_parent_read_on_a_connection_that_is_not_ready_is_not_taken_for_a_missing_parent(): void {
		global $wpdb;

		$parents = array(
			'trashed'         => $this->trashed_post(),
			'disallowed type' => $this->secret_post(),
		);
		foreach ( $parents as $label => $parent ) {
			$post = $this->attachment( $this->plain( 'application/pdf', $parent ) );
			$this->forget( $parent );

			$this->leave_an_empty_result();
			$ready = $wpdb->ready;
			try {
				$wpdb->ready = false;
				$permits     = MediaReader::parent_permits( $post );
			} finally {
				$wpdb->ready = $ready;
			}

			$this->assertFalse( $permits, "A $label parent read on a connection that is not ready must refuse." );
		}
	}

	public function test_a_cached_object_with_only_the_parent_id_is_not_trusted(): void {
		$parent = $this->trashed_post();
		$post   = $this->attachment( $this->plain( 'application/pdf', $parent ) );

		$this->forget( $parent );
		wp_cache_set( $parent, (object) array( 'ID' => $parent ), 'posts' );

		$this->assertFalse( MediaReader::parent_permits( $post ), 'The stored row of the trashed parent decides.' );
	}
}
