<?php
/**
 * Agent identity on a real multisite network: the roles on another site are read from that site's capability map, with no
 * switch_to_blog() in the check. Every test skips unless the suite runs as a network (WP_MULTISITE=1).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Agents;
use Steadhand\Lockdown;
use Steadhand\Roles;
use WP_User;

/**
 * Covers the network rules without a fake: a real second site, where the agent role is not defined.
 */
final class MultisiteRealNetworkTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		// The fixtures write the agent role, which AgentRoleGrants refuses unless a super admin is acting.
		$this->act_as_super_admin();
	}

	/**
	 * Skips the test unless the suite runs as a network.
	 */
	private function require_network(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a real multisite network (WP_MULTISITE=1).' );
		}
	}

	/**
	 * An agent on the main site, and a subscriber on a second site where the agent role is not defined.
	 *
	 * @return array{0: WP_User, 1: int} The user, and the second site's ID.
	 */
	private function agent_with_a_site_without_the_role(): array {
		$user    = new WP_User( self::factory()->user->create( array( 'role' => Roles::ROLE ) ) );
		$blog_id = self::factory()->blog->create();
		add_user_to_blog( $blog_id, $user->ID, 'subscriber' );

		return array( $user, $blog_id );
	}

	public function test_an_agent_role_on_the_main_site_locks_the_user_on_a_site_where_the_role_is_not_defined(): void {
		$this->require_network();
		list( $user, $blog_id ) = $this->agent_with_a_site_without_the_role();

		switch_to_blog( $blog_id );
		try {
			$here = new WP_User( $user->ID );
			$this->assertFalse( wp_roles()->is_role( Roles::ROLE ), 'Fixture: the agent role is not defined on this site.' );
			$this->assertSame( array( 'subscriber' ), array_values( (array) $here->roles ) );
			$this->assertFalse( Agents::is_agent( $here ) );
			$this->assertTrue( Agents::holds_agent_role( $here ) );
			$this->assertTrue( Agents::is_locked_agent( $here ) );
		} finally {
			restore_current_blog();
		}
	}

	public function test_the_locked_agent_is_refused_its_password_on_the_other_site(): void {
		$this->require_network();
		list( $user, $blog_id ) = $this->agent_with_a_site_without_the_role();
		wp_set_password( 'network-real-password', $user->ID );

		switch_to_blog( $blog_id );
		try {
			$result = wp_authenticate( $user->user_login, 'network-real-password' );
		} finally {
			restore_current_blog();
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'steadhand_agent_login_blocked', $result->get_error_code() );
	}

	public function test_a_subscriber_on_a_network_is_not_locked(): void {
		$this->require_network();
		$user    = new WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$blog_id = self::factory()->blog->create();
		add_user_to_blog( $blog_id, $user->ID, 'subscriber' );

		switch_to_blog( $blog_id );
		try {
			$this->assertFalse( Agents::is_locked_agent( new WP_User( $user->ID ) ) );
			$this->assertFalse( Agents::holds_agent_role( new WP_User( $user->ID ) ) );
		} finally {
			restore_current_blog();
		}
	}

	public function test_the_lockdown_block_for_wp_admin_applies_on_the_other_site(): void {
		$this->require_network();
		list( $user, $blog_id ) = $this->agent_with_a_site_without_the_role();

		switch_to_blog( $blog_id );
		try {
			wp_set_current_user( $user->ID );
			$refused = false;
			$handler = static function () use ( &$refused ): void {
				$refused = true;
				throw new \WPDieException( 'wp_die reached' );
			};
			$wrapper = static fn () => $handler;
			add_filter( 'wp_die_handler', $wrapper, PHP_INT_MAX );
			try {
				( new Lockdown() )->block_agents_in_admin();
			} catch ( \WPDieException ) {
				$refused = true;
			} finally {
				remove_filter( 'wp_die_handler', $wrapper, PHP_INT_MAX );
			}
			$this->assertTrue( $refused, 'wp-admin is refused for the locked agent on the other site.' );
		} finally {
			restore_current_blog();
		}
	}
}
