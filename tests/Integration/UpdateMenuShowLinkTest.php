<?php
/**
 * Tests for the link check of steadhand/update-menu's show: a post link is shown only when its post passes the rule add applies (made
 * fresh, published, readable by the agent, of an allowed type). Negative tests come first. Each refusal has one code, and the item
 * stays hidden.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\MenuWriter;
use Steadhand\Plugin;

/**
 * Each test runs the ability through the pipeline, as a dedicated agent with steadhand_menus and steadhand_publish. The items are hidden
 * by the ability's own hide, so the hide is recorded as a Steadhand hide and show gets as far as the link check.
 */
final class UpdateMenuShowLinkTest extends MenuWriteTestCase {

	/**
	 * A post type registered with map_meta_cap on. It is not in the default allowed list (post and page), so PostTypes::is_allowed() rejects
	 * it. Inside a call MetaCaps also denies read_post for it, so two layers refuse it; this test does not isolate the allowed-type rule.
	 */
	private const TYPE_NOT_ALLOWED = 'sh_show_link_nope';

	/**
	 * How many times wp_delete_post() ran.
	 *
	 * @var int
	 */
	private int $deletes = 0;

	/**
	 * How many times the menu was announced (wp_update_nav_menu fired).
	 *
	 * @var int
	 */
	private int $announced = 0;

	/**
	 * Counts permanent deletes and announcements, which the tests read.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->on(
			'before_delete_post',
			function (): void {
				++$this->deletes;
			},
			10,
			2
		);
		$this->on(
			'wp_update_nav_menu',
			function (): void {
				++$this->announced;
			},
			10,
			2
		);
	}

	/**
	 * Unregisters the test post type and checks that no permanent delete happened in the test.
	 */
	protected function tearDown(): void {
		if ( post_type_exists( self::TYPE_NOT_ALLOWED ) ) {
			unregister_post_type( self::TYPE_NOT_ALLOWED );
		}
		$this->assertSame( 0, $this->deletes, 'update-menu must never call wp_delete_post().' );
		parent::tearDown();
	}

	/**
	 * Makes the current user a menu agent.
	 */
	private function menu_agent(): int {
		return $this->act_as_agent(
			array(
				Capabilities::MENUS   => true,
				Capabilities::PUBLISH => true,
			)
		);
	}

	/**
	 * A call of the ability for a hide or a show.
	 *
	 * @param int    $menu The menu.
	 * @param string $op   The operation.
	 * @param int    $item The item.
	 * @return mixed
	 */
	private function call( int $menu, string $op, int $item ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'kind' => 'classic',
				'menu' => $menu,
				'op'   => $op,
				'item' => $item,
			)
		);
	}

	/**
	 * A published post link to a post, in a classic menu. The link is created as the current user (the administrator), then the current
	 * user becomes the menu agent and hides it, so the hide is a Steadhand hide. Returns the item's ID.
	 *
	 * @param int $menu The menu.
	 * @param int $post The linked post.
	 */
	private function hidden_post_link( int $menu, int $post ): int {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => get_post_type( $post ),
				'menu-item-object-id' => $post,
				'menu-item-status'    => 'publish',
			)
		);
		$this->assertIsInt( $item, 'The post link fixture must be created.' );
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ), 'The hide that precedes the show must succeed.' );

		return $item;
	}

	/**
	 * Denies read_post on one post, for every user, while $on is true. The filter is removed in tearDown().
	 *
	 * @param int  $post The post.
	 * @param bool $on   Whether the denial is on at the moment.
	 */
	private function deny_read_of( int $post, bool &$on ): void {
		$this->on(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $post, &$on ): array {
				if ( $on && 'read_post' === $cap && (int) ( $args[0] ?? 0 ) === $post ) {
					return array( 'do_not_allow' );
				}

				return $caps;
			},
			10,
			4
		);
	}

	/**
	 * Runs $work with $GLOBALS['post'] set to a page, and restores the global afterwards, whatever $work does.
	 *
	 * @param int      $page The page to set as the global post.
	 * @param callable $work The work.
	 */
	private function with_global_post( int $page, callable $work ): void {
		$had             = array_key_exists( 'post', $GLOBALS );
		$before          = $had ? $GLOBALS['post'] : null;
		$GLOBALS['post'] = get_post( $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A test sets the global post, which get_post( 0 ) would return.
		try {
			$work();
		} finally {
			if ( $had ) {
				$GLOBALS['post'] = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the global the test changed.
			} else {
				unset( $GLOBALS['post'] );
			}
		}
	}

	/**
	 * A hidden post link whose stored object ID is 0, with another published, readable page as the global $post. get_post( 0 ) would
	 * return that page, so the show must refuse before any read. The item stays draft and nothing is written.
	 */
	public function test_show_refuses_a_post_link_with_object_id_zero_while_a_global_post_is_set(): void {
		$menu  = $this->classic_menu( 'Show zero ' . wp_generate_password( 6, false ) );
		$post  = $this->admin_post( array( 'post_title' => 'Global page' ) );
		$other = $this->admin_post( array( 'post_title' => 'Linked page' ) );
		$item  = $this->hidden_post_link( $menu, $other );
		update_post_meta( $item, '_menu_item_object_id', '0' );
		$this->menu_agent();
		$announced = $this->announced;
		$modified  = get_post( $item )->post_modified_gmt;

		$this->with_global_post(
			$post,
			function () use ( $menu, $item, $announced, $modified ): void {
				$this->assert_refused( $this->call( $menu, 'show', $item ), 'steadhand_refused_link_target' );
				$this->assertSame( $announced, $this->announced, 'A refused show must not announce the menu.' );
				$this->assertSame( $modified, get_post( $item )->post_modified_gmt, 'A refused show must not save the item.' );
			}
		);

		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
	}

	/**
	 * An update to an empty title on a published post link whose stored object ID is 0, with another published, readable page as the
	 * global $post. An empty title is allowed only where the link passes the post rule, so the update is refused and the stored title
	 * stays as it was.
	 */
	public function test_update_to_an_empty_title_refuses_a_post_link_with_object_id_zero_while_a_global_post_is_set(): void {
		$menu  = $this->classic_menu( 'Update zero ' . wp_generate_password( 6, false ) );
		$post  = $this->admin_post( array( 'post_title' => 'Global page' ) );
		$other = $this->admin_post( array( 'post_title' => 'Linked page' ) );
		$item  = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'post',
				'menu-item-object-id' => $other,
				'menu-item-title'     => 'Stored title',
				'menu-item-status'    => 'publish',
			)
		);
		update_post_meta( $item, '_menu_item_object_id', '0' );
		$this->menu_agent();
		$stored = $this->raw_row( $item )->post_title;

		$this->with_global_post(
			$post,
			function () use ( $menu, $item ): void {
				$this->assert_refused(
					$this->execute_ability(
						self::UPDATE,
						array(
							'kind'  => 'classic',
							'menu'  => $menu,
							'op'    => 'update',
							'item'  => $item,
							'title' => '',
						)
					),
					'steadhand_refused_link_target'
				);
			}
		);

		$this->assertSame( $stored, $this->raw_row( $item )->post_title, 'The stored title must not change.' );
		$this->assertSame( 'publish', $this->raw_row( $item )->post_status );
	}

	/**
	 * A post link to a published post of a type that is not allowed, hidden by the agent. PostTypes::is_allowed() rejects the type, and
	 * MetaCaps also denies read_post for it inside the call, so two layers refuse it. The test checks the outcome, not which layer: the
	 * show is refused with the one link refusal, and the item stays hidden with nothing changed.
	 */
	public function test_show_refuses_a_post_of_a_type_that_is_not_allowed_and_changes_nothing(): void {
		register_post_type(
			self::TYPE_NOT_ALLOWED,
			array(
				'public'       => true,
				'map_meta_cap' => true,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		$post      = (int) self::factory()->post->create(
			array(
				'post_type'   => self::TYPE_NOT_ALLOWED,
				'post_status' => 'publish',
				'post_author' => $this->admin_id(),
				'post_title'  => 'Not an allowed type',
			)
		);
		$menu      = $this->classic_menu( 'Show type ' . wp_generate_password( 6, false ) );
		$item      = $this->hidden_post_link( $menu, $post );
		$announced = $this->announced;
		$modified  = get_post( $item )->post_modified_gmt;

		$this->assert_refused( $this->call( $menu, 'show', $item ), 'steadhand_refused_link_target' );

		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
		$this->assertSame( $announced, $this->announced, 'A refused show must not announce the menu.' );
		$this->assertSame( $modified, get_post( $item )->post_modified_gmt, 'A refused show must not save the item.' );
		$this->assertSame( 'publish', $this->raw_row( $post )->post_status, 'The linked post must be untouched.' );
	}

	/**
	 * A post link to a published, allowed post that the agent may not read (read_post is denied by a filter from before the show). Add
	 * would refuse the same post. The show is refused with the one link refusal, and the item stays hidden.
	 */
	public function test_show_refuses_a_published_post_the_agent_may_not_read_and_changes_nothing(): void {
		$menu = $this->classic_menu( 'Show read ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Not readable by the agent' ) );
		$item = $this->hidden_post_link( $menu, $post );
		$on   = true;
		$this->deny_read_of( $post, $on );
		$announced = $this->announced;
		$modified  = get_post( $item )->post_modified_gmt;

		$this->assert_refused( $this->call( $menu, 'show', $item ), 'steadhand_refused_link_target' );

		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
		$this->assertSame( $announced, $this->announced, 'A refused show must not announce the menu.' );
		$this->assertSame( $modified, get_post( $item )->post_modified_gmt, 'A refused show must not save the item.' );
	}

	/**
	 * The writer's own link check, on its fresh read. The link passes the ability's check in show(), and read_post is denied for the
	 * linked post during the writer's read of the item (MenuWriter::current()), so the closure that the writer runs before the write
	 * refuses. The writer's refusal is the generic steadhand_forbidden, as for any object the writer's check rejects, and the item stays
	 * hidden.
	 *
	 * Depends on the link check in the closure passed to MenuWriter::set_status() in UpdateMenu::show(): the line
	 * "&& $this->link_is_published( $item_id )". Without that line the show is written and the test fails.
	 */
	public function test_show_is_refused_when_the_linked_post_becomes_unreadable_during_the_writers_read(): void {
		$menu = $this->classic_menu( 'Show writer ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Readable at the first check' ) );
		$item = $this->hidden_post_link( $menu, $post );

		$on   = false;
		$done = false;
		$this->deny_read_of( $post, $on );
		$this->on(
			'clean_post_cache',
			function ( int $post_id ) use ( $item, &$on, &$done ): void {
				if ( ! $done && $item === $post_id && $this->called_from_writer_current() ) {
					$done = true;
					$on   = true;
				}
			},
			10,
			1
		);

		$this->assert_generic( $this->call( $menu, 'show', $item ) );

		$this->assertTrue( $done, 'The denial must have been switched on during the writer\'s read.' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The item must stay hidden.' );
	}

	/**
	 * Positive control: a published post the agent can read, of an allowed type, is shown, and the change is written.
	 */
	public function test_show_publishes_a_published_readable_post_link(): void {
		$menu = $this->classic_menu( 'Show ok ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Readable page' ) );
		$item = $this->hidden_post_link( $menu, $post );

		$output = $this->call( $menu, 'show', $item );

		$this->assertIsArray( $output );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( 'publish', $this->raw_row( $item )->post_status );
	}

	/**
	 * Taxonomy link, unchanged: a hidden category link whose term exists is shown. The link check for a taxonomy item is the term check,
	 * which the new post rule does not touch.
	 */
	public function test_show_publishes_a_taxonomy_link_whose_term_exists(): void {
		$menu = $this->classic_menu( 'Show term ' . wp_generate_password( 6, false ) );
		$term = wp_insert_term( 'Show category ' . wp_generate_password( 6, false ), 'category' );
		$this->assertIsArray( $term, 'The term fixture must be created.' );
		$item = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'taxonomy',
				'menu-item-object'    => 'category',
				'menu-item-object-id' => (int) $term['term_id'],
				'menu-item-status'    => 'publish',
			)
		);
		$this->menu_agent();
		$this->assertIsArray( $this->call( $menu, 'hide', $item ) );

		$output = $this->call( $menu, 'show', $item );

		$this->assertIsArray( $output );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( 'publish', $this->raw_row( $item )->post_status );
	}

	/**
	 * The text of the warning a hide gives when the agent could not show the item again (the same text as the show refusal's reason).
	 */
	private const CANNOT_SHOW_AGAIN = 'This agent cannot show this item again with op show: the page, post or term it links to is not published, or is not one this agent can read. An administrator can publish the item in Appearance > Menus.';

	/**
	 * Whether the test denies read_post on the unreadable case's post. The filter reads this property, so it is on for the whole test.
	 *
	 * @var bool
	 */
	private bool $deny_unreadable = false;

	/**
	 * A published item in a new classic menu whose link fails show's link rule, for one of four causes: a draft post ('draft'), a post of
	 * a type that is not allowed ('type'), a published post the agent cannot read ('unreadable'), or a term that no longer exists
	 * ('term', see below). The item is made while no agent is the current user. Returns the menu and the item.
	 *
	 * @param string $kind The cause.
	 * @return array{menu: int, item: int}
	 */
	private function bad_link_item( string $kind ): array {
		$menu = $this->classic_menu( 'Bad ' . $kind . ' ' . wp_generate_password( 6, false ) );

		if ( 'term' === $kind ) {
			$term = self::factory()->term->create(
				array(
					'taxonomy' => 'category',
					'name'     => 'Doomed ' . wp_generate_password( 6, false ),
				)
			);
			$item = (int) wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'taxonomy',
					'menu-item-object'    => 'category',
					'menu-item-object-id' => $term,
					'menu-item-status'    => 'publish',
				)
			);
			// Core's delete_term handler (_wp_delete_tax_menu_item) deletes the menu items of a deleted term, so a term deleted with
			// wp_delete_term() leaves no item to hide. The handler is taken off for this one delete, as a term removed by other code
			// would be, so the item stays and links to a term that no longer exists. It is put back at once.
			remove_action( 'delete_term', '_wp_delete_tax_menu_item', 10 );
			try {
				wp_delete_term( $term, 'category' );
			} finally {
				add_action( 'delete_term', '_wp_delete_tax_menu_item', 10, 3 );
			}

			return array(
				'menu' => $menu,
				'item' => $item,
			);
		}

		if ( 'type' === $kind ) {
			register_post_type(
				self::TYPE_NOT_ALLOWED,
				array(
					'public'       => true,
					'map_meta_cap' => true,
					'supports'     => array( 'title', 'editor' ),
				)
			);
		}

		$post = 'type' === $kind
			? (int) self::factory()->post->create(
				array(
					'post_type'   => self::TYPE_NOT_ALLOWED,
					'post_status' => 'publish',
					'post_author' => $this->admin_id(),
					'post_title'  => 'Not an allowed type',
				)
			)
			: $this->admin_post( array( 'post_title' => 'Linked ' . $kind ) );

		if ( 'draft' === $kind ) {
			$item = (int) wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'post_type',
					'menu-item-object'    => 'post',
					'menu-item-object-id' => $post,
					'menu-item-status'    => 'publish',
				)
			);
			wp_update_post(
				array(
					'ID'          => $post,
					'post_status' => 'draft',
				)
			);

			return array(
				'menu' => $menu,
				'item' => $item,
			);
		}

		if ( 'unreadable' === $kind ) {
			$this->deny_unreadable = true;
			$this->deny_read_of( $post, $this->deny_unreadable );
		}

		$item = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => get_post_type( $post ),
				'menu-item-object-id' => $post,
				'menu-item-status'    => 'publish',
			)
		);

		return array(
			'menu' => $menu,
			'item' => $item,
		);
	}

	/**
	 * The warnings of an output that are the cannot-show-again text, counted.
	 *
	 * @param array<string, mixed> $output The output.
	 */
	private function cannot_show_count( array $output ): int {
		return count( array_filter( (array) $output['warnings'], static fn( string $warning ): bool => self::CANNOT_SHOW_AGAIN === $warning ) );
	}

	/**
	 * Hides a published item whose link cannot be shown again, and checks the call: it changed the item, the warning is there exactly
	 * once, and a show is refused with the one link refusal, leaving the item hidden.
	 *
	 * @param int $menu The menu.
	 * @param int $item The item.
	 * @return array<string, mixed> The hide's output.
	 */
	private function assert_hide_warns_and_show_is_refused( int $menu, int $item ): array {
		$output = $this->call( $menu, 'hide', $item );

		$this->assertIsArray( $output, 'The hide must succeed.' );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( 1, $this->cannot_show_count( $output ), 'The cannot-show-again warning must be present exactly once.' );
		$this->assert_refused( $this->call( $menu, 'show', $item ), 'steadhand_refused_link_target' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The refused show must leave the item hidden.' );

		return $output;
	}

	/**
	 * A hide of a published item that links to a draft post succeeds and warns, and the later show is refused.
	 */
	public function test_a_hide_of_a_link_to_a_draft_post_warns_and_the_show_is_refused(): void {
		$fixture = $this->bad_link_item( 'draft' );
		$this->menu_agent();

		$this->assert_hide_warns_and_show_is_refused( $fixture['menu'], $fixture['item'] );
	}

	/**
	 * A hide of a published item that links to a post of a type that is not allowed succeeds and warns, and the later show is refused.
	 */
	public function test_a_hide_of_a_link_to_a_post_of_a_type_not_allowed_warns_and_the_show_is_refused(): void {
		$fixture = $this->bad_link_item( 'type' );
		$this->menu_agent();

		$this->assert_hide_warns_and_show_is_refused( $fixture['menu'], $fixture['item'] );
	}

	/**
	 * A hide of a published item that links to a published post the agent cannot read succeeds and warns, and the later show is refused.
	 */
	public function test_a_hide_of_a_link_to_a_post_the_agent_cannot_read_warns_and_the_show_is_refused(): void {
		$fixture = $this->bad_link_item( 'unreadable' );
		$this->menu_agent();

		$this->assert_hide_warns_and_show_is_refused( $fixture['menu'], $fixture['item'] );
	}

	/**
	 * A hide of a published item that links to a term that has been deleted succeeds and warns, and the later show is refused.
	 */
	public function test_a_hide_of_a_link_to_a_deleted_term_warns_and_the_show_is_refused(): void {
		$fixture = $this->bad_link_item( 'term' );
		$this->menu_agent();

		$this->assert_hide_warns_and_show_is_refused( $fixture['menu'], $fixture['item'] );
	}

	/**
	 * The four causes give the same warning text and the same show refusal text, so the agent cannot tell them apart.
	 */
	public function test_the_cannot_show_warning_and_the_show_refusal_read_the_same_for_every_cause(): void {
		$kinds = array();
		foreach ( array( 'draft', 'type', 'unreadable', 'term' ) as $kind ) {
			$kinds[ $kind ] = $this->bad_link_item( $kind );
		}
		$this->menu_agent();

		// Only the cannot-show warning and the show refusal are compared. For a deleted term get-menu does not list the item, so the
		// hide also carries get-menu's own two warnings about an unlisted item. Those are not this change and are not compared here.
		$warnings = array();
		$refusals = array();
		foreach ( $kinds as $fixture ) {
			$output = $this->call( $fixture['menu'], 'hide', $fixture['item'] );
			$this->assertIsArray( $output );
			$warnings[] = array_values( array_filter( $output['warnings'], static fn( string $warning ): bool => self::CANNOT_SHOW_AGAIN === $warning ) );

			$refused = $this->call( $fixture['menu'], 'show', $fixture['item'] );
			$this->assert_refused( $refused, 'steadhand_refused_link_target' );
			$refusals[] = $refused->get_error_message();
		}

		$this->assertSame( array( self::CANNOT_SHOW_AGAIN ), $warnings[0] );
		foreach ( $warnings as $list ) {
			$this->assertSame( $warnings[0], $list, 'The cannot-show warning of the four causes must be identical.' );
		}
		foreach ( $refusals as $message ) {
			$this->assertSame( $refusals[0], $message, 'The show refusals of the four causes must be identical.' );
		}
	}

	/**
	 * A hide of a published item with a link that passes show's rule (a readable published post, a custom link, an existing term) gives
	 * no cannot-show warning, and a later show succeeds.
	 */
	public function test_a_hide_of_a_link_that_passes_gives_no_such_warning_and_the_show_succeeds(): void {
		$menu  = $this->classic_menu( 'Passing ' . wp_generate_password( 6, false ) );
		$post  = $this->admin_post( array( 'post_title' => 'Readable page' ) );
		$term  = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Kept ' . wp_generate_password( 6, false ),
			)
		);
		$items = array(
			(int) wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'post_type',
					'menu-item-object'    => 'post',
					'menu-item-object-id' => $post,
					'menu-item-status'    => 'publish',
				)
			),
			$this->custom_item( $menu, 'Custom', 'https://example.com/custom' ),
			(int) wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'taxonomy',
					'menu-item-object'    => 'category',
					'menu-item-object-id' => $term,
					'menu-item-status'    => 'publish',
				)
			),
		);
		$this->menu_agent();

		foreach ( $items as $item ) {
			$output = $this->call( $menu, 'hide', $item );
			$this->assertIsArray( $output );
			$this->assertTrue( $output['changed'] );
			$this->assertSame( 0, $this->cannot_show_count( $output ), 'A link that passes must give no cannot-show warning.' );

			$shown = $this->call( $menu, 'show', $item );
			$this->assertIsArray( $shown, 'A link that passes must show again.' );
			$this->assertTrue( $shown['changed'] );
		}
	}

	/**
	 * A hide of an item that is already hidden changes nothing, so it gives no cannot-show warning even when its link cannot be shown.
	 */
	public function test_a_hide_of_an_already_hidden_item_with_a_bad_link_gives_no_such_warning(): void {
		$fixture = $this->bad_link_item( 'draft' );
		$this->menu_agent();
		$this->assertIsArray( $this->call( $fixture['menu'], 'hide', $fixture['item'] ) );

		$output = $this->call( $fixture['menu'], 'hide', $fixture['item'] );

		$this->assertIsArray( $output );
		$this->assertFalse( $output['changed'] );
		$this->assertSame( 0, $this->cannot_show_count( $output ) );
		$this->assertSame( array(), $output['warnings'] );
	}

	/**
	 * A throw from other code during the check after a hide's write, on the linked post only, counts as "cannot show": the hide still
	 * succeeds with changed true, the cannot-show warning is given, the item is stored as a draft, and the exception's message appears
	 * nowhere in the output. The listener is armed only when the item becomes a draft, so the fixtures and the write do not see it.
	 */
	public function test_a_throw_during_the_post_write_check_warns_and_the_hide_still_succeeds(): void {
		$menu  = $this->classic_menu( 'Throw ' . wp_generate_password( 6, false ) );
		$post  = $this->admin_post( array( 'post_title' => 'Throwing page' ) );
		$item  = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'post',
				'menu-item-object-id' => $post,
				'menu-item-status'    => 'publish',
			)
		);
		$armed = false;
		$this->on(
			'transition_post_status',
			static function ( string $to_status, string $from_status, \WP_Post $changed ) use ( &$armed, $item ): void {
				unset( $from_status );
				if ( $item === (int) $changed->ID && 'draft' === $to_status ) {
					$armed = true;
				}
			},
			10,
			3
		);
		// The throw is on the linked post's checked read (its light confirmation, steadhand:post_check). The link check no longer refreshes
		// the post with clean_post_cache() (it drops the cached copy with forget(), which fires nothing), so clean_post_cache() is not the
		// hook it can reach. The check still reads the linked post's row, so this throw is still inside the check.
		$this->on(
			'query',
			static function ( $query ) use ( &$armed, $post ) {
				if ( $armed && is_string( $query ) && str_contains( $query, 'steadhand:post_check' ) && preg_match( '/WHERE ID = ' . $post . '$/', $query ) ) {
					throw new \RuntimeException( 'SECRET-THROW-MESSAGE' );
				}

				return $query;
			},
			10,
			1
		);
		$this->menu_agent();

		$output = $this->call( $menu, 'hide', $item );

		$this->assertIsArray( $output, 'A throw in the check must not turn the hide into an error.' );
		$this->assertTrue( $output['changed'] );
		$this->assertSame( 1, $this->cannot_show_count( $output ), 'A throw counts as cannot show, so the warning is given.' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The hide wrote the draft status.' );
		$this->assertStringNotContainsString( 'SECRET-THROW-MESSAGE', (string) wp_json_encode( $output ), 'The exception message must not reach the output.' );
	}

	/**
	 * One ability object, held across calls through its registered callbacks, does not carry one call's warning flag into the next. A
	 * hide of a bad link warns; a show of a hidden custom link after it does not, which is the call that guards the reset in execute();
	 * a hide that changes nothing after that has no warnings at all.
	 */
	public function test_one_ability_object_across_calls_does_not_carry_a_warning_flag(): void {
		$menu  = $this->classic_menu( 'Reuse ' . wp_generate_password( 6, false ) );
		$bad   = $this->bad_link_item( 'draft' );
		$shown = $this->custom_item( $menu, 'Reuse shown', 'https://example.com/reuse-shown' );
		$kept  = $this->custom_item( $menu, 'Reuse kept', 'https://example.com/reuse-kept' );
		$this->menu_agent();
		// Both items are hidden by the agent before the object is held, so a show of one and a no-change hide of the other are
		// possible later on the same object. Neither path assigns the warning flag. The show is the call that proves the reset.
		$this->assertIsArray( $this->call( $menu, 'hide', $shown ) );
		$this->assertIsArray( $this->call( $menu, 'hide', $kept ) );

		$registry = ( new Plugin() )->registry();
		$ability  = null;
		foreach ( $registry->abilities() as $candidate ) {
			if ( self::UPDATE === $candidate->name() ) {
				$ability = $candidate;
			}
		}
		$this->assertNotNull( $ability, 'The update-menu ability must be registered.' );
		$callbacks = $registry->args_for( $ability );

		$run  = static function ( array $args ) use ( $callbacks ): mixed {
			$allowed = $callbacks['permission_callback']( $args );

			return true === $allowed ? $callbacks['execute_callback']( $args ) : $allowed;
		};
		$args = static fn( int $menu_id, string $op, int $item ): array => array(
			'kind' => 'classic',
			'menu' => $menu_id,
			'op'   => $op,
			'item' => $item,
		);

		$first = $run( $args( $bad['menu'], 'hide', $bad['item'] ) );
		$this->assertIsArray( $first );
		$this->assertSame( 1, $this->cannot_show_count( $first ), 'The first call warns.' );

		// A show does not assign the flag, so a leaked flag would reach its warnings.
		$second = $run( $args( $menu, 'show', $shown ) );
		$this->assertIsArray( $second );
		$this->assertTrue( $second['changed'] );
		$this->assertSame( 0, $this->cannot_show_count( $second ), 'The warning of the first call must not reach a show.' );
		$this->assertNotContains( 'Steadhand could not keep a record of the state before this change, so there is no record of it.', $second['warnings'] );

		// A hide of an item that is already hidden changes nothing, and a call that changes nothing has no warnings.
		$third = $run( $args( $menu, 'hide', $kept ) );
		$this->assertIsArray( $third );
		$this->assertFalse( $third['changed'] );
		$this->assertSame( array(), $third['warnings'], 'The warning of the first call must not reach a no-change hide.' );
	}

	/**
	 * Whether the code running is inside MenuWriter::current(), per the call stack.
	 */
	private function called_from_writer_current(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- A test helper that reads the call stack.
			if ( isset( $frame['class'], $frame['function'] ) && MenuWriter::class === $frame['class'] && 'current' === $frame['function'] ) {
				return true;
			}
		}

		return false;
	}
}
