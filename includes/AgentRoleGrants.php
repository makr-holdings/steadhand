<?php
/**
 * Who may grant the agent role on a multisite network.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

use Steadhand\Log\CheckedRead;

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
 * 2. The user meta write. Every role change in core ends in a write of the user's capability map, whichever API made it.
 *    add_user_to_blog(), add_existing_user_to_blog(), wpmu_activate_signup() and add_new_user_to_blog() reach that write
 *    through set_role(), and none of them checks editable roles. The update_user_metadata and add_user_metadata filters see
 *    each write before it happens. They act for a non-super-admin actor only (no acting user counts as not a super admin).
 *
 *    Key classes, for a write made by a non-super-admin:
 *    - Map key: the key, with trailing spaces dropped, matches `{base_prefix}capabilities` or `{base_prefix}{N}_capabilities`
 *      without regard to letter case. The base prefix is matched as configured, in any case.
 *    - Plain key: letters, digits and underscore only (after trailing spaces are dropped), and not a map key. Nothing is checked.
 *    - Odd key: any other key. The database can match an odd key to a map row (for example through accented letters), so the
 *      database decides, with a read of every row it matches for the key.
 *
 *    Rules:
 *    - An array that holds the agent key under an odd key is refused, whether or not a row matches. Core never writes the agent
 *      role under such a key.
 *    - A non-array value under an odd key is refused when a matched row is a map row (core writes only arrays to maps). Otherwise
 *      it is let through, and a new row under that key is not read by core or by the lock.
 *    - A non-array value under a map key is refused.
 *    - An add of an array that holds the agent key under a map key is refused before any other check.
 *    - An update of an array that holds the agent key under a map key is refused when any matched row has a stored key that is
 *      not a map key, or when the matched rows are not exactly one row that already holds the agent key. "Already granted"
 *      counts only from rows whose stored key is a map key, and only when every matched row holds it. When the agent key was
 *      the only change to the single row, nothing is written and the write returns false. Otherwise the agent role is taken out
 *      of the map and the rest of the update is written.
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
	 * Shared check for both writes. See the class comment for the rules.
	 *
	 * @param mixed $check      Null, unless another filter has answered.
	 * @param mixed $object_id  The user ID.
	 * @param mixed $meta_key   The meta key.
	 * @param mixed $meta_value The value to store.
	 * @param mixed $prev_value Previous value for an update, or null for an add.
	 * @return mixed
	 */
	private static function guard( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
		if ( null !== $check || self::$writing || ! Agents::is_network() || ! is_string( $meta_key ) ) {
			return $check;
		}

		// Only a write that stores something other than an array, or an array with the agent key, can matter.
		$non_array = ! is_array( $meta_value );
		if ( ! $non_array && ! array_key_exists( Roles::ROLE, $meta_value ) ) {
			return $check;
		}

		$map_key = Agents::is_capability_key( rtrim( $meta_key, ' ' ) );
		if ( ! $map_key && self::is_plain_key( $meta_key ) ) {
			return $check;
		}

		if ( self::acting_is_super_admin() ) {
			return $check;
		}

		$user_id = (int) $object_id;

		if ( ! $map_key ) {
			// An odd key. An array that holds the agent role under it is refused outright.
			if ( ! $non_array ) {
				return false;
			}

			// A non-array value is refused only when the database matches a map row for the key.
			$rows = self::rows( $user_id, $meta_key );
			if ( null === $rows ) {
				return false;
			}

			return self::has_map_row( $rows ) ? false : $check;
		}

		if ( $non_array ) {
			return false;
		}

		if ( null === $prev_value ) {
			// An add never overwrites a map, and a grant by add is never allowed.
			return false;
		}

		$rows = self::rows( $user_id, $meta_key );
		if ( null === $rows ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( ! Agents::is_capability_key( rtrim( (string) $row['meta_key'], ' ' ) ) ) {
				// A row the database matches under a key that is not a map key can only be a seed. It is not evidence.
				return false;
			}
		}

		if ( self::every_row_holds_agent( $rows ) ) {
			// The agent role was already granted on every row. An unrelated change keeps it.
			return $check;
		}

		if ( 1 !== count( $rows ) ) {
			return false;
		}

		unset( $meta_value[ Roles::ROLE ] );
		if ( maybe_unserialize( $rows[0]['meta_value'] ) === $meta_value ) {
			// The agent role was the only change, so nothing is written.
			return false;
		}

		self::$writing = true;
		try {
			$written = update_user_meta( $user_id, $meta_key, $meta_value, $prev_value );
		} finally {
			self::$writing = false;
		}

		return (bool) $written;
	}

	/**
	 * Whether a key is plain ASCII: letters, digits and underscore, after trailing spaces are dropped. Only such a key is
	 * compared without the database, because no collation makes it equal to a different plain key.
	 *
	 * @param string $meta_key User meta key.
	 * @return bool
	 */
	private static function is_plain_key( string $meta_key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_]+$/', rtrim( $meta_key, ' ' ) );
	}

	/**
	 * Every row the database matches for the key, for one user, read with the key the write uses. Core's own write reaches the
	 * same rows. The read is a checked read: a failed read, or a row whose key is not a string, gives null, and the caller
	 * refuses the write. A value may be SQL NULL. The meta cache can miss a variant key, so it is not used.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $meta_key User meta key.
	 * @return array<int, array{meta_key: string, meta_value: string|null}>|null The rows, or null when the read fails.
	 */
	private static function rows( int $user_id, string $meta_key ): ?array {
		global $wpdb;

		$rows = CheckedRead::rows(
			$wpdb->prepare(
				"SELECT /* steadhand:grant_rows */ meta_key, meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id",
				$user_id,
				$meta_key
			)
		);

		if ( null === $rows ) {
			return null;
		}

		foreach ( $rows as $row ) {
			// A stored value may be SQL NULL (core stores it for a null meta value). A key must be a string.
			$value = $row['meta_value'] ?? null;
			if ( ! is_string( $row['meta_key'] ?? null ) || ( null !== $value && ! is_string( $value ) ) ) {
				return null;
			}
		}

		return $rows;
	}

	/**
	 * Whether one of the rows is stored under a map key.
	 *
	 * @param array<int, array{meta_key: string, meta_value: string|null}> $rows Rows from rows().
	 * @return bool
	 */
	private static function has_map_row( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( Agents::is_capability_key( rtrim( (string) $row['meta_key'], ' ' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether there is at least one row and every row's map holds the agent key.
	 *
	 * @param array<int, array{meta_key: string, meta_value: string|null}> $rows Rows from rows().
	 * @return bool
	 */
	private static function every_row_holds_agent( array $rows ): bool {
		if ( array() === $rows ) {
			return false;
		}

		foreach ( $rows as $row ) {
			$map = maybe_unserialize( $row['meta_value'] );
			if ( ! is_array( $map ) || ! array_key_exists( Roles::ROLE, $map ) ) {
				return false;
			}
		}

		return true;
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
