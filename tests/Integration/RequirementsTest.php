<?php
/**
 * Missing dependencies: notice only, never fatal, nothing else registered.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Lockdown;
use Steadhand\Plugin;
use Steadhand\Requirements;
use WP\MCP\Core\McpAdapter;

/**
 * Covers SPEC §13.1 item 1, and the MCP Adapter minimum (SPEC §3.1).
 */
final class RequirementsTest extends TestCase {

	public function test_detects_both_dependencies_in_the_test_environment(): void {
		$this->assertTrue( Requirements::detect()->are_met() );
	}

	public function test_adapter_version_is_the_installed_adapter_version(): void {
		$this->assertSame( McpAdapter::VERSION, Requirements::adapter_version() );
	}

	/**
	 * An adapter at or above the minimum meets the requirement, and reports nothing missing.
	 *
	 * @dataProvider met_adapter_versions
	 *
	 * @param string $version The MCP Adapter version.
	 */
	public function test_adapter_at_or_above_the_minimum_is_met( string $version ): void {
		$requirements = new Requirements( true, true, $version );

		$this->assertTrue( $requirements->are_met(), "MCP Adapter $version must meet the minimum." );
		$this->assertSame( array(), $requirements->missing() );
	}

	public static function met_adapter_versions(): array {
		return array(
			'exactly the minimum'  => array( '0.7.2' ),
			'a patch above'        => array( '0.7.3' ),
			'a minor above'        => array( '0.8.0' ),
			'a major'              => array( '1.0.0' ),
			'ten minors (not 0.1)' => array( '0.10.0' ),
		);
	}

	/**
	 * An adapter below the minimum, a pre-release of it, or an unreadable version does not meet the requirement.
	 *
	 * @dataProvider unmet_adapter_versions
	 *
	 * @param string $version The MCP Adapter version.
	 */
	public function test_adapter_below_the_minimum_or_unreadable_is_not_met( string $version ): void {
		$requirements = new Requirements( true, true, $version );

		$this->assertFalse( $requirements->are_met(), "MCP Adapter '$version' must not meet the minimum." );
		$this->assertCount( 1, $requirements->missing() );
	}

	public static function unmet_adapter_versions(): array {
		return array(
			'one patch below'            => array( '0.7.1' ),
			'two patches below'          => array( '0.7.0' ),
			'a minor below'              => array( '0.6.9' ),
			'pre-release of minimum'     => array( '0.7.2-beta1' ),
			'dev pre-release of minimum' => array( '0.7.2-dev' ),
			'RC pre-release of minimum'  => array( '0.7.2-RC1' ),
			'v prefix'                   => array( 'v0.7.2' ),
			'leading space'              => array( ' 0.7.2' ),
			'build metadata'             => array( '0.7.2+build' ),
			'empty (unreadable)'         => array( '' ),
			'garbage'                    => array( 'abc' ),
			'below, invalid UTF-8'       => array( "0.7.1\xff" ),
			'above, invalid UTF-8'       => array( "0.7.3\xff" ),
		);
	}

	public function test_missing_mcp_adapter_is_reported(): void {
		$requirements = new Requirements( true, false, '' );

		$this->assertFalse( $requirements->are_met() );
		$this->assertSame( array( 'MCP Adapter' ), $requirements->missing() );
	}

	public function test_missing_mcp_adapter_keeps_the_plain_label_even_with_a_version_string(): void {
		$this->assertSame( array( 'MCP Adapter' ), ( new Requirements( true, false, '0.9.0' ) )->missing() );
	}

	public function test_missing_abilities_api_is_reported(): void {
		$this->assertSame( array( 'Abilities API (WordPress 6.9+)' ), ( new Requirements( false, true, '0.7.2' ) )->missing() );
	}

	public function test_too_old_adapter_is_reported_with_both_versions(): void {
		$this->assertSame(
			array( 'MCP Adapter 0.7.2 or later (version 0.7.1 is active)' ),
			( new Requirements( true, true, '0.7.1' ) )->missing()
		);
	}

	public function test_unreadable_adapter_version_is_reported(): void {
		$this->assertSame(
			array( 'MCP Adapter 0.7.2 or later (the active version could not be read)' ),
			( new Requirements( true, true, '' ) )->missing()
		);
	}

	public function test_invalid_utf8_adapter_version_is_reported_as_unreadable(): void {
		$this->require_single_site();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$requirements = new Requirements( true, true, "0.7.3\xff" );

		$this->assertSame(
			array( 'MCP Adapter 0.7.2 or later (the active version could not be read)' ),
			$requirements->missing()
		);

		ob_start();
		$requirements->render_notice();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'could not be read', $html );
		$this->assertStringNotContainsString( '<p></p>', $html );
	}

	public function test_notice_escapes_a_hostile_adapter_version(): void {
		$this->require_single_site();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		( new Requirements( true, true, '<script>alert(1)</script>' ) )->render_notice();
		$html = ob_get_clean();

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
	}

	public function test_notice_cuts_a_long_adapter_version_to_40_bytes(): void {
		$this->require_single_site();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$version = '0.7.1' . str_repeat( 'x', 100 );

		ob_start();
		( new Requirements( true, true, $version ) )->render_notice();
		$html = ob_get_clean();

		$this->assertStringContainsString( '0.7.1' . str_repeat( 'x', 35 ) . ' is active', $html );
		$this->assertStringNotContainsString( '0.7.1' . str_repeat( 'x', 36 ), $html );
	}

	/**
	 * The notice is shown and no ability or server hook is added. The lockdown is registered separately, before this
	 * check (see LockdownAdminTest::test_lockdown_is_registered_even_when_requirements_are_not_met).
	 */
	public function test_plugin_registers_no_ability_or_server_hook_when_requirements_are_missing(): void {
		$plugin = new Plugin();

		$booted = $plugin->boot( new Requirements( false, false, '' ) );

		$this->assertFalse( $booted );
		$this->assertFalse( has_action( 'wp_abilities_api_init', array( $plugin->registry(), 'register_abilities' ) ) );
		$this->assertFalse( has_action( 'mcp_adapter_init', array( $plugin->server(), 'register' ) ) );
	}

	/**
	 * An adapter below the minimum is a missing dependency: nothing is registered, and the lockdown still is.
	 */
	public function test_plugin_registers_no_ability_or_server_hook_when_the_adapter_is_too_old(): void {
		$lockdown_before = $this->lockdown_callbacks( 'authenticate' );

		$plugin = new Plugin();

		$booted = $plugin->boot( new Requirements( true, true, '0.7.1' ) );

		$this->assertFalse( $booted );
		$this->assertFalse( has_action( 'wp_abilities_api_init', array( $plugin->registry(), 'register_abilities' ) ) );
		$this->assertFalse( has_action( 'mcp_adapter_init', array( $plugin->server(), 'register' ) ) );
		$this->assertGreaterThan( $lockdown_before, $this->lockdown_callbacks( 'authenticate' ) );
	}

	/**
	 * An adapter whose version cannot be read is a missing dependency, like one that is too old: nothing is registered and
	 * the lockdown still is.
	 */
	public function test_plugin_registers_no_ability_or_server_hook_when_the_adapter_version_is_unreadable(): void {
		$lockdown_before = $this->lockdown_callbacks( 'authenticate' );

		$plugin = new Plugin();

		$booted = $plugin->boot( new Requirements( true, true, '' ) );

		$this->assertFalse( $booted );
		$this->assertFalse( has_action( 'wp_abilities_api_categories_init', array( $plugin->registry(), 'register_category' ) ) );
		$this->assertFalse( has_action( 'wp_abilities_api_init', array( $plugin->registry(), 'register_abilities' ) ) );
		$this->assertFalse( has_action( 'mcp_adapter_init', array( $plugin->server(), 'register' ) ) );
		$this->assertGreaterThan( $lockdown_before, $this->lockdown_callbacks( 'authenticate' ) );
	}

	public function test_notice_names_what_is_missing_for_users_who_can_fix_it(): void {
		$this->require_single_site();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		( new Requirements( true, false, '' ) )->render_notice();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'MCP Adapter', $html );
	}

	public function test_notice_is_hidden_from_users_who_cannot_manage_plugins(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		ob_start();
		( new Requirements( true, false, '' ) )->render_notice();

		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * Counts the authenticate callbacks that belong to a Lockdown object.
	 *
	 * @param string $hook Hook name.
	 */
	private function lockdown_callbacks( string $hook ): int {
		$filters = $GLOBALS['wp_filter'][ $hook ] ?? null;
		if ( ! $filters instanceof \WP_Hook ) {
			return 0;
		}

		$count = 0;
		foreach ( $filters->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && $function[0] instanceof Lockdown ) {
					++$count;
				}
			}
		}

		return $count;
	}
}
