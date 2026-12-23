<?php
/**
 * Who counts as a dedicated Steadhand agent.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

use Steadhand\Log\CheckedRead;

defined( 'ABSPATH' ) || exit;

/**
 * Agent identity. Only a user whose sole role is the agent role is a dedicated agent (SPEC §4.1, D14).
 *
 * On a multisite network the roles are read from every site's capability map, not only the current site's, because an
 * agent's password works on the whole network (SPEC §4.1, D13). The questions are answered from user meta: on a network a
 * check reads the cached user meta once for the keys and once per capability map. holds_agent_role() and is_locked_agent()
 * read the stored capability maps with a checked read (stored_agent_role()) when the user object cannot answer: a user with
 * no roles on a single site, or a network user whose cached maps show no agent role. is_agent() does not.
 */
final class Agents {

	/**
	 * Test seam only. A test sets it to true or false to fake a network or a single site, and resets it to null in tearDown.
	 * Null, which every production request uses, means is_multisite(). Only is_network() reads it. The setter stores nothing
	 * unless the test bootstrap defines STEADHAND_TESTING as true, so no production request can set it.
	 *
	 * @var bool|null
	 */
	private static ?bool $network_for_tests = null;

	/**
	 * Whether this install is a multisite network, for agent identity and for the gates that refuse a network.
	 *
	 * @return bool
	 */
	public static function is_network(): bool {
		return self::$network_for_tests ?? is_multisite();
	}

	/**
	 * Test seam only: fakes a network (true) or a single site (false) for the agent checks. Null restores is_multisite().
	 * Does nothing unless STEADHAND_TESTING is defined as true, which only the test bootstrap does.
	 *
	 * @param bool|null $network The value to use, or null.
	 */
	public static function set_network_for_tests( ?bool $network ): void {
		self::store_test_network( defined( 'STEADHAND_TESTING' ) && true === STEADHAND_TESTING, $network );
	}

	/**
	 * Stores the test network value only when the caller says testing is on. Private, so only set_network_for_tests() reaches it.
	 *
	 * @param bool      $testing Whether the test bootstrap is running.
	 * @param bool|null $network The value to store.
	 */
	private static function store_test_network( bool $testing, ?bool $network ): void {
		if ( ! $testing ) {
			return;
		}

		self::$network_for_tests = $network;
	}

	/**
	 * Whether the user is a dedicated agent: the agent role is the user's only role.
	 *
	 * Every Steadhand gate uses this. A user who also holds another role is not an agent, even if it holds
	 * the agent role, so granting the agent role to an administrator does not give that administrator
	 * Steadhand access.
	 *
	 * On a network the question covers every site, and it is the strict reading: the agent role key is on some site's map,
	 * no other truthy capability (a role or a plain capability) is on any site, the user is not a super admin, and every
	 * capability map can be read. Anything else is not an agent. Connection refuses on a network anyway.
	 *
	 * @param \WP_User $user User to check.
	 * @return bool True only for an existing user whose sole role is the agent role.
	 */
	public static function is_agent( \WP_User $user ): bool {
		if ( ! $user->exists() ) {
			return false;
		}

		if ( ! self::is_network() ) {
			return array( Roles::ROLE ) === array_values( (array) $user->roles );
		}

		$roles = self::network_roles( $user );

		return $roles['readable'] && $roles['agent_key'] && ! $roles['other'] && ! is_super_admin( $user->ID );
	}

	/**
	 * Whether the agent role is among the user's roles, alone or with others.
	 *
	 * On a network the key steadhand_agent counts when it is present in any site's capability map, whatever its value: core
	 * treats a key that is a role name as a role even when its value is false. A user whose capability maps cannot be read is
	 * treated as holding it (fail closed).
	 *
	 * On a single site a user with no roles is checked against its stored capability map, because a user object built during a
	 * failed meta read has no roles. A user with any role reads nothing extra. On a network, when the cached maps show no agent
	 * role, the stored maps are read too.
	 *
	 * @param \WP_User $user User to check.
	 * @return bool True for an existing user that holds the agent role, or whose stored maps cannot be read.
	 */
	public static function holds_agent_role( \WP_User $user ): bool {
		if ( ! $user->exists() ) {
			return false;
		}

		if ( in_array( Roles::ROLE, (array) $user->roles, true ) ) {
			return true;
		}

		if ( ! self::is_network() ) {
			return array() === array_values( (array) $user->roles ) && false !== self::stored_agent_role( $user->ID );
		}

		$roles = self::network_roles( $user );

		if ( ! $roles['readable'] || $roles['agent_key'] ) {
			return true;
		}

		return false !== self::stored_agent_role( $user->ID );
	}

	/**
	 * Whether Lockdown treats the user as a dedicated agent for its blocking rules (SPEC §4.1, D13).
	 *
	 * On a single site this is is_agent(), or a user with no roles whose stored capability map holds the agent role or cannot be
	 * read (the same check as holds_agent_role()). A user with any role reads nothing extra. On a network it is every user that
	 * holds the agent role on any site (holds_agent_role(), which includes a user whose capability maps cannot be read) and is
	 * not a super admin. Nothing else unlocks a user: not another role on any site, not a plain capability, not a custom role.
	 * So on a network the only mixed-role users are super admins that hold the agent role.
	 *
	 * @param \WP_User $user User to check.
	 * @return bool
	 */
	public static function is_locked_agent( \WP_User $user ): bool {
		if ( ! self::is_network() ) {
			if ( self::is_agent( $user ) ) {
				return true;
			}

			return $user->exists() && array() === array_values( (array) $user->roles ) && false !== self::stored_agent_role( $user->ID );
		}

		return self::holds_agent_role( $user ) && ! is_super_admin( $user->ID );
	}

	/**
	 * Whether a user meta key is a capability map: `{base_prefix}capabilities` or `{base_prefix}{N}_capabilities`.
	 *
	 * @param string $meta_key User meta key.
	 * @return bool
	 */
	public static function is_capability_key( string $meta_key ): bool {
		global $wpdb;

		// Case-insensitive, so a base prefix configured in mixed case still matches. Core stores the prefix as configured.
		return 1 === preg_match( '/^' . preg_quote( (string) $wpdb->base_prefix, '/' ) . '(?:\d+_)?capabilities\z/i', $meta_key );
	}

	/**
	 * Reads the user's stored capability maps and says whether one of them holds the agent role.
	 *
	 * The read goes to the database, not to the meta cache, so it does not depend on what a failed or partial meta read left in the
	 * cache. The rows are read with a checked read: a failed read gives null. On a network every capability map counts; on a single
	 * site only the site's own map does. A map whose value is not an array counts as holding the agent role, as a map that cannot
	 * be read does.
	 *
	 * @param int $user_id User ID.
	 * @return bool|null True when a map holds the agent role or is not a map, false when every map was read and none holds it, and
	 *                   null when the read failed.
	 */
	private static function stored_agent_role( int $user_id ): ?bool {
		global $wpdb;

		$rows = CheckedRead::rows(
			$wpdb->prepare(
				"SELECT /* steadhand:agent_maps */ meta_key, meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key LIKE %s",
				$user_id,
				'%' . $wpdb->esc_like( 'capabilities' )
			)
		);

		if ( null === $rows ) {
			return null;
		}

		foreach ( $rows as $row ) {
			if ( ! is_string( $row['meta_key'] ?? null ) ) {
				return null;
			}

			if ( ! self::is_map_key( $row['meta_key'] ) ) {
				continue;
			}

			$map = maybe_unserialize( $row['meta_value'] ?? null );
			if ( ! is_array( $map ) || array_key_exists( Roles::ROLE, $map ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a stored meta key is a capability map this check reads: on a network any map key, on a single site only the
	 * site's own. The site's own key is compared without regard to case, which is stricter than core and fails closed.
	 *
	 * @param string $meta_key Stored meta key.
	 * @return bool
	 */
	private static function is_map_key( string $meta_key ): bool {
		global $wpdb;

		if ( self::is_network() ) {
			return self::is_capability_key( $meta_key );
		}

		return 0 === strcasecmp( $meta_key, $wpdb->get_blog_prefix() . 'capabilities' );
	}

	/**
	 * What the user's capability maps say about its roles on every site of the network (SPEC §4.1, D13).
	 *
	 * Core keeps one capability map per site: user meta `{base_prefix}capabilities` for the main site and
	 * `{base_prefix}{N}_capabilities` for site N. A role counts when its key in a map is truthy. The keys come from one
	 * get_user_meta() call, and each matching map from get_user_meta() for its key. Both read the user meta cache, so the
	 * check makes no switch_to_blog() and no query per site.
	 *
	 * "agent_key" is the key steadhand_agent present in a map, whatever its value. "other" is any truthy key that is not a
	 * steadhand_* capability.
	 *
	 * @param \WP_User $user User to read.
	 * @return array{agent_key: bool, other: bool, readable: bool} agent_key: the agent role key is in a map. other: some map
	 *                                                         has another truthy key. readable: false when the meta or a map is not an array.
	 */
	private static function network_roles( \WP_User $user ): array {
		$found = array(
			'agent_key' => false,
			'other'     => false,
			'readable'  => false,
		);

		$all = get_user_meta( $user->ID );
		if ( ! is_array( $all ) ) {
			return $found;
		}

		foreach ( array_keys( $all ) as $key ) {
			if ( ! self::is_capability_key( (string) $key ) ) {
				continue;
			}

			$map = get_user_meta( $user->ID, (string) $key, true );
			if ( ! is_array( $map ) ) {
				return $found;
			}

			if ( array_key_exists( Roles::ROLE, $map ) ) {
				$found['agent_key'] = true;
			}

			foreach ( $map as $name => $granted ) {
				if ( $granted && ! str_starts_with( (string) $name, 'steadhand_' ) ) {
					$found['other'] = true;
				}
			}
		}

		$found['readable'] = true;

		return $found;
	}
}
