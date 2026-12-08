<?php
/**
 * Who counts as a dedicated Steadhand agent.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

defined( 'ABSPATH' ) || exit;

/**
 * Agent identity. Only a user whose sole role is the agent role is a dedicated agent (SPEC §4.1, D14).
 *
 * On a multisite network the roles are read from every site's capability map, not only the current site's, because an
 * agent's password works on the whole network (SPEC §4.1, D13). The questions are answered from user meta, so a check
 * costs one cached read on a network and none on a single site.
 */
final class Agents {

	/**
	 * Test seam only. A test sets it to true or false to fake a network or a single site, and resets it to null in tearDown.
	 * Null, which every production request uses, means is_multisite(). Only is_network() reads it, and no filter, option or
	 * request reaches it.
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
	 *
	 * @param bool|null $network The value to use, or null.
	 */
	public static function set_network_for_tests( ?bool $network ): void {
		self::$network_for_tests = $network;
	}

	/**
	 * Whether the user is a dedicated agent: the agent role is the user's only role.
	 *
	 * Every Steadhand gate uses this. A user who also holds another role is not an agent, even if it holds
	 * the agent role, so granting the agent role to an administrator does not give that administrator
	 * Steadhand access.
	 *
	 * On a network the question covers every site. The user is an agent only when the agent role is on at least one
	 * site, no other role is on any site, the user is not a super admin, and every capability map can be read. A map that
	 * cannot be read is not an agent (connection refuses it). Lockdown uses is_locked_agent(), which blocks it.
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

		return $roles['readable'] && $roles['agent'] && ! $roles['other'] && ! is_super_admin( $user->ID );
	}

	/**
	 * Whether the agent role is among the user's roles, alone or with others.
	 *
	 * On a network the agent role counts when it is on any site. A user whose capability maps cannot be read is treated as
	 * holding it (fail closed), so the stricter rules for a user with the agent role apply to it.
	 *
	 * @param \WP_User $user User to check.
	 * @return bool True for an existing user that holds the agent role.
	 */
	public static function holds_agent_role( \WP_User $user ): bool {
		if ( ! $user->exists() ) {
			return false;
		}

		if ( ! self::is_network() ) {
			return in_array( Roles::ROLE, (array) $user->roles, true );
		}

		if ( in_array( Roles::ROLE, (array) $user->roles, true ) ) {
			return true;
		}

		$roles = self::network_roles( $user );

		return ! $roles['readable'] || $roles['agent'];
	}

	/**
	 * Whether Lockdown treats the user as a pure agent: is_agent(), and on a network also a user whose capability maps cannot be
	 * read, unless it is a super admin. Such a user may be an agent, so every blocking rule applies to it. Connection does not use
	 * this: it uses is_agent(), which refuses that user.
	 *
	 * On a single site this is exactly is_agent(), with no extra read.
	 *
	 * @param \WP_User $user User to check.
	 * @return bool
	 */
	public static function is_locked_agent( \WP_User $user ): bool {
		if ( self::is_agent( $user ) ) {
			return true;
		}

		if ( ! $user->exists() || ! self::is_network() ) {
			return false;
		}

		return ! self::network_roles( $user )['readable'] && ! is_super_admin( $user->ID );
	}

	/**
	 * What the user's capability maps say about its roles on every site of the network (SPEC §4.1, D13).
	 *
	 * Core keeps one capability map per site: user meta `{base_prefix}capabilities` for the main site and
	 * `{base_prefix}{N}_capabilities` for site N. A role counts when its key in a map is truthy. The keys come from one
	 * get_user_meta() call, and each matching map from get_user_meta() for its key. Both read the user meta cache, so the
	 * check makes no switch_to_blog() and no query per site.
	 *
	 * The stricter reading is used for "other": any truthy key that is not a steadhand_* capability counts, so a role
	 * on any site, and any other capability granted there, makes the user something other than a pure agent.
	 *
	 * @param \WP_User $user User to read.
	 * @return array{agent: bool, other: bool, readable: bool} agent: the agent role is in a map. other: some map has another
	 *                                                         truthy key. readable: false when the meta or a map is not an array.
	 */
	private static function network_roles( \WP_User $user ): array {
		global $wpdb;

		$found = array(
			'agent'    => false,
			'other'    => false,
			'readable' => false,
		);

		$all = get_user_meta( $user->ID );
		if ( ! is_array( $all ) ) {
			return $found;
		}

		$pattern = '/^' . preg_quote( (string) $wpdb->base_prefix, '/' ) . '(?:\d+_)?capabilities\z/';

		foreach ( array_keys( $all ) as $key ) {
			if ( 1 !== preg_match( $pattern, (string) $key ) ) {
				continue;
			}

			$map = get_user_meta( $user->ID, (string) $key, true );
			if ( ! is_array( $map ) ) {
				return $found;
			}

			foreach ( $map as $name => $granted ) {
				if ( ! $granted ) {
					continue;
				}

				$name = (string) $name;
				if ( Roles::ROLE === $name ) {
					$found['agent'] = true;
				} elseif ( ! str_starts_with( $name, 'steadhand_' ) ) {
					$found['other'] = true;
				}
			}
		}

		$found['readable'] = true;

		return $found;
	}
}
