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
	 * Users are never deleted. On the ordinary path, an account whose object lists the agent role as its only role loses its
	 * application passwords, because those credentials were issued for an agent; an account that holds any other role keeps them.
	 * On the stored path, an account whose object does not list the agent role (its roles did not load, or the role is not
	 * registered) is read from its stored capability map, and loses its passwords only when that map holds nothing but the agent
	 * role and the Steadhand capabilities. Any other key (another role, a direct capability, or a role granted false) keeps them.
	 * On either path the agent role and the Steadhand capabilities are removed.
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
					self::forget_cached_passwords( $user_id );
					\WP_Application_Passwords::delete_all_application_passwords( $user_id );
				}
				$user->remove_role( self::ROLE );

				foreach ( Capabilities::all() as $capability ) {
					$user->remove_cap( $capability );
				}
			} else {
				// The object is missing, is another user's, or was built without its roles (a failed meta read), or the agent role is not
				// registered so the object does not list it. The user is not skipped: the stored map is changed directly. The object is
				// not written afterwards: its map still holds the keys that were just removed, and a write would put them back.
				self::strip_stored_role( $user_id );
			}
		}

		remove_role( self::ROLE );
	}

	/**
	 * Removes the agent role and the Steadhand capabilities from a user's stored capability map. The row is read with a checked read, which
	 * is retried once. A map that cannot be read is left alone: nothing is written without it. A map with no Steadhand key is left alone too.
	 *
	 * The Application Passwords go only when the agent role is in the map and every key of the map is the agent role or a Steadhand
	 * capability (holds_only_steadhand_keys()). Any other key, whatever its value, keeps them: that user is a person who also holds
	 * something else. The passwords are revoked before the map is written, so a failed revoke leaves the agent role in place.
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
			if ( ! is_array( $map ) || ! self::holds_a_steadhand_key( $map ) ) {
				return;
			}

			if ( array_key_exists( self::ROLE, $map ) && self::holds_only_steadhand_keys( $map ) ) {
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

		self::forget_cached_passwords( $user_id );
		\WP_Application_Passwords::delete_all_application_passwords( $user_id );

		$rows = CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:uninstall_passwords */ meta_id FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared here; the table is core's.
		if ( null === $rows || array() !== $rows ) {
			delete_user_meta( $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS );
		}
	}

	/**
	 * Drops the cached copy of a user's meta before core deletes the Application Passwords through it. Core's delete reads the list from the
	 * cache and writes the rest back, so a stale entry that still holds a removed password would be written back. wp_cache_delete() is not
	 * held back by wp_suspend_cache_invalidation().
	 *
	 * @param int $user_id The user ID.
	 * @return void
	 */
	private static function forget_cached_passwords( int $user_id ): void {
		wp_cache_delete( $user_id, 'user_meta' );
	}

	/**
	 * Whether every key of a stored capability map is the agent role or a Steadhand capability (Capabilities::all()). The value of a key
	 * does not matter: a key that is any other name, even one granted false or one that is not a registered role, makes the map a person's.
	 *
	 * @param array<mixed> $map The stored capability map.
	 * @return bool
	 */
	private static function holds_only_steadhand_keys( array $map ): bool {
		$own = array_merge( array( self::ROLE ), Capabilities::all() );

		foreach ( array_keys( $map ) as $key ) {
			if ( ! in_array( (string) $key, $own, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a stored capability map holds the agent role or a Steadhand capability as a key, whatever its value.
	 *
	 * @param array<mixed> $map The stored capability map.
	 * @return bool
	 */
	private static function holds_a_steadhand_key( array $map ): bool {
		foreach ( array_keys( $map ) as $key ) {
			if ( in_array( (string) $key, array_merge( array( self::ROLE ), Capabilities::all() ), true ) ) {
				return true;
			}
		}

		return false;
	}
}
