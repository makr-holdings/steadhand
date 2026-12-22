<?php
/**
 * The edit-lock guardrail when the database cannot say whether a lock is held: the write is refused, never allowed as "no lock".
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Result;
use Steadhand\Guardrails\Rules\EditLock;

/**
 * Covers EditLock's checked read of _edit_lock and _edit_last (SPEC §6.1). Each failure is made three ways: an SQL error, a query
 * filter that blanks the statement, and $wpdb->ready set to false. The statement that the checked read runs carries the marker
 * /* steadhand:edit_lock *\/, so the failures hit that read and not core's.
 */
final class EditLockFailedReadTest extends PostWriteTestCase {

	/** Text of the marker in the checked read's statement. */
	private const MARKER = 'steadhand:edit_lock';

	/** Text of core's get_post_meta() cache load, which the rule's get_post_meta() calls run. */
	private const CORE_META_LOAD = 'SELECT post_id, meta_key, meta_value FROM';

	/** The refusal for a lock that cannot be read. */
	private const UNREADABLE = 'Steadhand could not check whether someone is editing this post in WordPress. Nothing was changed. Try again.';

	/** The refusal for a lock held by someone else. */
	private const LOCKED = 'Someone is editing this post in WordPress right now. Try again after they finish.';

	/**
	 * Runs the rule for a write to the post by the user.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id Agent user ID.
	 */
	private function evaluate( int $post_id, int $user_id ): Result {
		return ( new EditLock() )->evaluate( new Context( 'steadhand/update-post', 'steadhand_write_drafts', $user_id, array(), 'post', $post_id ) );
	}

	/**
	 * A post with the given lock meta, or none, and the object cache cleared so that get_post_meta() reads the table.
	 *
	 * @param string|null $lock The _edit_lock value, or null for none.
	 */
	private function post_with_lock( ?string $lock ): int {
		$post_id = self::factory()->post->create();
		if ( null !== $lock ) {
			update_post_meta( $post_id, '_edit_lock', $lock );
		}
		clean_post_cache( $post_id );

		return $post_id;
	}

	/**
	 * Runs $work while every query that contains $needle is replaced by $replacement, a statement that runs and returns rows of
	 * another shape. Error suppression and last_error are restored.
	 *
	 * @param string   $needle      The text a replaced query contains.
	 * @param string   $replacement The statement to run instead.
	 * @param callable $work        The code to run.
	 */
	private function with_statement_replaced( string $needle, string $replacement, callable $work ): void {
		global $wpdb;

		$previous_error    = $wpdb->last_error;
		$previous_suppress = $wpdb->suppress_errors( true );
		$rewrite           = static function ( $query ) use ( $needle, $replacement ) {
			return str_contains( (string) $query, $needle ) ? $replacement : $query;
		};

		add_filter( 'query', $rewrite );
		try {
			$work();
		} finally {
			remove_filter( 'query', $rewrite );
			$wpdb->suppress_errors( $previous_suppress );
			$wpdb->last_error = $previous_error;
		}
	}

	/**
	 * Runs $work with a get_post_metadata filter that gives $value for the single-value read of $meta_key, and leaves every other read alone.
	 *
	 * @param string   $meta_key The meta key the filter answers for.
	 * @param string   $value    The value the filter returns.
	 * @param callable $work     The code to run.
	 */
	private function with_meta_filter( string $meta_key, string $value, callable $work ): void {
		$hook = static function ( $check, $object_id, $key, $single ) use ( $meta_key, $value ) {
			return $meta_key === $key && $single ? $value : $check;
		};

		add_filter( 'get_post_metadata', $hook, 10, 4 );
		try {
			$work();
		} finally {
			remove_filter( 'get_post_metadata', $hook, 10 );
		}
	}

	/**
	 * Adds a postmeta row straight to the table, with the given value, which may be NULL. The object cache is not told.
	 *
	 * @param int         $post_id Post ID.
	 * @param string      $key     Meta key.
	 * @param string|null $value   Meta value, or null for a NULL column.
	 */
	private function insert_raw_meta( int $post_id, string $key, ?string $value ): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a row with a NULL value, as core can store.
			$wpdb->postmeta,
			array(
				'post_id'    => $post_id,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Core's meta keys, in a test fixture.
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Core's meta values, in a test fixture.
			),
			array( '%d', '%s', '%s' )
		);
	}

	/**
	 * The meta_value column of every row with the key, read straight from the table with no filter and no cache.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return array<int, mixed>
	 */
	private function stored_values( int $post_id, string $key ): array {
		global $wpdb;

		return $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the stored column as it is.
			$wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $post_id, $key ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name; values go through prepare().
		);
	}

	/**
	 * Another user, who can hold a lock.
	 */
	private function other_user(): int {
		return self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * Runs $work while every query that contains $needle fails with an SQL error. Error suppression and last_error are restored.
	 *
	 * @param string   $needle The text a failing query contains.
	 * @param callable $work   The code to run.
	 */
	private function with_failing_query( string $needle, callable $work ): void {
		global $wpdb;

		$previous_error    = $wpdb->last_error;
		$previous_suppress = $wpdb->suppress_errors( true );
		$rewrite           = static function ( $query ) use ( $needle ) {
			return str_contains( (string) $query, $needle ) ? 'SELECT steadhand_missing_column FROM steadhand_missing_table' : $query;
		};

		add_filter( 'query', $rewrite );
		try {
			$work();
		} finally {
			remove_filter( 'query', $rewrite );
			$wpdb->suppress_errors( $previous_suppress );
			$wpdb->last_error = $previous_error;
		}
	}

	/**
	 * Runs $work while every query that contains $needle is blanked by a query filter, which makes query() return false before
	 * anything runs and leaves last_result as it was.
	 *
	 * @param string   $needle The text a blanked query contains.
	 * @param callable $work   The code to run.
	 */
	private function with_blanked_query( string $needle, callable $work ): void {
		$rewrite = static function ( $query ) use ( $needle ) {
			return str_contains( (string) $query, $needle ) ? '' : $query;
		};

		add_filter( 'query', $rewrite );
		try {
			$work();
		} finally {
			remove_filter( 'query', $rewrite );
		}
	}

	/**
	 * Runs $work with the database connection marked as not ready, as core's query() refuses when it is not.
	 *
	 * @param callable $work The code to run.
	 */
	private function with_wpdb_not_ready( callable $work ): void {
		global $wpdb;

		$previous    = $wpdb->ready;
		$wpdb->ready = false; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture: makes core's query() fail before it runs.
		try {
			$work();
		} finally {
			$wpdb->ready = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the fixture above.
		}
	}

	/**
	 * Fills last_result with the rows of an unrelated read, so that a later blanked read would hand them back if it were trusted.
	 */
	private function leave_stale_rows(): void {
		global $wpdb;

		$wpdb->get_results( "SELECT ID FROM {$wpdb->posts} ORDER BY ID LIMIT 3" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: an unrelated read to leave rows in last_result.
		$this->assertNotEmpty( $wpdb->last_result, 'The control read must leave rows behind.' );
	}


	public function test_a_readable_lock_held_by_another_user_blocks(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode(), 'Control: a readable live lock held by another user blocks.' );
		$this->assertSame( self::LOCKED, $this->evaluate( $post, $agent )->message() );
	}

	public function test_a_lock_held_by_another_user_blocks_when_the_checked_read_is_an_sql_error(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );

		$this->with_failing_query(
			self::MARKER,
			function () use ( $post, $agent ): void {
				$result = $this->evaluate( $post, $agent );

				$this->assertSame( Result::MODE_BLOCK, $result->mode() );
				$this->assertSame( self::UNREADABLE, $result->message() );
			}
		);
	}

	public function test_a_lock_held_by_another_user_blocks_when_a_query_filter_blanks_the_checked_read(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );
		$this->leave_stale_rows();

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $post, $agent ): void {
				$result = $this->evaluate( $post, $agent );

				$this->assertSame( Result::MODE_BLOCK, $result->mode() );
				$this->assertSame( self::UNREADABLE, $result->message() );
			}
		);
	}

	public function test_a_lock_held_by_another_user_blocks_when_the_connection_is_not_ready(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );

		$this->with_wpdb_not_ready(
			function () use ( $post, $agent ): void {
				$result = $this->evaluate( $post, $agent );

				$this->assertSame( Result::MODE_BLOCK, $result->mode() );
				$this->assertSame( self::UNREADABLE, $result->message() );
			}
		);
	}


	public function test_no_lock_is_allowed_while_the_read_works(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( null );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $post, $agent )->mode() );
	}

	public function test_no_lock_is_blocked_when_the_checked_read_is_an_sql_error(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( null );

		$this->with_failing_query(
			self::MARKER,
			function () use ( $post, $agent ): void {
				$result = $this->evaluate( $post, $agent );

				$this->assertSame( Result::MODE_BLOCK, $result->mode(), 'A read that cannot run must refuse, not read as no lock.' );
				$this->assertSame( self::UNREADABLE, $result->message() );
			}
		);
	}

	public function test_no_lock_is_blocked_when_a_query_filter_blanks_the_checked_read_with_stale_rows_left(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( null );
		$this->leave_stale_rows();

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $post, $agent ): void {
				$result = $this->evaluate( $post, $agent );

				$this->assertSame( Result::MODE_BLOCK, $result->mode() );
				$this->assertSame( self::UNREADABLE, $result->message() );
			}
		);
	}

	public function test_no_lock_is_blocked_when_the_connection_is_not_ready(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( null );

		$this->with_wpdb_not_ready(
			function () use ( $post, $agent ): void {
				$result = $this->evaluate( $post, $agent );

				$this->assertSame( Result::MODE_BLOCK, $result->mode() );
				$this->assertSame( self::UNREADABLE, $result->message() );
			}
		);
	}

	public function test_a_refused_write_under_a_failed_read_changes_nothing_and_is_logged_as_blocked(): void {
		$post   = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Before',
			)
		);
		$agent  = $this->act_as_agent();
		$rows   = $this->count_rows( $agent );
		$before = $this->row( $post );

		$this->with_failing_query(
			self::MARKER,
			function () use ( $post ): void {
				$refusal = $this->execute_ability(
					'steadhand/update-post',
					array(
						'id'    => $post,
						'title' => 'After',
					)
				);

				$this->assertSame( 'steadhand_guardrail_blocked', $this->refusal_code( $refusal ) );
			}
		);

		$this->assertSame( $before, $this->row( $post ), 'The post must be unchanged.' );
		$this->assertSame( $rows + 1, $this->count_rows( $agent ), 'The refused write is logged once.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );
	}

	public function test_the_control_write_under_a_working_read_goes_through(): void {
		$post = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Before',
			)
		);
		$this->act_as_agent();

		$result = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'    => $post,
				'title' => 'After',
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'After', get_post( $post )->post_title );
	}


	public function test_a_lock_held_by_another_user_blocks_when_only_the_get_post_meta_load_fails(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );

		$this->with_failing_query(
			self::CORE_META_LOAD,
			function () use ( $post, $agent ): void {
				$this->assertSame( '', get_post_meta( $post, '_edit_lock', true ), 'Premise: core\'s read now gives no lock.' );
				$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode(), 'The checked read must catch the lock core cannot read.' );
			}
		);
	}

	public function test_a_lock_held_by_another_user_blocks_when_only_the_get_post_meta_load_is_blanked(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );

		$this->with_blanked_query(
			self::CORE_META_LOAD,
			function () use ( $post, $agent ): void {
				$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode() );
			}
		);
	}


	public function test_a_filter_supplied_lock_held_by_another_user_blocks_while_the_table_has_none(): void {
		$agent = $this->make_agent();
		$human = $this->other_user();
		$post  = $this->post_with_lock( null );
		$lock  = time() . ':' . $human;
		$hook  = static function ( $value, $object_id, $meta_key, $single ) use ( $lock ) {
			return '_edit_lock' === $meta_key && $single ? $lock : $value;
		};

		add_filter( 'get_post_metadata', $hook, 10, 4 );
		try {
			$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode() );
		} finally {
			remove_filter( 'get_post_metadata', $hook, 10 );
		}
	}


	public function test_an_expired_lock_is_allowed_while_the_read_works(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( ( time() - 1000 ) . ':' . $this->other_user() );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $post, $agent )->mode() );
	}

	public function test_the_agents_own_lock_is_allowed_while_the_read_works(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $agent );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $post, $agent )->mode() );
	}

	public function test_a_legacy_lock_naming_the_agent_in_edit_last_is_allowed(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( (string) time() );
		update_post_meta( $post, '_edit_last', (string) $agent );
		clean_post_cache( $post );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $post, $agent )->mode() );
	}

	public function test_a_legacy_lock_naming_another_user_in_edit_last_is_blocked(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( (string) time() );
		update_post_meta( $post, '_edit_last', (string) $this->other_user() );
		clean_post_cache( $post );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode() );
	}

	public function test_a_legacy_lock_with_no_edit_last_is_blocked(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( (string) time() );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode() );
	}

	public function test_is_locked_is_false_when_the_read_works_and_no_lock_is_held(): void {
		$post = $this->post_with_lock( null );

		$this->assertFalse( EditLock::is_locked( $post ) );
	}

	public function test_is_locked_is_true_when_the_read_works_and_a_lock_is_live(): void {
		$post = $this->post_with_lock( time() . ':' . $this->other_user() );

		$this->assertTrue( EditLock::is_locked( $post ) );
	}

	public function test_is_locked_is_true_when_the_checked_read_fails(): void {
		$post = $this->post_with_lock( null );

		$this->with_failing_query(
			self::MARKER,
			fn () => $this->assertTrue( EditLock::is_locked( $post ) )
		);
	}

	public function test_is_locked_is_true_when_the_checked_read_is_blanked_with_stale_rows_left(): void {
		$post = $this->post_with_lock( null );
		$this->leave_stale_rows();

		$this->with_blanked_query(
			self::MARKER,
			fn () => $this->assertTrue( EditLock::is_locked( $post ) )
		);
	}

	public function test_a_successful_evaluate_leaves_no_rows_in_last_result(): void {
		global $wpdb;

		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );
		$this->evaluate( $post, $agent );

		$this->assertSame( array(), $wpdb->last_result, 'The checked read must flush its rows.' );
	}

	public function test_a_failed_evaluate_leaves_no_rows_in_last_result(): void {
		global $wpdb;

		$agent = $this->make_agent();
		$post  = $this->post_with_lock( null );
		$this->leave_stale_rows();

		$this->with_blanked_query(
			self::MARKER,
			fn () => $this->evaluate( $post, $agent )
		);

		$this->assertSame( array(), $wpdb->last_result, 'A failed read must not leave the earlier rows behind.' );
	}

	public function test_two_lock_rows_with_another_users_live_lock_second_block(): void {
		$agent = $this->make_agent();
		$human = $this->other_user();
		$post  = $this->post_with_lock( null );
		add_post_meta( $post, '_edit_lock', time() . ':' . $agent );
		add_post_meta( $post, '_edit_lock', time() . ':' . $human );
		clean_post_cache( $post );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode(), 'Any live row held by another user blocks.' );
	}

	public function test_a_timestamp_only_lock_with_two_edit_last_rows_naming_the_agent_then_another_user_blocks(): void {
		$agent = $this->make_agent();
		$human = $this->other_user();
		$post  = $this->post_with_lock( (string) time() );
		add_post_meta( $post, '_edit_last', (string) $agent );
		add_post_meta( $post, '_edit_last', (string) $human );
		clean_post_cache( $post );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode(), 'Every _edit_last value must name the agent.' );
	}

	public function test_an_edit_last_filter_naming_the_agent_does_not_hide_another_users_edit_last_in_the_table(): void {
		$agent = $this->make_agent();
		$human = $this->other_user();
		$post  = $this->post_with_lock( (string) time() );
		update_post_meta( $post, '_edit_last', (string) $human );
		clean_post_cache( $post );

		$this->with_meta_filter(
			'_edit_last',
			(string) $agent,
			fn () => $this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode() )
		);
	}

	public function test_an_edit_last_filter_naming_another_user_blocks_when_the_table_names_the_agent(): void {
		$agent = $this->make_agent();
		$human = $this->other_user();
		$post  = $this->post_with_lock( (string) time() );
		update_post_meta( $post, '_edit_last', (string) $agent );
		clean_post_cache( $post );

		$this->with_meta_filter(
			'_edit_last',
			(string) $human,
			fn () => $this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode() )
		);
	}

	public function test_an_edit_lock_filter_that_hides_the_lock_does_not_exempt_the_write(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );

		$this->with_meta_filter(
			'_edit_lock',
			'',
			fn () => $this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode() )
		);
	}

	public function test_a_stale_cached_empty_lock_does_not_hide_a_lock_in_the_table(): void {
		global $wpdb;

		$agent = $this->make_agent();
		$human = $this->other_user();
		$post  = $this->post_with_lock( null );
		$this->assertSame( '', get_post_meta( $post, '_edit_lock', true ), 'Premise: the object cache now holds "no lock".' );

		// Written straight to the table, so the cached "no lock" is not refreshed.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a lock the object cache does not know about.
			$wpdb->postmeta,
			array(
				'post_id'    => $post,
				'meta_key'   => '_edit_lock', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Core's lock key.
				'meta_value' => time() . ':' . $human, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Core's lock value.
			)
		);
		$this->assertSame( '', get_post_meta( $post, '_edit_lock', true ), 'Premise: the cache still hides the lock.' );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode() );
	}

	public function test_a_statement_swapped_for_one_returning_no_lock_columns_is_unreadable_even_with_core_blinded(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( time() . ':' . $this->other_user() );

		$this->with_failing_query(
			self::CORE_META_LOAD,
			function () use ( $post, $agent ): void {
				$this->assertSame( '', get_post_meta( $post, '_edit_lock', true ), 'Premise: core\'s read gives no lock.' );

				$this->with_statement_replaced(
					self::MARKER,
					'SELECT 1 AS x',
					function () use ( $post, $agent ): void {
						$result = $this->evaluate( $post, $agent );

						$this->assertSame( Result::MODE_BLOCK, $result->mode() );
						$this->assertSame( self::UNREADABLE, $result->message() );
					}
				);
			}
		);
	}

	public function test_a_statement_swapped_for_one_returning_meta_id_only_is_unreadable_even_with_core_blinded(): void {
		global $wpdb;

		$agent     = $this->make_agent();
		$post      = $this->post_with_lock( time() . ':' . $this->other_user() );
		$statement = "SELECT meta_id FROM {$wpdb->postmeta} LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, in a test fixture.

		$this->with_failing_query(
			self::CORE_META_LOAD,
			function () use ( $post, $agent, $statement ): void {
				$this->with_statement_replaced(
					self::MARKER,
					$statement,
					function () use ( $post, $agent ): void {
						$result = $this->evaluate( $post, $agent );

						$this->assertSame( Result::MODE_BLOCK, $result->mode() );
						$this->assertSame( self::UNREADABLE, $result->message() );
					}
				);
			}
		);
	}

	public function test_an_edit_lock_stored_as_null_is_no_lock_and_the_write_goes_through(): void {
		$post = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Before',
			)
		);
		$this->insert_raw_meta( $post, '_edit_lock', null );
		clean_post_cache( $post );
		$this->assertSame( array( null ), $this->stored_values( $post, '_edit_lock' ), 'Premise: the stored row is a real NULL.' );

		$this->act_as_agent();
		$result = $this->execute_ability(
			'steadhand/update-post',
			array(
				'id'    => $post,
				'title' => 'After',
			)
		);

		$this->assertNotWPError( $result, 'A NULL lock is no lock, so the write is allowed.' );
		$this->assertSame( 'After', get_post( $post )->post_title );
		$this->assertSame( array( null ), $this->stored_values( $post, '_edit_lock' ) );
	}

	public function test_an_edit_last_stored_as_null_with_no_live_lock_is_allowed(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( null );
		$this->insert_raw_meta( $post, '_edit_last', null );
		clean_post_cache( $post );
		$this->assertSame( array( null ), $this->stored_values( $post, '_edit_last' ), 'Premise: the stored row is a real NULL.' );

		$this->assertSame( Result::MODE_ALLOW, $this->evaluate( $post, $agent )->mode() );
	}

	public function test_a_live_timestamp_only_lock_with_edit_last_stored_as_null_still_blocks(): void {
		$agent = $this->make_agent();
		$post  = $this->post_with_lock( (string) time() );
		$this->insert_raw_meta( $post, '_edit_last', null );
		clean_post_cache( $post );
		$this->assertSame( array( null ), $this->stored_values( $post, '_edit_last' ), 'Premise: the stored row is a real NULL.' );

		$this->assertSame( Result::MODE_BLOCK, $this->evaluate( $post, $agent )->mode(), 'A missing holder blocks.' );
	}
}
