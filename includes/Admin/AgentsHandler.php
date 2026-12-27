<?php
/**
 * The state-changing actions of the Agents screen: create an agent, add or revoke its Application Passwords, and set its capabilities.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Admin;

use Steadhand\Abilities\Registry;
use Steadhand\Agents;
use Steadhand\Capabilities;
use Steadhand\IpAllowlist;
use Steadhand\Log\CheckedRead;
use Steadhand\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the nine actions of the Agents screen. Every action checks, in this order: the nonce, that the site is not a multisite network,
 * manage_options, that the caller holds no agent role, list_users, and the native WordPress capability for the act (create_users, or
 * edit_user for the target, and delete_user too for a delete). A target must then be a dedicated agent (Agents::is_agent()). Nothing is
 * changed before every check passes.
 * An authorisation failure ends the request with wp_die(); a validation failure or a refusal returns a result whose code names it.
 *
 * The result is an array: 'code' (one of CODES), 'ok' (true for the success codes), 'user_id', 'secret' (for create and add-password
 * only: the new password, shown once by the screen; it is never stored, logged, passed to a hook or put in a redirect) and 'login'
 * (only for create_failed_cleanup: the login the administrator must check on the Users screen).
 *
 * No action lets an exception escape. A listener that throws is caught where Steadhand calls it, and the write it interrupted is either
 * completed and verified or undone. Where Steadhand cannot undo a write, the result says so with a code of its own.
 */
final class AgentsHandler {

	/** The hidden form field that names the action. Its value is one of the ACTION_* constants. */
	public const FIELD = 'steadhand_agents_action';

	/** The field values of the five actions. */
	public const ACTION_CREATE       = 'create';
	public const ACTION_ADD_PASSWORD = 'add_password';
	public const ACTION_REVOKE       = 'revoke_password';
	public const ACTION_REVOKE_ALL   = 'revoke_all';
	public const ACTION_CAPABILITIES = 'set_capabilities';
	public const ACTION_DISABLE      = 'disable';
	public const ACTION_ENABLE       = 'enable';
	public const ACTION_DELETE       = 'delete';
	public const ACTION_IPS          = 'set_ips';

	/** The most Application Passwords one agent may hold. */
	public const MAX_PASSWORDS = 10;

	/** The longest allowed-addresses text that is read, in bytes, before it is parsed. A longer one is refused and nothing is saved. */
	public const IPS_MAX_BYTES = 2000;

	/** The longest label (an Application Password name), in characters (code points, counted with mb_strlen()). */
	public const LABEL_MAX = 60;

	/** The shape of a username that is accepted. Nothing is sanitised: a value that does not match is refused. */
	public const USERNAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,59}\z/';

	/** The shape of an Application Password UUID, as core generates it (lower case). */
	public const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

	/** Result codes of a successful action. */
	public const SUCCESS_CODES = array(
		'created',
		'password_added',
		'password_revoked',
		'passwords_revoked',
		'capabilities_saved',
		'agent_disabled',
		'agent_enabled',
		'agent_enabled_with_connections',
		'agent_deleted',
		'ips_saved',
	);

	/**
	 * Every result code the screen can show. Each code is printed as one fixed, translated notice, never as the request's own text.
	 */
	public const CODES = array(
		'created',
		'password_added',
		'password_revoked',
		'passwords_revoked',
		'capabilities_saved',
		'capabilities_mismatch',
		'capabilities_unverified',
		'invalid_username',
		'username_taken',
		'invalid_label',
		'connect_required',
		'label_taken',
		'too_many_passwords',
		'app_passwords_unavailable',
		'not_agent',
		'password_not_found',
		'create_failed',
		'create_failed_user_kept',
		'create_failed_cleanup',
		'extra_role',
		'password_failed',
		'revoke_failed',
		'connections_unreadable',
		'connections_damaged',
		'capabilities_failed',
		'role_missing',
		'multisite',
		'agent_disabled',
		'agent_enabled',
		'agent_deleted',
		'disable_failed',
		'enable_failed',
		'delete_not_confirmed',
		'delete_has_content',
		'delete_failed',
		'delete_has_content_revoked',
		'not_agent_revoked',
		'agent_disabled_no_password',
		'agent_enabled_with_connections',
		'ips_saved',
		'ips_invalid',
		'ips_failed',
	);

	/**
	 * The codes a redirect can carry: the results of revoke, revoke-all, set-capabilities, disable, enable and delete. The screen reads
	 * only these from the ?agents= query string. The codes of the one-time panel (created, password_added and the refusals of those two
	 * actions) come only from the response to their own POST, so a URL cannot show them.
	 */
	public const REDIRECT_CODES = array(
		'password_revoked',
		'passwords_revoked',
		'password_not_found',
		'revoke_failed',
		'connections_unreadable',
		'connections_damaged',
		'not_agent',
		'capabilities_saved',
		'capabilities_mismatch',
		'capabilities_unverified',
		'capabilities_failed',
		'multisite',
		'agent_disabled',
		'agent_enabled',
		'agent_deleted',
		'disable_failed',
		'enable_failed',
		'delete_not_confirmed',
		'delete_has_content',
		'delete_failed',
		'delete_has_content_revoked',
		'not_agent_revoked',
		'agent_enabled_with_connections',
		'ips_saved',
		'ips_invalid',
		'ips_failed',
	);

	/** How a rollback ended: the user was deleted. */
	private const ROLLED_BACK = 'rolled_back';

	/** How a rollback ended: the user was kept, with no role, no capability and no password, because content is attributed to it. */
	private const KEPT = 'kept';

	/** How a rollback ended: a step failed, so the user may still hold a role or a password. The administrator must check it. */
	private const CLEANUP = 'cleanup';

	/**
	 * Constructor.
	 *
	 * @param Registry      $registry The ability registry. Its abilities decide which capabilities the screen offers.
	 * @param bool|null     $network  Test seam only. Null, the value Plugin always uses, asks is_multisite(). A test passes true to take the
	 *                                multisite branch on a single-site test install. It is not a filter, and nothing in production sets it.
	 * @param string[]|null $offered  Test seam only. Null, the value Plugin always uses, offers every capability a registered ability uses.
	 *                                A test passes a list to offer exactly those (plus steadhand_connect), for example one without
	 *                                steadhand_settings, so the handling of a capability the screen does not offer can be tested. Nothing in
	 *                                production sets it.
	 */
	public function __construct( private Registry $registry, private ?bool $network = null, private ?array $offered = null ) {}

	/**
	 * The nonce action for one of the actions. A target user is named in the action where there is one, so a nonce for one user
	 * is refused for another.
	 *
	 * @param string $action  One of the ACTION_* constants.
	 * @param int    $user_id Target user ID, or 0 for create.
	 * @return string
	 */
	public static function nonce_action( string $action, int $user_id = 0 ): string {
		return 0 === $user_id ? 'steadhand_agents_' . $action : 'steadhand_agents_' . $action . '_' . $user_id;
	}

	/**
	 * Whether this install is a multisite network. Agent management is not available on a network (SPEC D13), so every action is refused.
	 *
	 * @return bool
	 */
	public function is_network(): bool {
		return $this->network ?? is_multisite();
	}

	/**
	 * The capabilities the screen offers: steadhand_connect, plus every Steadhand capability that a registered ability needs.
	 *
	 * @return string[] In canonical order.
	 */
	public function offered_capabilities(): array {
		$offered = $this->offered ?? $this->registry->capabilities_used();
		$offered = array_unique( array_merge( array( Capabilities::CONNECT ), $offered ) );

		return array_values( array_intersect( Capabilities::all(), $offered ) );
	}

	/**
	 * Creates a dedicated agent with its first Application Password.
	 *
	 * $capabilities decides the agent's Steadhand capabilities. Null gives the role's defaults, and no user-level capability is written.
	 * An array is the list of checked boxes: only strings are read, and every Steadhand capability (Capabilities::all()) is written. An
	 * offered one is written as true when it was checked and as false when it was not; a capability that is not offered is always
	 * written as false, so a grant something else made to the agent role never reaches the agent. So an empty array gives an agent that
	 * cannot do anything.
	 *
	 * The order is: the login count and the first strict check (the user holds only the agent role), then the capability writes, which
	 * are read back, then the Application Password, then the steadhand_agent_created action, then the final strict check against the
	 * posted values. Each check is made on the user as it is then. The capability writes come before the password, so a refused agent
	 * never holds one. A failed check, or a listener that throws, rolls the request back (see roll_back()) and refuses. No password is
	 * returned then. This method does not fire steadhand_agent_capabilities_changed.
	 *
	 * When $capabilities is an array and steadhand_connect is not checked, the create is refused with connect_required before anything is
	 * written: a new agent makes its first connection, so it must be able to connect. To make an agent that cannot connect, create it and
	 * then disable it.
	 *
	 * @param string            $nonce        The nonce from the form.
	 * @param string            $username     The requested login name, after wp_unslash().
	 * @param string            $label        The label of the first Application Password, after wp_unslash().
	 * @param array<mixed>|null $capabilities Null for the role's defaults, or the checked capability names from the form.
	 * @return array{code: string, ok: bool, user_id: int, secret: ?array{username: string, password: string}}
	 */
	public function create( string $nonce, string $username, string $label, ?array $capabilities = null ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_CREATE ), 'create_users' );
		if ( null !== $refused ) {
			return $refused;
		}

		// Null keeps the role's defaults. An array becomes an explicit true or false for every Steadhand capability (Capabilities::all()):
		// the offered ones with the posted value, and the rest false.
		$values = null === $capabilities ? null : $this->values_from( $capabilities );

		if ( 1 !== preg_match( self::USERNAME_PATTERN, $username ) || ! validate_username( $username ) ) {
			return $this->result( 'invalid_username' );
		}

		if ( username_exists( $username ) ) {
			return $this->result( 'username_taken' );
		}

		if ( ! self::is_valid_label( $label ) ) {
			return $this->result( 'invalid_label' );
		}

		// Creating an agent makes its first connection, so Connect must be ticked. A new agent that cannot connect is made by creating it
		// and then disabling it. Refused before anything is created. A marker-less create (null) keeps the role's defaults and is not refused here.
		if ( null !== $values && true !== ( $values[ Capabilities::CONNECT ] ?? null ) ) {
			return $this->result( 'connect_required' );
		}

		// Without the role, wp_insert_user() gives the new user no role at all. Refuse before anything is created.
		if ( null === get_role( Roles::ROLE ) ) {
			return $this->result( 'role_missing' );
		}

		if ( ! wp_is_application_passwords_available() ) {
			return $this->result( 'app_passwords_unavailable' );
		}

		// The ID of the new user is taken from the first action core fires after the user's row is written, which runs before any
		// listener of user_register or set_user_role. So a listener that throws later cannot hide the user from the rollback.
		$new_id  = 0;
		$capture = static function ( $password, $user_id ) use ( &$new_id ): void {
			if ( 0 === $new_id ) {
				$new_id = (int) $user_id;
			}
		};
		add_action( 'wp_set_password', $capture, PHP_INT_MIN, 2 );

		try {
			$inserted = wp_insert_user(
				array(
					'user_login'           => $username,
					// Random and never shown or stored elsewhere. The agent cannot sign in with it, because Lockdown refuses password sign-in.
					'user_pass'            => wp_generate_password( 64, true, true ),
					'role'                 => Roles::ROLE,
					'show_admin_bar_front' => 'false',
				)
			);

			if ( is_wp_error( $inserted ) || $inserted < 1 ) {
				return $this->after_failed_insert( $new_id, $username );
			}

			return $this->verify_new_agent( (int) $inserted, $username, $label, $values );
		} catch ( \Throwable ) {
			return $this->after_failed_insert( $new_id, $username );
		} finally {
			remove_action( 'wp_set_password', $capture, PHP_INT_MIN );
		}
	}

	/**
	 * The checks and writes after the user row exists: the login count, the new user's state, the capability writes (when $values is
	 * not null), the first Application Password, the steadhand_agent_created action, and the final check. Every refusal rolls the user
	 * back through refuse().
	 *
	 * @param int                     $user_id  The new user.
	 * @param string                  $username The posted login.
	 * @param string                  $label    The label of the first Application Password.
	 * @param array<string,bool>|null $values   Each Steadhand capability and the value it is written with (values_from()), or null for the role's defaults.
	 * @return array{code: string, ok: bool, user_id: int, secret: ?array{username: string, password: string}}
	 */
	private function verify_new_agent( int $user_id, string $username, string $label, ?array $values ): array {
		// Two requests can pass username_exists() together, and user_login has no unique index. Count the login again. A count that
		// cannot be read is a refusal.
		$count = $this->login_count( $username );
		if ( null === $count ) {
			return $this->refuse( $user_id, 'create_failed', $username );
		}

		if ( $count > 1 ) {
			return $this->refuse( $user_id, 'username_taken', $username );
		}

		// Before any capability is written, so the user must still hold only the agent role.
		$user    = $this->fresh_user( $user_id );
		$problem = $this->new_user_problem( $user, $username );
		if ( null !== $problem ) {
			return $this->refuse( $user_id, $problem, $username );
		}

		if ( null === $user || ! wp_is_application_passwords_available_for_user( $user ) ) {
			return $this->refuse( $user_id, 'app_passwords_unavailable', $username );
		}

		// The capabilities are written before the password, so a refused agent never holds one.
		if ( null !== $values && ! $this->grant_capabilities( $user_id, $values ) ) {
			return $this->refuse( $user_id, 'create_failed', $username );
		}

		$this->forget_cached_passwords( $user_id );
		$created = \WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => $label ) );
		if ( is_wp_error( $created ) ) {
			return $this->refuse( $user_id, 'password_failed', $username );
		}

		list( $password ) = $created;

		try {
			/**
			 * Fires after a Steadhand agent was created with its first Application Password, before the final check.
			 *
			 * The password is not passed. Listeners can read the user and the label, and nothing else of the secret. A listener can
			 * change the user, and the final check then refuses it. So the action may fire for an agent that is then rolled back.
			 *
			 * @param int    $user_id The new agent's user ID.
			 * @param string $label   The label of its first Application Password (the agent label in the change log).
			 */
			do_action( 'steadhand_agent_created', $user_id, $label );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The comment below says why the catch is empty.
			// A listener must not break the action. The final check below decides, whatever the listener did.
		}

		// The final check is the same strict check, on the user as it is now, against the posted values.
		$problem = $this->new_user_problem( $this->fresh_user( $user_id ), $username, $values );
		if ( null !== $problem ) {
			return $this->refuse( $user_id, $problem, $username );
		}

		return $this->result(
			'created',
			$user_id,
			array(
				'username' => $username,
				'password' => $password,
			)
		);
	}

	/**
	 * The result of a create whose insert failed or threw. When the user's ID was seen, the user is rolled back like any other refusal.
	 * When it was not seen, nothing is deleted: this request cannot show which user, if any, it made, so a login that exists is
	 * reported for the administrator to check.
	 *
	 * @param int    $user_id  The ID seen after the insert, or 0.
	 * @param string $username The posted login.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	private function after_failed_insert( int $user_id, string $username ): array {
		if ( $user_id > 0 ) {
			return $this->refuse( $user_id, 'create_failed', $username );
		}

		$left_behind = self::quietly(
			static fn(): bool => false !== username_exists( $username ),
			true
		);

		return $left_behind
			? $this->result( 'create_failed_cleanup', 0, null, $username )
			: $this->result( 'create_failed' );
	}

	/**
	 * Adds an Application Password to a dedicated agent.
	 *
	 * @param string $nonce   The nonce from the form.
	 * @param int    $user_id The agent.
	 * @param string $label   The new password's label, after wp_unslash().
	 * @return array{code: string, ok: bool, user_id: int, secret: ?array{username: string, password: string}}
	 */
	public function add_password( string $nonce, int $user_id, string $label ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_ADD_PASSWORD, $user_id ), 'edit_user', $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		$user = $this->agent( $user_id );
		if ( null === $user ) {
			return $this->result( 'not_agent' );
		}

		// Refused before anything is created: a password made for a disabled agent would be a connection that the status does not show.
		if ( ! Capabilities::user_has( $user, Capabilities::CONNECT ) ) {
			return $this->result( 'agent_disabled_no_password', $user_id );
		}

		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return $this->result( 'app_passwords_unavailable' );
		}

		if ( ! self::is_valid_label( $label ) ) {
			return $this->result( 'invalid_label' );
		}

		// The limit and the label are decided on a checked read. A failed read is not an empty list, so it refuses: a limit cannot be passed
		// because the connections could not be counted.
		$existing = $this->stored_passwords( $user_id );
		if ( null === $existing ) {
			return $this->result( $this->unreadable_code( $user_id ), $user_id );
		}

		if ( count( $existing ) >= self::MAX_PASSWORDS ) {
			return $this->result( 'too_many_passwords' );
		}

		if ( self::named( $existing, $label ) > 0 ) {
			return $this->result( 'label_taken' );
		}

		// The UUID of the password is taken from core's action, which fires once the password is saved. If a listener throws after that,
		// the password is revoked by its UUID.
		$saved_uuid = '';
		$capture    = static function ( $target, $item ) use ( &$saved_uuid, $user_id ): void {
			if ( '' === $saved_uuid && (int) $target === $user_id && is_array( $item ) ) {
				$saved_uuid = (string) ( $item['uuid'] ?? '' );
			}
		};
		add_action( 'wp_create_application_password', $capture, PHP_INT_MIN, 2 );

		try {
			$this->forget_cached_passwords( $user_id );
			$created = \WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => $label ) );
		} catch ( \Throwable ) {
			return '' === $saved_uuid
				? $this->result( 'password_failed', $user_id )
				: ( $this->revoke_one( $user_id, $saved_uuid ) ? $this->result( 'password_failed', $user_id ) : $this->result( 'revoke_failed', $user_id ) );
		} finally {
			remove_action( 'wp_create_application_password', $capture, PHP_INT_MIN );
		}

		if ( is_wp_error( $created ) ) {
			return $this->result( 'password_failed', $user_id );
		}

		list( $password, $item ) = $created;
		$uuid                    = (string) $item['uuid'];

		// Re-check after the write. Two requests can pass the limits together, and the target may have changed. A failed check revokes
		// the password this request made and shows nothing. If that revoke fails, the password may still work, and the screen says so.
		$fresh = $this->fresh_user( $user_id );
		if ( null === $fresh || ! Agents::is_agent( $fresh ) ) {
			return $this->undo_add( $user_id, $uuid, 'not_agent' );
		}

		// A disable that ran during the request (before this check) leaves the password without a connect to go with it.
		if ( ! Capabilities::user_has( $fresh, Capabilities::CONNECT ) ) {
			return $this->undo_add( $user_id, $uuid, 'agent_disabled_no_password' );
		}

		$passwords = $this->stored_passwords( $user_id );
		if ( null === $passwords ) {
			return $this->undo_add( $user_id, $uuid, $this->unreadable_code( $user_id ) );
		}

		if ( count( $passwords ) > self::MAX_PASSWORDS ) {
			return $this->undo_add( $user_id, $uuid, 'too_many_passwords' );
		}

		if ( self::named( $passwords, $label ) > 1 ) {
			return $this->undo_add( $user_id, $uuid, 'label_taken' );
		}

		return $this->result(
			'password_added',
			$user_id,
			array(
				'username' => $user->user_login,
				'password' => $password,
			)
		);
	}

	/**
	 * Revokes one Application Password of a dedicated agent. The UUID must be a well-formed UUID that belongs to that agent.
	 *
	 * @param string $nonce   The nonce from the form.
	 * @param int    $user_id The agent.
	 * @param string $uuid    The password's UUID, after wp_unslash().
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	public function revoke( string $nonce, int $user_id, string $uuid ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_REVOKE, $user_id ), 'edit_user', $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		if ( null === $this->agent( $user_id ) ) {
			return $this->result( 'not_agent' );
		}

		if ( 1 !== preg_match( self::UUID_PATTERN, $uuid ) ) {
			return $this->result( 'password_not_found', $user_id );
		}

		// Ownership is decided from the stored password row, read with a checked read. A failed read is not a password that is missing.
		// A password saved without a UUID gets one from core's reader, which saves the row, so it can then be revoked by its UUID. The repair is
		// a save through core, so a listener that throws during it must not escape the revoke: the stored read below decides the result.
		self::quietly(
			function () use ( $user_id ): bool {
				$this->repair_uuid_less_passwords( $user_id );

				return true;
			}
		);

		$uuids = $this->stored_password_uuids( $user_id );
		if ( null === $uuids ) {
			return $this->result( 'revoke_failed', $user_id );
		}

		if ( ! in_array( $uuid, $uuids, true ) ) {
			return $this->result( 'password_not_found', $user_id );
		}

		return $this->revoke_one( $user_id, $uuid )
			? $this->result( 'password_revoked', $user_id )
			: $this->result( 'revoke_failed', $user_id );
	}

	/**
	 * Revokes every Application Password of a dedicated agent.
	 *
	 * @param string $nonce   The nonce from the form.
	 * @param int    $user_id The agent.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	public function revoke_all( string $nonce, int $user_id ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_REVOKE_ALL, $user_id ), 'edit_user', $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		if ( null === $this->agent( $user_id ) ) {
			return $this->result( 'not_agent' );
		}

		return self::quietly( fn(): bool => $this->revoke_every_password( $user_id ) )
			? $this->result( 'passwords_revoked', $user_id )
			: $this->result( 'revoke_failed', $user_id );
	}

	/**
	 * Sets the capabilities of a dedicated agent. $posted holds the names of the boxes that were checked. Only offered capabilities are
	 * read from it; every other name is ignored. Each offered capability is set to an explicit true or false, and the stored value is
	 * read back to check it. The user is re-read just before the writes and again after them, and must be a dedicated agent both times.
	 *
	 * @param string   $nonce   The nonce from the form.
	 * @param int      $user_id The agent.
	 * @param string[] $posted  The checked capability names.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	public function set_capabilities( string $nonce, int $user_id, array $posted ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_CAPABILITIES, $user_id ), 'edit_user', $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		if ( null === $this->agent( $user_id ) ) {
			return $this->result( 'not_agent' );
		}

		$checked = array_values( array_filter( $posted, 'is_string' ) );
		$values  = array();
		foreach ( $this->offered_capabilities() as $capability ) {
			$values[ $capability ] = in_array( $capability, $checked, true );
		}

		$current = $this->fresh_user( $user_id );
		if ( null === $current || ! Agents::is_agent( $current ) ) {
			return $this->result( 'not_agent', $user_id );
		}

		try {
			foreach ( $values as $capability => $grant ) {
				$current->add_cap( $capability, $grant );
			}

			$fresh = $this->fresh_user( $user_id );
		} catch ( \Throwable ) {
			// A listener threw while the writes were made. Whether they all landed is not known, so nothing is claimed.
			return $this->result( 'capabilities_failed', $user_id );
		}

		if ( null === $fresh ) {
			return $this->result( 'capabilities_failed', $user_id );
		}

		// The writes are made. A user who is no longer a dedicated agent now grants nothing, and the screen says so.
		if ( ! Agents::is_agent( $fresh ) ) {
			return $this->result( 'capabilities_unverified', $user_id );
		}

		foreach ( $values as $capability => $grant ) {
			if ( Capabilities::user_has( $fresh, $capability ) !== $grant ) {
				return $this->result( 'capabilities_mismatch', $user_id );
			}
		}

		try {
			/**
			 * Fires after an agent's capabilities were saved.
			 *
			 * @param int                $user_id      The agent.
			 * @param array<string,bool> $capabilities The offered capabilities and the values they were saved with.
			 */
			do_action( 'steadhand_agent_capabilities_changed', $user_id, $values );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The comment below says why the catch is empty.
			// A listener must not break the action. The capabilities are saved either way.
		}

		return $this->result( 'capabilities_saved', $user_id );
	}

	/**
	 * Saves an agent's allowed IP addresses (SPEC §4.1, D28). The text has one entry per line and is read as a whole: when any line is
	 * refused, or there are more entries than a list may hold, nothing is saved.
	 *
	 * Saving never fails open. A non-empty list is written with one update, and the stored value is read back; a read-back that cannot be
	 * read is read once more. When the list does not match afterwards, and the stored value shows no list or cannot be read, it is
	 * replaced by a value that reads as unreadable, so the agent is refused and not left with no list.
	 * Empty text removes the list, which turns the check off. When the stored list is unreadable, empty text removes it only if $clear is
	 * true (the form's "Remove the list and allow any address" box). The steadhand_agent_ips_changed action fires only when the stored
	 * list changed.
	 *
	 * @param string $nonce   The nonce from the form.
	 * @param int    $user_id The agent.
	 * @param string $raw     The ips field as it was sent, before wp_unslash(). It is unslashed here, once.
	 * @param bool   $clear   Whether the administrator asked to remove an unreadable list.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	public function set_ips( string $nonce, int $user_id, string $raw, bool $clear = false ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_IPS, $user_id ), 'edit_user', $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		if ( null === $this->agent( $user_id ) ) {
			return $this->result( 'not_agent' );
		}

		if ( strlen( $raw ) > self::IPS_MAX_BYTES ) {
			return $this->result( 'ips_invalid', $user_id );
		}

		$parsed = IpAllowlist::parse( wp_unslash( $raw ) );
		if ( array() !== $parsed['errors'] ) {
			return $this->result( 'ips_invalid', $user_id );
		}

		$entries = $parsed['entries'];
		// Null when the stored value is unreadable. The unreadable list is removed only when the administrator asked for that.
		$before = $this->stored_ips( $user_id );
		if ( array() === $entries && null === $before && ! $clear ) {
			return $this->result( 'ips_invalid', $user_id );
		}

		$this->write_ips( $user_id, $entries );
		$stored = $this->stored_ips( $user_id );
		if ( null === $stored && array() !== $entries ) {
			// Null is a failed read, a corrupt value or two rows. A failed read does not show the stored state, so read once more before deciding.
			$stored = $this->stored_ips( $user_id );
		}

		if ( $stored !== $entries ) {
			// A non-empty list that did not land must not leave the agent with no list, and a read-back that still cannot be read does not
			// show that the list landed. Either way the unreadable value is stored, so the agent is refused. When the read-back shows the
			// previous list, that list is left as it is. The marker can replace a good previous list, or the new list if it landed, which is the safe direction.
			if ( array() !== $entries && ( array() === $stored || null === $stored ) ) {
				$this->write_unreadable( $user_id );
			}

			return $this->result( 'ips_failed', $user_id );
		}

		if ( null === $before || $before !== $entries ) {
			try {
				/**
				 * Fires after an agent's allowed IP addresses were saved and the stored list changed.
				 *
				 * @param int      $user_id  The agent.
				 * @param string[] $entries The saved entries, in canonical form. Empty when the list was turned off.
				 * @param string[] $previous The entries before the save. Empty when there was no list, or it was unreadable.
				 */
				do_action( 'steadhand_agent_ips_changed', $user_id, $entries, $before ?? array() );
			} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The save stands whatever a listener does.
				// A listener must not break the action. The list is saved either way.
			}
		}

		return $this->result( 'ips_saved', $user_id );
	}

	/**
	 * The stored list read back, or null when it is unreadable or the read itself throws. Null refuses the agent, so it is never read as "no list".
	 *
	 * @param int $user_id The agent.
	 * @return string[]|null
	 */
	private function stored_ips( int $user_id ): ?array {
		try {
			return IpAllowlist::for_user( $user_id );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Writes the list: one update for a non-empty list, and a delete for an empty one. A listener that throws is caught here; the caller reads the
	 * stored value back and decides from that.
	 *
	 * @param int      $user_id The agent.
	 * @param string[] $entries The canonical entries, or an empty array to remove the list.
	 */
	private function write_ips( int $user_id, array $entries ): void {
		try {
			if ( array() === $entries ) {
				delete_user_meta( $user_id, IpAllowlist::META_KEY );
			} else {
				update_user_meta( $user_id, IpAllowlist::META_KEY, $entries );
			}
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The read-back decides what is stored.
			// Nothing is claimed here. The caller reads the stored value back.
		}
	}

	/**
	 * Stores a value that IpAllowlist::for_user() reads as unreadable, so that a failed save refuses the agent. The value is a string,
	 * which is not a list.
	 *
	 * @param int $user_id The agent.
	 */
	private function write_unreadable( int $user_id ): void {
		try {
			update_user_meta( $user_id, IpAllowlist::META_KEY, 'unreadable' );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Nothing more can be done if the store refuses.
			// Nothing more can be done here.
		}
	}

	/**
	 * Disables a dedicated agent. The steps are: store steadhand_connect as false, revoke every Application Password, then read the user
	 * and its passwords again. The agent is disabled only when both read back as they should; otherwise the result says the agent may
	 * still be able to connect. Its other Steadhand capabilities, its user account, its content and its change-log entries are left as
	 * they are. The steadhand_agent_disabled action fires only after the check passes, and a listener that throws does not change the result.
	 *
	 * @param string $nonce   The nonce from the form.
	 * @param int    $user_id The agent.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	public function disable( string $nonce, int $user_id ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_DISABLE, $user_id ), 'edit_user', $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		if ( null === $this->agent( $user_id ) ) {
			return $this->result( 'not_agent' );
		}

		// Both steps are attempted even if one fails: each one only removes access, and the check below decides the result.
		self::quietly( fn(): bool => $this->set_connect( $user_id, false ) );
		self::quietly( fn(): bool => $this->revoke_every_password( $user_id ) );

		$fresh = $this->fresh_user( $user_id );
		// The passwords are read with a checked read: a failed read is not a list with no passwords in it.
		if ( null === $fresh || ! self::connect_is( $fresh, false ) || array() !== $this->stored_passwords( $user_id ) ) {
			return $this->result( 'disable_failed', $user_id );
		}

		try {
			/**
			 * Fires after a dedicated agent was disabled: its steadhand_connect is stored as false and it holds no Application Password.
			 *
			 * @param \WP_User $agent The agent.
			 */
			do_action( 'steadhand_agent_disabled', $fresh );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The comment below says why the catch is empty.
			// A listener must not break the action. The agent is disabled either way.
		}

		return $this->result( 'agent_disabled', $user_id );
	}

	/**
	 * Enables a dedicated agent: stores steadhand_connect as true, then reads it back. It creates no Application Password, so the agent
	 * still has no connection afterwards when it had none, and the administrator must add one. The result is agent_enabled then, and
	 * agent_enabled_with_connections when it still holds connections (which work again). The steadhand_agent_enabled action fires only after the
	 * read-back passes, and a listener that throws does not change the result.
	 *
	 * @param string $nonce   The nonce from the form.
	 * @param int    $user_id The agent.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	public function enable( string $nonce, int $user_id ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_ENABLE, $user_id ), 'edit_user', $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		if ( null === $this->agent( $user_id ) ) {
			return $this->result( 'not_agent' );
		}

		// The connections are read before the change. A failed read is refused, not taken for none: the agent is not enabled, and the
		// administrator is told that the connections could not be read.
		$connections = $this->stored_passwords( $user_id );
		if ( null === $connections ) {
			return $this->result( $this->unreadable_code( $user_id ), $user_id );
		}

		self::quietly( fn(): bool => $this->set_connect( $user_id, true ) );

		$fresh = $this->fresh_user( $user_id );
		if ( null === $fresh || ! self::connect_is( $fresh, true ) ) {
			return $this->result( 'enable_failed', $user_id );
		}

		// The notice depends on whether the agent still holds connections: they work again, and an agent with none must be given one.
		$code = array() === $connections ? 'agent_enabled' : 'agent_enabled_with_connections';

		try {
			/**
			 * Fires after a dedicated agent was enabled: its steadhand_connect is stored as true. The agent may still hold no Application Password.
			 *
			 * @param \WP_User $agent The agent.
			 */
			do_action( 'steadhand_agent_enabled', $fresh );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The comment below says why the catch is empty.
			// A listener must not break the action. The agent is enabled either way.
		}

		return $this->result( $code, $user_id );
	}

	/**
	 * Deletes a dedicated agent's user account. The request must be confirmed, and needs delete_user for the agent as well as edit_user.
	 * The agent must hold no posts and no links: a refusal for that changes nothing, and the result says to disable the agent instead.
	 * Otherwise every Application Password is revoked. Then the user is read again: it must still be a dedicated agent, and it must still
	 * hold no posts and no links, or the result is delete_has_content_revoked (the passwords stay revoked and nothing else changes). Only
	 * then is the user deleted, with no reassign target. Core's delete would remove what is attributed to the user, so delete_user()
	 * guards it: no post is deleted with the user, and a link or a role that appears at the last moment stops the delete. The user must be
	 * gone when read again, even when a listener throws after the row is removed. The steadhand_agent_deleted action fires only after
	 * that, with the user ID and the login.
	 *
	 * @param string $nonce     The nonce from the form.
	 * @param int    $user_id   The agent.
	 * @param bool   $confirmed Whether the confirmation box was ticked.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	public function delete( string $nonce, int $user_id, bool $confirmed ): array {
		$refused = $this->guard( $nonce, self::nonce_action( self::ACTION_DELETE, $user_id ), 'edit_user', $user_id, 'delete_user' );
		if ( null !== $refused ) {
			return $refused;
		}

		$agent = $this->agent( $user_id );
		if ( null === $agent ) {
			return $this->result( 'not_agent' );
		}

		if ( ! $confirmed ) {
			return $this->result( 'delete_not_confirmed', $user_id );
		}

		// The first check comes before any change, so a refusal for content changes nothing.
		if ( self::quietly( fn(): bool => $this->holds_attributed_content( $user_id ), true ) ) {
			return $this->result( 'delete_has_content', $user_id );
		}

		$login = $agent->user_login;

		if ( ! self::quietly( fn(): bool => $this->revoke_every_password( $user_id ) ) ) {
			return $this->result( 'revoke_failed', $user_id );
		}

		// Revoking ran listeners, which may have changed the user or attributed content to it. Immediately before the delete the user must
		// still be a dedicated agent and must hold no content. A refusal here changes nothing more: the passwords are already revoked.
		$current = $this->fresh_user( $user_id );
		if ( null === $current || ! Agents::is_agent( $current ) ) {
			return $this->result( 'not_agent_revoked', $user_id );
		}

		if ( self::quietly( fn(): bool => $this->holds_attributed_content( $user_id ), true ) ) {
			return $this->result( 'delete_has_content_revoked', $user_id );
		}

		// The delete itself is guarded (see delete_user()): core deletes no post with the user, and a content or role change made at the
		// last moment stops the delete before anything is removed.
		$outcome = $this->delete_user( $user_id, true );
		if ( 'content' === $outcome ) {
			return $this->result( 'delete_has_content_revoked', $user_id );
		}

		if ( 'not_agent' === $outcome ) {
			return $this->result( 'not_agent_revoked', $user_id );
		}

		if ( 'deleted' !== $outcome ) {
			return $this->result( 'delete_failed', $user_id );
		}

		try {
			/**
			 * Fires after a dedicated agent's user account was deleted. The user no longer exists, so only its ID and login are passed.
			 *
			 * @param int    $user_id    The ID of the deleted user.
			 * @param string $user_login The login the user had.
			 */
			do_action( 'steadhand_agent_deleted', $user_id, $login );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The comment below says why the catch is empty.
			// A listener must not break the action. The user is deleted either way.
		}

		return $this->result( 'agent_deleted' );
	}

	/**
	 * Stores steadhand_connect on a dedicated agent, as an explicit true or false. The user is read again first and must still be a
	 * dedicated agent. The write is not read back here; the caller checks it.
	 *
	 * @param int  $user_id The agent.
	 * @param bool $grant   The value to store.
	 * @return bool False when the user is not a dedicated agent or the write throws.
	 */
	private function set_connect( int $user_id, bool $grant ): bool {
		$user = $this->fresh_user( $user_id );
		if ( null === $user || ! Agents::is_agent( $user ) ) {
			return false;
		}

		$user->add_cap( Capabilities::CONNECT, $grant );

		return true;
	}

	/**
	 * Whether a user stores steadhand_connect as exactly the given value. A missing stored value is neither true nor false here, so it
	 * does not match either.
	 *
	 * @param \WP_User $user  The user, read fresh.
	 * @param bool     $grant The value expected.
	 * @return bool
	 */
	private static function connect_is( \WP_User $user, bool $grant ): bool {
		return ( $user->caps[ Capabilities::CONNECT ] ?? null ) === $grant;
	}

	/**
	 * Whether a label may name an Application Password. It is 1 to 60 characters (code points, by mb_strlen()) on one line, and it
	 * must be valid UTF-8 with no control, format or line- or paragraph-separator characters (\p{Cc}, \p{Cf}, \p{Zl}, \p{Zp}), so no
	 * right-to-left override, zero-width character or NUL. It may not start or end with a separator or space character (\p{Z}, which
	 * includes NBSP and U+3000). It must also be unchanged by sanitize_text_field(), which removes markup. A label that would be changed
	 * is refused, not fixed.
	 *
	 * @param string $label The label, after wp_unslash().
	 * @return bool
	 */
	public static function is_valid_label( string $label ): bool {
		// preg_match() returns false, not 1, for a string that is not valid UTF-8.
		if ( '' === $label || 1 !== preg_match( '//u', $label ) ) {
			return false;
		}

		if ( mb_strlen( $label, 'UTF-8' ) > self::LABEL_MAX ) {
			return false;
		}

		// Any result other than 0 refuses: 1 is a match, and false is a pattern error. Neither may pass.
		if ( 0 !== preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $label ) ) {
			return false;
		}

		if ( 0 !== preg_match( '/^\p{Z}|\p{Z}\z/u', $label ) ) {
			return false;
		}

		return sanitize_text_field( $label ) === $label;
	}

	/**
	 * Checks the request before any change. Nonce first, then the multisite refusal, then manage_options, then the agent-role rule, then
	 * list_users, then the native capability.
	 *
	 * @param string $nonce        The nonce from the form.
	 * @param string $nonce_action The nonce action the form was made with.
	 * @param string $capability   The native WordPress capability for the act.
	 * @param int    $object_id    The target user for edit_user, or 0 for a check without an object.
	 * @param string $second       A second native capability that must also pass for the same object, or '' for none (delete_user for a delete).
	 * @return array{code: string, ok: bool, user_id: int, secret: null}|null Null when every check passes. A multisite install returns the
	 *                                                                         'multisite' result. Any other failure ends the request with wp_die().
	 */
	private function guard( string $nonce, string $nonce_action, string $capability, int $object_id = 0, string $second = '' ): ?array {
		if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
			wp_die( esc_html__( 'Your request could not be verified. Reload the page and try again.', 'steadhand' ), esc_html__( 'Not allowed', 'steadhand' ), array( 'response' => 403 ) );
		}

		if ( $this->is_network() ) {
			return $this->result( 'multisite', $object_id );
		}

		if ( ! current_user_can( 'manage_options' ) || Agents::holds_agent_role( wp_get_current_user() ) || ! current_user_can( 'list_users' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'steadhand' ), esc_html__( 'Forbidden', 'steadhand' ), array( 'response' => 403 ) );
		}

		$allowed = 0 === $object_id ? current_user_can( $capability ) : current_user_can( $capability, $object_id );
		if ( $allowed && '' !== $second ) {
			$allowed = current_user_can( $second, $object_id );
		}

		if ( ! $allowed ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'steadhand' ), esc_html__( 'Forbidden', 'steadhand' ), array( 'response' => 403 ) );
		}

		return null;
	}

	/**
	 * The target as a dedicated agent, or null: a user ID that is not a dedicated agent (an administrator, a mixed-role user, a
	 * user that does not exist, or ID 0) is refused by every action.
	 *
	 * @param int $user_id The target user ID.
	 * @return \WP_User|null
	 */
	private function agent( int $user_id ): ?\WP_User {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		// A user object for another ID is refused: it cannot be checked as this agent.
		return $user instanceof \WP_User && (int) $user->ID === $user_id && Agents::is_agent( $user ) ? $user : null;
	}

	/**
	 * The user, read again from the database (the user cache is cleared first), or null when it does not exist or is not the user asked for.
	 *
	 * @param int $user_id The user ID.
	 * @return \WP_User|null
	 */
	private function fresh_user( int $user_id ): ?\WP_User {
		clean_user_cache( $user_id );
		$user = get_userdata( $user_id );

		return $user instanceof \WP_User && $user->exists() && (int) $user->ID === $user_id ? $user : null;
	}

	/**
	 * The values a list of checked boxes sets, for every Steadhand capability in Capabilities::all(). Only strings are read. An offered
	 * capability maps to whether its name was in the list. Every other capability maps to false, so it is written as an explicit false
	 * and nothing the agent role grants reaches the agent. Only the names of Capabilities::all() are keys, so a name that is not a
	 * Steadhand capability is never written. Do not narrow this to the offered names: the explicit false is what stops a capability granted
	 * to the role from reaching the new agent.
	 *
	 * @param array<mixed> $checked The posted values. Anything that is not a string is ignored.
	 * @return array<string,bool>
	 */
	private function values_from( array $checked ): array {
		$names   = array_values( array_filter( $checked, 'is_string' ) );
		$offered = $this->offered_capabilities();
		$values  = array();
		foreach ( Capabilities::all() as $capability ) {
			$values[ $capability ] = in_array( $capability, $offered, true ) && in_array( $capability, $names, true );
		}

		return $values;
	}

	/**
	 * Writes every Steadhand capability of a new agent, each with its value, and reads them back. The writes must stick: the user must
	 * still be a dedicated agent, and every capability must read back as the value it was written with. A throw is a failure.
	 *
	 * @param int                $user_id The new user.
	 * @param array<string,bool> $values  Each Steadhand capability and the value it is written with (values_from()).
	 * @return bool True when every write is in place and checked.
	 */
	private function grant_capabilities( int $user_id, array $values ): bool {
		try {
			$user = $this->fresh_user( $user_id );
			if ( null === $user ) {
				return false;
			}

			foreach ( $values as $capability => $grant ) {
				$user->add_cap( $capability, $grant );
			}

			$fresh = $this->fresh_user( $user_id );
			if ( null === $fresh || ! Agents::is_agent( $fresh ) ) {
				return false;
			}

			foreach ( $values as $capability => $grant ) {
				if ( Capabilities::user_has( $fresh, $capability ) !== $grant ) {
					return false;
				}
			}

			return true;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Why a new user fails the strict check, or null when it passes. The login must be the posted one, and the user's stored roles and
	 * capabilities must be exactly the expected ones (holds_only_agent_role()). A user that stores anything outside the expected set gets
	 * 'extra_role'. Any other failure (a missing user, a wrong login, a missing role, a wrong value) gets 'create_failed'.
	 *
	 * @param \WP_User|null           $user     The user as it is now.
	 * @param string                  $username The posted login.
	 * @param array<string,bool>|null $values   Every Steadhand capability and the value the user must store (values_from()), or null for the role's defaults.
	 * @return string|null
	 */
	private function new_user_problem( ?\WP_User $user, string $username, ?array $values = null ): ?string {
		if ( null === $user || $user->user_login !== $username ) {
			return 'create_failed';
		}

		if ( self::holds_only_agent_role( $user, $values ) ) {
			return null;
		}

		return self::holds_anything_else( $user, $values ) ? 'extra_role' : 'create_failed';
	}

	/**
	 * The stored capability map a new agent must have: the agent role set to true, and, when values were posted, each Steadhand
	 * capability with the value it was written with.
	 *
	 * @param array<string,bool>|null $values Each Steadhand capability and its value (values_from()), or null.
	 * @return array<string,bool>
	 */
	private static function expected_caps( ?array $values ): array {
		return array( Roles::ROLE => true ) + ( $values ?? array() );
	}

	/**
	 * Whether a new user holds exactly the expected roles and capabilities, and nothing else. That means two things, both checked against
	 * the stored data: the user's roles are exactly [steadhand_agent] (Agents::is_agent()), and the stored capability map ($user->caps, the
	 * wp_capabilities meta) has exactly the expected keys, each with exactly the expected value. The expected map is the agent role set to
	 * true, plus every Steadhand capability with its value when $values is given (expected_caps()). With $values null nothing else may be
	 * stored, not even a capability set to false. A value must be the bool expected, so a stored '1' or a true where false was written is
	 * refused.
	 *
	 * Call it with null before any capability is written, and with the posted values for the final check.
	 *
	 * The caps comparison is what catches a capability or role name that is not a registered role: such a name is stored in the caps
	 * but is not in the roles, so Agents::is_agent() alone would pass it.
	 *
	 * @param \WP_User                $user   The user.
	 * @param array<string,bool>|null $values Every Steadhand capability and the value the user must store (values_from()), or null for the role's defaults.
	 * @return bool
	 */
	private static function holds_only_agent_role( \WP_User $user, ?array $values = null ): bool {
		$caps     = is_array( $user->caps ) ? $user->caps : array();
		$expected = self::expected_caps( $values );

		if ( ! Agents::is_agent( $user ) || array() !== array_diff_key( $caps, $expected ) || array() !== array_diff_key( $expected, $caps ) ) {
			return false;
		}

		foreach ( $expected as $capability => $grant ) {
			if ( ( $caps[ $capability ] ?? null ) !== $grant ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a new user stores any role or capability outside the expected set, whatever its value. A role other than the agent role
	 * counts, and so does a capability key that is not expected. A value that differs from the expected one on an expected key does not
	 * count here; holds_only_agent_role() refuses that.
	 *
	 * @param \WP_User                $user   The user.
	 * @param array<string,bool>|null $values Every Steadhand capability and the value the user must store (values_from()), or null for the role's defaults.
	 * @return bool
	 */
	private static function holds_anything_else( \WP_User $user, ?array $values = null ): bool {
		$caps     = is_array( $user->caps ) ? array_map( 'strval', array_keys( $user->caps ) ) : array();
		$roles    = is_array( $user->roles ) ? $user->roles : array();
		$expected = array_map( 'strval', array_keys( self::expected_caps( $values ) ) );

		return array() !== array_diff( $caps, $expected ) || array() !== array_diff( $roles, array( Roles::ROLE ) );
	}

	/**
	 * How many users have exactly this login, or null when the count cannot be read. The comparison is the same as username_exists(),
	 * which is case-insensitive under the database's collation.
	 *
	 * @param string $username The login name.
	 * @return int|null
	 */
	private function login_count( string $username ): ?int {
		global $wpdb;

		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login = %s", $username ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- An exact count of one login, which the user cache cannot give; the table name is core's.

		return is_numeric( $count ) ? (int) $count : null;
	}

	/**
	 * Whether any post or link is attributed to the user. A count that cannot be read counts as attributed, so the user is kept. Public so
	 * the screen can show the delete refusal without a form.
	 *
	 * @param int $user_id The user ID.
	 * @return bool
	 */
	public function holds_attributed_content( int $user_id ): bool {
		global $wpdb;

		// Both counts are checked reads: a failed read of get_var() would return the rows of an earlier query, so a count could read as zero.
		$posts = self::count_of( CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:content_posts */ COUNT(*) AS n FROM {$wpdb->posts} WHERE post_author = %d", $user_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Counts the rows attributed to one user; the table name is core's.
		$links = self::count_of( CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:content_links */ COUNT(*) AS n FROM {$wpdb->links} WHERE link_owner = %d", $user_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Counts the links attributed to one user; the table name is core's.

		if ( null === $posts || null === $links ) {
			return true;
		}

		return $posts > 0 || $links > 0;
	}

	/**
	 * The value of a one-row COUNT(*) read, or null when the read failed or did not return exactly one count.
	 *
	 * @param array<int, array<string, mixed>>|null $rows The rows from CheckedRead::rows().
	 * @return int|null
	 */
	private static function count_of( ?array $rows ): ?int {
		if ( null === $rows || 1 !== count( $rows ) || ! is_numeric( $rows[0]['n'] ?? null ) ) {
			return null;
		}

		return (int) $rows[0]['n'];
	}

	/**
	 * The UUIDs of the Application Passwords stored for a user, read with a checked read of the user's password row. An item saved without a
	 * UUID has none here, so it is not listed; repair_uuid_less_passwords() gives it one. Null when the read did not run cleanly, or a stored
	 * row is damaged (see stored_connections_damaged()): the caller then cannot tell which passwords exist.
	 *
	 * @param int $user_id The user ID.
	 * @return string[]|null
	 */
	private function stored_password_uuids( int $user_id ): ?array {
		$passwords = $this->stored_passwords( $user_id );
		if ( null === $passwords ) {
			return null;
		}

		return array_values( array_filter( array_column( $passwords, 'uuid' ), 'is_string' ) );
	}

	/**
	 * The Application Passwords stored for a user, each as the stored item (name, created, last_used, last_ip and uuid), read with a checked
	 * read of the user's password row. Every item counts, including one saved without a UUID: core gives such an item a UUID when it next reads
	 * the list, so the count and the list do not depend on it.
	 *
	 * Null when the read did not run cleanly, or the row is damaged: a stored value that is not a list, or a list with an item that is not an
	 * array. The caller then cannot tell which passwords exist.
	 *
	 * The items include each password's hash (the password field). Callers must never print or log them: the screen shows the name, the dates
	 * and the UUID only.
	 *
	 * @param int $user_id The user ID.
	 * @return array<int, array<string, mixed>>|null
	 */
	public function stored_passwords( int $user_id ): ?array {
		$values = $this->stored_password_values( $user_id );
		if ( null === $values ) {
			return null;
		}

		$passwords = array();
		foreach ( $values as $list ) {
			if ( ! is_array( $list ) ) {
				return null;
			}

			foreach ( $list as $item ) {
				if ( ! self::is_password_item( $item ) ) {
					return null;
				}

				$passwords[] = $item;
			}
		}

		return $passwords;
	}

	/**
	 * Gives every stored Application Password a UUID, when one lacks it, by calling core's reader: it fills in the missing UUID and saves the
	 * row. Nothing is called when every item already has one, or when the row is damaged. Core's reader is the only code that repairs a row,
	 * so a repaired row is written by core, as it is for core's own screens.
	 *
	 * Core's reader gets the user's meta through the object cache, and writes back the whole list it read. So the user's meta cache entry is
	 * dropped first (forget_cached_passwords()), and the reader then reads the stored row: a stale entry that still holds a password already
	 * removed would otherwise be written back. wp_cache_delete() is not held back by wp_suspend_cache_invalidation(), so this runs even while
	 * the invalidation is suspended.
	 *
	 * @param int $user_id The user ID.
	 */
	public function repair_uuid_less_passwords( int $user_id ): void {
		$passwords = $this->stored_passwords( $user_id );
		if ( null === $passwords ) {
			return;
		}

		foreach ( $passwords as $password ) {
			if ( ! is_string( $password['uuid'] ?? null ) ) {
				$this->forget_cached_passwords( $user_id );
				\WP_Application_Passwords::get_user_application_passwords( $user_id );

				return;
			}
		}
	}

	/**
	 * Whether a user's stored Application Passwords are damaged: the row is a value that is not a list, or a list with an item that is not
	 * an array. Steadhand treats such a row as damaged and removes it whole on Disable, Revoke all or Delete, without core's per-password
	 * delete hooks (see revoke_every_password()). Core's reader may read some of these rows leniently; Steadhand does not take them as
	 * passwords. False when the read fails, so an unreadable row is never taken for a damaged one.
	 *
	 * @param int $user_id The user ID.
	 * @return bool
	 */
	public function stored_connections_damaged( int $user_id ): bool {
		$values = $this->stored_password_values( $user_id );
		if ( null === $values ) {
			return false;
		}

		foreach ( $values as $list ) {
			if ( ! is_array( $list ) ) {
				return true;
			}

			foreach ( $list as $item ) {
				if ( ! self::is_password_item( $item ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The result code for a read of the connections that did not give a list: the damaged row has its own code, because the stored
	 * connections are there but cannot be used, and Disable removes them. Any other failed read keeps the generic code.
	 *
	 * @param int $user_id The user ID.
	 * @return string
	 */
	private function unreadable_code( int $user_id ): string {
		return $this->stored_connections_damaged( $user_id ) ? 'connections_damaged' : 'connections_unreadable';
	}

	/**
	 * The unserialized value of each stored Application Passwords row of a user, from one checked read. Null when the read did not run cleanly.
	 *
	 * @param int $user_id The user ID.
	 * @return array<int, mixed>|null
	 */
	private function stored_password_values( int $user_id ): ?array {
		global $wpdb;

		$rows = CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:password_uuids */ meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared above; the table is core's.
		if ( null === $rows ) {
			return null;
		}

		return array_map( static fn( array $row ): mixed => maybe_unserialize( $row['meta_value'] ?? null ), $rows );
	}

	/**
	 * Whether a stored item is an Application Password. Only the shape that core's reader can handle counts: an array. An item without a
	 * UUID is one, since core gives it a UUID when it reads the list.
	 *
	 * @param mixed $item The stored item.
	 * @return bool
	 */
	private static function is_password_item( mixed $item ): bool {
		return is_array( $item );
	}

	/**
	 * How many of the given passwords have a name that matches the label, without regard to case (core's own rule for a duplicate name).
	 *
	 * @param array<int, array<string, mixed>> $passwords The stored passwords.
	 * @param string                           $label     The name asked for.
	 * @return int
	 */
	private static function named( array $passwords, string $label ): int {
		return count(
			array_filter(
				$passwords,
				static fn( array $saved ): bool => strtolower( (string) ( $saved['name'] ?? '' ) ) === strtolower( $label )
			)
		);
	}

	/**
	 * Undoes a create that was refused after its user was written. The steps run in this order:
	 *
	 * 1. Every Application Password of the user is revoked. If that fails, the user may still hold a live password.
	 * 2. Posts and links attributed to the user are counted, after the revoke. Core's wp_delete_user() deletes them, so the user is
	 *    deleted only when nothing is attributed to it.
	 * 3. If nothing is attributed, the user is deleted. Its password meta goes with it.
	 * 4. Otherwise (or when the delete fails) the user is kept with no role and no capability, and the result says which way it ended:
	 *    kept, when the password is revoked and the capabilities are gone; cleanup, when any step failed and the administrator must check.
	 *
	 * Each step is guarded: a listener that throws makes that step count as failed, and the rollback goes on.
	 *
	 * @param int $user_id The user the request made.
	 * @return string One of ROLLED_BACK, KEPT or CLEANUP.
	 */
	private function roll_back( int $user_id ): string {
		$revoked = self::quietly( fn(): bool => $this->revoke_every_password( $user_id ) );
		$content = self::quietly( fn(): bool => $this->holds_attributed_content( $user_id ), true );

		if ( ! $content ) {
			$deleted = $this->delete_user( $user_id, false );
			if ( 'deleted' === $deleted ) {
				return self::ROLLED_BACK;
			}

			// The guard stopped the delete for content that appeared after the check above, or the content check has changed since. Count it
			// again, so a user that now holds content is kept, not reported as cleaned up.
			$content = 'content' === $deleted || self::quietly( fn(): bool => $this->holds_attributed_content( $user_id ), true );
		}

		$stripped = self::quietly( fn(): bool => $this->strip_user( $user_id ) );

		return $content && $revoked && $stripped ? self::KEPT : self::CLEANUP;
	}

	/**
	 * Refuses a create after its user was written: rolls the user back, then returns the refusal. The code is the one given when the
	 * user was deleted. A kept user gets create_failed_user_kept, and a user that could not be checked gets create_failed_cleanup with
	 * its login.
	 *
	 * @param int    $user_id  The user the request made.
	 * @param string $code     The refusal code.
	 * @param string $username The posted login.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	private function refuse( int $user_id, string $code, string $username ): array {
		$ended = $this->roll_back( $user_id );

		if ( self::ROLLED_BACK === $ended ) {
			return $this->result( $code );
		}

		if ( self::KEPT === $ended ) {
			return $this->result( 'create_failed_user_kept', $user_id );
		}

		return $this->result( 'create_failed_cleanup', $user_id, null, $username );
	}

	/**
	 * Revokes every Application Password of a user, and checks that none is left. A throw counts as a failure. The passwords are checked with
	 * a checked read. A stored row that is not a list is deleted when that read shows it, since core's delete leaves such a row in place.
	 *
	 * @param int $user_id The user ID.
	 * @return bool True when the user holds no Application Password afterwards.
	 */
	private function revoke_every_password( int $user_id ): bool {
		// A damaged row (a value that is not a list, or a list with an item that is not an array) is not revoked one password at a time: Steadhand
		// does not treat its items as passwords, so no per-password delete hook fires for them. For a dedicated agent the whole row is deleted,
		// when a checked read shows it. A person's row is never deleted here, and the check below confirms the row is gone. An item without a
		// UUID is not damaged: core's delete gives it one and revokes it, with the delete hooks.
		if ( $this->stored_connections_damaged( $user_id ) ) {
			$agent = $this->fresh_user( $user_id );
			if ( null !== $agent && Agents::is_agent( $agent ) ) {
				delete_user_meta( $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS );
			}
		}

		$this->forget_cached_passwords( $user_id );
		$deleted = \WP_Application_Passwords::delete_all_application_passwords( $user_id );

		// Core's delete works through a list of passwords. A stored value that is not a list is not revoked by it, so the row is deleted
		// here, when a checked read has shown it. A failed read deletes nothing.
		if ( ! is_wp_error( $deleted ) && $this->stored_password_row_is_not_a_list( $user_id ) ) {
			delete_user_meta( $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS );
		}

		// A failed read of the stored passwords is not an empty list: the revoke is then not confirmed.
		return ! is_wp_error( $deleted ) && array() === $this->stored_passwords( $user_id );
	}

	/**
	 * Whether a stored Application Passwords row holds a value that is not a list, read with a checked read. False when the read
	 * fails, so an unreadable row is never taken for a bad one.
	 *
	 * @param int $user_id The user ID.
	 * @return bool
	 */
	private function stored_password_row_is_not_a_list( int $user_id ): bool {
		global $wpdb;

		$rows = CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:password_rows */ meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared above; the table is core's.
		if ( null === $rows ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( maybe_unserialize( $row['meta_value'] ?? null ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Revokes one Application Password by its UUID. A throw counts as a failure.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $uuid    The password's UUID.
	 * @return bool True when core reports the password deleted.
	 */
	private function revoke_one( int $user_id, string $uuid ): bool {
		$this->forget_cached_passwords( $user_id );

		return self::quietly( static fn(): bool => true === \WP_Application_Passwords::delete_application_password( $user_id, $uuid ) );
	}

	/**
	 * Drops the cached copy of a user's meta before a core Application Passwords call that reads the list through the cache and writes the
	 * whole list back (create, delete, delete all, update, and the UUID repair's read). A stale cache entry that still holds a password
	 * already removed would otherwise be written back to the row. wp_cache_delete() is not held back by wp_suspend_cache_invalidation().
	 *
	 * @param int $user_id The user ID.
	 */
	private function forget_cached_passwords( int $user_id ): void {
		wp_cache_delete( $user_id, 'user_meta' );
	}

	/**
	 * Deletes a user with core's wp_delete_user(), with no reassign target, and reports what happened. Core deletes the posts attributed to
	 * the user through a list of post types, and the links through a loop with no filter. So the call is guarded for its own duration only:
	 *
	 * - Posts: the post_types_to_delete_with_user filter returns no post type for this user (any other user's list is left as core built it),
	 *   so core deletes no post with the user.
	 * - Links, and the content and role checks: core fires delete_user before it deletes anything. The same listener runs at the first
	 *   priority (PHP_INT_MIN) and at the last (PHP_INT_MAX), for this user only. It counts the posts and links attributed to the user and,
	 *   when $agent_only, reads the user again. It throws when content is attributed or the user is no longer a dedicated agent, which ends
	 *   the delete before anything is removed. The last copy catches what a listener at any priority added.
	 *
	 * All of them are removed in a finally. A throw from anywhere in the call does not decide the result: the user is read again, and it counts as
	 * deleted when it is gone (a listener of deleted_user can throw after the row is removed).
	 *
	 * @param int  $user_id    The user ID.
	 * @param bool $agent_only Whether the user must still be a dedicated agent when core is about to delete it (the delete action), or only hold
	 *                         no content (the create rollback, which deletes a user this request made).
	 * @return string 'deleted' when the user is gone. 'content' or 'not_agent' when the listener stopped the delete for that reason. 'failed' otherwise.
	 */
	private function delete_user( int $user_id, bool $agent_only ): string {
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		// The reason the listener stopped the delete: 'content' or 'not_agent'. Empty when no listener stopped it.
		$stopped_by = '';

		// Only this user's list is emptied. Any other user's delete keeps the list core built.
		$no_posts = static function ( $post_types, $id ) use ( $user_id ) {
			return (int) $id === $user_id ? array() : $post_types;
		};
		// The guard runs first (PHP_INT_MIN, so a stop that can be seen up front happens before another plugin's listener cleans up) and
		// last (PHP_INT_MAX, so a link or a role added by a listener at any priority is still caught).
		$guard = function ( $id ) use ( $user_id, $agent_only, &$stopped_by ): void {
			if ( (int) $id !== $user_id ) {
				return;
			}

			if ( $this->holds_attributed_content( $user_id ) ) {
				$stopped_by = 'content';
				throw new \RuntimeException( 'Steadhand: content is attributed to the user.' );
			}

			if ( $agent_only ) {
				$user = $this->fresh_user( $user_id );
				if ( null === $user || ! Agents::is_agent( $user ) ) {
					$stopped_by = 'not_agent';
					throw new \RuntimeException( 'Steadhand: the user is not a dedicated agent.' );
				}
			}
		};

		add_filter( 'post_types_to_delete_with_user', $no_posts, PHP_INT_MAX, 2 );
		add_action( 'delete_user', $guard, PHP_INT_MIN, 3 );
		add_action( 'delete_user', $guard, PHP_INT_MAX, 3 );

		try {
			wp_delete_user( $user_id );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The check below decides, not the throw.
			// A listener threw. Whether the user is gone is read below.
		} finally {
			remove_action( 'delete_user', $guard, PHP_INT_MAX );
			remove_action( 'delete_user', $guard, PHP_INT_MIN );
			remove_filter( 'post_types_to_delete_with_user', $no_posts, PHP_INT_MAX );
		}

		if ( $this->user_row_is_gone( $user_id ) ) {
			return 'deleted';
		}

		return '' === $stopped_by ? 'failed' : $stopped_by;
	}

	/**
	 * Whether the user's row is gone, by a checked read of the users table. Only a read that succeeded and returned no row counts:
	 * a failed read, or a row that is still there, is not a deletion. fresh_user() cannot decide this, because it is also null
	 * when the read fails or returns another user.
	 *
	 * @param int $user_id The user ID.
	 */
	private function user_row_is_gone( int $user_id ): bool {
		global $wpdb;

		clean_user_cache( $user_id );

		return array() === CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:user_gone */ ID FROM $wpdb->users WHERE ID = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared here.
	}

	/**
	 * Removes every role and capability from a user this request made, and checks that none is left.
	 *
	 * @param int $user_id The user ID.
	 * @return bool
	 */
	private function strip_user( int $user_id ): bool {
		$user = $this->fresh_user( $user_id );
		if ( null === $user ) {
			return false;
		}

		$user->remove_all_caps();
		$after = $this->fresh_user( $user_id );

		// An empty object is not proof: a failed meta read gives one too. The stored capability map must also read cleanly and be empty.
		return null !== $after && empty( $after->roles ) && empty( $after->caps ) && $this->stored_map_is_empty( $user_id );
	}

	/**
	 * Whether the user's stored capability map for this site is read cleanly and holds nothing: no row, or one row whose map is empty.
	 * A failed read, or more than one row, is not proof of an empty map.
	 *
	 * @param int $user_id The user ID.
	 * @return bool
	 */
	private function stored_map_is_empty( int $user_id ): bool {
		global $wpdb;

		$rows = CheckedRead::rows( $wpdb->prepare( "SELECT /* steadhand:strip_map */ meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user_id, $wpdb->get_blog_prefix() . 'capabilities' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared above; the table is core's.
		if ( null === $rows || count( $rows ) > 1 ) {
			return false;
		}

		if ( array() === $rows ) {
			return true;
		}

		$map = maybe_unserialize( $rows[0]['meta_value'] ?? null );

		return is_array( $map ) && array() === $map;
	}

	/**
	 * Undoes the password of an add-password request that failed its re-check. If the revoke fails, the result says so, since the
	 * password may still work.
	 *
	 * @param int    $user_id The agent.
	 * @param string $uuid    The password the request made.
	 * @param string $code    The refusal code for the failed check.
	 * @return array{code: string, ok: bool, user_id: int, secret: null}
	 */
	private function undo_add( int $user_id, string $uuid, string $code ): array {
		return $this->revoke_one( $user_id, $uuid )
			? $this->result( $code, $user_id )
			: $this->result( 'revoke_failed', $user_id );
	}

	/**
	 * Runs a step and returns its boolean result. A throw returns $on_failure, so a listener that throws cannot escape a rollback.
	 *
	 * @param callable $step       The step.
	 * @param bool     $on_failure The value to return when the step throws.
	 * @return bool
	 */
	private static function quietly( callable $step, bool $on_failure = false ): bool {
		try {
			return (bool) $step();
		} catch ( \Throwable ) {
			return $on_failure;
		}
	}

	/**
	 * Builds a result.
	 *
	 * @param string                                         $code    One of CODES.
	 * @param int                                            $user_id The target user ID, or 0.
	 * @param array{username: string, password: string}|null $secret  The new password, for create and add-password only.
	 * @param string                                         $login   The login to check, for create_failed_cleanup only.
	 * @return array{code: string, ok: bool, user_id: int, secret: ?array{username: string, password: string}, login?: string}
	 */
	private function result( string $code, int $user_id = 0, ?array $secret = null, string $login = '' ): array {
		$result = array(
			'code'    => $code,
			'ok'      => in_array( $code, self::SUCCESS_CODES, true ),
			'user_id' => $user_id,
			'secret'  => $secret,
		);

		if ( '' !== $login ) {
			$result['login'] = $login;
		}

		return $result;
	}
}
