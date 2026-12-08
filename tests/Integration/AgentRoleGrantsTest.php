<?php
/**
 * Tests that only a super admin may grant the agent role on a network (AgentRoleGrants, SPEC §4.1, D13).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Agents;
use Steadhand\Roles;
use WP_User;

/**
 * The network is faked with Agents::set_network_for_tests(). A site administrator here is a role without delete_users:
 * on a single site, is_super_admin() reads that capability, so an administrator role would count as a super admin.
 * The real-network cases are skipped unless is_multisite(), since they need a second site and a real super admin list.
 */
final class AgentRoleGrantsTest extends TestCase {

	private const SITE_ADMIN = 'steadhand_test_site_admin';

	protected function setUp(): void {
		parent::setUp();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		Agents::set_network_for_tests( true );

		add_role(
			self::SITE_ADMIN,
			'Site administrator (test)',
			array(
				'read'           => true,
				'edit_posts'     => true,
				'manage_options' => true,
				'list_users'     => true,
				'edit_users'     => true,
				'create_users'   => true,
				'promote_users'  => true,
			)
		);
	}

	protected function tearDown(): void {
		remove_role( self::SITE_ADMIN );
		parent::tearDown();
	}

	/**
	 * A user with the site administrator role. It is not a super admin.
	 */
	private function site_administrator(): WP_User {
		return new WP_User( self::factory()->user->create( array( 'role' => self::SITE_ADMIN ) ) );
	}

	/**
	 * A subscriber to be given the agent role.
	 */
	private function subscriber(): WP_User {
		return new WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
	}

	/**
	 * An agent, granted by a super admin.
	 */
	private function agent_granted_by_super_admin(): WP_User {
		$this->act_as_super_admin();
		$user = $this->subscriber();
		$user->add_role( Roles::ROLE );

		return new WP_User( $user->ID );
	}

	/**
	 * The roles a user holds now, read fresh from the database.
	 *
	 * @param int $user_id User ID.
	 * @return array<int, string>
	 */
	private function roles_of( int $user_id ): array {
		clean_user_cache( $user_id );

		return ( new WP_User( $user_id ) )->roles;
	}

	/**
	 * The role keys in a user's capability map for one site, read straight from user meta. WP_User::roles is not used here:
	 * it drops a role the site does not define, and the agent role is installed on the main site only.
	 *
	 * @param int $blog_id Site ID.
	 * @param int $user_id User ID.
	 * @return array<int, string>
	 */
	private function roles_on_site( int $blog_id, int $user_id ): array {
		global $wpdb;

		clean_user_cache( $user_id );
		$map = get_user_meta( $user_id, $wpdb->get_blog_prefix( $blog_id ) . 'capabilities', true );

		return is_array( $map ) ? array_map( 'strval', array_keys( $map ) ) : array();
	}

	/**
	 * Sends a REST role change to a user as the current user.
	 *
	 * @param int           $user_id User to change.
	 * @param array<string> $roles   Roles to set.
	 */
	private function rest_set_roles( int $user_id, array $roles ): \WP_REST_Response {
		return $this->rest( 'POST', '/wp/v2/users/' . $user_id, array( 'roles' => $roles ) );
	}

	public function test_a_site_administrator_does_not_see_the_agent_role_in_editable_roles(): void {
		wp_set_current_user( $this->site_administrator()->ID );

		$this->assertArrayNotHasKey( Roles::ROLE, get_editable_roles() );
	}

	public function test_a_super_admin_sees_the_agent_role_in_editable_roles(): void {
		$this->act_as_super_admin();

		$this->assertArrayHasKey( Roles::ROLE, get_editable_roles() );
	}

	public function test_a_site_administrator_cannot_grant_the_agent_role_through_rest(): void {
		$target = $this->subscriber();
		wp_set_current_user( $this->site_administrator()->ID );

		$response = $this->rest_set_roles( $target->ID, array( Roles::ROLE ) );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertSame( 'rest_user_invalid_role', $this->body( $response )['code'] );
		$this->assertNotContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}

	public function test_a_site_administrator_can_still_grant_another_role_through_rest(): void {
		$target = $this->subscriber();
		wp_set_current_user( $this->site_administrator()->ID );

		$response = $this->rest_set_roles( $target->ID, array( 'author' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'author', $this->roles_of( $target->ID ) );
	}

	public function test_a_super_admin_can_grant_the_agent_role_through_rest(): void {
		$target = $this->subscriber();
		$this->act_as_super_admin();

		$response = $this->rest_set_roles( $target->ID, array( Roles::ROLE ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}

	public function test_a_site_administrator_cannot_grant_the_agent_role_with_add_role(): void {
		$target = $this->subscriber();
		wp_set_current_user( $this->site_administrator()->ID );

		$target->add_role( Roles::ROLE );

		$this->assertNotContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}

	public function test_a_site_administrator_cannot_grant_the_agent_role_with_set_role(): void {
		$target = $this->subscriber();
		wp_set_current_user( $this->site_administrator()->ID );

		$target->set_role( Roles::ROLE );

		$this->assertNotContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}

	public function test_a_super_admin_can_grant_the_agent_role_with_add_role(): void {
		$target = $this->subscriber();
		$this->act_as_super_admin();

		$target->add_role( Roles::ROLE );

		$this->assertContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}

	public function test_a_super_admin_can_grant_the_agent_role_with_set_role(): void {
		$target = $this->subscriber();
		$this->act_as_super_admin();

		$target->set_role( Roles::ROLE );

		$this->assertContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}

	public function test_with_no_acting_user_the_agent_role_is_not_granted(): void {
		$target = $this->subscriber();
		wp_set_current_user( 0 );

		$target->add_role( Roles::ROLE );

		$this->assertNotContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}

	public function test_an_existing_agent_keeps_its_role_on_an_unrelated_role_change_by_a_site_administrator(): void {
		$agent = $this->agent_granted_by_super_admin();
		wp_set_current_user( $this->site_administrator()->ID );

		$agent->add_role( 'author' );

		$roles = $this->roles_of( $agent->ID );
		$this->assertContains( Roles::ROLE, $roles, 'An agent already granted keeps the agent role.' );
		$this->assertContains( 'author', $roles );
	}

	public function test_an_existing_agent_keeps_its_role_on_an_unrelated_role_change_by_a_super_admin(): void {
		$agent = $this->agent_granted_by_super_admin();
		$this->act_as_super_admin();

		$agent->add_role( 'author' );

		$this->assertContains( Roles::ROLE, $this->roles_of( $agent->ID ) );
	}

	public function test_control_on_a_single_site_a_site_administrator_sees_and_grants_the_agent_role(): void {
		Agents::set_network_for_tests( false );
		$target = $this->subscriber();
		wp_set_current_user( $this->site_administrator()->ID );

		$this->assertArrayHasKey( Roles::ROLE, get_editable_roles() );

		$target->add_role( Roles::ROLE );

		$this->assertContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}

	public function test_on_a_real_network_a_site_administrator_cannot_add_the_agent_role_on_another_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'This case needs a real multisite network.' );
		}
		$blog   = self::factory()->blog->create();
		$target = $this->subscriber();
		wp_set_current_user( $this->site_administrator()->ID );

		add_user_to_blog( $blog, $target->ID, Roles::ROLE );

		$this->assertNotContains( Roles::ROLE, $this->roles_on_site( $blog, $target->ID ) );
	}

	public function test_on_a_real_network_a_super_admin_can_add_the_agent_role_to_another_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'This case needs a real multisite network.' );
		}
		$blog   = self::factory()->blog->create();
		$target = $this->subscriber();
		$this->act_as_super_admin();

		add_user_to_blog( $blog, $target->ID, Roles::ROLE );

		$this->assertContains( Roles::ROLE, $this->roles_on_site( $blog, $target->ID ) );
	}

	public function test_on_a_real_network_with_no_acting_user_the_agent_role_is_not_added_by_add_existing_user_to_blog(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'This case needs a real multisite network.' );
		}
		$target = $this->subscriber();
		wp_set_current_user( 0 );

		add_existing_user_to_blog(
			array(
				'user_id' => $target->ID,
				'role'    => Roles::ROLE,
			)
		);

		$this->assertNotContains( Roles::ROLE, $this->roles_of( $target->ID ) );
	}
}
