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
	 * The oldest MCP Adapter that Steadhand supports. The Requires Plugins header cannot state a version, so this is checked
	 * at runtime. 0.7.2 is the oldest version Steadhand is tested against, and the adapter's check of a call's input against the
	 * tool's schema (AbilityPermissionChecker::check()) is marked as added in 0.7.2.
	 */
	public const MIN_MCP_ADAPTER = '0.7.2';

	/**
	 * Record which dependencies are present.
	 *
	 * @param bool   $has_abilities_api   Whether the Abilities API is available.
	 * @param bool   $has_mcp_adapter     Whether the MCP Adapter is available.
	 * @param string $mcp_adapter_version The MCP Adapter's version, or '' when it cannot be read. A value that is not valid UTF-8 counts as unreadable.
	 */
	public function __construct( private bool $has_abilities_api, private bool $has_mcp_adapter, private string $mcp_adapter_version ) {}

	/**
	 * Detect the dependencies in the running environment.
	 *
	 * @return self
	 */
	public static function detect(): self {
		return new self(
			function_exists( 'wp_register_ability' ),
			class_exists( '\WP\MCP\Core\McpAdapter' ),
			self::adapter_version()
		);
	}

	/**
	 * The MCP Adapter's version, from its own version constant.
	 *
	 * @return string The version, or '' when the adapter is not loaded, or when the constant is absent, or its value is not a
	 *                non-empty string of valid UTF-8 (so the version cannot be read).
	 */
	public static function adapter_version(): string {
		$constant = '\WP\MCP\Core\McpAdapter::VERSION';

		if ( ! defined( $constant ) ) {
			return '';
		}

		$version = constant( $constant );

		return is_string( $version ) && self::is_readable_version( $version ) ? $version : '';
	}

	/**
	 * Whether a version string can be read: non-empty and valid UTF-8. Invalid UTF-8 would make esc_html() return '' and
	 * leave an empty notice, so such a version is treated as unreadable.
	 *
	 * @param string $version The version string.
	 * @return bool
	 */
	private static function is_readable_version( string $version ): bool {
		return '' !== $version && 1 === preg_match( '//u', $version );
	}

	/**
	 * The adapter version this object checks against: the version it was given, or '' when that version cannot be read.
	 * Both the requirement and the label read it through here, so a directly built object gets the same rule as detect().
	 *
	 * @return string
	 */
	private function known_version(): string {
		return self::is_readable_version( $this->mcp_adapter_version ) ? $this->mcp_adapter_version : '';
	}

	/**
	 * Whether every dependency is present.
	 *
	 * @return bool
	 */
	public function are_met(): bool {
		return $this->has_abilities_api && $this->adapter_met();
	}

	/**
	 * Whether the MCP Adapter is present at MIN_MCP_ADAPTER or later. An unreadable version is not met (fail closed), and
	 * so is a pre-release of the minimum, such as 0.7.2-beta1.
	 *
	 * @return bool
	 */
	private function adapter_met(): bool {
		$version = $this->known_version();

		return $this->has_mcp_adapter
			&& '' !== $version
			&& version_compare( $version, self::MIN_MCP_ADAPTER, '>=' );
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
		} elseif ( ! $this->adapter_met() ) {
			$version   = $this->known_version();
			$missing[] = '' === $version
				? sprintf(
					/* translators: %s: the minimum MCP Adapter version. */
					__( 'MCP Adapter %s or later (the active version could not be read)', 'steadhand' ),
					self::MIN_MCP_ADAPTER
				)
				: sprintf(
					/* translators: 1: the minimum MCP Adapter version; 2: the MCP Adapter version that is active. */
					__( 'MCP Adapter %1$s or later (version %2$s is active)', 'steadhand' ),
					self::MIN_MCP_ADAPTER,
					\Steadhand\Abilities\PostReader::cut_utf8( $version, 40 )
				);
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
