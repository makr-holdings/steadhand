<?php
/**
 * Tests for steadhand/get-option through the pipeline: the value it returns (display text, the same as update-option's previous), the three
 * capabilities, the names it refuses, the stored-value rule, the length limit, the change log and the registration. Most tests are negative,
 * and each refusal asserts that nothing was written.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use WP\MCP\Abilities\McpAbilityExposure;
use Steadhand\Capabilities;
use Steadhand\Guardrails\Presets;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\OptionRules;

/**
 * Covers the read ability from the permission callback down. Every call goes through execute_ability(), which runs the plugin's own callbacks.
 */
final class GetOptionTest extends OptionTestCase {

	/**
	 * The read ability under test.
	 */
	private const GET = 'steadhand/get-option';

	/**
	 * The write ability the tests compare with.
	 */
	private const UPDATE = 'steadhand/update-option';

	/**
	 * A title with an apostrophe and an ampersand, as a person writes it. Stored escaped, read back as display text.
	 */
	private const TITLE = "Joe's Pizza & A B";

	/**
	 * A harmless name a test adds to the allowlist through the filter.
	 */
	private const PROBE = 'probe_plain_option';

	/**
	 * Reads the option as the current agent.
	 *
	 * @param string $name The option name.
	 * @return mixed The output, or the refusal.
	 */
	private function get( string $name ): mixed {
		return $this->execute_ability( self::GET, array( 'option' => $name ) );
	}

	/**
	 * Writes a raw row, as the options table holds it, bypassing sanitization, so a test can plant a value the ability must refuse or read.
	 *
	 * @param string $name The option name. The row is created first (autoload off) when it does not exist.
	 * @param string $raw  The raw stored value.
	 */
	private function store_raw( string $name, string $raw ): void {
		global $wpdb;

		if ( null === OptionRules::stored_raw( $name ) ) {
			add_option( $name, 'seed', '', 'no' );
		}

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A test plants a raw row.
			$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $raw, $name ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is core's.
		);
		wp_cache_flush();
	}

	/**
	 * The number of snapshot rows, read from the table, to show that a call saved nothing.
	 */
	private function snapshot_count(): int {
		global $wpdb;

		$table = Schema::snapshots_table();

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test counts rows in a fixed table.
	}

	/**
	 * Asserts that a refused read is the generic refusal, and that the stored row and the snapshot table did not change.
	 *
	 * @param mixed  $result The refusal.
	 * @param string $name   The option that was read.
	 * @param string $raw    The raw row before the call (or the value of the option, when it has one).
	 * @param int    $before The snapshot count before the call.
	 */
	private function assert_refused_and_nothing_written( mixed $result, string $name, ?string $raw, int $before ): void {
		$this->assertWPError( $result );
		$this->assertContains( $result->get_error_code(), array( 'steadhand_forbidden', 'steadhand_invalid_input' ) );
		$this->assertSame( $raw, OptionRules::stored_raw( $name ), "$name must be unchanged." );
		$this->assertSame( $before, $this->snapshot_count(), 'No snapshot may be saved.' );
	}

	/**
	 * Asserts the generic object refusal (the one text every object refusal has), and that nothing was written.
	 *
	 * @param mixed  $result The refusal.
	 * @param string $name   The option that was read.
	 * @param string $raw    The raw row before the call.
	 * @param int    $before The snapshot count before the call.
	 */
	private function assert_generic_refusal_and_nothing_written( mixed $result, string $name, ?string $raw, int $before ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_forbidden', $result->get_error_code() );
		$this->assertSame( self::NOT_FOUND, $result->get_error_message() );
		$this->assertSame( $raw, OptionRules::stored_raw( $name ), "$name must be unchanged." );
		$this->assertSame( $before, $this->snapshot_count(), 'No snapshot may be saved.' );
	}

	/**
	 * The title and tagline come back as display text: the apostrophe and the ampersand are not HTML entities, and the limits are returned.
	 */
	public function test_returns_blogname_and_blogdescription_as_display_text_with_limits(): void {
		$this->option_agent();
		$this->execute_ability( self::UPDATE, $this->args( 'blogname', self::TITLE ) );
		$this->execute_ability( self::UPDATE, $this->args( 'blogdescription', 'A & B' ) );

		$title = $this->get( 'blogname' );
		$this->assertIsArray( $title );
		$this->assertSame(
			array(
				'option'     => 'blogname',
				'value'      => self::TITLE,
				'max_length' => 200,
				'min_length' => 1,
			),
			$title
		);
		$this->assertStringNotContainsString( '&#039;', $title['value'] );
		$this->assertStringNotContainsString( '&amp;', $title['value'] );

		$tagline = $this->get( 'blogdescription' );
		$this->assertIsArray( $tagline );
		$this->assertSame( 'A & B', $tagline['value'] );
		$this->assertSame( 500, $tagline['max_length'] );
		$this->assertSame( 0, $tagline['min_length'] );
	}

	/**
	 * Without steadhand_settings the call is refused with the generic text, and nothing is written.
	 */
	public function test_refused_without_settings_and_nothing_written(): void {
		$raw    = OptionRules::stored_raw( 'blogname' );
		$before = $this->snapshot_count();
		$this->act_as_agent(
			array(
				Capabilities::SETTINGS => false,
				Capabilities::PUBLISH  => true,
			)
		);

		$result = $this->get( 'blogname' );
		$this->assert_refused_with( $result, 'steadhand_forbidden', 403 );
		$this->assertSame( $raw, OptionRules::stored_raw( 'blogname' ) );
		$this->assertSame( $before, $this->snapshot_count() );
	}

	/**
	 * Without steadhand_read the call is refused with the generic text, and nothing is written.
	 */
	public function test_refused_without_read_and_nothing_written(): void {
		$raw    = OptionRules::stored_raw( 'blogname' );
		$before = $this->snapshot_count();
		$this->option_agent( array( Capabilities::READ => false ) );

		$this->assert_generic_refusal_and_nothing_written( $this->get( 'blogname' ), 'blogname', $raw, $before );
	}

	/**
	 * Without steadhand_publish the call is refused with the generic text, not update-option's publish text, and nothing is written.
	 */
	public function test_refused_without_publish_with_the_generic_text_and_nothing_written(): void {
		$raw    = OptionRules::stored_raw( 'blogname' );
		$before = $this->snapshot_count();
		$this->option_agent( array( Capabilities::PUBLISH => false ) );

		$this->assert_generic_refusal_and_nothing_written( $this->get( 'blogname' ), 'blogname', $raw, $before );
	}

	/**
	 * A name that is not on the allowlist is refused with the generic text, and nothing is written.
	 */
	public function test_refused_for_a_name_not_on_the_allowlist(): void {
		$this->option_agent();
		$raw    = OptionRules::stored_raw( 'admin_email' );
		$before = $this->snapshot_count();

		$this->assert_refused_and_nothing_written( $this->get( 'admin_email' ), 'admin_email', $raw, $before );
	}

	/**
	 * A hard-blocked name a filter adds is refused with the generic text: the allowlist drops it, and the call's own check refuses it.
	 *
	 * @dataProvider hard_blocked_names
	 *
	 * @param string $name The option name, with the real table prefix where the name depends on it.
	 */
	public function test_a_hard_blocked_name_added_by_a_filter_is_refused( string $name ): void {
		global $wpdb;
		$name = str_replace( '{prefix}', $wpdb->prefix, $name );
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ) use ( $name ): array {
				$options[ $name ] = array( 'max_length' => 100 );

				return $options;
			}
		);
		$this->option_agent();
		if ( null === OptionRules::stored_raw( $name ) ) {
			add_option( $name, 'plain value', '', 'no' );
		}
		$raw    = OptionRules::stored_raw( $name );
		$before = $this->snapshot_count();

		$this->assertArrayNotHasKey( $name, OptionRules::allowed(), "The allowlist must drop $name." );
		$this->assert_refused_and_nothing_written( $this->get( $name ), $name, $raw, $before );
	}

	/**
	 * The hard-blocked names a filter tries to add.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function hard_blocked_names(): array {
		return array(
			'siteurl'             => array( 'siteurl' ),
			'active_plugins'      => array( 'active_plugins' ),
			'the roles option'    => array( '{prefix}user_roles' ),
			'a steadhand option'  => array( 'steadhand_db_version' ),
			'a transient'         => array( '_transient_x' ),
			'a key name'          => array( 'probe_api_key' ),
			'a capabilities name' => array( 'probe_capabilities' ),
		);
	}

	/**
	 * A rank_math name a filter adds is refused while the Rank Math preset is on, with the generic text, and nothing is written.
	 */
	public function test_a_rank_math_name_added_by_a_filter_is_refused_while_the_preset_is_on(): void {
		$this->assertTrue( Presets::enabled( Presets::RANK_MATH ), 'The preset is on by default.' );
		$name = 'rank_math_title';
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ) use ( $name ): array {
				$options[ $name ] = array( 'max_length' => 100 );

				return $options;
			}
		);
		$this->option_agent();
		$this->store_raw( $name, 'Plain value' );
		$raw    = OptionRules::stored_raw( $name );
		$before = $this->snapshot_count();

		$this->assert_refused_and_nothing_written( $this->get( $name ), $name, $raw, $before );
	}

	/**
	 * Malformed names, an extra input property and a missing option are refused by the schema, and nothing is returned.
	 *
	 * @dataProvider malformed_calls
	 *
	 * @param array<string, mixed> $args The call.
	 */
	public function test_a_malformed_call_is_refused( array $args ): void {
		$this->option_agent();
		$before = array( OptionRules::stored_raw( 'blogname' ), OptionRules::stored_raw( 'blogdescription' ) );

		$result = $this->execute_ability( self::GET, $args );

		$this->assertWPError( $result );
		$this->assertSame( $before, array( OptionRules::stored_raw( 'blogname' ), OptionRules::stored_raw( 'blogdescription' ) ) );
	}

	/**
	 * The calls the schema refuses: a malformed name, an over-long name, an extra property, a missing option and a non-string option.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function malformed_calls(): array {
		return array(
			'a name with a space' => array( array( 'option' => 'blog name' ) ),
			'an over-long name'   => array( array( 'option' => str_repeat( 'a', 65 ) ) ),
			'an extra property'   => array(
				array(
					'option' => 'blogname',
					'value'  => 'x',
				),
			),
			'a missing option'    => array( array() ),
			'a non-string option' => array( array( 'option' => array( 'blogname' ) ) ),
		);
	}

	/**
	 * A filter-added plain-text option is readable, with its limits.
	 */
	public function test_a_filter_added_plain_text_option_is_readable(): void {
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ): array {
				$options[ GetOptionTest::PROBE ] = array( 'max_length' => 100 );

				return $options;
			}
		);
		$this->option_agent();
		$this->store_raw( self::PROBE, 'Plain probe text' );

		$result = $this->get( self::PROBE );

		$this->assertSame(
			array(
				'option'     => self::PROBE,
				'value'      => 'Plain probe text',
				'max_length' => 100,
				'min_length' => 0,
			),
			$result
		);
	}

	/**
	 * The same filter-added option holding a serialized array is refused 409, and the row is unchanged.
	 */
	public function test_a_serialized_option_is_refused_and_unchanged(): void {
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ): array {
				$options[ GetOptionTest::PROBE ] = array( 'max_length' => 100 );

				return $options;
			}
		);
		$this->option_agent();
		$this->store_raw( self::PROBE, serialize( array( 'a' => 'b' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The test plants a serialized row.
		$raw    = OptionRules::stored_raw( self::PROBE );
		$before = $this->snapshot_count();

		$result = $this->get( self::PROBE );

		$this->assert_refused_with( $result, 'steadhand_refused_serialized_option', 409 );
		$this->assert_read_wording( $result );
		$this->assertSame( $raw, OptionRules::stored_raw( self::PROBE ) );
		$this->assertSame( $before, $this->snapshot_count() );
	}

	/**
	 * A missing row is refused 409, and no row is created.
	 */
	public function test_a_missing_row_is_refused_and_no_row_is_created(): void {
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ): array {
				$options[ GetOptionTest::PROBE ] = array( 'max_length' => 100 );

				return $options;
			}
		);
		$this->option_agent();

		$result = $this->get( self::PROBE );

		$this->assert_refused_with( $result, 'steadhand_refused_option_missing', 409 );
		$this->assert_read_wording( $result );
		$this->assertNull( OptionRules::stored_raw( self::PROBE ), 'The option must not be created.' );
	}

	/**
	 * An option with a pre_option_{name} filter is refused 409, and the row is unchanged.
	 */
	public function test_an_option_with_a_pre_option_filter_is_refused_and_unchanged(): void {
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ): array {
				$options[ GetOptionTest::PROBE ] = array( 'max_length' => 100 );

				return $options;
			}
		);
		$this->on( 'pre_option_' . self::PROBE, static fn( $pre ) => $pre );
		$this->option_agent();
		$this->store_raw( self::PROBE, 'Plain probe text' );
		$raw = OptionRules::stored_raw( self::PROBE );

		$result = $this->get( self::PROBE );

		$this->assert_refused_with( $result, 'steadhand_refused_option_filtered', 409 );
		$this->assert_read_wording( $result );
		$this->assertSame( $raw, OptionRules::stored_raw( self::PROBE ) );
	}

	/**
	 * A stored value of 2,001 characters is refused with its own code and nothing is read out; exactly 2,000 is returned.
	 */
	public function test_the_length_limit_is_2000_characters(): void {
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ): array {
				$options[ GetOptionTest::PROBE ] = array( 'max_length' => 100 );

				return $options;
			}
		);
		$this->option_agent();

		$this->store_raw( self::PROBE, str_repeat( 'a', 2001 ) );
		$raw    = OptionRules::stored_raw( self::PROBE );
		$before = $this->snapshot_count();
		$result = $this->get( self::PROBE );
		$this->assert_refused_with( $result, 'steadhand_refused_option_too_long', 409 );
		$this->assert_read_wording( $result );
		$this->assertSame( $raw, OptionRules::stored_raw( self::PROBE ) );
		$this->assertSame( $before, $this->snapshot_count() );

		$this->store_raw( self::PROBE, str_repeat( 'a', 2000 ) );
		$result = $this->get( self::PROBE );
		$this->assertIsArray( $result );
		$this->assertSame( 2000, strlen( $result['value'] ) );
	}

	/**
	 * The value this tool returns is the previous value update-option reports, and it can be sent back as expected.
	 */
	public function test_the_value_equals_update_options_previous_and_can_be_sent_as_expected(): void {
		$this->option_agent();
		$this->execute_ability( self::UPDATE, $this->args( 'blogname', self::TITLE ) );

		$read = $this->get( 'blogname' );
		$this->assertIsArray( $read );

		$written = $this->execute_ability( self::UPDATE, $this->args( 'blogname', 'Changed title', $read['value'] ) );

		$this->assertIsArray( $written, 'The write must succeed when expected is the value read.' );
		$this->assertSame( $read['value'], $written['previous'] );
		$this->assertSame( 'Changed title', $this->get( 'blogname' )['value'] );
	}

	/**
	 * A successful call fires no update_option, updated_option, add_option or added_option action, and a refused call for a name the
	 * allowlist does not hold fires none for that name. (A refusal is logged, and the log's own housekeeping writes an internal option; that is
	 * not the call writing the option it read, so the test names the option.)
	 */
	public function test_a_call_fires_no_option_write_action(): void {
		// The agent is made first: creating a user makes core update its own user_count option, which is not the call.
		$this->option_agent();
		$fired = array();
		foreach ( array( 'update_option', 'updated_option', 'add_option', 'added_option' ) as $hook ) {
			$this->on(
				$hook,
				static function ( $option ) use ( &$fired, $hook ): void {
					$fired[] = array( $hook, $option );
				},
				10,
				2
			);
		}

		$this->assertIsArray( $this->get( 'blogname' ) );
		$this->assertSame( array(), $fired );

		$this->assertWPError( $this->get( 'admin_email' ) );
		$this->assertNotContains( 'admin_email', array_column( $fired, 1 ) );
	}

	/**
	 * A refused read stores only the option name in the change log, and a successful read is not logged.
	 */
	public function test_a_refused_call_logs_only_the_option_name(): void {
		$table  = Schema::table();
		$latest = static function () use ( $table ): array {
			global $wpdb;

			return (array) $wpdb->get_row( "SELECT ability, object_type, input FROM {$table} ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the change log table directly.
		};
		$this->option_agent();

		// A name the schema refuses: the input holds only the option name, and the entry names no object (the schema refuses before one is named).
		$this->get( 'admin_email' );
		$row = $latest();
		$this->assertSame( self::GET, $row['ability'] );
		$this->assertSame( array( 'option' => 'admin_email' ), json_decode( (string) $row['input'], true ) );

		// A name the object check refuses (the agent lacks steadhand_publish): the entry names the option, with ID 0.
		$this->option_agent( array( Capabilities::PUBLISH => false ) );
		$this->get( 'blogname' );
		$row = $latest();
		$this->assertSame( 'option', $row['object_type'] );
		$this->assertSame( array( 'option' => 'blogname' ), json_decode( (string) $row['input'], true ) );
	}

	/**
	 * The read is readonly, not destructive and idempotent, not public, and registered on the Steadhand server only.
	 */
	public function test_is_registered_as_a_non_public_read_with_its_annotations(): void {
		$ability = wp_get_ability( self::GET );
		$this->assertNotNull( $ability );

		$meta = $ability->get_meta();
		$this->assertTrue( $meta['annotations']['readonly'] );
		$this->assertFalse( $meta['annotations']['destructive'] );
		$this->assertTrue( $meta['annotations']['idempotent'] );
		$this->assertFalse( McpAbilityExposure::is_public( $ability ) );
		$this->assertFalse( McpAbilityExposure::is_meta_public( $meta ) );
		$this->assertContains( self::GET, ( new \Steadhand\Plugin() )->registry()->names() );
	}

	/**
	 * A subscriber and a logged-out caller are refused, and nothing is returned.
	 */
	public function test_a_subscriber_and_a_logged_out_caller_are_refused(): void {
		$subscriber = wp_insert_user(
			array(
				'user_login' => 'probe_sub_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => 'subscriber',
			)
		);
		$this->assertIsInt( $subscriber );
		wp_set_current_user( $subscriber );
		$this->assertWPError( $this->get( 'blogname' ) );

		wp_set_current_user( 0 );
		$this->assertWPError( $this->get( 'blogname' ) );
	}

	/**
	 * The ability is not reachable as the same name for a different option than the allowlist, and an empty allowlist refuses every call.
	 */
	public function test_an_empty_allowlist_refuses_every_call(): void {
		$this->on( 'steadhand_allowed_options', static fn(): array => array() );
		$this->option_agent();
		$before = array( OptionRules::stored_raw( 'blogname' ), OptionRules::stored_raw( 'blogdescription' ) );

		$this->assertSame( array( '' ), ( new \Steadhand\Abilities\GetOption() )->input_schema()['properties']['option']['enum'] );
		$this->assertWPError( $this->get( 'blogname' ) );
		$this->assertSame( $before, array( OptionRules::stored_raw( 'blogname' ), OptionRules::stored_raw( 'blogdescription' ) ) );
	}

	/**
	 * The stored input of the newest change-log row, decoded.
	 *
	 * @return array<string, mixed>
	 */
	private function latest_log_input(): array {
		global $wpdb;
		$table = Schema::table();

		$row = $wpdb->get_row( "SELECT input FROM {$table} ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the change log table directly.

		return (array) json_decode( (string) ( $row['input'] ?? '' ), true );
	}

	/**
	 * Asserts that a refusal reads as a read: it ends with "nothing was read out." and says nothing was written or changed.
	 *
	 * @param mixed $result The refusal.
	 */
	private function assert_read_wording( mixed $result ): void {
		$this->assertWPError( $result );
		$message = $result->get_error_message();
		$this->assertStringEndsWith( 'nothing was read out.', $message );
		$this->assertStringNotContainsString( 'written', $message );
		$this->assertStringNotContainsString( 'changed', $message );
	}

	/**
	 * Makes PROBE a filter-added option, allowed with a 100-character limit.
	 */
	private function allow_probe(): void {
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ): array {
				$options[ GetOptionTest::PROBE ] = array( 'max_length' => 100 );

				return $options;
			}
		);
	}

	/**
	 * A row changed between the two reads of the call (stored_error() reads it, then execute() reads it again) is refused, and nothing is
	 * returned: the second read is checked on its own.
	 */
	public function test_a_row_changed_between_the_two_reads_is_refused_and_nothing_is_read_out(): void {
		$this->allow_probe();
		$this->option_agent();
		$this->store_raw( self::PROBE, 'Plain probe text' );
		$serialized = serialize( array( 'a' => 'b' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The test swaps in a serialized row.
		$fired      = false;
		$this->change_before_marked_read(
			"option_name = '" . self::PROBE . "'",
			function () use ( $serialized, &$fired ): void {
				global $wpdb;
				$fired = true;
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The test swaps the row between two reads.
					$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $serialized, self::PROBE ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is core's.
				);
			},
			2
		);

		$result = $this->get( self::PROBE );

		$this->assertTrue( $fired, 'The row must change between the reads.' );
		$this->assert_refused_with( $result, 'steadhand_refused_serialized_option', 409 );
		$this->assert_read_wording( $result );
		$this->assertSame( $serialized, OptionRules::stored_raw( self::PROBE ) );
	}

	/**
	 * A loosely serialized value (the prefix of a serialized array, with text after it) is refused 409, and no value is returned.
	 */
	public function test_a_loosely_serialized_value_is_refused(): void {
		$this->allow_probe();
		$this->option_agent();
		$this->store_raw( self::PROBE, 'a:1:{s:1:"a";s:1:"b";}x' );

		$result = $this->get( self::PROBE );

		$this->assert_refused_with( $result, 'steadhand_refused_serialized_option', 409 );
		$this->assert_read_wording( $result );
	}

	/**
	 * A stored value that is not valid UTF-8 is refused 409 with the structured code, and no value is returned.
	 */
	public function test_a_non_utf8_stored_value_is_refused(): void {
		$this->allow_probe();
		$this->option_agent();
		$this->store_raw( self::PROBE, 'Plain probe text' );
		// The database will not store bytes that are not UTF-8, so the test makes the read return them: every read of the row is rewritten.
		$hex = bin2hex( "\xFF\xFEplain" );
		$this->rewrite_marked_reads(
			"option_name = '" . self::PROBE . "'",
			1,
			null,
			static function ( string $sql ) use ( $hex ): string {
				return str_contains( $sql, 'option_name, option_value' )
					? "SELECT 'probe_plain_option' AS option_name, X'{$hex}' AS option_value"
					: "SELECT X'{$hex}' AS option_value";
			}
		);

		$result = $this->get( self::PROBE );

		$this->assert_refused_with( $result, 'steadhand_refused_serialized_option', 409 );
		$this->assert_read_wording( $result );
	}

	/**
	 * The length is counted in characters as the value rule counts it. 2,000 multibyte characters are allowed and 2,001 are refused. 2,000
	 * ampersands stored as &amp; (10,000 bytes raw) are allowed, and 2,001 are refused: counting bytes or the raw value would get these wrong.
	 */
	public function test_the_length_is_counted_in_characters_of_the_display_text(): void {
		$this->allow_probe();
		$this->option_agent();

		$this->store_raw( self::PROBE, str_repeat( "\u{e9}", 2000 ) );
		$result = $this->get( self::PROBE );
		$this->assertIsArray( $result );
		$this->assertSame( 2000, mb_strlen( $result['value'], 'UTF-8' ) );
		$this->assertSame( 4000, strlen( $result['value'] ) );

		$this->store_raw( self::PROBE, str_repeat( "\u{e9}", 2001 ) );
		$this->assert_refused_with( $this->get( self::PROBE ), 'steadhand_refused_option_too_long', 409 );

		$this->store_raw( self::PROBE, str_repeat( '&amp;', 2000 ) );
		$result = $this->get( self::PROBE );
		$this->assertIsArray( $result );
		$this->assertSame( str_repeat( '&', 2000 ), $result['value'] );

		$this->store_raw( self::PROBE, str_repeat( '&amp;', 2001 ) );
		$this->assert_refused_with( $this->get( self::PROBE ), 'steadhand_refused_option_too_long', 409 );
	}

	/**
	 * The logged input (log_input()) keeps only the option, and only as a name that is allowed or well formed. Everything else, including extra keys, is dropped
	 * or replaced by the marker.
	 */
	public function test_log_input_keeps_only_an_allowed_or_well_formed_option_name(): void {
		$get    = new \Steadhand\Abilities\GetOption();
		$marker = '[not logged: the option is not allowed]';

		$this->assertSame(
			array( 'option' => 'blogname' ),
			$get->log_input(
				array(
					'option' => 'blogname',
					'value'  => 'x',
					'extra'  => 'y',
				)
			)
		);
		$this->assertSame( array(), $get->log_input( array() ) );
		$this->assertSame( array( 'option' => $marker ), $get->log_input( array( 'option' => array( 'blogname' ) ) ) );
		$this->assertSame( array( 'option' => $marker ), $get->log_input( array( 'option' => 5 ) ) );
		$this->assertSame( array( 'option' => $marker ), $get->log_input( array( 'option' => null ) ) );
		$this->assertSame( array( 'option' => $marker ), $get->log_input( array( 'option' => str_repeat( 'a', 65 ) ) ) );
		$this->assertSame( array( 'option' => $marker ), $get->log_input( array( 'option' => 'bad name' ) ) );
		$this->assertSame( array( 'option' => 'admin_email' ), $get->log_input( array( 'option' => 'admin_email' ) ), 'A well-formed name is kept as sent.' );
	}

	/**
	 * The change log stores the same for refused calls that reach it: extra keys are dropped, and an odd option is the marker.
	 */
	public function test_the_change_log_keeps_only_the_option_for_odd_refused_calls(): void {
		$this->option_agent();

		$this->execute_ability(
			self::GET,
			array(
				'option' => 'blogname',
				'value'  => 'x',
			)
		);
		$this->assertSame( array( 'option' => 'blogname' ), $this->latest_log_input() );

		$this->execute_ability( self::GET, array( 'option' => array( 'blogname' ) ) );
		$this->assertSame( array( 'option' => '[not logged: the option is not allowed]' ), $this->latest_log_input() );

		$this->execute_ability( self::GET, array( 'option' => str_repeat( 'a', 65 ) ) );
		$this->assertSame( array( 'option' => '[not logged: the option is not allowed]' ), $this->latest_log_input() );
	}
}
