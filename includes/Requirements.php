<?php
/**
 * Checks the plugin's runtime dependencies and reports anything missing.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

defined( 'ABSPATH' ) || exit;

/**
 * Dependency check. When something is missing, Steadhand shows a notice and registers nothing.
 */
final class Requirements {

	/**
	 * Record which dependencies are present.
	 *
	 * @param bool $has_abilities_api Whether the Abilities API is available.
	 * @param bool $has_mcp_adapter   Whether the MCP Adapter is available.
	 */
	public function __construct( private bool $has_abilities_api, private bool $has_mcp_adapter ) {}

	/**
	 * Detect the dependencies in the running environment.
	 *
	 * @return self
	 */
	public static function detect(): self {
		return new self(
			function_exists( 'wp_register_ability' ),
			class_exists( '\WP\MCP\Core\McpAdapter' )
		);
	}

	/**
	 * Whether every dependency is present.
	 *
	 * @return bool
	 */
	public function are_met(): bool {
		return $this->has_abilities_api && $this->has_mcp_adapter;
	}

	/**
	 * Human-readable labels for the missing dependencies, in display order.
	 *
	 * @return string[]
	 */
	public function missing(): array {
		$missing = array();

		if ( ! $this->has_abilities_api ) {
			$missing[] = __( 'Abilities API (WordPress 6.9+)', 'steadhand' );
		}

		if ( ! $this->has_mcp_adapter ) {
			$missing[] = __( 'MCP Adapter', 'steadhand' );
		}

		return $missing;
	}

	/**
	 * Print a notice on a multisite network: Steadhand does not run there, and agent credentials are refused (SPEC D13).
	 *
	 * The text depends on where Steadhand is active. Network-active: agent credentials are refused on every site. Active on this
	 * site only: they are refused only where Steadhand is active, and the administrator is told to network-activate or to revoke.
	 *
	 * Only users who can manage the options or the network see it. It is registered only on a network (Plugin::boot()).
	 *
	 * @return void
	 */
	public static function render_network_notice(): void {
		if ( ! Agents::is_network() || ! ( current_user_can( 'manage_options' ) || current_user_can( 'manage_network' ) ) ) {
			return;
		}

		if ( self::active_network_wide() ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html__( 'Steadhand does not run on a multisite network, and agent credentials are refused on every site of the network.', 'steadhand' )
			);
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Steadhand does not run on a multisite network. Agent credentials are refused only on sites where Steadhand is active. Network-activate Steadhand, or revoke the agents\' Application Passwords.', 'steadhand' )
		);
	}

	/**
	 * Whether Steadhand is network-activated. Reads the site option that WordPress keeps for it, which is the same test as
	 * is_plugin_active_for_network(). That function is not used because it returns false on any install that is not a multisite network.
	 *
	 * @return bool
	 */
	public static function active_network_wide(): bool {
		$active = get_site_option( 'active_sitewide_plugins', array() );

		return is_array( $active ) && isset( $active[ plugin_basename( STEADHAND_FILE ) ] );
	}

	/**
	 * Print an error notice naming the missing dependencies.
	 *
	 * Only users who can activate plugins see it. Everyone else gets no output.
	 *
	 * @return void
	 */
	public function render_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: comma-separated list of missing dependencies. */
					__( 'Steadhand is inactive because it needs: %s.', 'steadhand' ),
					implode( ', ', $this->missing() )
				)
			)
		);
	}
}
