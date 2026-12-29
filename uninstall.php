<?php
/**
 * Uninstall handler: removes the Steadhand agent role and capabilities.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
	\Steadhand\Roles::uninstall();
	\Steadhand\Log\Schema::uninstall();
	\Steadhand\Guardrails\Presets::uninstall();

	// The markers steadhand/trash-post stores on a post it trashed, from the one list of keys (TrashRules::MARKER_KEYS). They are
	// removed from the current site's posts only, as the rest of uninstall is (SPEC D13). Like the rest, they are removed only when
	// the autoloader is present, so a source checkout without vendor/ removes none of them.
	array_map( 'delete_post_meta_by_key', \Steadhand\Pipeline\TrashRules::MARKER_KEYS );

	// The keys a menu hide stores on a classic menu item (MenuRules::HIDDEN_KEYS), removed the same way.
	array_map( 'delete_post_meta_by_key', \Steadhand\Pipeline\MenuRules::HIDDEN_KEYS );

	// The IP allowlist of every agent (SPEC §4.1).
	\Steadhand\IpAllowlist::uninstall();

	// The per-agent counters of the per-minute read limits (ReadLimit, SPEC §6.1): one row per agent and ability.
	\Steadhand\Pipeline\ReadLimit::uninstall();
}
