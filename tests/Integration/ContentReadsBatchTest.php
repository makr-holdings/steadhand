<?php
/**
 * The second batch of read fixes: the media rule reads a parent from its stored row (a cached object does not decide), a failed
 * read of the attachment refuses it, the read back after a write is confirmed against its stored row, and the parent rule compares
 * a status the way list-media's SQL does.
 *
 * Each test first shows that the fixture is what it claims (the cached object is a default-valued one, the row really is trash),
 * so a pass cannot come from another cause. Every query filter this class adds is removed by tearDown().
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\CreatePost;
use Steadhand\Abilities\MediaReader;
use Steadhand\Abilities\RestorePost;
use Steadhand\Abilities\UndoChange;
use Steadhand\Abilities\SetFeaturedImage;
use Steadhand\Abilities\SetPostTerms;
use Steadhand\Abilities\TrashPost;
use Steadhand\Abilities\UpdatePost;
use Steadhand\Capabilities;
use Steadhand\Pipeline\FreshPost;

/**
 * Covers MediaReader::parent_permits() with cached parents, the media rule's failed attachment read, the read back of trash-post,
 * set-featured-image and set-post-terms, and the status comparison of the parent rule.
 */
final class ContentReadsBatchTest extends PostWriteTestCase {

	private const GET_MEDIA      = 'steadhand-get-media';
	private const LIST_MEDIA     = 'steadhand-list-media';
	private const TRASH_TOOL     = 'steadhand-trash-post';
	private const FEATURED_TOOL  = 'steadhand-set-featured-image';
	private const TERMS_TOOL     = 'steadhand-set-post-terms';
	private const UPDATE_TOOL    = 'steadhand-update-post';
	private const RESTORE_TOOL   = 'steadhand-restore-post';
	private const UNDO_TOOL      = 'steadhand-undo-change';
	private const POST_ROW       = 'steadhand:post_row';
	private const MEDIA_PARENT   = 'steadhand:media_parent';
	private const POST_CHECK     = 'steadhand:post_check';
	private const NOT_FOUND_TEXT = 'Not found, or this agent may not access it.';
	private const PARTIAL_CODE   = 'steadhand_update_partial';

	/**
	 * The query filters this class adds, removed by tearDown().
	 *
	 * @var callable[]
	 */
	private array $fault_hooks = array();

	/**
	 * Removes the query filters this class added, so later reads are honest again.
	 */
	protected function tearDown(): void {
		foreach ( $this->fault_hooks as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->fault_hooks = array();

		parent::tearDown();
	}

	/**
	 * Makes the object cache forget a post, so the next read of its ID goes to the database.
	 *
	 * @param int $id Post ID.
	 */
	private function forget( int $id ): void {
		clean_post_cache( $id );
		wp_cache_delete( $id, 'posts' );
	}

	/**
	 * A published post by the fixture administrator, with the given title when one is given.
	 *
	 * @param string $title Title, or '' for the default.
	 */
	private function published( string $title = '' ): int {
		if ( '' === $title ) {
			return $this->admin_post( array( 'post_status' => 'publish' ) );
		}

		return $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
	}

	/**
	 * A draft post by the fixture administrator, with the given title.
	 *
	 * @param string $title Title.
	 */
	private function draft( string $title ): int {
		return $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => $title,
			)
		);
	}

	/**
	 * A published post, moved to the trash.
	 */
	private function trashed(): int {
		$id = $this->published();
		wp_trash_post( $id );

		return $id;
	}

	/**
	 * An attachment with no file on disk, under the given parent. Its post_parent is the stored one.
	 *
	 * @param int    $parent_id Parent post ID, or 0.
	 * @param string $mime      MIME type.
	 */
	private function attachment( int $parent_id = 0, string $mime = 'application/pdf' ): int {
		$id = wp_insert_attachment(
			array(
				'post_title'     => 'Batch file',
				'post_mime_type' => $mime,
				'post_status'    => 'inherit',
				'post_parent'    => $parent_id,
			),
			false,
			0,
			true
		);
		$this->assertIsInt( $id, 'The attachment fixture must be created.' );
		if ( str_starts_with( $mime, 'image/' ) ) {
			// wp_attachment_is_image() reads the stored file name, so one is stored; no file is written.
			update_post_meta( $id, '_wp_attached_file', '2026/12/batch-image.jpg' );
		}

		return $id;
	}

	/**
	 * Writes one column of a post row directly, without touching the object cache, as another request would.
	 *
	 * @param int    $id     Post ID.
	 * @param string $column Column name from a fixed list in the callers.
	 * @param string $value  Value.
	 */
	private function store_directly( int $id, string $column, string $value ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( $column => $value ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Changes a row without the cache, as another request would.
	}

	/**
	 * Blanks every statement that carries the marker and reads the given post's row. Other statements run.
	 *
	 * @param string $marker  Text of the Steadhand comment on the statement.
	 * @param int    $post_id Post ID the statement reads.
	 */
	private function blank_reads_of( string $marker, int $post_id ): void {
		$pattern = '/WHERE ID = ' . $post_id . '(?!\d)/';
		$hook    = static function ( $query ) use ( $marker, $pattern ): string {
			$query = (string) $query;

			return str_contains( $query, $marker ) && 1 === preg_match( $pattern, $query ) ? '' : $query;
		};
		add_filter( 'query', $hook );
		$this->fault_hooks[] = $hook;
	}

	/**
	 * Whether the innermost FreshPost::confirmed_post() call is made by the given method of the given class, per the call stack.
	 *
	 * @param string $owner  Class that makes the read back.
	 * @param string $method Method of that class.
	 */
	private static function called_from( string $owner, string $method ): bool {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
		foreach ( $frames as $index => $frame ) {
			if ( FreshPost::class === ( $frame['class'] ?? '' ) && 'confirmed_post' === ( $frame['function'] ?? '' ) ) {
				$caller = $frames[ $index + 1 ] ?? array();

				$caller_class  = $caller['class'] ?? '';
				$caller_method = $caller['function'] ?? '';

				return $caller_class === $owner && $caller_method === $method;
			}
		}

		return false;
	}

	/**
	 * Makes the read back of an ability fail: the statement that reads the post's stored row is blanked, but only when it is the
	 * confirmation made by $owner::$method (the read back for the result). The write, its own check and every other read run normally.
	 *
	 * @param string $owner  Class that makes the read back.
	 * @param string $method Method of that class that makes it: output(), or execute() where the ability has no output() method.
	 */
	private function fail_the_read_back_of( string $owner, string $method ): void {
		$hook = static function ( $query ) use ( $owner, $method ): string {
			$query = (string) $query;

			return str_contains( $query, self::POST_ROW ) && self::called_from( $owner, $method ) ? '' : $query;
		};
		add_filter( 'query', $hook );
		$this->fault_hooks[] = $hook;
	}

	/**
	 * Makes the read back of an ability return another post's stored row, only for the confirmation made by $owner::$method.
	 *
	 * @param string $owner  Class that makes the read back.
	 * @param string $method Method of that class that makes it.
	 * @param int    $other  Post whose row is returned instead.
	 */
	private function read_back_returns_the_row_of( string $owner, string $method, int $other ): void {
		global $wpdb;

		$hook = static function ( $query ) use ( $owner, $method, $other, $wpdb ): string {
			$query = (string) $query;
			if ( ! str_contains( $query, self::POST_ROW ) || ! self::called_from( $owner, $method ) ) {
				return $query;
			}

			return "SELECT /* steadhand:post_row */ * FROM {$wpdb->posts} WHERE ID = {$other}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name; $other is an int.
		};
		add_filter( 'query', $hook );
		$this->fault_hooks[] = $hook;
	}

	/**
	 * Stops the query filters this class added, so the reads that follow are honest.
	 */
	private function clear_faults(): void {
		foreach ( $this->fault_hooks as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->fault_hooks = array();
	}

	/**
	 * The thumbnail ID stored for a post, read straight from the meta table.
	 *
	 * @param int $post_id Post ID.
	 */
	private function stored_thumbnail( int $post_id ): int {
		global $wpdb;

		$meta = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the stored thumbnail, not the cache.
			$wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_thumbnail_id'", $post_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
		);

		return (int) $meta;
	}

	/**
	 * The term IDs stored for a post in one taxonomy, read straight from the term relationship table.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return int[]
	 */
	private function stored_term_ids( int $post_id, string $taxonomy ): array {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the stored relationships, not the cache.
			$wpdb->prepare(
				"SELECT tt.term_id FROM {$wpdb->term_relationships} AS tr INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table names.
				$post_id,
				$taxonomy
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * A term of the given taxonomy, by the fixture factory.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $name     Name.
	 */
	private function term( string $taxonomy, string $name ): int {
		return (int) self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
			)
		);
	}

	/**
	 * Asserts that a tool result is the read-back partial error: an error with the partial code, and none of the other post's data.
	 *
	 * @param array<string, mixed> $result Tool result.
	 * @param string               $other  Text that must not appear (the other post's title).
	 */
	private function assert_partial( array $result, string $other ): void {
		$this->assertSame( self::PARTIAL_CODE, $this->refusal_code( $result ) );
		$this->assertStringNotContainsString( $other, $this->refusal_text( $result ) );
	}

	public function test_a_default_valued_object_under_a_trashed_parent_does_not_permit_the_attachment(): void {
		$parent     = $this->trashed();
		$attachment = $this->attachment( $parent );
		$post       = get_post( $attachment );
		$this->forget( $parent );

		// The fixture: an object with only the ID, which WP_Post fills with type post and status publish.
		wp_cache_set( $parent, new \WP_Post( (object) array( 'ID' => $parent ) ), 'posts' );
		$this->assertSame( 'publish', get_post( $parent )->post_status, 'The fixture must hold the default-valued object.' );

		$this->assertFalse( MediaReader::parent_permits( $post ), 'The stored row of the trashed parent decides, not the cached default.' );
		$this->assertFalse( MediaReader::within_rule( $post ) );

		$this->act_as_agent( array( 'steadhand_media' => true ) );
		$result = $this->tool_result( self::GET_MEDIA, array( 'id' => $attachment ) );
		$this->assertSame( self::NOT_FOUND_TEXT, $this->refusal_text( $result ), 'get-media must refuse the attachment of a trashed parent.' );

		$this->forget( $parent );
	}

	public function test_a_healthy_cached_parent_still_permits_its_attachment(): void {
		$parent     = $this->published();
		$attachment = $this->attachment( $parent );
		$post       = get_post( $attachment );

		get_post( $parent ); // Puts the parent in the object cache, where it matches its row.
		$this->assertTrue( MediaReader::parent_permits( $post ), 'A cached parent that matches its row is permitted.' );
		$this->assertTrue( MediaReader::within_rule( $post ) );
	}

	public function test_a_cached_trashed_object_whose_row_is_published_is_decided_by_the_row(): void {
		$parent     = $this->trashed();
		$attachment = $this->attachment( $parent );
		$post       = get_post( $attachment );
		$this->forget( $parent );

		get_post( $parent ); // Caches the trashed post.
		$this->store_directly( $parent, 'post_status', 'publish' );
		$this->assertSame( 'trash', get_post( $parent )->post_status, 'The fixture: the cached object still says trash.' );

		$this->assertTrue( MediaReader::parent_permits( $post ), 'The stored row says publish, so the parent is permitted.' );

		$this->forget( $parent );
	}

	public function test_a_cached_parent_whose_stored_row_cannot_be_read_refuses_the_attachment(): void {
		$parent     = $this->published();
		$attachment = $this->attachment( $parent );
		$post       = get_post( $attachment );

		get_post( $parent ); // A healthy object in the cache.
		$this->blank_reads_of( self::MEDIA_PARENT, $parent );

		$this->assertFalse( MediaReader::parent_permits( $post ), 'A parent whose row cannot be read refuses the attachment, even when cached.' );

		$this->clear_faults();
		$this->assertTrue( MediaReader::parent_permits( $post ), 'Control: with the row readable again, the parent is permitted.' );
	}

	public function test_an_attachment_whose_own_read_fails_is_refused_by_set_featured_image_and_nothing_is_written(): void {
		$this->act_as_agent( array( 'steadhand_media' => true ) );
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		$media = $this->attachment( 0, 'image/jpeg' );

		// The attachment's own rows cannot be read, so FreshPost::read() gives null and fresh_parent_ids() gives no parent.
		$this->blank_reads_of( self::POST_ROW, $media );
		$this->blank_reads_of( self::POST_CHECK, $media );
		$this->assertSame( array(), MediaReader::fresh_parent_ids( $media ), 'The fixture: no parent is made fresh for this attachment.' );

		$args   = array(
			'id'       => $post,
			'media_id' => $media,
		);
		$result = $this->tool_result( self::FEATURED_TOOL, $args );
		$this->clear_faults();

		$this->assertTrue( $result['isError'] );
		$this->assertSame( self::NOT_FOUND_TEXT, $this->refusal_text( $result ) );
		$this->assertSame( 0, $this->stored_thumbnail( $post ), 'Nothing is written when the attachment cannot be read.' );
	}

	public function test_control_set_featured_image_with_clean_reads_sets_the_image(): void {
		$this->act_as_agent( array( 'steadhand_media' => true ) );
		$post  = $this->draft( 'Batch control image target' );
		$media = $this->attachment( 0, 'image/jpeg' );

		$args   = array(
			'id'       => $post,
			'media_id' => $media,
		);
		$output = $this->output_of( self::FEATURED_TOOL, $args );

		$this->assertTrue( $output['changed'] );
		$this->assertSame( $media, $this->stored_thumbnail( $post ) );
	}

	public function test_trash_post_reports_a_partial_result_when_the_read_back_fails_and_the_trash_is_stored(): void {
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post = $this->draft( 'Batch trash target' );

		$this->fail_the_read_back_of( TrashPost::class, 'output' );
		$result = $this->tool_result( self::TRASH_TOOL, array( 'id' => $post ) );
		$this->clear_faults();

		$this->assert_partial( $result, 'Batch trash target' );
		$this->assertSame( 'trash', $this->row( $post )['post_status'], 'The trash is stored, even though the result is partial.' );
	}

	public function test_trash_post_never_reports_another_posts_title_when_the_read_back_returns_its_row(): void {
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post  = $this->draft( 'Batch trash target' );
		$other = $this->published( 'Batch other title' );

		$this->read_back_returns_the_row_of( TrashPost::class, 'output', $other );
		$result = $this->tool_result( self::TRASH_TOOL, array( 'id' => $post ) );
		$this->clear_faults();

		$this->assert_partial( $result, 'Batch other title' );
		$this->assertSame( 'trash', $this->row( $post )['post_status'] );
	}

	public function test_set_featured_image_reports_a_partial_result_when_the_read_back_fails_and_the_image_is_stored(): void {
		$this->act_as_agent( array( 'steadhand_media' => true ) );
		$post  = $this->draft( 'Batch image target' );
		$media = $this->attachment( 0, 'image/jpeg' );

		$this->fail_the_read_back_of( SetFeaturedImage::class, 'output' );
		$args   = array(
			'id'       => $post,
			'media_id' => $media,
		);
		$result = $this->tool_result( self::FEATURED_TOOL, $args );
		$this->clear_faults();

		$this->assert_partial( $result, 'Batch image target' );
		$this->assertSame( $media, $this->stored_thumbnail( $post ), 'The image is stored, even though the result is partial.' );
	}

	public function test_set_post_terms_reports_a_partial_result_when_the_read_back_fails_and_the_terms_are_stored(): void {
		$this->act_as_agent();
		$post = $this->draft( 'Batch terms target' );
		$cat  = $this->term( 'category', 'Batch category' );

		$this->fail_the_read_back_of( SetPostTerms::class, 'execute' );
		$args   = array(
			'id'       => $post,
			'taxonomy' => 'category',
			'terms'    => array( $cat ),
		);
		$result = $this->tool_result( self::TERMS_TOOL, $args );
		$this->clear_faults();

		$this->assert_partial( $result, 'Batch terms target' );
		$this->assertSame( array( $cat ), $this->stored_term_ids( $post, 'category' ), 'The terms are stored, even though the result is partial.' );
	}

	public function test_update_post_reports_a_partial_result_when_the_read_back_fails_and_the_title_is_stored(): void {
		$this->act_as_agent();
		$post = $this->draft( 'Batch update target' );

		// Only the reads after the write are made to fail: the stored row read before the write is confirmed, and a row that
		// cannot be confirmed before the write is refused, not changed (see test_an_update_whose_stored_row_cannot_be_read...).
		$seen = 0;
		$hook = static function ( $query ) use ( &$seen ): string {
			$query = (string) $query;
			if ( ! str_contains( $query, self::POST_ROW ) || ! self::called_from( UpdatePost::class, 'execute' ) ) {
				return $query;
			}

			++$seen;

			return $seen > 1 ? '' : $query;
		};
		add_filter( 'query', $hook );
		$this->fault_hooks[] = $hook;

		$args   = array(
			'id'    => $post,
			'title' => 'Batch updated title',
		);
		$result = $this->tool_result( self::UPDATE_TOOL, $args );
		$this->clear_faults();

		$this->assertSame( 'steadhand_update_partial', $this->refusal_code( $result ) );
		$this->assertSame( 'Batch updated title', $this->row( $post )['post_title'], 'The title is stored, even though the result is partial.' );
	}

	public function test_create_post_reports_a_partial_result_naming_the_new_post_when_the_read_back_fails(): void {
		global $wpdb;

		$agent = $this->act_as_agent( array( Capabilities::WRITE_DRAFTS => true ) );

		$this->fail_the_read_back_of( CreatePost::class, 'execute' );
		$result = $this->tool_result( 'steadhand-create-post', array( 'title' => 'Batch created title' ) );
		$this->clear_faults();

		$this->assertSame( 'steadhand_update_partial', $this->refusal_code( $result ), 'A created post whose read back fails is a partial result, not a failed create.' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core table name; reads the stored rows, not the cache.
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", 'Batch created title' ) ) );
		$this->assertCount( 1, $ids, 'The post is stored, once.' );
		$this->assertStringContainsString( (string) $ids[0], $this->refusal_text( $result ), 'The message names the new post ID.' );

		$row = $this->latest_row( $agent );
		$this->assertSame( $ids[0], (int) $row['object_id'], 'The change log names the new post, not 0.' );
	}

	public function test_restore_post_reports_a_partial_result_when_the_read_back_fails_and_the_restore_is_stored(): void {
		$this->act_as_agent( array( Capabilities::TRASH => true ) );
		$post = $this->draft( 'Batch restore target' );
		$this->assertFalse( $this->tool_result( self::TRASH_TOOL, array( 'id' => $post ) )['isError'], 'The fixture: the agent trashes its draft.' );
		$this->assertSame( 'trash', $this->row( $post )['post_status'] );

		$this->fail_the_read_back_of( RestorePost::class, 'output' );
		$result = $this->tool_result( self::RESTORE_TOOL, array( 'id' => $post ) );
		$this->clear_faults();

		$this->assert_partial( $result, 'Batch restore target' );
		$this->assertSame( 'draft', $this->row( $post )['post_status'], 'The restore is stored, even though the result is partial.' );
	}

	public function test_undo_of_set_post_terms_reports_a_partial_result_when_the_read_back_fails_and_the_undo_is_stored(): void {
		$agent = $this->act_as_agent();
		$post  = $this->draft( 'Batch undo target' );
		$cat   = $this->term( 'category', 'Batch undo category' );

		$before = $this->stored_term_ids( $post, 'category' );

		$args = array(
			'id'       => $post,
			'taxonomy' => 'category',
			'terms'    => array( $cat ),
		);
		$this->output_of( self::TERMS_TOOL, $args );
		$entry = (int) $this->latest_row( $agent )['id'];
		$this->assertSame( array( $cat ), $this->stored_term_ids( $post, 'category' ), 'The fixture: the terms were set.' );

		$this->fail_the_read_back_of( UndoChange::class, 'restore_terms' );
		$result = $this->tool_result( self::UNDO_TOOL, array( 'id' => $entry ) );
		$this->clear_faults();

		$this->assert_partial( $result, 'Batch undo target' );
		$this->assertSame( $before, $this->stored_term_ids( $post, 'category' ), 'The undo is stored, even though the result is partial.' );
	}

	public function test_control_the_read_backs_with_clean_reads_report_the_posts_own_data(): void {
		$this->act_as_agent(
			array(
				Capabilities::TRASH => true,
				'steadhand_media'   => true,
			)
		);
		$post  = $this->draft( 'Batch control target' );
		$media = $this->attachment( 0, 'image/jpeg' );
		$cat   = $this->term( 'category', 'Batch control category' );

		$featured_args = array(
			'id'       => $post,
			'media_id' => $media,
		);
		$featured      = $this->output_of( self::FEATURED_TOOL, $featured_args );
		$this->assertTrue( $featured['changed'] );

		$terms_args = array(
			'id'       => $post,
			'taxonomy' => 'category',
			'terms'    => array( $cat ),
		);
		$terms      = $this->output_of( self::TERMS_TOOL, $terms_args );
		$this->assertTrue( $terms['changed'] );

		$trashed = $this->output_of( self::TRASH_TOOL, array( 'id' => $post ) );
		$this->assertSame( 'Batch control target', $trashed['title'] );
		$this->assertSame( 'trash', $trashed['status'] );
	}

	public function test_a_parent_stored_as_trash_in_capitals_is_refused_by_the_rule_and_by_list_media(): void {
		$parent     = $this->published();
		$attachment = $this->attachment( $parent );
		$control    = $this->attachment( $this->published() );

		$this->store_directly( $parent, 'post_status', 'Trash' );
		$this->forget( $parent );
		$post = get_post( $attachment );

		$this->assertFalse( MediaReader::parent_permits( $post ), 'A parent stored as "Trash" is in the trash, as list-media\'s SQL reads it.' );

		$this->act_as_agent( array( 'steadhand_media' => true ) );
		$ids = array_column( $this->output_of( self::LIST_MEDIA, array() )['items'], 'id' );
		$this->assertContains( $control, $ids, 'Control: an attachment under a published parent is listed.' );
		$this->assertNotContains( $attachment, $ids, 'list-media must not list the attachment of a parent stored as "Trash".' );

		$this->forget( $parent );
	}
}
