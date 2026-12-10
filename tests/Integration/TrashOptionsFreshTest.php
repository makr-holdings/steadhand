<?php
/**
 * The trash rules read five options. A change to one of them made in another request, after this request loaded its options, must
 * reach the trash writer's own final check before the post is trashed.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\PostWriter;
use Steadhand\Pipeline\TrashRules;

/**
 * Covers TrashRules::refresh_options(), called by PostWriter::trash() before its protected-page, sticky and live-children checks.
 * Each fixture primes the option (so the options cache holds the old value), then changes the stored value with a direct $wpdb write
 * that does not touch the cache, as another request would.
 */
final class TrashOptionsFreshTest extends TrashTestCase {

	private const UPDATE = 'steadhand/update-post';

	/** The refusal for a protected page. */
	private const PROTECTED = 'This page is the site\'s front page, posts page or privacy policy page, and Steadhand does not trash it. Nothing was changed.';

	/** The refusal for a sticky post. */
	private const STICKY = 'This post is sticky. Trashing it would remove it from the sticky posts, and restoring it would not put it back. Unstick it in WordPress first. Nothing was changed.';

	/**
	 * Removes the options this file sets.
	 */
	protected function tearDown(): void {
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 0 );
		update_option( 'wp_page_for_privacy_policy', 0 );
		update_option( 'sticky_posts', array() );
		update_option( 'wp_attachment_pages_enabled', 0 );

		parent::tearDown();
	}

	/**
	 * Stores an option value in the options table only, so the object cache keeps the value it had.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value, serialized here as core would store it.
	 */
	private function stored_behind_cache( string $name, mixed $value ): void {
		global $wpdb;

		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => maybe_serialize( $value ),
				'autoload'     => 'yes',
			)
		);
	}

	/**
	 * The option's value as the table holds it now, read without the cache.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private function table_value( string $name ): ?string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table; an uncached read on purpose.

		return null === $value ? null : (string) $value;
	}

	/**
	 * Reads each option once, so the options cache holds the value it has now.
	 *
	 * @param string[] $names Option names.
	 */
	private function prime( array $names ): void {
		foreach ( $names as $name ) {
			get_option( $name );
		}
	}

	/**
	 * An agent that may trash a published page or post.
	 */
	private function agent_that_trashes_live(): void {
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
	}

	/**
	 * A page that is the front page, set behind the cache, is refused by the writer and not trashed. The permission check passes on
	 * the stale value, so the refusal comes from the writer's own check.
	 */
	public function test_a_front_page_set_behind_the_cache_is_refused_by_the_writer_and_not_trashed(): void {
		$page = $this->admin_post( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		$this->agent_that_trashes_live();
		$this->prime( array( 'page_on_front' ) );
		$this->stored_behind_cache( 'page_on_front', (string) $page );
		$before = $this->state( $page );

		$this->assert_refused( $this->trash( $page ), 'steadhand_refused_protected_page', self::PROTECTED );

		$this->assertSame( $before, $this->state( $page ) );
		$this->assertSame( (string) $page, $this->table_value( 'page_on_front' ), 'The option keeps the value it was given.' );
	}

	/**
	 * The posts page set behind the cache is refused the same way.
	 */
	public function test_a_posts_page_set_behind_the_cache_is_refused_by_the_writer_and_not_trashed(): void {
		$page = $this->admin_post( array( 'post_type' => 'page' ) );
		$this->agent_that_trashes_live();
		$this->prime( array( 'page_for_posts' ) );
		$this->stored_behind_cache( 'page_for_posts', (string) $page );
		$before = $this->state( $page );

		$this->assert_refused( $this->trash( $page ), 'steadhand_refused_protected_page', self::PROTECTED );

		$this->assertSame( $before, $this->state( $page ) );
		$this->assertSame( (string) $page, $this->table_value( 'page_for_posts' ), 'The option keeps the value it was given.' );
	}

	/**
	 * The privacy policy page set behind the cache is refused the same way.
	 */
	public function test_a_privacy_policy_page_set_behind_the_cache_is_refused_by_the_writer_and_not_trashed(): void {
		$page = $this->admin_post( array( 'post_type' => 'page' ) );
		$this->agent_that_trashes_live();
		$this->prime( array( 'wp_page_for_privacy_policy' ) );
		$this->stored_behind_cache( 'wp_page_for_privacy_policy', (string) $page );
		$before = $this->state( $page );

		$this->assert_refused( $this->trash( $page ), 'steadhand_refused_protected_page', self::PROTECTED );

		$this->assertSame( $before, $this->state( $page ) );
		$this->assertSame( (string) $page, $this->table_value( 'wp_page_for_privacy_policy' ), 'The option keeps the value it was given.' );
	}

	/**
	 * A post made sticky behind the cache is refused by the writer and not trashed, and stays sticky.
	 */
	public function test_a_post_made_sticky_behind_the_cache_is_refused_by_the_writer_and_not_trashed(): void {
		$post = $this->live_post();
		$this->agent_that_trashes_live();
		$this->prime( array( 'sticky_posts' ) );
		$this->stored_behind_cache( 'sticky_posts', array( $post ) );
		$before = $this->state( $post );

		$this->assert_refused( $this->trash( $post ), 'steadhand_refused_sticky_post', self::STICKY );

		$this->assertSame( $before, $this->state( $post ) );
		$this->assertSame( maybe_serialize( array( $post ) ), $this->table_value( 'sticky_posts' ), 'The option keeps the value it was given.' );
	}

	/**
	 * With attachment pages turned on behind the cache, a draft page with an attachment child is locked, so the writer refuses to
	 * trash it. The option is read by has_live_children(), which the writer calls after its own protected and sticky checks.
	 */
	public function test_attachment_pages_turned_on_behind_the_cache_lock_a_page_with_an_attachment_child(): void {
		update_option( 'wp_attachment_pages_enabled', 0 );
		$page  = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$child = (int) wp_insert_attachment(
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
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->prime( array( 'wp_attachment_pages_enabled' ) );
		$this->stored_behind_cache( 'wp_attachment_pages_enabled', '1' );
		$before = $this->state( $page );

		$this->assert_refused( $this->trash( $page ), 'steadhand_refused_live_children' );

		$this->assertSame( $before, $this->state( $page ) );
		$this->assertGreaterThan( 0, $child );
	}

	/**
	 * The writer's own check sees the option change made between the permission check and the write. The permission callback here
	 * is the test's own, and it changes the sticky option behind the cache before it returns true. Only the writer's check can refuse.
	 */
	public function test_the_writer_refuses_a_sticky_post_made_sticky_between_the_permission_check_and_the_write(): void {
		$post = $this->live_post();
		$this->agent_that_trashes_live();
		$this->prime( array( 'sticky_posts' ) );
		$before = $this->state( $post );

		$result = $this->in_write(
			function () use ( $post ): mixed {
				return PostWriter::trash(
					$post,
					function ( \WP_Post $fresh ) use ( $post ): bool {
						$this->stored_behind_cache( 'sticky_posts', array( $post ) );

						return $fresh->ID === $post;
					}
				);
			}
		);

		$this->assert_refused( $result, 'steadhand_refused_sticky_post', self::STICKY );
		$this->assertSame( $before, $this->state( $post ) );
	}

	/**
	 * The same in-between change for the protected front page: the writer's check reads the new value.
	 */
	public function test_the_writer_refuses_a_front_page_set_between_the_permission_check_and_the_write(): void {
		$page = $this->admin_post( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		$this->agent_that_trashes_live();
		$this->prime( array( 'page_on_front' ) );
		$before = $this->state( $page );

		$result = $this->in_write(
			function () use ( $page ): mixed {
				return PostWriter::trash(
					$page,
					function ( \WP_Post $fresh ) use ( $page ): bool {
						$this->stored_behind_cache( 'page_on_front', (string) $page );

						return $fresh->ID === $page;
					}
				);
			}
		);

		$this->assert_refused( $result, 'steadhand_refused_protected_page', self::PROTECTED );
		$this->assertSame( $before, $this->state( $page ) );
	}

	/**
	 * A post that no option protects is still trashed when the options were changed behind the cache for other posts. The refresh
	 * does not refuse what the rules allow.
	 */
	public function test_a_post_that_no_option_protects_is_still_trashed_after_the_options_change_behind_the_cache(): void {
		$front = $this->admin_post( array( 'post_type' => 'page' ) );
		$other = $this->admin_post( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		$this->agent_that_trashes_live();
		$this->prime( array( 'page_on_front', 'sticky_posts' ) );
		$this->stored_behind_cache( 'page_on_front', (string) $front );
		$this->stored_behind_cache( 'sticky_posts', array( $front ) );

		$this->assertIsArray( $this->trash( $other ) );
		$this->assertSame( 'trash', $this->status_of( $other ) );
		$this->assertSame( (string) $front, $this->table_value( 'page_on_front' ) );
	}

	/**
	 * The refresh covers exactly the five options the trash rules read, so a new one added later is a deliberate change.
	 */
	public function test_the_refresh_covers_exactly_the_five_options_the_trash_rules_read(): void {
		$this->assertSame(
			array( 'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy', 'sticky_posts', 'wp_attachment_pages_enabled' ),
			TrashRules::FRESH_OPTIONS
		);
	}

	/**
	 * An attachment that is a child of the given page, as an attachment page would be.
	 *
	 * @param int $page Parent page ID.
	 */
	private function attachment_child_of( int $page ): void {
		wp_insert_attachment(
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

	/**
	 * A draft page with an attachment child is refused a slug change when attachment pages are turned on behind the cache. The
	 * permission check reads the stale value, so the refusal comes from the writer's live-children check in PostWriter::update().
	 */
	public function test_a_slug_change_is_refused_when_attachment_pages_are_turned_on_behind_the_cache(): void {
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'old-slug',
			)
		);
		$this->attachment_child_of( $page );
		update_option( 'wp_attachment_pages_enabled', 0 );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->prime( array( 'wp_attachment_pages_enabled' ) );
		$this->stored_behind_cache( 'wp_attachment_pages_enabled', '1' );
		$before = $this->state( $page );

		$this->assert_refused(
			$this->execute_ability(
				self::UPDATE,
				array(
					'id'   => $page,
					'slug' => 'new-slug',
				)
			),
			'steadhand_refused_live_children'
		);

		$this->assertSame( $before, $this->state( $page ), 'The slug must not change.' );
		$this->assertSame( 'old-slug', (string) get_post( $page )->post_name );
	}

	/**
	 * A page trashed while attachment pages were off cannot be restored once they are turned on behind the cache. The restore's
	 * live-children check in PostWriter::untrash() must read the new value, so the writer refuses and the page stays in the trash.
	 */
	public function test_a_restore_is_refused_when_attachment_pages_are_turned_on_behind_the_cache(): void {
		update_option( 'wp_attachment_pages_enabled', 0 );
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$this->attachment_child_of( $page );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $page ), 'The page must be trashed while attachment pages are off.' );
		$this->assertSame( 'trash', $this->status_of( $page ) );

		$this->prime( array( 'wp_attachment_pages_enabled' ) );
		$this->stored_behind_cache( 'wp_attachment_pages_enabled', '1' );

		$this->assert_refused( $this->restore( $page ), 'steadhand_refused_live_children' );
		$this->assertSame( 'trash', $this->status_of( $page ), 'The page must stay in the trash.' );
	}

	/**
	 * Runs a call and returns how many queries load the autoloaded options, counted through the query filter. That is the query
	 * wp_load_alloptions() runs when the option cache is empty: it selects from the options table where autoload is in a list.
	 *
	 * @param callable $work The call.
	 * @return int
	 */
	private function autoload_reads( callable $work ): int {
		$count       = 0;
		$count_reads = static function ( string $query ) use ( &$count ): string {
			if ( 1 === preg_match( '/FROM\s+\S*options\b.*\bautoload\s+IN\s*\(/is', $query ) ) {
				++$count;
			}

			return $query;
		};

		add_filter( 'query', $count_reads );
		try {
			$work();
		} finally {
			remove_filter( 'query', $count_reads );
		}

		return $count;
	}

	/**
	 * A title-only edit of a draft post, which is not hierarchical, checks no trash rule or live-children rule, so it reloads no
	 * autoloaded option. The alloptions cache is warm before the call, so a reload would be the only query of that kind.
	 */
	public function test_a_title_only_update_of_a_draft_post_reloads_no_autoloaded_options(): void {
		$post = $this->admin_post( array( 'post_status' => 'draft' ) );
		$this->act_as_agent( array( Capabilities::WRITE_DRAFTS => true ) );
		get_option( 'blogname' );

		$reads = $this->autoload_reads(
			function () use ( $post ): void {
				$this->assertIsArray(
					$this->execute_ability(
						self::UPDATE,
						array(
							'id'    => $post,
							'title' => 'Title only',
						)
					)
				);
			}
		);

		$this->assertSame( 0, $reads, 'A title-only update of a post must not reload the autoloaded options.' );
	}

	/**
	 * The control for the test above: a draft page with an attachment child, edited by a caller without steadhand_publish, passes the
	 * live-children rule's check, so it reloads the autoloaded options at least once.
	 */
	public function test_a_title_edit_of_a_draft_page_with_an_attachment_child_reloads_the_autoloaded_options(): void {
		update_option( 'wp_attachment_pages_enabled', 0 );
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$this->attachment_child_of( $page );
		$this->act_as_agent( array( Capabilities::WRITE_DRAFTS => true ) );
		get_option( 'blogname' );

		$result = null;
		$reads  = $this->autoload_reads(
			function () use ( $page, &$result ): void {
				$result = $this->execute_ability(
					self::UPDATE,
					array(
						'id'    => $page,
						'title' => 'Title only',
					)
				);
			}
		);

		$this->assertIsArray( $result, 'The title edit must go through.' );
		$this->assertSame( 1, $reads, 'The writer reloads the autoloaded options once, for its live-children check.' );
	}

	/**
	 * A draft page with an attachment child, trashed by a caller without steadhand_publish, reloads the autoloaded options exactly
	 * twice: once before its protected-page and sticky checks, and once right before the write. Its live-children walk reuses the
	 * first reload.
	 */
	public function test_trashing_a_draft_page_with_an_attachment_child_reloads_the_autoloaded_options_exactly_twice(): void {
		update_option( 'wp_attachment_pages_enabled', 0 );
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$this->attachment_child_of( $page );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		get_option( 'blogname' );

		$result = null;
		$reads  = $this->autoload_reads(
			function () use ( $page, &$result ): void {
				$result = $this->trash( $page );
			}
		);

		$this->assertIsArray( $result, 'The page must be trashed while attachment pages are off.' );
		$this->assertSame( 'trash', $this->status_of( $page ) );
		$this->assertSame( 2, $reads, 'A trash reloads the autoloaded options exactly twice.' );
	}

	/**
	 * A draft page with an attachment child, restored by a caller without steadhand_publish, reloads the autoloaded options exactly
	 * once, in the writer's live-children check.
	 */
	public function test_restoring_a_draft_page_with_an_attachment_child_reloads_the_autoloaded_options_exactly_once(): void {
		update_option( 'wp_attachment_pages_enabled', 0 );
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$this->attachment_child_of( $page );
		$this->act_as_agent(
			array(
				Capabilities::TRASH        => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$this->assertIsArray( $this->trash( $page ) );
		get_option( 'blogname' );

		$result = null;
		$reads  = $this->autoload_reads(
			function () use ( $page, &$result ): void {
				$result = $this->restore( $page );
			}
		);

		$this->assertIsArray( $result, 'The page must be restored while attachment pages are off.' );
		$this->assertSame( 'draft', $this->status_of( $page ) );
		$this->assertSame( 1, $reads, 'A restore reloads the autoloaded options exactly once.' );
	}
}
