<?php
/**
 * The batched confirmation of list rows (FreshPost::with_rows(), SPEC §14.1): same decisions and output, fewer statements.
 *
 * Each equivalence test runs the same call twice, with the batch switched off through reflection and then on, and compares the two. A
 * statement is counted by a query filter on its marker comment. The "fault" tests first show that the fault really happened (a counter
 * on the blanked statement), so a pass cannot come from another cause.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\MediaReader;
use Steadhand\Admin\LogScreen;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Pipeline\FreshPost;
use Steadhand\Pipeline\Pipeline;
use Steadhand\Plugin;

/**
 * Every query filter this class adds is removed in tearDown(), and the batch switch is put back on.
 */
final class BatchedConfirmationTest extends MediaToolTestCase {

	use InsideCall;
	use LogRows;

	private const LIST_POSTS = 'steadhand-list-posts';
	private const LIST_MEDIA = 'steadhand-list-media';

	// Statement markers: the comments in the SQL, closed with their star-slash. The closing part keeps steadhand:post_rows apart from steadhand:post_row.
	private const BATCH     = 'steadhand:post_rows */';
	private const WHOLE_ROW = 'steadhand:post_row */';
	private const LIGHT_ROW = 'steadhand:post_check */';

	/**
	 * Measured upper bounds on statements (see the tests below). Each has headroom over the measured count.
	 */
	private const LIST_POSTS_50_BOUND = 10;
	private const LIST_MEDIA_50_BOUND = 10;
	private const CHANGE_LOG_20_BOUND = 14;

	/**
	 * The query filters this class adds.
	 *
	 * @var callable[]
	 */
	private array $hooks = array();

	/**
	 * Removes the query filters, and turns the batch back on.
	 */
	protected function tearDown(): void {
		foreach ( $this->hooks as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->hooks = array();
		$this->set_batching( true );

		parent::tearDown();
	}

	/**
	 * Turns the batch on or off, through reflection on FreshPost's private switch.
	 *
	 * @param bool $on Whether with_rows() batches.
	 */
	private function set_batching( bool $on ): void {
		$property = new \ReflectionProperty( FreshPost::class, 'batching' );
		$property->setValue( null, $on );
	}

	/**
	 * Counts the statements that contain the marker, into $count.
	 *
	 * @param string $marker Text the statement contains.
	 * @param int    $count  Incremented for each matching statement.
	 */
	private function count_statements( string $marker, int &$count ): void {
		$hook = static function ( $query ) use ( $marker, &$count ): mixed {
			if ( str_contains( (string) $query, $marker ) ) {
				++$count;
			}

			return $query;
		};
		add_filter( 'query', $hook );
		$this->hooks[] = $hook;
	}

	/**
	 * Blanks every statement that contains the marker: the query returns '' and the read fails.
	 *
	 * @param string $marker Text the statement contains.
	 */
	private function blank_statements( string $marker ): void {
		$hook = static function ( $query ) use ( $marker ): string {
			return str_contains( (string) $query, $marker ) ? '' : (string) $query;
		};
		add_filter( 'query', $hook );
		$this->hooks[] = $hook;
	}

	/**
	 * The list-posts arguments that the equivalence and count tests share: every status the agent may list, one page of 50.
	 *
	 * @return array<string, mixed>
	 */
	private function listing(): array {
		return array(
			'status'   => array( 'publish', 'draft', 'private', 'pending' ),
			'per_page' => 50,
		);
	}

	/**
	 * Returns the number of statements a call runs, counted from $wpdb->num_queries. The caller sets the batch switch first.
	 *
	 * @param callable $work The call.
	 */
	private function statements( callable $work ): int {
		global $wpdb;

		$before = $wpdb->num_queries;
		$work();

		return $wpdb->num_queries - $before;
	}

	/**
	 * Output of a list tool with the batch off and then on, as a pair.
	 *
	 * @param string               $tool Tool name.
	 * @param array<string, mixed> $args Tool arguments.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function output_off_and_on( string $tool, array $args ): array {
		$this->set_batching( false );
		$off = $this->output( $tool, $args );

		$this->set_batching( true );
		$on = $this->output( $tool, $args );

		return array( $off, $on );
	}

	/**
	 * A varied set of posts for list-posts: each status, another author, a password, a page and a post of a type that is not allowed.
	 *
	 * @return int[]
	 */
	private function post_fixture(): array {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );

		return array(
			$this->admin_post(
				array(
					'post_status' => 'publish',
					'post_title'  => 'Published one',
				)
			),
			$this->admin_post(
				array(
					'post_status' => 'draft',
					'post_title'  => 'Draft one',
				)
			),
			$this->admin_post(
				array(
					'post_status' => 'private',
					'post_title'  => 'Private one',
				)
			),
			$this->admin_post(
				array(
					'post_status' => 'pending',
					'post_title'  => 'Pending one',
				)
			),
			$this->admin_post(
				array(
					'post_status' => 'trash',
					'post_title'  => 'Trashed one',
				)
			),
			$this->admin_post(
				array(
					'post_status'   => 'publish',
					'post_password' => 'open sesame',
					'post_title'    => 'Protected one',
				)
			),
			$this->admin_post(
				array(
					'post_author' => $other,
					'post_status' => 'draft',
					'post_title'  => 'Other author draft',
				)
			),
			$this->admin_post(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'post_title'  => 'A page',
				)
			),
			$this->admin_post(
				array(
					'post_type'   => self::SECRET_TYPE,
					'post_status' => 'publish',
					'post_title'  => 'Secret type',
				)
			),
		);
	}

	/**
	 * Attachments for list-media: an allowed parent, a draft parent, a trashed parent, a parent of a type that is not allowed, a parent
	 * that does not exist, and an unattached file.
	 *
	 * @return int[]
	 */
	private function media_fixture(): array {
		$open    = $this->admin_post( array( 'post_status' => 'publish' ) );
		$draft   = $this->admin_post( array( 'post_status' => 'draft' ) );
		$trashed = $this->admin_post( array( 'post_status' => 'trash' ) );
		$secret  = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);

		return array(
			$this->plain( 'application/pdf', $open ),
			$this->plain( 'application/pdf', $draft ),
			$this->plain( 'application/pdf', $trashed ),
			$this->plain( 'application/pdf', $secret ),
			$this->plain( 'application/pdf', 987654 ),
			$this->plain( 'application/pdf', 0 ),
			$this->image( $open ),
		);
	}

	/**
	 * Inserts one change-log row with the fields of a successful post read, changed by $fields.
	 *
	 * @param array<string, mixed> $fields Row fields that override the defaults.
	 */
	private function log_row( array $fields ): int {
		return $this->insert_row(
			array_merge(
				array(
					'user_id'     => $this->admin_id(),
					'agent_label' => 'Editor bot',
					'ability'     => 'steadhand/get-post',
					'object_type' => 'post',
					'object_id'   => 0,
					'result'      => Entry::RESULT_OK,
					'message'     => 'Read a post',
				),
				$fields
			)
		);
	}

	/**
	 * A cached copy of a post, with one field changed, as another request could leave it.
	 *
	 * @param int                  $id     Post ID.
	 * @param array<string, mixed> $fields Fields to change.
	 */
	private function cache_stale( int $id, array $fields ): void {
		$stale = clone get_post( $id );
		foreach ( $fields as $field => $value ) {
			$stale->{$field} = $value;
		}
		wp_cache_set( $id, $stale, 'posts' );
	}

	public function test_list_posts_output_is_identical_with_and_without_the_batch(): void {
		$this->post_fixture();
		$this->act_as_agent();

		list( $off, $on ) = $this->output_off_and_on( self::LIST_POSTS, $this->listing() );

		$this->assertNotEmpty( $off['items'] );
		$this->assertSame( $off, $on );
	}

	public function test_list_media_output_is_identical_with_and_without_the_batch(): void {
		$this->media_fixture();
		$this->act_as_agent();

		list( $off, $on ) = $this->output_off_and_on( self::LIST_MEDIA, array( 'per_page' => 50 ) );

		$this->assertNotEmpty( $off['items'], 'The allowed-parent attachments must be listed.' );
		// Listed: the allowed parent, the draft parent, the missing parent, the unattached file and the image. Refused: the trashed and secret parents.
		$this->assertCount( 5, $off['items'], 'The refused parents must be left out of the list.' );
		$this->assertSame( $off, $on );
	}

	public function test_a_stale_cached_post_lists_the_same_with_the_batch(): void {
		$ids = $this->post_fixture();
		$this->cache_stale( $ids[0], array( 'post_status' => 'private' ) );
		$this->cache_stale( $ids[1], array( 'post_status' => 'trash' ) );
		$this->cache_stale(
			$ids[2],
			array(
				'post_parent' => 999,
				'post_author' => 0,
			)
		);
		$this->cache_stale( $ids[3], array( 'post_title' => 'Cached title only' ) );
		$this->act_as_agent();

		list( $off, $on ) = $this->output_off_and_on( self::LIST_POSTS, $this->listing() );

		$this->assertSame( $off, $on );
	}

	public function test_a_stale_cached_attachment_lists_the_same_with_the_batch(): void {
		$ids = $this->media_fixture();
		$this->cache_stale( $ids[0], array( 'post_parent' => 0 ) );
		$this->cache_stale(
			$ids[5],
			array(
				'post_parent' => 0,
				'post_status' => 'trash',
			)
		);
		$this->cache_stale( $ids[1], array( 'post_parent' => 987654 ) );
		$this->act_as_agent();

		list( $off, $on ) = $this->output_off_and_on( self::LIST_MEDIA, array( 'per_page' => 50 ) );

		$this->assertSame( $off, $on );
	}

	public function test_a_row_deleted_behind_the_cache_gives_the_same_result_with_the_batch(): void {
		global $wpdb;

		$ids = $this->post_fixture();
		$this->cache_stale( $ids[0], array( 'post_status' => 'publish' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->posts WHERE ID = %d", $ids[0] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the row is removed behind the cache, as another request could leave it.

		$this->set_batching( false );
		$off = FreshPost::checked_post( $ids[0], true );
		$this->set_batching( true );
		$on = FreshPost::with_rows( array( $ids[0] ), true, static fn() => FreshPost::checked_post( $ids[0], true ) );

		$this->assertNull( $off );
		$this->assertNull( $on );
	}

	public function test_a_failed_batch_read_falls_back_to_per_row_reads_with_the_same_output(): void {
		$this->post_fixture();
		$this->act_as_agent();

		// The counter is added before the blanking filter, so it sees the statement as it was written.
		$batch = 0;
		$this->count_statements( self::BATCH, $batch );
		$this->blank_statements( self::BATCH );

		$this->set_batching( false );
		$off = $this->output( self::LIST_POSTS, $this->listing() );
		$this->set_batching( true );

		$light = 0;
		$this->count_statements( self::LIGHT_ROW, $light );
		$on = $this->output( self::LIST_POSTS, $this->listing() );

		$this->assertGreaterThan( 0, $batch, 'The batch statement must have been attempted and blanked.' );
		$this->assertGreaterThan( 0, $light, 'With the batch failed, each row is confirmed by its own read.' );
		$this->assertSame( $off, $on );
	}

	public function test_a_failed_batch_and_per_row_read_refuse_the_rows_as_before(): void {
		$this->post_fixture();
		$this->act_as_agent();
		$args = $this->listing();

		$this->blank_statements( self::BATCH );
		$this->blank_statements( self::LIGHT_ROW );
		$this->blank_statements( self::WHOLE_ROW );

		$this->set_batching( false );
		$off = $this->output( self::LIST_POSTS, $args );
		$this->set_batching( true );
		$on = $this->output( self::LIST_POSTS, $args );

		$this->assertSame( array(), $on['items'], 'With every confirmation read failing, no row is listed.' );
		$this->assertSame( $off, $on );
	}

	public function test_a_duplicate_row_for_an_id_is_not_memoised_and_the_row_is_read_again(): void {
		global $wpdb;

		$this->post_fixture();
		$this->act_as_agent();
		$args = $this->listing();

		$hook = static function ( $query ) use ( $wpdb ): string {
			$query = (string) $query;
			if ( ! str_contains( $query, 'steadhand:post_rows */' ) ) {
				return $query;
			}

			// Every batch row comes back twice, which should be impossible on a real table.
			return str_replace( "FROM $wpdb->posts WHERE ID IN", "FROM (SELECT * FROM $wpdb->posts UNION ALL SELECT * FROM $wpdb->posts) AS dup WHERE ID IN", $query ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test rewrite of a statement the code prepared.
		};
		add_filter( 'query', $hook );
		$this->hooks[] = $hook;

		$light = 0;
		$this->count_statements( self::LIGHT_ROW, $light );

		$this->set_batching( false );
		$off = $this->output( self::LIST_POSTS, $args );
		$this->set_batching( true );
		$on = $this->output( self::LIST_POSTS, $args );

		$this->assertGreaterThan( 0, $light, 'A duplicated batch row must fall back to the per-row read.' );
		$this->assertSame( $off, $on );
	}

	public function test_a_light_batch_never_satisfies_a_whole_check(): void {
		$id = $this->admin_post( array( 'post_title' => 'Stored title' ) );
		$this->cache_stale( $id, array( 'post_title' => 'Cached title' ) );

		$whole = 0;
		$this->count_statements( self::WHOLE_ROW, $whole );

		$light_seen = null;
		$whole_seen = null;
		FreshPost::with_rows(
			array( $id ),
			false,
			static function () use ( $id, &$light_seen, &$whole_seen ): void {
				$light_seen = FreshPost::checked_post( $id );
				$whole_seen = FreshPost::checked_post( $id, true );
			}
		);

		$this->assertSame( 'Cached title', $light_seen->post_title ?? null, 'The light check does not compare the title, so the cached object is used.' );
		$this->assertSame( 'Stored title', $whole_seen->post_title ?? null, 'A whole check must catch the cached title that differs from the row.' );
		$this->assertGreaterThan( 0, $whole, 'The whole check must run its own whole-row read.' );
	}

	public function test_a_whole_batch_satisfies_a_light_check_without_a_statement(): void {
		$id = $this->admin_post();

		$light = 0;
		$this->count_statements( self::LIGHT_ROW, $light );

		$seen     = null;
		$at_start = $light;
		FreshPost::with_rows(
			array( $id ),
			true,
			static function () use ( $id, &$seen ): void {
				$seen = FreshPost::checked_post( $id );
			}
		);

		$this->assertNotNull( $seen );
		$this->assertSame( $at_start, $light, 'The light check reads the whole row of the batch: no light statement is run.' );
	}

	public function test_no_batch_is_installed_during_a_write_call(): void {
		$id = $this->admin_post( array( 'post_title' => 'Stored title' ) );
		$this->cache_stale( $id, array( 'post_title' => 'Cached title' ) );
		$this->act_as_agent();

		$result = $this->inside_write_call(
			function () use ( $id ): array {
				$batch = 0;
				$whole = 0;
				$this->count_statements( self::BATCH, $batch );
				$this->count_statements( self::WHOLE_ROW, $whole );

				$post = FreshPost::with_rows( array( $id ), true, static fn() => FreshPost::checked_post( $id, true ) );

				return array(
					'batch' => $batch,
					'whole' => $whole,
					'title' => $post->post_title ?? null,
				);
			}
		);

		$this->assertSame( 0, $result['batch'], 'No batch may be read during a write call.' );
		$this->assertGreaterThan( 0, $result['whole'], 'The confirmation reads its own row during a write call.' );
		$this->assertSame( 'Stored title', $result['title'] );
	}

	public function test_refresh_removes_the_id_from_the_batch(): void {
		$id = $this->admin_post();

		$light  = 0;
		$points = array();
		$this->count_statements( self::LIGHT_ROW, $light );

		FreshPost::with_rows(
			array( $id ),
			false,
			static function () use ( $id, &$light, &$points ): void {
				FreshPost::checked_post( $id );
				$points[] = $light;

				FreshPost::refresh( array( $id ) );
				FreshPost::checked_post( $id );
				$points[] = $light;
			}
		);

		$this->assertSame( array( 0, 1 ), $points, 'Before the refresh the batch answers; after it the ID is read again.' );
	}

	public function test_the_batch_does_not_outlive_its_callback_even_when_the_work_throws(): void {
		$id = $this->admin_post();

		$light = 0;
		$this->count_statements( self::LIGHT_ROW, $light );

		FreshPost::with_rows( array( $id ), false, static fn() => true );
		$after_return = $light;
		FreshPost::checked_post( $id );
		$this->assertSame( $after_return + 1, $light, 'After the callback returns, the ID is read again.' );

		$thrown = false;
		try {
			FreshPost::with_rows(
				array( $id ),
				false,
				static function (): void {
					throw new \RuntimeException( 'The work fails.' );
				}
			);
		} catch ( \RuntimeException ) {
			$thrown = true;
		}
		$before = $light;
		FreshPost::checked_post( $id );

		$this->assertTrue( $thrown, 'The exception must reach the caller.' );
		$this->assertSame( $before + 1, $light, 'After the callback throws, the ID is read again.' );
	}

	public function test_a_nested_batch_restores_the_outer_batch(): void {
		$outer = $this->admin_post();
		$inner = $this->admin_post();

		$light  = 0;
		$points = array();
		$this->count_statements( self::LIGHT_ROW, $light );

		FreshPost::with_rows(
			array( $outer ),
			false,
			function () use ( $outer, $inner, &$light, &$points ): void {
				FreshPost::with_rows(
					array( $inner ),
					false,
					static fn() => FreshPost::checked_post( $inner )
				);

				$before = $light;
				FreshPost::checked_post( $outer );
				$points[] = $light - $before;
			}
		);

		$this->assertSame( array( 0 ), $points, 'After the inner batch returns, the outer batch answers again.' );
	}

	public function test_an_empty_or_over_cap_list_and_invalid_ids_run_without_a_batch(): void {
		$batch = 0;
		$this->count_statements( self::BATCH, $batch );

		$ran = array(
			FreshPost::with_rows( array(), false, static fn() => 'ran' ),
			FreshPost::with_rows( range( 1, 201 ), false, static fn() => 'ran' ),
			FreshPost::with_rows( array( 0, -3, null, 'x' ), false, static fn() => 'ran' ),
		);

		$this->assertSame( array( 'ran', 'ran', 'ran' ), $ran, 'The work runs in every case.' );
		$this->assertSame( 0, $batch, 'No batch is read for an empty, over-cap or invalid list.' );

		FreshPost::with_rows( array_merge( range( 1, 150 ), range( 1, 150 ) ), false, static fn() => 'ran' );
		$this->assertSame( 1, $batch, 'A list of 150 distinct IDs, given twice, is one batch.' );
	}

	public function test_list_posts_statement_counts_before_and_after(): void {
		$this->act_as_agent();
		for ( $i = 1; $i <= 50; $i++ ) {
			$this->admin_post( array( 'post_title' => "Listed post $i" ) );
		}
		$args = array( 'per_page' => 50 );
		$this->output( self::LIST_POSTS, $args );

		$this->set_batching( false );
		$before = $this->statements( fn() => $this->output( self::LIST_POSTS, $args ) );
		$this->set_batching( true );
		$after = $this->statements( fn() => $this->output( self::LIST_POSTS, $args ) );

		$this->assertCount( 50, $this->output( self::LIST_POSTS, $args )['items'] );
		$this->assertLessThan( $before, $after, 'The batch must save statements.' );
		$this->assertLessThanOrEqual( self::LIST_POSTS_50_BOUND, $after, "list-posts of 50 rows: $before statements before, $after after." );
	}

	public function test_list_media_statement_counts_before_and_after(): void {
		$this->act_as_agent();
		for ( $i = 1; $i <= 50; $i++ ) {
			$parent = $this->admin_post( array( 'post_title' => "Parent $i" ) );
			$this->plain( 'application/pdf', $parent );
		}
		$args = array( 'per_page' => 50 );
		$this->output( self::LIST_MEDIA, $args );

		$this->set_batching( false );
		$before = $this->statements( fn() => $this->output( self::LIST_MEDIA, $args ) );
		$this->set_batching( true );
		$after = $this->statements( fn() => $this->output( self::LIST_MEDIA, $args ) );

		$this->assertCount( 50, $this->output( self::LIST_MEDIA, $args )['items'] );
		$this->assertLessThan( $before, $after, 'The batch must save statements.' );
		$this->assertLessThanOrEqual( self::LIST_MEDIA_50_BOUND, $after, "list-media of 50 rows with parents: $before statements before, $after after." );
	}

	public function test_change_log_statement_counts_before_and_after(): void {
		$ids = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$ids[] = $this->admin_post( array( 'post_title' => "Logged post $i" ) );
		}
		foreach ( $ids as $i => $id ) {
			$this->log_row(
				array(
					'object_type' => 'post',
					'object_id'   => $id,
					'ability'     => 'steadhand/update-post',
					'message'     => 'Changed entry ' . $i,
				)
			);
		}

		wp_set_current_user( $this->admin_id() );
		$_GET   = array();
		$render = function (): string {
			ob_start();
			( new LogScreen( new DbLogger(), ( new Plugin() )->registry() ) )->render();

			return (string) ob_get_clean();
		};

		$this->set_batching( false );
		$before = $this->statements( static fn() => $render() );
		$off    = $render();
		$this->set_batching( true );
		$after = $this->statements( static fn() => $render() );
		$on    = $render();

		$this->assertSame( $off, $on, 'The change-log page must render the same.' );
		$this->assertStringContainsString( 'Changed entry 19', $on );
		$this->assertLessThan( $before, $after, 'The batch must save statements.' );
		$this->assertLessThanOrEqual( self::CHANGE_LOG_20_BOUND, $after, "change log of 20 entries: $before statements before, $after after." );
	}

	/**
	 * The parent-read marker of the media rule's single read of a parent.
	 */
	private const MEDIA_PARENT = 'steadhand:media_parent */';

	/**
	 * A batch that the database returns short (a query filter that adds LIMIT) leaves out the rows it cuts. A parent that the
	 * batch does not hold is read on its own, so a trashed parent is refused with the batch on, as with it off. The attachment
	 * under the trashed parent is also refused; the output with the batch on is never more permissive than with it off.
	 */
	public function test_a_short_batch_never_permits_a_refused_parent(): void {
		global $wpdb;

		$trashed       = $this->admin_post( array( 'post_status' => 'trash' ) );
		$open          = $this->admin_post( array( 'post_status' => 'publish' ) );
		$under_trashed = $this->plain( 'application/pdf', $trashed );
		$under_open    = $this->plain( 'application/pdf', $open );
		$this->act_as_agent();

		// The batch keeps only the two highest IDs of its four, so the trashed parent is not in the batch.
		$hook = static function ( $query ) {
			return str_contains( (string) $query, self::BATCH ) ? $query . ' ORDER BY ID DESC LIMIT 2' : $query;
		};
		add_filter( 'query', $hook );
		$this->hooks[] = $hook;

		$probe = fn( int $attachment ): bool => null !== MediaReader::readable_attachment( $attachment );
		$check = function () use ( $probe, $under_trashed, $under_open ): array {
			return $this->inside_read_call(
				static fn() => array(
					'under_trashed' => $probe( $under_trashed ),
					'under_open'    => $probe( $under_open ),
				)
			);
		};

		$this->set_batching( false );
		$off = $check();

		$batch = 0;
		$this->count_statements( self::BATCH, $batch );
		$this->set_batching( true );
		$on = FreshPost::with_rows( array( $under_trashed, $trashed, $under_open, $open ), false, $check );

		$this->assertSame( 1, $batch, 'The short batch is one statement.' );
		$this->assertFalse( $off['under_trashed'], 'With the batch off, the trashed parent refuses its attachment.' );
		$this->assertFalse( $on['under_trashed'], 'With the batch on and the parent cut from it, the attachment is still refused.' );
		$this->assertTrue( $off['under_open'] );
		$this->assertTrue( $on['under_open'], 'A row the short batch holds is confirmed from it.' );
	}

	/**
	 * Calling refresh() inside a nested batch clears the ID in the outer batch too. Back in the outer batch, the parent's state is read again:
	 * the parent trashed in the inner batch refuses its attachment, and the outer batch's answer before the refresh came from its memo.
	 */
	public function test_a_refresh_in_a_nested_batch_clears_the_outer_batch(): void {
		global $wpdb;

		$parent = $this->admin_post( array( 'post_status' => 'publish' ) );
		$child  = $this->plain( 'application/pdf', $parent );
		$this->act_as_agent();

		$media = 0;
		$this->count_statements( self::MEDIA_PARENT, $media );

		$result = FreshPost::with_rows(
			array( $parent, $child ),
			false,
			function () use ( $parent, $child, $wpdb, &$media ): array {
				$attachment = get_post( $child );
				$before     = MediaReader::parent_permits( $attachment );
				$from_memo  = $media;

				FreshPost::with_rows(
					array( $child ),
					false,
					static function () use ( $parent, $wpdb ): void {
						$wpdb->update( $wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $parent ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The test changes the stored row behind the batch.
						clean_post_cache( $parent );
						FreshPost::refresh( array( $parent ) );
					}
				);

				$after = MediaReader::parent_permits( $attachment );

				return array( $before, $from_memo, $after, $media );
			}
		);

		$this->assertTrue( $result[0], 'The outer batch holds the published parent.' );
		$this->assertSame( 0, $result[1], 'The outer batch answers the parent without a statement.' );
		$this->assertFalse( $result[2], 'After the nested refresh, the parent is read again and it is trashed.' );
		$this->assertSame( 1, $result[3], 'Exactly one parent read, after the refresh.' );
	}

	/**
	 * A batch made outside a write call is not used inside one, even within as_read(): is_write_call() looks only at the innermost
	 * call, and in_write_call() looks at every call on the stack. The control reads the parent from the batch first, to show that
	 * the batch is in use before the write.
	 */
	public function test_a_batch_is_ignored_inside_as_read_within_a_write_call(): void {
		global $wpdb;

		$parent = $this->admin_post( array( 'post_status' => 'publish' ) );
		$child  = $this->plain( 'application/pdf', $parent );
		$this->act_as_agent();

		$media = 0;
		$this->count_statements( self::MEDIA_PARENT, $media );

		$result = FreshPost::with_rows(
			array( $parent ),
			false,
			fn() => $this->inside_write_call(
				function () use ( $parent, $child, $wpdb, &$media ): array {
					$attachment = get_post( $child );
					$control    = MediaReader::parent_permits( $attachment );
					$from_memo  = $media;

					$wpdb->update( $wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $parent ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The test changes the stored row behind the batch.
					clean_post_cache( $parent );

					return array(
						'control'   => $control,
						'from_memo' => $from_memo,
						'write'     => MediaReader::parent_permits( $attachment ),
						'as_read'   => Pipeline::as_read( static fn() => MediaReader::parent_permits( $attachment ) ),
					);
				}
			)
		);

		$this->assertTrue( $result['control'], 'Before the write, the batch answers the published parent.' );
		$this->assertSame( 0, $result['from_memo'], 'Before the write, the batch answers without a statement.' );
		$this->assertFalse( $result['write'], 'Inside the write call, the parent is read from the database.' );
		$this->assertFalse( $result['as_read'], 'Inside as_read() within the write call, the batch is still ignored.' );
	}

	/**
	 * The write-side check in memoised_rows(): inside a write call, the row a batch holds is not used, even though the batch is
	 * installed. The cached post still has the old title, the stored row the new one, so the check must read the stored row.
	 */
	public function test_the_write_side_check_reads_the_stored_row_not_the_batch(): void {
		global $wpdb;

		$id = $this->admin_post( array( 'post_title' => 'Batch title' ) );
		$this->act_as_agent();

		$title = FreshPost::with_rows(
			array( $id ),
			true,
			fn() => $this->inside_write_call(
				static function () use ( $id, $wpdb ): ?string {
					$wpdb->update( $wpdb->posts, array( 'post_title' => 'Stored title' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The test changes the stored row behind the batch.

					$post = FreshPost::checked_post( $id, true );

					return $post instanceof \WP_Post ? $post->post_title : null;
				}
			)
		);

		$this->assertSame( 'Stored title', $title, 'The write-side check must read the stored row, not the batch row.' );
	}

	/**
	 * The batch is read from the table $wpdb->posts named when it was read. A batch read from another table is not used.
	 */
	public function test_a_batch_read_from_another_table_is_not_used(): void {
		global $wpdb;

		$id = $this->admin_post();

		FreshPost::with_rows(
			array( $id ),
			false,
			function () use ( $id, $wpdb ): void {
				$this->assertNotNull( FreshPost::memoised_rows( $id, false ), 'The batch answers for the table it read.' );

				$posts       = $wpdb->posts;
				$wpdb->posts = $posts . '_other';
				try {
					$this->assertNull( FreshPost::memoised_rows( $id, false ), 'A batch read from another table is not used.' );
				} finally {
					$wpdb->posts = $posts;
				}

				$this->assertNotNull( FreshPost::memoised_rows( $id, false ), 'The batch answers again once the table is put back.' );
			}
		);
	}
}
