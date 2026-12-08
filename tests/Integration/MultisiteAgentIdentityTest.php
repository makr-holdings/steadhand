<?php
/**
 * Agent identity across a multisite network: the roles are read from every site's capability map (SPEC §4.1, D13).
 *
 * The suite runs on a single site. The network is faked with Agents::set_network_for_tests(), and the other sites' roles
 * are written as the capability maps core would keep for them: user meta {base_prefix}{N}_capabilities.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Agents;
use Steadhand\Roles;
use WP_User;

/**
 * Agent identity on a multisite network: roles read from every site, mixed and super-admin cases, fail-closed maps and the single-site read guard.
 */
final class MultisiteAgentIdentityTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		// The fixtures write the agent role, which AgentRoleGrants refuses unless a super admin is acting.
		$this->act_as_super_admin();
	}

	/**
	 * Creates a user with no role on this site, and writes the given capability map for site $site.
	 *
	 * @param int                 $site Site ID (2 and up writes {base_prefix}{site}_capabilities).
	 * @param array<string, bool> $map  The capability map core would store for that site.
	 * @return WP_User
	 */
	private function user_with_map( int $site, array $map ): WP_User {
		global $wpdb;

		$id = self::factory()->user->create( array( 'role' => '' ) );
		update_user_meta( $id, $wpdb->base_prefix . $site . '_capabilities', $map );
		clean_user_cache( $id );

		return new WP_User( $id );
	}

	/**
	 * An agent whose agent role is on site 2 only: no role on this site.
	 */
	private function agent_elsewhere(): WP_User {
		return $this->user_with_map( 2, array( Roles::ROLE => true ) );
	}

	/**
	 * A super admin that also holds the agent role here. On a single site the administrator role gives delete_users, which is
	 * what is_super_admin() reads; on a real network the user is added to the super admin list.
	 */
	private function super_admin_with_agent_role(): WP_User {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}

		$user = new WP_User( $id );
		$user->add_role( Roles::ROLE );

		return new WP_User( $id );
	}

	public function test_the_agent_role_on_another_site_makes_a_pure_agent_on_the_network(): void {
		Agents::set_network_for_tests( true );
		$user = $this->agent_elsewhere();

		$this->assertTrue( Agents::is_agent( $user ), 'The agent role on any site of the network makes the user an agent.' );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
	}

	public function test_the_same_user_is_not_an_agent_on_a_single_site(): void {
		Agents::set_network_for_tests( false );
		$user = $this->agent_elsewhere();

		$this->assertFalse( Agents::is_agent( $user ), 'On a single site only the current site\'s roles count, as before.' );
		$this->assertFalse( Agents::holds_agent_role( $user ) );
		$this->assertFalse( Agents::is_locked_agent( $user ) );
	}

	public function test_an_agent_on_this_site_is_an_agent_on_the_network(): void {
		Agents::set_network_for_tests( true );
		$user = new WP_User( self::factory()->user->create( array( 'role' => Roles::ROLE ) ) );

		$this->assertTrue( Agents::is_agent( $user ) );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
	}

	public function test_a_role_on_another_site_is_not_an_agent_but_is_still_locked_on_the_network(): void {
		Agents::set_network_for_tests( true );
		$user = $this->agent_elsewhere();
		update_user_meta( $user->ID, $GLOBALS['wpdb']->base_prefix . '3_capabilities', array( 'editor' => true ) );
		clean_user_cache( $user->ID );

		$this->assertFalse( Agents::is_agent( $user ), 'Connection is refused for an agent with another role on some site.' );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
		$this->assertTrue( Agents::is_locked_agent( $user ), 'Lockdown treats every non-super-admin holder as an agent.' );
	}

	public function test_a_plain_capability_on_another_site_is_not_an_agent_but_is_locked(): void {
		Agents::set_network_for_tests( true );
		$user = $this->user_with_map(
			2,
			array(
				Roles::ROLE => true,
				'read'      => true,
			)
		);

		$this->assertFalse( Agents::is_agent( $user ), 'Connection: any truthy key that is not a steadhand_* capability counts.' );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
		$this->assertTrue( Agents::is_locked_agent( $user ), 'Lockdown: a plain capability does not unlock the user.' );
	}

	public function test_an_agent_key_with_a_false_value_on_another_site_is_held_and_locked(): void {
		Agents::set_network_for_tests( true );
		$user = $this->user_with_map( 2, array( Roles::ROLE => false ) );

		$this->assertTrue( Agents::holds_agent_role( $user ), 'Core treats a key that is a role name as a role, whatever its value.' );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
		$this->assertTrue( Agents::is_agent( $user ), 'The strict reading counts the key whatever its value; Server::can_connect() still refuses on a network.' );
	}

	public function test_steadhand_capabilities_on_another_site_do_not_make_an_agent_mixed(): void {
		Agents::set_network_for_tests( true );
		$user = $this->user_with_map(
			2,
			array(
				Roles::ROLE         => true,
				'steadhand_publish' => true,
				'steadhand_connect' => true,
			)
		);

		$this->assertTrue( Agents::is_agent( $user ) );
	}

	public function test_a_falsy_non_agent_key_on_another_site_is_not_a_role(): void {
		Agents::set_network_for_tests( true );
		$user = $this->user_with_map(
			2,
			array(
				Roles::ROLE => true,
				'editor'    => false,
			)
		);

		$this->assertTrue( Agents::is_agent( $user ) );
	}

	public function test_a_super_admin_holding_the_agent_role_is_never_a_pure_agent(): void {
		Agents::set_network_for_tests( true );
		$user = $this->super_admin_with_agent_role();

		$this->assertTrue( is_super_admin( $user->ID ), 'The fixture is a super admin.' );
		$this->assertFalse( Agents::is_agent( $user ) );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
		$this->assertFalse( Agents::is_locked_agent( $user ) );
	}

	public function test_a_super_admin_holding_the_agent_role_on_another_site_is_not_a_pure_agent(): void {
		Agents::set_network_for_tests( true );
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		update_user_meta( $id, $GLOBALS['wpdb']->base_prefix . '2_capabilities', array( Roles::ROLE => true ) );
		clean_user_cache( $id );
		$user = new WP_User( $id );

		$this->assertFalse( Agents::is_agent( $user ) );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
	}

	public function test_a_corrupt_capability_map_is_held_and_is_not_an_agent(): void {
		Agents::set_network_for_tests( true );
		$id = self::factory()->user->create( array( 'role' => '' ) );
		update_user_meta( $id, $GLOBALS['wpdb']->base_prefix . '2_capabilities', 'not a serialized map' );
		clean_user_cache( $id );
		$user = new WP_User( $id );

		$this->assertFalse( Agents::is_agent( $user ), 'Connection refuses a user whose maps cannot be read.' );
		$this->assertTrue( Agents::holds_agent_role( $user ), 'Fail closed: the agent role is assumed.' );
		$this->assertTrue( Agents::is_locked_agent( $user ), 'Lockdown blocks a user whose maps cannot be read.' );
	}

	public function test_a_corrupt_map_on_a_super_admin_is_held_but_not_locked(): void {
		Agents::set_network_for_tests( true );
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		update_user_meta( $id, $GLOBALS['wpdb']->base_prefix . '2_capabilities', 'not a serialized map' );
		clean_user_cache( $id );
		$user = new WP_User( $id );

		$this->assertFalse( Agents::is_agent( $user ) );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
		$this->assertFalse( Agents::is_locked_agent( $user ), 'A super admin is never locked out of wp-admin by the rules for agents.' );
	}

	public function test_a_plain_administrator_is_not_an_agent_anywhere_on_the_network(): void {
		Agents::set_network_for_tests( true );
		$user = new WP_User( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( Agents::is_agent( $user ) );
		$this->assertFalse( Agents::holds_agent_role( $user ) );
		$this->assertFalse( Agents::is_locked_agent( $user ) );
	}

	public function test_a_missing_user_is_never_an_agent(): void {
		Agents::set_network_for_tests( true );
		$ghost = new WP_User( 0 );

		$this->assertFalse( Agents::is_agent( $ghost ) );
		$this->assertFalse( Agents::holds_agent_role( $ghost ) );
		$this->assertFalse( Agents::is_locked_agent( $ghost ) );
	}

	/**
	 * Performance guard: on a single site the checks make no user meta read, so the answers cost nothing beyond the user object.
	 */
	public function test_on_a_single_site_the_checks_make_no_extra_meta_read(): void {
		Agents::set_network_for_tests( false );
		$user  = new WP_User( self::factory()->user->create( array( 'role' => Roles::ROLE ) ) );
		$reads = 0;
		$count = static function ( $value ) use ( &$reads ) {
			++$reads;
			return $value;
		};
		add_filter( 'get_user_metadata', $count, 1 );

		try {
			Agents::is_agent( $user );
			Agents::holds_agent_role( $user );
			Agents::is_locked_agent( $user );
		} finally {
			remove_filter( 'get_user_metadata', $count, 1 );
		}

		$this->assertSame( 0, $reads, 'A single-site check must not read user meta.' );
	}

	/**
	 * The network check reads the user meta cache, not one query per site: it is a handful of get_user_meta() calls.
	 */
	public function test_on_a_network_the_check_reads_user_meta_and_no_other_site(): void {
		Agents::set_network_for_tests( true );
		$user  = $this->agent_elsewhere();
		$reads = 0;
		$count = static function ( $value ) use ( &$reads ) {
			++$reads;
			return $value;
		};
		add_filter( 'get_user_metadata', $count, 1 );

		try {
			Agents::is_agent( $user );
		} finally {
			remove_filter( 'get_user_metadata', $count, 1 );
		}

		$this->assertGreaterThan( 0, $reads, 'The network check reads the capability maps from user meta.' );
		$this->assertLessThanOrEqual( 5, $reads, 'A fixed handful of cached reads, not one query per site.' );
	}

	/**
	 * The seam is a no-op unless STEADHAND_TESTING is true: the private store is never reached with testing off.
	 */
	public function test_the_network_seam_stores_nothing_when_testing_is_off(): void {
		Agents::set_network_for_tests( null );
		$store = new \ReflectionMethod( Agents::class, 'store_test_network' );
		$store->invoke( null, false, true );

		$this->assertSame( is_multisite(), Agents::is_network(), 'Without testing the network is what WordPress reports.' );
	}

	/**
	 * The seam takes effect when testing is on, which is the case in this suite (tests/bootstrap.php defines STEADHAND_TESTING).
	 */
	public function test_the_network_seam_takes_effect_when_testing_is_on(): void {
		$this->assertTrue( defined( 'STEADHAND_TESTING' ) && true === STEADHAND_TESTING );
		Agents::set_network_for_tests( true );

		$this->assertTrue( Agents::is_network() );
	}
}
