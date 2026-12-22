<?php
/**
 * The trash rules when the database cannot say what the site's five trash options are: the trash is refused, never allowed as
 * "not the front page", "not sticky" or "attachment pages off". Also the union of the two reads (get_option() and the stored row).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\PostWriter;
use Steadhand\Pipeline\TrashRules;

/**
 * Covers TrashRules::blocker(), has_live_children() and the trash writer's checks when the stored option rows are read directly (SPEC
 * section 5, trash-post). The direct read's statement carries the marker /* steadhand:trash_options *\/, so the failures hit that read
 * and not core's get_option() reads. Each failure is made the ways that EditLockFailedReadTest makes them: a query filter that blanks the
 * statement, one that replaces it with rows of the wrong shape, one that makes it fail with an SQL error, stale rows left in last_result,
 * and $wpdb->ready set to false.
 */
final class TrashOptionsFailedReadTest extends TrashTestCase {

	/** Text of the marker in the direct read's statement. */
	private const MARKER = 'steadhand:trash_options';

	/** The refusal for an unreadable stored option row. */
	private const UNREADABLE = 'Steadhand could not check whether this is the site\'s front page, posts page or privacy policy page, or a sticky post. Nothing was changed. Try again.';

	/** The refusal for a protected page. */
	private const PROTECTED = 'This page is the site\'s front page, posts page or privacy policy page, and Steadhand does not trash it. Nothing was changed.';

	/** The refusal for a sticky post. */
	private const STICKY = 'This post is sticky. Trashing it would remove it from the sticky posts, and restoring it would not put it back. Unstick it in WordPress first. Nothing was changed.';

	/**
	 * Puts the options this file changes back to the state a fresh site has.
	 */
	protected function tearDown(): void {
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 0 );
		update_option( 'wp_page_for_privacy_policy', 0 );
		update_option( 'sticky_posts', array() );
		update_option( 'wp_attachment_pages_enabled', 0 );

		parent::tearDown();
	}

	/**
	 * An agent that may trash a draft and a draft page, with no steadhand_publish: a published or live-children check is then made.
	 */
	private function draft_trasher(): int {
		return $this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
	}

	/**
	 * An agent that may trash a published page or post.
	 */
	private function live_trasher(): int {
		return $this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::WRITE_DRAFTS => true,
				Capabilities::PUBLISH      => true,
			)
		);
	}

	/**
	 * A draft page by the fixture administrator.
	 */
	private function draft_page(): int {
		return $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
	}

	/**
	 * What a refused or unchanged call must leave as it was: the state the trash tests compare, and the modified time.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, string>
	 */
	private function snapshot( int $post_id ): array {
		clean_post_cache( $post_id );

		return $this->state( $post_id ) + array( 'modified' => (string) get_post( $post_id )->post_modified_gmt );
	}

	/**
	 * Runs $work while every query that contains $needle is blanked by a query filter, so query() returns false before anything runs.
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
	 * Runs $work while only the $nth query that contains $needle (1 is the first) is blanked. Other queries are left alone.
	 * Returns what $work returned.
	 *
	 * @param string   $needle The text a blanked query contains.
	 * @param int      $nth    Which of those queries is blanked.
	 * @param callable $work   The code to run.
	 */
	private function with_nth_query_blanked( string $needle, int $nth, callable $work ): mixed {
		$seen    = 0;
		$rewrite = static function ( $query ) use ( $needle, $nth, &$seen ) {
			if ( ! str_contains( (string) $query, $needle ) ) {
				return $query;
			}

			++$seen;

			return $seen === $nth ? '' : $query;
		};

		add_filter( 'query', $rewrite );
		try {
			return $work();
		} finally {
			remove_filter( 'query', $rewrite );
		}
	}

	/**
	 * Runs $work while every query that contains $needle is replaced by $replacement, a statement that runs and returns rows of another
	 * shape. Error suppression and last_error are restored.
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
	 * Runs $work while every query that contains $needle fails with an SQL error.
	 *
	 * @param string   $needle The text a failing query contains.
	 * @param callable $work   The code to run.
	 */
	private function with_failing_query( string $needle, callable $work ): void {
		$this->with_statement_replaced(
			$needle,
			'SELECT steadhand_missing_column FROM steadhand_missing_table',
			$work
		);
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

	/**
	 * Runs $work with a pre_option filter that gives $value for the option, so get_option() returns $value and no stored value.
	 *
	 * @param string   $name  Option name.
	 * @param mixed    $value Value get_option() returns.
	 * @param callable $work  The code to run.
	 */
	private function with_option_hidden_or_set( string $name, mixed $value, callable $work ): void {
		$hook = static fn() => $value;

		add_filter( 'pre_option_' . $name, $hook );
		try {
			$work();
		} finally {
			remove_filter( 'pre_option_' . $name, $hook );
		}
	}

	/**
	 * An attachment that is a child of the given page, as an attachment page would be.
	 *
	 * @param int $page Parent page ID.
	 */
	private function attachment_child_of( int $page ): int {
		return (int) wp_insert_attachment(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'application/pdf',
				'post_title'     => 'Specification',
				'post_author'    => $this->admin_id(),
				'post_parent'    => $page,
			),
			false,
			$page
		);
	}


	public function test_control_a_draft_trashes_when_the_direct_read_works(): void {
		$post = $this->draft_post();
		$this->draft_trasher();

		$this->assertIsArray( $this->trash( $post ) );
		$this->assertSame( 'trash', $this->status_of( $post ) );
	}

	public function test_a_draft_is_refused_when_a_query_filter_blanks_the_direct_read_and_is_unchanged(): void {
		$post   = $this->draft_post();
		$agent  = $this->draft_trasher();
		$before = $this->snapshot( $post );

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $post ): void {
				$this->assert_refused( $this->trash( $post ), 'steadhand_update_failed', self::UNREADABLE );
			}
		);

		$this->assertSame( $before, $this->snapshot( $post ), 'The post is unchanged, including its modified time.' );
		$this->assertSame( 'error', $this->latest_row( $agent )['result'], 'The writer refuses inside the call, so the refusal is logged as error, as a pre-check refusal is.' );
	}

	public function test_a_draft_is_refused_when_a_query_filter_blanks_the_direct_read_with_stale_rows_left(): void {
		$post = $this->draft_post();
		$this->draft_trasher();
		$before = $this->snapshot( $post );
		$this->leave_stale_rows();

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $post ): void {
				$this->assert_refused( $this->trash( $post ), 'steadhand_update_failed', self::UNREADABLE );
			}
		);

		$this->assertSame( $before, $this->snapshot( $post ) );
	}

	public function test_a_draft_page_is_refused_by_the_writer_when_a_query_filter_blanks_the_direct_read(): void {
		$page   = $this->draft_page();
		$agent  = $this->draft_trasher();
		$before = $this->snapshot( $page );

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $page ): void {
				$this->assert_refused( $this->trash( $page ), 'steadhand_update_failed', self::UNREADABLE );
			}
		);

		$this->assertSame( $before, $this->snapshot( $page ), 'The page is unchanged.' );
		$this->assertSame( 'error', $this->latest_row( $agent )['result'], 'The permission layer passed the page; the writer refused it inside the call.' );
	}

	public function test_a_draft_is_refused_when_the_direct_read_is_an_sql_error(): void {
		$post = $this->draft_post();
		$this->draft_trasher();
		$before = $this->snapshot( $post );

		$this->with_failing_query(
			self::MARKER,
			function () use ( $post ): void {
				$this->assert_refused( $this->trash( $post ), 'steadhand_update_failed', self::UNREADABLE );
			}
		);

		$this->assertSame( $before, $this->snapshot( $post ) );
	}

	public function test_a_draft_is_refused_when_the_connection_is_not_ready(): void {
		$post = $this->draft_post();
		$this->draft_trasher();
		$before = $this->snapshot( $post );

		$this->with_wpdb_not_ready(
			function () use ( $post ): void {
				$result = $this->trash( $post );

				$this->assertWPError( $result, 'A connection that is not ready must refuse the trash.' );
			}
		);

		$this->assertSame( $before, $this->snapshot( $post ), 'The post is unchanged.' );
	}

	public function test_the_blocker_is_unreadable_when_the_direct_read_is_blanked_or_the_connection_is_not_ready(): void {
		$post = $this->draft_page();

		$this->assertNull( TrashRules::blocker( $post ), 'Control: an ordinary page with the read working has no reason.' );

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $post ): void {
				$this->assertSame( TrashRules::UNREADABLE, TrashRules::blocker( $post ), 'The writer\'s check refuses an unreadable read.' );
				$this->assertNull( TrashRules::protected_page( $post ), 'The permission layer\'s read is get_option() only, so it does not read the table.' );
				$this->assertFalse( TrashRules::is_sticky( $post ), 'The permission layer\'s sticky read is get_option() only.' );
			}
		);

		$this->with_wpdb_not_ready(
			function () use ( $post ): void {
				$this->assertSame( TrashRules::UNREADABLE, TrashRules::blocker( $post ) );
			}
		);
	}

	public function test_a_later_blanked_read_does_not_reuse_the_rows_of_an_earlier_read(): void {
		$post = $this->draft_page();
		$this->assertNull( TrashRules::blocker( $post ), 'Control: a successful read leaves no rows that a later read may reuse.' );
		$this->leave_stale_rows();

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $post ): void {
				$this->assertSame( TrashRules::UNREADABLE, TrashRules::blocker( $post ) );
			}
		);
	}


	public function test_a_row_with_a_missing_column_is_unreadable(): void {
		global $wpdb;

		$post = $this->draft_page();

		$this->with_statement_replaced(
			self::MARKER,
			"SELECT option_name FROM {$wpdb->options} WHERE option_name = 'page_on_front'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test fixture.
			function () use ( $post ): void {
				$this->assertSame( TrashRules::UNREADABLE, TrashRules::blocker( $post ) );
			}
		);
	}

	public function test_a_row_with_an_unknown_option_name_is_unreadable(): void {
		global $wpdb;

		$post   = $this->draft_page();
		$agent  = $this->draft_trasher();
		$before = $this->snapshot( $post );

		$this->with_statement_replaced(
			self::MARKER,
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name = 'blogname'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test fixture: a row for an option the trash rules do not read.
			function () use ( $post ): void {
				$this->assertSame( TrashRules::UNREADABLE, TrashRules::blocker( $post ) );
				// The permission layer reads get_option() only, so it passes the page; the writer's check refuses it before any write.
				$this->assert_refused( $this->trash( $post ), 'steadhand_update_failed', self::UNREADABLE );
			}
		);

		$this->assertSame( $before, $this->snapshot( $post ), 'Nothing is written.' );
		$this->assertSame( 'error', $this->latest_row( $agent )['result'], 'The writer refuses inside the call, so it is logged as error.' );
	}

	public function test_a_row_with_the_option_name_twice_is_unreadable(): void {
		$post = $this->draft_page();

		$this->with_statement_replaced(
			self::MARKER,
			"SELECT 'page_on_front' AS option_name, '0' AS option_value UNION ALL SELECT 'page_on_front' AS option_name, '0' AS option_value", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Test fixture.
			function () use ( $post ): void {
				$this->assertSame( TrashRules::UNREADABLE, TrashRules::blocker( $post ) );
			}
		);
	}

	public function test_a_null_option_value_reads_as_empty_and_the_trash_goes_through(): void {
		$post = $this->draft_post();
		$this->draft_trasher();

		$this->with_statement_replaced(
			self::MARKER,
			"SELECT 'page_on_front' AS option_name, NULL AS option_value", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: a NULL value, which reads as '' (not the front page).
			function () use ( $post ): void {
				$this->assertNull( TrashRules::blocker( $post ), 'A NULL value is read as an empty value, not as a failure.' );
				$this->assertIsArray( $this->trash( $post ) );
			}
		);

		$this->assertSame( 'trash', $this->status_of( $post ) );
	}


	public function test_a_page_named_only_by_the_stored_front_page_row_is_refused(): void {
		$page = $this->draft_page();
		update_option( 'page_on_front', $page );
		$agent  = $this->draft_trasher();
		$before = $this->snapshot( $page );

		$this->with_option_hidden_or_set(
			'page_on_front',
			0,
			function () use ( $page, $before ): void {
				$this->assertSame( 'front', TrashRules::blocker( $page ), 'The stored row names the page, though get_option() hides it.' );
				$this->assert_refused( $this->trash( $page ), 'steadhand_refused_protected_page', self::PROTECTED );
				$this->assertSame( $before, $this->snapshot( $page ) );
			}
		);

		// The permission layer reads get_option() only, which hides the page, so the call passes it and the writer refuses it inside the call.
		$this->assertSame( 'error', $this->latest_row( $agent )['result'], 'The writer refusal is logged as error.' );
	}

	public function test_a_page_named_only_by_the_filtered_front_page_option_is_refused(): void {
		$page  = $this->draft_page();
		$agent = $this->draft_trasher();

		$this->with_option_hidden_or_set(
			'page_on_front',
			$page,
			function () use ( $page ): void {
				$this->assertSame( 'front', TrashRules::blocker( $page ), 'get_option() names the page, though the stored row does not.' );
				$this->assert_refused( $this->trash( $page ), 'steadhand_refused_protected_page', self::PROTECTED );
			}
		);

		$this->assertSame( 'draft', $this->status_of( $page ) );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'], 'The permission layer refuses it, and the refusal is logged as blocked.' );
	}

	public function test_a_page_named_only_by_the_stored_posts_page_row_is_refused(): void {
		$page = $this->draft_page();
		update_option( 'page_for_posts', $page );
		$this->draft_trasher();

		$this->with_option_hidden_or_set(
			'page_for_posts',
			0,
			function () use ( $page ): void {
				$this->assert_refused( $this->trash( $page ), 'steadhand_refused_protected_page', self::PROTECTED );
			}
		);

		$this->assertSame( 'draft', $this->status_of( $page ) );
	}

	public function test_a_page_named_only_by_the_filtered_privacy_option_is_refused(): void {
		$page = $this->draft_page();
		$this->draft_trasher();

		$this->with_option_hidden_or_set(
			'wp_page_for_privacy_policy',
			$page,
			function () use ( $page ): void {
				$this->assert_refused( $this->trash( $page ), 'steadhand_refused_protected_page', self::PROTECTED );
			}
		);

		$this->assertSame( 'draft', $this->status_of( $page ) );
	}

	public function test_a_post_named_only_by_the_stored_sticky_row_is_refused(): void {
		$post = $this->draft_post();
		update_option( 'sticky_posts', array( $post ) );
		$this->draft_trasher();
		$before = $this->snapshot( $post );

		$this->with_option_hidden_or_set(
			'sticky_posts',
			array(),
			function () use ( $post, $before ): void {
				$this->assert_refused( $this->trash( $post ), 'steadhand_refused_sticky_post', self::STICKY );
				$this->assertSame( $before, $this->snapshot( $post ) );
			}
		);
	}

	public function test_a_post_named_only_by_the_filtered_sticky_option_is_refused(): void {
		$post = $this->draft_post();
		$this->draft_trasher();

		$this->with_option_hidden_or_set(
			'sticky_posts',
			array( $post ),
			function () use ( $post ): void {
				$this->assert_refused( $this->trash( $post ), 'steadhand_refused_sticky_post', self::STICKY );
			}
		);

		$this->assertSame( 'draft', $this->status_of( $post ) );
	}

	public function test_a_sticky_value_that_is_not_an_array_is_not_sticky_from_that_source_and_the_trash_goes_through(): void {
		$post = $this->draft_post();
		update_option( 'sticky_posts', 42 );
		$this->draft_trasher();

		$this->assertIsArray( $this->trash( $post ) );
		$this->assertSame( 'trash', $this->status_of( $post ) );
	}


	public function test_missing_option_rows_with_a_clean_read_let_the_trash_go_through(): void {
		$post = $this->draft_post();
		foreach ( TrashRules::FRESH_OPTIONS as $name ) {
			delete_option( $name );
		}
		TrashRules::refresh_options();
		$this->draft_trasher();

		$this->assertNull( TrashRules::blocker( $post ), 'Missing rows are absent options, not a failed read.' );
		$this->assertIsArray( $this->trash( $post ) );
		$this->assertSame( 'trash', $this->status_of( $post ) );
	}

	public function test_has_live_children_is_true_when_the_direct_read_is_blanked(): void {
		$page = $this->draft_page();
		$post = get_post( $page );
		$this->assertFalse( TrashRules::has_live_children( $post ), 'Control: a childless draft page has no live child.' );

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $post ): void {
				$this->assertTrue( TrashRules::has_live_children( $post, true ), 'The writer\'s walk treats a failed direct read as a live child.' );
				$this->assertFalse( TrashRules::has_live_children( $post ), 'The permission layer\'s walk makes no direct read, so the blanked read does not reach it.' );
			}
		);
	}

	public function test_attachment_pages_on_only_in_the_stored_row_make_an_attachment_child_live(): void {
		$page = $this->draft_page();
		$this->attachment_child_of( $page );
		update_option( 'wp_attachment_pages_enabled', 1 );
		$post = get_post( $page );

		$this->with_option_hidden_or_set(
			'wp_attachment_pages_enabled',
			0,
			function () use ( $post ): void {
				$this->assertTrue( TrashRules::has_live_children( $post, true ), 'The stored row says attachment pages are on.' );
				$this->assertFalse( TrashRules::has_live_children( $post ), 'The permission layer reads get_option() only, which hides it.' );
			}
		);
	}

	public function test_attachment_pages_on_only_through_the_filter_make_an_attachment_child_live(): void {
		$page = $this->draft_page();
		$this->attachment_child_of( $page );
		update_option( 'wp_attachment_pages_enabled', 0 );
		$post = get_post( $page );

		$this->with_option_hidden_or_set(
			'wp_attachment_pages_enabled',
			1,
			function () use ( $post ): void {
				$this->assertTrue( TrashRules::has_live_children( $post ), 'get_option() says attachment pages are on.' );
				$this->assertTrue( TrashRules::has_live_children( $post, true ), 'The writer also reads get_option().' );
			}
		);
	}

	public function test_attachment_pages_off_in_both_sources_leave_an_attachment_child_not_live(): void {
		$page = $this->draft_page();
		$this->attachment_child_of( $page );
		update_option( 'wp_attachment_pages_enabled', 0 );

		$this->assertFalse( TrashRules::has_live_children( get_post( $page ) ) );
		$this->assertFalse( TrashRules::has_live_children( get_post( $page ), true ) );
	}

	public function test_the_trash_of_a_page_with_an_attachment_child_is_refused_when_the_stored_row_turns_attachment_pages_on(): void {
		$page = $this->draft_page();
		$this->attachment_child_of( $page );
		update_option( 'wp_attachment_pages_enabled', 1 );
		$agent  = $this->draft_trasher();
		$before = $this->snapshot( $page );

		$this->with_option_hidden_or_set(
			'wp_attachment_pages_enabled',
			0,
			function () use ( $page, $before, $agent ): void {
				$result = $this->trash( $page );

				$this->assert_refused( $result, 'steadhand_refused_live_children' );
				$this->assertSame( $before, $this->snapshot( $page ) );
				$this->assertSame( 'error', $this->latest_row( $agent )['result'], 'The writer\'s walk refuses inside the call, so it is logged as error.' );
			}
		);
	}


	public function test_the_writer_refuses_an_unreadable_read_before_any_write(): void {
		$post   = $this->draft_post();
		$before = $this->snapshot( $post );
		$this->draft_trasher();

		$result = $this->in_write(
			fn(): mixed => $this->with_blanked_query_returning(
				self::MARKER,
				static fn(): mixed => PostWriter::trash( $post, static fn(): bool => true )
			)
		);

		$this->assert_refused( $result, 'steadhand_update_failed', self::UNREADABLE );
		$this->assertSame( $before, $this->snapshot( $post ) );
	}

	public function test_the_writer_refuses_when_the_second_check_before_the_write_cannot_read(): void {
		$post   = $this->draft_page();
		$before = $this->snapshot( $post );
		$this->draft_trasher();

		// For a draft page, with no publish, the writer reads the stored rows three times: the first check, the live-children walk
		// (locked() asks it for a hierarchical post the agent may not write live), and the check right before the write. Only the
		// third read is blanked, so a failure there must stop the write.
		$result = $this->in_write(
			fn(): mixed => $this->with_nth_query_blanked(
				self::MARKER,
				3,
				static fn(): mixed => PostWriter::trash( $post, static fn(): bool => true )
			)
		);

		$this->assert_refused( $result, 'steadhand_update_failed', self::UNREADABLE );
		$this->assertSame( $before, $this->snapshot( $post ), 'The post was not written: the write stopped before it.' );
	}

	/**
	 * Runs $work with the direct read blanked and returns what $work returned.
	 *
	 * @param string   $needle The text a blanked query contains.
	 * @param callable $work   The code to run.
	 */
	private function with_blanked_query_returning( string $needle, callable $work ): mixed {
		$result = null;
		$this->with_blanked_query(
			$needle,
			static function () use ( $work, &$result ): void {
				$result = $work();
			}
		);

		return $result;
	}
}
