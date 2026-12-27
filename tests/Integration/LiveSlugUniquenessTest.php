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

	/** The partial result for a write whose slug the guard had to change. */
	private const PARTIAL = 'steadhand_update_partial';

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

	/**
	 * A create with a slug a live post has, saved as a draft and raised to publish by another plugin, while Steadhand's own verifying read is
	 * blanked. The raise check cannot verify the slug, so the fault is recorded under the save's token (the insert has no ID yet), and the
	 * call reports it as partial, naming what is stored. It is not reported as a success.
	 */
	public function test_a_create_raised_to_publish_with_a_taken_slug_is_reported_as_partial_when_steadhand_read_is_blanked(): void {
		$this->live( 'dupe-target' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ): array {
				if ( 'draft' === $data['post_status'] ) {
					$data['post_status'] = 'publish';
				}

				return $data;
			},
			10,
			1
		);

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_contains( $query, 'steadhand:held_slug' ),
			$faults
		);
		try {
			$result = $this->tool_result(
				self::CREATE_TOOL,
				array(
					'title'  => 'Raised create',
					'slug'   => 'dupe-target',
					'status' => 'draft',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'Steadhand\'s verifying read must have been blanked.' );
		$this->assertSame( 'steadhand_update_partial', $this->refusal_code( $result ), 'The raised create is reported as partial, not as ok.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'The taken slug is not stored on a second live post.' );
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

	/**
	 * Makes another live post take $slug from inside the write of a save of $post_id (0 for a create), once, when WordPress reaches that
	 * save's slug step. The check before the write has already passed by then, so the write's own read is the only one that can see the
	 * taker. $at picks the save of the post in the call that counts: 1 is the first, 2 the second.
	 *
	 * @param int    $post_id The post's ID, or 0 for a create.
	 * @param string $slug    The slug the other post takes.
	 * @param bool   $armed   Set to true once the other post exists.
	 * @param int    $at      Which save of the post counts, from 1.
	 */
	private function race_for( int $post_id, string $slug, bool &$armed, int $at = 1 ): void {
		$calls = 0;
		$taker = 0;
		$this->on(
			'wp_insert_post_parent',
			function ( mixed $parent_id, mixed $saved_id = 0 ) use ( &$calls, &$taker, &$armed, $post_id, $slug, $at ): mixed {
				if ( 0 === $taker && get_current_user_id() > 0 && $post_id === (int) $saved_id && ++$calls === $at ) {
					$taker = -1;
					$taker = $this->admin_post( array( 'post_name' => $slug ) );
					$armed = true;
				}

				return $parent_id;
			},
			10,
			2
		);
	}

	/**
	 * Blanks the first read of core's uniqueness check for $slug at $id that is made inside a save, once $armed is set. That is the write's
	 * own read: the check before the write runs outside wp_insert_post(), so it is not blanked.
	 *
	 * @param string $slug  The slug core checks.
	 * @param int    $id    The post's ID, or 0 for a create.
	 * @param bool   $armed Whether the blanking applies yet.
	 * @param int    $count Incremented for each blanked statement.
	 */
	private function blank_write_read( string $slug, int $id, bool &$armed, int &$count ): void {
		$this->blank_when(
			function ( string $query ) use ( &$armed, $slug, $id ): bool {
				return $armed && str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = '$slug'" ) && str_contains( $query, "ID != $id" ) && self::on_stack( 'wp_insert_post' );
			},
			$count,
			1
		);
	}

	/**
	 * Another plugin's callback on wp_unique_post_slug, at priority 10, asks core the same question for the same post from inside core's own
	 * call, and returns its input unchanged. Core's answer to the nested question can be free while the outer answer is taken.
	 *
	 * @param string $slug The slug asked.
	 * @param int    $id   The post's ID, or 0 for a create.
	 */
	private function nested_same_question( string $slug, int $id ): void {
		$inside = false;
		$this->on(
			'wp_unique_post_slug',
			function ( mixed $value ) use ( &$inside, $slug, $id ): mixed {
				if ( $inside ) {
					return $value;
				}

				$inside = true;
				try {
					wp_unique_post_slug( $slug, $id, 'publish', 'post', 0 );
				} finally {
					$inside = false;
				}

				return $value;
			},
			10,
			6
		);
	}

	/**
	 * The stored slug of a post, as WordPress stores it: the one a save of the post keeps.
	 *
	 * @param int $post_id Post ID.
	 */
	private function slug_of( int $post_id ): string {
		return $this->state_of( $post_id )['slug'];
	}

	/**
	 * The four ways a call can store a slug on a live status that a blanked write read can take: an update, a publish of a draft, a create
	 * and a restore.
	 */
	public static function same_question_writes(): array {
		return array(
			'update'  => array( 'update' ),
			'publish' => array( 'publish' ),
			'create'  => array( 'create' ),
			'restore' => array( 'restore' ),
		);
	}

	/**
	 * The write's own read is blanked, so core's answer is the taken slug, and another callback asks core the same question for the same post
	 * from inside that call, where the answer is free. The taken answer is the one the save stores, so it is verified: the call is not ok
	 * with the taken slug, and only the existing post has it.
	 *
	 * @param string $way Which write: 'update', 'publish', 'create' or 'restore'.
	 *
	 * @dataProvider same_question_writes
	 */
	public function test_a_blanked_write_read_is_not_hidden_by_a_free_nested_answer_for_the_same_post( string $way ): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
				Capabilities::TRASH        => true,
			)
		);

		$this->live( 'want-en' );
		switch ( $way ) {
			case 'update':
				$target = $this->live( 'mine-en' );
				$call   = fn(): array => $this->tool_result(
					self::UPDATE_TOOL,
					array(
						'id'   => $target,
						'slug' => 'want-en',
					)
				);
				break;
			case 'publish':
				$target = $this->admin_post(
					array(
						'post_status' => 'draft',
						'post_name'   => 'want-en',
						'post_title'  => 'Draft en',
					)
				);
				$call   = fn(): array => $this->tool_result(
					self::UPDATE_TOOL,
					array(
						'id'     => $target,
						'status' => 'publish',
					)
				);
				break;
			case 'create':
				$target = 0;
				$call   = fn(): array => $this->tool_result(
					self::CREATE_TOOL,
					array(
						'title'  => 'Want En',
						'status' => 'publish',
					)
				);
				break;
			default:
				$target = $this->live( 'want-en-old' );
				$this->set_stored_slug_for_restore( $target, 'want-en' );
				$this->trash( $target );
				$this->live( 'want-en' );
				$call = fn(): array => $this->tool_result( self::RESTORE_TOOL, array( 'id' => $target ) );
		}

		$armed = true;
		$this->nested_same_question( 'want-en', $target );
		$faults = 0;
		$this->blank_write_read( 'want-en', $target, $armed, $faults );
		try {
			$result = $call();
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		if ( $result['isError'] ) {
			$this->assertContains( $this->refusal_code( $result ), array( self::PARTIAL, self::UNCHECKED ), 'A refusal or a partial result.' );
		} else {
			$this->assertNotSame( 'want-en', $result['structuredContent']['slug'] ?? '', 'An ok result never stores the taken slug.' );
		}
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-en' ), 'Only the existing post has the slug.' );
	}

	/**
	 * Sets the desired slug of a trashed post, the one a restore puts back. The post is trashed afterwards, so the name it keeps is set here.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $slug    The slug the restore puts back.
	 */
	private function set_stored_slug_for_restore( int $post_id, string $slug ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'post_name' => $slug ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets the name the post has before the trash, so the restore puts that slug back.
		clean_post_cache( $post_id );
	}

	/**
	 * A nested same-post update from a filter on wp_insert_post_data, with the outer update's own write read blanked. The outer answer is
	 * taken, the nested save stores its own slug, and the outer update does not store the taken one.
	 */
	public function test_a_nested_same_post_update_does_not_let_a_blanked_write_read_store_a_duplicate(): void {
		$this->live( 'want-en' );
		$mine = $this->live( 'mine-en' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$armed  = true;
		$faults = 0;
		$this->blank_write_read( 'want-en', $mine, $armed, $faults );
		$nested = false;
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$nested, $mine ): array {
				if ( $nested || (int) ( $postarr['ID'] ?? 0 ) !== $mine || 'post' !== ( $data['post_type'] ?? '' ) ) {
					return $data;
				}

				$nested = true;
				wp_update_post(
					array(
						'ID'        => $mine,
						'post_name' => 'nested-en',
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
					'slug' => 'want-en',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertTrue( $nested, 'The nested update ran.' );
		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-en' ), 'Only the existing post has the slug.' );
		if ( ! $result['isError'] ) {
			$this->assertNotSame( 'want-en', $result['structuredContent']['slug'] ?? '', 'An ok result never stores the taken slug.' );
		}
	}

	/**
	 * A create that falls back names the new post's ID in its message, because the adapter sends only the message, and its change-log row
	 * names the same post.
	 */
	public function test_a_create_that_falls_back_names_the_new_post_id_in_its_message_and_logs_it(): void {
		$this->live( 'want-en' );
		$agent = $this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$armed  = true;
		$faults = 0;
		$this->blank_write_read( 'want-en', 0, $armed, $faults );
		try {
			$result = $this->tool_result(
				self::CREATE_TOOL,
				array(
					'title'  => 'Want En',
					'status' => 'publish',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$found = get_posts(
			array(
				'name'        => 'want-en-2',
				'post_type'   => 'post',
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		$id    = (int) ( $found[0] ?? 0 );
		$this->assertGreaterThan( 0, $id, 'The post was created with the slug the check verified.' );

		$text = $this->refusal_text( $result );
		$this->assertStringContainsString( "ID $id", $text, 'The message names the new post\'s ID.' );
		$this->assertStringContainsString( 'steadhand/get-post', $text, 'The message says how to check the post.' );
		$this->assertSame( $id, (int) $this->latest_row( $agent )['object_id'], 'The change-log row names the new post.' );
	}

	/**
	 * A draft named "draft__trashed" keeps that name when its new slug cannot be checked. The trash marker rule is for a restore only.
	 */
	public function test_a_draft_named_draft_trashed_keeps_its_name_when_its_new_slug_cannot_be_checked(): void {
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft__trashed',
				'post_title'  => 'Draft one',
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
			static fn( string $query ): bool => str_contains( $query, self::CHECK_READ ),
			$faults
		);
		try {
			$this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $draft,
					'slug' => 'new-draft-slug',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The check was blanked.' );
		$this->assertSame( array( 'draft', 'draft__trashed' ), array( $this->state_of( $draft )['status'], $this->slug_of( $draft ) ) );
	}

	/**
	 * A live post named "about__trashed" whose write fails keeps its slug and stays live. The slug the check verified before the write was
	 * taken by then, so the write keeps the stored slug, and the result is partial.
	 */
	public function test_a_live_post_named_about_trashed_keeps_its_slug_and_stays_live_when_its_write_fails(): void {
		$this->live( 'about-new' );
		$post = $this->live( 'about__trashed' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$armed = false;
		$this->race_for( $post, 'about-new-2', $armed );
		$faults = 0;
		$this->blank_write_read( 'about-new', $post, $armed, $faults );
		try {
			$result = $this->update_slug( $post, 'about-new' );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertStringContainsString( 'about__trashed', $this->refusal_text( $result ) );
		$this->assertSame( array( 'publish', 'about__trashed' ), array( $this->state_of( $post )['status'], $this->slug_of( $post ) ) );
	}

	/**
	 * A restore whose write fails after another post takes the slug the restore asked for reports the fault. The restore's own save is the one
	 * that faults, and its result is partial, not ok.
	 */
	public function test_a_restore_whose_write_fails_after_another_post_takes_its_slug_reports_the_fault(): void {
		$post = $this->live( 'fault-en' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertFalse( is_wp_error( $this->trash( $post ) ), 'Control: the post is in the trash.' );

		$armed = false;
		$this->race_for( $post, 'fault-en', $armed );
		$faults = 0;
		$this->blank_write_read( 'fault-en', $post, $armed, $faults );
		try {
			$result = $this->tool_result( self::RESTORE_TOOL, array( 'id' => $post ) );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertStringContainsString( "with ID $post", $this->refusal_text( $result ), 'The fault of the restore\'s own save is what is reported, not a later backstop.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'fault-en' ), 'Only the other post has the slug.' );
	}

	/**
	 * A draft published without a slug onto a slug another post holds, whose write fails. The save is held to the live rule: it is not stored
	 * as a live duplicate.
	 */
	public function test_a_draft_published_without_a_slug_onto_a_taken_slug_is_not_stored_as_a_duplicate_when_the_write_fails(): void {
		$this->live( 'want-en' );
		$draft = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => 'want-en',
				'post_title'  => 'Draft en',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$armed = false;
		$this->race_for( $draft, 'want-en-2', $armed );
		$faults = 0;
		$this->blank_write_read( 'want-en', $draft, $armed, $faults );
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

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-en' ), 'Only the other post has the slug.' );
		$this->assertSame( 'draft', $this->state_of( $draft )['status'] );
	}

	/**
	 * A restore of a post that had no slug, whose second save (the one that gives it the slug of its title) takes the slug another post
	 * takes in the write, and whose write read is blanked. The second save is guarded, so no live duplicate of the title slug is stored.
	 */
	public function test_a_restore_of_a_slugless_post_does_not_store_a_duplicate_title_slug_when_its_second_save_fails(): void {
		$post = $this->live_without_slug( 'Empty Slug Title' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertFalse( is_wp_error( $this->trash( $post ) ), 'Control: the post is in the trash.' );

		$armed = false;
		$this->race_for( $post, 'empty-slug-title', $armed, 2 );
		$faults = 0;
		$this->blank_write_read( 'empty-slug-title', $post, $armed, $faults );
		try {
			$result = $this->tool_result( self::RESTORE_TOOL, array( 'id' => $post ) );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The second save\'s read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertSame( 1, $this->live_posts_with_slug( 'empty-slug-title' ), 'Only the other post has the title slug.' );
		$this->assertSame( 'draft', $this->state_of( $post )['status'] );
		$this->assertNotSame( '__trashed', $this->slug_of( $post ), 'The draft does not keep the trash marker as its slug.' );
	}

	/**
	 * The same restore with the check blanked as well, so the post is held to draft. Its name is the trash marker, which is not an address:
	 * the draft has no slug, rather than the marker.
	 */
	public function test_a_restore_of_a_slugless_post_held_to_draft_does_not_keep_the_trash_marker_as_its_slug(): void {
		$this->admin_post( array( 'post_name' => 'empty-slug-title' ) );
		$post = $this->live_without_slug( 'Empty Slug Title' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertFalse( is_wp_error( $this->trash( $post ) ), 'Control: the post is in the trash.' );

		$faults = 0;
		$this->blank_when(
			static fn( string $query ): bool => str_contains( $query, self::CHECK_READ ) && str_contains( $query, "post_name = 'empty-slug-title-2'" ) && self::on_stack( 'wp_insert_post' ),
			$faults
		);
		try {
			$result = $this->tool_result( self::RESTORE_TOOL, array( 'id' => $post ) );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The check was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertSame( array( 'draft', '' ), array( $this->state_of( $post )['status'], $this->slug_of( $post ) ) );
	}

	/**
	 * A slug that a pre_wp_unique_post_slug override gives is not read, so it is not verified, and it is stored as the override gives it, as
	 * it is on a site without the check.
	 */
	public function test_a_taken_slug_given_by_a_pre_wp_unique_post_slug_override_is_stored_as_the_override_gives_it(): void {
		$this->live( 'want-en' );
		$mine = $this->live( 'mine-en' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);
		$this->on(
			'pre_wp_unique_post_slug',
			static function ( mixed $value, mixed $slug ): mixed {
				return 'want-en' === $slug ? 'want-en' : $value;
			},
			10,
			6
		);

		$result = $this->update_slug( $mine, 'want-en' );

		$this->assertFalse( $result['isError'], 'The override is stored, as main stores it: ' . ( $result['content'][0]['text'] ?? '' ) );
		$this->assertSame( 'want-en', $this->slug_of( $mine ) );
	}

	/**
	 * The answer recorder is removed inside wp_insert_post(), before core's read, and core's read is blanked. The answer is then not recorded,
	 * so the guard cannot verify it, and the write must not store the taken slug.
	 */
	public function test_a_slug_answer_whose_recorder_was_removed_inside_the_write_is_not_stored_unverified(): void {
		$this->live( 'want-en' );
		$mine = $this->live( 'mine-en' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$armed = false;
		$this->on(
			'wp_insert_post_parent',
			static function ( mixed $parent_id, mixed $saved_id = 0 ) use ( &$armed, $mine ): mixed {
				if ( $mine === (int) $saved_id && get_current_user_id() > 0 ) {
					$armed = true;
					remove_all_filters( 'wp_unique_post_slug', PHP_INT_MIN );
				}

				return $parent_id;
			},
			10,
			2
		);
		$faults = 0;
		$this->blank_write_read( 'want-en', $mine, $armed, $faults );
		try {
			$result = $this->update_slug( $mine, 'want-en' );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-en' ), 'Only the other post has the slug.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertSame( 'want-en-2', $this->slug_of( $mine ), 'The slug the check verified is stored.' );
	}

	/**
	 * Sets a post's stored slug to '', as a post saved without one has it. A test helper.
	 *
	 * @param int $post_id Post ID.
	 */
	private function clear_stored_slug( int $post_id ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'post_name' => '' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets the stored name, as a post saved that way has it.
		clean_post_cache( $post_id );
	}

	/**
	 * The post types the rollback test runs for.
	 *
	 * @return array<string, array{string}>
	 */
	public static function post_types(): array {
		return array(
			'post' => array( 'post' ),
			'page' => array( 'page' ),
		);
	}

	/**
	 * A slugless live post whose trash markers cannot be stored is rolled back. The restore to its status falls back to draft, because the
	 * title's slug is taken and the rollback's core reads are blanked. The result gives the status the post has now, and is partial: it is
	 * not the "nothing was changed" failure, which would be wrong for a post that is now a draft with no slug.
	 *
	 * @param string $type The post type.
	 *
	 * @dataProvider post_types
	 */
	public function test_a_trash_rollback_that_falls_back_to_draft_reports_the_status_the_post_has_now( string $type ): void {
		$taker = $this->admin_post(
			array(
				'post_type'   => $type,
				'post_status' => 'publish',
				'post_name'   => 'rollback-fallback',
				'post_title'  => 'Holds the title slug',
			)
		);
		$post  = $this->admin_post(
			array(
				'post_type'   => $type,
				'post_status' => 'publish',
				'post_title'  => 'Rollback fallback',
			)
		);
		$this->clear_stored_slug( $post );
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

		// Once the marker write has failed, every core uniqueness read is blanked: the rollback's restore cannot see the taken slug.
		$faults = 0;
		$this->blank_when(
			static function ( string $query ) use ( &$forced ): bool {
				return $forced && str_starts_with( $query, self::CORE_READ ) && str_contains( $query, 'ID !=' );
			},
			$faults
		);
		try {
			$result = $this->trash( $post );
		} finally {
			$this->stop_blanking();
		}

		$this->assertTrue( $forced, 'Control: the marker write was made to fail.' );
		$this->assertGreaterThan( 0, $faults, 'The rollback\'s core reads were blanked.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( self::PARTIAL, $result->get_error_code() );
		$this->assertStringContainsString( 'moved the post back as draft', $result->get_error_message(), 'The message gives the status the post has now.' );
		$this->assertSame( array( 'draft', '' ), array( $this->state_of( $post )['status'], $this->state_of( $post )['slug'] ), 'The post is a draft with no slug.' );
		$this->assertSame( 'rollback-fallback', $this->state_of( $taker )['slug'], 'The other post keeps the slug.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'rollback-fallback' ), 'No duplicate.' );
	}

	/**
	 * A restore whose own save reads are blanked, with a nested save of the same post that throws between WordPress's parent filter and its
	 * data filter. The nested save leaves its frame open, so the restore's guard finds a stale frame of the same post on top. The restore's
	 * own answer was recorded before that frame, and it is still verified: the taken slug is not stored as a duplicate, and the result
	 * is partial, not ok.
	 */
	public function test_a_stale_frame_of_a_nested_same_post_save_does_not_hide_the_outer_restore_answer(): void {
		$post = $this->live( 'want-stale' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$this->assertFalse( is_wp_error( $this->trash( $post ) ), 'Control: the post is in the trash.' );
		$this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'want-stale',
			)
		);

		// Only the restore's own in-write read is blanked (the first one made inside wp_insert_post()), not its check before the write.
		$in     = false;
		$nested = false;
		$armed  = true;
		$faults = 0;
		$this->blank_write_read( 'want-stale', $post, $armed, $faults );
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$in, &$nested, $post ): array {
				if ( $nested || (int) ( $postarr['ID'] ?? 0 ) !== $post || 'post' !== ( $data['post_type'] ?? '' ) ) {
					return $data;
				}

				$nested = true;
				$in     = true;
				try {
					wp_update_post(
						array(
							'ID'         => $post,
							'post_title' => 'Nested stale',
						)
					);
				} catch ( \RuntimeException $e ) {
					unset( $e );
				}
				$in = false;

				return $data;
			},
			10,
			2
		);
		$this->on(
			'pre_wp_unique_post_slug',
			static function ( mixed $value ) use ( &$in ): mixed {
				if ( $in ) {
					throw new \RuntimeException( 'The nested save stops after its parent filter.' );
				}

				return $value;
			}
		);

		try {
			$result = $this->tool_result( self::RESTORE_TOOL, array( 'id' => $post ) );
		} finally {
			$this->stop_blanking();
		}

		$this->assertTrue( $nested, 'The nested save ran.' );
		$this->assertGreaterThan( 0, $faults, 'The restore\'s own read was blanked.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-stale' ), 'Only the other post has the slug.' );
		$this->assertTrue( $result['isError'], 'The restore is not reported as ok.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
	}

	/**
	 * A create whose own read is blanked, with a nested insert of another post that throws between the parent filter and the data filter.
	 * The nested insert leaves a stale frame with no token. The create's guard matches its own frame by its token, so the stale frame is
	 * skipped, and the create's answer is verified: no duplicate, and a partial result.
	 */
	public function test_a_stale_frame_of_a_nested_insert_does_not_hide_the_outer_create_answer(): void {
		$this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'want-token',
			)
		);
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);

		$in     = false;
		$nested = false;
		$armed  = true;
		$faults = 0;
		$this->blank_write_read( 'want-token', 0, $armed, $faults );
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$in, &$nested ): array {
				if ( $nested || 'Outer token' !== ( $postarr['post_title'] ?? '' ) ) {
					return $data;
				}

				$nested = true;
				$in     = true;
				try {
					wp_insert_post(
						array(
							'post_title'  => 'Nested token',
							'post_status' => 'publish',
						)
					);
				} catch ( \RuntimeException $e ) {
					unset( $e );
				}
				$in = false;

				return $data;
			},
			10,
			2
		);
		$this->on(
			'pre_wp_unique_post_slug',
			static function ( mixed $value ) use ( &$in ): mixed {
				if ( $in ) {
					throw new \RuntimeException( 'The nested insert stops after its parent filter.' );
				}

				return $value;
			}
		);

		try {
			$result = $this->tool_result(
				self::CREATE_TOOL,
				array(
					'title'  => 'Outer token',
					'slug'   => 'want-token',
					'status' => 'publish',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertTrue( $nested, 'The nested insert ran.' );
		$this->assertGreaterThan( 0, $faults, 'The create\'s own read was blanked.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-token' ), 'Only the existing post has the slug.' );
		$this->assertTrue( $result['isError'], 'The create is not reported as ok.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
	}

	/**
	 * A restore with a nested same-post update that completes (so its own frame is closed), with the restore's own read blanked and the
	 * slug taken. The nested update's frame must be closed before the restore's guard runs, or the restore's answer, recorded before the
	 * nested save, is not verified. No duplicate is stored, and the result is partial.
	 */
	public function test_a_restore_with_a_nested_same_post_update_does_not_store_a_duplicate_when_its_read_is_blanked(): void {
		$post = $this->live( 'want-closed' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertFalse( is_wp_error( $this->trash( $post ) ), 'Control: the post is in the trash.' );
		$this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'want-closed',
			)
		);

		$nested = false;
		$armed  = true;
		$faults = 0;
		$this->blank_write_read( 'want-closed', $post, $armed, $faults );
		$this->on(
			'wp_insert_post_data',
			static function ( array $data, array $postarr ) use ( &$nested, $post ): array {
				if ( $nested || (int) ( $postarr['ID'] ?? 0 ) !== $post || 'post' !== ( $data['post_type'] ?? '' ) ) {
					return $data;
				}

				$nested = true;
				wp_update_post(
					array(
						'ID'        => $post,
						'post_name' => 'nested-closed',
					)
				);

				return $data;
			},
			10,
			2
		);

		try {
			$result = $this->tool_result( self::RESTORE_TOOL, array( 'id' => $post ) );
		} finally {
			$this->stop_blanking();
		}

		$this->assertTrue( $nested, 'The nested update ran.' );
		$this->assertGreaterThan( 0, $faults, 'The restore\'s own read was blanked.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'want-closed' ), 'Only the existing post has the slug.' );
		$this->assertTrue( $result['isError'], 'The restore is not reported as ok.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
	}

	/**
	 * A plugin removes every wp_insert_post_parent filter during an update, with the update's own read blanked and the slug taken. The
	 * save has no frame to close, so the guard verifies the answer core recorded, and the taken slug is not stored.
	 */
	public function test_a_plugin_that_removes_the_parent_filters_during_an_update_still_has_a_blanked_read_caught(): void {
		$this->live( 'new-parent' );
		$post = $this->live( 'old-parent' );
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );

		$armed  = true;
		$faults = 0;
		$this->blank_write_read( 'new-parent', $post, $armed, $faults );
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ): array {
				remove_all_filters( 'wp_insert_post_parent' );

				return $data;
			},
			5,
			2
		);

		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'   => $post,
					'slug' => 'new-parent',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The update\'s own read was blanked.' );
		$this->assertSame( 1, $this->live_posts_with_slug( 'new-parent' ), 'Only the existing post has the slug.' );
		$this->assertTrue( $result['isError'], 'The update is not reported as ok.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
	}

	// Follow-ups: the message of a fallback names the slug stored, and a fault does not outlive its write.

	/**
	 * The guard set a checked slug, and the write's read was blanked, so the save is a fallback. A save_post listener then renames the post.
	 * The message names the slug the post has now, and does not say the slug was checked before the save: it was set, then changed.
	 */
	public function test_a_fallback_renamed_by_a_save_post_listener_is_reported_with_the_stored_slug_not_as_checked(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$faults = 0;
		$this->blank_when(
			static function ( string $query ) use ( $mine ): bool {
				return str_starts_with( $query, self::CORE_READ ) && str_contains( $query, "post_name = 'dupe-target'" ) && str_contains( $query, "ID != $mine" ) && self::on_stack( 'wp_insert_post' );
			},
			$faults
		);
		$rename = static function ( int $post_id ) use ( $mine ): void {
			global $wpdb;

			if ( $post_id === $mine ) {
				$wpdb->update( $wpdb->posts, array( 'post_name' => 'renamed-by-listener' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A rename made by a listener after the save, on purpose.
				clean_post_cache( $post_id );
			}
		};
		add_action( 'save_post', $rename, PHP_INT_MAX, 1 );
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
			remove_action( 'save_post', $rename, PHP_INT_MAX );
		}

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( 'renamed-by-listener', $this->state_of( $mine )['slug'], 'The listener renamed the post after the save.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$text = $this->refusal_text( $result );
		$this->assertStringContainsString( 'renamed-by-listener', $text, 'The message names the slug the post has now.' );
		$this->assertStringNotContainsString( 'checked before the save', $text, 'The slug was changed after the check, so the message does not say it was checked before the save.' );
	}

	/**
	 * Control for the test above: the same fallback, with no listener, names the slug it set, and says it was checked before the save.
	 */
	public function test_a_fallback_that_is_not_renamed_still_says_the_slug_was_checked_before_the_save(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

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

		$this->assertGreaterThan( 0, $faults, 'The write\'s read was blanked.' );
		$this->assertSame( 'dupe-target-2', $this->state_of( $mine )['slug'] );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertStringContainsString( 'checked before the save', $this->refusal_text( $result ), 'Control: the slug stored is the slug checked.' );
	}

	/**
	 * A kept fault: every read of the checked slug is blanked during the write, so the guard cannot verify that slug and keeps the live post's
	 * own slug. The message quotes the kept slug and says the post already had it; that is the post's slug now.
	 */
	public function test_a_kept_fallback_says_the_slug_the_post_already_had(): void {
		$this->live( 'dupe-target' );
		$mine = $this->live( 'my-own-slug' );
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH => true,
			)
		);

		$faults = 0;
		$this->blank_when(
			static function ( string $query ) use ( $mine ): bool {
				return str_contains( $query, 'dupe-target' ) && self::on_stack( 'wp_insert_post' );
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

		$this->assertGreaterThan( 0, $faults, 'The reads of the checked slug were blanked during the write.' );
		$this->assertSame( 'my-own-slug', $this->state_of( $mine )['slug'], 'The guard keeps the post\'s own slug.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertStringContainsString( 'kept the slug "my-own-slug" the post already had', $this->refusal_text( $result ), 'The kept slug is quoted and named as the one the post already had.' );
	}

	/**
	 * A restore whose slug fault is reported as partial leaves no fault behind: a healthy update of the same post later in the same request
	 * reports ok, with the slug it asked for.
	 */
	public function test_a_restore_fault_does_not_surface_on_a_later_healthy_update_of_the_same_post(): void {
		$post = $this->live( 'fault-en' );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertFalse( is_wp_error( $this->trash( $post ) ), 'Control: the post is in the trash.' );

		$armed = false;
		$this->race_for( $post, 'fault-en', $armed );
		$faults = 0;
		$this->blank_write_read( 'fault-en', $post, $armed, $faults );
		try {
			$restore = $this->tool_result( self::RESTORE_TOOL, array( 'id' => $post ) );
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The restore\'s write read was blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $restore ), 'The restore reports its own fault.' );

		$later = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'   => $post,
				'slug' => 'healthy-later-slug',
			)
		);

		$this->assertSame( 'healthy-later-slug', $later['slug'], 'A healthy update later in the request is not refused or reported with the earlier fault.' );
		$this->assertSame( 'healthy-later-slug', $this->state_of( $post )['slug'] );
	}

	/**
	 * A checked fault whose post row cannot be read after the save names no slug. The message says the post could not be read and points to
	 * steadhand/get-post, and does not report an empty slug as the one the post has. The control: a readable post names its stored slug.
	 */
	public function test_a_checked_fault_whose_post_row_cannot_be_read_names_no_slug(): void {
		$method = new \ReflectionMethod( \Steadhand\Pipeline\PostWriter::class, 'slug_fault_error' );

		$missing = $method->invoke(
			null,
			99999999,
			array(
				'kind' => 'checked',
				'set'  => 'abc',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $missing );
		$text = $missing->get_error_message();

		$this->assertStringContainsString( 'steadhand/get-post', $text, 'The message points to the post check.' );
		$this->assertStringContainsString( 'could not read the post with ID 99999999', $text, 'The message says the post could not be read.' );
		$this->assertStringNotContainsString( 'the slug ""', $text, 'An empty slug is not reported as the slug the post has.' );
		$this->assertStringNotContainsString( 'so something changed the slug', $text, 'It does not say the slug changed.' );

		$post = $this->admin_post(
			array(
				'post_name' => 'stored-slug-s3',
			)
		);

		$readable = $method->invoke(
			null,
			$post,
			array(
				'kind' => 'checked',
				'set'  => 'abc',
			)
		)->get_error_message();
		$this->assertStringContainsString( 'stored-slug-s3', $readable, 'Control: a readable post names the slug it has.' );
	}

	// Raised statuses (RaisedStatusSlugTest): a save that another plugin raises to a live status, whose check cannot be made.

	/**
	 * A pending save with a taken slug, raised to publish by another plugin, while Steadhand's verifying read is blanked. The check
	 * cannot be made, so the save takes the fallback an unverifiable live answer takes: the post is stored as a draft that keeps its own
	 * slug, no second live post has the taken slug, and the call is a partial result that names the status and the slug the post has.
	 */
	public function test_a_raised_pending_save_whose_verifying_read_is_blanked_is_held_to_draft_with_no_duplicate(): void {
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
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ): array {
				if ( 'pending' === $data['post_status'] ) {
					$data['post_status'] = 'publish';
				}

				return $data;
			},
			10,
			1
		);

		$faults = 0;
		$this->blank_when( static fn( string $query ): bool => str_contains( $query, self::CHECK_READ ), $faults );
		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'     => $draft,
					'slug'   => 'dupe-target',
					'status' => 'pending',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'The verifying read must have been blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'No second live post has the taken slug.' );
		$state = $this->state_of( $draft );
		$this->assertSame( 'draft', $state['status'], 'The raised post is held to draft.' );
		$this->assertSame( 'draft-own', $state['slug'], 'The draft keeps the slug it had.' );

		$text = $this->refusal_text( $result );
		$this->assertStringContainsString( 'draft', $text, 'The message names the status the post has.' );
		$this->assertStringContainsString( 'draft-own', $text, 'The message names the slug the post has.' );
	}

	/**
	 * A pending save with a taken slug, raised to publish, while core's own read inside the extra check is blanked. Core then reports the
	 * slug free, Steadhand's verifying read finds the taken slug, and the save falls back: no second live post, and a partial result.
	 */
	public function test_a_raised_save_whose_core_read_is_blanked_while_the_slug_is_taken_gets_no_duplicate(): void {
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
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ): array {
				if ( 'pending' === $data['post_status'] ) {
					$data['post_status'] = 'publish';
				}

				return $data;
			},
			10,
			1
		);

		$faults = 0;
		$this->blank_core_read( 'dupe-target', $draft, $faults );
		try {
			$result = $this->tool_result(
				self::UPDATE_TOOL,
				array(
					'id'     => $draft,
					'slug'   => 'dupe-target',
					'status' => 'pending',
				)
			);
		} finally {
			$this->stop_blanking();
		}

		$this->assertGreaterThan( 0, $faults, 'Core\'s read of the taken slug must have been blanked.' );
		$this->assertSame( self::PARTIAL, $this->refusal_code( $result ) );
		$this->assertSame( 1, $this->live_posts_with_slug( 'dupe-target' ), 'No second live post has the taken slug.' );
		$this->assertSame( 'draft', $this->state_of( $draft )['status'], 'The raised post is held to draft.' );
	}
}
