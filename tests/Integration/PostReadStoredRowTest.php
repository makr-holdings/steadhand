<?php
/**
 * The read gates' check that a post object matches its stored row (FreshPost::confirmed(), SPEC §14.1).
 *
 * A leftover row can carry the ID of the post asked for and none of its other columns. WP_Post fills the missing columns with
 * class defaults (post_type 'post', post_status 'publish', post_author 0, post_parent 0), so such an object looks like a
 * published post. Each test first shows that the object really is the leftover, so a pass cannot come from another cause.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Closure;
use Steadhand\Abilities\MediaReader;
use Steadhand\Abilities\MenuReader;
use Steadhand\Abilities\PostReader;
use Steadhand\Capabilities;
use Steadhand\Pipeline\FreshPost;
use Steadhand\Pipeline\Pipeline;

/**
 * Every query filter this class adds is removed by clear_reads() and tearDown(), so later reads are honest again.
 */
final class PostReadStoredRowTest extends MediaToolTestCase {

	private const GET_POST    = 'steadhand-get-post';
	private const UPDATE_POST = 'steadhand-update-post';
	private const POST_CHECK  = 'steadhand:post_check';
	private const POST_ROW    = 'steadhand:post_row';
	private const NAV_TYPE    = 'wp_navigation';

	/**
	 * The query filters this class adds.
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	/**
	 * Removes the query filters this class added.
	 */
	protected function tearDown(): void {
		$this->clear_reads();

		parent::tearDown();
	}

	/**
	 * Removes the query filters this class added, so reads are honest again.
	 */
	private function clear_reads(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();
	}

	/**
	 * Blanks every statement that contains the marker: the query returns false and keeps the rows of the previous query.
	 *
	 * @param string $marker Text the statement contains.
	 */
	private function blank_statements_containing( string $marker ): void {
		$hook = static function ( $query ) use ( $marker ): string {
			return str_contains( (string) $query, $marker ) ? '' : (string) $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Replaces every statement that contains the marker with another statement.
	 *
	 * @param string $marker      Text the statement contains.
	 * @param string $replacement The statement to run instead.
	 */
	private function rewrite_statements_containing( string $marker, string $replacement ): void {
		$hook = static function ( $query ) use ( $marker, $replacement ): string {
			return str_contains( (string) $query, $marker ) ? $replacement : (string) $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Counts the statements that contain the marker. The statements still run.
	 *
	 * @param string $marker Text the statement contains.
	 * @param int    $count   Incremented for each matching statement.
	 * @return Closure The callback that removes the counter.
	 */
	private function count_statements_containing( string $marker, int &$count ): Closure {
		$hook = static function ( $query ) use ( $marker, &$count ): mixed {
			if ( str_contains( (string) $query, $marker ) ) {
				++$count;
			}

			return $query;
		};
		add_filter( 'query', $hook );

		return static function () use ( $hook ): void {
			remove_filter( 'query', $hook );
		};
	}

	/**
	 * Blanks every by-ID read of the post, and leaves a row holding only its ID as the last result. The blanked read returns that row,
	 * which is the leftover the write reproduction relies on. The statement that reads the ID alone does not match the pattern, so it
	 * does not blank itself.
	 *
	 * @param int $id Post ID.
	 */
	private function blank_by_id_reads_over_an_id_row( int $id ): void {
		global $wpdb;

		$pattern = '/WHERE ID = ' . $id . '(?!\d)/';
		$hook    = static function ( $query ) use ( $wpdb, $id, $pattern ): string {
			if ( 1 !== preg_match( $pattern, (string) $query ) ) {
				return (string) $query;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixture read that leaves a row of the ID alone as the last result, for the blanked read to return.
			$wpdb->get_results( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE ID IN (%d)", $id ) );

			return '';
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Lists the given posts with core's statement that reads their full rows blanked. Core then caches the ID-only rows of the
	 * listing's first statement under those IDs.
	 *
	 * @param int[] $ids Post IDs.
	 */
	private function list_with_the_full_row_read_blanked( array $ids ): void {
		global $wpdb;

		$this->blank_statements_containing( "SELECT {$wpdb->posts}.* FROM {$wpdb->posts} WHERE ID IN (" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's statement, matched on purpose.

		new \WP_Query(
			array(
				'post__in'               => $ids,
				'post_type'              => 'any',
				'post_status'            => array( 'publish', 'trash', 'inherit' ),
				'orderby'                => 'post__in',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
	}

	/**
	 * Caches a post object that carries only its ID, as a leftover row is cached.
	 *
	 * @param int $id Post ID.
	 */
	private function cache_id_only( int $id ): void {
		wp_cache_set( $id, new \WP_Post( (object) array( 'ID' => $id ) ), 'posts' );
	}

	/**
	 * Runs a check inside a real read call of steadhand/get-post, and returns what it reported.
	 *
	 * @param Closure $check Returns the value to report.
	 * @return mixed
	 */
	private function inside_call( Closure $check ): mixed {
		$result = ( new Pipeline( new SpyLogger() ) )->run( new NamedProbe( 'steadhand/get-post', $check, false ), array() );
		$this->assertIsArray( $result, 'The probe call must be allowed to run.' );

		return $result['answer'];
	}

	/**
	 * The ID of the post PostReader::readable_post() returns for the ID, inside a read call, or null.
	 *
	 * @param int $id Post ID.
	 */
	private function readable_post_id( int $id ): ?int {
		return $this->inside_call(
			static function () use ( $id ): ?int {
				$post = PostReader::readable_post( $id );

				return null === $post ? null : (int) $post->ID;
			}
		);
	}

	/**
	 * The ID, title and status of the post PostReader::readable_post() returns for the ID, inside a read call, or null.
	 *
	 * @param int $id Post ID.
	 * @return array{id: int, title: string, status: string}|null
	 */
	private function readable_post_fields( int $id ): ?array {
		return $this->inside_call(
			static function () use ( $id ): ?array {
				$post = PostReader::readable_post( $id );

				return null === $post ? null : array(
					'id'     => (int) $post->ID,
					'title'  => (string) $post->post_title,
					'status' => (string) $post->post_status,
				);
			}
		);
	}

	/**
	 * The ID of the attachment MediaReader::readable_attachment() returns for the ID, inside a read call, or null.
	 *
	 * @param int $id Attachment ID.
	 */
	private function readable_attachment_id( int $id ): ?int {
		return $this->inside_call(
			static function () use ( $id ): ?int {
				$post = MediaReader::readable_attachment( $id );

				return null === $post ? null : (int) $post->ID;
			}
		);
	}

	/**
	 * The stored title, content, status and author of a post, read straight from the table. Call it after clear_reads().
	 *
	 * @param int $id Post ID.
	 * @return array<string, string>
	 */
	private function stored_fields( int $id ): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table; an uncached read on purpose.
		$this->assertIsArray( $row, "Post $id must exist." );

		return array_intersect_key( $row, array_flip( array( 'post_title', 'post_content', 'post_status', 'post_author' ) ) );
	}

	/**
	 * Asserts that the post is cached as the ID-only leftover: the class defaults, so 'publish' and 'post'.
	 *
	 * @param int $id Post ID.
	 */
	private function assert_cached_as_an_id_only_object( int $id ): void {
		$cached = get_post( $id );
		$this->assertInstanceOf( \WP_Post::class, $cached );
		$this->assertSame( 'publish', $cached->post_status, 'The cached object must be the ID-only leftover, which has the default status.' );
		$this->assertSame( 'post', $cached->post_type, 'The cached object must be the ID-only leftover, which has the default type.' );
	}

	public function test_a_listing_that_caches_id_only_objects_does_not_make_a_trashed_post_or_an_attachment_readable(): void {
		$this->act_as_agent();
		$trashed    = $this->admin_post( array( 'post_status' => 'trash' ) );
		$attachment = $this->image();
		clean_post_cache( $trashed );
		clean_post_cache( $attachment );

		$this->list_with_the_full_row_read_blanked( array( $trashed, $attachment ) );
		$this->clear_reads();

		$this->assert_cached_as_an_id_only_object( $trashed );
		$this->assert_cached_as_an_id_only_object( $attachment );

		$this->assertNull( $this->readable_post_id( $trashed ), 'A trashed post cached as an ID-only object is refused.' );
		$this->assertNull( $this->readable_post_id( $attachment ), 'An attachment cached as an ID-only object is refused by readable_post().' );
		$this->assertSame( self::NOT_FOUND, $this->refusal_text( $this->tool_result( self::GET_POST, array( 'id' => $trashed ) ) ), 'get-post refuses the trashed post with the standard refusal.' );
	}

	public function test_a_listing_that_caches_an_id_only_object_of_a_readable_post_is_healed_by_the_check(): void {
		$this->act_as_agent();
		$readable = $this->admin_post( array( 'post_title' => 'READABLE-TITLE' ) );
		clean_post_cache( $readable );

		$this->list_with_the_full_row_read_blanked( array( $readable ) );
		$this->clear_reads();

		$cached = get_post( $readable );
		$this->assertSame( 0, (int) $cached->post_author, 'The cached object must be the ID-only leftover, with the default author.' );

		$fields = $this->readable_post_fields( $readable );
		$this->assertSame(
			array(
				'id'     => $readable,
				'title'  => 'READABLE-TITLE',
				'status' => 'publish',
			),
			$fields,
			'A readable post whose cached object is an ID-only leftover is returned once the check refreshes it, with its stored title.'
		);
	}

	public function test_a_partial_cached_trashed_post_is_refused_by_readable_post_and_get_post(): void {
		$this->act_as_agent();
		$trashed = $this->admin_post( array( 'post_status' => 'trash' ) );
		$this->cache_id_only( $trashed );

		$this->assertNull( $this->readable_post_id( $trashed ), 'A trashed post whose cached object is partial is refused.' );
		$this->assertSame( self::NOT_FOUND, $this->refusal_text( $this->tool_result( self::GET_POST, array( 'id' => $trashed ) ) ), 'get-post refuses it with the standard refusal.' );
	}

	public function test_a_partial_cached_post_of_a_disallowed_type_is_refused_by_readable_post(): void {
		$this->act_as_agent();
		$secret = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'private',
			)
		);
		$this->cache_id_only( $secret );

		$this->assertNull( $this->readable_post_id( $secret ), 'A post of a disallowed type whose cached object is partial is refused.' );
	}

	public function test_a_partial_cached_attachment_with_a_trashed_parent_is_refused_by_readable_attachment(): void {
		$this->act_as_agent();
		$parent     = $this->admin_post( array( 'post_status' => 'trash' ) );
		$attachment = $this->image( $parent );
		$this->cache_id_only( $attachment );

		$this->assertNull( $this->readable_attachment_id( $attachment ), 'An attachment of a trashed parent whose cached object is partial is refused.' );
	}

	public function test_a_cached_attachment_with_its_type_and_status_but_no_parent_is_refused_when_its_parent_is_trashed(): void {
		$this->act_as_agent();
		$parent     = $this->admin_post( array( 'post_status' => 'trash' ) );
		$attachment = $this->image( $parent );
		wp_cache_set(
			$attachment,
			new \WP_Post(
				(object) array(
					'ID'          => $attachment,
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
				)
			),
			'posts'
		);

		$this->assertNull( $this->readable_attachment_id( $attachment ), 'A cached attachment whose parent defaults to 0 is refused: the stored parent is trashed.' );
	}

	public function test_a_partial_cached_trashed_navigation_post_is_refused_by_block_navigation(): void {
		$trashed = self::factory()->post->create(
			array(
				'post_type'   => self::NAV_TYPE,
				'post_status' => 'trash',
				'post_author' => $this->admin_id(),
			)
		);
		$this->cache_id_only( $trashed );

		$this->assertNull( MenuReader::block_navigation( $trashed ), 'A trashed navigation post whose cached object is partial is refused.' );
	}

	public function test_a_cached_trashed_navigation_post_with_a_published_status_is_refused_by_block_navigation(): void {
		$trashed = self::factory()->post->create(
			array(
				'post_type'   => self::NAV_TYPE,
				'post_status' => 'trash',
				'post_author' => $this->admin_id(),
			)
		);
		wp_cache_set(
			$trashed,
			new \WP_Post(
				(object) array(
					'ID'          => $trashed,
					'post_type'   => self::NAV_TYPE,
					'post_status' => 'publish',
				)
			),
			'posts'
		);

		$this->assertNull( MenuReader::block_navigation( $trashed ), 'A cached navigation post that reads as published is refused: the stored status is trash.' );
	}

	public function test_a_partial_cached_draft_navigation_post_is_returned_with_its_stored_data(): void {
		$draft = self::factory()->post->create(
			array(
				'post_type'   => self::NAV_TYPE,
				'post_status' => 'draft',
				'post_author' => $this->admin_id(),
				'post_title'  => 'DRAFT-NAV-TITLE',
			)
		);
		$this->cache_id_only( $draft );

		$found = MenuReader::block_navigation( $draft );
		$this->assertInstanceOf( \WP_Post::class, $found, 'A draft navigation post is in the block statuses, so its stored row decides.' );
		$this->assertSame( 'DRAFT-NAV-TITLE', $found->post_title, 'The post returned carries its stored data.' );
	}

	public function test_a_partial_cached_healthy_post_is_returned_with_its_stored_data(): void {
		$this->act_as_agent();
		$readable = $this->admin_post( array( 'post_title' => 'HEALTHY-TITLE' ) );
		$this->cache_id_only( $readable );

		$this->assertSame(
			array(
				'id'     => $readable,
				'title'  => 'HEALTHY-TITLE',
				'status' => 'publish',
			),
			$this->readable_post_fields( $readable )
		);
	}

	public function test_a_cached_object_with_a_wrong_status_is_decided_by_the_stored_row(): void {
		$this->act_as_agent();
		$readable           = $this->admin_post();
		$wrong              = clone get_post( $readable );
		$wrong->post_status = 'trash';
		wp_cache_set( $readable, $wrong, 'posts' );

		$this->assertSame( $readable, $this->readable_post_id( $readable ), 'The stored status is published, so the post is readable whatever the cached status is.' );
	}

	public function test_a_cached_object_with_a_wrong_type_is_decided_by_the_stored_row(): void {
		$this->act_as_agent();
		$readable         = $this->admin_post();
		$wrong            = clone get_post( $readable );
		$wrong->post_type = self::SECRET_TYPE;
		wp_cache_set( $readable, $wrong, 'posts' );

		$this->assertSame( $readable, $this->readable_post_id( $readable ), 'The stored type is post, so the post is readable whatever the cached type is.' );
	}

	public function test_a_cached_attachment_with_a_wrong_parent_is_decided_by_the_stored_row(): void {
		$this->act_as_agent();
		$parent             = $this->admin_post( array( 'post_status' => 'trash' ) );
		$attachment         = $this->image();
		$wrong              = clone get_post( $attachment );
		$wrong->post_parent = $parent;
		wp_cache_set( $attachment, $wrong, 'posts' );

		$this->assertSame( $attachment, $this->readable_attachment_id( $attachment ), 'The stored parent is 0, so the attachment is readable whatever the cached parent is.' );
	}

	public function test_the_confirmation_read_blanked_refuses_a_healthy_post_until_it_is_restored(): void {
		$this->act_as_agent();
		$post       = $this->admin_post();
		$attachment = $this->image();
		get_post( $post );
		get_post( $attachment );

		$this->blank_statements_containing( self::POST_CHECK );
		$this->assertNull( $this->readable_post_id( $post ), 'readable_post() refuses a healthy post while the confirmation read fails.' );
		$this->assertNull( $this->readable_attachment_id( $attachment ), 'readable_attachment() refuses a healthy attachment while the confirmation read fails.' );
		$this->clear_reads();

		$this->assertSame( $post, $this->readable_post_id( $post ), 'readable_post() returns the post once the confirmation read works again.' );
		$this->assertSame( $attachment, $this->readable_attachment_id( $attachment ), 'readable_attachment() returns the attachment once the confirmation read works again.' );
	}

	public function test_the_whole_row_read_blanked_refuses_a_healthy_post_in_fresh_post_read_until_it_is_restored(): void {
		$post = $this->admin_post();
		get_post( $post );

		$this->blank_statements_containing( self::POST_ROW );
		$this->assertNull( FreshPost::read( $post ), 'FreshPost::read() refuses a healthy post while the whole-row read fails.' );
		$this->clear_reads();

		$found = FreshPost::read( $post );
		$this->assertInstanceOf( \WP_Post::class, $found, 'FreshPost::read() returns the post once the whole-row read works again.' );
		$this->assertSame( $post, (int) $found->ID );
	}

	public function test_the_block_navigation_check_is_refused_while_its_confirmation_read_is_blanked(): void {
		$nav = self::factory()->post->create(
			array(
				'post_type'   => self::NAV_TYPE,
				'post_status' => 'publish',
				'post_author' => $this->admin_id(),
			)
		);
		get_post( $nav );

		$this->blank_statements_containing( self::POST_CHECK );
		$this->assertNull( MenuReader::block_navigation( $nav ), 'block_navigation() refuses a healthy navigation post while the confirmation read fails.' );
		$this->clear_reads();

		$this->assertSame( $nav, (int) MenuReader::block_navigation( $nav )->ID, 'block_navigation() returns the navigation post once the confirmation read works again.' );
	}

	public function test_a_confirmation_read_returning_two_rows_refuses_the_post(): void {
		global $wpdb;

		$this->act_as_agent();
		$asked = $this->admin_post();
		$other = $this->admin_post();
		get_post( $asked );

		$this->rewrite_statements_containing( self::POST_CHECK, "SELECT /* steadhand:post_check */ ID, post_type, post_status, post_parent, post_author FROM $wpdb->posts WHERE ID IN ($asked, $other)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.
		$this->assertNull( $this->readable_post_id( $asked ), 'A confirmation read that returns two rows refuses the post asked for.' );
		$this->clear_reads();

		$this->assertSame( $asked, $this->readable_post_id( $asked ), 'Control: the post is readable on the honest read.' );
	}

	public function test_a_confirmation_read_returning_another_posts_row_refuses_the_post(): void {
		global $wpdb;

		$this->act_as_agent();
		$asked = $this->admin_post();
		$other = $this->admin_post();
		get_post( $asked );

		$this->rewrite_statements_containing( self::POST_CHECK, "SELECT /* steadhand:post_check */ ID, post_type, post_status, post_parent, post_author FROM $wpdb->posts WHERE ID = $other" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.
		$this->assertNull( $this->readable_post_id( $asked ), 'A confirmation read that returns another post\'s row refuses the post asked for.' );
		$this->clear_reads();

		$this->assertSame( $asked, $this->readable_post_id( $asked ), 'Control: the post is readable on the honest read.' );
	}

	public function test_a_whole_row_missing_a_column_refuses_the_post_in_fresh_post_read_only(): void {
		global $wpdb;

		$this->act_as_agent();
		$asked = $this->admin_post();
		get_post( $asked );

		$this->rewrite_statements_containing( self::POST_ROW, "SELECT /* steadhand:post_row */ ID, post_type, post_status, post_parent, post_author, post_title FROM $wpdb->posts WHERE ID = $asked" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.
		$this->assertNull( FreshPost::read( $asked ), 'A whole-row read that lacks columns refuses the post in FreshPost::read().' );
		$this->assertFalse( FreshPost::confirmed( get_post( $asked ), true ), 'A whole-row read that lacks columns does not confirm the post.' );
		$this->assertTrue( FreshPost::confirmed( get_post( $asked ) ), 'Control: the light check reads only the five columns it decides on, and confirms the post.' );
		$this->assertSame( $asked, $this->readable_post_id( $asked ), 'Control: readable_post() uses the light check, so it returns the post.' );
		$this->clear_reads();
	}

	public function test_a_confirmation_read_with_the_database_not_ready_refuses_the_post(): void {
		global $wpdb;

		$asked = $this->admin_post();
		$post  = get_post( $asked );

		$ready             = $wpdb->ready;
		$wpdb->last_result = array();
		$wpdb->ready       = false;
		try {
			$this->assertFalse( FreshPost::confirmed( $post ), 'With the database not ready, the post is refused on an empty result.' );
		} finally {
			$wpdb->ready = $ready;
		}

		// A leftover row of the same post, which a read that does not check would take for the answer.
		$wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status, post_parent, post_author FROM $wpdb->posts WHERE ID = %d", $asked ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A leftover row for the test.
		$wpdb->ready = false;
		try {
			$this->assertFalse( FreshPost::confirmed( $post ), 'With the database not ready, a leftover row of the same post does not confirm it.' );
		} finally {
			$wpdb->ready = $ready;
		}

		$this->assertTrue( FreshPost::confirmed( $post ), 'Control: the post is confirmed once the database is ready.' );
	}

	public function test_fresh_post_read_returns_null_for_a_post_whose_by_id_reads_are_blanked_over_an_id_row(): void {
		$post = $this->admin_post();

		wp_cache_delete( $post, 'posts' );
		$this->blank_by_id_reads_over_an_id_row( $post );
		$leftover = get_post( $post );
		$this->assertInstanceOf( \WP_Post::class, $leftover );
		$this->assertSame( 'publish', $leftover->post_status, 'With the by-ID reads blanked, get_post() must return the ID-only leftover.' );
		$this->clear_reads();

		$this->blank_by_id_reads_over_an_id_row( $post );
		$this->assertNull( FreshPost::read( $post ), 'A fresh read whose by-ID reads return the ID-only leftover is refused.' );
		$this->clear_reads();

		$this->assertSame( $post, (int) FreshPost::read( $post )->ID, 'Control: the fresh read returns the post on honest reads.' );
	}

	public function test_update_post_with_a_title_on_a_trashed_post_over_an_id_row_is_refused_and_writes_nothing(): void {
		$this->act_as_agent(
			array(
				Capabilities::WRITE_DRAFTS => true,
				Capabilities::PUBLISH      => true,
			)
		);
		$post = self::factory()->post->create(
			array(
				'post_author'  => get_current_user_id(),
				'post_status'  => 'trash',
				'post_title'   => 'STORED-TITLE',
				'post_content' => 'STORED-CONTENT',
			)
		);

		$before = $this->stored_fields( $post );

		$this->blank_by_id_reads_over_an_id_row( $post );
		$result = $this->tool_result(
			self::UPDATE_POST,
			array(
				'id'    => $post,
				'title' => 'AGENT-TITLE',
			)
		);
		$this->clear_reads();

		$this->assertTrue( $result['isError'], 'An update of a trashed post whose by-ID reads return the ID-only leftover is refused.' );
		$this->assertSame( 'steadhand_forbidden', $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->stored_fields( $post ), 'The stored row is unchanged.' );
	}

	public function test_with_the_object_cache_suspended_a_partial_object_is_refused_without_a_second_check(): void {
		$this->act_as_agent();
		$trashed = $this->admin_post( array( 'post_status' => 'trash' ) );
		$this->cache_id_only( $trashed );

		$count  = 0;
		$stop   = $this->count_statements_containing( self::POST_CHECK, $count );
		$answer = null;
		wp_suspend_cache_invalidation( true );
		try {
			$answer = $this->readable_post_id( $trashed );
		} finally {
			wp_suspend_cache_invalidation( false );
			$stop();
		}

		$this->assertNull( $answer, 'With the cache suspended, a partial object is refused.' );
		$this->assertSame( 1, $count, 'With the cache suspended there is one check and no retry.' );
		$this->assertSame( 'publish', get_post( $trashed )->post_status, 'The partial object is still cached: nothing was made fresh.' );
	}

	public function test_with_the_object_cache_suspended_a_healthy_cached_post_is_still_returned(): void {
		$this->act_as_agent();
		$readable = $this->admin_post();
		get_post( $readable );

		wp_suspend_cache_invalidation( true );
		try {
			$answer = $this->readable_post_id( $readable );
		} finally {
			wp_suspend_cache_invalidation( false );
		}

		$this->assertSame( $readable, $answer, 'Control: a cached post that matches its row needs no refresh, so it is returned while the cache is suspended.' );
	}

	public function test_readable_post_on_a_healthy_cached_post_runs_one_confirmation_statement(): void {
		$this->act_as_agent();
		$post = $this->admin_post();
		get_post( $post );

		$count = 0;
		$stop  = $this->count_statements_containing( self::POST_CHECK, $count );
		try {
			$answer = $this->readable_post_id( $post );
		} finally {
			$stop();
		}

		$this->assertSame( $post, $answer );
		$this->assertSame( 1, $count, 'readable_post() on a healthy cached post runs exactly one confirmation statement.' );
	}

	public function test_the_gates_return_the_right_post_on_clean_reads(): void {
		$this->act_as_agent();
		$post       = $this->admin_post( array( 'post_title' => 'CLEAN-TITLE' ) );
		$attachment = $this->image();
		$nav        = self::factory()->post->create(
			array(
				'post_type'   => self::NAV_TYPE,
				'post_status' => 'publish',
				'post_author' => $this->admin_id(),
			)
		);

		$this->assertSame( $post, $this->readable_post_id( $post ), 'Control: readable_post() on clean reads.' );
		$this->assertSame( $attachment, $this->readable_attachment_id( $attachment ), 'Control: readable_attachment() on clean reads.' );
		$this->assertSame( $nav, (int) MenuReader::block_navigation( $nav )->ID, 'Control: block_navigation() on clean reads.' );
		$this->assertSame( 'CLEAN-TITLE', FreshPost::read( $post )->post_title, 'Control: FreshPost::read() on clean reads.' );
	}
}
