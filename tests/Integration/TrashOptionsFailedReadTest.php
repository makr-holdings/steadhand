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

	private const UPDATE = 'steadhand/update-post';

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
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'], 'The object check refuses the page before the write, and names the unreadable row there, so it is logged as blocked, as a protected page\'s refusal is.' );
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
		$page = $this->draft_page();
		$this->draft_trasher();
		$before = $this->snapshot( $page );

		// The writer is called directly, with the caller's check passing: its own refusal is what this test proves.
		$this->with_blanked_query(
			self::MARKER,
			function () use ( $page ): void {
				$result = $this->in_write( static fn(): mixed => PostWriter::trash( $page, static fn(): bool => true ) );

				$this->assert_refused( $result, 'steadhand_update_failed', self::UNREADABLE );
			}
		);

		$this->assertSame( $before, $this->snapshot( $page ), 'The page is unchanged.' );
		$this->assertSame( 'draft', (string) get_post_status( $page ) );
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

	public function test_a_draft_trash_is_refused_with_an_error_when_the_connection_is_not_ready(): void {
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
				// The object check names the unreadable row first, with the writer's own text and code; the writer would refuse it too.
				$this->assert_refused( $this->trash( $post ), 'steadhand_update_failed', self::UNREADABLE );
			}
		);

		$this->assertSame( $before, $this->snapshot( $post ), 'Nothing is written.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'], 'The object check names the unreadable row, so the refusal is logged as blocked, as a protected page\'s is.' );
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
				$this->assertSame( 'blocked', $this->latest_row( $agent )['result'], 'The object check reads the stored row as on and refuses the page before the write, so it is logged as blocked.' );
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
	 * Runs $work with the marked read returning the given rows, each a literal option_name and option_value pair. Values are prepared.
	 *
	 * @param array<int, array{0: string, 1: string}> $rows The rows, in order.
	 * @param callable                                $work The code to run.
	 */
	private function with_stored_rows( array $rows, callable $work ): void {
		global $wpdb;

		$selects = array();
		foreach ( $rows as $row ) {
			$selects[] = $wpdb->prepare( 'SELECT %s AS option_name, %s AS option_value', $row[0], $row[1] );
		}

		$this->with_statement_replaced( self::MARKER, implode( ' UNION ALL ', $selects ), $work );
	}

	public function test_a_stored_array_in_page_on_front_does_not_make_post_one_protected(): void {
		$this->with_stored_rows(
			array( array( 'page_on_front', 'a:1:{i:0;i:1;}' ) ),
			function (): void {
				$this->assertNull( TrashRules::blocker( 1 ), 'An array cannot cast to ID 1, so post 1 is not the front page from this row.' );
			}
		);
	}

	public function test_a_serialized_object_in_sticky_posts_is_an_empty_list_and_names_no_post(): void {
		$this->with_stored_rows(
			array( array( 'sticky_posts', 'O:8:"stdClass":1:{s:1:"x";i:5;}' ) ),
			function (): void {
				$this->assertNull( TrashRules::blocker( 5 ), 'An object is an empty list from this row: nothing is instantiated and no post is named.' );
			}
		);
	}

	public function test_a_sticky_list_of_string_ids_and_a_flat_int_list_name_those_posts(): void {
		$this->with_stored_rows(
			array( array( 'sticky_posts', 'a:2:{i:0;s:2:"12";i:1;s:1:"7";}' ) ),
			function (): void {
				$this->assertSame( 'sticky', TrashRules::blocker( 12 ) );
				$this->assertSame( 'sticky', TrashRules::blocker( 7 ) );
				$this->assertNull( TrashRules::blocker( 999999 ), 'A post not in the list is not sticky.' );
			}
		);

		$this->with_stored_rows(
			array( array( 'sticky_posts', 'a:1:{i:0;i:9;}' ) ),
			function (): void {
				$this->assertSame( 'sticky', TrashRules::blocker( 9 ) );
			}
		);
	}

	public function test_a_row_whose_name_differs_only_in_case_is_read(): void {
		$page = $this->draft_page();

		$this->with_stored_rows(
			array( array( 'Page_On_Front', (string) $page ) ),
			function () use ( $page ): void {
				$this->assertSame( 'front', TrashRules::blocker( $page ), 'The row is read under the canonical name.' );
			}
		);
	}

	public function test_duplicate_rows_do_not_refuse_an_ordinary_post(): void {
		$post = $this->draft_post();
		$this->draft_trasher();

		$this->with_stored_rows(
			array( array( 'page_on_front', '0' ), array( 'page_on_front', '0' ) ),
			function () use ( $post ): void {
				$this->assertNull( TrashRules::blocker( $post ), 'Two rows that both name no post refuse nothing.' );
				$this->assertIsArray( $this->trash( $post ), 'The ordinary post is trashed.' );
			}
		);

		$this->assertSame( 'trash', $this->status_of( $post ) );
	}

	public function test_duplicate_rows_refuse_when_either_copy_names_the_page(): void {
		$page = $this->draft_page();

		$this->with_stored_rows(
			array( array( 'page_on_front', '0' ), array( 'page_on_front', (string) $page ) ),
			function () use ( $page ): void {
				$this->assertSame( 'front', TrashRules::blocker( $page ), 'The second row names the page.' );
			}
		);

		$this->with_stored_rows(
			array( array( 'page_on_front', (string) $page ), array( 'page_on_front', '0' ) ),
			function () use ( $page ): void {
				$this->assertSame( 'front', TrashRules::blocker( $page ), 'The first row names the page.' );
			}
		);

		$this->with_stored_rows(
			array( array( 'sticky_posts', 'a:0:{}' ), array( 'sticky_posts', 'a:1:{i:0;i:' . $page . ';}' ) ),
			function () use ( $page ): void {
				$this->assertSame( 'sticky', TrashRules::blocker( $page ), 'The second sticky row names the page.' );
			}
		);
	}

	public function test_each_attachment_off_spelling_is_off_and_other_values_are_on(): void {
		$page = $this->draft_page();
		$this->attachment_child_of( $page );
		$parent = get_post( $page );

		foreach ( array( '', '0', 'i:0;', 'b:0;', 'd:0;', 'a:0:{}', 's:1:"0";', 's:0:"";', 'N;' ) as $off ) {
			$this->with_stored_rows(
				array( array( 'wp_attachment_pages_enabled', $off ) ),
				function () use ( $parent, $off ): void {
					$this->assertFalse( TrashRules::has_live_children( $parent, true ), 'Off spelling: "' . $off . '".' );
				}
			);
		}

		foreach ( array( 'yes', '1', 'i:1;' ) as $on ) {
			$this->with_stored_rows(
				array( array( 'wp_attachment_pages_enabled', $on ) ),
				function () use ( $parent, $on ): void {
					$this->assertTrue( TrashRules::has_live_children( $parent, true ), 'On value: "' . $on . '".' );
				}
			);
		}
	}

	public function test_blocker_names_a_privacy_page_named_only_by_the_stored_row(): void {
		$page = $this->draft_page();

		$this->with_stored_rows(
			array( array( 'wp_page_for_privacy_policy', (string) $page ) ),
			function () use ( $page ): void {
				$this->assertSame( 'privacy', TrashRules::blocker( $page ) );
			}
		);
	}

	public function test_blocker_names_a_sticky_post_named_only_by_the_get_option_filter(): void {
		$post = $this->draft_post();

		$this->with_option_hidden_or_set(
			'sticky_posts',
			array( $post ),
			function () use ( $post ): void {
				$this->assertSame( 'sticky', TrashRules::blocker( $post ) );
			}
		);
	}

	public function test_blocker_names_a_privacy_page_named_only_by_the_get_option_filter(): void {
		$page = $this->draft_page();

		$this->with_option_hidden_or_set(
			'wp_page_for_privacy_policy',
			$page,
			function () use ( $page ): void {
				$this->assertSame( 'privacy', TrashRules::blocker( $page ) );
			}
		);
	}

	/**
	 * A draft page with a draft child. The child is not live, so only the unreadable read can make the walk refuse.
	 *
	 * @return int The page.
	 */
	private function draft_page_with_a_draft_child(): int {
		$page = $this->draft_page();
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $page,
			)
		);

		return $page;
	}

	public function test_a_slug_change_of_a_page_with_a_child_is_refused_when_the_stored_rows_cannot_be_read(): void {
		$page = $this->draft_page_with_a_draft_child();
		$this->draft_trasher();
		$before = $this->snapshot( $page );

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $page, $before ): void {
				$result = $this->execute_ability(
					self::UPDATE,
					array(
						'id'   => $page,
						'slug' => 'moved-page',
					)
				);

				$this->assert_refused( $result, 'steadhand_refused_live_children' );
				$this->assertSame( $before, $this->snapshot( $page ), 'The slug change is not written.' );
			}
		);

		$title = $this->execute_ability(
			self::UPDATE,
			array(
				'id'    => $page,
				'title' => 'Retitled page',
			)
		);
		$this->assertFalse( $title instanceof \WP_Error, 'A title-only update is not a slug change and goes through.' );
		$this->assertSame( 'Retitled page', get_post( $page )->post_title );
	}

	public function test_a_restore_of_a_page_with_a_child_is_refused_when_the_stored_rows_cannot_be_read_and_succeeds_on_retry(): void {
		$page = $this->draft_page_with_a_draft_child();
		$this->draft_trasher();
		$this->assertIsArray( $this->trash( $page ), 'Control: the agent trashes its draft page, whose child is not live.' );

		$this->with_blanked_query(
			self::MARKER,
			function () use ( $page ): void {
				$this->assert_refused( $this->restore( $page ), 'steadhand_refused_live_children' );
			}
		);

		$this->assertSame( 'trash', $this->status_of( $page ), 'The page stays in the trash.' );
		$this->assertIsArray( $this->restore( $page ), 'The retry, with the read working, goes through.' );
		$this->assertSame( 'draft', $this->status_of( $page ) );
	}

	public function test_a_publisher_restore_of_a_page_whose_slug_cannot_be_checked_is_refused_and_succeeds_on_retry(): void {
		// Core's slug check is unverifiable when the wp_unique_post_slug filters are stripped (the same outcome as DraftParentLiveChildrenTest
		// uses). Then held_slug() gives '' and restore_would_leave_no_slug() walks the children, which with the read blanked answers true.
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'held-page',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $page,
			)
		);
		$this->live_trasher();
		$this->assertIsArray( $this->trash( $page ), 'Control: the publisher trashes its draft page.' );

		$strip = static function ( string $slug ) use ( &$strip ): string {
			remove_all_filters( 'wp_unique_post_slug' );
			add_filter( 'wp_unique_post_slug', $strip, 1, 4 );

			return $slug;
		};
		add_filter( 'wp_unique_post_slug', $strip, 1, 4 );
		try {
			$this->with_blanked_query(
				self::MARKER,
				function () use ( $page ): void {
					$this->assert_refused( $this->restore( $page ), 'steadhand_update_failed' );
				}
			);
			$this->assertSame( 'trash', $this->status_of( $page ), 'The page stays in the trash.' );
		} finally {
			remove_all_filters( 'wp_unique_post_slug' );
		}

		$this->assertIsArray( $this->restore( $page ), 'The retry, with the read working and the slug check back, goes through.' );
		$this->assertSame( 'draft', $this->status_of( $page ) );
	}

	/**
	 * Runs $work with the stored sticky_posts row set to $raw, and get_option() hiding the option, so only the stored row can name a post.
	 *
	 * @param string   $raw  The stored string.
	 * @param callable $work The code to run.
	 */
	private function with_stored_sticky_hidden( string $raw, callable $work ): void {
		$this->with_stored_rows(
			array( array( 'sticky_posts', $raw ) ),
			function () use ( $work ): void {
				$this->with_option_hidden_or_set( 'sticky_posts', array(), $work );
			}
		);
	}

	public function test_a_stored_sticky_list_with_an_odd_entry_still_names_the_post_and_the_writer_refuses(): void {
		$post = $this->draft_post();
		$this->draft_trasher();
		$before = $this->snapshot( $post );

		$lists = array(
			array( $post, '' ),
			array( $post, false ),
			array( $post, null ),
			array( $post, -3 ),
			array( $post, array( 1 ) ),
			array( array( 1 ), $post ),
			array( '', $post ),
		);
		foreach ( $lists as $list ) {
			$this->with_stored_sticky_hidden(
				serialize( $list ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture: the stored form of a list.
				function () use ( $post ): void {
					$this->assertSame( 'sticky', TrashRules::blocker( $post ), 'The stored list names the post beside an odd entry.' );
				}
			);
		}

		// A stored value with a space before it is decoded as core decodes it: trimmed first.
		$this->with_stored_sticky_hidden(
			' ' . serialize( array( $post ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture.
			function () use ( $post ): void {
				$this->assertSame( 'sticky', TrashRules::blocker( $post ), 'A leading space does not hide the list.' );
			}
		);

		$this->with_stored_sticky_hidden(
			serialize( array( $post, '' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture.
			function () use ( $post, $before ): void {
				$this->assert_refused( $this->trash( $post ), 'steadhand_refused_sticky_post', self::STICKY );
				$this->assertSame( $before, $this->snapshot( $post ), 'The post is unchanged.' );
			}
		);
	}

	public function test_a_stored_sticky_list_of_10001_entries_still_names_the_post(): void {
		$post = $this->draft_post();
		$list = range( 1, 10001 );

		$list[10000] = $post;

		$this->with_stored_sticky_hidden(
			serialize( $list ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture: a list longer than a regex could read.
			function () use ( $post ): void {
				$this->assertSame( 'sticky', TrashRules::blocker( $post ) );
			}
		);
	}

	public function test_stored_ids_are_read_as_core_casts_them(): void {
		foreach ( array( ' 12', '12abc', 'd:12;', 's:3:" 12";', 'i:12;' ) as $raw ) {
			$this->with_stored_rows(
				array( array( 'page_on_front', $raw ) ),
				function () use ( $raw ): void {
					$this->assertSame( 'front', TrashRules::blocker( 12 ), 'Stored as ' . $raw . ', the ID is 12.' );
				}
			);
		}
	}

	public function test_an_array_or_an_object_stored_as_an_id_names_no_post(): void {
		$this->with_stored_rows(
			array( array( 'page_on_front', serialize( array( 1 ) ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture.
			function (): void {
				$this->assertNull( TrashRules::blocker( 1 ), 'An array does not cast to post 1.' );
				$this->assertNull( TrashRules::blocker( 12 ) );
			}
		);

		TrashOptionsWakeupProbe::$wakeups = 0;

		$raw = serialize( new TrashOptionsWakeupProbe() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture: an object of a class with __wakeup().

		unserialize( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Control: an ordinary unserialize runs __wakeup().
		$this->assertSame( 1, TrashOptionsWakeupProbe::$wakeups, 'Control: __wakeup() runs for an ordinary unserialize.' );
		TrashOptionsWakeupProbe::$wakeups = 0;

		$this->with_stored_rows(
			array( array( 'page_on_front', $raw ), array( 'sticky_posts', $raw ) ),
			function (): void {
				$this->assertNull( TrashRules::blocker( 12 ), 'An object names no post, as an ID and as a sticky list.' );
				$this->assertNull( TrashRules::blocker( 1 ) );
			}
		);
		$this->assertSame( 0, TrashOptionsWakeupProbe::$wakeups, 'The stored object is not instantiated, so __wakeup() does not run.' );
	}

	public function test_an_option_row_with_a_trailing_space_name_is_read_under_the_canonical_name(): void {
		$page = $this->draft_page();

		$this->with_stored_rows(
			array( array( ' page_on_front ', (string) $page ) ),
			function () use ( $page ): void {
				$this->assertSame( 'front', TrashRules::blocker( $page ), 'The name is trimmed, then compared without case.' );
			}
		);
	}

	/**
	 * A live restore of a childless page, lowered to pending by a plugin. The restore's slug is checked before the write, for the live
	 * status it asks for, so the blanked first held-slug read refuses it before anything is written: the page stays in the trash, with
	 * its slug and status.
	 */
	public function test_a_live_restore_lowered_to_pending_is_refused_before_the_write_when_its_slug_cannot_be_checked(): void {
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'live-parent',
			)
		);
		$this->live_trasher();
		$this->assertIsArray( $this->trash( $parent ), 'Control: the publisher trashes the live parent.' );
		$trashed_slug = (string) get_post( $parent )->post_name;

		$lowered = 0;
		$lower   = static function ( array $data, array $postarr ) use ( $parent, &$lowered ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $parent && 'publish' === ( $data['post_status'] ?? '' ) ) {
				++$lowered;
				$data['post_status'] = 'pending';
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $lower, 10, 2 );

		$out = null;
		try {
			$this->with_nth_query_blanked(
				'steadhand:held_slug',
				1,
				function () use ( &$out, $parent ): void {
					$out = $this->restore( $parent );
				}
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $lower, 10 );
		}

		$this->assert_refused( $out, 'steadhand_refused_slug_unchecked' );
		$this->assertSame( 0, $lowered, 'Nothing was written, so the lowering save never ran.' );
		$this->assertSame( 'trash', $this->status_of( $parent ) );
		clean_post_cache( $parent );
		$this->assertSame( $trashed_slug, (string) get_post( $parent )->post_name, 'The page keeps the slug it had in the trash.' );
	}

	/**
	 * The partial path, kept covered: the restore's own check passes, a plugin lowers it to pending, and the held-slug read made during the
	 * write is blanked, together with the marked options read, so the backstop's walk answers true. The page is left restored with no slug.
	 */
	public function test_a_live_restore_lowered_to_pending_whose_slug_is_lost_during_the_write_is_a_partial_error(): void {
		// A childless page: only the unreadable read makes the backstop's walk answer true.
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'live-parent',
			)
		);
		$this->live_trasher();
		$this->assertIsArray( $this->trash( $parent ), 'Control: the publisher trashes the live parent.' );

		$lower = static function ( array $data, array $postarr ) use ( $parent ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $parent && 'publish' === ( $data['post_status'] ?? '' ) ) {
				$data['post_status'] = 'pending';
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $lower, 10, 2 );

		$out = null;
		try {
			// The check's read (the first) passes. The write's read (the second) is blanked, and so is the marked options read.
			$this->with_nth_query_blanked(
				'steadhand:held_slug',
				2,
				function () use ( &$out, $parent ): void {
					$this->with_blanked_query(
						self::MARKER,
						function () use ( &$out, $parent ): void {
							$out = $this->restore( $parent );
						}
					);
				}
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $lower, 10 );
		}

		$this->assert_refused( $out, 'steadhand_update_partial' );
		$this->assertSame( 'pending', $this->status_of( $parent ) );
		clean_post_cache( $parent );
		$this->assertSame( '', (string) get_post( $parent )->post_name, 'The page has no slug.' );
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
