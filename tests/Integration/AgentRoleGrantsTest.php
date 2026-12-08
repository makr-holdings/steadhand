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

	/**
	 * The key of site 2's capability map, as core writes it.
	 */
	private function map_key(): string {
		global $wpdb;

		return $wpdb->base_prefix . '2_capabilities';
	}

	/**
	 * A subscriber whose site 2 capability map is seeded by a super admin, who then stops being the acting user.
	 *
	 * @param array<string, bool> $map The map to seed.
	 */
	private function subscriber_with_map( array $map ): WP_User {
		$this->act_as_super_admin();
		$user = $this->subscriber();
		update_user_meta( $user->ID, $this->map_key(), $map );

		return $user;
	}

	/**
	 * What the database holds under the site 2 map key, read with a query. MySQL matches the key without regard to case or
	 * trailing spaces, so a write under a variant of the key lands on this row.
	 *
	 * @param int $user_id User ID.
	 * @return mixed The stored value, or null when there is no row.
	 */
	private function stored_map( int $user_id ): mixed {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: reads the stored row itself, with the database's key match, so no cache can hide a write.
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s",
				$user_id,
				$this->map_key()
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return null === $value ? null : maybe_unserialize( $value );
	}

	public function test_a_site_administrator_cannot_grant_the_agent_role_under_an_upper_case_capability_key(): void {
		global $wpdb;
		$user = $this->subscriber_with_map( array( 'subscriber' => true ) );
		wp_set_current_user( $this->site_administrator()->ID );

		update_user_meta(
			$user->ID,
			strtoupper( $this->map_key() ),
			array(
				'subscriber' => true,
				Roles::ROLE  => true,
			)
		);

		$map = $this->stored_map( $user->ID );
		$this->assertIsArray( $map );
		$this->assertArrayNotHasKey( Roles::ROLE, $map, 'The key ' . $wpdb->base_prefix . '2_capabilities in any case is the same row.' );
	}

	public function test_a_site_administrator_cannot_grant_the_agent_role_under_a_key_with_a_trailing_space(): void {
		$user = $this->subscriber_with_map( array( 'subscriber' => true ) );
		wp_set_current_user( $this->site_administrator()->ID );

		update_user_meta(
			$user->ID,
			$this->map_key() . ' ',
			array(
				'subscriber' => true,
				Roles::ROLE  => true,
			)
		);

		$map = $this->stored_map( $user->ID );
		$this->assertIsArray( $map );
		$this->assertArrayNotHasKey( Roles::ROLE, $map );
	}

	public function test_a_site_administrator_cannot_add_the_agent_role_to_a_user_who_has_a_map_with_add_user_meta(): void {
		$user = $this->subscriber_with_map( array( 'subscriber' => true ) );
		wp_set_current_user( $this->site_administrator()->ID );

		$result = add_user_meta( $user->ID, $this->map_key(), array( Roles::ROLE => true ) );

		$this->assertFalse( $result, 'The add is refused.' );
		$this->assertSame( array( 'subscriber' => true ), $this->stored_map( $user->ID ), 'The existing map is unchanged.' );
	}

	public function test_a_site_administrator_cannot_write_a_capability_map_that_is_not_an_array(): void {
		$user = $this->subscriber_with_map( array( 'subscriber' => true ) );
		wp_set_current_user( $this->site_administrator()->ID );

		$object                = new \stdClass();
		$object->{Roles::ROLE} = true;
		$values                = array(
			'a serialized string' => 'a:1:{s:15:"steadhand_agent";b:1;}',
			'a JSON string'       => '{"steadhand_agent":true}',
			'an object'           => $object,
		);

		foreach ( $values as $label => $value ) {
			$this->assertFalse( update_user_meta( $user->ID, $this->map_key(), $value ), "The write of $label is refused." );
			$this->assertSame( array( 'subscriber' => true ), $this->stored_map( $user->ID ), "The stored map is unchanged after $label." );
		}
	}

	public function test_a_site_administrator_can_write_a_capability_map_without_the_agent_role(): void {
		$user = $this->subscriber_with_map( array( 'subscriber' => true ) );
		wp_set_current_user( $this->site_administrator()->ID );

		$this->assertTrue(
			update_user_meta(
				$user->ID,
				$this->map_key(),
				array(
					'subscriber' => true,
					'author'     => true,
				)
			)
		);
		$this->assertSame(
			array(
				'subscriber' => true,
				'author'     => true,
			),
			$this->stored_map( $user->ID )
		);
	}

	public function test_a_super_admin_is_not_stopped_from_writing_a_capability_map_that_is_not_an_array(): void {
		$user = $this->subscriber_with_map( array( 'subscriber' => true ) );
		$this->act_as_super_admin();

		$this->assertNotFalse( update_user_meta( $user->ID, $this->map_key(), 'a:1:{s:10:"subscriber";b:1;}' ) );
	}

	public function test_a_site_administrator_writing_only_the_agent_role_is_refused_and_the_map_is_not_rewritten(): void {
		$user = $this->subscriber_with_map( array( 'subscriber' => true ) );
		wp_set_current_user( $this->site_administrator()->ID );

		$this->assertFalse(
			update_user_meta(
				$user->ID,
				$this->map_key(),
				array(
					'subscriber' => true,
					Roles::ROLE  => true,
				)
			)
		);
		$this->assertSame( array( 'subscriber' => true ), $this->stored_map( $user->ID ) );
	}

	public function test_a_site_administrator_can_remove_the_agent_role_from_a_user_of_the_site(): void {
		$agent = $this->agent_granted_by_super_admin();
		wp_set_current_user( $this->site_administrator()->ID );

		$agent->remove_role( Roles::ROLE );

		$this->assertNotContains( Roles::ROLE, $this->roles_of( $agent->ID ) );
	}

	public function test_on_a_single_site_a_write_of_another_meta_key_and_of_a_capability_map_passes_untouched(): void {
		Agents::set_network_for_tests( false );
		$user = $this->subscriber();
		wp_set_current_user( $this->site_administrator()->ID );

		$checks  = 0;
		$counter = static function ( $allcaps ) use ( &$checks ) {
			++$checks;

			return $allcaps;
		};
		add_filter( 'user_has_cap', $counter, 0, 4 );
		try {
			// A new row returns its meta ID, so the check is that the write was not refused.
			$this->assertNotFalse( update_user_meta( $user->ID, 'nickname', 'Rick' ) );
			$this->assertNotFalse(
				update_user_meta(
					$user->ID,
					$this->map_key(),
					array(
						'subscriber' => true,
						Roles::ROLE  => true,
					)
				)
			);
		} finally {
			remove_filter( 'user_has_cap', $counter, 0 );
		}

		$this->assertSame( 0, $checks, 'The guard makes no capability check on a single site, so it makes no is_super_admin() call.' );
		$this->assertSame(
			array(
				'subscriber' => true,
				Roles::ROLE  => true,
			),
			$this->stored_map( $user->ID )
		);
	}
}
