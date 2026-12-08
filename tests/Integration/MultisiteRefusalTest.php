<?php
/**
 * Nothing connects to Steadhand on a multisite network (SPEC D13): the transport gate, every ability, the administrator's
 * undo, and the notice. The single-site controls show that the same agent connects when the network is not faked.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\UndoEntry;
use Steadhand\Agents;
use Steadhand\Log\DbLogger;
use Steadhand\Pipeline\Pipeline;
use Steadhand\Plugin;
use Steadhand\Requirements;
use Steadhand\Server;
use Steadhand\Abilities\GetSiteInfo;
use WP_Error;

/**
 * Nothing connects to Steadhand on a multisite network: transport gate, every ability, the administrator undo and the notice, with single-site controls.
 */
final class MultisiteRefusalTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		// The fixtures write the agent role, which AgentRoleGrants refuses unless a super admin is acting.
		$this->act_as_super_admin();
	}

	private const NETWORK_MESSAGE = 'Steadhand does not run on a multisite network.';

	protected function tearDown(): void {
		Agents::set_network_for_tests( null );
		parent::tearDown();
	}

	private function pipeline(): Pipeline {
		return new Pipeline( new DbLogger() );
	}

	private function server(): Server {
		return new Server( ( new Plugin() )->registry() );
	}

	public function test_the_transport_gate_refuses_a_valid_agent_on_a_network(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( $this->make_agent() );

		$this->assertFalse( $this->server()->can_connect() );
	}

	public function test_the_transport_gate_refuses_every_user_on_a_network(): void {
		Agents::set_network_for_tests( true );

		$this->assertFalse( $this->server()->can_connect(), 'No user, before any other check.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse( $this->server()->can_connect(), 'An administrator is refused too.' );
	}

	public function test_the_endpoint_serves_no_valid_agent_on_a_network(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( $this->make_agent() );

		$response = $this->mcp( 'tools/list' );
		$this->assertContains( $response->get_status(), array( 401, 403 ), 'A valid agent gets no Steadhand session on a network.' );
	}

	public function test_every_ability_is_refused_on_a_network_for_a_valid_agent_before_any_other_check(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( $this->make_agent() );

		$pipeline  = $this->pipeline();
		$abilities = ( new \Steadhand\Abilities\Registry( $pipeline ) )->abilities();
		$this->assertNotEmpty( $abilities );

		foreach ( $abilities as $ability ) {
			$result = $pipeline->authorize( $ability, array() );
			$this->assertInstanceOf( WP_Error::class, $result, $ability->name() );
			$this->assertSame( 'steadhand_forbidden', $result->get_error_code(), $ability->name() );
			$this->assertSame( self::NETWORK_MESSAGE, $result->get_error_message(), $ability->name() );
		}
	}

	public function test_every_ability_is_refused_on_a_network_for_a_user_who_is_not_signed_in(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( 0 );

		$pipeline = $this->pipeline();
		$result   = $pipeline->authorize( new GetSiteInfo(), array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( self::NETWORK_MESSAGE, $result->get_error_message() );
	}

	public function test_a_call_run_on_a_network_is_refused_and_nothing_is_returned(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( $this->make_agent() );

		$result = $this->pipeline()->run( new GetSiteInfo(), array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'steadhand_forbidden', $result->get_error_code() );
		$this->assertSame( self::NETWORK_MESSAGE, $result->get_error_message() );
	}

	public function test_the_administrators_undo_is_refused_on_a_network(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$result = $this->pipeline()->run_admin( new UndoEntry( new DbLogger() ), array( 'id' => 1 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'steadhand_forbidden', $result->get_error_code() );
		$this->assertSame( self::NETWORK_MESSAGE, $result->get_error_message() );
	}

	public function test_the_notice_says_agent_credentials_are_refused_everywhere_when_steadhand_is_network_active(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( STEADHAND_FILE ) => time() ) );

		ob_start();
		Requirements::render_network_notice();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Steadhand does not run on a multisite network', $html );
		$this->assertStringContainsString( 'agent credentials are refused on every site of the network', $html );
	}

	public function test_the_notice_says_agent_credentials_are_refused_only_where_steadhand_is_active_when_it_is_not_network_active(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_site_option( 'active_sitewide_plugins' );

		ob_start();
		Requirements::render_network_notice();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Steadhand does not run on a multisite network', $html );
		$this->assertStringContainsString( 'Agent credentials are refused only on sites where Steadhand is active', $html );
		$this->assertStringContainsString( 'Network-activate Steadhand, or revoke the agents', $html );
		$this->assertStringNotContainsString( 'on every site of the network', $html );
	}

	public function test_network_active_is_read_from_the_site_option_on_any_install(): void {
		delete_site_option( 'active_sitewide_plugins' );
		$this->assertFalse( Requirements::active_network_wide() );

		update_site_option( 'active_sitewide_plugins', array( plugin_basename( STEADHAND_FILE ) => time() ) );
		$this->assertTrue( Requirements::active_network_wide() );
	}

	public function test_the_notice_is_not_shown_to_a_user_who_cannot_manage_options(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		ob_start();
		Requirements::render_network_notice();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_the_notice_is_not_shown_on_a_single_site(): void {
		Agents::set_network_for_tests( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		Requirements::render_network_notice();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_control_an_agent_connects_on_a_single_site(): void {
		Agents::set_network_for_tests( false );
		wp_set_current_user( $this->make_agent() );

		$this->assertTrue( $this->server()->can_connect() );
	}

	public function test_control_an_agent_is_authorized_for_a_read_on_a_single_site(): void {
		Agents::set_network_for_tests( false );
		wp_set_current_user( $this->make_agent() );

		$this->assertTrue( $this->pipeline()->authorize( new GetSiteInfo(), array() ) );
	}

	public function test_control_an_administrator_is_not_an_agent_on_a_single_site(): void {
		Agents::set_network_for_tests( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertFalse( $this->server()->can_connect() );
	}

	/**
	 * The undo is refused on a network before its input is checked, and before any log row is written (SPEC D13). An input that
	 * would be refused on a single site gets the network refusal here, and the log gains no row.
	 */
	public function test_the_undo_is_refused_on_a_network_before_its_input_is_checked_and_writes_no_row(): void {
		Agents::set_network_for_tests( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		global $wpdb;
		$table  = \Steadhand\Log\Schema::table();
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed table name in a test.

		$result = $this->pipeline()->run_admin( new UndoEntry( new DbLogger() ), array( 'id' => 'not-a-number' ) );

		$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed table name in a test.

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( self::NETWORK_MESSAGE, $result->get_error_message(), 'The network refusal comes before the input check.' );
		$this->assertSame( $before, $after, 'A refused undo on a network writes no log row.' );
	}
}
