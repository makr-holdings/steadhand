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
 * The live slug check on a healthy site: what a save stores on a live status must be what WordPress itself stores, with the same slug
 * and status, when nothing fails. The expected values are the ones WordPress gives, hard-coded as strings, and the stored row is read
 * with $wpdb. The faults at the end check that a read which fails during the write does not turn into a change the post does not need.
 *
 * Companion to LiveSlugUniquenessTest, which covers the duplicate-slug rule itself.
 */
final class LiveSlugHealthySiteTest extends TrashTestCase {

	private const UPDATE_TOOL = 'steadhand-update-post';
	private const CREATE_TOOL = 'steadhand-create-post';

	private const UPDATE_ABILITY = 'steadhand/update-post';

	/** The start of every read core's wp_unique_post_slug() makes for a non-hierarchical type. */
	private const CORE_READ = 'SELECT post_name FROM';

	/** The marker in Steadhand's verifying read (PostWriter::slug_taken()). */
	private const CHECK_READ = '/* steadhand:held_slug */';

	/** The refusal for a live save whose slug cannot be checked. */
	private const UNCHECKED = 'steadhand_refused_slug_unchecked';

	/** The partial result for a write whose slug the guard had to change. */
	private const PARTIAL = 'steadhand_update_partial';

	/**
	 * The query filter this class added, or null.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $blank = null;

	/**
	 * Removes the query filter this class added, and the custom status the tests registered.
	 */
	protected function tearDown(): void {
		$this->stop_blanking();
		unset( $GLOBALS['wp_post_statuses']['in-review'] );

		parent::tearDown();
	}

	/**
	 * Blanks each statement that matches, and counts them in $count. With $only, only the Nth matching statement is blanked.
	 *
	 * @param callable $matches Whether a statement is one to blank.
	 * @param int      $count   Incremented for each blanked statement.
	 * @param int      $only    The number of the matching statement to blank, counted from 1, or 0 for every one.
	 */
	private function blank_when( callable $matches, int &$count, int $only = 0 ): void {
		$this->stop_blanking();
		$seen        = 0;
		$this->blank = static function ( $query ) use ( $matches, &$count, &$seen, $only ) {
			$query = (string) $query;
			if ( ! $matches( $query ) ) {
				return $query;
			}

			++$seen;
			if ( 0 !== $only && $seen !== $only ) {
				return $query;
			}

			++$count;

			return '';
		};
		add_filter( 'query', $this->blank );
	}

	/**
	 * Removes the query filter that blank_when() added.
	 */
	private function stop_blanking(): void {
		if ( null !== $this->blank ) {
			remove_filter( 'query', $this->blank );
			$this->blank = null;
		}
	}

	/**
	 * Blanks core's uniqueness read for one slug, at one post ID, and counts it. The ID is core's own exclusion.
	 *
	 * @param string $slug  The slug core checks.
	 * @param int    $id    The post ID core excludes.
	 * @param int    $count Incremented for each blanked statement.
	 */
	private function blank_core_read( string $slug, int $id, int &$count ): void {
		$this->blank_when(
			static fn( string $query ): bool => str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = '$slug'" ) && str_contains( $query, "ID != $id" ),
			$count
		);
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
	 * A published post whose stored slug is empty, as a post saved that way would have. WordPress gives a published post a slug on
	 * save, so the empty slug is written directly.
	 *
	 * @param string $title The post's title.
	 */
	private function live_without_slug( string $title ): int {
		global $wpdb;

		$post = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_name' => '' ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets the empty stored slug a post saved that way would have.
		clean_post_cache( $post );

		return $post;
	}

	/**
	 * Sets the stored slug of a post directly, as a save that bypasses WordPress would.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $slug    The stored slug, written as it is.
	 */
	private function set_stored_slug( int $post_id, string $slug ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'post_name' => $slug ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets the stored name the test needs, as a row written by another tool would hold it.
		clean_post_cache( $post_id );
	}

	/**
	 * The stored slug and status of a post, read straight from the table, uncached.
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

	/**
	 * The number of children of a parent page that store the given slug.
	 *
	 * @param int    $parent_id Parent ID.
	 * @param string $slug   The slug.
	 */
	private function children_named( int $parent_id, string $slug ): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the stored rows directly, on purpose.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders only; the table name is WordPress's own.
				$parent_id,
				$slug
			)
		);
	}

	/**
	 * The title a post stores, read uncached.
	 *
	 * @param int $post_id Post ID.
	 */
	private function title_of( int $post_id ): string {
		clean_post_cache( $post_id );

		return (string) get_post( $post_id )->post_title;
	}

	/**
	 * Adds a status-raising filter: a save that would store $from stores $to instead. Added after the fixtures, so they are unchanged.
	 *
	 * @param string $from The status the save holds.
	 * @param string $to   The status the save stores.
	 */
	private function raise_status( string $from, string $to ): void {
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ) use ( $from, $to ): array {
				if ( $from === $data['post_status'] ) {
					$data['post_status'] = $to;
				}

				return $data;
			},
			10,
			1
		);
	}

	/**
	 * Adds a filter that appends "-dt" to the slug of every save that is not a trash.
	 */
	private function append_dt_to_slugs(): void {
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ): array {
				if ( 'trash' !== $data['post_status'] && '' !== $data['post_name'] ) {
					$data['post_name'] .= '-dt';
				}

				return $data;
			},
			10,
			1
		);
	}

	// Titles that become slugs.

	/**
	 * A create in a live status with no slug takes the slug WordPress gives its title, with the markup and entities WordPress removes.
	 */
	public function test_a_create_in_a_live_status_takes_the_slug_of_its_title_as_wordpress_gives_it(): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		// A plain title has a fixed slug. Titles with entities or tags are checked against the title WordPress stored: the versions
		// clean those titles differently, so a fixed slug would depend on the WordPress version.
		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Plain title here',
				'status' => 'publish',
			)
		);
		$this->assertSame( 'plain-title-here', $this->row_of( (int) $out['id'] )['slug'] );

		foreach ( array( 'R & D; results', 'A & B; C', '5 <6 reasons' ) as $title ) {
			$out = $this->output_of(
				self::CREATE_TOOL,
				array(
					'title'  => $title,
					'status' => 'publish',
				)
			);

			$this->assertSame( sanitize_title( $this->title_of( (int) $out['id'] ) ), $this->row_of( (int) $out['id'] )['slug'], "The slug of the title \"$title\" is the slug of the title WordPress stored." );
			$this->assertSame( 'publish', $this->row_of( (int) $out['id'] )['status'], "The status of the title \"$title\"." );
		}
	}

	/**
	 * A slugless draft published with a new title in the same update takes the slug of that new title.
	 */
	public function test_an_update_that_publishes_a_slugless_draft_with_a_new_title_takes_the_slug_of_that_title(): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => '',
				'post_title'  => 'Old draft title',
			)
		);
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'title'  => 'Fish &copy chips; ok',
				'status' => 'publish',
			)
		);
		// WordPress versions clean the entity in this title differently (the slug is fish-chips-ok on one and fish-copy-chips-ok on
		// another), so the slug is checked against the title WordPress stored, as for the tag below.
		$this->assertSame( sanitize_title( $this->title_of( $draft ) ), $this->row_of( $draft )['slug'], 'The slug is the slug of the title WordPress stored for "Fish &copy chips; ok".' );
		$this->assertSame( 'publish', $this->row_of( $draft )['status'] );

		// A title with a tag: WordPress versions strip the tag differently, so the slug is checked against the title WordPress stored.
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => '',
				'post_title'  => 'Old draft title',
			)
		);
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'title'  => '<script>x</script>hey',
				'status' => 'publish',
			)
		);
		$stored = $this->title_of( $draft );
		$this->assertNotSame( '<script>x</script>hey', $stored, 'WordPress does not store the raw title, whatever it strips.' );
		$this->assertSame( sanitize_title( $stored ), $this->row_of( $draft )['slug'], 'The slug is the slug of the title WordPress stored.' );
		$this->assertSame( 'publish', $this->row_of( $draft )['status'] );
	}

	/**
	 * Another plugin's title_save_pre filter changes the title before the slug is made, and the slug follows the changed title.
	 */
	public function test_a_title_save_pre_filter_changes_the_slug_of_a_created_post_as_wordpress_gives_it(): void {
		$this->on(
			'title_save_pre',
			static fn( string $title ): string => $title . ' (site)'
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'New one',
				'status' => 'publish',
			)
		);

		$this->assertSame( 'new-one-site', $this->row_of( (int) $out['id'] )['slug'] );
		$this->assertSame( 'publish', $this->row_of( (int) $out['id'] )['status'] );
	}

	// Races: another post takes the slug between the check and the write.

	/**
	 * Another post takes the slug between the check and the write of a create. WordPress gives the new post its fresh suffix, and only the
	 * other post has the slug.
	 */
	public function test_a_create_whose_slug_another_post_takes_before_the_write_gets_the_suffix_wordpress_gives(): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		// wp_insert_post_parent runs inside the write, after the check: the other post is created here, once.
		$taker = 0;
		$this->on(
			'wp_insert_post_parent',
			function ( mixed $parent_id ) use ( &$taker ): mixed {
				if ( 0 === $taker && get_current_user_id() > 0 ) {
					$taker = -1;
					$taker = $this->admin_post( array( 'post_name' => 'fresh' ) );
				}

				return $parent_id;
			}
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Raced create',
				'slug'   => 'fresh',
				'status' => 'publish',
			)
		);

		$this->assertGreaterThan( 0, $taker, 'The other post took the slug during the save.' );
		$this->assertSame( 'fresh-2', $this->row_of( (int) $out['id'] )['slug'] );
		$this->assertSame( 'publish', $this->row_of( (int) $out['id'] )['status'] );
		$this->assertSame( 1, $this->live_posts_with_slug( 'fresh' ), 'Only the other post has the slug fresh.' );
	}

	/**
	 * Another post takes the slug of a trashed post while it is restored. WordPress gives the restored post its fresh suffix.
	 */
	public function test_a_restore_whose_slug_another_post_takes_during_the_restore_gets_the_suffix_wordpress_gives(): void {
		$mine = $this->live( 'fresh' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $mine ), 'Control: the post is trashed.' );

		$taker = 0;
		$this->on(
			'untrash_post',
			function () use ( &$taker ): void {
				if ( 0 === $taker ) {
					$taker = -1;
					$taker = $this->admin_post( array( 'post_name' => 'fresh' ) );
				}
			}
		);

		$restored = $this->restore( $mine );

		$this->assertIsArray( $restored, 'The restore succeeds.' );
		$this->assertGreaterThan( 0, $taker, 'The other post took the slug during the restore.' );
		$this->assertSame( 'fresh-2', $this->row_of( $mine )['slug'] );
		$this->assertSame( 'publish', $this->row_of( $mine )['status'] );
		$this->assertSame( 1, $this->live_posts_with_slug( 'fresh' ), 'Only the other post has the slug fresh.' );
	}

	/**
	 * A page moved under a parent that already has a child of its slug is given the suffix WordPress gives under that parent, and no
	 * second page of that slug is made under it.
	 */
	public function test_a_page_moved_under_a_parent_with_a_child_of_its_slug_gets_the_suffix_wordpress_gives(): void {
		$parent = $this->admin_post(
			array(
				'post_type' => 'page',
				'post_name' => 'parent-page',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_name'   => 'taken',
				'post_parent' => $parent,
			)
		);
		$expected = wp_unique_post_slug( 'taken', 0, 'publish', 'page', $parent );

		$this->on(
			'wp_insert_post_parent',
			static fn(): int => $parent
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'     => 'Moved page',
				'slug'      => 'taken',
				'status'    => 'publish',
				'post_type' => 'page',
			)
		);

		$this->assertNotSame( 'taken', $this->row_of( (int) $out['id'] )['slug'], 'The page must not take the child\'s slug.' );
		$this->assertSame( $expected, $this->row_of( (int) $out['id'] )['slug'], 'The suffix is the one WordPress gives under that parent.' );
		$this->assertSame( 1, $this->children_named( $parent, 'taken' ), 'Only the original child has the slug under that parent.' );
	}

	// Another plugin's changes, and nested saves.

	/**
	 * Another plugin's wp_insert_post_data filter changes the slug of a live update, and the change is stored as the plugin gives it.
	 */
	public function test_a_slug_another_plugin_changes_on_a_live_update_is_stored_as_the_plugin_gives_it(): void {
		$mine = $this->live( 'mine' );
		$this->append_dt_to_slugs();
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'fresh',
			)
		);

		$this->assertSame( 'fresh-dt', $this->row_of( $mine )['slug'] );
		$this->assertSame( 'publish', $this->row_of( $mine )['status'] );
	}

	/**
	 * Another plugin's wp_insert_post_data filter changes the slug of a restore, and the change is stored as the plugin gives it.
	 */
	public function test_a_slug_another_plugin_changes_on_a_restore_is_stored_as_the_plugin_gives_it(): void {
		$mine = $this->live( 'fresh' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $mine ), 'Control: the post is trashed.' );
		$this->append_dt_to_slugs();

		$restored = $this->restore( $mine );

		$this->assertIsArray( $restored, 'The restore succeeds.' );
		$this->assertSame( 'fresh-dt', $this->row_of( $mine )['slug'] );
		$this->assertSame( 'publish', $this->row_of( $mine )['status'] );
	}

	/**
	 * A nested wp_update_post() from save_post that sets a slug is kept: the outer save does not put its own slug back.
	 */
	public function test_a_slug_set_by_a_nested_update_from_save_post_is_kept(): void {
		$mine   = $this->live( 'mine' );
		$inside = false;
		$this->on(
			'save_post',
			function ( int $post_id, \WP_Post $post ) use ( &$inside ): void {
				if ( $inside || 'publish' !== $post->post_status || 'chosen-by-plugin' === $post->post_name ) {
					return;
				}

				$inside = true;
				wp_update_post(
					array(
						'ID'        => $post_id,
						'post_name' => 'chosen-by-plugin',
					)
				);
				$inside = false;
			},
			10,
			2
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'fresh',
			)
		);

		$this->assertSame( 'chosen-by-plugin', $this->row_of( $mine )['slug'] );
	}

	/**
	 * A nested wp_update_post() from untrashed_post that sets a slug is kept by the restore.
	 */
	public function test_a_slug_set_by_a_nested_update_from_untrashed_post_is_kept(): void {
		$mine = $this->live( 'nn' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $mine ), 'Control: the post is trashed.' );
		$this->on(
			'untrashed_post',
			static function ( int $post_id ): void {
				wp_update_post(
					array(
						'ID'        => $post_id,
						'post_name' => 'chosen-by-plugin',
					)
				);
			}
		);

		$restored = $this->restore( $mine );

		$this->assertIsArray( $restored, 'The restore succeeds.' );
		$this->assertSame( 'chosen-by-plugin', $this->row_of( $mine )['slug'] );
		$this->assertSame( 'publish', $this->row_of( $mine )['status'] );
	}

	// Statuses another plugin raises a save to.

	/**
	 * A pending save that another plugin raises to publish is stored as publish with its slug, on an update and a create. A restore
	 * holds the post to pending, as before, and keeps its slug.
	 */
	public function test_a_pending_save_raised_to_publish_is_stored_as_publish_with_its_slug(): void {
		$this->assert_raised_status_is_stored( 'publish' );
	}

	/**
	 * A pending save that another plugin raises to a registered custom status is stored as that status with its slug, on an update, a
	 * create and a restore.
	 */
	public function test_a_pending_save_raised_to_a_custom_status_is_stored_as_that_status_with_its_slug(): void {
		register_post_status( 'in-review', array( 'protected' => true ) );

		$this->assert_raised_status_is_stored( 'in-review' );
	}

	/**
	 * The shared body of the two raised-status tests: fixtures first, then the filter, then one update, one create and one restore.
	 *
	 * @param string $raised The status the plugin raises a pending save to.
	 */
	private function assert_raised_status_is_stored( string $raised ): void {
		// Core keeps a pending post's slug only for an author who may publish, so the fixtures are made by the administrator.
		wp_set_current_user( $this->admin_id() );
		$draft   = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => '',
			)
		);
		$pending = $this->admin_post(
			array(
				'post_status' => 'pending',
				'post_name'   => 'raise-restore',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
				Capabilities::TRASH        => true,
			)
		);
		$this->assertIsArray( $this->trash( $pending ), 'Control: the pending post is trashed.' );
		$this->assertSame( 'raise-restore__trashed', $this->row_of( $pending )['slug'], 'Control: the trashed post keeps its name under the trash suffix.' );

		$this->raise_status( 'pending', $raised );

		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'slug'   => 'raise-update',
				'status' => 'pending',
			)
		);
		$this->assertSame(
			array(
				'slug'   => 'raise-update',
				'status' => $raised,
			),
			$this->row_of( $draft ),
			"An update raised to $raised keeps its slug and stores $raised."
		);

		$created = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Raise create',
				'slug'   => 'raise-create',
				'status' => 'pending',
			)
		);
		$this->assertSame(
			array(
				'slug'   => 'raise-create',
				'status' => $raised,
			),
			$this->row_of( (int) $created['id'] ),
			"A create raised to $raised keeps its slug and stores $raised."
		);

		// A restore holds a post that was not live before the trash to the status it had (hold_status()), so a raise to a live
		// status is put back to pending, as before this check existed. A raise to a status that is not live is kept.
		$stored   = 'publish' === $raised ? 'pending' : $raised;
		$restored = $this->restore( $pending );
		$this->assertIsArray( $restored, 'The restore succeeds.' );
		$this->assertSame(
			array(
				'slug'   => 'raise-restore',
				'status' => $stored,
			),
			$this->row_of( $pending ),
			"A restore raised to $raised keeps its slug and stores $stored."
		);
	}

	// Stored names that WordPress itself keeps as they are.

	/**
	 * A desired slug with capitals and dots is restored exactly as it was stored, which is what WordPress restores.
	 */
	public function test_a_restore_of_a_desired_slug_with_capitals_and_dots_restores_it_exactly(): void {
		$post = $this->live( 'odd-base' );
		$this->set_stored_slug( $post, 'Odd.Name.post' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $post ), 'Control: the post is trashed.' );

		$restored = $this->restore( $post );

		$this->assertIsArray( $restored, 'The restore succeeds.' );
		$this->assertSame( 'Odd.Name.post', $this->row_of( $post )['slug'] );
		$this->assertSame( 'publish', $this->row_of( $post )['status'] );
	}

	/**
	 * A trash row, inserted directly, that still holds a raw slug is moved aside by WordPress, so a live save or a restore onto that slug
	 * stores the slug itself, not a suffixed one.
	 */
	public function test_a_trash_row_holding_a_raw_slug_does_not_make_a_live_save_or_a_restore_take_a_suffix(): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
				Capabilities::TRASH        => true,
			)
		);

		// Update: a published post takes the slug of a trash row.
		$this->admin_post(
			array(
				'post_status' => 'trash',
				'post_name'   => 'raw-post-a',
			)
		);
		$mine = $this->live( 'mine-raw' );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'raw-post-a',
			)
		);
		$this->assertSame( 'raw-post-a', $this->row_of( $mine )['slug'], 'Update: the raw slug is stored as it is.' );

		// Publish: a draft that goes live onto the slug of a trash row.
		$this->admin_post(
			array(
				'post_status' => 'trash',
				'post_name'   => 'raw-post-b',
			)
		);
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => '',
			)
		);
		$this->set_stored_slug( $draft, 'raw-post-b' );
		$this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'status' => 'publish',
			)
		);
		$this->assertSame( 'raw-post-b', $this->row_of( $draft )['slug'], 'Publish: the raw slug is stored as it is.' );

		// Create: a new published post onto the slug of a trash row.
		$this->admin_post(
			array(
				'post_status' => 'trash',
				'post_name'   => 'raw-post-c',
			)
		);
		$created = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Raw create',
				'slug'   => 'raw-post-c',
				'status' => 'publish',
			)
		);
		$this->assertSame( 'raw-post-c', $this->row_of( (int) $created['id'] )['slug'], 'Create: the raw slug is stored as it is.' );

		// Restore: a trashed post whose desired slug is held by a trash row.
		$restoring = $this->live( 'raw-post-d' );
		$this->assertIsArray( $this->trash( $restoring ), 'Control: the post is trashed.' );
		$this->admin_post(
			array(
				'post_status' => 'trash',
				'post_name'   => 'raw-post-d',
			)
		);
		$restored = $this->restore( $restoring );

		$this->assertIsArray( $restored, 'The restore succeeds.' );
		$this->assertSame( 'raw-post-d', $this->row_of( $restoring )['slug'], 'Restore: the raw slug is stored as it is.' );
	}

	/**
	 * An administrator trashes and restores a post that an agent restored to a slug from its title. The slug is kept, and it is not a
	 * trash name when the administrator publishes it.
	 */
	public function test_an_administrators_trash_and_untrash_after_a_restore_keeps_the_slug(): void {
		$post = $this->live_without_slug( 'Admin cycle title' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $post ), 'Control: the post is trashed.' );
		$this->assertIsArray( $this->restore( $post ), 'Control: the agent restores the post.' );
		$this->assertSame( 'admin-cycle-title', $this->row_of( $post )['slug'], 'Control: the restore gives the slug of the title.' );

		wp_set_current_user( $this->admin_id() );
		wp_trash_post( $post );
		$this->on( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		wp_untrash_post( $post );
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'publish',
			)
		);

		$row = $this->row_of( $post );
		$this->assertSame( 'admin-cycle-title', $row['slug'], 'The administrator\'s trash and untrash keep the slug.' );
		$this->assertStringNotContainsString( '__trashed', $row['slug'] );
		$this->assertSame( 'publish', $row['status'] );
	}

	// Fail-safe and the refusal's shape.

	/**
	 * Another plugin removes every wp_unique_post_slug filter during the check. The live slug save is refused, with nothing written.
	 */
	public function test_a_plugin_that_removes_the_slug_filters_during_the_call_gets_a_live_slug_save_refused_with_nothing_written(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);
		$before = $this->row_of( $mine );

		$this->on(
			'pre_wp_unique_post_slug',
			static function ( mixed $value ): mixed {
				remove_all_filters( 'wp_unique_post_slug' );

				return $value;
			},
			10,
			6
		);

		$result = $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $mine,
				'slug' => 'dupe-target',
			)
		);

		$this->assertSame( self::UNCHECKED, $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->row_of( $mine ), 'Nothing is written.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'No second post takes the slug.' );
	}

	/**
	 * The unchecked refusal carries the HTTP status 409 in its error data, as the other concurrency refusals do.
	 */
	public function test_the_unchecked_slug_refusal_carries_status_409_in_its_error_data(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$faults = 0;
		$this->blank_core_read( 'dupe-target', $mine, $faults );
		try {
			$result = $this->execute_ability(
				self::UPDATE_ABILITY,
				array(
					'id'   => $mine,
					'slug' => 'dupe-target',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The fault must have blanked core\'s uniqueness read.' );
		$this->assertWPError( $result );
		$this->assertSame( self::UNCHECKED, $result->get_error_code() );
		$this->assertSame( 409, ( (array) $result->get_error_data() )['status'] ?? null );
	}

	/**
	 * A locked page, one with a live child that its caller may not publish, keeps its slug without a slug check. The same slug is sent,
	 * and the verifying read is blanked, so only a check that runs on a locked page would refuse the call.
	 */
	public function test_a_locked_page_keeps_its_slug_without_a_slug_check_when_the_verifying_read_is_blanked(): void {
		$parent = $this->admin_post(
			array(
				'post_type' => 'page',
				'post_name' => 'locked-parent',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_name'   => 'locked-kid',
				'post_parent' => $parent,
			)
		);
		$agent = $this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);
		// Steadhand publish is held, but WordPress will not let this agent publish the page, so the page is locked.
		$this->on(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id ) use ( $agent ): array {
				if ( 'publish_post' === $cap && $agent === $user_id ) {
					return array( 'do_not_allow' );
				}

				return $caps;
			},
			10,
			3
		);

		$this->assertTrue( PostWriter::locked( get_post( $parent ) ), 'Control: the page is locked for this agent.' );

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_contains( $query, self::CHECK_READ ),
			$faults
		);
		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'    => $parent,
					'slug'  => 'locked-parent',
					'title' => 'Locked parent, edited',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertFalse( $result['isError'], 'A locked page is not refused by the slug check: ' . ( $result['content'][0]['text'] ?? '' ) );
		$this->assertSame( 'locked-parent', $result['structuredContent']['slug'], 'The locked page keeps its slug.' );
		$this->assertSame( 'locked-parent', $this->row_of( $parent )['slug'] );
		$this->assertSame( 'publish', $this->row_of( $parent )['status'] );
		$this->assertSame( 'Locked parent, edited', $this->title_of( $parent ), 'The title change is stored.' );
	}

	/**
	 * The same locked page, saved by the writer with its own slug sent. The slug is kept, and no check is made, so a verifying read that
	 * would be blanked is never made. A save that checked a locked page's slug would make that read, and the blank would refuse it.
	 */
	public function test_a_locked_page_saved_by_the_writer_with_its_own_slug_sent_keeps_it_without_a_check(): void {
		$parent = $this->admin_post(
			array(
				'post_type' => 'page',
				'post_name' => 'locked-direct',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_name'   => 'locked-direct-kid',
				'post_parent' => $parent,
			)
		);
		$agent = $this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);
		$this->on(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id ) use ( $agent ): array {
				if ( 'publish_post' === $cap && $agent === $user_id ) {
					return array( 'do_not_allow' );
				}

				return $caps;
			},
			10,
			3
		);
		$this->assertTrue( PostWriter::locked( get_post( $parent ) ), 'Control: the page is locked for this agent.' );

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_contains( $query, self::CHECK_READ ),
			$faults
		);
		try {
			$saved = $this->in_write(
				static fn(): int|\WP_Error => PostWriter::update(
					$parent,
					array(
						'post_name'  => 'locked-direct',
						'post_title' => 'Direct edit',
					),
					static fn(): bool => true
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertSame( 0, $faults, 'A locked page makes no slug check, so no verifying read is made for it.' );
		$this->assertSame( $parent, $saved, 'The writer saves the locked page: nothing refuses it.' );
		$this->assertSame( 'locked-direct', $this->row_of( $parent )['slug'] );
		$this->assertSame( 'publish', $this->row_of( $parent )['status'] );
		$this->assertSame( 'Direct edit', $this->title_of( $parent ) );
	}

	/**
	 * A slug change whose save another plugin moves into a registered custom live status, with core's uniqueness read blanked inside the
	 * write only. The guard sees the custom status, verifies the slug it had checked before the save, and stores that: no duplicate is
	 * stored, and the call reports a partial result that names the slug stored.
	 */
	public function test_a_slug_change_saved_into_a_custom_live_status_is_stored_without_a_duplicate_when_the_write_read_is_blanked(): void {
		register_post_status( 'in-review', array( 'protected' => true ) );
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->raise_status( 'publish', 'in-review' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'dupe-target'" ) && str_contains( $query, "ID != $mine" ) && self::on_stack( 'wp_insert_post' ),
			$faults
		);
		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $mine,
					'slug' => 'dupe-target',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertSame(
			array(
				'slug'   => 'dupe-target-2',
				'status' => 'in-review',
			),
			$this->row_of( $mine ),
			'The post is stored in the custom status under the slug the check verified before the save.'
		);
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'No duplicate is stored.' );
	}

	// Faults during the write: the read that makes core's answer fails inside wp_insert_post().

	/**
	 * Another post takes the slug between the check and the write, and core's read inside the write fails. A post already live keeps the
	 * slug it stored, and the call reports a partial result that names that slug.
	 */
	public function test_a_live_post_keeps_its_stored_slug_when_the_write_read_fails_after_another_post_takes_its_slug(): void {
		$mine = $this->live( 'mine' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);
		$armed = false;
		$this->race_for_fresh( $mine, $armed );

		$faults = 0;
		$this->blank_when(
			function ( string $query ) use ( &$armed, $mine ): bool {
				return $armed && str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'fresh'" ) && str_contains( $query, "ID != $mine" ) && self::on_stack( 'wp_insert_post' );
			},
			$faults
		);
		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $mine,
					'slug' => 'fresh',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertStringContainsString( 'mine', $this->refusal_text( $result ), 'The message names the stored slug.' );
		$this->assertSame( 'mine', $this->row_of( $mine )['slug'], 'The live post keeps its stored slug.' );
		$this->assertSame( 'publish', $this->row_of( $mine )['status'] );
		$this->assertSame( 1, $this->live_posts_with_slug( 'fresh' ), 'Only the other post has the slug fresh.' );
	}

	/**
	 * The same fault on a draft that is published onto the taken slug. The guard holds the draft to draft, so there is no live duplicate
	 * and the draft's slug is not a trash name.
	 */
	public function test_a_draft_going_live_is_held_to_draft_when_the_write_read_fails_after_another_post_takes_its_slug(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'mine-draft',
				'post_title'  => 'Draft',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$armed = false;
		$this->race_for_fresh( $draft, $armed );

		$faults = 0;
		$this->blank_when(
			function ( string $query ) use ( &$armed, $draft ): bool {
				return $armed && str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'fresh'" ) && str_contains( $query, "ID != $draft" ) && self::on_stack( 'wp_insert_post' );
			},
			$faults
		);
		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'     => $draft,
					'slug'   => 'fresh',
					'status' => 'publish',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );

		$row = $this->row_of( $draft );
		$this->assertSame( 'draft', $row['status'], 'The post is held to draft.' );
		$this->assertStringNotContainsString( '__trashed', $row['slug'], 'The draft\'s slug is not a trash name.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'fresh' ), 'No live duplicate of the slug is stored.' );
	}

	/**
	 * Makes another live post take the slug "fresh" from inside the write, once, after the check, and arms the in-write read fault from
	 * that moment, so the fixture itself is not blanked.
	 *
	 * @param int  $post_id The post being saved, which must not be the other post.
	 * @param bool $armed   Set to true once the other post exists.
	 */
	private function race_for_fresh( int $post_id, bool &$armed ): void {
		$taker = 0;
		$this->on(
			'wp_insert_post_parent',
			function ( mixed $parent_id, mixed $saved_id = 0 ) use ( &$taker, &$armed, $post_id ): mixed {
				if ( 0 === $taker && get_current_user_id() > 0 && $post_id === (int) $saved_id ) {
					$taker = -1;
					$taker = $this->admin_post( array( 'post_name' => 'fresh' ) );
					$armed = true;
				}

				return $parent_id;
			},
			10,
			2
		);
	}

	// The trash rollback's messages.

	/**
	 * A live post whose trash cannot be recorded is rolled back, and the rollback's untrash is itself blocked. The result says the post was
	 * moved to the trash, and the post is in the trash.
	 */
	public function test_a_trash_rollback_whose_untrash_is_blocked_reports_the_post_as_still_in_the_trash(): void {
		$post = $this->live( 'rollback-stuck' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);

		$forced = false;
		$this->on(
			'update_post_metadata',
			static function ( mixed $check, int $object_id, string $meta_key ) use ( &$forced, $post ): mixed {
				if ( $forced || $post !== $object_id || PostWriter::TRASH_TIME_META !== $meta_key ) {
					return $check;
				}

				$forced = true;

				return false;
			},
			10,
			5
		);
		$this->on( 'pre_untrash_post', '__return_false', 10, 1 );

		$result = $this->trash( $post );

		$this->assertTrue( $forced, 'Control: the trash marker write was made to fail.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( self::PARTIAL, $result->get_error_code() );
		$this->assertStringContainsString( 'was moved to the trash, but Steadhand could not record it', $result->get_error_message(), 'The result says the post was moved and is not recorded.' );
		$this->assertSame( 'trash', $this->row_of( $post )['status'], 'The post is in the trash.' );
	}

	/**
	 * A live post whose trash cannot be recorded is rolled back, and its slug cannot be checked in the rollback, so the rollback holds it to
	 * draft. The result says draft, and the stored status is draft.
	 */
	public function test_a_trash_rollback_that_cannot_verify_its_slug_reports_the_post_as_a_draft(): void {
		$post = $this->live( 'rollback-draft' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);

		$forced = false;
		$this->on(
			'update_post_metadata',
			static function ( mixed $check, int $object_id, string $meta_key ) use ( &$forced, $post ): mixed {
				if ( $forced || $post !== $object_id || PostWriter::TRASH_TIME_META !== $meta_key ) {
					return $check;
				}

				$forced = true;

				return false;
			},
			10,
			5
		);

		$faults = 0;
		$this->blank_when(
			function ( string $query ) use ( &$forced ): bool {
				return $forced && str_contains( $query, self::CHECK_READ );
			},
			$faults
		);
		try {
			$result = $this->trash( $post );
		} finally {
			$this->stop_blanking();
		}

		$this->assertTrue( $forced, 'Control: the trash marker write was made to fail.' );
		$this->assertGreaterThan( 0, $faults, 'The rollback\'s check was blanked.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( self::PARTIAL, $result->get_error_code() );
		$this->assertStringContainsString( 'moved the post back as draft', $result->get_error_message(), 'The result says the post is a draft.' );
		$this->assertSame( 'draft', $this->row_of( $post )['status'], 'The stored status is draft.' );
	}

	/**
	 * The hooks a nested insert is made from during a create: a filter on wp_insert_post_data before and after our guard, and a
	 * wp_unique_post_slug callback.
	 */
	public static function nested_insert_hooks(): array {
		return array(
			'wp_insert_post_data at 10'          => array(
				'wp_insert_post_data',
				10,
			),
			'wp_insert_post_data at PHP_INT_MAX' => array(
				'wp_insert_post_data',
				PHP_INT_MAX,
			),
			'wp_unique_post_slug callback'       => array(
				'wp_unique_post_slug',
				10,
			),
		);
	}

	/**
	 * Another plugin inserts another live post with its own slug, from inside a create's save. The create keeps the slug it asked for, as
	 * it does on a site without the check: the nested post's answer is not the create's answer, and both posts are stored as they are.
	 * The nested insert is made only once the create has reached its slug step, so it is inside the write, not the check before it.
	 *
	 * @param string $hook     The hook the nested insert is made from.
	 * @param int    $priority The priority of that hook.
	 *
	 * @dataProvider nested_insert_hooks
	 */
	public function test_a_create_that_another_plugin_nests_a_live_insert_into_keeps_its_slug( string $hook, int $priority ): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$armed = false;
		$this->on(
			'wp_insert_post_parent',
			static function ( mixed $parent_id, mixed $saved_id = 0 ) use ( &$armed ): mixed {
				if ( ! $armed && 0 === (int) $saved_id && get_current_user_id() > 0 ) {
					$armed = true;
				}

				return $parent_id;
			},
			10,
			2
		);

		$nested = 0;
		$this->on(
			$hook,
			static function ( mixed $value ) use ( &$armed, &$nested ): mixed {
				if ( ! $armed || 0 !== $nested ) {
					return $value;
				}

				$nested = -1;
				$nested = (int) wp_insert_post(
					array(
						'post_title'  => 'Other live post',
						'post_name'   => 'other-live',
						'post_status' => 'publish',
					)
				);

				return $value;
			},
			$priority,
			6
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'New one',
				'slug'   => 'new-one',
				'status' => 'publish',
			)
		);

		$this->assertGreaterThan( 0, $nested, 'The nested insert ran inside the write.' );
		$this->assertSame( 'new-one', $this->row_of( (int) $out['id'] )['slug'], 'The create keeps the slug it asked for.' );
		$this->assertSame( 'publish', $this->row_of( (int) $out['id'] )['status'] );
		$this->assertSame( 'other-live', $this->row_of( $nested )['slug'], 'The nested post is stored as WordPress gave it.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'new-one' ) );
		$this->assertSame( 1, $this->live_posts_with_slug( 'other-live' ) );
	}

	/**
	 * Another plugin saves a different live post from inside an update of this one, and that nested save's own in-write read is blanked, so
	 * it stores a slug another post has. The outer update is not changed by that: its own answer is free, so it keeps the slug it sent. The
	 * duplicate is the nested save's own, and it is not this save's to change.
	 */
	public function test_a_nested_save_of_another_live_post_with_a_blanked_read_does_not_make_the_outer_update_fall_back(): void {
		$this->live( 'dupe-target' );
		$mine  = $this->live( 'mine-en' );
		$other = $this->live( 'other-en' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'dupe-target'" ) && str_contains( $query, "ID != $other" ),
			$faults
		);
		$nested = false;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$nested, $mine, $other ): array {
				if ( $nested || (int) ( $postarr['ID'] ?? 0 ) !== $mine || 'post' !== ( $data['post_type'] ?? '' ) ) {
					return $data;
				}

				$nested = true;
				wp_update_post(
					array(
						'ID'        => $other,
						'post_name' => 'dupe-target',
					)
				);

				return $data;
			},
			10,
			2
		);

		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $mine,
					'slug' => 'mine-new',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertTrue( $nested, 'The nested save ran.' );
		$this->assertGreaterThan( 0, $faults, 'The nested save\'s read was blanked.' );
		$this->assertFalse( $result['isError'], 'The outer update is not refused or made partial: ' . ( $result['content'][0]['text'] ?? '' ) );
		$this->assertSame( 'mine-new', $this->row_of( $mine )['slug'], 'The outer update keeps the slug it sent.' );
	}

	/**
	 * A trash whose rollback goes through with nothing changed: the post is back as it was, so the result is the one the rollback gives on a
	 * site without the check, a failed update that changed nothing.
	 */
	public function test_a_trash_rollback_that_brings_the_post_back_unchanged_reports_nothing_changed(): void {
		$post = $this->live( 'rollback-plain' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);

		$forced = false;
		$this->on(
			'update_post_metadata',
			static function ( mixed $check, int $object_id, string $meta_key ) use ( &$forced, $post ): mixed {
				if ( $forced || $post !== $object_id || PostWriter::TRASH_TIME_META !== $meta_key ) {
					return $check;
				}

				$forced = true;

				return false;
			},
			10,
			5
		);

		$result = $this->trash( $post );

		$this->assertTrue( $forced, 'Control: the trash marker write was made to fail.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'steadhand_update_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'nothing was changed', $result->get_error_message() );
		$this->assertSame( array( 'publish', 'rollback-plain' ), array( $this->row_of( $post )['status'], $this->row_of( $post )['slug'] ) );
	}

	/**
	 * A trash whose rollback brings the post back with another slug, because another post took its old slug while it was in the trash. The
	 * result is partial, and it names the status and the slug the post has now.
	 */
	public function test_a_trash_rollback_that_brings_the_post_back_with_another_slug_names_that_slug(): void {
		$post = $this->live( 'rollback-slug' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);

		$forced = false;
		$this->on(
			'update_post_metadata',
			function ( mixed $check, int $object_id, string $meta_key ) use ( &$forced, $post ): mixed {
				if ( $forced || $post !== $object_id || PostWriter::TRASH_TIME_META !== $meta_key ) {
					return $check;
				}

				// Another post takes the old slug while the post is in the trash, before the rollback restores it.
				$forced = true;
				$this->admin_post( array( 'post_name' => 'rollback-slug' ) );

				return false;
			},
			10,
			5
		);

		$result = $this->trash( $post );

		$this->assertTrue( $forced, 'Control: the trash marker write was made to fail.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( self::PARTIAL, $result->get_error_code() );
		$this->assertStringContainsString( 'rollback-slug-2', $result->get_error_message(), 'The message names the slug the post has now.' );
		$this->assertSame( array( 'publish', 'rollback-slug-2' ), array( $this->row_of( $post )['status'], $this->row_of( $post )['slug'] ) );
	}

	/**
	 * A create during which another plugin inserts a private attachment is stored as it is on a site without Steadhand. The attachment's
	 * answer is of another post type, so it does not decide the post's slug, and the result is ok.
	 */
	public function test_a_create_during_which_another_plugin_inserts_a_private_attachment_is_ok_as_main(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$done = false;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$done ): array {
				if ( $done || 'Attachment host' !== ( $postarr['post_title'] ?? '' ) ) {
					return $data;
				}

				$done = true;
				wp_insert_attachment(
					array(
						'post_title'     => 'pic',
						'post_mime_type' => 'image/png',
						'post_status'    => 'private',
					)
				);

				return $data;
			},
			10,
			2
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Attachment host',
				'slug'   => 'want-att',
				'status' => 'publish',
			)
		);

		$this->assertTrue( $done, 'The attachment was inserted during the create.' );
		$this->assertSame( 'want-att', $this->row_of( (int) $out['id'] )['slug'] );
		$this->assertSame( 'publish', $this->row_of( (int) $out['id'] )['status'] );
	}

	/**
	 * A create during which another plugin inserts a page with its own slug is stored as main stores it: the page's answer is of another post
	 * type, and the post's slug is the one it asked for.
	 */
	public function test_a_create_during_which_another_plugin_inserts_a_page_is_ok_as_main(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$done = false;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$done ): array {
				if ( $done || 'Page host' !== ( $postarr['post_title'] ?? '' ) ) {
					return $data;
				}

				$done = true;
				wp_insert_post(
					array(
						'post_type'   => 'page',
						'post_title'  => 'Side page',
						'post_status' => 'publish',
					)
				);

				return $data;
			},
			10,
			2
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'Page host',
				'slug'   => 'want-page-host',
				'status' => 'publish',
			)
		);

		$this->assertTrue( $done, 'The page was inserted during the create.' );
		$this->assertSame( 'want-page-host', $this->row_of( (int) $out['id'] )['slug'] );
		$this->assertSame( 'publish', $this->row_of( (int) $out['id'] )['status'] );
	}

	/**
	 * The ways a write is made in the removal test.
	 *
	 * @return array<string, array{string}>
	 */
	public static function removal_ways(): array {
		return array(
			'update'  => array( 'update' ),
			'create'  => array( 'create' ),
			'restore' => array( 'restore' ),
		);
	}

	/**
	 * A plugin that removes every wp_insert_post_parent filter during a live write (the update, the create or the restore) leaves the save
	 * with no frame to close. The save is stored as it is on a site without Steadhand: the answer core recorded is verified, and nothing
	 * is wrong with it, so the result is ok and the slug asked for is stored.
	 *
	 * @param string $way The write: 'update', 'create' or 'restore'.
	 *
	 * @dataProvider removal_ways
	 */
	public function test_a_plugin_that_removes_the_parent_filters_during_a_write_is_stored_as_main_stores_it( string $way ): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
				Capabilities::TRASH   => true,
			)
		);

		if ( 'update' === $way ) {
			$post = $this->admin_post(
				array(
					'post_status' => 'publish',
					'post_name'   => 'old-removal',
				)
			);
		} elseif ( 'restore' === $way ) {
			$post = $this->live( 'want-removal' );
			$this->trash( $post );
		}

		$this->on(
			'wp_insert_post_data',
			static function ( array $data ): array {
				remove_all_filters( 'wp_insert_post_parent' );

				return $data;
			},
			5,
			2
		);

		if ( 'restore' === $way ) {
			$result = $this->restore( $post );
			$this->assertFalse( is_wp_error( $result ), 'The restore is reported as ok.' );
			$id = $post;
		} elseif ( 'update' === $way ) {
			$this->output_of(
				self::UPDATE_TOOL,
				array(
					'id'   => $post,
					'slug' => 'want-removal',
				)
			);
			$id = $post;
		} else {
			$out = $this->output_of(
				self::CREATE_TOOL,
				array(
					'title'  => 'Removal create',
					'slug'   => 'want-removal',
					'status' => 'publish',
				)
			);
			$id  = (int) $out['id'];
		}

		$this->assertSame( 'want-removal', $this->row_of( $id )['slug'], 'The slug asked for is stored.' );
		$this->assertSame( 'publish', $this->row_of( $id )['status'] );
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-removal' ), 'Only the one post has the slug.' );
	}

	/**
	 * A callback on a create asks core the slug question for its own post type with the post ID 0, and then inserts a post with that slug. Core's
	 * answer to the callback's question is recorded for the create, so the create reports a partial result, although each post stores the
	 * slug core gave it. This is a known limit (SPEC section 5), and the test documents it: the slugs are right and no duplicate is stored.
	 */
	public function test_a_nested_insert_of_the_same_type_that_asks_the_slug_question_itself_reports_partial_with_both_slugs_stored(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$done = false;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$done ): array {
				if ( $done || 'Limit host' !== ( $postarr['post_title'] ?? '' ) ) {
					return $data;
				}

				$done = true;
				$slug = wp_unique_post_slug( 'limit-comp', 0, 'publish', 'post', 0 );
				wp_insert_post(
					array(
						'post_title'  => 'Limit comp',
						'post_name'   => $slug,
						'post_status' => 'publish',
					)
				);

				return $data;
			},
			10,
			2
		);

		$result = $this->tool_result(
			self::CREATE_TOOL,
			array(
				'title'  => 'Limit host',
				'slug'   => 'want-limit',
				'status' => 'publish',
			)
		);

		$this->assertTrue( $done, 'The nested insert ran.' );
		$this->assertTrue( $result['isError'], 'Known limit: the create reports a partial result.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-limit' ), 'The create\'s slug is stored once.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'limit-comp' ), 'The nested post\'s slug is stored once.' );
	}
}
