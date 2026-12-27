<?php
/**
 * A blanked statement leaves no earlier statement's rows for the read that made it (Pipeline::with_query_guard()).
 *
 * Core's wpdb::query() runs the query filter, and a filtered statement that is empty returns false before wpdb::flush() runs. So the rows
 * of the previous statement stay in $wpdb->last_result, and get_var() returns the first value of that leftover. Core's
 * wp_unique_post_slug() loops while its uniqueness read finds a row, so a blanked read with a leftover row never ends. These tests
 * blank core's uniqueness reads and fail the test (not the request) once they pass a cap, so the test cannot hang.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\Pipeline;

/**
 * Covers the slug loop with a blanked read, and the guard's registration, nesting, exceptions and non-blanked reads.
 */
final class BlankedReadLeftoverRowsTest extends TrashTestCase {

	private const UPDATE_TOOL = 'steadhand-update-post';

	/** The most blanked statements a test allows before it throws, so a runaway loop ends. */
	private const CAP = 50;

	/**
	 * The filter this class added, or null.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $hook = null;

	/**
	 * How many statements the filter blanked.
	 *
	 * @var int
	 */
	private int $blanked = 0;

	/**
	 * Removes the filter this class added.
	 */
	protected function tearDown(): void {
		if ( null !== $this->hook ) {
			remove_filter( 'query', $this->hook );
			$this->hook = null;
		}

		parent::tearDown();
	}

	/**
	 * Blanks every statement that contains "post_name = " (core's uniqueness reads, and Steadhand's own slug read) and counts them. It
	 * throws once the count passes CAP, so a loop that never ends fails the test instead of hanging it.
	 *
	 * Before the first blanked read, the filter runs an ordinary read of $leftover_id, a post that returns one row. That row is what
	 * the statement before a blanked read leaves in $wpdb->last_result, so the blanked read sees a leftover row that is not empty.
	 * In an uninstrumented save the statement before the read can leave an empty result, and then there is no leftover to find.
	 *
	 * With $frame, the statements are blanked only while a frame of the function $frame is on the call stack, so the fault reaches
	 * that one caller (as ReadFaults does). The leftover is planted only then as well.
	 *
	 * @param int    $leftover_id A post whose row the leftover is.
	 * @param string $frame       The function the blanked reads must run inside, or '' for every read.
	 */
	private function blank_slug_reads( int $leftover_id, string $frame = '' ): void {
		global $wpdb;

		$this->blanked = 0;
		$this->hook    = function ( $query ) use ( $leftover_id, $wpdb, $frame ) {
			$query = (string) $query;
			if ( ! str_contains( $query, 'post_name = ' ) || ( '' !== $frame && ! self::inside_frame( $frame ) ) ) {
				return $query;
			}

			if ( 0 === $this->blanked ) {
				$wpdb->get_results( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE ID = %d", $leftover_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.
			}

			++$this->blanked;
			if ( $this->blanked > self::CAP ) {
				throw new \RuntimeException( 'More blanked slug reads than the cap: the suffix loop is not ending.' );
			}

			return '';
		};
		add_filter( 'query', $this->hook );
	}

	/**
	 * Whether a frame of the named function is on the call stack.
	 *
	 * @param string $name Function name.
	 */
	private static function inside_frame( string $name ): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
			if ( ( $frame['function'] ?? '' ) === $name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The stored slug of a post, read uncached.
	 *
	 * @param int $post_id Post ID.
	 */
	private function stored_slug( int $post_id ): string {
		clean_post_cache( $post_id );

		return (string) get_post( $post_id )->post_name;
	}

	// The reproduction and the result.

	/**
	 * A published post given a slug another post holds, while core's read of that slug is blanked. The call must return, with few
	 * blanked reads, and the stored slug must not be the taken one. The refusal comes from the slug verification in PostWriter, which runs
	 * before any write, not from Pipeline::check(): the verification's own read of the slug is the one blanked, it cannot verify the slug,
	 * and the save is refused with steadhand_refused_slug_unchecked, so wp_update_post() never runs.
	 */
	public function test_a_blanked_slug_read_does_not_make_the_suffix_loop_run_on(): void {
		$this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'dupe-target',
			)
		);
		$mine = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'my-own-slug',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$this->blank_slug_reads( $mine );

		$result = $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'dupe-target',
			)
		);

		$this->hook = null;

		$this->assertIsArray( $result, 'The call must return.' );
		$this->assertLessThan( 20, $this->blanked, 'The blanked reads are the uniqueness reads of the slug verification, which runs before any write (PostWriter::verified_live_slug()). The guard makes each one find nothing, so the count stays low.' );
		$this->assertSame( 'steadhand_refused_slug_unchecked', $this->refusal_code( $result ), 'The unverified slug is refused, as Steadhand refuses any slug it cannot check.' );
		$this->assertNotSame( 'dupe-target', $this->stored_slug( $mine ), 'The stored slug must not be a slug another post holds.' );
	}

	/**
	 * Control: with no blanked read, the same save stores the free slug as sent.
	 */
	public function test_control_the_same_save_stores_a_free_slug_when_nothing_is_blanked(): void {
		$mine = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'my-own-slug',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'a-free-slug',
			)
		);

		$this->assertSame( 'a-free-slug', $this->stored_slug( $mine ) );
	}

	// The guard, through Pipeline::with_query_guard() and Pipeline::query_guard_registered().

	/**
	 * How many query callbacks are registered at PHP_INT_MAX, the priority the guard uses.
	 */
	private static function callbacks_at_guard_priority(): int {
		global $wp_filter;

		return count( $wp_filter['query']->callbacks[ PHP_INT_MAX ] ?? array() );
	}

	/**
	 * Outside a call the guard is not registered, and a read-only call leaves none registered afterwards.
	 */
	public function test_no_query_guard_is_registered_outside_a_pipeline_call(): void {
		$this->assertFalse( Pipeline::query_guard_registered() );

		$post = $this->admin_post( array( 'post_status' => 'publish' ) );
		$this->act_as_agent();
		$this->tool_result( 'steadhand-get-post', array( 'id' => $post ) );

		$this->assertFalse( Pipeline::query_guard_registered(), 'No guard may remain after a call.' );
	}

	/**
	 * Nested guarded calls register the guard once, keep it until the outermost call returns, and remove it after.
	 */
	public function test_nested_guarded_calls_add_the_guard_once_and_remove_it_after_the_outer_call(): void {
		$before = self::callbacks_at_guard_priority();

		$seen = array();
		Pipeline::with_query_guard(
			function () use ( &$seen, $before ): void {
				Pipeline::with_query_guard(
					function () use ( &$seen, $before ): void {
						$seen['inner_count'] = self::callbacks_at_guard_priority() - $before;
					}
				);

				$seen['after_inner'] = Pipeline::query_guard_registered();
			}
		);

		$this->assertSame( 1, $seen['inner_count'], 'The guard is added once, however deep the calls nest.' );
		$this->assertTrue( $seen['after_inner'], 'The guard stays on while the outer call runs.' );
		$this->assertFalse( Pipeline::query_guard_registered(), 'The guard is removed when the outermost call returns.' );
		$this->assertSame( $before, self::callbacks_at_guard_priority() );
	}

	/**
	 * The guard is removed when the work throws, so an exception leaves nothing registered.
	 */
	public function test_the_guard_is_removed_when_the_work_throws(): void {
		try {
			Pipeline::with_query_guard(
				static function (): void {
					throw new \RuntimeException( 'Test exception inside the guard.' );
				}
			);
			$this->fail( 'The exception must reach the caller.' );
		} catch ( \RuntimeException ) {
			$this->assertFalse( Pipeline::query_guard_registered() );
		}
	}

	/**
	 * A statement that is not blanked is untouched: its rows are the ones it returned, inside a guarded call.
	 */
	public function test_a_statement_that_is_not_blanked_keeps_its_rows(): void {
		global $wpdb;
		$post = $this->admin_post( array( 'post_status' => 'publish' ) );

		Pipeline::with_query_guard(
			function () use ( $post, $wpdb ): void {
				$value = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE ID = %d", $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.

				$this->assertSame( (string) $post, (string) $value, 'A read that is not blanked returns its own value.' );
				$this->assertNotEmpty( $wpdb->last_result, 'The rows of that read stay in last_result.' );
			}
		);
	}

	/**
	 * A blanked statement inside a guarded call gives null, not the previous statement's row.
	 */
	public function test_a_blanked_statement_inside_a_guarded_call_has_no_leftover_row(): void {
		$this->assert_blanked_read_has_no_leftover_row( '' );
	}

	/**
	 * A post update whose slug read is blanked only inside wp_update_post(), with a leftover row before the blanked read, still returns, and
	 * stores neither another post's slug nor a trash marker. The slug is free, so the save reaches wp_update_post() and core's own
	 * uniqueness read is the one blanked; the call's own verification reads are not blanked. The call is run through run(), so the guard
	 * must be on while wp_update_post() runs (removing the wrapper from run() makes this test hit the cap).
	 */
	public function test_a_blanked_slug_read_inside_a_post_update_does_not_make_the_suffix_loop_run_on(): void {
		$this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'dupe-target',
			)
		);
		$mine = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'my-own-slug',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$this->blank_slug_reads( $mine, 'wp_update_post' );

		$result = $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'a-free-slug',
			)
		);

		$this->hook = null;

		$this->assertIsArray( $result, 'The call must return.' );
		$this->assertGreaterThan( 0, $this->blanked, 'The fault must reach a read inside wp_update_post().' );
		$this->assertLessThan( 20, $this->blanked, 'The blanked reads inside wp_update_post() are few once the guard flushes.' );
		$stored = $this->stored_slug( $mine );
		$this->assertNotSame( 'dupe-target', $stored, 'The stored slug must not be a slug another post holds.' );
		$this->assertStringNotContainsString( '__trashed', $stored, 'The stored slug must not be a trash marker.' );
	}

	/**
	 * The guard is registered while an ability executes through run(), and removed after the call.
	 */
	public function test_the_query_guard_is_registered_while_an_ability_executes_through_run(): void {
		$this->act_as_agent();
		$seen   = null;
		$probe  = new NamedProbe(
			'steadhand/guard-probe',
			static function () use ( &$seen ): bool {
				$seen = Pipeline::query_guard_registered();

				return true;
			},
			false
		);
		$result = ( new Pipeline( new SpyLogger() ) )->run( $probe, array() );

		$this->assertIsArray( $result, 'The probe call must be allowed to run.' );
		$this->assertTrue( $seen, 'The guard is on while execute() runs through run().' );
		$this->assertFalse( Pipeline::query_guard_registered(), 'The guard is removed after run() returns.' );
	}

	/**
	 * The guard is registered while an AdminAction executes through run_admin(), and removed after the call.
	 */
	public function test_the_query_guard_is_registered_while_an_ability_executes_through_run_admin(): void {
		wp_set_current_user( $this->admin_id() );

		$seen   = null;
		$probe  = new GuardProbeAdminAction(
			static function () use ( &$seen ): bool {
				$seen = Pipeline::query_guard_registered();

				return true;
			}
		);
		$result = ( new Pipeline( new SpyLogger() ) )->run_admin( $probe, array() );

		$this->assertIsArray( $result, 'The probe call must be allowed to run.' );
		$this->assertTrue( $seen, 'The guard is on while execute() runs through run_admin().' );
		$this->assertFalse( Pipeline::query_guard_registered(), 'The guard is removed after run_admin() returns.' );
	}

	/**
	 * A blanked statement of '0' inside a guarded call gives null, as an empty statement does. Core tests the statement with !$query, so
	 * '0' returns before core's flush too.
	 */
	public function test_a_blanked_statement_of_zero_inside_a_guarded_call_has_no_leftover_row(): void {
		$this->assert_blanked_read_has_no_leftover_row( '0' );
	}

	/**
	 * A blanked read inside a guarded call returns null when the filter replaces its statement with $replacement, whatever the previous statement left.
	 *
	 * @param string $replacement The statement the filter returns instead of the read.
	 */
	private function assert_blanked_read_has_no_leftover_row( string $replacement ): void {
		global $wpdb;
		$post = $this->admin_post( array( 'post_status' => 'publish' ) );
		$sql  = $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE ID = %d", $post ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name.

		Pipeline::with_query_guard(
			function () use ( $post, $wpdb, $sql, $replacement ): void {
				// Leaves one row in last_result, as the previous statement of a read would.
				$wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A test: the statement was prepared above.

				$blank = static fn(): string => $replacement;
				add_filter( 'query', $blank );
				try {
					$value = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A test: the statement was prepared above.
				} finally {
					remove_filter( 'query', $blank );
				}

				$this->assertNull( $value, 'A blanked read must not return the previous statement\'s row.' );
			}
		);
	}
}
