<?php
/**
 * Who may grant the agent role on a multisite network.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

defined( 'ABSPATH' ) || exit;

/**
 * Only a super admin may grant the agent role on a network (SPEC §4.1, D13).
 *
 * On a network an agent role on any site locks that user everywhere (Agents::holds_agent_role()). A site administrator who
 * could grant it could therefore lock a person out of the whole network. Two layers stop that, and neither does anything
 * on a single site:
 *
 * 1. editable_roles. The role is removed from get_editable_roles() for anyone who is not a super admin. Core reads that list
 *    in the bulk role change (wp-admin/users.php), the add-user and edit-user refusal (wp-admin/includes/user.php, edit_user()),
 *    the new-user form, and the REST users controller's role check (check_role_update()).
 * 2. The user meta write. Every role change in core ends in a write of the user's capability map, whichever API made it:
 *    WP_User::add_role(), remove_role(), set_role() and the cap methods all call update_user_meta(). add_user_to_blog(),
 *    add_existing_user_to_blog(), wpmu_activate_signup() and add_new_user_to_blog() reach that write through set_role(), and
 *    none of them checks editable roles. The update_user_metadata and add_user_metadata filters see the whole map before it is
 *    written. When the map would newly add the agent role, and the acting user is not a super admin (no acting user counts as
 *    not a super admin), the agent role is taken out of the map and the rest of the write goes ahead. A role the stored map
 *    already holds is never taken out here, so an existing agent keeps its role on an unrelated change.
 *
 * Writes that bypass WordPress's user meta API (direct SQL) are outside this guard.
 */
final class AgentRoleGrants {

	/**
	 * True while the guard writes the cleaned map, so that write is not checked again.
	 *
	 * @var bool
	 */
	private static bool $writing = false;

	/**
	 * Attaches the two layers to WordPress. Called by Lockdown::register().
	 */
	public static function register(): void {
		add_filter( 'editable_roles', array( self::class, 'hide_agent_role' ), PHP_INT_MAX );
		add_filter( 'add_user_metadata', array( self::class, 'guard_add' ), PHP_INT_MAX, 5 );
		add_filter( 'update_user_metadata', array( self::class, 'guard_update' ), PHP_INT_MAX, 5 );
	}

	/**
	 * Removes the agent role from the roles a user may grant, unless the current user is a super admin.
	 *
	 * @param mixed $roles The roles core would offer, keyed by slug.
	 * @return mixed
	 */
	public static function hide_agent_role( $roles ) {
		if ( ! is_array( $roles ) || ! Agents::is_network() || self::acting_is_super_admin() ) {
			return $roles;
		}

		unset( $roles[ Roles::ROLE ] );

		return $roles;
	}

	/**
	 * Guards an add to a capability map.
	 *
	 * @param mixed $check      Null, unless another filter has answered.
	 * @param mixed $object_id  The user ID.
	 * @param mixed $meta_key   The meta key.
	 * @param mixed $meta_value The value to store.
	 * @param mixed $unique     Whether the key is unique. Unused.
	 * @return mixed Null to let core add the value, otherwise the answer for the write.
	 */
	public static function guard_add( $check, $object_id, $meta_key, $meta_value, $unique = false ) {
		unset( $unique );

		return self::guard( $check, $object_id, $meta_key, $meta_value, null );
	}

	/**
	 * Guards an update to a capability map.
	 *
	 * @param mixed $check      Null, unless another filter has answered.
	 * @param mixed $object_id  The user ID.
	 * @param mixed $meta_key   The meta key.
	 * @param mixed $meta_value The value to store.
	 * @param mixed $prev_value The previous value that must match, or empty.
	 * @return mixed Null to let core update the value, otherwise the answer for the write.
	 */
	public static function guard_update( $check, $object_id, $meta_key, $meta_value, $prev_value = '' ) {
		return self::guard( $check, $object_id, $meta_key, $meta_value, $prev_value );
	}

	/**
	 * Shared check for both writes.
	 *
	 * When the agent role is newly added and the acting user is not a super admin, the cleaned map is written here, with the
	 * same key and previous value, and the answer is that write's result. The guard is then bypassed for that one write
	 * through $writing, so it cannot recurse. Fail closed: a refused write that cannot be made is not made.
	 *
	 * @param mixed $check      Null, unless another filter has answered.
	 * @param mixed $object_id  The user ID.
	 * @param mixed $meta_key   The meta key.
	 * @param mixed $meta_value The value to store.
	 * @param mixed $prev_value Previous value for an update, or null for an add.
	 * @return mixed
	 */
	private static function guard( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
		if ( null !== $check || self::$writing || ! Agents::is_network() ) {
			return $check;
		}

		if ( ! is_string( $meta_key ) || ! Agents::is_capability_key( $meta_key ) ) {
			return $check;
		}

		if ( ! is_array( $meta_value ) || ! array_key_exists( Roles::ROLE, $meta_value ) ) {
			return $check;
		}

		$user_id = (int) $object_id;
		$stored  = get_user_meta( $user_id, $meta_key, true );
		if ( is_array( $stored ) && array_key_exists( Roles::ROLE, $stored ) ) {
			// The agent role was already granted. An unrelated change keeps it.
			return $check;
		}

		if ( self::acting_is_super_admin() ) {
			return $check;
		}

		unset( $meta_value[ Roles::ROLE ] );

		self::$writing = true;
		try {
			if ( null === $prev_value ) {
				$written = update_user_meta( $user_id, $meta_key, $meta_value );
			} else {
				$written = update_user_meta( $user_id, $meta_key, $meta_value, $prev_value );
			}
		} finally {
			self::$writing = false;
		}

		return (bool) $written;
	}

	/**
	 * Whether the current user is a super admin. Zero (no user) is not.
	 *
	 * @return bool
	 */
	private static function acting_is_super_admin(): bool {
		$acting = get_current_user_id();

		return $acting > 0 && is_super_admin( $acting );
	}
}
