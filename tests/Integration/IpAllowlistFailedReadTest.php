<?php
/**
 * The per-agent IP allowlist when the stored list cannot be read: a failed read refuses from every address, and the list is read from the
 * database, not from the user meta cache (SPEC §4.1, D28).
 *
 * A failed read is made with a query filter that blanks the statement. query() then returns false, sets no error, and keeps the rows of the
 * read before it. Core's user meta cache load can be blanked the same way, and a cache that holds no entry for the list says the list is
 * off. The list is read with a checked read (IpAllowlist::for_user()), so neither can turn it off.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\IpAllowlist;
use Steadhand\Plugin;
use Steadhand\Server;

/**
 * The client address is set through REMOTE_ADDR. The query filters this class adds are removed by restore_reads() and tearDown().
 */
final class IpAllowlistFailedReadTest extends TestCase {

	/** An address on the lists in these tests. */
	private const LISTED = '198.51.100.7';

	/** An address that is not on them. */
	private const OTHER = '203.0.113.9';

	/**
	 * The $_SERVER keys this test may change, with their values before the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $server_before = array();

	/**
	 * The query filters this class adds, removed by restore_reads() and tearDown().
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	protected function setUp(): void {
		parent::setUp();

		foreach ( array( 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_FORWARDED' ) as $key ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Saved and restored, never printed.
			$this->server_before[ $key ] = $_SERVER[ $key ] ?? null;
		}
		$_SERVER['REMOTE_ADDR'] = self::OTHER;
	}

	protected function tearDown(): void {
		$this->restore_reads();

		foreach ( $this->server_before as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}

		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Adds a query filter that blanks every statement the matcher accepts.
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
	 * Removes the query filters this class added, so reads are honest again.
	 */
	private function restore_reads(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();
	}

	/**
	 * Matches the statement that reads the stored list.
	 *
	 * @return callable
	 */
	private function is_list_read(): callable {
		return static fn ( string $query ): bool => str_contains( $query, 'steadhand:ip_list' );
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
	 * Runs a read of another row of the user meta table, so that last_result holds that row when the next read is blanked. The row is
	 * the user's own stored list, so a read that wrongly used the leftover would return the list.
	 *
	 * @param int $user_id The user whose rows are read.
	 */
	private function leave_user_meta_rows_of( int $user_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixture read that leaves rows in last_result for the blanked read to return.
		$wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM $wpdb->usermeta WHERE user_id = %d", $user_id ), ARRAY_A );
	}

	/**
	 * Runs a read that returns no rows, so that last_result is empty before a blanked cache load.
	 */
	private function leave_no_rows(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A fixture read that returns no rows, so that last_result is empty when the next read is blanked.
		$wpdb->get_results( "SELECT option_id FROM $wpdb->options WHERE 1 = 0", ARRAY_A );
	}

	/**
	 * A dedicated agent with a stored list.
	 *
	 * @param string[] $entries The stored list.
	 * @return int The agent's ID.
	 */
	private function agent_with_list( array $entries = array( self::LISTED ) ): int {
		$id = $this->make_agent();
		update_user_meta( $id, IpAllowlist::META_KEY, $entries );
		wp_cache_delete( $id, 'user_meta' );

		return $id;
	}

	public function test_a_stored_list_whose_read_fails_refuses_every_address(): void {
		$id                     = $this->agent_with_list();
		$_SERVER['REMOTE_ADDR'] = self::LISTED;

		$this->blank_reads_matching( $this->is_list_read() );

		$this->assertNull( IpAllowlist::for_user( $id ) );
		$this->assertFalse( IpAllowlist::allows( $id ), 'A listed address is refused when the list cannot be read.' );
		$this->assertFalse( IpAllowlist::evaluate( $id )['allowed'] );
	}

	public function test_a_failed_list_read_with_leftover_rows_from_an_earlier_query_still_refuses(): void {
		$id = $this->agent_with_list();
		$this->leave_user_meta_rows_of( $id );

		$this->blank_reads_matching( $this->is_list_read() );

		$this->assertNull( IpAllowlist::for_user( $id ), 'The rows of an earlier query are not the list.' );
		$this->assertFalse( IpAllowlist::allows( $id ) );
	}

	public function test_a_blanked_user_meta_cache_load_does_not_turn_the_stored_list_off(): void {
		$id = $this->agent_with_list();
		wp_cache_delete( $id, 'user_meta' );
		$this->leave_no_rows();

		$this->blank_reads_matching( $this->is_user_meta_load() );
		$for_user = IpAllowlist::for_user( $id );
		$allowed  = IpAllowlist::allows( $id );
		$this->restore_reads();

		$this->assertSame( array( self::LISTED ), $for_user, 'The stored list is read from the database, not from the blanked cache load.' );
		$this->assertFalse( $allowed, 'An unlisted address is refused.' );
	}

	public function test_a_poisoned_user_meta_cache_does_not_turn_the_stored_list_off(): void {
		$id = $this->agent_with_list();
		// A populated cache entry that holds no steadhand_allowed_ips key. An empty array would be a cache miss, so it would not poison the read.
		wp_cache_set( $id, array( 'nickname' => array( 'poisoned' ) ), 'user_meta' );

		$this->assertSame( array( self::LISTED ), IpAllowlist::for_user( $id ) );
		$this->assertFalse( IpAllowlist::allows( $id ), 'An unlisted address is refused.' );
	}

	public function test_an_agent_on_a_poisoned_cache_is_refused_at_the_transport_gate_from_an_unlisted_address(): void {
		$this->require_single_site();

		$id = $this->agent_with_list();
		wp_set_current_user( $id );
		wp_cache_set( $id, array( 'nickname' => array( 'poisoned' ) ), 'user_meta' );

		$server = new Server( ( new Plugin() )->registry() );

		$this->assertFalse( $server->can_connect(), 'An unlisted address is refused by the transport gate.' );

		$_SERVER['REMOTE_ADDR'] = self::LISTED;
		$this->assertTrue( $server->can_connect(), 'The same agent from a listed address is let through, so the refusal came from the list.' );
	}

	public function test_an_agent_with_no_stored_list_is_allowed_from_any_address_on_a_good_read(): void {
		$id = $this->make_agent();

		$this->assertSame( array(), IpAllowlist::for_user( $id ) );
		$this->assertTrue( IpAllowlist::allows( $id ) );
	}

	public function test_two_stored_rows_for_the_list_read_as_null(): void {
		$id = $this->make_agent();
		add_user_meta( $id, IpAllowlist::META_KEY, array( self::LISTED ) );
		add_user_meta( $id, IpAllowlist::META_KEY, array( '198.51.100.8' ) );

		$this->assertNull( IpAllowlist::for_user( $id ) );
		$this->assertFalse( IpAllowlist::allows( $id ) );
	}

	public function test_a_stored_non_array_value_reads_as_null(): void {
		$id = $this->make_agent();
		update_user_meta( $id, IpAllowlist::META_KEY, self::LISTED );

		$this->assertNull( IpAllowlist::for_user( $id ) );
		$this->assertFalse( IpAllowlist::allows( $id ) );
	}

	public function test_a_stored_empty_array_reads_as_no_list(): void {
		$id = $this->make_agent();
		update_user_meta( $id, IpAllowlist::META_KEY, array() );

		$this->assertSame( array(), IpAllowlist::for_user( $id ) );
		$this->assertTrue( IpAllowlist::allows( $id ) );
	}

	public function test_another_users_list_does_not_count(): void {
		$with_list    = $this->agent_with_list();
		$without_list = $this->make_agent();

		$this->assertSame( array( self::LISTED ), IpAllowlist::for_user( $with_list ) );
		$this->assertSame( array(), IpAllowlist::for_user( $without_list ) );
		$this->assertTrue( IpAllowlist::allows( $without_list ), 'The user with no list is not refused by another user\'s list.' );
	}
}
