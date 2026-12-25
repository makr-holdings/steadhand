<?php
/**
 * A save that stores a slug on a live status is checked against the other posts before it is written (PostWriter::verified_live_slug()).
 *
 * WordPress makes a slug unique for a live status with core's own read (wp_unique_post_slug()), and core takes a failed read as "the
 * slug is free". So a save that gave a published post a taken slug could store a duplicate address. These tests cover the healthy
 * behaviour, which must be what it was, and the faults: core's read blanked, and Steadhand's own read blanked too. A refusal stores
 * nothing and changes nothing else about the post.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\PostWriter;

/**
 * Covers update-post, restore-post and create-post on a live status, the healthy controls, the blanked reads, and the trash rollback.
 */
final class LiveSlugUniquenessTest extends TrashTestCase {

	private const UPDATE_TOOL = 'steadhand-update-post';
	private const CREATE_TOOL = 'steadhand-create-post';

	/** The start of every read core's wp_unique_post_slug() makes for a non-hierarchical type. */
	private const CORE_READ = 'SELECT post_name FROM';

	/** The marker in Steadhand's verifying read (PostWriter::slug_taken()). */
	private const CHECK_READ = '/* steadhand:held_slug */';

	/** The refusal for a live save whose slug cannot be checked. */
	private const UNCHECKED = 'steadhand_refused_slug_unchecked';

	/**
	 * The query filter this class added, or null.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $blank = null;

	/**
	 * Removes the query filter this class added, so later reads are honest again.
	 */
	protected function tearDown(): void {
		$this->stop_blanking();

		parent::tearDown();
	}

	/**
	 * Blanks each statement that matches, and counts them in $count. With $only, only the Nth matching statement is blanked, so a test
	 * can let one read pass and fail the next.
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
	 * Blanks core's uniqueness read for one slug, at one post ID, and counts it. The ID is core's own exclusion, so the read of another
	 * post, and Steadhand's read, are not blanked.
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
		$defaults = array(
			'post_name'   => $slug,
			'post_status' => 'publish',
		);
		return $this->admin_post( array_merge( $defaults, $fields ) );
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

		return $post;
	}

	/**
	 * The stored slug, status and title of a post, read uncached.
	 *
	 * @param int $post_id Post ID.
	 * @return array{slug: string, status: string, title: string}
	 */
	private function state_of( int $post_id ): array {
		clean_post_cache( $post_id );
		$post = get_post( $post_id );

		return array(
			'slug'   => (string) $post->post_name,
			'status' => (string) $post->post_status,
			'title'  => (string) $post->post_title,
		);
	}

	/**
	 * Sends a slug change to update-post, as the current agent, and returns the MCP result.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $slug    The slug to send.
	 * @return array<string, mixed>
	 */
	private function update_slug( int $post_id, string $slug ): array {
		return $this->tool_result(
			self::UPDATE_TOOL,
			array(
				'id'   => $post_id,
				'slug' => $slug,
			)
		);
	}

	// Healthy controls: the same result as before the check.

	/**
	 * A published post given a free slug keeps it exactly as sent.
	 */
	public function test_control_a_live_slug_change_to_a_free_slug_is_stored_as_sent(): void {
		$post = $this->live( 'my-old-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $post,
				'slug' => 'my-free-slug',
			)
		);

		$this->assertSame( 'my-free-slug', $out['slug'] );
		$this->assertSame( 'my-free-slug', $this->state_of( $post )['slug'] );
	}

	/**
	 * A published post given a taken slug gets core's suffix, as before.
	 */
	public function test_control_a_live_slug_change_to_a_taken_slug_gets_the_suffix(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$this->update_slug( $mine, 'dupe-target' );

		$this->assertSame( 'dupe-target-2', $this->state_of( $mine )['slug'] );
	}

	/**
	 * A draft with a slug a published post uses goes live without a slug in the call, and core's suffix is stored.
	 */
	public function test_control_a_draft_that_goes_live_with_a_taken_slug_gets_the_suffix(): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'dupe-target',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'status' => 'publish',
			)
		);

		$this->assertSame( 'publish', $out['status'] );
		$this->assertSame( 'dupe-target-2', $this->state_of( $draft )['slug'] );
	}

	/**
	 * A trashed post restored to publish, whose slug another published post now uses, gets core's suffix.
	 */
	public function test_control_a_restore_to_publish_with_a_taken_slug_gets_the_suffix(): void {
		$mine = $this->live( 'restore-me' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $mine ), 'Control: the post is trashed.' );
		$this->live( 'restore-me' );

		$restored = $this->restore( $mine );

		$this->assertIsArray( $restored, 'The restore succeeds.' );
		$this->assertSame( 'restore-me-2', $this->state_of( $mine )['slug'] );
		$this->assertSame( 'publish', $this->state_of( $mine )['status'] );
	}

	/**
	 * A published post with no stored slug, trashed and restored, gets the slug of its title, as before.
	 */
	public function test_control_a_restored_post_with_no_slug_gets_the_slug_of_its_title(): void {
		$post = $this->live_without_slug( 'Empty Slug Title' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $post ), 'Control: the post is trashed.' );

		$restored = $this->restore( $post );

		$this->assertIsArray( $restored, 'The restore succeeds.' );
		$this->assertSame( 'empty-slug-title', $this->state_of( $post )['slug'] );
		$this->assertSame( 'publish', $this->state_of( $post )['status'] );
	}

	/**
	 * A page given a slug that a sibling uses under another parent is allowed, as core allows it; under the same parent it is suffixed.
	 */
	public function test_control_a_page_slug_is_unique_only_under_the_same_parent(): void {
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
		$other = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_name'   => 'other',
				'post_parent' => $parent_b,
			)
		);
		$same  = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_name'   => 'same',
				'post_parent' => $parent_a,
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$allowed  = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $other,
				'slug' => 'kid',
			)
		);
		$suffixed = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $same,
				'slug' => 'kid',
			)
		);

		$this->assertSame( 'kid', $allowed['slug'], 'A page under another parent keeps the slug.' );
		$this->assertSame( 'kid-2', $suffixed['slug'], 'A page under the same parent gets the suffix.' );
	}

	/**
	 * Another plugin's wp_unique_post_slug filter still applies to a live save, and its value is stored as it returns it.
	 */
	public function test_control_another_plugins_wp_unique_post_slug_filter_still_applies(): void {
		$post = $this->live( 'plain-slug' );
		$this->on(
			'wp_unique_post_slug',
			static fn( string $slug ): string => $slug . '-plugin',
			20,
			6
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $post,
				'slug' => 'fresh-slug',
			)
		);

		$this->assertSame( 'fresh-slug-plugin', $out['slug'] );
	}

	/**
	 * A translation-style filter returns a slug another post already has, deliberately. Core's answer is free and is verified, so the
	 * filter's value is stored as it was before this check.
	 */
	public function test_control_a_filter_that_returns_a_taken_slug_is_stored_as_main_stores_it(): void {
		$this->live( 'dupe-target' );
		$post = $this->live( 'my-own-slug' );
		$this->on(
			'wp_unique_post_slug',
			static fn(): string => 'dupe-target',
			20,
			6
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $post,
				'slug' => 'fresh-slug',
			)
		);

		$this->assertSame( 'dupe-target', $out['slug'] );
		$this->assertSame( 'dupe-target', $this->state_of( $post )['slug'] );
	}

	/**
	 * A title-only edit of a published post makes no verifying read. Core's own read of the stored slug is what it always was.
	 */
	public function test_a_title_only_edit_of_a_published_post_makes_no_slug_check_read(): void {
		$post = $this->live( 'stay-put' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$steadhand = 0;
		$core      = 0;
		$counter   = static function ( $query ) use ( &$core, &$steadhand ) {
			if ( str_starts_with( (string) $query, self::CORE_READ ) && str_contains( (string) $query, 'ID !=' ) ) {
				++$core;
			}
			if ( str_contains( (string) $query, self::CHECK_READ ) ) {
				++$steadhand;
			}

			return $query;
		};
		$this->on( 'query', $counter );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $post,
				'title' => 'A new title',
			)
		);

		$this->assertSame( 'stay-put', $out['slug'] );
		$this->assertSame( 0, $steadhand, 'A title-only edit makes no verifying read.' );
		$this->assertSame( 1, $core, 'Core reads the stored slug once, as it always did.' );
	}

	/**
	 * A new published post with a taken slug gets the suffix, as before.
	 */
	public function test_control_a_new_published_post_with_a_taken_slug_gets_the_suffix(): void {
		$this->live( 'dupe-target' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'  => 'A new post',
				'slug'   => 'dupe-target',
				'status' => 'publish',
			)
		);

		$this->assertSame( 'dupe-target-2', $out['slug'] );
	}

	// Faults: core's uniqueness read is blanked. The duplicate is not stored, and the call is refused with nothing else changed.

	/**
	 * An update-post call: a published post is given a taken slug while core's read is blanked. The slug is not stored and nothing else changes.
	 */
	public function test_update_of_a_published_post_to_a_taken_slug_is_refused_when_core_read_is_blanked(): void {
		$taken  = $this->live( 'dupe-target' );
		$mine   = $this->live( 'my-own-slug', array( 'post_title' => 'Mine' ) );
		$before = $this->state_of( $mine );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$faults = 0;
		$this->blank_core_read( 'dupe-target', $mine, $faults );
		try {
			$result = $this->update_slug( $mine, 'dupe-target' );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The fault must have blanked core\'s uniqueness read.' );
		$this->assertSame( self::UNCHECKED, $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->state_of( $mine ), 'The post keeps its slug, status and title.' );
		$this->assertSame( 'dupe-target', $this->state_of( $taken )['slug'] );
	}

	/**
	 * An update-post call: a draft with a taken slug is published while core's read is blanked. The draft stays a draft with its slug.
	 */
	public function test_a_draft_going_live_with_a_taken_slug_is_refused_when_core_read_is_blanked(): void {
		$this->live( 'dupe-target' );
		$draft  = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'dupe-target',
				'post_title'  => 'Draft title',
			)
		);
		$before = $this->state_of( $draft );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$faults = 0;
		$this->blank_core_read( 'dupe-target', $draft, $faults );
		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'     => $draft,
					'status' => 'publish',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults );
		$this->assertSame( self::UNCHECKED, $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->state_of( $draft ), 'The draft is still a draft, with its slug and title.' );
	}

	/**
	 * A restore-post call: a trashed post is restored to publish while core's read is blanked. The post stays in the trash, unchanged.
	 */
	public function test_a_restore_to_publish_with_a_taken_slug_is_refused_when_core_read_is_blanked(): void {
		$mine = $this->live( 'restore-me', array( 'post_title' => 'Restored title' ) );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $mine ), 'Control: the post is trashed.' );
		$this->live( 'restore-me' );
		$before = $this->state_of( $mine );

		$faults = 0;
		$this->blank_core_read( 'restore-me', $mine, $faults );
		try {
			$result = $this->restore( $mine );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults );
		$this->assertInstanceOf( \WP_Error::class, $result, 'The restore must be refused.' );
		$this->assertSame( self::UNCHECKED, $result->get_error_code() );
		$this->assertSame( 'trash', $this->state_of( $mine )['status'], 'The post stays in the trash.' );
		$this->assertSame( $before, $this->state_of( $mine ), 'Nothing else about the post changed.' );
	}

	/**
	 * A restore-post call for a post with no stored slug: the title's slug is taken while core's read is blanked. The post stays in the trash.
	 */
	public function test_a_restore_with_no_slug_to_a_taken_title_slug_is_refused_when_core_read_is_blanked(): void {
		$post = $this->live_without_slug( 'Empty Slug Title' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertIsArray( $this->trash( $post ), 'Control: the post is trashed.' );
		$this->live( 'empty-slug-title' );
		$before = $this->state_of( $post );

		$faults = 0;
		$this->blank_core_read( 'empty-slug-title', $post, $faults );
		try {
			$result = $this->restore( $post );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults );
		$this->assertInstanceOf( \WP_Error::class, $result, 'The restore must be refused.' );
		$this->assertSame( self::UNCHECKED, $result->get_error_code() );
		$this->assertSame( $before, $this->state_of( $post ) );
	}

	/**
	 * A create-post call: a published post with a taken slug while core's read is blanked is not created.
	 */
	public function test_a_new_published_post_with_a_taken_slug_is_refused_when_core_read_is_blanked(): void {
		$this->live( 'dupe-target' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$rows = $this->post_row_count();

		$faults = 0;
		$this->blank_core_read( 'dupe-target', 0, $faults );
		try {
			$result = $this->tool_result(
				self::CREATE_TOOL,
				array(
					'title'  => 'A new post',
					'slug'   => 'dupe-target',
					'status' => 'publish',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults );
		$this->assertSame( self::UNCHECKED, $this->refusal_code( $result ) );
		$this->assertSame( $rows, $this->post_row_count(), 'No post was created.' );
	}

	/**
	 * A filter that returns a taken slug is refused too when core's read is blanked for that slug: core's answer is then the taken slug,
	 * and it fails the check.
	 */
	public function test_a_filter_that_returns_a_taken_slug_is_refused_when_core_read_is_blanked(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->on(
			'wp_unique_post_slug',
			static fn(): string => 'dupe-target',
			20,
			6
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);
		$before = $this->state_of( $mine );

		$faults = 0;
		$this->blank_core_read( 'dupe-target', $mine, $faults );
		try {
			$result = $this->update_slug( $mine, 'dupe-target' );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults );
		$this->assertSame( self::UNCHECKED, $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->state_of( $mine ) );
	}

	/**
	 * Both reads fail: core's blanked and Steadhand's own verifying read too. Nothing is stored.
	 */
	public function test_a_live_slug_change_is_refused_when_core_and_steadhand_reads_are_both_blanked(): void {
		$this->live( 'dupe-target' );
		$mine   = $this->live( 'my-own-slug' );
		$before = $this->state_of( $mine );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_contains( $query, self::CHECK_READ ) || ( str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'dupe-target'" ) ),
			$faults
		);
		try {
			$result = $this->update_slug( $mine, 'dupe-target' );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'Both reads must have been blanked.' );
		$this->assertSame( self::UNCHECKED, $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->state_of( $mine ) );
	}

	/**
	 * Leftover rows: an earlier read left rows in wpdb's last result, which a blanked core read would take. The duplicate is still not stored.
	 */
	public function test_a_live_slug_change_is_not_stored_when_a_leftover_row_meets_a_blanked_core_read(): void {
		global $wpdb;

		$this->live( 'dupe-target' );
		$mine   = $this->live( 'my-own-slug' );
		$before = $this->state_of( $mine );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		// A read that returns rows, leaving them in $wpdb->last_result.
		$wpdb->get_results( "SELECT ID FROM {$wpdb->posts} LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixed test statement that leaves a row behind.

		$faults = 0;
		$this->blank_core_read( 'dupe-target', $mine, $faults );
		try {
			$result = $this->update_slug( $mine, 'dupe-target' );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults );
		$this->assertNotSame( 'dupe-target', $this->state_of( $mine )['slug'], 'No duplicate is stored.' );
		$this->assertSame( self::UNCHECKED, $this->refusal_code( $result ) );
		$this->assertSame( $before, $this->state_of( $mine ) );
	}

	/**
	 * The write's own read, the second line: the check's read passes, and core's read made inside wp_insert_post() is blanked. The slug
	 * verified before the write is what is stored, not the value the blanked read gave.
	 */
	public function test_a_read_that_fails_only_during_the_write_stores_the_slug_verified_before_it(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		// Only core's read made inside wp_insert_post() is blanked: the check's read, made before the write, is not.
		$faults = 0;
		$this->blank_when(
			static function ( string $query ) use ( $mine ): bool {
				return str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'dupe-target'" ) && str_contains( $query, "ID != $mine" ) && self::on_stack( 'wp_insert_post' );
			},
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

		// The write's own answer could not be read, so the slug is the one the check verified before the save. The save is reported
		// as partial, not as a success: the fault is recorded, and the message names the slug that was stored.
		$this->assertSame( 1, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( 'steadhand_update_partial', $this->refusal_code( $result ) );
		$this->assertSame( 'dupe-target-2', $this->state_of( $mine )['slug'] );
		$this->assertStringContainsString( 'dupe-target-2', $this->refusal_text( $result ) );
	}

	// The trash rollback to a live status: held to draft, reported as partial.

	/**
	 * A live post whose trash markers cannot be stored is rolled back to its live status. Its slug cannot be checked, because Steadhand's
	 * own read is blanked after the failure, so the rollback holds it to draft, and the call reports it as partial.
	 */
	public function test_a_trash_rollback_to_a_live_status_whose_slug_cannot_be_checked_is_held_to_draft(): void {
		$post = $this->live( 'rollback-live' );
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

		// The blank starts once the marker write has failed, so only the rollback's own check is blanked.
		$faults = 0;
		$this->blank_when(
			static function ( string $query ) use ( &$forced ): bool {
				return $forced && str_contains( $query, self::CHECK_READ );
			},
			$faults
		);
		try {
			$result = $this->trash( $post );
		} finally {
			$this->stop_blanking();
		}

		$this->assertTrue( $forced, 'Control: the marker write was made to fail.' );
		$this->assertGreaterThan( 0, $faults, 'The rollback\'s check was blanked.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );
		$this->assertSame( 'draft', $this->state_of( $post )['status'], 'The post is not left live with an unchecked slug.' );
	}

	/**
	 * The number of live posts (publish, future or private) that store the given slug, whatever their type.
	 *
	 * @param string $slug The slug.
	 */
	private function live_posts_with_slug( string $slug ): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A test that reads or sets the stored row directly, on purpose.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_name = %s AND post_status IN ('publish', 'future', 'private')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the table name is interpolated; it is WordPress's own.
				$slug
			)
		);
	}

	/**
	 * A live create from a title alone, whose slug core's in-write read cannot check, is not stored as a duplicate. The check's own
	 * read, made before the write, still gives the post the suffix; the in-write fault is recorded, so the save is not a clean success.
	 */
	public function test_a_live_create_from_a_title_is_not_stored_as_a_duplicate_when_the_write_read_is_blanked(): void {
		$this->live( 'plain-title' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'plain-title'" ) && self::on_stack( 'wp_insert_post' ),
			$faults
		);
		try {
			$result = $this->tool_result(
				self::CREATE_TOOL,
				array(
					'title'  => 'Plain Title',
					'status' => 'publish',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		// The post exists, under the suffix the check verified before the save, and the result is partial: the fault is recorded.
		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( 'steadhand_update_partial', $this->refusal_code( $result ) );
		$this->assertStringContainsString( 'plain-title-2', $this->refusal_text( $result ) );
		$this->assertSame( 1, $this->live_posts_with_slug( 'plain-title' ), 'Only the fixture has the slug that is taken.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'plain-title-2' ), 'The new post has the slug the check verified.' );
	}

	/**
	 * A draft published onto a taken slug, whose in-write read is blanked, is not stored as a duplicate.
	 */
	public function test_a_draft_published_onto_a_taken_slug_is_not_stored_as_a_duplicate_when_the_write_read_is_blanked(): void {
		$this->live( 'dupe-target' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'my-draft',
				'post_title'  => 'Draft title',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'dupe-target'" ) && self::on_stack( 'wp_insert_post' ),
			$faults
		);
		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'     => $draft,
					'slug'   => 'dupe-target',
					'status' => 'publish',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( 'steadhand_update_partial', $this->refusal_code( $result ) );
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'The published draft did not take the slug that is taken.' );
		$this->assertSame( 'dupe-target-2', $this->state_of( $draft )['slug'] );
	}

	/**
	 * A restore whose post has a real name again deletes the desired slug the trash stored. WordPress deletes that meta when its value is
	 * not empty, but not when it is empty, so an empty value would stay and a later trash would add another row beside it.
	 */
	public function test_a_restore_that_already_has_its_slug_deletes_the_stale_desired_slug(): void {
		$post = $this->live_without_slug( 'Stale title' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
				Capabilities::TRASH   => true,
			)
		);
		$this->trash( $post );
		$this->assertTrue( metadata_exists( 'post', $post, '_wp_desired_post_slug' ), 'The trash stored the desired slug, which is empty.' );

		// The first save of a restore stored a real slug, so the name is no longer the trash marker when the restore runs.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_name' => 'real-slug' ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A test that reads or sets the stored row directly, on purpose.
		clean_post_cache( $post );

		$this->restore( $post );

		$this->assertFalse( metadata_exists( 'post', $post, '_wp_desired_post_slug' ), 'The stale desired slug is deleted.' );
	}
}
