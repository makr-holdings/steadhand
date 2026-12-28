<?php
/**
 * Steadhand – Secure AI Agent Access for WordPress
 *
 * @package     Steadhand
 * @copyright   2026 MAKR Holdings LLC
 * @license     GPL-2.0-or-later
 * @link        https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Steadhand is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published
 * by the Free Software Foundation, either version 2 of the License, or (at your option) any later version.
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\PostWriter;

/**
 * A save that WordPress made at a draft-like status, and that another plugin raises to a live status (publish, future or private) in
 * its wp_insert_post_data filter. WordPress made no uniqueness check for such a save, because the status was draft-like at its slug step,
 * so the guard makes the check WordPress would have made had the status been live from the start (PostWriter::unique_slug_guard()).
 *
 * The raising filter sits at priority 10, before Steadhand's guard, as a plugin's usually does. Each expected slug is what
 * wp_unique_post_slug() gives for the save, computed by the test before the call, so the tests do not hard-code WordPress's suffixes.
 *
 * Each negative test shows the same result as before the check where nothing is raised, and a statement count where the guard is
 * installed but has nothing to do. The faults (a read that fails during the raised save) are in LiveSlugUniquenessTest.
 */
final class RaisedStatusSlugTest extends TrashTestCase {

	private const UPDATE_TOOL = 'steadhand-update-post';
	private const CREATE_TOOL = 'steadhand-create-post';

	/**
	 * Adds a filter that raises a save from one status to another, as another plugin's filter does. A future status also takes a date
	 * in the future, as a scheduled post has.
	 *
	 * @param string $from   The status the save holds.
	 * @param string $to     The status the save stores.
	 * @param int    $offset The date offset in seconds, for a future status, or 0.
	 */
	private function raise( string $from, string $to, int $offset = 0 ): void {
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ) use ( $from, $to, $offset ): array {
				if ( $from === $data['post_status'] ) {
					$data['post_status'] = $to;
					if ( $offset > 0 ) {
						$data['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', time() + $offset );
						$data['post_date']     = get_date_from_gmt( $data['post_date_gmt'] );
					}
				}

				return $data;
			},
			10,
			1
		);
	}

	/**
	 * A published post owned by the fixture administrator, with the given slug.
	 *
	 * @param string               $slug   The slug.
	 * @param array<string, mixed> $fields Other fields.
	 */
	private function live( string $slug, array $fields = array() ): int {
		return $this->admin_post(
			array_merge(
				array(
					'post_name'   => $slug,
					'post_status' => 'publish',
				),
				$fields
			)
		);
	}

	/**
	 * The stored slug and status of a post, read straight from the table.
	 *
	 * @param int $post_id Post ID.
	 * @return array{slug: string, status: string}
	 */
	private function row_of( int $post_id ): array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the stored row the test asserts.
			$wpdb->prepare( "SELECT post_name, post_status FROM {$wpdb->posts} WHERE ID = %d", $post_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
			ARRAY_A
		);
		$this->assertIsArray( $row, "Post $post_id must exist." );

		return array(
			'slug'   => (string) $row['post_name'],
			'status' => (string) $row['post_status'],
		);
	}

	/**
	 * The number of live posts (publish, future or private) that store the given slug, whatever their type.
	 *
	 * @param string $slug The slug.
	 */
	private function live_posts_with_slug( string $slug ): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the stored rows directly, on purpose.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_name = %s AND post_status IN ('publish', 'future', 'private')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the table name is interpolated; it is WordPress's own.
				$slug
			)
		);
	}

	// The reproduction, and the raised statuses.

	/**
	 * A draft updated to pending with a slug another live post has, which another plugin raises to publish. Before the check the two
	 * live posts shared the slug and the call said ok. Now the saved post is stored with the slug WordPress gives a published post.
	 */
	public function test_a_pending_update_with_a_taken_slug_raised_to_publish_gets_the_suffix_wordpress_gives(): void {
		$taken = $this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-own',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->raise( 'pending', 'publish' );

		$expected = wp_unique_post_slug( 'dupe-target', $draft, 'publish', 'post', 0 );
		$this->assertNotSame( 'dupe-target', $expected, 'Control: WordPress suffixes the slug for a published post.' );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'slug'   => 'dupe-target',
				'status' => 'pending',
			)
		);

		$this->assertSame(
			array(
				'slug'   => $expected,
				'status' => 'publish',
			),
			$this->row_of( $draft ),
			'The raised post is stored live with the slug WordPress gives a published post.'
		);
		$this->assertSame( $expected, $out['slug'], 'The returned slug is the stored one.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'Only the first post keeps the slug.' );
		$this->assertSame( 'dupe-target', $this->row_of( $taken )['slug'] );
	}

	/**
	 * The same save raised to each live status: publish, a future date, and private. Each is stored with the slug WordPress gives it.
	 *
	 * @dataProvider raised_statuses
	 *
	 * @param string $to     The status the plugin raises the save to.
	 * @param int    $offset The date offset for a future status, or 0.
	 */
	public function test_a_pending_update_with_a_taken_slug_raised_to_each_live_status_gets_the_suffix( string $to, int $offset ): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-own',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->raise( 'pending', $to, $offset );

		$expected = wp_unique_post_slug( 'dupe-target', $draft, $to, 'post', 0 );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'slug'   => 'dupe-target',
				'status' => 'pending',
			)
		);

		$this->assertSame(
			array(
				'slug'   => $expected,
				'status' => $to,
			),
			$this->row_of( $draft ),
			"A save raised to $to is stored with the slug WordPress gives a $to post."
		);
	}

	/**
	 * The live statuses a plugin may raise a save to, with the date offset each one needs.
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	public static function raised_statuses(): array {
		return array(
			'publish' => array( 'publish', 0 ),
			'future'  => array( 'future', DAY_IN_SECONDS ),
			'private' => array( 'private', 0 ),
		);
	}

	/**
	 * A create with a draft status and a taken slug, raised to publish by another plugin, is stored with the suffix WordPress gives.
	 */
	public function test_a_create_with_a_draft_and_a_taken_slug_raised_to_publish_gets_the_suffix(): void {
		$this->live( 'dupe-target' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->raise( 'draft', 'publish' );

		$expected = wp_unique_post_slug( 'dupe-target', 0, 'publish', 'post', 0 );
		$out      = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Raised create',
				'slug'   => 'dupe-target',
				'status' => 'draft',
			)
		);

		$this->assertSame(
			array(
				'slug'   => $expected,
				'status' => 'publish',
			),
			$this->row_of( (int) $out['id'] ),
			'The created post is stored live with the slug WordPress gives a published post.'
		);
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'Only the first post keeps the slug.' );
	}

	/**
	 * A pending save that sends no slug, on a draft whose stored slug another live post has, is raised to publish: the stored slug is
	 * checked and suffixed, as WordPress would have done for a published post.
	 */
	public function test_a_pending_save_with_no_slug_on_a_draft_with_a_taken_slug_raised_to_publish_gets_the_suffix(): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'dupe-target',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->raise( 'pending', 'publish' );

		$expected = wp_unique_post_slug( 'dupe-target', $draft, 'publish', 'post', 0 );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'status' => 'pending',
			)
		);

		$this->assertSame(
			array(
				'slug'   => $expected,
				'status' => 'publish',
			),
			$this->row_of( $draft ),
			'A slug-less pending save raised to publish is checked against the other posts.'
		);
	}

	/**
	 * A draft and a page of the same parent, each with a slug a live sibling uses: raised to publish, the one under the same parent is
	 * suffixed, and the one under another parent keeps its slug, as WordPress's hierarchical rule says.
	 */
	public function test_a_raised_page_is_checked_only_against_pages_under_its_own_parent(): void {
		$parent_a = $this->admin_post(
			array(
				'post_type' => 'page',
				'post_name' => 'parent-a',
			)
		);
		$parent_b = $this->admin_post(
			array(
				'post_type' => 'page',
				'post_name' => 'parent-b',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_name'   => 'kid',
				'post_parent' => $parent_a,
			)
		);
		$same_parent  = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'draft-under-a',
				'post_parent' => $parent_a,
			)
		);
		$other_parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'draft-under-b',
				'post_parent' => $parent_b,
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->raise( 'pending', 'publish' );

		$suffixed = wp_unique_post_slug( 'kid', $same_parent, 'publish', 'page', $parent_a );
		$kept     = wp_unique_post_slug( 'kid', $other_parent, 'publish', 'page', $parent_b );
		$this->assertNotSame( 'kid', $suffixed, 'Control: the same parent has the slug.' );
		$this->assertSame( 'kid', $kept, 'Control: another parent does not.' );

		foreach ( array( $same_parent, $other_parent ) as $page ) {
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'     => $page,
					'slug'   => 'kid',
					'status' => 'pending',
				)
			);
		}

		$this->assertSame(
			array(
				'slug'   => $suffixed,
				'status' => 'publish',
			),
			$this->row_of( $same_parent ),
			'A page under the same parent as a live page with the slug gets the suffix.'
		);
		$this->assertSame(
			array(
				'slug'   => 'kid',
				'status' => 'publish',
			),
			$this->row_of( $other_parent ),
			'A page under another parent keeps the slug.'
		);
	}

	/**
	 * A raised save with a slug no other post has is stored with that slug, exactly as sent, with no warning.
	 */
	public function test_a_raised_save_with_a_free_slug_keeps_the_slug_as_sent(): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-own',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->raise( 'pending', 'publish' );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'slug'   => 'free-raised',
				'status' => 'pending',
			)
		);

		$this->assertSame(
			array(
				'slug'   => 'free-raised',
				'status' => 'publish',
			),
			$this->row_of( $draft )
		);
		$this->assertSame( 'free-raised', $out['slug'] );
		$this->assertStringNotContainsString(
			'The slug was saved as',
			implode( "\n", $out['warnings'] ?? array() ),
			'A slug that is kept as sent carries no slug warning. The status warning WordPress stored is the same as before.'
		);
	}

	/**
	 * A save that stays pending is not raised, so nothing is checked: a draft-like slug is stored as before (here a duplicate draft
	 * slug is kept, as it always was for a save that sends no slug).
	 */
	public function test_a_pending_save_that_is_not_raised_keeps_a_duplicate_draft_slug_as_before(): void {
		$this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-dupe',
				'post_title'  => 'Other draft',
			)
		);
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-dupe',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'status' => 'pending',
			)
		);

		$this->assertSame(
			array(
				'slug'   => 'draft-dupe',
				'status' => 'pending',
			),
			$this->row_of( $draft ),
			'A pending save that is not raised keeps its stored slug, as before.'
		);
	}

	/**
	 * A plugin that lowers a publish to draft is not a raise: the stored result is the one the save had before this check.
	 */
	public function test_a_plugin_that_lowers_publish_to_draft_stores_what_it_did_before_the_check(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'mine-live', array( 'post_title' => 'Mine' ) );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ): array {
				if ( 'publish' === $data['post_status'] ) {
					$data['post_status'] = 'draft';
				}

				return $data;
			},
			10,
			1
		);

		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'dupe-target',
			)
		);

		$this->assertSame(
			array(
				'slug'   => 'dupe-target-2',
				'status' => 'draft',
			),
			$this->row_of( $mine ),
			'A lowered save keeps the slug it had before the check: the draft rule gives it the suffix.'
		);
	}

	/**
	 * A raising filter that also saves another post inside itself. The nested save is another post's and keeps its own slug. The outer
	 * save is checked on its own answers and gets the suffix WordPress gives.
	 */
	public function test_a_raised_save_whose_filter_also_saves_another_post_keeps_both_slugs_right(): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-own',
				'post_title'  => 'Draft',
			)
		);
		$other = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'other-draft',
				'post_title'  => 'Other',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$done = false;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$done, $draft, $other ): array {
				if ( ! $done && 'pending' === $data['post_status'] && (int) ( $postarr['ID'] ?? 0 ) === $draft ) {
					$done = true;
					wp_update_post(
						array(
							'ID'          => $other,
							'post_status' => 'publish',
							'post_name'   => 'nested-free',
						)
					);
					$data['post_status'] = 'publish';
				}

				return $data;
			},
			10,
			2
		);

		$expected = wp_unique_post_slug( 'dupe-target', $draft, 'publish', 'post', 0 );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'slug'   => 'dupe-target',
				'status' => 'pending',
			)
		);

		$this->assertTrue( $done, 'Control: the raising filter ran its nested save.' );
		$this->assertSame(
			array(
				'slug'   => $expected,
				'status' => 'publish',
			),
			$this->row_of( $draft ),
			'The outer save is suffixed on its own answer.'
		);
		$this->assertSame(
			array(
				'slug'   => 'nested-free',
				'status' => 'publish',
			),
			$this->row_of( $other ),
			'The nested save keeps its own slug.'
		);
	}

	// The statement counts: a save that is not raised runs no statement of the new code.

	/**
	 * Adds a callback, before everything else in the save (priority 1), that removes Steadhand's two core-answer recorders, as a plugin's
	 * callback may. The save then has no recorders in place at its guard call.
	 */
	private function remove_recorders(): void {
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ): array {
				remove_all_filters( 'wp_unique_post_slug', PHP_INT_MIN );
				remove_all_filters( 'pre_wp_unique_post_slug', PHP_INT_MAX );

				return $data;
			},
			1,
			1
		);
	}

	/**
	 * Adds a callback, before everything else in the save (priority 1), that asks core for a slug at a live status for the post being
	 * saved (its own ID, or 0 for an insert), as a plugin's callback may. Core's answer is then recorded for this save.
	 */
	private function ask_core_during_save(): void {
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ): array {
				wp_unique_post_slug( 'zzz', (int) ( $postarr['ID'] ?? 0 ), 'publish', 'post', 0 );

				return $data;
			},
			1,
			2
		);
	}

	// Raised saves with the guard's recorders removed, or with a callback's own answer recorded for the save.

	/**
	 * A title-only edit of a draft, whose slug a live post has, raised to publish by a save in which a callback removes the recorders. The
	 * save sent no slug and WordPress made no check, so before the change the two live posts shared the slug and the call said ok.
	 */
	public function test_a_raised_title_edit_with_the_recorders_removed_gets_the_suffix_wordpress_gives(): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'dupe-target',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->remove_recorders();
		$this->raise( 'draft', 'publish' );

		$expected = wp_unique_post_slug( 'dupe-target', $draft, 'publish', 'post', 0 );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $draft,
				'title' => 'Renamed draft',
			)
		);

		$this->assertSame(
			array(
				'slug'   => $expected,
				'status' => 'publish',
			),
			$this->row_of( $draft ),
			'The raised draft is stored with the slug WordPress gives a published post, though the recorders were removed.'
		);
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'Only the first post keeps the slug.' );
	}

	/**
	 * Control, not a regression test: a title-only create as a draft, with a title whose slug a live post has, raised to publish by a save in
	 * which a callback removes the recorders. The created post's slug is made by WordPress after the insert, at the live status, so the
	 * suffix is right on the previous code as well. The raised-create path is covered by the create test that asks core during the save.
	 */
	public function test_control_a_raised_title_only_create_with_the_recorders_removed_gets_the_suffix_wordpress_gives(): void {
		$this->live( 'dupe-target' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->remove_recorders();
		$this->raise( 'draft', 'publish' );

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'dupe-target',
				'status' => 'draft',
			)
		);

		$this->assertSame( 'publish', $this->row_of( (int) $out['id'] )['status'], 'The created post is stored live.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'Only the first post keeps the slug.' );
	}

	/**
	 * A title-only edit of a draft raised to publish, where a callback asks core for a slug for the same post during the save. That answer
	 * was recorded for the save, so before the change the raise check was skipped, and the two live posts shared the slug.
	 */
	public function test_a_raised_title_edit_that_asks_core_for_its_own_post_gets_the_suffix_wordpress_gives(): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'dupe-target',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->ask_core_during_save();
		$this->raise( 'draft', 'publish' );

		$expected = wp_unique_post_slug( 'dupe-target', $draft, 'publish', 'post', 0 );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $draft,
				'title' => 'Renamed draft',
			)
		);

		$this->assertSame(
			array(
				'slug'   => $expected,
				'status' => 'publish',
			),
			$this->row_of( $draft ),
			'A callback\'s own answer for the save does not switch the raise check off.'
		);
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'Only the first post keeps the slug.' );
	}

	/**
	 * A create as a draft with a slug a live post has, raised to publish, where a callback asks core for a slug for the insert (ID 0)
	 * during the save. The same check as the update above: the raise check runs, and the created post gets the suffix.
	 */
	public function test_a_raised_create_that_asks_core_during_the_save_gets_the_suffix_wordpress_gives(): void {
		$this->live( 'dupe-target' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->ask_core_during_save();
		$this->raise( 'draft', 'publish' );

		$expected = wp_unique_post_slug( 'dupe-target', 0, 'publish', 'post', 0 );
		$out      = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Raised create',
				'slug'   => 'dupe-target',
				'status' => 'draft',
			)
		);

		$this->assertSame(
			array(
				'slug'   => $expected,
				'status' => 'publish',
			),
			$this->row_of( (int) $out['id'] ),
			'A callback\'s own answer for the insert does not switch the raise check off.'
		);
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'Only the first post keeps the slug.' );
	}

	/**
	 * A draft page in the pinned case: a drafts-only agent edits the title of a draft page whose slug is taken by a live sibling, and the page
	 * has a live child. The page is locked, so its slug is pinned, and a plugin raises it to publish. The pin is the last word, and the save
	 * says ok: the slug stays with the page, and the child's address does not move. The check is not run for a locked post (save()).
	 */
	public function test_a_locked_pending_page_raised_to_publish_keeps_its_pinned_slug_and_is_not_suffixed(): void {
		// Core blanks the slug of a pending page that conflicts with a sibling when it is saved, so the page is made first with a free
		// slug, the sibling takes 'taken', and the stored slug is then set directly to 'taken'.
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'pending',
				'post_name'   => 'taken-page',
				'post_title'  => 'Pending page',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'taken',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'kid',
				'post_parent' => $page,
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_name' => 'taken' ), array( 'ID' => $page ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the stored slug is set without core's uniqueness check.
		clean_post_cache( $page );
		$this->act_as_agent(
			array(
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->raise( 'pending', 'publish' );

		// The tool refuses this edit for a draft-only agent: the draft has a published child, so it needs steadhand_publish (MetaCaps).
		// The test is about the writer's slug pin when a plugin raises the status, so the write is made by the writer directly, with the
		// caller's check passing. The lock is decided there, so the pin applies to this caller.
		$tool = $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'    => $page,
				'title' => 'Renamed page',
			)
		);
		$this->assertTrue( $tool['isError'], 'The tool refuses the edit of a draft parent with a live child.' );
		$this->assertSame( 'pending', $this->row_of( $page )['status'], 'The refused tool call changes nothing.' );

		$result = $this->in_write(
			static fn(): mixed => PostWriter::update( $page, array( 'post_title' => 'Renamed page' ), static fn(): bool => true )
		);

		// The row is checked first, so a failure shows what was stored, then the call is required to be ok.
		$this->assertSame(
			array(
				'slug'   => 'taken',
				'status' => 'publish',
			),
			$this->row_of( $page ),
			'The locked page keeps its pinned slug when a plugin raises it to publish.'
		);
		$this->assertSame( $page, $result, 'The writer call is ok: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
	}

	/**
	 * Runs $work and returns how many statements ran while a frame of the named PostWriter method was on the call stack. The statements
	 * of the work that are not inside that method are not counted.
	 *
	 * @param string   $method The method's name.
	 * @param callable $work   The work.
	 */
	private function statements_inside( string $method, callable $work ): int {
		$count   = 0;
		$counter = static function ( $query ) use ( &$count, $method ) {
			if ( self::on_stack( $method ) ) {
				++$count;
			}

			return $query;
		};

		add_filter( 'query', $counter );
		try {
			$work();
		} finally {
			remove_filter( 'query', $counter );
		}

		return $count;
	}

	/**
	 * Whether a frame of the given function is on the call stack.
	 *
	 * @param string $name The function name.
	 */
	private static function on_stack( string $name ): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
			if ( ( $frame['function'] ?? '' ) === $name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Control for the attribution above: a save that is raised does run statements in the raised check, so the zero counts below are not
	 * a counter that never sees anything.
	 */
	public function test_control_a_raised_save_runs_statements_inside_the_raised_check(): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-own',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->raise( 'pending', 'publish' );

		$inside = $this->statements_inside(
			'raised_slug_data',
			fn() => $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'     => $draft,
					'slug'   => 'dupe-target',
					'status' => 'pending',
				)
			)
		);

		$this->assertGreaterThan( 0, $inside, 'Control: the raised check runs its own read.' );
	}

	/**
	 * A draft updated with a slug, which is checked as before and is not raised: the new check runs no statement.
	 */
	public function test_a_draft_update_with_a_slug_runs_no_statement_of_the_raised_check(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-x',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$inside = $this->statements_inside(
			'raised_slug_data',
			fn() => $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $draft,
					'slug' => 'draft-new',
				)
			)
		);

		$this->assertSame( 0, $inside, 'A draft that is not raised makes no statement in the raised check.' );
		$this->assertSame( 'draft-new', $this->row_of( $draft )['slug'], 'The save itself stored the slug.' );
	}

	/**
	 * A pending update with no slug, which is not checked and is not raised: neither check runs a statement.
	 */
	public function test_a_pending_update_without_a_slug_runs_no_statement_of_the_new_check(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-y',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$raised = $this->statements_inside(
			'raised_slug_data',
			fn() => $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'     => $draft,
					'status' => 'pending',
				)
			)
		);
		$this->assertSame( 0, $raised, 'A pending save that is not raised makes no statement in the raised check.' );
		$this->assertSame( 'draft-y', $this->row_of( $draft )['slug'], 'The stored slug is kept.' );
	}

	/**
	 * A title-only edit of a published post: the save is not checked (no slug is sent), and it is not raised. Core's own read is the one
	 * it always made, and the new check runs no statement.
	 */
	public function test_a_title_only_edit_of_a_live_post_runs_no_statement_of_the_new_check(): void {
		$post = $this->live( 'stay-live' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$raised  = $this->statements_inside(
			'raised_slug_data',
			fn() => $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'    => $post,
					'title' => 'A new title',
				)
			)
		);
		$checked = $this->statements_inside(
			'checked_slug_data',
			fn() => $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'    => $post,
					'title' => 'Another title',
				)
			)
		);

		$this->assertSame( 0, $raised, 'A live save that WordPress already checked makes no statement in the raised check.' );
		$this->assertSame( 0, $checked, 'A save that sends no slug is not checked, so the checked path runs no statement either.' );
		$this->assertSame( 'stay-live', $this->row_of( $post )['slug'] );
	}

	/**
	 * Control for the zero counts of checked_slug_data() below: a live update that sends a free slug is checked, and that check reads the
	 * database, so the counter sees its statements.
	 */
	public function test_control_a_checked_save_runs_statements_inside_the_checked_check(): void {
		$mine = $this->live( 'my-own-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$inside = $this->statements_inside(
			'checked_slug_data',
			fn() => $this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $mine,
					'slug' => 'free-slug',
				)
			)
		);

		$this->assertGreaterThan( 0, $inside, 'Control: the checked path runs its own read for a live slug.' );
		$this->assertSame( 'free-slug', $this->row_of( $mine )['slug'] );
	}

	/**
	 * A create as a draft, with no slug: not checked, not raised, and no statement of the new check.
	 */
	public function test_a_draft_create_runs_no_statement_of_the_new_check(): void {
		$this->act_as_agent(
			array(
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$raised  = $this->statements_inside(
			'raised_slug_data',
			fn() => $this->output_of(
				self::CREATE_TOOL,
				array(
					'title'  => 'Draft create',
					'status' => 'draft',
				)
			)
		);
		$checked = $this->statements_inside(
			'checked_slug_data',
			fn() => $this->output_of(
				self::CREATE_TOOL,
				array(
					'title'  => 'Draft create again',
					'status' => 'draft',
				)
			)
		);

		$this->assertSame( 0, $raised, 'A draft create that is not raised makes no statement in the raised check.' );
		$this->assertSame( 0, $checked, 'A draft create with no slug is not checked.' );
	}
}
