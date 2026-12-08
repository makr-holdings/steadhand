<?php
/**
 * Lockdown on a multisite network: an agent's role on any site makes it an agent everywhere (SPEC §4.1, §14.1, D13).
 *
 * The network is faked with Agents::set_network_for_tests(). The other sites' roles are written as capability maps
 * (user meta {base_prefix}{N}_capabilities), which is what core keeps for a network.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Agents;
use Steadhand\IpAllowlist;
use Steadhand\Lockdown;
use Steadhand\Roles;
use Steadhand\Server;
use Steadhand\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * Lockdown on a multisite network: an agent role on any site makes an agent everywhere, with the mixed, super-admin, fail-closed and plain-administrator controls.
 */
final class MultisiteLockdownTest extends TestCase {

	/**
	 * The REMOTE_ADDR the suite had before setUp, restored in tearDown.
	 *
	 * @var string|null
	 */
	private ?string $remote_addr_before = null;

	private const REFUSED_CODE = 'steadhand_agent_endpoint_only';
	private const LOGIN_CODE   = 'steadhand_agent_login_blocked';
	private const PASSWORD     = 'network-password-for-tests';
	private const LISTED       = '203.0.113.5';
	private const OTHER        = '198.51.100.9';

	protected function setUp(): void {
		parent::setUp();
		Agents::set_network_for_tests( true );
		// Core records the address of an application password's use, so a request address must exist. The IP tests set their own.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Test fixture: the value is restored, never printed.
		$this->remote_addr_before = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR']   = self::LISTED;
	}

	protected function tearDown(): void {
		if ( null === $this->remote_addr_before ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->remote_addr_before;
		}
		parent::tearDown();
	}

	/**
	 * A user with no role on this site, a password, and the given capability map for site $site.
	 *
	 * @param int                 $site Site ID.
	 * @param array<string, bool> $map  Capability map for that site.
	 */
	private function user_on_site( int $site, array $map ): WP_User {
		global $wpdb;

		$id = self::factory()->user->create(
			array(
				'role'      => '',
				'user_pass' => self::PASSWORD,
			)
		);
		update_user_meta( $id, $wpdb->base_prefix . $site . '_capabilities', $map );
		clean_user_cache( $id );

		return new WP_User( $id );
	}

	/**
	 * An agent whose role is on site 2 only.
	 */
	private function agent_elsewhere(): WP_User {
		return $this->user_on_site( 2, array( Roles::ROLE => true ) );
	}

	/**
	 * A user that holds the agent role here and is an editor on site 3.
	 */
	private function mixed_across_sites(): WP_User {
		global $wpdb;

		$id = self::factory()->user->create(
			array(
				'role'      => Roles::ROLE,
				'user_pass' => self::PASSWORD,
			)
		);
		update_user_meta( $id, $wpdb->base_prefix . '3_capabilities', array( 'editor' => true ) );
		clean_user_cache( $id );

		return new WP_User( $id );
	}

	/**
	 * A super admin that holds the agent role. A real super admin is listed on a network; on a single site the administrator
	 * role's delete_users is what is_super_admin() reads.
	 */
	private function super_admin_with_agent_role(): WP_User {
		$id = self::factory()->user->create(
			array(
				'role'      => 'administrator',
				'user_pass' => self::PASSWORD,
			)
		);
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		$user = new WP_User( $id );
		$user->add_role( Roles::ROLE );

		return new WP_User( $id );
	}

	/**
	 * A user whose capability map on site 2 is not a map at all: it cannot be read, so the agent role may be there.
	 */
	private function unreadable_map_user(): WP_User {
		global $wpdb;

		$id = self::factory()->user->create(
			array(
				'role'      => '',
				'user_pass' => self::PASSWORD,
			)
		);
		update_user_meta( $id, $wpdb->base_prefix . '2_capabilities', 'not a serialized map' );
		clean_user_cache( $id );

		return new WP_User( $id );
	}

	/**
	 * A plain administrator with no agent role anywhere.
	 */
	private function plain_administrator(): WP_User {
		return new WP_User(
			self::factory()->user->create(
				array(
					'role'      => 'administrator',
					'user_pass' => self::PASSWORD,
				)
			)
		);
	}

	/**
	 * One REST request, as the current user, through core's dispatch.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route.
	 */
	private function request( string $method, string $route ): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( $method, $route ) );
	}

	/**
	 * Runs the admin_init rule and reports how wp-admin was refused: the wp_die() arguments, or null when the rule let the request on.
	 *
	 * @return array<string, mixed>|null
	 */
	private function admin_refusal(): ?array {
		$captured = null;
		$handler  = static function ( $message, $title = '', $args = array() ) use ( &$captured ): void {
			unset( $message, $title );
			$captured = $args;
			throw new \WPDieException( 'wp_die reached' );
		};
		$wrapper  = static fn () => $handler;
		add_filter( 'wp_die_handler', $wrapper, PHP_INT_MAX );

		try {
			( new Lockdown() )->block_agents_in_admin();
			return null;
		} catch ( \WPDieException ) {
			return $captured;
		} finally {
			remove_filter( 'wp_die_handler', $wrapper, PHP_INT_MAX );
		}
	}

	/**
	 * Whether Steadhand's transport gate refuses the user on the network: Server::can_connect().
	 */
	private function can_connect(): bool {
		return ( new Server( ( new Plugin() )->registry() ) )->can_connect();
	}

	public function test_password_sign_in_is_refused_for_an_agent_elsewhere(): void {
		$user   = $this->agent_elsewhere();
		$result = wp_authenticate( $user->user_login, self::PASSWORD );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( self::LOGIN_CODE, $result->get_error_code() );
	}

	public function test_an_application_password_resolves_to_no_user_for_an_agent_elsewhere(): void {
		$user             = $this->agent_elsewhere();
		list( $password ) = $this->app_password_for( $user->ID, 'Elsewhere' );

		$this->assertSame( 0, $this->authenticate_with_app_password( $user, $password ) );
	}

	public function test_every_core_route_is_refused_for_an_agent_elsewhere_with_its_application_password(): void {
		$user           = $this->agent_elsewhere();
		list( , $uuid ) = $this->app_password_for( $user->ID, 'Elsewhere' );
		$GLOBALS['wp_rest_application_password_uuid'] = $uuid; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own global name.
		wp_set_current_user( $user->ID );

		foreach ( array( '/wp/v2/users/me', '/wp/v2/posts', '/wp/v2/settings' ) as $route ) {
			$response = $this->request( 'GET', $route );
			$this->assertSame( 403, $response->get_status(), $route );
			$this->assertSame( self::REFUSED_CODE, $response->get_data()['code'] ?? null, $route );
		}
	}

	public function test_every_core_route_is_refused_for_an_agent_elsewhere_with_a_cookie_session(): void {
		$user = $this->agent_elsewhere();
		wp_set_current_user( $user->ID );

		$response = $this->request( 'GET', '/wp/v2/users/me' );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( self::REFUSED_CODE, $response->get_data()['code'] ?? null );
	}

	public function test_wp_admin_is_refused_for_an_agent_elsewhere(): void {
		wp_set_current_user( $this->agent_elsewhere()->ID );

		$refusal = $this->admin_refusal();
		$this->assertIsArray( $refusal, 'The admin_init rule must stop the request.' );
		$this->assertSame( 403, $refusal['response'] ?? null );
	}

	public function test_the_ip_allowlist_applies_to_an_agent_elsewhere(): void {
		$user = $this->agent_elsewhere();
		update_user_meta( $user->ID, IpAllowlist::META_KEY, array( self::LISTED ) );

		$_SERVER['REMOTE_ADDR'] = self::OTHER;
		$refused                = new WP_Error();
		do_action( 'wp_authenticate_application_password_errors', $refused, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertSame( 'incorrect_password', $refused->get_error_code(), 'An unlisted address gets core\'s wrong-password error.' );

		$_SERVER['REMOTE_ADDR'] = self::LISTED;
		$allowed                = new WP_Error();
		do_action( 'wp_authenticate_application_password_errors', $allowed, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertSame( array(), $allowed->get_error_codes(), 'A listed address is not refused by the address rule.' );
	}

	public function test_the_steadhand_endpoint_is_refused_for_an_agent_elsewhere(): void {
		$user           = $this->agent_elsewhere();
		list( , $uuid ) = $this->app_password_for( $user->ID, 'Elsewhere' );
		$GLOBALS['wp_rest_application_password_uuid'] = $uuid; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own global name.
		wp_set_current_user( $user->ID );

		$this->assertFalse( $this->can_connect() );
		$response = $this->mcp( 'tools/list' );
		$this->assertContains( $response->get_status(), array( 401, 403 ), 'The Steadhand endpoint must not open for an agent on a network.' );
	}

	public function test_a_mixed_user_keeps_its_account_password_and_cookie_session_on_the_network(): void {
		$user = $this->mixed_across_sites();

		$this->assertInstanceOf( WP_User::class, wp_authenticate( $user->user_login, self::PASSWORD ), 'Account password sign-in is not affected for a mixed user.' );

		wp_set_current_user( $user->ID );
		$this->assertSame( 200, $this->request( 'GET', '/wp/v2/users/me' )->get_status() );
		$this->assertNull( $this->admin_refusal(), 'wp-admin is not affected for a mixed user.' );
	}

	public function test_a_mixed_user_application_password_resolves_to_no_user_on_the_network(): void {
		$user             = $this->mixed_across_sites();
		list( $password ) = $this->app_password_for( $user->ID, 'Mixed' );

		$this->assertSame( 0, $this->authenticate_with_app_password( $user, $password ) );
	}

	public function test_a_mixed_user_cannot_connect_on_the_network(): void {
		$this->assertFalse( $this->can_connect() );
	}

	public function test_a_super_admin_with_the_agent_role_keeps_its_password_and_cookie_session(): void {
		$user = $this->super_admin_with_agent_role();

		$this->assertInstanceOf( WP_User::class, wp_authenticate( $user->user_login, self::PASSWORD ) );

		wp_set_current_user( $user->ID );
		$this->assertSame( 200, $this->request( 'GET', '/wp/v2/users/me' )->get_status(), 'Its cookie session keeps core REST.' );
		$this->assertNull( $this->admin_refusal(), 'A super admin is never locked out of wp-admin.' );
	}

	public function test_a_super_admin_with_the_agent_role_has_its_application_passwords_refused(): void {
		$user             = $this->super_admin_with_agent_role();
		list( $password ) = $this->app_password_for( $user->ID, 'Super' );

		$this->assertSame( 0, $this->authenticate_with_app_password( $user, $password ) );
	}

	public function test_a_super_admin_with_the_agent_role_cannot_connect(): void {
		$this->assertFalse( $this->can_connect() );
	}

	public function test_a_user_whose_map_cannot_be_read_is_locked_out_of_sign_in_admin_and_rest(): void {
		$user = $this->unreadable_map_user();

		$this->assertInstanceOf( WP_Error::class, wp_authenticate( $user->user_login, self::PASSWORD ) );

		wp_set_current_user( $user->ID );
		$refusal = $this->admin_refusal();
		$this->assertIsArray( $refusal, 'wp-admin is refused.' );
		$this->assertSame( 403, $refusal['response'] ?? null );
		$this->assertSame( self::REFUSED_CODE, $this->request( 'GET', '/wp/v2/users/me' )->get_data()['code'] ?? null );
	}

	public function test_a_user_whose_map_cannot_be_read_gets_no_application_password_identity(): void {
		$user             = $this->unreadable_map_user();
		list( $password ) = $this->app_password_for( $user->ID, 'Unreadable' );

		$this->assertSame( 0, $this->authenticate_with_app_password( $user, $password ) );
		$this->assertFalse( $this->can_connect() );
	}

	public function test_a_super_admin_whose_map_cannot_be_read_keeps_its_cookie_session(): void {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		update_user_meta( $id, $GLOBALS['wpdb']->base_prefix . '2_capabilities', 'not a serialized map' );
		clean_user_cache( $id );
		wp_set_current_user( $id );

		$this->assertNull( $this->admin_refusal() );
		$this->assertSame( 200, $this->request( 'GET', '/wp/v2/users/me' )->get_status() );
	}

	public function test_a_plain_administrator_is_unaffected_on_the_network(): void {
		$admin            = $this->plain_administrator();
		list( $password ) = $this->app_password_for( $admin->ID, 'Admin' );

		$this->assertInstanceOf( WP_User::class, wp_authenticate( $admin->user_login, self::PASSWORD ) );
		$this->assertSame( $admin->ID, $this->authenticate_with_app_password( $admin, $password ), 'Its application password still works.' );

		wp_set_current_user( $admin->ID );
		$this->assertSame( 200, $this->request( 'GET', '/wp/v2/users/me' )->get_status() );
		$this->assertNull( $this->admin_refusal() );
	}

	public function test_a_plain_administrator_is_unaffected_on_a_single_site(): void {
		Agents::set_network_for_tests( false );
		$admin            = $this->plain_administrator();
		list( $password ) = $this->app_password_for( $admin->ID, 'Admin' );

		$this->assertSame( $admin->ID, $this->authenticate_with_app_password( $admin, $password ) );
		wp_set_current_user( $admin->ID );
		$this->assertSame( 200, $this->request( 'GET', '/wp/v2/users/me' )->get_status() );
	}
}
