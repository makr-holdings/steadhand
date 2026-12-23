<?php
/**
 * Agent identity when the user meta read fails, and the grant guard's read when it fails (SPEC §4.1, D13).
 *
 * A failed read is made with a query filter that blanks the statement. query() then returns false, sets no error, and keeps the
 * rows of the read before it, so core takes the user's meta for an empty result. The tests check that such a user is locked, and
 * that the grant guard refuses its write rather than use leftover rows.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Agents;
use Steadhand\Roles;
use WP_User;

/**
 * The network is faked with Agents::set_network_for_tests(), as the other identity tests do. The blanked reads are removed by
 * tearDown(), and by restore_reads() where a test needs an honest read again.
 */
final class AgentIdentityFailedReadTest extends TestCase {

	private const SITE_ADMIN = 'steadhand_test_site_admin';
	private const PASSWORD   = 'failed-read-password-for-tests';

	/**
	 * The query filters this class adds, removed by restore_reads() and tearDown().
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	protected function setUp(): void {
		parent::setUp();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		// The agent role is written by fixtures on a network, and AgentRoleGrants refuses that unless a super admin is acting.
		$this->act_as_super_admin();
	}

	protected function tearDown(): void {
		$this->restore_reads();
		remove_role( self::SITE_ADMIN );
		parent::tearDown();
	}

	/**
	 * Adds a query filter that blanks every statement the matcher accepts. The read then fails the way a failed database read does.
	 *
	 * @param callable $matches Receives the statement and returns true for a read to blank.
	 */
	private function blank_reads_matching( callable $matches ): void {
		$hook = static function ( $query ) use ( $matches ) {
			return $matches( (string) $query ) ? '' : $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Blanks core's read of user meta for a set of users: the statement that loads the meta cache.
	 *
	 * A blanked read returns the rows of the read before it. An empty read runs first, so that read returns nothing, which is the
	 * empty result core then caches. Without it, the blanked read can return the user's own rows from an earlier read.
	 */
	private function blank_user_meta_load(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixture read that returns no rows, so that last_result is empty when the next read is blanked.
		$wpdb->get_results( "SELECT option_id FROM $wpdb->options WHERE 1 = 0", ARRAY_A );

		$from = "FROM {$wpdb->usermeta} WHERE user_id IN";
		$this->blank_reads_matching( static fn ( string $query ): bool => str_contains( $query, $from ) );
	}

	/**
	 * Removes the query filters this class added, so reads are honest again.
	 */
	private function restore_reads(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();
	}

	/**
	 * Runs $work and returns how many statements touched the user meta table while it ran.
	 *
	 * @param callable $work What to run.
	 * @return int
	 */
	private function count_user_meta_reads( callable $work ): int {
		global $wpdb;

		$table = $wpdb->usermeta;
		$count = 0;
		$hook  = static function ( $query ) use ( &$count, $table ) {
			if ( str_contains( (string) $query, $table ) ) {
				++$count;
			}

			return $query;
		};

		add_filter( 'query', $hook );
		try {
			$work();
		} finally {
			remove_filter( 'query', $hook );
		}

		return $count;
	}

	/**
	 * A user with the agent role as its only role, created while a super admin acts.
	 */
	private function agent(): int {
		return self::factory()->user->create( array( 'role' => Roles::ROLE ) );
	}

	/**
	 * Drops the user meta cache entry for a user, so the next read goes to the database (or to the blanked read).
	 *
	 * @param int $user_id User ID.
	 */
	private function forget_meta( int $user_id ): void {
		wp_cache_delete( $user_id, 'user_meta' );
	}

	/**
	 * The map key of site 2, as core writes it.
	 */
	private function site_two_key(): string {
		global $wpdb;

		return $wpdb->base_prefix . '2_capabilities';
	}

	/**
	 * A site administrator: a role without delete_users, so it is not a super admin, with the rights a site administrator has.
	 */
	private function site_administrator(): WP_User {
		add_role(
			self::SITE_ADMIN,
			'Site administrator (test)',
			array(
				'read'           => true,
				'edit_posts'     => true,
				'manage_options' => true,
				'list_users'     => true,
				'edit_users'     => true,
				'create_users'   => true,
				'promote_users'  => true,
			)
		);

		return new WP_User( self::factory()->user->create( array( 'role' => self::SITE_ADMIN ) ) );
	}

	/**
	 * The stored site 2 map of a user, read after the blanked reads are removed.
	 *
	 * @param int $user_id User ID.
	 * @return mixed
	 */
	private function stored_site_two_map( int $user_id ): mixed {
		$this->restore_reads();
		$this->forget_meta( $user_id );

		return get_user_meta( $user_id, $this->site_two_key(), true );
	}

	public function test_on_a_network_a_blanked_meta_read_holds_and_locks_the_agent(): void {
		Agents::set_network_for_tests( true );
		$id = $this->agent();
		$this->forget_meta( $id );
		$this->blank_user_meta_load();

		$user = new WP_User( $id );

		$this->assertSame( array(), $user->roles, 'The blanked read leaves the user with no roles.' );
		$this->assertTrue( Agents::holds_agent_role( $user ), 'Fail closed: the agent role is treated as held.' );
		$this->assertTrue( Agents::is_locked_agent( $user ), 'Lockdown locks the account while the read fails.' );
		$this->assertFalse( Agents::is_agent( $user ), 'An unreadable user is never a dedicated agent, so it cannot connect.' );

		$this->restore_reads();
		$fresh = new WP_User( $id );

		$this->assertTrue( Agents::is_agent( $fresh ), 'Once the read works, the empty entry is gone and the agent is an agent again.' );
		$this->assertTrue( Agents::is_locked_agent( $fresh ) );
	}

	public function test_on_a_single_site_a_blanked_meta_read_holds_and_locks_a_user_with_no_roles(): void {
		Agents::set_network_for_tests( false );
		$id = $this->agent();
		$this->forget_meta( $id );
		$this->blank_user_meta_load();

		$user = new WP_User( $id );

		$this->assertSame( array(), $user->roles, 'The blanked read leaves the user with no roles.' );
		$this->assertTrue( Agents::holds_agent_role( $user ), 'Fail closed: a user with no roles and unreadable meta holds the agent role.' );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
		$this->assertFalse( Agents::is_agent( $user ) );

		$this->restore_reads();
		$fresh = new WP_User( $id );

		$this->assertTrue( Agents::is_agent( $fresh ), 'Once the read works, the user is a normal agent again.' );
		$this->assertTrue( Agents::holds_agent_role( $fresh ) );
		$this->assertTrue( Agents::is_locked_agent( $fresh ) );
	}

	public function test_leftover_rows_with_a_user_id_and_no_meta_key_do_not_make_the_meta_readable(): void {
		global $wpdb;

		foreach ( array( false, true ) as $network ) {
			Agents::set_network_for_tests( $network );
			$id = $this->agent();
			$this->forget_meta( $id );
			$this->blank_user_meta_load();

			// The read before the blanked one: rows with a user_id column and no meta_key column. Core caches them for the user under an empty key.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A fixture read that leaves rows behind for the blanked read.
			$wpdb->get_results( $wpdb->prepare( "SELECT user_id FROM $wpdb->usermeta WHERE user_id = %d LIMIT 2", $id ), ARRAY_A );

			// Core reads the missing meta_key column of the leftover rows, which is a PHP warning. It is not what this test is about.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored right after the reads.
			set_error_handler( static fn (): bool => true, E_WARNING );
			try {
				$user = new WP_User( $id );
				$keys = array_map( 'strval', array_keys( get_user_meta( $id ) ) );
				// Each check drops the cached entry, so the next one reads again and gets the leftover rows again.
				$holds  = Agents::holds_agent_role( $user );
				$locked = Agents::is_locked_agent( $user );
				$agent  = Agents::is_agent( $user );
			} finally {
				restore_error_handler();
			}

			$this->assertSame( array( '' ), $keys, 'Core cached the leftover rows under an empty key.' );
			$this->assertSame( array(), $user->roles );
			$this->assertTrue( $holds );
			$this->assertTrue( $locked );
			$this->assertFalse( $agent );

			$this->restore_reads();
			$this->assertTrue( Agents::is_agent( new WP_User( $id ) ), 'Once the read works, the user is a normal agent again.' );
		}
	}

	public function test_on_a_single_site_a_user_with_a_role_reads_no_meta_for_the_checks(): void {
		Agents::set_network_for_tests( false );
		$admin      = new WP_User( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$subscriber = new WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		foreach ( array( $admin, $subscriber ) as $user ) {
			$this->forget_meta( $user->ID );
			$answers = array();

			$reads = $this->count_user_meta_reads(
				static function () use ( $user, &$answers ): void {
					$answers = array(
						'holds'  => Agents::holds_agent_role( $user ),
						'locked' => Agents::is_locked_agent( $user ),
						'agent'  => Agents::is_agent( $user ),
					);
				}
			);

			$this->assertSame( 0, $reads, "A user with a role ({$user->roles[0]}) reads no user meta for the agent checks." );
			$this->assertFalse( $answers['holds'], "A {$user->roles[0]} does not hold the agent role." );
			$this->assertFalse( $answers['locked'], "A {$user->roles[0]} is not locked." );
			$this->assertFalse( $answers['agent'], "A {$user->roles[0]} is not an agent." );
		}
	}

	public function test_on_a_single_site_a_blanked_read_refuses_an_agent_password_sign_in(): void {
		Agents::set_network_for_tests( false );
		$id    = self::factory()->user->create(
			array(
				'role'      => Roles::ROLE,
				'user_pass' => self::PASSWORD,
			)
		);
		$login = ( new WP_User( $id ) )->user_login;
		$this->forget_meta( $id );
		$this->blank_user_meta_load();

		$result = wp_authenticate( $login, self::PASSWORD );

		$this->assertWPError( $result, 'The sign-in is refused while the meta read fails.' );
		$this->assertSame( 'steadhand_agent_login_blocked', $result->get_error_code() );

		$this->restore_reads();
		$after = wp_authenticate( $login, self::PASSWORD );

		$this->assertWPError( $after );
		$this->assertSame( 'steadhand_agent_login_blocked', $after->get_error_code(), 'The same agent is refused once the read works.' );
	}

	public function test_a_site_administrator_cannot_grant_the_agent_role_when_the_grant_read_is_blanked(): void {
		Agents::set_network_for_tests( true );
		$target = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $target, $this->site_two_key(), array( 'subscriber' => true ) );
		wp_set_current_user( $this->site_administrator()->ID );

		$this->blank_reads_matching( static fn ( string $query ): bool => str_contains( $query, 'steadhand:grant_rows' ) );

		$written = update_user_meta(
			$target,
			$this->site_two_key(),
			array(
				'subscriber' => true,
				Roles::ROLE  => true,
			)
		);

		$this->assertFalse( $written, 'The write is refused when the grant read is blanked.' );
		$map = $this->stored_site_two_map( $target );
		$this->assertSame( array( 'subscriber' => true ), $map, 'The stored map is unchanged.' );
	}

	public function test_a_site_administrator_cannot_grant_the_agent_role_on_leftover_rows_from_an_earlier_read(): void {
		global $wpdb;
		Agents::set_network_for_tests( true );
		$target = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $target, $this->site_two_key(), array( 'subscriber' => true ) );

		// Another user's map holds the agent role. Its row is what a read that did not flush would return for this key.
		$holder = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta(
			$holder,
			$this->site_two_key(),
			array(
				'subscriber' => true,
				Roles::ROLE  => true,
			)
		);
		$admin = $this->site_administrator();
		wp_set_current_user( $admin->ID );
		// The write and the guard's super admin check load a user's meta when its cache is cold, and that read would replace the rows
		// below. Warm the caches of the target and the acting user first, so the only read before the blanked one is the holder's.
		get_user_meta( $target );
		get_user_meta( $admin->ID );

		// A read that runs, so last_result holds the holder's row when the grant read is blanked.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixture read of another statement, so that last_result holds its rows.
		$wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $holder, $this->site_two_key() ), ARRAY_A );

		$this->blank_reads_matching( static fn ( string $query ): bool => str_contains( $query, 'steadhand:grant_rows' ) );

		$written = update_user_meta(
			$target,
			$this->site_two_key(),
			array(
				'subscriber' => true,
				Roles::ROLE  => true,
			)
		);

		$this->assertFalse( $written, 'The write is refused, not allowed on the leftover row that holds the agent role.' );
		$map = $this->stored_site_two_map( $target );
		$this->assertArrayNotHasKey( Roles::ROLE, (array) $map, 'The agent role is not stored.' );
	}
}
