<?php
/**
 * What the change log keeps of an update-option call whose option name is not allowed: the sent value and expected are replaced by a
 * fixed marker in the stored input, so a planted value appears in no stored row, in the agent's change log or in a snapshot. The
 * values of allowed options are kept, as the spec says.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\UpdateOption;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\OptionRules;

/**
 * Most tests are negative. A planted value is unique, so a search for it finds nothing unless a stored row or output holds it.
 * The data-provider cases call the ability's callbacks directly (the harness in PostWriteTestCase), not over MCP; the MCP
 * end-to-end cases are in UpdateOptionMcpLogTest.
 */
final class UpdateOptionLogValueTest extends OptionTestCase {

	use LogRows;

	/** A value that must never be stored for a refused call that names an option the allowlist does not hold. */
	private const PLANTED = 'PLANTED-VALUE-4711';

	/** What the stored input holds in place of a value that was sent for a name that is not allowed. */
	private const MARKER = '[not logged: the option is not allowed]';

	/** What the stored input holds in place of a value or expected that is not a string, for a name that IS allowed. */
	private const NOT_A_STRING_MARKER = '[not logged: not a string]';

	/** The get-change-log ability, which the agent reads its own entries through. */
	private const GET_CHANGE_LOG = 'steadhand/get-change-log';

	/**
	 * Refused calls that name an option the allowlist does not hold. Each sends the planted value (and expected) under the keys shown.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function refused_calls_for_names_not_allowed(): array {
		$planted = self::PLANTED;

		return array(
			'hard-blocked core name' => array(
				array(
					'option'   => 'siteurl',
					'value'    => $planted,
					'expected' => $planted,
				),
			),
			'credential-like name'   => array(
				array(
					'option' => 'my_plugin_api_key',
					'value'  => $planted,
				),
			),
			'smtp password name'     => array(
				array(
					'option'   => 'smtp_password',
					'value'    => $planted,
					'expected' => $planted,
				),
			),
			'unknown plugin option'  => array(
				array(
					'option' => 'some_plugin_option',
					'value'  => $planted,
				),
			),
			'name with markup'       => array(
				array(
					'option' => '<b>blogname</b>',
					'value'  => $planted,
				),
			),
			'option missing'         => array( array( 'value' => $planted ) ),
			'option an array'        => array(
				array(
					'option' => array( 'blogname' ),
					'value'  => $planted,
				),
			),
			'value an array'         => array(
				array(
					'option' => 'some_plugin_option',
					'value'  => array( $planted ),
				),
			),
			'value nested'           => array(
				array(
					'option' => 'some_plugin_option',
					'value'  => array( 'a' => array( 'b' => array( $planted ) ) ),
				),
			),
			'expected an array'      => array(
				array(
					'option'   => 'smtp_password',
					'value'    => 'Other text',
					'expected' => array( $planted ),
				),
			),
		);
	}

	/**
	 * Negative: a refused call that names an option not on the allowlist is refused, an entry is written, the planted value is in no
	 * part of that row, the marker stands for each sent value, and no key that was not sent appears.
	 *
	 * @dataProvider refused_calls_for_names_not_allowed
	 *
	 * @param array<string, mixed> $args The call's arguments.
	 */
	public function test_a_refused_call_for_a_name_not_allowed_stores_no_sent_value( array $args ): void {
		$agent = $this->option_agent();

		$result = $this->execute_ability( self::ABILITY, $args );
		$this->assertWPError( $result, 'The call must be refused.' );

		$row = $this->latest_row( $agent );
		$this->assertStringNotContainsString( self::PLANTED, (string) wp_json_encode( $row ), 'No part of the stored row may hold the planted value.' );

		$input = json_decode( (string) $row['input'], true );
		$this->assertIsArray( $input, 'The stored input must decode to an object.' );

		foreach ( array( 'value', 'expected' ) as $key ) {
			if ( array_key_exists( $key, $args ) ) {
				$this->assertSame( self::MARKER, $input[ $key ] ?? null, "The stored $key must be the marker." );
			} else {
				$this->assertArrayNotHasKey( $key, $input, "The stored input must not add $key." );
			}
		}

		if ( array_key_exists( 'option', $args ) ) {
			$this->assertArrayHasKey( 'option', $input, 'The option name is kept as sent.' );
		} else {
			$this->assertArrayNotHasKey( 'option', $input, 'The stored input must not add option.' );
		}
	}

	/**
	 * Negative: the agent's get-change-log output does not contain the planted value after such refused calls.
	 */
	public function test_get_change_log_does_not_show_the_planted_value_of_a_refused_call(): void {
		$this->option_agent();

		$this->execute_ability(
			self::ABILITY,
			array(
				'option'   => 'smtp_password',
				'value'    => self::PLANTED,
				'expected' => self::PLANTED,
			)
		);
		$this->execute_ability(
			self::ABILITY,
			array(
				'option' => 'some_plugin_option',
				'value'  => array( self::PLANTED ),
			)
		);
		$this->execute_ability( self::ABILITY, array( 'value' => self::PLANTED ) );

		$output = $this->execute_ability( self::GET_CHANGE_LOG, array() );
		$this->assertIsArray( $output );
		$this->assertStringNotContainsString( self::PLANTED, (string) wp_json_encode( $output ) );
	}

	/**
	 * Negative: no snapshot row holds the planted value after such refused calls. A call refused by the name check is never snapshotted.
	 */
	public function test_no_snapshot_holds_the_planted_value_of_a_refused_call(): void {
		$this->option_agent();

		$this->execute_ability(
			self::ABILITY,
			array(
				'option'   => 'smtp_password',
				'value'    => self::PLANTED,
				'expected' => self::PLANTED,
			)
		);
		$this->execute_ability(
			self::ABILITY,
			array(
				'option' => 'siteurl',
				'value'  => self::PLANTED,
			)
		);

		global $wpdb;
		$table = Schema::snapshots_table();
		$rows  = $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads the snapshots table directly; the table name is fixed.

		$this->assertStringNotContainsString( self::PLANTED, (string) wp_json_encode( $rows ) );
	}

	/**
	 * Positive: a call for blogname that is refused by the value rule (markup) keeps the sent value in the stored input, as the spec says
	 * for an allowed name.
	 */
	public function test_a_refused_value_for_an_allowed_name_keeps_the_sent_value(): void {
		$agent = $this->option_agent();

		$result = $this->execute_ability( self::ABILITY, $this->args( 'blogname', '<b>' . self::PLANTED . '</b>' ) );
		$this->assertWPError( $result );

		$input = json_decode( (string) $this->latest_row( $agent )['input'], true );
		$this->assertSame( '<b>' . self::PLANTED . '</b>', $input['value'] ?? null );
	}

	/**
	 * Positive: a call for blogname refused for a wrong expected value keeps both the sent value and expected.
	 */
	public function test_a_wrong_expected_for_an_allowed_name_keeps_value_and_expected(): void {
		$agent = $this->option_agent();

		$result = $this->execute_ability( self::ABILITY, $this->args( 'blogname', 'New ' . self::PLANTED, 'Not the stored title' ) );
		$this->assertWPError( $result );

		$input = json_decode( (string) $this->latest_row( $agent )['input'], true );
		$this->assertSame( 'New ' . self::PLANTED, $input['value'] ?? null );
		$this->assertSame( 'Not the stored title', $input['expected'] ?? null );
	}

	/**
	 * Positive: a successful blogname update stores the sent value in the input.
	 */
	public function test_a_successful_blogname_update_keeps_the_sent_value(): void {
		$agent = $this->option_agent();

		$result = $this->execute_ability( self::ABILITY, $this->args( 'blogname', 'Title ' . self::PLANTED ) );
		$this->assertIsArray( $result );

		$input = json_decode( (string) $this->latest_row( $agent )['input'], true );
		$this->assertSame( 'Title ' . self::PLANTED, $input['value'] ?? null );
	}

	/**
	 * Positive and negative: while the steadhand_allowed_options filter allows an option, log_input() keeps its value. After the filter
	 * is removed, the same input stores the marker. Core checks a call against the input schema built at registration, so a name a
	 * filter adds after registration is refused by core before Steadhand runs. Steadhand's own prepare_input() checks the schema as it is
	 * now, and log_input() reads the allowlist as it is now. This test calls log_input() directly, so it does not depend on core.
	 */
	public function test_a_filter_allowed_option_keeps_its_value_until_the_filter_is_removed(): void {
		$name    = 'fixture_site_motto';
		$allow   = static function ( array $options ) use ( $name ): array {
			$options[ $name ] = array( 'max_length' => 100 );

			return $options;
		};
		$ability = new UpdateOption();
		$input   = array(
			'option' => $name,
			'value'  => 'Allowed ' . self::PLANTED,
		);

		add_filter( 'steadhand_allowed_options', $allow );
		$this->assertSame( $input, $ability->log_input( $input ), 'An option allowed by the filter keeps its value.' );

		remove_filter( 'steadhand_allowed_options', $allow );
		$logged = $ability->log_input( $input );
		$this->assertSame( self::MARKER, $logged['value'] ?? null, 'A name no longer allowed stores the marker.' );
		$this->assertSame( $name, $logged['option'] ?? null, 'The name is kept as sent.' );
	}

	/**
	 * The log_input() override takes raw input that a refused call sends: any key may be missing, and any value may be of any type. It
	 * must not throw and must not emit a notice, and it replaces value and expected whatever their type. No handler catches a notice here:
	 * phpunit.xml converts notices and warnings into test errors, so a notice fails this test.
	 */
	public function test_log_input_accepts_odd_raw_input_without_a_notice(): void {
		$ability = new UpdateOption();
		$odd     = array(
			array(
				'option'   => new \stdClass(),
				'value'    => 1.5,
				'expected' => null,
			),
			array(
				'option' => 7,
				'value'  => array( 'a' => array( 'b' => array( 'c' => null ) ) ),
			),
			array( 'value' => array_fill( 0, 50, array( 'x' => true ) ) ),
			array( 'expected' => 3 ),
			array(),
		);

		foreach ( $odd as $input ) {
			$logged = $ability->log_input( $input );
			$this->assertIsArray( $logged );
			if ( array_key_exists( 'value', $input ) ) {
				$this->assertSame( self::MARKER, $logged['value'] );
			}
			if ( array_key_exists( 'expected', $input ) ) {
				$this->assertSame( self::MARKER, $logged['expected'] );
			}
		}
	}

	/**
	 * For an allowed name, log_input() keeps option, and value and expected when they are strings. A value that is not a string becomes the
	 * marker, so the stored input holds no content the tool's schema would refuse.
	 */
	public function test_log_input_keeps_the_input_of_an_allowed_name(): void {
		$ability = new UpdateOption();
		$input   = array(
			'option'   => 'blogname',
			'value'    => 'Title',
			'expected' => 'Title',
		);

		$this->assertSame( $input, $ability->log_input( $input ) );
		$this->assertSame(
			array(
				'option'   => 'blogname',
				'value'    => self::NOT_A_STRING_MARKER,
				'expected' => 'Title',
			),
			$ability->log_input(
				array(
					'option'   => 'blogname',
					'value'    => array( 'x' ),
					'expected' => 'Title',
				)
			),
			'A value that is not a string is the not-a-string marker, not the not-allowed marker.'
		);
	}

	/** Planted text in a key the tool does not have, in a nested value or as a whole key name. */
	private const EXTRA_PLANTED = 'EXTRA-PLANTED-8128';

	/** Planted text inside an option value that is not a valid option name. */
	private const OPTION_PLANTED = 'OPTION-PLANTED-3315';

	/**
	 * Refused calls with keys the tool does not have. Each has a name not on the allowlist, or none.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function refused_calls_with_extra_keys(): array {
		$planted = self::EXTRA_PLANTED;

		return array(
			'extra string key'        => array(
				array(
					'option' => 'siteurl',
					'value'  => 'Other text',
					'extra'  => $planted,
				),
			),
			'extra array key'         => array(
				array(
					'option' => 'some_plugin_option',
					'value'  => 'Other text',
					'extra'  => array( $planted ),
				),
			),
			'extra nested key'        => array(
				array(
					'option' => 'smtp_password',
					'value'  => 'Other text',
					'extra'  => array( 'a' => array( 'b' => array( $planted ) ) ),
				),
			),
			'extra key with expected' => array(
				array(
					'option'   => 'my_plugin_api_key',
					'expected' => 'Other text',
					'note'     => $planted,
				),
			),
			'extra key only'          => array( array( 'extra' => $planted ) ),
		);
	}

	/**
	 * Negative: a refused call with keys the tool does not have. The stored input holds exactly the keys sent among option, value and
	 * expected, and the planted text appears nowhere in the stored input column.
	 *
	 * @dataProvider refused_calls_with_extra_keys
	 *
	 * @param array<string, mixed> $args The call's arguments.
	 */
	public function test_a_refused_call_with_extra_keys_stores_only_the_tools_own_keys( array $args ): void {
		$agent = $this->option_agent();

		$this->assertWPError( $this->execute_ability( self::ABILITY, $args ), 'The call must be refused.' );

		$row = $this->latest_row( $agent );
		$this->assertStringNotContainsString( self::EXTRA_PLANTED, (string) $row['input'], 'The planted text must not be in the stored input.' );

		$input = json_decode( (string) $row['input'], true );
		$this->assertIsArray( $input );
		$this->assertEqualsCanonicalizing(
			array_values( array_intersect( array_keys( $args ), array( 'option', 'value', 'expected' ) ) ),
			array_keys( $input ),
			'The stored input holds exactly the tool keys that were sent.'
		);
	}

	/**
	 * Option values that are not valid option names: an array, an integer, null, an over-long string, a name with spaces and one with
	 * control characters. Each holds the planted text, except the integer and null.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function option_values_that_are_not_names(): array {
		$planted = self::OPTION_PLANTED;

		return array(
			'option an array'           => array( array( $planted ) ),
			'option an integer'         => array( 3315 ),
			'option null'               => array( null ),
			'option a 5000-char string' => array( str_repeat( 'a', 4990 ) . $planted ),
			'option with spaces'        => array( 'blog name ' . $planted ),
			'option with control chars' => array( "blogname\x07\x1b" . $planted ),
		);
	}

	/**
	 * Negative: an option that is not a valid name is stored as the marker, and the planted text appears nowhere in the stored row.
	 *
	 * @dataProvider option_values_that_are_not_names
	 *
	 * @param mixed $option The option as sent.
	 */
	public function test_an_option_that_is_not_a_valid_name_is_stored_as_the_marker( mixed $option ): void {
		$agent = $this->option_agent();

		$this->execute_ability(
			self::ABILITY,
			array(
				'option' => $option,
				'value'  => 'Other text',
			)
		);

		$row = $this->latest_row( $agent );
		$this->assertStringNotContainsString( self::OPTION_PLANTED, (string) wp_json_encode( $row ), 'No part of the stored row may hold the planted text.' );

		$input = json_decode( (string) $row['input'], true );
		$this->assertIsArray( $input );
		$this->assertSame( self::MARKER, $input['option'] ?? null, 'A name that is not a valid name is stored as the marker.' );
		$this->assertSame( self::MARKER, $input['value'] ?? null, 'The value of a name not allowed is the marker.' );
	}

	/**
	 * Positive: a valid name that is not on the allowlist is kept as sent, and its value is the marker.
	 */
	public function test_a_valid_name_that_is_not_allowed_is_kept_as_sent(): void {
		$agent = $this->option_agent();

		$this->execute_ability(
			self::ABILITY,
			array(
				'option' => 'siteurl',
				'value'  => self::PLANTED,
			)
		);

		$input = json_decode( (string) $this->latest_row( $agent )['input'], true );
		$this->assertSame( 'siteurl', $input['option'] ?? null, 'A valid name not allowed is kept as sent.' );
		$this->assertSame( self::MARKER, $input['value'] ?? null, 'The value of a name not allowed is the marker.' );
	}

	/**
	 * Positive: an allowed name with a key the tool does not have is refused by the schema. The stored input keeps option and value as
	 * sent, and the extra key is absent.
	 */
	public function test_an_allowed_name_with_an_extra_key_keeps_option_and_value_and_drops_the_extra_key(): void {
		$agent = $this->option_agent();

		$result = $this->execute_ability( self::ABILITY, $this->args( 'blogname', 'Plain Title' ) + array( 'extra' => self::EXTRA_PLANTED ) );
		$this->assertWPError( $result, 'The call with an extra key must be refused.' );

		$row = $this->latest_row( $agent );
		$this->assertStringNotContainsString( self::EXTRA_PLANTED, (string) $row['input'] );

		$input = json_decode( (string) $row['input'], true );
		$this->assertSame(
			array(
				'option' => 'blogname',
				'value'  => 'Plain Title',
			),
			$input
		);
	}

	/**
	 * Positive: a successful call for an allowed name stores the same input as before this change: option and value as sent.
	 */
	public function test_a_successful_allowed_call_stores_the_same_input(): void {
		$agent = $this->option_agent();
		$args  = $this->args( 'blogname', 'Plain Title' );

		$this->assertIsArray( $this->execute_ability( self::ABILITY, $args ) );

		$input = json_decode( (string) $this->latest_row( $agent )['input'], true );
		$this->assertSame( $args, $input );
	}

	/**
	 * Negative: a key that was not sent is not added to the stored input, and a call with no keys stores an empty input.
	 */
	public function test_keys_that_were_not_sent_are_not_added(): void {
		$agent = $this->option_agent();

		$this->execute_ability( self::ABILITY, array( 'option' => 'siteurl' ) );
		$input = json_decode( (string) $this->latest_row( $agent )['input'], true );
		$this->assertSame( array( 'option' => 'siteurl' ), $input, 'Only option was sent, so only option is stored.' );

		$this->execute_ability( self::ABILITY, array() );
		$input = json_decode( (string) $this->latest_row( $agent )['input'], true );
		$this->assertSame( array(), $input, 'Nothing was sent, so nothing is stored.' );
	}

	/**
	 * Negative: the name helper names no option for an entry whose stored option is the marker.
	 */
	public function test_logged_name_names_no_option_for_a_marker_entry(): void {
		$agent = $this->option_agent();

		$this->execute_ability(
			self::ABILITY,
			array(
				'option' => array( 'blogname' ),
				'value'  => 'Other text',
			)
		);
		$row = $this->latest_row( $agent );

		$this->assertSame( self::MARKER, json_decode( (string) $row['input'], true )['option'] ?? null );
		$this->assertSame( '', OptionRules::logged_name( self::ABILITY, 'option', (string) $row['input'] ), 'The marker names no option.' );
		$this->assertSame( '', OptionRules::logged_name( self::ABILITY, 'option', (string) wp_json_encode( array( 'option' => self::MARKER ) ) ) );
	}

	/** Planted text in a value or expected of an allowed name that is not a string. */
	private const ALLOWED_PLANTED = 'ALLOWED-PLANTED-5512';

	/**
	 * Calls for an allowed name whose value or expected is not a string. Each entry is the key that holds the odd value and the value.
	 *
	 * @return array<string, array{0: string, 1: mixed}>
	 */
	public static function non_string_values_of_an_allowed_name(): array {
		$planted = self::ALLOWED_PLANTED;

		return array(
			'value an array'        => array( 'value', array( $planted ) ),
			'value nested array'    => array( 'value', array( 'a' => array( 'b' => $planted ) ) ),
			'value an integer'      => array( 'value', 3315 ),
			'expected an array'     => array( 'expected', array( $planted ) ),
			'expected nested array' => array( 'expected', array( 'a' => array( 'b' => $planted ) ) ),
			'expected an integer'   => array( 'expected', 3315 ),
		);
	}

	/**
	 * Negative: for an allowed name, a value or expected that is not a string is stored as the marker, and the planted text appears nowhere
	 * in the row read from the database. A string value is kept, as the other tests show.
	 *
	 * @dataProvider non_string_values_of_an_allowed_name
	 *
	 * @param string $key   The key that holds the odd value.
	 * @param mixed  $odd   The odd value.
	 */
	public function test_a_non_string_value_or_expected_of_an_allowed_name_is_stored_as_the_marker( string $key, mixed $odd ): void {
		$agent = $this->option_agent();

		$args = $this->args( 'blogname', 'Plain Title' );
		if ( 'expected' === $key ) {
			$args['expected'] = $odd;
		} else {
			$args['value'] = $odd;
		}

		$this->assertWPError( $this->execute_ability( self::ABILITY, $args ), 'The call must be refused.' );

		$row = $this->latest_row( $agent );
		$this->assertStringNotContainsString( self::ALLOWED_PLANTED, (string) wp_json_encode( $row ), 'No part of the stored row may hold the planted text.' );

		$input = json_decode( (string) $row['input'], true );
		$this->assertIsArray( $input );
		$this->assertSame( 'blogname', $input['option'] ?? null, 'The name of an allowed option is kept.' );
		$this->assertSame( self::NOT_A_STRING_MARKER, $input[ $key ] ?? null, "A non-string $key of an allowed name is the not-a-string marker." );
	}

	/**
	 * Negative: a value that is not a string under a name NOT allowed still gets the not-allowed marker, not the not-a-string one.
	 */
	public function test_a_non_string_value_under_a_name_not_allowed_is_the_not_allowed_marker(): void {
		$agent = $this->option_agent();

		$this->execute_ability(
			self::ABILITY,
			array(
				'option' => 'siteurl',
				'value'  => array( self::PLANTED ),
			)
		);

		$input = json_decode( (string) $this->latest_row( $agent )['input'], true );
		$this->assertSame( self::MARKER, $input['value'] ?? null, 'A non-string value under a name not allowed is the not-allowed marker.' );
	}
}
