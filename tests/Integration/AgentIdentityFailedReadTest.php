<?php
/**
 * Agent identity when the user meta read fails, and the grant guard's read when it fails (SPEC §4.1, D13).
 *
 * A failed read is made with a query filter that blanks the statement. query() then returns false, sets no error, and keeps the
 * rows of the read before it, so core takes the user's meta for whatever those rows were. The agent checks do not trust the user
 * object or the meta cache for this: they read the stored capability maps with a checked read (Agents::stored_agent_role()).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Agents;
use Steadhand\Roles;
use WP_User;

/**
 * The network is faked with Agents::set_network_for_tests(), as the other identity tests do. The filters this class adds are
 * removed by restore_reads() and tearDown().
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
		// Fixtures write the agent role, which AgentRoleGrants refuses on a network unless a super admin is acting.
		$this->act_as_super_admin();
	}

	protected function tearDown(): void {
		$this->restore_reads();
		wp_suspend_cache_addition( false );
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
	 * Adds a query filter that replaces every statement the matcher accepts with the given one.
	 *
	 * @param callable $matches     Receives the statement and returns true for a read to replace.
	 * @param string   $replacement The statement to run instead.
	 */
	private function rewrite_reads_matching( callable $matches, string $replacement ): void {
		$hook = static function ( $query ) use ( $matches, $replacement ) {
			return $matches( (string) $query ) ? $replacement : $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Blanks core's read of user meta for a set of users. An empty read runs first, so the blanked read returns no rows, which is
	 * the empty result core then caches.
	 */
	private function blank_user_meta_load(): void {
		$this->leave_no_rows();
		$this->blank_reads_matching( $this->is_user_meta_load() );
	}

	/**
	 * Blanks only the first user meta load after this call, so a later load is honest.
	 */
	private function blank_first_user_meta_load(): void {
		$loads = 0;
		$match = $this->is_user_meta_load();
		$this->blank_reads_matching(
			static function ( string $query ) use ( $match, &$loads ): bool {
				return $match( $query ) && 1 === ++$loads;
			}
		);
	}

	/**
	 * Matches core's statement that loads the user meta cache.
	 *
	 * @return callable
	 */
	private function is_user_meta_load(): callable {
		global $wpdb;

		$from = "FROM {$wpdb->usermeta} WHERE user_id IN";

		return static fn ( string $query ): bool => str_contains( $query, $from );
	}

	/**
	 * Runs a read that returns no rows, so that last_result is empty before a blanked read.
	 */
	private function leave_no_rows(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixture read that returns no rows, so that last_result is empty when the next read is blanked.
		$wpdb->get_results( "SELECT option_id FROM $wpdb->options WHERE 1 = 0", ARRAY_A );
	}

	/**
	 * Core's by-ID meta read for one row. It leaves that row as last_result, which is the leftover a later blanked read returns.
	 *
	 * @param int $meta_id Row ID in the user meta table.
	 */
	private function leave_meta_row_of( int $meta_id ): void {
		get_metadata_by_mid( 'user', $meta_id );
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
	 * A user with the agent role as its only role, with a known account password.
	 */
	private function agent(): int {
		return self::factory()->user->create(
			array(
				'role'      => Roles::ROLE,
				'user_pass' => self::PASSWORD,
			)
		);
	}

	/**
	 * Drops the cached user meta of a user, so the next read goes to the database (or to the blanked read).
	 *
	 * @param int $user_id User ID.
	 */
	private function forget_meta( int $user_id ): void {
		wp_cache_delete( $user_id, 'user_meta' );
	}

	/**
	 * The row ID of a user's nickname in the user meta table.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function nickname_row_id( int $user_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: reads the row ID that core's by-ID read asks for.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT umeta_id FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user_id, 'nickname' ) );
	}

	/**
	 * The map key of site 2, as core writes it.
	 */
	private function site_two_key(): string {
		global $wpdb;

		return $wpdb->base_prefix . '2_capabilities';
	}

	/**
	 * A site administrator: a role without delete_users, so it is not a super admin.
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

	/**
	 * The stored rows of a user under one meta key, read straight from the table.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Meta key.
	 * @return array<int, array<string, mixed>>
	 */
	private function stored_rows( int $user_id, string $meta_key ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Test fixture: reads the stored rows themselves.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key = %s", $user_id, $meta_key ), ARRAY_A );
	}

	/**
	 * Calls each agent check on a user object, as Lockdown does.
	 *
	 * @param WP_User $user User object.
	 * @return array{holds: bool, locked: bool, agent: bool}
	 */
	private function answers( WP_User $user ): array {
		return array(
			'holds'  => Agents::holds_agent_role( $user ),
			'locked' => Agents::is_locked_agent( $user ),
			'agent'  => Agents::is_agent( $user ),
		);
	}

	public function test_on_a_single_site_a_user_built_during_a_failed_meta_read_is_locked(): void {
		Agents::set_network_for_tests( false );
		$id = $this->agent();
		$this->forget_meta( $id );
		$this->blank_user_meta_load();

		$user = new WP_User( $id );

		$this->assertSame( array(), $user->roles, 'The blanked read leaves the object with no roles.' );
		$this->assertSame(
			array(
				'holds'  => true,
				'locked' => true,
				'agent'  => false,
			),
			$this->answers( $user ),
			'The stored map holds the agent role, so the user is locked. It is never an agent, so it cannot connect.'
		);

		$this->restore_reads();
		$this->forget_meta( $id );

		$this->assertTrue( Agents::is_agent( new WP_User( $id ) ), 'Once the read works, the user is an agent again.' );
	}

	public function test_on_a_network_a_user_built_during_a_failed_meta_read_is_locked(): void {
		Agents::set_network_for_tests( true );
		$id = $this->agent();
		$this->forget_meta( $id );
		$this->blank_user_meta_load();

		$user = new WP_User( $id );

		$this->assertSame( array(), $user->roles );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
		$this->assertFalse( Agents::is_agent( $user ) );
	}

	/**
	 * The same object, checked twice after the reads work again: the stored map answers each time, so the answer does not change.
	 */
	public function test_a_stale_user_object_stays_locked_on_every_check(): void {
		Agents::set_network_for_tests( false );
		$id = $this->agent();
		$this->forget_meta( $id );
		$this->blank_user_meta_load();
		$user = new WP_User( $id );
		$this->restore_reads();
		$this->forget_meta( $id );

		$this->assertTrue( Agents::is_locked_agent( $user ), 'First check: the stored map holds the agent role.' );
		$this->assertTrue( Agents::is_locked_agent( $user ), 'Second check on the same object: still locked.' );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
	}

	/**
	 * A partial read: core's by-ID read left one row (the nickname) as the last result, so the failed load caches only that row. The
	 * meta is then not empty and has no capability map, which the object alone cannot tell from an ordinary user.
	 */
	public function test_on_a_single_site_a_partial_leftover_does_not_unlock_the_agent(): void {
		Agents::set_network_for_tests( false );
		$id = $this->agent();
		$this->leave_meta_row_of( $this->nickname_row_id( $id ) );
		$this->forget_meta( $id );
		$this->blank_reads_matching( $this->is_user_meta_load() );

		$user = new WP_User( $id );

		$this->assertSame( array(), $user->roles, 'The partial rows give the object no capability map, so it has no roles.' );
		$this->assertTrue( Agents::holds_agent_role( $user ) );
		$this->assertTrue( Agents::is_locked_agent( $user ), 'The stored map is read, not the partial meta.' );
	}

	public function test_on_a_network_a_partial_leftover_does_not_unlock_the_agent(): void {
		Agents::set_network_for_tests( true );
		$id = $this->agent();
		$this->leave_meta_row_of( $this->nickname_row_id( $id ) );
		$this->forget_meta( $id );
		$this->blank_reads_matching( $this->is_user_meta_load() );

		$user = new WP_User( $id );

		$this->assertTrue( Agents::holds_agent_role( $user ) );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
	}

	/**
	 * Sign-in where only the first meta load fails: the user object that wp_authenticate() builds from the failed load is refused.
	 */
	public function test_on_a_single_site_a_sign_in_is_refused_when_only_the_first_meta_load_fails(): void {
		Agents::set_network_for_tests( false );
		$id    = $this->agent();
		$login = ( new WP_User( $id ) )->user_login;
		$this->forget_meta( $id );
		$this->leave_no_rows();

		wp_suspend_cache_addition( true );
		$this->blank_first_user_meta_load();
		try {
			$result = wp_authenticate( $login, self::PASSWORD );
		} finally {
			$this->restore_reads();
			wp_suspend_cache_addition( false );
		}

		$this->assertWPError( $result, 'The sign-in is refused although the first meta load failed.' );
		$this->assertSame( 'steadhand_agent_login_blocked', $result->get_error_code() );
	}

	public function test_on_a_network_a_sign_in_is_refused_when_only_the_first_meta_load_fails(): void {
		Agents::set_network_for_tests( true );
		$id    = $this->agent();
		$login = ( new WP_User( $id ) )->user_login;
		$this->forget_meta( $id );
		$this->leave_no_rows();

		wp_suspend_cache_addition( true );
		$this->blank_first_user_meta_load();
		try {
			$result = wp_authenticate( $login, self::PASSWORD );
		} finally {
			$this->restore_reads();
			wp_suspend_cache_addition( false );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_agent_login_blocked', $result->get_error_code() );
	}

	public function test_a_blanked_stored_map_read_locks_a_user_with_no_roles(): void {
		Agents::set_network_for_tests( false );
		$id = $this->agent();
		$this->forget_meta( $id );
		$this->blank_user_meta_load();
		$user = new WP_User( $id );
		$this->restore_reads();
		$this->forget_meta( $id );

		$this->blank_reads_matching( static fn ( string $query ): bool => str_contains( $query, 'steadhand:agent_maps' ) );

		$this->assertTrue( Agents::holds_agent_role( $user ), 'A failed stored-map read is unknown, so the user is held.' );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
	}

	public function test_a_stored_map_read_that_fails_after_leftover_rows_locks_a_user_with_no_roles(): void {
		Agents::set_network_for_tests( false );
		$id = $this->agent();
		$this->forget_meta( $id );
		$this->blank_user_meta_load();
		$user = new WP_User( $id );
		$this->restore_reads();
		$this->forget_meta( $id );

		// Leftover rows from an earlier query: a failed read still returns null, not those rows.
		$this->leave_meta_row_of( $this->nickname_row_id( $id ) );
		$this->blank_reads_matching( static fn ( string $query ): bool => str_contains( $query, 'steadhand:agent_maps' ) );

		$this->assertTrue( Agents::is_locked_agent( $user ) );
	}

	public function test_on_a_single_site_a_user_with_no_usermeta_rows_is_not_locked(): void {
		Agents::set_network_for_tests( false );
		$id = $this->agent();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: removes every meta row of the user, so its stored read is clean and empty.
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->usermeta, array( 'user_id' => $id ) );
		$this->forget_meta( $id );

		$user = new WP_User( $id );

		$this->assertFalse( Agents::holds_agent_role( $user ), 'A clean read with no rows is an answer: no agent role.' );
		$this->assertFalse( Agents::is_locked_agent( $user ) );

		$result = wp_authenticate( $user->user_login, self::PASSWORD );

		$this->assertInstanceOf( WP_User::class, $result, 'A user with no meta rows and a clean read signs in, as on main.' );
	}

	public function test_on_a_single_site_a_roleless_user_with_normal_meta_is_not_locked(): void {
		Agents::set_network_for_tests( false );
		$id = self::factory()->user->create( array( 'role' => '' ) );
		$this->forget_meta( $id );

		$user = new WP_User( $id );

		$this->assertSame( array(), $user->roles );
		$this->assertFalse( Agents::holds_agent_role( $user ) );
		$this->assertFalse( Agents::is_locked_agent( $user ) );
	}

	public function test_on_a_single_site_a_corrupt_stored_map_locks_a_roleless_user(): void {
		Agents::set_network_for_tests( false );
		$id = self::factory()->user->create( array( 'role' => '' ) );
		update_user_meta( $id, $GLOBALS['wpdb']->get_blog_prefix() . 'capabilities', 'not a map' );
		$this->forget_meta( $id );

		$user = new WP_User( $id );

		$this->assertSame( array(), $user->roles, 'A map that is not an array gives no roles.' );
		$this->assertTrue( Agents::holds_agent_role( $user ), 'A map that is not a map is held, fail closed.' );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
	}

	public function test_on_a_network_the_stored_map_decides_when_the_cache_shows_no_agent_role(): void {
		Agents::set_network_for_tests( true );
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta(
			$id,
			$this->site_two_key(),
			array(
				'subscriber' => true,
				Roles::ROLE  => true,
			)
		);
		// A poisoned cache entry: the user's meta shows a nickname only, so the cached maps show no agent role.
		wp_cache_set( $id, array( 'nickname' => array( 'x' ) ), 'user_meta' );

		$user = new WP_User( $id );

		$this->assertTrue( Agents::holds_agent_role( $user ), 'The stored site 2 map holds the agent role.' );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
		$this->assertFalse( Agents::is_agent( $user ) );
	}

	public function test_on_a_network_a_blanked_stored_map_read_locks_a_user_whose_cached_maps_show_no_agent_role(): void {
		Agents::set_network_for_tests( true );
		$user = new WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertFalse( Agents::holds_agent_role( $user ), 'Control: with the stored maps readable, a subscriber does not hold the agent role.' );

		$this->blank_reads_matching( static fn ( string $query ): bool => str_contains( $query, 'steadhand:agent_maps' ) );

		$this->assertTrue( Agents::holds_agent_role( $user ), 'The stored maps cannot be read, so the role is treated as held.' );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
	}

	public function test_on_a_network_a_stored_agent_key_counts_whatever_its_value(): void {
		Agents::set_network_for_tests( true );
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $id, $this->site_two_key(), array( Roles::ROLE => false ) );
		// The cached maps show no agent role, so the stored maps decide.
		wp_cache_set( $id, array( 'nickname' => array( 'x' ) ), 'user_meta' );

		$user = new WP_User( $id );

		$this->assertTrue( Agents::holds_agent_role( $user ), 'The key is in a stored map, whatever its value.' );
		$this->assertTrue( Agents::is_locked_agent( $user ) );
	}

	public function test_the_stored_maps_of_another_user_do_not_count(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$roleless   = self::factory()->user->create( array( 'role' => '' ) );
		// Created after the two users above, so its ID is higher than theirs.
		$this->agent();

		Agents::set_network_for_tests( true );
		$user = new WP_User( $subscriber );
		$this->assertFalse( Agents::holds_agent_role( $user ), 'On a network: only the user\'s own stored maps are read.' );
		$this->assertFalse( Agents::is_locked_agent( $user ) );

		Agents::set_network_for_tests( false );
		$user = new WP_User( $roleless );
		$this->assertFalse( Agents::holds_agent_role( $user ), 'On a single site: only the user\'s own stored map is read.' );
		$this->assertFalse( Agents::is_locked_agent( $user ) );
	}

	/**
	 * Control: a user with a role reads no user meta for the two checks.
	 */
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

	/**
	 * A blanked grant read refuses a grant of the agent role on a map key.
	 */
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
		$this->assertSame( array( 'subscriber' => true ), $this->stored_site_two_map( $target ), 'The stored map is unchanged.' );
	}

	/**
	 * A grant read that returns leftover rows holding the agent role is not used.
	 */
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
		$this->assertArrayNotHasKey( Roles::ROLE, (array) $this->stored_site_two_map( $target ), 'The agent role is not stored.' );
	}

	/**
	 * A NULL stored value is a normal value: a non-super-admin's update of an odd key over it is stored.
	 */
	public function test_a_non_super_admin_can_update_an_odd_key_over_a_stored_null_value(): void {
		Agents::set_network_for_tests( true );
		$target = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		add_user_meta( $target, 'my-plugin-key', null );

		$stored = $this->stored_rows( $target, 'my-plugin-key' );
		$this->assertCount( 1, $stored, 'The NULL value is stored as a row.' );
		$this->assertNull( $stored[0]['meta_value'] );

		wp_set_current_user( $this->site_administrator()->ID );

		$this->assertTrue( update_user_meta( $target, 'my-plugin-key', 'new value' ), 'The update goes through.' );
		$this->forget_meta( $target );
		$this->assertSame( 'new value', get_user_meta( $target, 'my-plugin-key', true ) );
	}

	/**
	 * With the grant read blanked, an odd-key update of a stored non-array value is refused (the guard returns false on a failed read).
	 */
	public function test_an_odd_key_update_is_refused_when_the_grant_read_is_blanked(): void {
		Agents::set_network_for_tests( true );
		$target = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $target, 'my-plugin-key', 'x' );
		wp_set_current_user( $this->site_administrator()->ID );

		$this->blank_reads_matching( static fn ( string $query ): bool => str_contains( $query, 'steadhand:grant_rows' ) );

		$this->assertFalse( update_user_meta( $target, 'my-plugin-key', 'new value' ), 'The write is refused when the read fails.' );
		$this->restore_reads();
		$this->forget_meta( $target );
		$this->assertSame( 'x', get_user_meta( $target, 'my-plugin-key', true ), 'The stored value is unchanged.' );
	}

	/**
	 * A row whose key is SQL NULL is not a key the guard can compare, so an odd-key update is refused. The statement is rewritten
	 * to return such a row; a real table allows NULL in meta_key, so this is the shape the database can return.
	 */
	public function test_an_odd_key_update_is_refused_when_the_grant_read_returns_a_row_with_no_key(): void {
		Agents::set_network_for_tests( true );
		$target = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $target, 'my-plugin-key', 'x' );
		wp_set_current_user( $this->site_administrator()->ID );

		$this->rewrite_reads_matching(
			static fn ( string $query ): bool => str_contains( $query, 'steadhand:grant_rows' ),
			"SELECT /* steadhand:grant_rows */ NULL AS meta_key, 'x' AS meta_value"
		);

		$this->assertFalse( update_user_meta( $target, 'my-plugin-key', 'new value' ), 'The write is refused when a row has no key.' );
		$this->restore_reads();
		$this->forget_meta( $target );
		$this->assertSame( 'x', get_user_meta( $target, 'my-plugin-key', true ) );
	}
}
