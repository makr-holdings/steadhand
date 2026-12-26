<?php
/**
 * The identity and agent-management reads that must not take a failed read, or another user's object, for an answer. Covered here: the
 * stored-map check of a create rollback (AgentsHandler::strip_user()), the uninstall clean-up of a user whose object loads without its
 * roles and of a stored map that cannot be read (Roles::uninstall()), the agent check of a network user with one unreadable map
 * (Agents::is_agent()), the user, password and content reads of disable, revoke and delete (AgentsHandler), the user reads of the identity
 * rule and of the map_meta_cap mappings (Lockdown, MetaCaps), and the wording of the Agents list when a holder's roles cannot be read.
 *
 * Each negative test first shows that its fault really happened (a counter on the statement or on the user read), so a pass cannot come
 * from another cause. Each control runs with the same fixtures and no fault. Every filter and cache entry added is removed by tearDown().
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\AgentsHandler;
use Steadhand\Admin\AgentsScreen;
use Steadhand\Agents;
use Steadhand\Capabilities;
use Steadhand\Lockdown;
use Steadhand\Plugin;
use Steadhand\Roles;
use WP_User;

/**
 * Agent identity, uninstall and agent-management reads that take a failed read or another user's object as a refusal, never as a result.
 */
final class IdentityReadsBatchTest extends MenuWriteTestCase {

	use ReadFaults;

	/**
	 * The agent-management handler under test.
	 *
	 * @var AgentsHandler
	 */
	private AgentsHandler $handler;

	protected function setUp(): void {
		parent::setUp();

		// Writing the agent role is refused unless a super admin is acting (AgentRoleGrants). The fixtures write it, so one acts.
		$this->act_as_super_admin();
		$this->handler = new AgentsHandler( ( new Plugin() )->registry() );
	}

	protected function tearDown(): void {
		$this->clear_faults();
		parent::tearDown();
	}

	/**
	 * A dedicated agent with the given number of Application Passwords and steadhand_connect stored as true.
	 *
	 * @param int $passwords Number of Application Passwords to create.
	 * @return int The user ID.
	 */
	private function agent( int $passwords = 1 ): int {
		$id = self::factory()->user->create(
			array(
				'role'       => Roles::ROLE,
				'user_login' => 'agent' . strtolower( wp_generate_password( 8, false ) ),
			)
		);

		get_userdata( $id )->add_cap( Capabilities::CONNECT, true );

		for ( $i = 1; $i <= $passwords; $i++ ) {
			\WP_Application_Passwords::create_new_application_password( $id, array( 'name' => 'Password ' . $i ) );
		}

		return $id;
	}

	/**
	 * Makes the administrator of the test the current user, and returns its ID.
	 *
	 * @return int
	 */
	private function as_admin(): int {
		$id = $this->admin_id();
		wp_set_current_user( $id );

		return $id;
	}

	/**
	 * The nonce for an action on a target.
	 *
	 * @param string $action One of the AgentsHandler::ACTION_* values.
	 * @param int    $target The target user.
	 * @return string
	 */
	private function nonce( string $action, int $target ): string {
		return wp_create_nonce( AgentsHandler::nonce_action( $action, $target ) );
	}

	/**
	 * Blanks every read of the user meta that loads the object of a user with its meta: the bulk read that WordPress makes for a user,
	 * which leaves the object without its roles and capabilities, as a failed meta read does.
	 *
	 * @param int $count Incremented for each blanked read.
	 */
	private function blank_user_object_loads( int &$count ): void {
		global $wpdb;

		// The leftover is an empty result: WordPress's meta cache loop reads the rows of an earlier query otherwise.
		$this->blank_shape( 'FROM ' . $wpdb->usermeta . ' WHERE user_id IN', '', '', '', $count );
	}

	/**
	 * The stored capability map of this site for a user, read from the database and not from the cache, or null when there is no row.
	 *
	 * @param int $user The user ID.
	 * @return array<string, mixed>|null
	 */
	private function stored_map( int $user ): ?array {
		global $wpdb;

		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user, $wpdb->get_blog_prefix() . 'capabilities' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: the stored row is read as the database holds it.

		return null === $raw ? null : (array) maybe_unserialize( $raw );
	}

	/**
	 * The number of Application Passwords stored for a user, read from the database, or -1 when the stored value is not a list.
	 *
	 * @param int $user The user ID.
	 * @return int
	 */
	private function stored_password_count( int $user ): int {
		global $wpdb;

		$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: the stored row is read as the database holds it.
		$list = null === $raw ? array() : maybe_unserialize( $raw );

		return is_array( $list ) ? count( $list ) : -1;
	}

	/**
	 * The text of a statement that names the stored Application Passwords of a user.
	 *
	 * @return string
	 */
	private static function password_row_fragment(): string {
		return "meta_key = '" . \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS . "'";
	}

	/**
	 * Calls the private AgentsHandler::strip_user(), the create rollback's removal check.
	 *
	 * @param int $user The user.
	 * @return bool
	 */
	private function strip( int $user ): bool {
		$method = new \ReflectionMethod( AgentsHandler::class, 'strip_user' );

		return (bool) $method->invoke( $this->handler, $user );
	}

	/**
	 * A user with no role on this site, and a capability map written for each given site (2 and up), in the order given.
	 *
	 * @param array<int, mixed> $maps Map value by site ID.
	 * @return WP_User
	 */
	private function user_with_maps( array $maps ): WP_User {
		global $wpdb;

		$id = self::factory()->user->create( array( 'role' => '' ) );
		foreach ( $maps as $site => $value ) {
			update_user_meta( $id, $wpdb->base_prefix . $site . '_capabilities', $value );
		}
		clean_user_cache( $id );

		return new WP_User( $id );
	}

	/**
	 * Replaces the object of an agent with the object of another user, as a cache that holds another user's object would.
	 *
	 * @param int $id    The agent.
	 * @param int $other The user whose object the cache returns.
	 */
	private function poison_user( int $id, int $other ): void {
		$this->poison( $id, 'users', get_userdata( $other ) );
	}

	/**
	 * Renders the Agents screen as the current user.
	 *
	 * @return string
	 */
	private function render_list(): string {
		$screen = new AgentsScreen( $this->handler );

		ob_start();
		try {
			$screen->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	// Item 1: the create rollback's removal check.

	/**
	 * Control: with the stored map readable, the removal is confirmed.
	 */
	public function test_strip_user_confirms_the_removal_when_the_stored_map_reads_cleanly(): void {
		$user = $this->agent( 0 );

		$this->assertTrue( $this->strip( $user ), 'Control: a removal whose stored map reads cleanly and holds nothing is confirmed.' );
		$map = $this->stored_map( $user );
		$this->assertTrue( null === $map || array() === $map, 'The stored map holds nothing after the removal.' );
	}

	public function test_strip_user_is_not_confirmed_when_the_stored_map_cannot_be_read(): void {
		$user  = $this->agent( 0 );
		$reads = 0;
		$this->blank_shape( 'steadhand:strip_map', AgentsHandler::class, 'stored_map_is_empty', null, $reads );

		$this->assertFalse( $this->strip( $user ), 'An empty user object is not proof of removal when the stored map cannot be read.' );
		$this->assertSame( 1, $reads, 'The fault must have blanked the stored-map read.' );
	}

	// Item 2: the uninstall clean-up.

	/**
	 * Uninstall takes the agent role out of the stored map even when the user object loads without roles.
	 */
	public function test_uninstall_takes_the_agent_role_out_of_the_stored_map_of_a_user_whose_object_loads_without_roles(): void {
		$agent   = $this->agent( 1 );
		$objects = 0;
		// The object is built again from the meta, so the blanked read is the one that leaves it without roles.
		clean_user_cache( $agent );
		$this->assertArrayHasKey( Roles::ROLE, $this->stored_map( $agent ) ?? array(), 'Control: the stored map holds the agent role before the uninstall.' );
		$this->blank_user_object_loads( $objects );

		try {
			Roles::uninstall();
		} finally {
			$this->clear_faults();
			Roles::install();
		}

		$this->assertGreaterThan( 0, $objects, 'The fault must have hit the user object read.' );
		$this->assertArrayNotHasKey( Roles::ROLE, $this->stored_map( $agent ) ?? array(), 'The stored map must no longer hold the agent role.' );
		$this->assertSame( 0, $this->stored_password_count( $agent ), 'A sole agent loses its Application Passwords.' );
	}

	public function test_uninstall_keeps_the_passwords_of_a_user_with_another_role_when_its_object_loads_without_roles(): void {
		$admin = $this->admin_id();
		get_userdata( $admin )->add_role( Roles::ROLE );
		\WP_Application_Passwords::create_new_application_password( $admin, array( 'name' => 'Admin app' ) );
		$objects = 0;
		clean_user_cache( $admin );
		$this->assertArrayHasKey( Roles::ROLE, $this->stored_map( $admin ) ?? array(), 'Control: the stored map holds the agent role before the uninstall.' );
		$this->blank_user_object_loads( $objects );

		try {
			Roles::uninstall();
		} finally {
			$this->clear_faults();
			Roles::install();
		}

		$map = $this->stored_map( $admin ) ?? array();
		$this->assertGreaterThan( 0, $objects, 'The fault must have hit the user object read.' );
		$this->assertArrayNotHasKey( Roles::ROLE, $map, 'The agent role is taken out of the stored map.' );
		$this->assertArrayHasKey( 'administrator', $map, 'The other role stays.' );
		$this->assertSame( 1, $this->stored_password_count( $admin ), 'A person who also holds another role keeps its passwords.' );
	}

	public function test_uninstall_reads_an_unreadable_stored_map_twice_and_finishes_without_failing(): void {
		$agent   = $this->agent( 1 );
		$objects = 0;
		$maps    = 0;
		clean_user_cache( $agent );
		$this->blank_user_object_loads( $objects );
		$this->blank_shape( 'steadhand:uninstall_map', Roles::class, 'strip_stored_role', null, $maps );

		try {
			Roles::uninstall();
		} finally {
			$this->clear_faults();
			Roles::install();
		}

		$this->assertGreaterThan( 0, $objects, 'The fault must have hit the user object read.' );
		$this->assertSame( 2, $maps, 'The stored map is read again once before the clean-up gives up on it.' );
		$this->assertSame( 1, $this->stored_password_count( $agent ), 'Nothing is written without a readable map, so the passwords stay (see the report).' );
	}

	// Item 3: a network user with one unreadable map.

	/**
	 * Item 3: on a network, an agent key with an unreadable site map is not a pure agent and is locked.
	 */
	public function test_on_a_network_an_agent_key_and_an_unreadable_map_make_a_user_that_is_not_a_pure_agent_and_is_locked(): void {
		Agents::set_network_for_tests( true );
		$user = $this->user_with_maps(
			array(
				2 => array( Roles::ROLE => true ),
				3 => 'not a serialized map',
			)
		);

		$this->assertFalse( Agents::is_agent( $user ), 'A user with an unreadable map is not a pure agent, so connection refuses it.' );
		$this->assertTrue( Agents::holds_agent_role( $user ), 'Fail closed: the agent role is held.' );
		$this->assertTrue( Agents::is_locked_agent( $user ), 'Lockdown blocks the user.' );
	}

	public function test_on_a_network_the_unreadable_map_is_refused_whichever_site_is_read_first(): void {
		Agents::set_network_for_tests( true );
		$user = $this->user_with_maps(
			array(
				3 => 'not a serialized map',
				2 => array( Roles::ROLE => true ),
			)
		);

		$this->assertFalse( Agents::is_agent( $user ), 'The order of the maps does not change the answer.' );
		$this->assertTrue( Agents::is_locked_agent( $user ), 'Lockdown blocks the user in either order.' );
	}

	public function test_on_a_network_the_same_agent_key_with_readable_maps_is_a_pure_agent(): void {
		Agents::set_network_for_tests( true );
		$user = $this->user_with_maps(
			array(
				2 => array( Roles::ROLE => true ),
				3 => array(),
			)
		);

		$this->assertTrue( Agents::is_agent( $user ), 'Control: with every map readable, the agent is a pure agent.' );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
	}

	// Item 4: the agent check, the password read, the content read, and the identity and map_meta_cap user reads.

	/**
	 * Disable refuses when the user read returns another agent.
	 */
	public function test_disable_refuses_when_the_user_read_returns_another_agent(): void {
		$this->as_admin();
		$control = $this->agent( 0 );
		$target  = $this->agent( 1 );
		$other   = $this->agent( 0 );

		$this->assertSame( 'agent_disabled', $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $control ), $control )['code'], 'Control: an agent is disabled.' );

		$this->poison_user( $target, $other );
		$result = $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $target ), $target );

		$this->assertSame( 'not_agent', $result['code'], 'A user read that returns another agent is refused as not the agent asked for.' );
		$map = $this->stored_map( $target ) ?? array();
		$this->assertTrue( (bool) ( $map[ Capabilities::CONNECT ] ?? false ), 'The target keeps its steadhand_connect.' );
		$this->assertSame( 1, $this->stored_password_count( $target ), 'The target keeps its Application Password.' );
	}

	public function test_revoke_reports_failure_when_the_stored_passwords_cannot_be_read(): void {
		$this->as_admin();
		$control = $this->agent( 1 );

		$control_uuid = (string) \WP_Application_Passwords::get_user_application_passwords( $control )[0]['uuid'];
		$this->assertSame( 'password_revoked', $this->handler->revoke( $this->nonce( AgentsHandler::ACTION_REVOKE, $control ), $control, $control_uuid )['code'], 'Control: a stored password is revoked.' );

		$agent = $this->agent( 2 );
		$uuid  = (string) \WP_Application_Passwords::get_user_application_passwords( $agent )[0]['uuid'];
		$reads = 0;
		$this->blank_shape( self::password_row_fragment(), AgentsHandler::class, 'stored_password_uuids', null, $reads );

		$result = $this->handler->revoke( $this->nonce( AgentsHandler::ACTION_REVOKE, $agent ), $agent, $uuid );

		$this->assertSame( 'revoke_failed', $result['code'], 'A failed read of the stored passwords is not a password that is missing or revoked.' );
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the password read.' );
		$this->assertSame( 2, $this->stored_password_count( $agent ), 'Nothing was revoked.' );
	}

	public function test_disable_reports_failure_when_the_stored_passwords_cannot_be_read(): void {
		$this->as_admin();
		$control = $this->agent( 1 );
		$this->assertSame( 'agent_disabled', $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $control ), $control )['code'], 'Control: a healthy disable is reported.' );

		$agent = $this->agent( 1 );
		$reads = 0;
		// Disable reads the stored passwords through stored_passwords(), which is what its check decides on.
		$this->blank_shape( self::password_row_fragment(), AgentsHandler::class, 'stored_passwords', null, $reads );

		$result = $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $agent ), $agent );

		$this->assertSame( 'disable_failed', $result['code'], 'With the passwords unreadable, the removal is not reported as done.' );
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the password read.' );
	}

	public function test_delete_is_refused_when_the_content_count_cannot_be_read(): void {
		global $wpdb;

		$this->as_admin();
		$control = $this->agent( 0 );
		$this->assertSame( 'agent_deleted', $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $control ), $control, true )['code'], 'Control: an agent with no content is deleted.' );

		$agent = $this->agent( 1 );
		$reads = 0;
		// The fault leaves a leftover count of 0, as an earlier query could. A read that does not check takes it as "no content".
		$this->blank_shape( 'FROM ' . $wpdb->posts . ' WHERE post_author', AgentsHandler::class, 'holds_attributed_content', '0', $reads );

		$result = $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $agent ), $agent, true );

		$this->assertSame( 'delete_has_content', $result['code'], 'A failed content read refuses the delete.' );
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the content read.' );
		$this->clear_faults();
		$this->assertSame( 1, $this->stored_password_count( $agent ), 'The agent and its password are unchanged.' );
		$this->assertInstanceOf( WP_User::class, get_userdata( $agent ), 'The agent still exists.' );
	}

	/**
	 * The delete is refused when the stored passwords cannot be read after the revoke (the final check of revoke_every_password()).
	 */
	public function test_delete_is_refused_when_the_stored_passwords_cannot_be_read_after_the_revoke(): void {
		$this->as_admin();
		$agent = $this->agent( 1 );
		$reads = 0;
		// Only the checked read of the stored passwords is blanked. Core's own statements in the revoke are left as they are.
		$this->blank_shape( 'steadhand:password_uuids', AgentsHandler::class, 'revoke_every_password', null, $reads );

		$result = $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $agent ), $agent, true );

		$this->clear_faults();
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the password read.' );
		$this->assertSame( 'revoke_failed', $result['code'], 'A failed read after the revoke is not a confirmed revoke, so the delete is refused.' );
		$this->assertInstanceOf( WP_User::class, get_userdata( $agent ), 'The agent still exists.' );
	}

	/**
	 * A delete that a listener stopped is not reported as done when the read that looks for the user afterwards fails.
	 */
	public function test_delete_is_not_reported_as_done_when_the_user_cannot_be_read_afterwards(): void {
		global $wpdb;

		$this->as_admin();
		$agent = $this->agent( 0 );
		$reads = 0;
		$stop  = static function (): void {
			throw new \RuntimeException( 'A listener stops the delete.' );
		};
		add_action( 'delete_user', $stop, 0 );
		$this->blank_shape( 'FROM ' . $wpdb->users . ' WHERE ID', AgentsHandler::class, 'user_row_is_gone', '', $reads );

		try {
			$result = $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $agent ), $agent, true );
		} finally {
			remove_action( 'delete_user', $stop, 0 );
			$this->clear_faults();
		}

		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the read of the user after the delete.' );
		$this->assertSame( 'delete_failed', $result['code'], 'A user that cannot be read is not a deleted user.' );
		$this->assertInstanceOf( WP_User::class, get_userdata( $agent ), 'The agent still exists.' );
	}

	/**
	 * The user cache is refilled with another agent right after it is cleaned: disable refuses it, and the other agent is untouched.
	 */
	public function test_disable_refuses_a_user_object_that_the_cache_refills_with_another_agent(): void {
		$this->as_admin();
		$agent  = $this->agent( 1 );
		$other  = $this->agent( 2 );
		$before = $this->stored_password_count( $other );
		$fired  = 0;
		$hook   = function ( $user ) use ( $agent, $other, &$fired ): void {
			$id = is_object( $user ) ? (int) $user->ID : (int) $user;
			if ( $id === $agent ) {
				++$fired;
				$this->poison( $agent, 'users', get_userdata( $other ) );
			}
		};

		add_action( 'clean_user_cache', $hook, 10, 1 );
		try {
			$result = $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $agent ), $agent );
		} finally {
			remove_action( 'clean_user_cache', $hook, 10 );
			$this->clear_faults();
		}

		$this->assertGreaterThan( 0, $fired, 'The race must have run: the cache must have been cleaned.' );
		$this->assertSame( 'disable_failed', $result['code'], 'A user object for another ID is not the agent read again.' );
		$this->assertSame( $before, $this->stored_password_count( $other ), 'The other agent is untouched.' );
	}

	public function test_the_post_read_is_refused_when_the_user_read_returns_another_user(): void {
		$agent = $this->act_as_agent();
		$other = $this->admin_id();
		$post  = $this->admin_post( array( 'post_status' => 'publish' ) );
		$caps  = static fn(): array => (array) apply_filters( 'map_meta_cap', array( 'exist' ), 'read_post', $agent, array( $post ) );

		$control = (array) $this->as_update_menu_write( $caps );
		$this->assertNotSame( array( 'do_not_allow' ), $control, 'Control: a published post is readable by the agent.' );

		$this->poison_user( $agent, $other );
		$this->assertSame( array( 'do_not_allow' ), (array) $this->as_update_menu_write( $caps ), 'A user read that returns another user is refused.' );
	}

	public function test_the_post_meta_refusal_is_given_when_the_user_read_returns_another_user(): void {
		$agent = $this->act_as_agent();
		$other = $this->admin_id();
		$post  = $this->admin_post( array( 'post_title' => 'Meta host' ) );
		$caps  = static fn(): array => (array) apply_filters( 'map_meta_cap', array( 'exist' ), 'edit_post_meta', $agent, array( $post, 'steadhand_key' ) );

		$this->assertSame( array( 'exist' ), (array) $this->as_update_menu_write( $caps ), 'Control: a post that is not a menu item keeps core\'s answer.' );

		$this->poison_user( $agent, $other );
		$this->assertSame( array( 'do_not_allow' ), (array) $this->as_update_menu_write( $caps ), 'A user read that returns another user is refused.' );
	}

	public function test_the_comment_refusal_is_given_when_the_user_read_returns_another_user(): void {
		$agent   = $this->act_as_agent();
		$other   = $this->admin_id();
		$post    = $this->admin_post( array( 'post_title' => 'Comment host' ) );
		$comment = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => 'A comment for the identity batch',
				'comment_approved'     => '1',
				'comment_author'       => 'Identity Tester',
				'comment_author_email' => 'identity-tester@example.test',
			)
		);
		$caps    = static fn(): array => (array) apply_filters( 'map_meta_cap', array( 'exist' ), 'edit_comment', $agent, array( $comment ) );

		$this->assertSame( array( 'exist' ), (array) $this->as_update_menu_write( $caps ), 'Control: a comment on an ordinary post keeps core\'s answer.' );

		$this->poison_user( $agent, $other );
		$this->assertSame( array( 'do_not_allow' ), (array) $this->as_update_menu_write( $caps ), 'A user read that returns another user is refused.' );
	}

	public function test_the_menu_grant_is_refused_when_the_user_read_returns_another_user(): void {
		$agent = $this->act_as_agent();
		$other = $this->admin_id();
		$menu  = $this->classic_menu( 'Identity menu ' . wp_generate_password( 6, false ) );
		$caps  = static fn(): array => (array) apply_filters( 'map_meta_cap', array( 'edit_theme_options' ), 'assign_term', $agent, array( $menu ) );

		$this->assertSame( array( Capabilities::MENUS, Capabilities::PUBLISH ), array_values( (array) $this->as_update_menu_write( $caps ) ), 'Control: the menu the call names is granted.' );

		$this->poison_user( $agent, $other );
		$this->assertSame( array( 'do_not_allow' ), (array) $this->as_update_menu_write( $caps ), 'A user read that returns another user is refused.' );
	}

	public function test_the_identity_rule_refuses_when_the_user_read_returns_another_user(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertSame( $subscriber, ( new Lockdown() )->refuse_non_application_password_identity( $subscriber ), 'Control: an ordinary user keeps its identity.' );

		$agent = $this->agent( 0 );
		$this->poison_user( $agent, $subscriber );

		$this->assertSame( 0, ( new Lockdown() )->refuse_non_application_password_identity( $agent ), 'A user read that returns another user gives no identity.' );
	}

	// Item 5: the wording of the Agents list for a holder whose roles cannot be read.

	/**
	 * The list says the roles of an agent holder could not be read when its object loads without them.
	 */
	public function test_the_list_says_the_roles_of_an_agent_holder_could_not_be_read_when_its_object_loads_without_them(): void {
		$agent   = $this->agent( 0 );
		$login   = get_userdata( $agent )->user_login;
		$objects = 0;
		$this->as_admin();
		clean_user_cache( $agent );
		$this->blank_user_object_loads( $objects );

		$html = $this->render_list();
		$this->clear_faults();

		$this->assertGreaterThan( 0, $objects, 'The fault must have hit the user object read.' );
		$this->assertStringContainsString( $login . ': This user holds the agent role, but it is not an agent', $html );
		$this->assertStringContainsString( 'its roles could not be read', $html, 'The wording must cover a holder whose roles are unreadable.' );
	}

	// Review fixes: the stored-map rule of uninstall, the surviving cases, a password row that is not a list, and the checked reads.

	/**
	 * The raw stored values of every capability row of a user, as the database holds them, in row order.
	 *
	 * @param int $user The user ID.
	 * @return string[]
	 */
	private function capability_values( int $user ): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id", $user, $wpdb->get_blog_prefix() . 'capabilities' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: the rows are read as the database holds them.
	}

	/**
	 * Whether the Application Passwords row of a user is stored at all, read from the database.
	 *
	 * @param int $user The user ID.
	 * @return bool
	 */
	private function password_row_exists( int $user ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: the stored row is read as the database holds it.
	}

	/**
	 * Uninstalls with the agent role unregistered, for a user with the given stored map and one Application Password. Returns the user, the
	 * number of Application Passwords left (-1 when the stored value is not a list), and the stored map afterwards. The role is registered again.
	 *
	 * @param array<string, mixed> $map The stored capability map.
	 * @return array{0: int, 1: int, 2: array<string, mixed>}
	 */
	private function uninstall_with_unregistered_role( array $map ): array {
		global $wpdb;

		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $user, $wpdb->get_blog_prefix() . 'capabilities', $map );
		\WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'Agent app' ) );
		clean_user_cache( $user );

		remove_role( Roles::ROLE );
		try {
			Roles::uninstall();
		} finally {
			Roles::install();
		}

		return array( $user, $this->stored_password_count( $user ), $this->stored_map( $user ) ?? array() );
	}

	// Uninstall: the stored map is changed only when every key is the agent role or a Steadhand capability. The agent role is unregistered,
	// so every holder is read from its stored map.

	/**
	 * A key that is not Steadhand's keeps the passwords, even a key that is not a registered role. The agent role and the Steadhand keys
	 * are removed, and the other key is untouched.
	 */
	public function test_uninstall_keeps_the_passwords_of_an_agent_that_also_holds_an_inactive_plugin_role(): void {
		[ , $passwords, $map ] = $this->uninstall_with_unregistered_role(
			array(
				Roles::ROLE             => true,
				'shop_manager_inactive' => true,
			)
		);

		$this->assertSame( 1, $passwords, 'A key that is not a Steadhand key keeps the passwords.' );
		$this->assertSame( array( 'shop_manager_inactive' => true ), $map, 'The agent role is removed; the other key is untouched.' );
	}

	/**
	 * A direct capability that is not a Steadhand one keeps the passwords.
	 */
	public function test_uninstall_keeps_the_passwords_of_an_agent_that_also_holds_a_direct_core_capability(): void {
		[ , $passwords, $map ] = $this->uninstall_with_unregistered_role(
			array(
				Roles::ROLE  => true,
				'edit_posts' => true,
			)
		);

		$this->assertSame( 1, $passwords, 'edit_posts is not a Steadhand key, so the passwords stay.' );
		$this->assertSame( array( 'edit_posts' => true ), $map, 'The agent role is removed; edit_posts is untouched.' );
	}

	/**
	 * A key that is switched off still counts as a key: a role granted false is another key, and keeps the passwords.
	 */
	public function test_uninstall_keeps_the_passwords_of_an_agent_whose_other_role_is_granted_false(): void {
		[ , $passwords, $map ] = $this->uninstall_with_unregistered_role(
			array(
				Roles::ROLE     => true,
				'administrator' => false,
			)
		);

		$this->assertSame( 1, $passwords, 'A key granted false is still a key the map holds, so the passwords stay.' );
		$this->assertSame( array( 'administrator' => false ), $map, 'The agent role is removed; the other key is untouched.' );
	}

	/**
	 * A map of the agent role and Steadhand capabilities only is the agent's own: its passwords go, and the map is emptied of Steadhand keys.
	 */
	public function test_uninstall_deletes_the_passwords_of_an_agent_whose_map_holds_only_steadhand_keys(): void {
		[ , $passwords, $map ] = $this->uninstall_with_unregistered_role(
			array(
				Roles::ROLE        => true,
				Capabilities::READ => true,
			)
		);

		$this->assertSame( 0, $passwords, 'A map of the agent role and Steadhand keys only is the agent\'s own, so its passwords are deleted.' );
		$this->assertSame( array(), $map, 'No Steadhand key or agent role key is left.' );
	}

	/**
	 * A stored map that holds Steadhand capabilities and no agent-role key keeps its passwords: the passwords go only when the map holds the
	 * agent role. The Steadhand capability is still stripped from the map.
	 */
	public function test_uninstall_keeps_the_passwords_of_a_stored_map_that_holds_only_steadhand_capabilities_and_no_agent_role_key(): void {
		[ , $passwords, $map ] = $this->uninstall_with_unregistered_role(
			array(
				Capabilities::READ => true,
			)
		);

		$this->assertSame( 1, $passwords, 'A map without the agent-role key keeps its passwords, even when every key is a Steadhand capability.' );
		$this->assertSame( array(), $map, 'The Steadhand capability is stripped from the stored map.' );
	}

	/**
	 * An administrator who also holds the agent role keeps the passwords, and keeps the role's other key.
	 */
	public function test_uninstall_keeps_the_passwords_of_an_administrator_who_also_holds_the_agent_role(): void {
		[ , $passwords, $map ] = $this->uninstall_with_unregistered_role(
			array(
				'administrator'    => true,
				Roles::ROLE        => true,
				Capabilities::READ => true,
			)
		);

		$this->assertSame( 1, $passwords, 'A person who also holds administrator keeps the passwords.' );
		$this->assertSame( array( 'administrator' => true ), $map, 'Only the agent role and the Steadhand key are removed.' );
	}

	/**
	 * A user whose object does not show the agent role is an object another user's (the cache returns the sole agent for this ID): the
	 * user is read from its stored map, where it holds an administrator key, so its passwords stay.
	 */
	public function test_uninstall_keeps_the_passwords_of_a_person_whose_cache_entry_holds_another_agent(): void {
		$sole = $this->agent( 1 );
		// The uninstall reads the users in login order. The person's login sorts first, so the person is read before the sole agent's
		// role is removed from the database, while the cached object still lists the agent role.
		$person = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'aaperson' . strtolower( wp_generate_password( 8, false ) ),
			)
		);
		get_userdata( $person )->add_role( Roles::ROLE );
		\WP_Application_Passwords::create_new_application_password( $person, array( 'name' => 'Admin app' ) );
		clean_user_cache( $person );
		// The cache returns the sole agent's own user data under the person's ID.
		$this->poison( $person, 'users', get_userdata( $sole )->data );

		try {
			Roles::uninstall();
		} finally {
			$this->clear_faults();
			Roles::install();
		}

		$map = $this->stored_map( $person ) ?? array();
		$this->assertSame( 1, $this->stored_password_count( $person ), 'The person keeps its passwords; the object of another user does not decide that.' );
		$this->assertArrayNotHasKey( Roles::ROLE, $map, 'The agent role is taken out of the stored map.' );
		$this->assertArrayHasKey( 'administrator', $map, 'The other role stays.' );
	}

	/**
	 * Two stored capability rows are not read as one map: nothing is written to either, and the passwords stay.
	 */
	public function test_uninstall_writes_nothing_to_a_user_with_two_stored_capability_rows(): void {
		global $wpdb;

		$agent   = $this->agent( 1 );
		$objects = 0;
		add_user_meta( $agent, $wpdb->get_blog_prefix() . 'capabilities', array( 'administrator' => true ) );
		clean_user_cache( $agent );
		$values = $this->capability_values( $agent );
		$this->assertCount( 2, $values, 'Control: two stored rows before the uninstall.' );
		$this->blank_user_object_loads( $objects );

		try {
			Roles::uninstall();
		} finally {
			$this->clear_faults();
			Roles::install();
		}

		$this->assertGreaterThan( 0, $objects, 'The fault must have hit the user object read.' );
		$this->assertSame( $values, $this->capability_values( $agent ), 'Both stored rows are left exactly as they were.' );
		$this->assertSame( 1, $this->stored_password_count( $agent ), 'Nothing is written without one readable map, so the passwords stay.' );
	}

	/**
	 * A user who never held the agent role loses the Steadhand capabilities in its stored map, as before, and keeps its passwords.
	 */
	public function test_uninstall_strips_steadhand_capabilities_from_a_user_who_never_held_the_agent_role(): void {
		[ , $passwords, $map ] = $this->uninstall_with_unregistered_role(
			array(
				'subscriber'       => true,
				Capabilities::READ => true,
			)
		);

		$this->assertSame( 1, $passwords, 'A user without the agent key is not an agent, so its passwords stay.' );
		$this->assertSame( array( 'subscriber' => true ), $map, 'The Steadhand capability is stripped, and nothing else is.' );
	}

	// Password rows that are not a list, and the checked reads of the revoke.

	/**
	 * A stored password row that is not a list (an empty string) is deleted by disable, so the disable is reported as done.
	 */
	public function test_disable_removes_a_stored_password_row_that_is_not_a_list(): void {
		$this->as_admin();
		$control = $this->agent( 0 );
		update_user_meta( $control, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, '' );
		$this->assertSame( 'agent_disabled', $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $control ), $control )['code'], 'The row is removed and the disable is reported.' );
		$this->assertFalse( $this->password_row_exists( $control ), 'The row that is not a list is gone.' );

		$agent = $this->agent( 0 );
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, '' );
		$this->assertSame( 'agent_disabled', $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $agent ), $agent )['code'] );
	}

	/**
	 * A stored password row that is not a list is deleted by delete, so the agent is deleted.
	 */
	public function test_delete_removes_a_stored_password_row_that_is_not_a_list(): void {
		$this->as_admin();
		$agent = $this->agent( 0 );
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, '' );

		$result = $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $agent ), $agent, true );

		$this->assertSame( 'agent_deleted', $result['code'], 'The row that is not a list does not stop the delete.' );
		$this->assertFalse( get_userdata( $agent ) instanceof WP_User, 'The agent is gone.' );
	}

	/**
	 * With the passwords unreadable, a disable of a row that is not a list still reports the failure.
	 */
	public function test_disable_still_reports_failure_when_the_stored_passwords_cannot_be_read_and_the_row_is_not_a_list(): void {
		$this->as_admin();
		$agent = $this->agent( 0 );
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, '' );
		$reads = 0;
		$this->blank_shape( 'steadhand:password_uuids', AgentsHandler::class, 'stored_passwords', null, $reads );

		$result = $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $agent ), $agent );

		$this->clear_faults();
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the password read.' );
		$this->assertSame( 'disable_failed', $result['code'], 'A failed read is not a confirmed revoke.' );
	}

	/**
	 * The revoke of every password reports failure when its checked read of the stored passwords fails, and the fault is only that read.
	 */
	public function test_revoke_all_reports_failure_when_the_checked_read_of_the_stored_passwords_fails(): void {
		$this->as_admin();
		$agent = $this->agent( 1 );
		$reads = 0;
		$this->blank_shape( 'steadhand:password_uuids', '', '', null, $reads );

		$result = $this->handler->revoke_all( $this->nonce( AgentsHandler::ACTION_REVOKE_ALL, $agent ), $agent );

		$this->clear_faults();
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the checked read.' );
		$this->assertSame( 'revoke_failed', $result['code'], 'A failed checked read after the revoke is not a confirmed revoke.' );
	}

	/**
	 * A failed read of the attributed links does not count as "no links": the delete is refused, and the agent is kept. The leftover
	 * value is the 0 an earlier query could leave behind.
	 */
	public function test_delete_is_refused_when_the_content_links_count_cannot_be_read(): void {
		$this->as_admin();
		$control = $this->agent( 0 );
		$this->assertSame( 'agent_deleted', $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $control ), $control, true )['code'], 'Control: an agent with no content is deleted.' );

		$agent = $this->agent( 1 );
		$reads = 0;
		$this->blank_shape( 'steadhand:content_links', AgentsHandler::class, 'holds_attributed_content', '0', $reads );

		$result = $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $agent ), $agent, true );

		$this->clear_faults();
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the links read.' );
		$this->assertSame( 'delete_has_content', $result['code'], 'A failed links read refuses the delete.' );
		$this->assertInstanceOf( WP_User::class, get_userdata( $agent ), 'The agent still exists.' );
		$this->assertSame( 1, $this->stored_password_count( $agent ), 'The agent keeps its password.' );
	}

	/**
	 * The Agents screen shows an agent only when the object read is the user asked for. An object of another user in the cache is refused.
	 */
	public function test_the_agents_screen_refuses_an_agent_whose_cached_object_is_another_user(): void {
		$this->as_admin();
		$agent  = $this->agent( 0 );
		$other  = $this->agent( 0 );
		$method = new \ReflectionMethod( AgentsScreen::class, 'agent_for' );
		$screen = new AgentsScreen( $this->handler );

		$this->assertInstanceOf( WP_User::class, $method->invoke( $screen, $agent ), 'Control: the agent is shown.' );

		// The cache returns another dedicated agent's user data under this agent's ID: a user that would pass the agent check on its own.
		$this->poison( $agent, 'users', get_userdata( $other )->data );
		$this->assertNull( $method->invoke( $screen, $agent ), 'A user object for another ID is not the agent asked for.' );
	}
}
