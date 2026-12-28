<?php
/**
 * The option name of an update-option change-log entry: named when the log is read, from the stored input, for the agent's
 * get-change-log and for the admin screen, and never for an entry whose name is blocked, no longer allowed or not readable.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\LogScreen;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Entry;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\OptionRules;
use Steadhand\Plugin;
use Steadhand\Guardrails\Presets;
use Steadhand\Redactor;

/**
 * Most tests are negative: an entry whose stored input names a blocked, unknown or unreadable option shows no name, in the agent's
 * view and in the admin object cell. The rows for those entries are inserted straight into the table, because a refused call is
 * only sometimes stored with its name (see test_a_refused_call_naming_a_blocked_option_stores_the_name_and_marker_and_shows_no_name()).
 */
final class LogOptionNameTest extends OptionTestCase {

	use LogRows;

	/** The ability whose entries name an option. */
	private const UPDATE_OPTION = 'steadhand/update-option';

	/** The get-change-log ability, which the agent reads its own entries through. */
	private const GET_CHANGE_LOG = 'steadhand/get-change-log';

	/** The admin screen's object cell for an entry that names no option. */
	private const BARE_OBJECT_CELL = '<td>option #0</td>';

	/**
	 * Renders the change-log list or one entry as the given viewer.
	 *
	 * @param int                  $user_id The viewer.
	 * @param array<string,string> $query   The request values.
	 */
	private function render_as( int $user_id, array $query = array() ): string {
		wp_set_current_user( $user_id );
		$_GET = $query;

		$screen = new LogScreen( new DbLogger(), ( new Plugin() )->registry() );
		ob_start();
		try {
			$screen->render();
		} finally {
			$html = (string) ob_get_clean();
		}
		$_GET = array();

		return $html;
	}

	/**
	 * The stored input of the newest change-log row for an ability, as the log holds it.
	 *
	 * @param string $ability The ability name.
	 */
	private function newest_input( string $ability ): string {
		global $wpdb;

		$table = Schema::table();
		$input = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the change-log table directly.
			$wpdb->prepare( "SELECT input FROM {$table} WHERE ability = %s ORDER BY id DESC LIMIT 1", $ability ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed.
		);

		$this->assertIsString( $input, "A $ability row must exist." );

		return $input;
	}

	/**
	 * The get-change-log output for the current agent, after checking it against the ability's own output schema.
	 *
	 * @return array<string, mixed>
	 */
	private function agent_log(): array {
		$output = $this->execute_ability( self::GET_CHANGE_LOG, array() );
		$this->assertIsArray( $output );

		$valid = rest_validate_value_from_schema( $output, $this->ability_output_schema( self::GET_CHANGE_LOG ), 'output' );
		$this->assertTrue( true === $valid, 'The output must match the output schema.' );

		return $output;
	}

	/**
	 * The output schema of an ability, as registered.
	 *
	 * @param string $name The ability name.
	 * @return array<string, mixed>
	 */
	private function ability_output_schema( string $name ): array {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability );

		return $ability->get_output_schema();
	}

	/**
	 * The object_name of each agent entry for update-option, newest first.
	 *
	 * @return string[]
	 */
	private function option_names_in_agent_log(): array {
		$names = array();
		foreach ( $this->agent_log()['items'] as $item ) {
			if ( self::UPDATE_OPTION === $item['ability'] ) {
				$names[] = $item['object_name'];
			}
		}

		return $names;
	}

	/**
	 * Inserts an update-option entry for the given agent, with the given stored input.
	 *
	 * @param int    $agent The agent (the entry's user).
	 * @param string $input The stored input, as the log holds it.
	 */
	private function option_row( int $agent, string $input ): int {
		return $this->insert_row(
			array(
				'user_id'     => $agent,
				'agent_label' => 'Option bot',
				'ability'     => self::UPDATE_OPTION,
				'object_type' => 'option',
				'object_id'   => 0,
				'result'      => Entry::RESULT_OK,
				'message'     => '',
				'input'       => $input,
			)
		);
	}

	/**
	 * Positive: after two successful update-option calls, get-change-log names each option, newest first, so the two entries can be
	 * told apart. The output matches the output schema, and the field comes last.
	 */
	public function test_get_change_log_names_the_option_of_each_update_option_entry(): void {
		$this->option_agent();

		$this->assertIsArray( $this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogname', 'Renamed title' ) ) );
		$this->assertIsArray( $this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogdescription', 'Renamed tagline' ) ) );

		$this->assertSame( array( 'blogdescription', 'blogname' ), $this->option_names_in_agent_log() );

		$items = $this->agent_log()['items'];
		$this->assertSame( 'object_name', array_key_last( $items[0] ) );
	}

	/**
	 * Positive: the admin list and the single view of an update-option entry show the name in brackets, and the two entries differ.
	 */
	public function test_the_admin_list_and_entry_view_show_the_option_name(): void {
		$agent = $this->option_agent();
		$this->assertIsArray( $this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogname', 'Renamed title' ) ) );
		$this->assertIsArray( $this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogdescription', 'Renamed tagline' ) ) );

		$list = $this->render_as( $this->admin_id() );
		$this->assertStringContainsString( 'option #0 (blogname)', $list );
		$this->assertStringContainsString( 'option #0 (blogdescription)', $list );

		$id    = (int) $this->insert_row(
			array(
				'user_id'     => $agent,
				'ability'     => self::UPDATE_OPTION,
				'object_type' => 'option',
				'object_id'   => 0,
				'input'       => (string) wp_json_encode( $this->args( 'blogdescription', 'Renamed tagline' ) ),
			)
		);
		$entry = $this->render_as( $this->admin_id(), array( 'entry' => (string) $id ) );
		$this->assertStringContainsString( 'option #0 (blogdescription)', $entry );
		$this->assertStringNotContainsString( 'option #0 (blogname)', $entry );
	}

	/**
	 * Positive: a refused update-option call with a 1,500-character value and a 1,500-character expected value is stored as a summary
	 * within the 2 KB cap, and the change log still names the option, in the agent's view and the admin list.
	 */
	public function test_a_refused_update_option_with_long_values_still_names_the_option(): void {
		$this->option_agent();

		$result = $this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogname', str_repeat( 'a', 1500 ), str_repeat( 'b', 1500 ) ) );
		$this->assertWPError( $result, 'The long value is refused.' );

		$input = $this->newest_input( self::UPDATE_OPTION );
		$this->assertLessThanOrEqual( 2048, strlen( $input ), 'A refused call stores at most 2 KB of input.' );
		$this->assertSame( array( 'blogname' ), $this->option_names_in_agent_log(), 'The agent\'s change log names the option.' );
		$this->assertStringContainsString( 'option #0 (blogname)', $this->render_as( $this->admin_id() ) );
	}

	/**
	 * Positive: a refused update-option call over 16 KB of input (17,000 characters in each of two fields) stores a summary that keeps
	 * the option name. The value is over the schema's maximum, so the refusal is schema-invalid, its object type is empty, and the log
	 * names no option for it, as before this change; what is kept is the option in the stored input.
	 */
	public function test_a_refused_update_option_over_16_kilobytes_keeps_the_option_in_its_summary(): void {
		$this->option_agent();

		$this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogname', str_repeat( 'a', 17000 ), str_repeat( 'b', 17000 ) ) );

		$input = $this->newest_input( self::UPDATE_OPTION );
		$this->assertLessThanOrEqual( 2048, strlen( $input ), 'A refused call stores at most 2 KB of input.' );
		$this->assertSame( 'blogname', json_decode( $input, true )['option'] ?? null, 'The stored input keeps the option name.' );
	}

	/**
	 * Positive: the same for a refused call over the redaction scan limit (300,000 characters, past MAX_RAW_INPUT_BYTES). That input is
	 * not scanned at all, the stored input stays within 2 KB, and it keeps the option name and the summary's size. As in the test above,
	 * the refusal is schema-invalid, so the log names no option for it.
	 */
	public function test_a_refused_update_option_over_the_scan_limit_keeps_the_option_in_a_summary(): void {
		$this->option_agent();

		$this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogname', str_repeat( 'a', 300000 ) ) );

		$input   = $this->newest_input( self::UPDATE_OPTION );
		$decoded = json_decode( $input, true );
		$this->assertLessThanOrEqual( 2048, strlen( $input ), 'A refused call stores at most 2 KB of input.' );
		$this->assertIsArray( $decoded, 'The stored input is valid JSON.' );
		$this->assertTrue( $decoded['truncated'] ?? false, 'An input over the scan limit is stored as its summary.' );
		$this->assertSame( 'blogname', $decoded['option'] ?? null, 'The stored summary keeps the option name.' );
	}

	/**
	 * Negative: the same long refusal for an option that is not on the allowlist stores no name, so the log names nothing.
	 */
	public function test_a_refused_update_option_with_long_values_names_no_option_that_is_not_allowed(): void {
		$this->option_agent();

		$this->execute_ability( self::UPDATE_OPTION, $this->args( 'myplugin_tagline', str_repeat( 'a', 1500 ), str_repeat( 'b', 1500 ) ) );

		$this->assertSame( array( '' ), $this->option_names_in_agent_log() );
	}

	/**
	 * Positive: an entry of another ability names no option, even when its input has the key, and it still matches the output schema.
	 */
	public function test_other_abilities_have_an_empty_object_name(): void {
		$agent = $this->option_agent();
		$this->insert_row(
			array(
				'user_id'     => $agent,
				'ability'     => 'steadhand/update-post',
				'object_type' => 'post',
				'object_id'   => 7,
				'result'      => Entry::RESULT_OK,
				'input'       => '{"id":7,"title":"A title"}',
			)
		);
		$this->insert_row(
			array(
				'user_id'     => $agent,
				'ability'     => 'steadhand/get-post',
				'object_type' => 'post',
				'object_id'   => 7,
				'input'       => '{"option":"blogname"}',
			)
		);

		$items = $this->agent_log()['items'];
		$this->assertCount( 2, $items );
		foreach ( $items as $item ) {
			$this->assertSame( '', $item['object_name'] );
		}
	}

	/**
	 * Negative: each of these stored inputs names no option in the agent's view and in the admin object cell. The name is blocked
	 * (hard-coded or by a pattern), refused by the Rank Math preset, not on the allowlist, malformed, missing, not a string, or cut.
	 */
	public function test_an_entry_whose_input_names_no_readable_option_shows_no_name(): void {
		$agent = $this->option_agent();

		$inputs = array(
			'hard-blocked core option'      => '{"option":"siteurl","value":"https://example.test"}',
			'active_plugins'                => '{"option":"active_plugins","value":"x"}',
			'credential-like name'          => '{"option":"my_api_key","value":"x"}',
			'Rank Math preset name'         => '{"option":"rank_math_title","value":"x"}',
			'not on the allowlist'          => '{"option":"myplugin_tagline","value":"x"}',
			'markup in the name'            => '{"option":"blog<b>name","value":"x"}',
			'control character in the name' => "{\"option\":\"blogname\\u0007\",\"value\":\"x\"}",
			'non-string option (integer)'   => '{"option":5,"value":"x"}',
			'non-string option (array)'     => '{"option":["blogname"],"value":"x"}',
			'missing option'                => '{"value":"x"}',
			'cut JSON'                      => '{"option":"blogname","value":"abc',
			'summary of a truncated input'  => '{"truncated":true,"bytes":99999,"keys":["option"]}',
			'not JSON'                      => 'blogname',
			'empty input'                   => '{}',
		);

		$ids = array();
		foreach ( $inputs as $label => $input ) {
			$ids[ $label ] = $this->option_row( $agent, $input );
		}

		$names = $this->option_names_in_agent_log();
		$this->assertCount( count( $inputs ), $names );
		foreach ( $names as $name ) {
			$this->assertSame( '', $name, 'No unreadable or blocked option may be named.' );
		}

		$list = $this->render_as( $this->admin_id() );
		$this->assertStringNotContainsString( 'option #0 (', $list );
		$this->assertSame( count( $inputs ), substr_count( $list, self::BARE_OBJECT_CELL ) );
	}

	/**
	 * Negative: an update-option entry whose object type is not option names nothing, and another ability's entry names nothing even with
	 * a valid option key in its input.
	 */
	public function test_an_entry_of_another_type_or_ability_names_no_option(): void {
		$agent = $this->option_agent();
		$this->insert_row(
			array(
				'user_id'     => $agent,
				'ability'     => self::UPDATE_OPTION,
				'object_type' => 'post',
				'object_id'   => 0,
				'input'       => '{"option":"blogname","value":"x"}',
			)
		);
		$this->insert_row(
			array(
				'user_id'     => $agent,
				'ability'     => 'steadhand/update-post',
				'object_type' => 'option',
				'object_id'   => 0,
				'input'       => '{"option":"blogname","value":"x"}',
			)
		);

		// The update-option row has object type post, so it is not an option entry and names nothing. The update-post row is not one either.
		$this->assertSame( array( '' ), $this->option_names_in_agent_log() );
		foreach ( $this->agent_log()['items'] as $item ) {
			$this->assertSame( '', $item['object_name'] );
		}

		$list = $this->render_as( $this->admin_id() );
		$this->assertStringNotContainsString( 'option #0 (blogname)', $list );
	}

	/**
	 * Negative: a refused call that names an option the allowlist does not hold. The stored input keeps the name and holds the marker in
	 * place of the sent value, so the value is not stored, and the entry names no option in the agent's view and in the admin cell.
	 */
	public function test_a_refused_call_naming_a_blocked_option_stores_the_name_and_marker_and_shows_no_name(): void {
		$this->option_agent();

		$result = $this->execute_ability( self::UPDATE_OPTION, $this->args( 'siteurl', 'Planted refused value' ) );
		$this->assertWPError( $result );

		$input = $this->newest_input( self::UPDATE_OPTION );
		$this->assertStringContainsString( 'siteurl', $input, 'A refused call keeps the name it was sent with.' );
		$this->assertStringContainsString( '[not logged: the option is not allowed]', $input, 'The value of a name not allowed is the marker.' );
		$this->assertStringNotContainsString( 'Planted refused value', $input, 'The sent value of a name not allowed is not stored.' );

		$this->assertSame( array( '' ), $this->option_names_in_agent_log() );

		$list = $this->render_as( $this->admin_id() );
		$this->assertStringNotContainsString( 'option #0 (siteurl)', $list );
		// A refusal at the input check is stored with no object type, so its object cell reads #0 and names nothing.
		$this->assertStringContainsString( '<td>#0</td>', $list );
	}

	/**
	 * Negative: an option that was allowed when it was written and is no longer on the allowlist when the log is read names nothing.
	 */
	public function test_an_option_no_longer_allowed_when_read_names_nothing(): void {
		$this->option_agent();
		$this->assertIsArray( $this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogname', 'Renamed title' ) ) );
		$this->assertIsArray( $this->execute_ability( self::UPDATE_OPTION, $this->args( 'blogdescription', 'Renamed tagline' ) ) );

		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ): array {
				unset( $options['blogname'] );
				return $options;
			}
		);

		$this->assertSame( array( 'blogdescription', '' ), $this->option_names_in_agent_log() );
	}

	/**
	 * The helper on its own: it names an allowed option, names nothing for a bad input, and changes nothing it reads.
	 */
	public function test_the_helper_names_only_an_allowed_option_and_writes_nothing(): void {
		$before = $this->stored_value( 'blogname' );

		$this->assertSame( 'blogname', OptionRules::logged_name( self::UPDATE_OPTION, 'option', '{"option":"blogname","value":"x"}' ) );
		$this->assertSame( '', OptionRules::logged_name( 'steadhand/get-post', 'option', '{"option":"blogname","value":"x"}' ) );
		$this->assertSame( '', OptionRules::logged_name( self::UPDATE_OPTION, 'post', '{"option":"blogname","value":"x"}' ) );
		$this->assertSame( '', OptionRules::logged_name( self::UPDATE_OPTION, 'option', '{"option":"siteurl","value":"x"}' ) );

		$this->assertSame( $before, $this->stored_value( 'blogname' ) );
	}

	/**
	 * Counts how many times the steadhand_allowed_options filter runs while the callback works, and returns the count.
	 *
	 * @param callable $work The work to measure.
	 */
	private function filter_calls_during( callable $work ): int {
		$calls = 0;
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ) use ( &$calls ): array {
				++$calls;
				return $options;
			}
		);

		$work();

		return $calls;
	}

	/**
	 * A page of several update-option rows runs the allowlist filter once for the whole page, measured around query_all().
	 */
	public function test_a_listed_page_runs_the_allowlist_once_for_all_its_update_option_rows(): void {
		$agent = $this->option_agent();
		foreach ( array( 'blogname', 'blogdescription', 'blogname' ) as $option ) {
			$this->option_row( $agent, (string) wp_json_encode( $this->args( $option, 'Value' ) ) );
		}

		$page  = null;
		$calls = $this->filter_calls_during(
			static function () use ( &$page ): void {
				$page = ( new DbLogger() )->query_all( array(), 1, 50 );
			}
		);

		$this->assertSame( 1, $calls );
		$this->assertIsArray( $page );
		// Newest first: the rows were written blogname, blogdescription, blogname.
		$this->assertSame( array( 'blogname', 'blogdescription', 'blogname' ), array_column( $page['items'], 'object_name' ) );
	}

	/**
	 * A page with no update-option row runs the allowlist filter not at all.
	 */
	public function test_a_listed_page_with_no_update_option_row_runs_the_allowlist_filter_never(): void {
		$agent = $this->option_agent();
		$this->insert_row(
			array(
				'user_id'     => $agent,
				'ability'     => 'steadhand/get-post',
				'object_type' => 'post',
				'object_id'   => 7,
				'input'       => '{"id":7}',
			)
		);

		$calls = $this->filter_calls_during(
			static function (): void {
				( new DbLogger() )->query_all( array(), 1, 50 );
			}
		);

		$this->assertSame( 0, $calls );
	}

	/**
	 * Opening one update-option entry runs the allowlist filter once: the entry view reads one row and names its option once.
	 */
	public function test_an_entry_view_runs_the_allowlist_filter_once(): void {
		$agent = $this->option_agent();
		$id    = $this->option_row( $agent, (string) wp_json_encode( $this->args( 'blogname', 'Value' ) ) );

		$calls = $this->filter_calls_during(
			function () use ( $id ): void {
				$this->render_as( $this->admin_id(), array( 'entry' => (string) $id ) );
			}
		);

		$this->assertSame( 1, $calls );
	}

	/**
	 * A name the filter allows that Redactor::text() changes is not named, even though it is on the allowlist.
	 */
	public function test_a_name_that_redaction_changes_is_not_named(): void {
		$name = 'mysitetaglineforhomepage';
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ) use ( $name ): array {
				$options[ $name ] = array(
					'max_length' => 200,
					'min_length' => 0,
				);
				return $options;
			}
		);

		$this->assertNotSame( $name, Redactor::text( $name ), 'Redaction must change this name for the test to mean anything.' );
		$this->assertArrayHasKey( $name, OptionRules::allowed() );

		$agent = $this->option_agent();
		$this->option_row( $agent, (string) wp_json_encode( $this->args( $name, 'Value' ) ) );

		$this->assertSame( array( '' ), $this->option_names_in_agent_log() );
	}

	/**
	 * With the Rank Math options preset on, a name it blocks is not named, even when a filter adds it to the allowlist. The preset is
	 * applied by allowed(), which drops the name, so the helper's own preset check is never the one that decides it.
	 */
	public function test_a_name_the_rank_math_preset_blocks_is_not_named(): void {
		Presets::save( array( Presets::RANK_MATH => true ) );
		$name = 'rank_math_title';
		$this->on(
			'steadhand_allowed_options',
			static function ( array $options ) use ( $name ): array {
				$options[ $name ] = array(
					'max_length' => 200,
					'min_length' => 0,
				);
				return $options;
			}
		);

		$this->assertArrayNotHasKey( $name, OptionRules::allowed(), 'The preset must keep the name off the allowlist.' );

		$agent = $this->option_agent();
		$this->option_row( $agent, (string) wp_json_encode( $this->args( $name, 'Value' ) ) );

		$this->assertSame( array( '' ), $this->option_names_in_agent_log() );
	}
}
