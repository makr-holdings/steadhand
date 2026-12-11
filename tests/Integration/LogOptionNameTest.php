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

/**
 * Most tests are negative: an entry whose stored input names a blocked, unknown or unreadable option shows no name, in the agent's
 * view and in the admin object cell. The rows for those entries are inserted straight into the table, because a refused call is
 * only sometimes stored with its name (see test_a_refused_call_naming_a_blocked_option_stores_the_sent_input()).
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
	 * Negative: a refused call that names an option the allowlist does not hold. Records what the stored input holds for that refusal,
	 * and that the entry names no option in the agent's view and in the admin cell.
	 */
	public function test_a_refused_call_naming_a_blocked_option_stores_the_sent_input_and_shows_no_name(): void {
		$this->option_agent();

		$result = $this->execute_ability( self::UPDATE_OPTION, $this->args( 'siteurl', 'Planted refused value' ) );
		$this->assertWPError( $result );

		$input = $this->newest_input( self::UPDATE_OPTION );
		$this->assertStringContainsString( 'siteurl', $input, 'Finding: a refused call stores the input it was sent with.' );
		$this->assertStringContainsString( 'Planted refused value', $input, 'Finding: the sent value is stored too.' );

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
}
