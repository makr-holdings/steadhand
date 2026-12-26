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
}
