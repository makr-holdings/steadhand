<?php
/**
 * The change log of an update-option call made over MCP, end to end: a name that was allowed when the tool was registered and is not
 * allowed at the call, and a name that was never allowed. The first is the case where the sent value reaches the change log, so it
 * must hold the marker. The second is refused by core before Steadhand runs.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Log\Schema;

/**
 * Both tests go through the MCP endpoint (call_tool()), not the ability's callbacks, so they show what production sends.
 */
final class UpdateOptionMcpLogTest extends OptionTestCase {

	use LogRows;

	/** A value that must never be stored. */
	private const PLANTED = 'PLANTED-MCP-VALUE-4712';

	/** What the stored input holds in place of a sent value for a name that is not allowed. */
	private const MARKER = '[not logged: the option is not allowed]';

	/** The MCP tool name of steadhand/update-option. */
	private const MCP_TOOL = 'steadhand-update-option';

	/**
	 * Negative: blogdescription is in the input schema the tool was registered with, but a filter removes it from the allowlist before the
	 * call. Core accepts the call, Steadhand refuses it at prepare, and one row is written. The row holds the name and the marker for both
	 * keys. The planted value is nowhere: not in the row, the response or the snapshot table.
	 */
	public function test_a_name_removed_from_the_allowlist_after_registration_is_refused_and_logged_with_the_marker(): void {
		$agent = $this->option_agent();
		// The schema is built when the abilities are registered, on wp_abilities_api_init. The filter keeps blogdescription while that
		// action runs and removes it afterwards, so the call is checked against the allowlist as it is at the call.
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ): array {
				if ( ! doing_action( 'wp_abilities_api_init' ) ) {
					unset( $options['blogdescription'] );
				}

				return $options;
			}
		);
		$before = $this->count_rows( $agent );

		$response = $this->call_tool(
			self::MCP_TOOL,
			array(
				'option'   => 'blogdescription',
				'value'    => self::PLANTED,
				'expected' => self::PLANTED,
			)
		);

		$this->assertTrue( $response['result']['isError'], 'The call must be refused.' );
		$this->assertSame( $before + 1, $this->count_rows( $agent ), 'Exactly one row must be written.' );

		$row   = $this->latest_row( $agent );
		$input = json_decode( (string) $row['input'], true );
		$this->assertSame( 'blogdescription', $input['option'] ?? null, 'The name is kept as sent.' );
		$this->assertSame( self::MARKER, $input['value'] ?? null, 'The value is the marker.' );
		$this->assertSame( self::MARKER, $input['expected'] ?? null, 'The expected value is the marker.' );

		$this->assertStringNotContainsString( self::PLANTED, (string) wp_json_encode( $row ), 'The planted value must not be in the row.' );
		$this->assertStringNotContainsString( self::PLANTED, (string) wp_json_encode( $response ), 'The planted value must not be in the response.' );
		$this->assertStringNotContainsString( self::PLANTED, $this->table_dump( Schema::snapshots_table() ), 'No snapshot may hold the planted value.' );
	}

	/**
	 * Negative: smtp_password was never allowed. Core refuses the call against the input schema before Steadhand runs. Whether a row is
	 * written depends on the core version: a row, if there is one, must hold the marker and not the value. In no case may the planted value
	 * be stored, in the change log, the snapshot table or the options table.
	 */
	public function test_a_name_never_allowed_is_refused_and_the_planted_value_is_stored_nowhere(): void {
		$agent  = $this->option_agent();
		$before = $this->count_rows( $agent );

		$response = $this->call_tool(
			self::MCP_TOOL,
			array(
				'option'   => 'smtp_password',
				'value'    => self::PLANTED,
				'expected' => self::PLANTED,
			)
		);

		$this->assertTrue( $response['result']['isError'], 'The call must be refused.' );
		$this->assertStringNotContainsString( self::PLANTED, (string) wp_json_encode( $response ), 'The planted value must not be in the response.' );

		if ( $this->count_rows( $agent ) > $before ) {
			$row = $this->latest_row( $agent );
			$this->assertStringNotContainsString( self::PLANTED, (string) wp_json_encode( $row ), 'A row, if written, must not hold the value.' );
		}

		$this->assertStringNotContainsString( self::PLANTED, $this->table_dump( Schema::table() ), 'No change-log row may hold the planted value.' );
		$this->assertStringNotContainsString( self::PLANTED, $this->table_dump( Schema::snapshots_table() ), 'No snapshot may hold the planted value.' );
		$this->assertStringNotContainsString( self::PLANTED, $this->table_dump( $GLOBALS['wpdb']->options ), 'The options table must not hold the planted value.' );
	}

	/**
	 * The whole of a table as JSON, for a search for the planted value. The table names are fixed.
	 *
	 * @param string $table The table name.
	 */
	private function table_dump( string $table ): string {
		global $wpdb;

		$rows = $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads a whole table; the table name is fixed.

		return (string) wp_json_encode( $rows );
	}
}
