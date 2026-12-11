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
	 * The value of an allowed name is returned unchanged by log_input(), whatever its type.
	 */
	public function test_log_input_keeps_the_input_of_an_allowed_name(): void {
		$ability = new UpdateOption();
		$input   = array(
			'option'   => 'blogname',
			'value'    => array( 'x' ),
			'expected' => 'Title',
		);

		$this->assertSame( $input, $ability->log_input( $input ) );
	}
}
