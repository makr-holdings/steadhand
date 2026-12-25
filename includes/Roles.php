<?php
/**
 * The Steadhand Agent role: install and uninstall.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

use Steadhand\Log\CheckedRead;

defined( 'ABSPATH' ) || exit;

/**
 * Installs the agent role and removes it, along with any Steadhand grants, on uninstall.
 */
final class Roles {

	/** Slug of the agent role. */
	public const ROLE = 'steadhand_agent';

	/**
	 * Create the agent role with its default capabilities.
	 *
	 * Idempotent: any existing role is removed first, so the role always matches the
	 * defaults. The role gets read plus the agent defaults and nothing else.
	 *
	 * @return void
	 */
	public static function install(): void {
		remove_role( self::ROLE );

		add_role(
			self::ROLE,
			__( 'Steadhand Agent', 'steadhand' ),
			array( 'read' => true ) + Capabilities::agent_defaults()
		);
	}

	/**
	 * Remove the agent role and strip Steadhand capabilities from every user.
	 *
	 * Users are never deleted. An account whose only role is the agent role loses its
	 * application passwords, because those credentials were issued for an agent. An
	 * account that also holds another role keeps them, and loses only the agent role
	 * and the Steadhand capabilities.
	 *
	 * @return void
	 */
	public static function uninstall(): void {
		$user_ids = array_unique(
			array_map(
				'intval',
				array_merge(
					get_users(
						array(
							'role'   => self::ROLE,
							'fields' => 'ID',
						)
					),
					get_users(
						array(
							'capability__in' => Capabilities::all(),
							'fields'         => 'ID',
						)
					)
				)
			)
		);

		foreach ( $user_ids as $user_id ) {
			$user   = get_userdata( $user_id );
			$loaded = $user instanceof \WP_User && (int) $user->ID === $user_id;

			if ( $loaded && in_array( self::ROLE, (array) $user->roles, true ) ) {
				// Application passwords go only when the agent role is the user's sole role. A user who also
				// holds another role (say, an administrator) is a person, and keeps their own passwords.
				if ( array( self::ROLE ) === array_values( (array) $user->roles ) ) {
					\WP_Application_Passwords::delete_all_application_passwords( $user_id );
				}
				$user->remove_role( self::ROLE );
			} else {
				// The object is missing, is another user's, or was built without its roles (a failed meta read). The user is not
				// skipped: the agent role is taken out of the stored capability map.
				self::strip_stored_role( $user_id );
			}

			if ( $loaded ) {
				foreach ( Capabilities::all() as $capability ) {
					$user->remove_cap( $capability );
				}
			}
		}

		remove_role( self::ROLE );
	}

	/**
	 * Removes the agent role and the Steadhand capabilities from a user's stored capability map, for a user whose object does not show the
	 * role. The row is read with a checked read, which is retried once. A map that cannot be read is left alone: nothing is written without
	 * it. When the agent role is the only role stored, the user's Application Passwords go too, as they do on the object path.
	 *
	 * Best-effort: a listener that throws stops this user's clean-up and nothing else. Uninstall must not fail on it.
	 *
	 * @param int $user_id The user ID.
	 * @return void
	 */
	private static function strip_stored_role( int $user_id ): void {
		global $wpdb;

		try {
			$key = $wpdb->get_blog_prefix() . 'capabilities';
			$sql = $wpdb->prepare( "SELECT /* steadhand:uninstall_map */ meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user_id, $key ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared here; the table is core's.

			$rows = CheckedRead::rows( $sql );
			if ( null === $rows ) {
				$rows = CheckedRead::rows( $sql );
			}

			if ( null === $rows || 1 !== count( $rows ) ) {
				return;
			}

			$map = maybe_unserialize( $rows[0]['meta_value'] ?? null );
			if ( ! is_array( $map ) || ! array_key_exists( self::ROLE, $map ) ) {
				return;
			}

			if ( ! self::holds_another_role( $map ) ) {
				self::revoke_stored_passwords( $user_id );
			}

			unset( $map[ self::ROLE ] );
			foreach ( Capabilities::all() as $capability ) {
				unset( $map[ $capability ] );
			}

			update_user_meta( $user_id, $key, $map );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best-effort: the clean-up of this user stops here and the uninstall goes on.
			// Nothing else to do: the user keeps what it had.
		}
	}

	/**
	 * Revokes every Application Password of a user whose stored map shows the agent role as its only role. Core reads the passwords from
	 * the meta cache, so a failed read can make its delete a no-op. The stored row is therefore read again with a checked read after the
	 * delete, and deleted directly when it still holds passwords or cannot be read.
	 *
	 * @param int $user_id The user ID.
	 * @return void
	 */
	private static function revoke_stored_passwords( int $user_id ): void {
		global $wpdb;

		\WP_Application_Passwords::delete_all_application_passwords( $user_id );

		$rows = CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:uninstall_passwords */ meta_id FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared here; the table is core's.
		if ( null === $rows || array() !== $rows ) {
			delete_user_meta( $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS );
		}
	}

	/**
	 * Whether a stored capability map holds a role other than the agent role. Only a key that is a registered role and is truthy counts,
	 * as WordPress decides a user's roles.
	 *
	 * @param array<mixed> $map The stored capability map.
	 * @return bool
	 */
	private static function holds_another_role( array $map ): bool {
		foreach ( $map as $name => $granted ) {
			if ( $granted && self::ROLE !== $name && is_string( $name ) && wp_roles()->is_role( $name ) ) {
				return true;
			}
		}

		return false;
	}
}
