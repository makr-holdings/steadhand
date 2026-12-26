<?php
/**
 * The Application Password reads of the Agents screen and handler. Covered here: the connection limit, the label check and the enable
 * refusal when the stored passwords cannot be read (AgentsHandler::add_password(), enable()), the screen's wording for a failed read
 * (AgentsScreen), and the revoke of a stored list with an item that is not a password (AgentsHandler::revoke_every_password()): a
 * dedicated agent's row is deleted, and a person's row is never touched.
 *
 * Each negative test first shows that its fault really happened (a counter on the statement), so a pass cannot come from another cause.
 * Each control runs with the same fixtures and no fault. Every filter added is removed by tearDown().
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\AgentsHandler;
use Steadhand\Admin\AgentsScreen;
use Steadhand\Capabilities;
use Steadhand\Plugin;
use Steadhand\Roles;
use WP_User;

/**
 * Application Password reads that take a failed read as a refusal, and a stored list that cannot be revoked item by item.
 */
final class AgentPasswordReadsBatchTest extends MenuWriteTestCase {

	use ReadFaults;

	/**
	 * The statement that reads the stored Application Passwords through the checked read.
	 */
	private const PASSWORD_READ = 'steadhand:password_uuids';

	/**
	 * The agent-management handler under test.
	 *
	 * @var AgentsHandler
	 */
	private AgentsHandler $handler;

	protected function setUp(): void {
		parent::setUp();

		// Writing the agent role is refused unless a super admin is acting (AgentRoleGrants). The fixtures write it, so one acts.
		$this->act_as_super_admin();
		$this->handler = new AgentsHandler( ( new Plugin() )->registry() );
	}

	protected function tearDown(): void {
		$this->clear_faults();
		$_GET = array();
		parent::tearDown();
	}

	/**
	 * A dedicated agent with the given number of Application Passwords and steadhand_connect stored as true.
	 *
	 * @param int $passwords Number of Application Passwords to create.
	 * @return int The user ID.
	 */
	private function agent( int $passwords = 1 ): int {
		$id = self::factory()->user->create(
			array(
				'role'       => Roles::ROLE,
				'user_login' => 'agent' . strtolower( wp_generate_password( 8, false ) ),
			)
		);

		get_userdata( $id )->add_cap( Capabilities::CONNECT, true );

		for ( $i = 1; $i <= $passwords; $i++ ) {
			\WP_Application_Passwords::create_new_application_password( $id, array( 'name' => 'Password ' . $i ) );
		}

		return $id;
	}

	/**
	 * Makes the administrator of the test the current user.
	 */
	private function as_admin(): void {
		wp_set_current_user( $this->admin_id() );
	}

	/**
	 * The nonce for an action on a target.
	 *
	 * @param string $action One of the AgentsHandler::ACTION_* values.
	 * @param int    $target The target user.
	 * @return string
	 */
	private function nonce( string $action, int $target ): string {
		return wp_create_nonce( AgentsHandler::nonce_action( $action, $target ) );
	}

	/**
	 * The number of Application Passwords stored for a user, read from the database, or -1 when the stored value is not a list.
	 *
	 * @param int $user The user ID.
	 * @return int
	 */
	private function stored_count( int $user ): int {
		$value = $this->stored_value( $user );

		return is_array( $value ) ? count( $value ) : -1;
	}

	/**
	 * The stored password row of a user, unserialized, read from the database. Null when there is no row.
	 *
	 * @param int $user The user ID.
	 * @return mixed
	 */
	private function stored_value( int $user ): mixed {
		global $wpdb;

		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: the stored row is read as the database holds it.

		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * Whether a user has a stored password row at all.
	 *
	 * @param int $user The user ID.
	 */
	private function password_row_exists( int $user ): bool {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: the row is counted as the database holds it.
	}

	/**
	 * Renders the Agents screen as the current user, showing the given agent's detail view when $agent is set.
	 *
	 * @param int $agent The agent whose detail view is shown, or 0 for the list.
	 */
	private function render( int $agent = 0 ): string {
		$_GET = 0 === $agent ? array() : array( 'agent' => (string) $agent );

		ob_start();
		try {
			( new AgentsScreen( $this->handler ) )->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	// Item 1: the limit, the label and enable read the stored passwords with a checked read.

	/**
	 * Control: with the stored passwords readable, a connection is added. Then a blanked read of them refuses the add: no password is made,
	 * so a limit cannot be passed on a failed count.
	 */
	public function test_add_password_is_refused_when_the_stored_passwords_cannot_be_read(): void {
		$this->as_admin();
		$control = $this->agent( 1 );
		$this->assertSame( 'password_added', $this->handler->add_password( $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $control ), $control, 'Second' )['code'], 'Control: a healthy add is made.' );

		$agent   = $this->agent( 1 );
		$reads   = 0;
		$created = 0;
		$this->blank_shape( self::PASSWORD_READ, '', '', null, $reads );
		$counter = static function () use ( &$created ): void {
			++$created;
		};
		add_action( 'wp_create_application_password', $counter, 1 );

		try {
			$result = $this->handler->add_password( $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ), $agent, 'Second' );
		} finally {
			remove_action( 'wp_create_application_password', $counter, 1 );
			$this->clear_faults();
		}

		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the checked read.' );
		$this->assertSame( 'connections_unreadable', $result['code'], 'A failed read of the stored passwords refuses the add.' );
		$this->assertSame( 0, $created, 'The refusal comes before any password is made.' );
		$this->assertSame( 1, $this->stored_count( $agent ), 'No password was made for the agent.' );
	}

	/**
	 * Enable refuses when the stored passwords cannot be read: the agent stays disabled, and the message says why.
	 */
	public function test_enable_is_refused_when_the_stored_passwords_cannot_be_read(): void {
		$this->as_admin();
		$control = $this->agent( 1 );
		get_userdata( $control )->add_cap( Capabilities::CONNECT, false );
		$this->assertSame( 'agent_enabled_with_connections', $this->handler->enable( $this->nonce( AgentsHandler::ACTION_ENABLE, $control ), $control )['code'], 'Control: a healthy enable is reported.' );

		$agent = $this->agent( 1 );
		get_userdata( $agent )->add_cap( Capabilities::CONNECT, false );
		$reads = 0;
		$this->blank_shape( self::PASSWORD_READ, '', '', null, $reads );

		$result = $this->handler->enable( $this->nonce( AgentsHandler::ACTION_ENABLE, $agent ), $agent );

		$this->clear_faults();
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the checked read.' );
		$this->assertSame( 'connections_unreadable', $result['code'], 'An enable whose connections cannot be read is refused with its own message.' );
		clean_user_cache( $agent );
		$this->assertFalse( (bool) get_userdata( $agent )->has_cap( Capabilities::CONNECT ), 'The agent is not enabled.' );
	}

	/**
	 * The detail view says the connections could not be read, and does not say the agent has none. The list shows the same for its count.
	 * The control shows the password by its name.
	 */
	public function test_the_screen_says_the_connections_could_not_be_read_rather_than_none(): void {
		$this->as_admin();
		$agent = $this->agent( 1 );

		$control = $this->render( $agent );
		$this->assertStringContainsString( 'Password 1', $control, 'Control: the connection is listed.' );
		$this->assertStringNotContainsString( 'could not be read', $control, 'Control: no failure is shown.' );

		$reads = 0;
		$this->blank_shape( self::PASSWORD_READ, '', '', null, $reads );
		$detail = $this->render( $agent );
		$list   = $this->render();

		$this->clear_faults();
		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the checked read.' );
		$this->assertStringContainsString( 'could not be read', $detail, 'The detail view says the connections could not be read.' );
		$this->assertStringNotContainsString( 'This agent has no connections', $detail, 'A failed read is not shown as no connections.' );
		$this->assertStringNotContainsString( 'No connections', $detail, 'The status text of the detail view is not "No connections" on a failed read.' );
		$this->assertStringNotContainsString( 'No connections', $list, 'The status text of the list is not "No connections" on a failed read.' );
		$this->assertStringNotContainsString( 'Password 1', $detail, 'Nothing is listed from a failed read.' );
		$this->assertStringContainsString( 'Could not be read', $list, 'The list shows the count as unreadable.' );
	}

	// Item 2: a stored list whose items cannot be revoked one at a time.

	/**
	 * A stored list with an item that is not an array cannot be revoked one item at a time, so disable and delete used to fail on it.
	 * Each now deletes the agent's row, and the checked read confirms the row is gone.
	 */
	public function test_disable_removes_a_list_with_an_item_that_is_not_an_array(): void {
		$this->as_admin();
		// A control: an agent with a healthy row is disabled as before.
		$healthy = $this->agent( 1 );
		$this->assertSame( 'agent_disabled', $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $healthy ), $healthy )['code'], 'Control: a healthy disable is reported.' );

		$agent = $this->agent( 0 );
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, array( 'not-a-password' ) );
		$result = $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $agent ), $agent );

		$this->assertSame( 'agent_disabled', $result['code'], 'The agent is disabled.' );
		$this->assertFalse( $this->password_row_exists( $agent ), 'The malformed row is deleted, and the checked read confirms it.' );
		clean_user_cache( $agent );
		$this->assertFalse( (bool) get_userdata( $agent )->has_cap( Capabilities::CONNECT ), 'The agent stays disabled.' );
	}

	/**
	 * A stored list with an item that is not a password with a UUID (an integer, and an array with no UUID) is deleted by delete: the agent
	 * is deleted.
	 */
	public function test_delete_removes_a_list_with_items_that_are_not_passwords(): void {
		$this->as_admin();
		$agent = $this->agent( 0 );
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, array( array( 'name' => 'no uuid' ), 5 ) );

		$result = $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $agent ), $agent, true );

		$this->assertSame( 'agent_deleted', $result['code'], 'A malformed list does not stop the delete of an agent.' );
		$this->assertFalse( get_userdata( $agent ) instanceof WP_User, 'The agent is gone.' );
	}

	/**
	 * A person's malformed row is never touched: the handler refuses the person as not an agent, and the revoke itself, called directly,
	 * deletes nothing for a user that is not an agent.
	 */
	public function test_a_persons_malformed_row_is_never_touched(): void {
		$this->as_admin();
		$person = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $person, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, array( 5 ) );

		$this->assertSame( 'not_agent', $this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $person ), $person )['code'], 'The handler refuses a person.' );
		$this->assertSame( 'not_agent', $this->handler->revoke_all( $this->nonce( AgentsHandler::ACTION_REVOKE_ALL, $person ), $person )['code'], 'The handler refuses a person.' );
		$this->assertSame( 'not_agent', $this->handler->delete( $this->nonce( AgentsHandler::ACTION_DELETE, $person ), $person, true )['code'], 'The handler refuses a person.' );

		// The private revoke, called directly on the person: it throws on the malformed item (core's read does), and must not delete the row.
		$method = new \ReflectionMethod( AgentsHandler::class, 'revoke_every_password' );
		try {
			$method->invoke( $this->handler, $person );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The outcome is what is checked below, not the throw.
			// Core's read throws on the malformed item; the row is still there.
		}

		$this->assertTrue( $this->password_row_exists( $person ), 'A person\'s row is never deleted.' );
		$this->assertSame( array( 5 ), $this->stored_value( $person ), 'A person\'s row is left as it was.' );
	}

	// Item 3: an item saved without a UUID is a password. Core gives it one when it reads the list, so it is listed, counted and revoked.

	/**
	 * An agent with one healthy Application Password, and one more password saved without a UUID beside it.
	 *
	 * @return int The user ID.
	 */
	private function agent_with_a_uuid_less_password(): int {
		$agent = $this->agent( 1 );
		$list  = $this->stored_value( $agent );

		$list[] = array(
			'name'      => 'No UUID',
			'password'  => 'hash-not-printed',
			'created'   => time(),
			'last_used' => null,
			'last_ip'   => null,
		);
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, $list );
		$this->assertCount( 2, $list, 'The fixture: two passwords, one of them without a UUID.' );

		return $agent;
	}

	/**
	 * The screen lists both passwords, the count is two, and add and enable work as on main. The UUID-less password is not a damaged row.
	 */
	public function test_a_password_saved_without_a_uuid_is_listed_counted_and_added_to_and_enabled(): void {
		$this->as_admin();
		$agent = $this->agent_with_a_uuid_less_password();

		$this->assertFalse( $this->handler->stored_connections_damaged( $agent ), 'A UUID-less item is not a damaged row.' );
		$this->assertCount( 2, (array) $this->handler->stored_passwords( $agent ), 'The stored read counts both passwords.' );

		$detail = $this->render( $agent );
		$this->assertStringContainsString( 'Password 1', $detail, 'The screen lists the healthy password.' );
		$this->assertStringContainsString( 'No UUID', $detail, 'The screen lists the password without a UUID.' );
		$this->assertStringNotContainsString( 'damaged', $detail, 'The row is not shown as damaged.' );

		$added = $this->handler->add_password( $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ), $agent, 'Third' );
		$this->assertSame( 'password_added', $added['code'], 'A password can be added beside it.' );

		get_userdata( $agent )->add_cap( Capabilities::CONNECT, false );
		$enabled = $this->handler->enable( $this->nonce( AgentsHandler::ACTION_ENABLE, $agent ), $agent );
		$this->assertSame( 'agent_enabled_with_connections', $enabled['code'], 'Enable counts the connections, so the agent is enabled with its connections.' );
	}

	/**
	 * Revoke-all on an agent with a UUID-less password goes through core's delete: the delete hook fires once for each password, the UUID-less
	 * one included, and the row is empty afterwards.
	 */
	public function test_revoke_all_on_a_uuid_less_password_fires_the_delete_hooks(): void {
		$this->as_admin();
		$agent = $this->agent_with_a_uuid_less_password();

		$fired = 0;
		$hook  = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'wp_delete_application_password', $hook, 1 );
		try {
			$result = $this->handler->revoke_all( $this->nonce( AgentsHandler::ACTION_REVOKE_ALL, $agent ), $agent );
		} finally {
			remove_action( 'wp_delete_application_password', $hook, 1 );
		}

		$this->assertSame( 'passwords_revoked', $result['code'], 'Revoke-all reports the passwords revoked.' );
		$this->assertSame( 2, $fired, 'The delete hook fires for each password, the one without a UUID included.' );
		$this->assertSame( 0, $this->stored_count( $agent ), 'No password is left.' );
	}

	/**
	 * A list whose only item is saved without a UUID is not deleted directly: it is an array, so core's delete revokes it, and the delete hook
	 * fires. The row is then empty.
	 */
	public function test_a_list_with_only_a_uuid_less_array_is_revoked_through_core_not_deleted_directly(): void {
		$this->as_admin();
		$agent = $this->agent( 0 );
		update_user_meta(
			$agent,
			\WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS,
			array(
				array(
					'name'     => 'Only',
					'password' => 'hash-not-printed',
					'created'  => time(),
				),
			)
		);

		$fired = 0;
		$hook  = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'wp_delete_application_password', $hook, 1 );
		try {
			$this->assertFalse( $this->handler->stored_connections_damaged( $agent ), 'The control: the list is not damaged.' );
			$result = $this->handler->revoke_all( $this->nonce( AgentsHandler::ACTION_REVOKE_ALL, $agent ), $agent );
		} finally {
			remove_action( 'wp_delete_application_password', $hook, 1 );
		}

		$this->assertSame( 'passwords_revoked', $result['code'], 'The password is revoked.' );
		$this->assertSame( 1, $fired, 'Core\'s delete ran, so its hook fired: the row was not deleted directly.' );
		$this->assertSame( 0, $this->stored_count( $agent ), 'The password is gone.' );
	}

	/**
	 * A list with a non-array item is deleted directly: the damaged row is removed, and no delete hook fires for it.
	 */
	public function test_a_list_with_a_non_array_item_is_deleted_directly_when_revoked(): void {
		$this->as_admin();
		$agent = $this->agent( 0 );
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, array( 'not-an-array' ) );

		$this->assertTrue( $this->handler->stored_connections_damaged( $agent ), 'The control: the list is damaged.' );
		$this->handler->revoke_all( $this->nonce( AgentsHandler::ACTION_REVOKE_ALL, $agent ), $agent );

		$this->assertFalse( $this->password_row_exists( $agent ), 'The damaged row is deleted.' );
	}

	// Item 4: the messages for a damaged row, and for an unknown count.

	/**
	 * A damaged row is not a failed read: add says so with its own code, the screen says the connections are damaged and that Disable removes
	 * them, and the add is not refused with the read message.
	 */
	public function test_a_damaged_row_has_its_own_message_and_is_not_called_a_failed_read(): void {
		$this->as_admin();
		$agent = $this->agent( 0 );
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, array( 5 ) );

		$result = $this->handler->add_password( $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ), $agent, 'Second' );
		$detail = $this->render( $agent );

		$this->assertSame( 'connections_damaged', $result['code'], 'A damaged row is refused with its own code.' );
		$this->assertNull( $result['secret'], 'No secret is shown.' );
		$this->assertStringContainsString( 'damaged', $detail, 'The screen says the connections are damaged.' );
		$this->assertStringContainsString( 'Disable agent removes them', $detail, 'The screen says Disable removes them.' );
		$this->assertStringNotContainsString( 'could not be read from the database', $detail, 'The read message is not shown for a damaged row.' );
	}

	/**
	 * A disabled agent whose count cannot be read: the Enable help says the count is unknown, and does not say its connections work again.
	 */
	public function test_enable_help_on_an_unknown_count_does_not_say_the_connections_work_again(): void {
		$this->as_admin();
		$agent = $this->agent( 1 );
		get_userdata( $agent )->add_cap( Capabilities::CONNECT, false );

		$reads = 0;
		$this->blank_shape( self::PASSWORD_READ, '', '', null, $reads );
		$detail = $this->render( $agent );
		$this->clear_faults();

		$this->assertGreaterThan( 0, $reads, 'The fault must have blanked the checked read.' );
		$this->assertStringContainsString( 'could not be counted', $detail, 'The help says the count is unknown.' );
		$this->assertStringNotContainsString( 'Its existing connections work again', $detail, 'The help does not promise the connections.' );
		$this->assertStringContainsString( 'Disable agent', $detail, 'Disable is still offered for an unknown count.' );
	}

	// Item 5: the password read on the second half of add, and the stored identity of a damaged row.

	/**
	 * Only the second (post-create) read of the stored passwords fails. The add is refused, no secret is shown, and the new password is
	 * revoked: the agent has the one it had.
	 */
	public function test_add_password_whose_second_read_fails_revokes_the_new_password_and_shows_no_secret(): void {
		$this->as_admin();
		$agent = $this->agent( 1 );

		$reads = 0;
		$this->add_fault_hook(
			static function ( $query ) use ( &$reads ) {
				if ( ! str_contains( (string) $query, self::PASSWORD_READ ) ) {
					return $query;
				}

				++$reads;

				return 2 === $reads ? '' : $query;
			}
		);

		$result = $this->handler->add_password( $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ), $agent, 'Second' );
		$this->clear_faults();

		$this->assertGreaterThanOrEqual( 2, $reads, 'The fault must have blanked the second read.' );
		$this->assertSame( 'connections_unreadable', $result['code'], 'A failed second read refuses the add.' );
		$this->assertNull( $result['secret'], 'No secret is shown.' );
		$this->assertSame( 1, $this->stored_count( $agent ), 'The new password was revoked: the agent has the one it had.' );
	}

	/**
	 * The malformed row's delete uses the fresh stored identity. The cache says the user is an agent, but the stored role is now the
	 * administrator: the row is not deleted.
	 */
	public function test_a_malformed_row_is_not_deleted_when_the_stored_role_is_no_longer_the_agent_role(): void {
		global $wpdb;

		$this->as_admin();
		$agent = $this->agent( 0 );
		update_user_meta( $agent, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, array( 5 ) );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $agent ), 'The cache holds the agent.' );
		$this->assertTrue( in_array( Roles::ROLE, (array) get_userdata( $agent )->roles, true ), 'The cache says agent.' );

		// The stored role changes behind the cache, which is left stale on purpose.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The stale-cache fault: the role is changed in the table only.
			$wpdb->usermeta,
			array(
				'meta_value' => serialize( array( 'administrator' => true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The fixture writes the stored value as core does.
			),
			array(
				'user_id'  => $agent,
				'meta_key' => $wpdb->prefix . 'capabilities', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedPlaceholder,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A table prefix, not input.
			)
		);
		$this->assertTrue( in_array( Roles::ROLE, (array) get_userdata( $agent )->roles, true ), 'The fault: the cache still says agent.' );

		$method = new \ReflectionMethod( AgentsHandler::class, 'revoke_every_password' );
		try {
			$method->invoke( $this->handler, $agent );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The outcome is what is checked below, not the throw.
			// Core's read throws on the item that is not an array; the row must be left as it is.
		}

		$this->assertTrue( $this->password_row_exists( $agent ), 'The row is not deleted: the stored role is not the agent role.' );
		$this->assertSame( array( 5 ), $this->stored_value( $agent ), 'The row is left as it was.' );
	}
}
