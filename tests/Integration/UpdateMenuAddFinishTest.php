<?php
/**
 * The add's check is repeated right before the new item is published. If the linked post stops being readable, or the agent loses a
 * capability it needs, between the item's insert and its publish, the item stays the hidden draft and the caller gets the partial
 * failure that names it.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;
use Steadhand\Pipeline\MenuRules;

/**
 * Each test changes the world on the item's insert (the wp_add_nav_menu_item action), which runs after the writer's first check and
 * before its publish. The capability and read filters are switched off in tearDown() through on(), and a lost capability is granted
 * back in a finally block.
 */
final class UpdateMenuAddFinishTest extends MenuWriteTestCase {

	/**
	 * The text of the partial failure for an add whose check fails before the publish. It must match MenuWriter::finish_add().
	 */
	private const LEFT_HIDDEN = 'Menu item %d was created, but it was left hidden because the post it links to is no longer published or is no longer one this agent can read, or this agent may no longer change this menu.';

	/**
	 * Whether the map_meta_cap filter denies read_post for the linked post.
	 *
	 * @var bool
	 */
	private bool $deny_read = false;

	/**
	 * How many times read_post was checked for the linked post.
	 *
	 * @var int
	 */
	private int $read_checks = 0;

	/**
	 * The linked post, the one the read filter watches.
	 *
	 * @var int
	 */
	private int $watched = 0;

	/**
	 * Adds the read filter that every test uses: it counts the read_post checks for the watched post, and denies them when the test
	 * switches $deny_read on.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->on(
			'map_meta_cap',
			function ( array $caps, string $cap, int $user_id, array $args ): array {
				unset( $user_id );

				if ( 'read_post' !== $cap || (int) ( $args[0] ?? 0 ) !== $this->watched ) {
					return $caps;
				}

				++$this->read_checks;

				return $this->deny_read ? array( 'do_not_allow' ) : $caps;
			},
			10,
			4
		);
	}

	/**
	 * Restores the object cache invalidation, in case a test left it suspended.
	 */
	protected function tearDown(): void {
		wp_suspend_cache_invalidation( false );
		parent::tearDown();
	}

	/**
	 * The menu agent: it may change menus and publish in them.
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
	 * A call of the ability that adds a published post as a post link.
	 *
	 * @param int $menu The menu.
	 * @param int $post The post.
	 */
	private function add_post( int $menu, int $post ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'kind'    => 'classic',
				'menu'    => $menu,
				'op'      => 'add',
				'type'    => 'post',
				'post_id' => $post,
			)
		);
	}

	/**
	 * A call of the ability that adds a custom link.
	 *
	 * @param int $menu The menu.
	 */
	private function add_custom( int $menu ): mixed {
		return $this->execute_ability(
			self::UPDATE,
			array(
				'kind'  => 'classic',
				'menu'  => $menu,
				'op'    => 'add',
				'type'  => 'custom',
				'url'   => 'https://example.com/new',
				'title' => 'New link',
			)
		);
	}

	/**
	 * Asserts the partial failure for the item: the code, the item named in the data, and the item left as a draft. With $keys, the
	 * hidden keys must also be stored, so that show can recognise the item. Returns the item's ID.
	 *
	 * @param mixed $result The result of the call.
	 * @param bool  $keys   Whether the hidden keys must be stored.
	 */
	private function assert_hidden_partial( mixed $result, bool $keys = true ): int {
		$this->assertWPError( $result, 'The add must not report success.' );
		$this->assertSame( 'steadhand_update_partial', $result->get_error_code() );

		$item = (int) ( $result->get_error_data()['item'] ?? 0 );
		$this->assertGreaterThan( 0, $item, 'The error must name the item that was created.' );
		$this->assertSame( 'draft', $this->raw_row( $item )->post_status, 'The new item must stay the hidden draft.' );
		if ( $keys ) {
			$this->assertNotSame( '', (string) get_post_meta( $item, MenuRules::HIDDEN_META, true ), 'The hidden keys must be stored.' );
		}

		return $item;
	}

	/**
	 * Asserts the partial failure of assert_hidden_partial() with the one text that covers every cause of a failed publish check. The
	 * caller may add its own sentence after it, so only the sentence is compared.
	 *
	 * @param mixed $result The result of the call.
	 */
	private function assert_left_hidden( mixed $result ): void {
		$item = $this->assert_hidden_partial( $result );

		$this->assertStringContainsString( sprintf( self::LEFT_HIDDEN, $item ), $result->get_error_message() );
	}

	/**
	 * Negative: the linked post is unreadable for the agent after the insert. The publish-time check must refuse it: the item stays a
	 * hidden draft, and the caller gets the partial failure. Without the repeated check the item is published.
	 */
	public function test_add_leaves_the_item_hidden_when_the_post_is_unreadable_after_the_insert(): void {
		$menu = $this->classic_menu( 'Finish unreadable ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Finish unreadable page' ) );
		$this->menu_agent();
		$this->watched = $post;

		$reads_at_insert = null;
		$this->on(
			'wp_add_nav_menu_item',
			function () use ( &$reads_at_insert ): void {
				$reads_at_insert = $this->read_checks;
				$this->deny_read = true;
			},
			10,
			2
		);

		$result = $this->add_post( $menu, $post );

		$this->assert_left_hidden( $result );
		$this->assertIsInt( $reads_at_insert, 'The insert hook must have run.' );
		$this->assertGreaterThan( $reads_at_insert, $this->read_checks, 'The check must run again after the insert, before the publish.' );
	}

	/**
	 * Negative: the agent loses steadhand_publish after the insert. The publish-time check must refuse it, and the item stays a hidden
	 * draft with the same partial failure.
	 */
	public function test_add_leaves_the_item_hidden_when_the_agent_loses_publish_after_the_insert(): void {
		$menu = $this->classic_menu( 'Finish cap ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Finish capability page' ) );
		$this->menu_agent();

		$this->watched = $post;

		// The writer checks the user that is current, so the grant is taken from that same object (get_userdata() returns another one).
		$this->on(
			'wp_add_nav_menu_item',
			static function (): void {
				wp_get_current_user()->remove_cap( Capabilities::PUBLISH );
			},
			10,
			2
		);

		try {
			$result = $this->add_post( $menu, $post );
		} finally {
			wp_get_current_user()->add_cap( Capabilities::PUBLISH, true );
		}

		$this->assert_left_hidden( $result );
	}

	/**
	 * Negative: the object cache invalidation is suspended after the insert. The item cannot be read fresh, so the stored-row check that
	 * runs before the publish check refuses it first, with its own text. Nothing is published, and the item stays a hidden draft. The
	 * closure's own refresh under suspension is not reached from here; the add's first check covers that, before the insert.
	 */
	public function test_add_leaves_the_item_hidden_when_the_cache_is_suspended_after_the_insert(): void {
		$menu = $this->classic_menu( 'Finish suspended ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Finish suspended page' ) );
		$this->menu_agent();
		$this->watched = $post;

		$this->on(
			'wp_add_nav_menu_item',
			static function (): void {
				wp_suspend_cache_invalidation( true );
			},
			10,
			2
		);

		$result = $this->add_post( $menu, $post );
		wp_suspend_cache_invalidation( false );

		// The hidden keys are not stored on this path: the stored-row check refuses before they are written (as on main).
		$this->assert_hidden_partial( $result, false );
	}

	/**
	 * Positive control: a published post with nothing changed is added and published, and the check runs again after the insert.
	 */
	public function test_add_post_still_publishes_and_checks_again_after_the_insert(): void {
		$menu = $this->classic_menu( 'Finish post ' . wp_generate_password( 6, false ) );
		$post = $this->admin_post( array( 'post_title' => 'Finish post page' ) );
		$this->menu_agent();
		$this->watched = $post;

		$reads_at_insert = null;
		$this->on(
			'wp_add_nav_menu_item',
			function () use ( &$reads_at_insert ): void {
				$reads_at_insert = $this->read_checks;
			},
			10,
			2
		);

		$output = $this->add_post( $menu, $post );

		$this->assertIsArray( $output, 'A published post must be added.' );
		$this->assertFalse( $output['item']['hidden'], 'The new item must be published.' );
		$this->assertSame( 'publish', $this->raw_row( (int) $output['item']['id'] )->post_status );
		$this->assertIsInt( $reads_at_insert, 'The insert hook must have run.' );
		$this->assertGreaterThan( $reads_at_insert, $this->read_checks, 'The check must run again after the insert, before the publish.' );
	}

	/**
	 * Positive control: a custom link is added and published. Its check has no post, so the repeated check passes on the menu and the
	 * agent alone.
	 */
	public function test_add_custom_link_still_publishes(): void {
		$menu = $this->classic_menu( 'Finish custom ' . wp_generate_password( 6, false ) );
		$this->menu_agent();

		$output = $this->add_custom( $menu );

		$this->assertIsArray( $output, 'A custom link must be added.' );
		$this->assertFalse( $output['item']['hidden'], 'The new item must be published.' );
		$this->assertSame( 'publish', $this->raw_row( (int) $output['item']['id'] )->post_status );
	}
}
