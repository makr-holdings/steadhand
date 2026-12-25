<?php
/**
 * Update-post refuses a call whose stored row cannot be confirmed, and writes nothing. A blanked read of the row for changes() is
 * tried in three places: in snapshot() on a page whose template the theme lacks, in snapshot() on an ordinary post (where a missing
 * revision would be the harm), and in execute() after the row has been confirmed (where the call must not be taken as "no change").
 *
 * Each negative test shows its controls first, and shows that its fault really happened. Every filter is removed by tearDown().
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\UpdatePost;
use Steadhand\Capabilities;

/**
 * The update-post write path when the stored row of the post cannot be read.
 */
final class UpdatePostUnconfirmedRowTest extends PostWriteTestCase {

	use ReadFaults;

	/**
	 * Removes the query filters this class added, then the fixtures of the base class.
	 */
	protected function tearDown(): void {
		$this->clear_faults();
		parent::tearDown();
	}

	/**
	 * Calls update-post to change the title of one post, and returns the MCP tool result.
	 *
	 * @param int    $post  The post.
	 * @param string $title The new title.
	 * @return array<string, mixed>
	 */
	private function update_title( int $post, string $title ): array {
		return $this->tool_result(
			'steadhand-update-post',
			array(
				'id'    => $post,
				'title' => $title,
			)
		);
	}

	/**
	 * Blanks each statement that reads the stored row for changes(), when changes() is called from $caller, and counts them.
	 *
	 * @param string $caller The method that calls changes(): 'snapshot' or 'execute'.
	 * @param int    $count  Incremented for each blanked statement.
	 */
	private function blank_row_read_for_changes( string $caller, int &$count ): void {
		$this->add_fault_hook(
			function ( $query ) use ( $caller, &$count ) {
				if ( ! str_contains( (string) $query, 'steadhand:post_row' ) ) {
					return $query;
				}

				$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
				foreach ( $frames as $index => $frame ) {
					if ( 'changes' !== ( $frame['function'] ?? '' ) || UpdatePost::class !== ( $frame['class'] ?? '' ) ) {
						continue;
					}

					$next_caller = (string) ( $frames[ $index + 1 ]['function'] ?? '' );
					if ( $caller === $next_caller ) {
						++$count;

						return '';
					}
				}

				return $query;
			}
		);
	}

	/**
	 * A page whose stored template the active theme does not have.
	 *
	 * @param string $title The page title.
	 * @return int
	 */
	private function page_without_its_template( string $title ): int {
		$page = $this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => $title,
			)
		);
		update_post_meta( $page, '_wp_page_template', 'steadhand-missing-template.php' );

		return $page;
	}

	/**
	 * A blank row read in snapshot(), on a page whose template the theme lacks, refuses the call. The template refusal is not given
	 * (the post is not confirmed), the title is not written, and nothing else is written either.
	 */
	public function test_a_blank_row_read_in_snapshot_on_a_page_without_its_template_is_refused_and_nothing_is_written(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		// Control: the same call with no fault is refused for the template, which is the refusal the write path gives.
		$control = $this->page_without_its_template( 'Control' );
		$healthy = $this->update_title( $control, 'Changed' );
		$this->assertTrue( $healthy['isError'], 'Control: a healthy call is refused for the missing template.' );
		$this->assertSame( 'steadhand_refused_invalid_template', $this->refusal_code( $healthy ) );
		$this->assertSame( 'Control', $this->row( $control )['post_title'] );

		$page  = $this->page_without_its_template( 'Old' );
		$reads = 0;
		$this->blank_row_read_for_changes( 'snapshot', $reads );
		$result = $this->update_title( $page, 'New' );
		$this->clear_faults();

		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the stored-row read.' );
		$this->assertTrue( $result['isError'], 'A row that cannot be confirmed is refused, not taken for "nothing to change".' );
		$this->assertSame( 'Old', $this->row( $page )['post_title'], 'The title is not written.' );
	}

	/**
	 * Blanks each statement that is made from authorize_object() when it is called by snapshot(), and counts them.
	 *
	 * @param int $count Incremented for each blanked statement.
	 */
	private function blank_reads_of_authorize_in_snapshot( int &$count ): void {
		$this->add_fault_hook(
			function ( $query ) use ( &$count ) {
				if ( ! str_contains( (string) $query, 'steadhand:post_' ) ) {
					return $query;
				}

				$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
				foreach ( $frames as $index => $frame ) {
					if ( 'authorize_object' !== ( $frame['function'] ?? '' ) || UpdatePost::class !== ( $frame['class'] ?? '' ) ) {
						continue;
					}

					if ( 'snapshot' === (string) ( $frames[ $index + 1 ]['function'] ?? '' ) ) {
						++$count;

						return '';
					}
				}

				return $query;
			}
		);
	}

	/**
	 * A failed read of the object check in snapshot(), on a page whose template the theme lacks, must still refuse the call with the template
	 * refusal, or with another refusal, and write nothing. snapshot() stored no refusal, so execute() authorized again, found none, and wrote
	 * the title and reported a partial update.
	 */
	public function test_a_failed_object_check_in_snapshot_on_a_page_without_its_template_refuses_and_writes_nothing(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		// Control: the same call with no fault is refused for the template, which is the refusal the write path gives.
		$control = $this->page_without_its_template( 'Control' );
		$healthy = $this->update_title( $control, 'Changed' );
		$this->assertSame( 'steadhand_refused_invalid_template', $this->refusal_code( $healthy ), 'Control: a healthy call is refused for the missing template.' );

		$page  = $this->page_without_its_template( 'Old' );
		$reads = 0;
		$this->blank_reads_of_authorize_in_snapshot( $reads );
		$result = $this->update_title( $page, 'New' );
		$this->clear_faults();

		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked a read made by the object check in snapshot().' );
		$this->assertTrue( $result['isError'], 'The call is refused, not reported as a partial update.' );
		$this->assertNotSame( 'steadhand_update_partial', $this->refusal_code( $result ), 'A refusal before the write is not a partial update.' );
		$this->assertSame( 'Old', $this->row( $page )['post_title'], 'The title is not written.' );
	}

	/**
	 * A blank row read in snapshot() on an ordinary post refuses the call, saves no revision and writes no title. Without the refusal the
	 * write would go ahead with no snapshot, so the undo would be lost.
	 */
	public function test_a_blank_row_read_in_snapshot_on_an_ordinary_post_is_refused_and_no_revision_is_saved(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$control = $this->admin_post( array( 'post_title' => 'Control' ) );
		$healthy = $this->update_title( $control, 'Changed' );
		$this->assertFalse( $healthy['isError'], 'Control: a healthy call changes the post.' );
		$this->assertSame( 'Changed', $this->row( $control )['post_title'] );

		$post   = $this->admin_post( array( 'post_title' => 'Old' ) );
		$before = $this->revision_ids( $post );
		$reads  = 0;
		$this->blank_row_read_for_changes( 'snapshot', $reads );
		$result = $this->update_title( $post, 'New' );
		$this->clear_faults();

		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the stored-row read.' );
		$this->assertTrue( $result['isError'], 'A row that cannot be confirmed is refused.' );
		$this->assertSame( 'Old', $this->row( $post )['post_title'], 'The title is not written.' );
		$this->assertSame( $before, $this->revision_ids( $post ), 'No revision is saved for a call that is refused.' );
	}

	/**
	 * The row is confirmed once, in execute(), and the changes are taken from that post. A blank read in the changes is no longer made, so the write
	 * goes ahead on the confirmed row and reports the change. On the earlier code the second read returned "no change", with no error.
	 */
	public function test_a_blank_row_read_during_execute_does_not_stop_a_write_of_a_confirmed_row(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );
		$post = $this->admin_post( array( 'post_title' => 'Old' ) );

		$reads = 0;
		$this->blank_row_read_for_changes( 'execute', $reads );
		$result = $this->update_title( $post, 'New' );
		$this->clear_faults();

		$this->assertSame( 0, $reads, 'execute() reads the row once, when it confirms it, and does not read it again for the changes.' );
		$this->assertFalse( $result['isError'], 'The confirmed write is not refused, and it is not reported as an unchanged post.' );
		$this->assertTrue( $result['structuredContent']['changed'] ?? false, 'The output says the post changed.' );
		$this->assertSame( 'New', $this->row( $post )['post_title'], 'The title is written.' );
	}
}
