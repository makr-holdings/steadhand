<?php
/**
 * The change-log reads that must not take a failed read, or another entry's, post's or user's object, for its answer. Covered here:
 * the table and column checks that decide whether the log is ready (Schema::ready(), Schema::exists()), the agent name the entry view
 * shows (LogScreen), and the post, revision, featured image and term reads of the entry diff (EntryDiff::for_entry()).
 *
 * Each negative test first shows that its fault really happened, so a pass cannot come from another cause. Each control runs with the
 * same fixtures and no fault. Every filter and cache entry added is removed by tearDown().
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\EntryDiff;
use Steadhand\Admin\LogScreen;
use Steadhand\Capabilities;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Log\Schema;
use Steadhand\Plugin;

/**
 * Log-table, log-screen and entry-diff reads that take a failed read, or another object, as a result they must not give.
 */
final class LogReadsBatchTest extends PostWriteTestCase {

	use ReadFaults;

	private const UPDATE   = 'steadhand/update-post';
	private const FEATURED = 'steadhand/set-featured-image';
	private const TERMS    = 'steadhand/set-post-terms';

	protected function tearDown(): void {
		$this->clear_faults();
		$_GET = array();
		parent::tearDown();
	}

	/**
	 * A paragraph block, as the content of a post.
	 *
	 * @param string $text The text.
	 * @return string
	 */
	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * The change-log row of an entry, as DbLogger::find_any() returns it, for the latest entry of a user.
	 *
	 * @param int $user_id The agent.
	 * @return array<string, mixed>
	 */
	private function entry_of( int $user_id ): array {
		$row = $this->latest_row( $user_id );
		$any = ( new DbLogger() )->find_any( (int) $row['id'] );
		$this->assertIsArray( $any );

		return $any;
	}

	/**
	 * A draft of the administrator's, changed by an agent through update-post. Returns the post and the entry the change logged.
	 *
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function updated_post(): array {
		$agent = $this->act_as_agent();
		$post  = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Before title',
				'post_content' => self::paragraph( 'Before' ),
				'post_excerpt' => 'Before excerpt',
			)
		);
		$this->execute_ability(
			self::UPDATE,
			array(
				'id'      => $post,
				'title'   => 'After title',
				'content' => self::paragraph( 'After' ),
			)
		);

		return array( $post, $this->entry_of( $agent ) );
	}

	/**
	 * The rendered entry view of the change log, for the administrator or for the given viewer.
	 *
	 * @param int      $entry  The entry ID.
	 * @param int|null $viewer The viewer, or null for the administrator.
	 * @return string
	 */
	private function render_entry( int $entry, ?int $viewer = null ): string {
		wp_set_current_user( $viewer ?? $this->admin_id() );
		$_GET = array( 'entry' => (string) $entry );

		$screen = new LogScreen( new DbLogger(), ( new Plugin() )->registry() );
		ob_start();
		try {
			$screen->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * The change-log list, rendered for the administrator.
	 *
	 * @return string
	 */
	private function render_list(): string {
		wp_set_current_user( $this->admin_id() );
		$_GET = array();

		$screen = new LogScreen( new DbLogger(), ( new Plugin() )->registry() );
		ob_start();
		try {
			$screen->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	// Schema: the table and column checks.

	/**
	 * Schema::ready is false when the table check fails, even when an earlier query left a value behind.
	 */
	public function test_ready_is_false_when_the_table_check_fails_even_after_an_earlier_query_left_a_value(): void {
		$this->assertTrue( Schema::ready(), 'Control: the change-log table is ready.' );

		$reads = 0;
		$this->blank_shape( 'SHOW TABLES', '', '', 'leftover', $reads );

		$this->assertFalse( Schema::ready(), 'A failed table check is not a ready table, even with a value left by an earlier query.' );
		$this->assertFalse( Schema::exists(), 'A failed table check is not an existing table.' );
		$this->assertSame( 2, $reads, 'The fault must have blanked both table checks.' );
	}

	public function test_ready_is_false_when_the_column_check_fails_after_an_earlier_query_listed_every_column(): void {
		$this->assertTrue( Schema::ready(), 'Control: the change-log table is ready.' );

		$names = array_merge( array( Schema::table() ), Schema::REQUIRED_COLUMNS );
		$union = implode( ' UNION ALL ', array_map( static fn( string $name ): string => "SELECT '$name' AS name", $names ) );
		$reads = 0;

		// The table check returns the table name and every required column, so the rows an unchecked column read would take are the
		// required columns themselves. The column read is then blanked.
		$hook = static function ( $query ) use ( $union, &$reads ) {
			$original = (string) $query;
			$trimmed  = ltrim( $original );
			if ( str_starts_with( $trimmed, 'SHOW TABLES' ) ) {
				return "SELECT name FROM ( $union ) AS names";
			}

			if ( str_starts_with( $trimmed, 'SHOW COLUMNS' ) ) {
				++$reads;

				return '';
			}

			return $original;
		};
		$this->add_fault_hook( $hook );

		$this->assertFalse( Schema::ready(), 'A failed column check is not a ready table.' );
		$this->assertSame( 1, $reads, 'The fault must have blanked the column read.' );
	}

	// LogScreen: the agent name.

	/**
	 * An entry names its agent by the login of that user only.
	 */
	public function test_an_entry_names_its_agent_by_the_login_of_that_user_only(): void {
		$agent       = $this->act_as_agent();
		$other       = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_login' => 'unrelated' . strtolower( wp_generate_password( 8, false ) ),
			)
		);
		$login       = get_userdata( $agent )->user_login;
		$other_login = get_userdata( $other )->user_login;
		$entry       = $this->insert_row(
			array(
				'user_id'     => $agent,
				'agent_label' => 'Bot',
				'ability'     => 'steadhand/get-site-info',
				'result'      => Entry::RESULT_OK,
				'message'     => 'A read',
			)
		);

		$this->assertStringContainsString( $login, $this->render_entry( $entry ), 'Control: the entry names its own agent.' );

		$this->poison( $agent, 'users', get_userdata( $other ) );
		$html = $this->render_entry( $entry );

		$this->assertStringNotContainsString( $other_login, $html, 'An entry must not name another user, read through the cache.' );
		$this->assertStringContainsString( 'User #' . $agent, $html, 'The entry falls back to the ID it names.' );
	}

	/**
	 * The list names the agent of each row by the login of that user only: a user read that returns another user is not used.
	 */
	public function test_the_list_names_an_agent_by_its_own_login_when_the_user_read_returns_another_user(): void {
		$agent       = $this->act_as_agent();
		$other       = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_login' => 'listother' . strtolower( wp_generate_password( 8, false ) ),
			)
		);
		$login       = get_userdata( $agent )->user_login;
		$other_login = get_userdata( $other )->user_login;
		$this->insert_row(
			array(
				'user_id'     => $agent,
				'agent_label' => 'Bot',
				'ability'     => 'steadhand/get-site-info',
				'result'      => Entry::RESULT_OK,
				'message'     => 'A read',
			)
		);

		$this->assertStringContainsString( $login, $this->render_list(), 'Control: the list names the agent.' );

		$this->poison( $agent, 'users', get_userdata( $other ) );
		$html = $this->render_list();

		$this->assertStringNotContainsString( $other_login, $html, 'The list must not name another user, read through the cache.' );
		$this->assertStringContainsString( 'User #' . $agent, $html, 'The row falls back to the ID it names.' );
	}

	public function test_an_entry_about_a_post_is_hidden_from_a_viewer_when_the_post_read_returns_another_post(): void {
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		$entry = $this->insert_row(
			array(
				'user_id'     => $this->admin_id(),
				'ability'     => 'steadhand/update-post',
				'object_type' => 'post',
				'object_id'   => $post,
				'result'      => Entry::RESULT_OK,
				'message'     => 'Secret wording of a post',
			)
		);

		// A viewer with manage_options may open the log, but may edit only its own posts.
		$viewer = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $viewer )->add_cap( 'manage_options', true );

		$own = self::factory()->post->create(
			array(
				'post_author' => $viewer,
				'post_status' => 'draft',
			)
		);

		$this->assertStringNotContainsString( 'Secret wording of a post', $this->render_entry( $entry, $viewer ), 'Control: the viewer may not edit the post, so the message is hidden.' );

		// The cache holds the viewer's own post under the ID of the post the entry names.
		$this->poison( $post, 'posts', get_post( $own ) );
		$this->assertStringNotContainsString( 'Secret wording of a post', $this->render_entry( $entry, $viewer ), 'A post read that returns another post does not show the message.' );
	}

	// EntryDiff: the post, its revisions, the featured image and the terms.

	/**
	 * A text change is refused to a viewer when the post read returns another post.
	 */
	public function test_a_text_change_is_refused_to_a_viewer_when_the_post_read_returns_another_post(): void {
		[ $post, $entry ] = $this->updated_post();

		$author = self::factory()->user->create( array( 'role' => 'author' ) );

		$own = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);
		wp_set_current_user( $author );

		$this->assertSame( EntryDiff::STATUS_FORBIDDEN, EntryDiff::for_entry( $entry )['status'], 'Control: an author who may not edit the post is refused.' );

		// The cache holds the author's own post under the ID of the post the entry names, which the author may edit.
		$this->poison( $post, 'posts', get_post( $own ) );
		$diff = EntryDiff::for_entry( $entry );

		$this->assertSame( EntryDiff::STATUS_UNAVAILABLE, $diff['status'], 'A post read that returns another post shows nothing.' );
		$this->assertSame( array(), $diff['sections'], 'No content of the post is shown.' );
	}

	public function test_a_text_change_is_unavailable_when_a_revision_read_returns_another_revision(): void {
		[ , $entry ] = $this->updated_post();
		wp_set_current_user( $this->admin_id() );

		$this->assertSame( EntryDiff::STATUS_OK, EntryDiff::for_entry( $entry )['status'], 'Control: the text change is shown.' );

		// The after-state revision is read as the before-state revision, so the change would show as no change.
		$before = get_post( (int) $entry['snapshot_id'] );
		$this->poison( (int) $entry['after_snapshot_id'], 'posts', $before );

		$this->assertSame( EntryDiff::STATUS_UNAVAILABLE, EntryDiff::for_entry( $entry )['status'], 'A revision read that returns another revision is unavailable.' );
	}

	/**
	 * A cached revision whose parent and text belong to another post does not change the diff. The revision is read from its stored row, which
	 * is this post's revision, so the diff is the one the stored rows give. A plain cache read would take the cached revision for this one and
	 * give an unavailable diff.
	 */
	public function test_a_cached_revision_of_another_post_does_not_change_the_text_diff(): void {
		[ $post, $entry ] = $this->updated_post();
		wp_set_current_user( $this->admin_id() );

		$control = EntryDiff::for_entry( $entry );
		$this->assertSame( EntryDiff::STATUS_OK, $control['status'], 'Control: the text change is shown.' );

		$other = $this->admin_post( array( 'post_status' => 'draft' ) );
		$after = get_post( (int) $entry['after_snapshot_id'] );
		$this->assertSame( $post, (int) $after->post_parent, 'Control: the after-state is a revision of the post.' );

		$foreign              = clone $after;
		$foreign->post_parent = (string) $other;
		$foreign->post_title  = 'Another post\'s revision';
		$this->poison( (int) $entry['after_snapshot_id'], 'posts', $foreign );

		$this->assertSame( $control, EntryDiff::for_entry( $entry ), 'A cached revision of another post is replaced by the stored revision, so the diff is unchanged.' );
	}

	public function test_a_featured_image_title_is_not_shown_when_the_attachment_read_returns_another_attachment(): void {
		$first  = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', 0 );
		$second = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', 0 );

		$agent = $this->act_as_agent( array( Capabilities::MEDIA => true ) );
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		set_post_thumbnail( $post, $first );
		$this->execute_ability(
			self::FEATURED,
			array(
				'id'       => $post,
				'media_id' => $second,
			)
		);

		wp_set_current_user( $this->admin_id() );
		$entry = $this->entry_of( $agent );
		$title = get_post( $second )->post_title;

		$control = EntryDiff::for_entry( $entry );
		$this->assertSame( $title, $control['sections'][0]['after']['title'], 'Control: the image title is shown.' );

		$this->poison( $second, 'posts', get_post( $first ) );
		$diff = EntryDiff::for_entry( $entry );

		$this->assertSame( $second, $diff['sections'][0]['after']['id'], 'The ID of the image is the one the snapshot names.' );
		$this->assertNull( $diff['sections'][0]['after']['title'], 'An attachment read that returns another attachment shows no title.' );
	}

	public function test_a_term_name_is_not_shown_when_the_term_read_returns_another_term(): void {
		$alpha = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Alpha',
			)
		);
		$beta  = (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Beta',
			)
		);

		$agent = $this->act_as_agent();
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		wp_set_object_terms( $post, array( $alpha ), 'post_tag', false );
		$this->execute_ability(
			self::TERMS,
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => array( $beta ),
				'mode'     => 'replace',
			)
		);

		wp_set_current_user( $this->admin_id() );
		$entry = $this->entry_of( $agent );

		$control = EntryDiff::for_entry( $entry );
		$this->assertSame( 'Alpha', $control['sections'][0]['removed'][0]['name'], 'Control: the removed term is named.' );

		$this->poison( $alpha, 'terms', get_term( $beta ) );
		$diff = EntryDiff::for_entry( $entry );

		$this->assertSame( $alpha, $diff['sections'][0]['removed'][0]['id'], 'The ID of the term is the one the snapshot names.' );
		$this->assertNull( $diff['sections'][0]['removed'][0]['name'], 'A term read that returns another term names nothing.' );
	}

	// Display reads: a cached copy that differs from its stored row is read from the row. A cached copy of another post is still refused.

	/**
	 * A cached copy of the post that differs only in its menu order is not another post: the entry is still shown, and so is its diff.
	 */
	public function test_a_stale_cached_menu_order_still_shows_the_entry_and_its_diff(): void {
		[ $post, $entry ] = $this->updated_post();
		$id               = (int) $entry['id'];
		wp_set_current_user( $this->admin_id() );

		$control = EntryDiff::for_entry( $entry )['status'];
		$this->assertNotSame( EntryDiff::STATUS_UNAVAILABLE, $control, 'Control: the diff is available.' );
		$this->assertStringNotContainsString( 'Hidden: you are not allowed', $this->render_entry( $id ), 'Control: the entry is shown.' );

		$stale             = clone get_post( $post );
		$stale->menu_order = 7;
		wp_cache_set( $post, $stale, 'posts' );

		$this->assertSame( $control, EntryDiff::for_entry( $entry )['status'], 'A cached copy that differs only in its menu order gives the same diff.' );
		$html = $this->render_entry( $id );
		$this->assertStringNotContainsString( 'Hidden: you are not allowed', $html, 'A stale cached copy of the entry\'s own post does not hide the entry.' );
		$this->assertStringContainsString( 'After title', $html, 'The change is shown.' );
	}

	/**
	 * A cached copy whose author differs from the stored row is not the post the capability is about. The capability is read from the cached
	 * object, so a viewer who may edit only its own posts would be shown an entry about someone else's post. The entry is hidden, and its
	 * diff is unavailable.
	 */
	public function test_a_cached_copy_whose_author_differs_hides_the_entry_and_its_diff_from_a_viewer_who_may_edit_only_its_own(): void {
		[ $post, $entry ] = $this->updated_post();
		$id               = (int) $entry['id'];

		// The viewer is an author with manage_options, so the log opens, but it may edit only its own posts. The stored author is the administrator.
		$viewer = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $viewer )->add_cap( 'manage_options', true );
		wp_set_current_user( $viewer );

		$this->assertSame( EntryDiff::STATUS_FORBIDDEN, EntryDiff::for_entry( $entry )['status'], 'Control: an author who may not edit the post is refused.' );
		$this->assertStringContainsString( 'Hidden: you are not allowed', $this->render_entry( $id, $viewer ), 'Control: the entry is hidden.' );

		// The cached copy names the viewer as the author, so the cached object would let the viewer edit it. The stored row does not.
		$stale              = clone get_post( $post );
		$stale->post_author = (string) $viewer;
		wp_cache_set( $post, $stale, 'posts' );

		$diff = EntryDiff::for_entry( $entry );
		$this->assertSame( EntryDiff::STATUS_UNAVAILABLE, $diff['status'], 'A cached copy whose author differs from its row gives an unavailable diff.' );
		$this->assertSame( array(), $diff['sections'], 'No content of the post is shown.' );

		$html = $this->render_entry( $id, $viewer );
		$this->assertStringContainsString( 'Hidden: you are not allowed', $html, 'A cached copy whose author differs from its row hides the entry.' );
		$this->assertStringNotContainsString( 'After title', $html, 'The change is not shown.' );
	}

	/**
	 * A cached attachment whose title differs from its stored row shows the stored title in the featured-image diff, not the cached one.
	 */
	public function test_a_stale_cached_attachment_title_shows_the_stored_title(): void {
		$image = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', 0 );

		$agent = $this->act_as_agent( array( Capabilities::MEDIA => true ) );
		$post  = $this->admin_post( array( 'post_status' => 'draft' ) );
		$this->execute_ability(
			self::FEATURED,
			array(
				'id'       => $post,
				'media_id' => $image,
			)
		);

		wp_set_current_user( $this->admin_id() );
		$entry = $this->entry_of( $agent );
		$title = get_post( $image )->post_title;

		$stale             = clone get_post( $image );
		$stale->post_title = 'Stale cached title';
		wp_cache_set( $image, $stale, 'posts' );

		$diff = EntryDiff::for_entry( $entry );
		$this->assertSame( $title, $diff['sections'][0]['after']['title'], 'A cached copy whose title differs from its row shows the stored title.' );
	}
}
