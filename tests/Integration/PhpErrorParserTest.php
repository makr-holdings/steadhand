<?php
/**
 * Unit tests for the PHP error log parser. Pure: no files and no WordPress state.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Steadhand\Diagnostics\PhpErrorParser;

/**
 * Covers which lines are kept, how they are cleaned, and how duplicates are counted.
 */
final class PhpErrorParserTest extends TestCase {

	private const CONTENT = '/var/www/html/wp-content';
	private const ABSPATH = '/var/www/html/';
	private const STAMP   = '[21-Nov-2026 10:00:00 UTC]';

	/**
	 * Parses lines with the test site's directories.
	 *
	 * @param string[] $lines Lines of the log.
	 * @param int      $max   Most items to return.
	 * @return array{items: array<int, array<string, mixed>>, skipped_lines: int}
	 */
	private function parse( array $lines, int $max = 20 ): array {
		$parser = new PhpErrorParser( self::CONTENT, self::ABSPATH );

		return $parser->parse( implode( "\n", $lines ), $max );
	}

	public function test_each_engine_level_is_kept_with_its_level_name(): void {
		$result = $this->parse(
			array(
				self::STAMP . ' PHP Fatal error:  a in /var/www/html/wp-content/a.php on line 1',
				self::STAMP . ' PHP Parse error:  b in /var/www/html/wp-content/b.php on line 2',
				self::STAMP . ' PHP Recoverable fatal error:  c in /var/www/html/wp-content/c.php on line 3',
				self::STAMP . ' PHP Catchable fatal error:  d in /var/www/html/wp-content/d.php on line 4',
				self::STAMP . ' PHP Warning:  e in /var/www/html/wp-content/e.php on line 5',
				self::STAMP . ' PHP Notice:  f in /var/www/html/wp-content/f.php on line 6',
				self::STAMP . ' PHP Deprecated:  g in /var/www/html/wp-content/g.php on line 7',
			)
		);

		$this->assertSame(
			array( 'fatal', 'parse', 'recoverable', 'recoverable', 'warning', 'notice', 'deprecated' ),
			array_column( $this->sorted( $result ), 'level' )
		);
		$this->assertSame( 0, $result['skipped_lines'] );
	}

	public function test_the_file_colon_line_form_is_kept(): void {
		$item = $this->parse(
			array( self::STAMP . ' PHP Fatal error:  Uncaught Exception: boom in /var/www/html/wp-content/x.php:7' )
		)['items'][0];

		$this->assertSame( 'fatal', $item['level'] );
		$this->assertSame( 'Uncaught Exception: boom', $item['message'] );
		$this->assertSame( 'wp-content/x.php', $item['file'] );
		$this->assertSame( 7, $item['line'] );
	}

	public function test_stack_trace_lines_are_skipped_and_counted(): void {
		$result = $this->parse(
			array(
				self::STAMP . ' PHP Fatal error:  Uncaught Exception: boom in /var/www/html/wp-content/x.php:7',
				'Stack trace:',
				'#0 {main}',
				'  thrown in /var/www/html/wp-content/x.php on line 7',
			)
		);

		$this->assertCount( 1, $result['items'] );
		$this->assertSame( 3, $result['skipped_lines'] );
	}

	public function test_free_form_log_output_is_skipped_and_never_returned(): void {
		$result = $this->parse(
			array(
				'[21-Nov-2026 10:00:00 UTC] My plugin: user password=hunter2 token=abc123',
				"array (\n  'sql' => 'SELECT user_pass FROM wp_users'\n)",
				'[21-Nov-2026 10:00:01 UTC] SQL: INSERT INTO wp_options VALUES ("secret")',
			)
		);

		$this->assertSame( array(), $result['items'] );
		$this->assertSame( 5, $result['skipped_lines'] );
		$encoded = (string) wp_json_encode( $result );
		$this->assertStringNotContainsString( 'hunter2', $encoded );
		$this->assertStringNotContainsString( 'abc123', $encoded );
		$this->assertStringNotContainsString( 'wp_users', $encoded );
	}

	public function test_secrets_in_a_message_are_redacted_and_the_absolute_path_is_relative(): void {
		$item = $this->parse(
			array( self::STAMP . ' PHP Warning:  curl failed for https://user:s3cret@api.example.com/?api_key=ZZZZ in /var/www/html/wp-content/plugins/x/x.php on line 5' )
		)['items'][0];

		$this->assertSame( 'curl failed for https://[redacted]@api.example.com/?api_key=[redacted]', $item['message'] );
		$this->assertSame( 'wp-content/plugins/x/x.php', $item['file'] );
		$this->assertSame( 5, $item['line'] );

		$encoded = (string) wp_json_encode( $item );
		$this->assertStringNotContainsString( 's3cret', $encoded );
		$this->assertStringNotContainsString( 'ZZZZ', $encoded );
		$this->assertStringNotContainsString( '/var/www/html', $encoded );
	}

	public function test_the_absolute_site_path_is_stripped_from_inside_the_message(): void {
		$item = $this->parse(
			array( self::STAMP . ' PHP Warning:  Failed to open /var/www/html/wp-config.php and /var/www/html/wp-content/a.php in /var/www/html/wp-content/a.php on line 2' )
		)['items'][0];

		$this->assertSame( 'Failed to open wp-config.php and wp-content/a.php', $item['message'] );
		$this->assertStringNotContainsString( '/var/www/html', $item['message'] );
	}

	public function test_a_file_outside_the_site_becomes_its_base_name(): void {
		$item = $this->parse( array( self::STAMP . ' PHP Notice:  x in /opt/other/site/file.php on line 2' ) )['items'][0];

		$this->assertSame( 'file.php', $item['file'] );
	}

	public function test_a_file_under_the_site_root_is_relative_to_it(): void {
		$item = $this->parse( array( self::STAMP . ' PHP Notice:  x in /var/www/html/wp-admin/menu.php on line 2' ) )['items'][0];

		$this->assertSame( 'wp-admin/menu.php', $item['file'] );
	}

	public function test_a_line_without_a_location_has_no_file_or_line(): void {
		$item = $this->parse( array( self::STAMP . ' PHP Notice:  plain message' ) )['items'][0];

		$this->assertSame( 'plain message', $item['message'] );
		$this->assertSame( '', $item['file'] );
		$this->assertNull( $item['line'] );
	}

	public function test_identical_entries_are_counted_once_with_the_latest_time(): void {
		$result = $this->parse(
			array(
				self::STAMP . ' PHP Warning:  same in /var/www/html/wp-content/a.php on line 9',
				'[21-Nov-2026 10:05:00 UTC] PHP Warning:  same in /var/www/html/wp-content/a.php on line 9',
				'[21-Nov-2026 10:01:00 UTC] PHP Notice:  other in /var/www/html/wp-content/b.php on line 1',
			)
		);

		$this->assertCount( 2, $result['items'] );
		$this->assertSame( 'other', $result['items'][0]['message'], 'The newest entry comes first.' );
		$this->assertSame( 'same', $result['items'][1]['message'] );
		$this->assertSame( 2, $result['items'][1]['count'] );
		$this->assertSame( '2026-11-21T10:05:00Z', $result['items'][1]['time'] );
	}

	public function test_only_the_most_recent_max_errors_items_are_returned(): void {
		$lines = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$lines[] = self::STAMP . " PHP Notice:  n$i in /var/www/html/wp-content/a.php on line $i";
		}

		$result = $this->parse( $lines, 2 );

		$this->assertSame( array( 'n5', 'n4' ), array_column( $result['items'], 'message' ) );
	}

	public function test_the_time_is_iso_8601_utc_and_converted_from_the_logged_zone(): void {
		$utc   = $this->parse( array( '[21-Nov-2026 10:00:00 UTC] PHP Notice:  a in /var/www/html/wp-content/a.php on line 1' ) )['items'][0];
		$paris = $this->parse( array( '[21-Nov-2026 10:00:00 Europe/Paris] PHP Notice:  a in /var/www/html/wp-content/a.php on line 1' ) )['items'][0];

		$this->assertSame( '2026-11-21T10:00:00Z', $utc['time'] );
		$this->assertSame( '2026-11-21T09:00:00Z', $paris['time'] );
	}

	public function test_an_unknown_time_zone_gives_a_null_time(): void {
		$item = $this->parse( array( '[21-Nov-2026 10:00:00 Not/AZone] PHP Notice:  a in /var/www/html/wp-content/a.php on line 1' ) )['items'][0];

		$this->assertNull( $item['time'] );
	}

	public function test_a_long_message_is_cut_to_500_bytes_on_a_character_boundary(): void {
		$item = $this->parse( array( self::STAMP . ' PHP Notice:  ' . str_repeat( 'é', 400 ) . ' in /var/www/html/wp-content/a.php on line 1' ) )['items'][0];

		$this->assertLessThanOrEqual( 500, strlen( $item['message'] ) );
		$this->assertSame( 1, preg_match( '//u', $item['message'] ) );
	}

	public function test_invalid_utf8_nul_bytes_and_overlong_lines_do_not_break_the_output(): void {
		$bad_utf8 = self::STAMP . " PHP Warning:  bad \xFF\xC3 bytes in /var/www/html/wp-content/a.php on line 1";
		$nul      = self::STAMP . " PHP Warning:  nul\0byte in /var/www/html/wp-content/a.php on line 2";
		$long     = self::STAMP . ' PHP Warning:  ' . str_repeat( 'x', 20000 ) . ' in /var/www/html/wp-content/a.php on line 3';

		$result = $this->parse( array( $bad_utf8, $nul, $long ) );

		$this->assertNotFalse( wp_json_encode( $result ), 'The result must encode as JSON.' );
		$this->assertCount( 1, $result['items'] );
		$this->assertSame( 2, $result['skipped_lines'] );
	}

	public function test_carriage_returns_at_the_end_of_lines_are_ignored(): void {
		$parser = new PhpErrorParser( self::CONTENT, self::ABSPATH );
		$result = $parser->parse( self::STAMP . " PHP Notice:  a in /var/www/html/wp-content/a.php on line 1\r\n", 20 );

		$this->assertSame( 'a', $result['items'][0]['message'] );
		$this->assertSame( 0, $result['skipped_lines'] );
	}

	public function test_empty_input_gives_no_items_and_no_skipped_lines(): void {
		$parser = new PhpErrorParser( self::CONTENT, self::ABSPATH );

		$this->assertSame(
			array(
				'items'         => array(),
				'skipped_lines' => 0,
			),
			$parser->parse( '', 20 )
		);
	}

	/**
	 * Items in a fixed order: by message, so that assertions do not depend on the parser's order.
	 *
	 * @param array{items: array<int, array<string, mixed>>} $result Parser result.
	 * @return array<int, array<string, mixed>>
	 */
	private function sorted( array $result ): array {
		$items = $result['items'];
		usort( $items, static fn( array $a, array $b ): int => strcmp( (string) $a['message'], (string) $b['message'] ) );

		return $items;
	}

	public function test_a_long_bare_secret_in_a_warning_is_masked_and_the_result_encodes_as_json(): void {
		$line = '[21-Nov-2026 10:00:00 UTC] PHP Warning:  password=' . str_repeat( 'a', 1023 ) . "\u{e9} tail in x.php on line 3";

		$result = $this->parse( array( $line ) );

		$this->assertSame( 'password=[redacted] tail', $result['items'][0]['message'] );
		$this->assertStringNotContainsString( 'aaaa', (string) wp_json_encode( $result ) );
		$this->assertNotFalse( wp_json_encode( $result ) );
	}

	/**
	 * Parses one warning with the given message and location, and returns its item.
	 *
	 * @param string $message Message as logged, before " in <file>".
	 * @param string $where   The location text after " in ".
	 * @return array<string, mixed>
	 */
	private function item_for( string $message, string $where ): array {
		return $this->parse( array( self::STAMP . ' PHP Warning:  ' . $message . ' in ' . $where . ' on line 4' ) )['items'][0];
	}

	public function test_an_absolute_path_outside_the_site_in_a_message_becomes_its_base_name(): void {
		$item = $this->item_for( 'include(/home/otheruser/public_html/wp-config.php): Failed to open stream', 'x.php' );

		$this->assertSame( 'include(wp-config.php): Failed to open stream', $item['message'] );
		$this->assertStringNotContainsString( '/home/otheruser', (string) wp_json_encode( $item ) );
	}

	public function test_open_basedir_messages_lose_every_outside_path_but_keep_the_rest(): void {
		$item = $this->item_for(
			'file_get_contents(): open_basedir restriction in effect. File(/etc/shadow) is not within the allowed path(s): (/var/www/vhosts/client-a.example/:/tmp/)',
			'x.php'
		);

		$this->assertSame(
			'file_get_contents(): open_basedir restriction in effect. File(shadow) is not within the allowed path(s): (client-a.example:tmp)',
			$item['message']
		);
	}

	public function test_a_path_in_error_log_is_reduced_to_its_base_name(): void {
		$item = $this->item_for( 'error_log(/tmp/probe.log)', 'x.php' );

		$this->assertSame( 'error_log(probe.log)', $item['message'] );
	}

	public function test_a_windows_path_in_a_message_is_reduced_to_its_base_name(): void {
		$item = $this->item_for( 'Failed to load C:\\inetpub\\wwwroot\\site\\wp-content\\plugins\\x\\x.php: missing', 'x.php' );

		$this->assertSame( 'Failed to load x.php: missing', $item['message'] );
	}

	public function test_a_windows_path_in_the_file_field_is_reduced_to_its_base_name(): void {
		$item = $this->parse( array( self::STAMP . ' PHP Warning:  boom in C:\\inetpub\\wwwroot\\site\\wp-content\\plugins\\x\\x.php on line 5' ) )['items'][0];

		$this->assertSame( 'x.php', $item['file'] );
		$this->assertSame( 5, $item['line'] );
	}

	public function test_a_unc_path_in_a_message_is_reduced_to_its_base_name(): void {
		$item = $this->item_for( 'Cannot read \\\\fileserver\\share\\dir\\report.txt', 'x.php' );

		$this->assertSame( 'Cannot read report.txt', $item['message'] );
	}

	public function test_a_dot_dot_file_path_never_leaves_a_traversal_in_the_file_field(): void {
		$item = $this->parse( array( self::STAMP . ' PHP Warning:  boom in /var/www/html/wp-content/../../../etc/passwd on line 2' ) )['items'][0];

		$this->assertSame( 'passwd', $item['file'] );
		$this->assertStringNotContainsString( '..', $item['file'] );
	}

	public function test_a_leading_slash_never_reaches_the_file_field(): void {
		$item = $this->parse( array( self::STAMP . ' PHP Warning:  boom in /etc/passwd on line 2' ) )['items'][0];

		$this->assertSame( 'passwd', $item['file'] );
	}

	public function test_a_url_in_a_message_is_not_mangled(): void {
		$item = $this->item_for( 'Failed to fetch https://example.com/a/b/c.php: timeout', 'x.php' );

		$this->assertSame( 'Failed to fetch https://example.com/a/b/c.php: timeout', $item['message'] );
	}

	public function test_a_relative_path_in_a_message_is_kept(): void {
		$item = $this->item_for( 'Error in wp-content/plugins/x/x.php: boom', 'x.php' );

		$this->assertSame( 'Error in wp-content/plugins/x/x.php: boom', $item['message'] );
	}

	/**
	 * A stream wrapper wraps a server path, so the path inside it is reduced to its last segment, as a bare path is.
	 *
	 * @dataProvider wrapper_paths
	 *
	 * @param string $message  The message as logged.
	 * @param string $expected The message as returned.
	 */
	public function test_a_path_inside_a_stream_wrapper_is_reduced_to_its_last_segment( string $message, string $expected ): void {
		$item = $this->item_for( $message, 'x.php' );

		$this->assertSame( $expected, $item['message'] );
		$this->assertStringNotContainsString( '/srv/', (string) wp_json_encode( $item ) );
		$this->assertStringNotContainsString( '/home/', (string) wp_json_encode( $item ) );
	}

	/**
	 * Stream wrappers that carry a server path, and the text each one must be reduced to.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function wrapper_paths(): array {
		return array(
			'phar'          => array( 'Failed in phar:///srv/tools/x.phar/src/A.php now', 'Failed in A.php now' ),
			'file'          => array( 'Read file:///home/u/secret/config.php now', 'Read config.php now' ),
			'php filter'    => array( 'Include php://filter/convert.base64-encode/resource=/srv/app/secret.php now', 'Include convert.[redacted].php now' ),
			'zip'           => array( 'Read zip:///srv/a.zip#inner/B.php now', 'Read B.php now' ),
			'compress.zlib' => array( 'Read compress.zlib:///srv/data/log.gz now', 'Read log.gz now' ),
		);
	}

	/**
	 * Web addresses are kept whole, for each web scheme (http, https, ftp, ftps, ws and wss).
	 */
	public function test_web_addresses_are_kept_whole_for_each_web_scheme(): void {
		$message = 'Fetch https://example.com/a/b.php and http://example.org/c.php and ftp://files.example.net/d/e.txt and wss://chat.example.com/f ok';
		$item    = $this->item_for( $message, 'x.php' );

		$this->assertSame( $message, $item['message'] );
	}

	public function test_a_flattened_stack_trace_does_not_return_its_arguments(): void {
		$line = self::STAMP . " PHP Fatal error:  Uncaught Exception: boom in /var/www/html/wp-content/x.php:3 Stack trace: #0 /var/www/html/wp-content/x.php(12): login('admin', 'Hunter2xyz') #1 {main} thrown in /var/www/html/wp-content/x.php on line 20";

		$result = $this->parse( array( $line ) );
		$item   = $result['items'][0];

		$this->assertSame( 'Uncaught Exception: boom', $item['message'] );
		$this->assertSame( 'wp-content/x.php', $item['file'] );
		$this->assertSame( 3, $item['line'] );
		$encoded = (string) wp_json_encode( $result );
		$this->assertStringNotContainsString( 'Hunter2xyz', $encoded );
		$this->assertStringNotContainsString( 'login', $encoded );
	}

	public function test_a_flattened_frame_marker_without_a_stack_trace_label_is_also_cut(): void {
		$line = self::STAMP . " PHP Fatal error:  Uncaught Exception: boom in /var/www/html/wp-content/x.php:3 #0 x.php(12): login('admin', 'Hunter2xyz')";

		$item = $this->parse( array( $line ) )['items'][0];

		$this->assertSame( 'Uncaught Exception: boom', $item['message'] );
		$this->assertSame( 3, $item['line'] );
		$this->assertStringNotContainsString( 'Hunter2xyz', (string) wp_json_encode( $item ) );
	}

	public function test_a_multi_line_fatal_with_a_stack_trace_still_parses_as_before(): void {
		$lines = array(
			self::STAMP . ' PHP Fatal error:  Uncaught Exception: boom in /var/www/html/wp-content/x.php:3',
			'Stack trace:',
			'#0 /var/www/html/wp-content/y.php(12): login(\'admin\', \'Hunter2xyz\')',
			'#1 {main}',
			'  thrown in /var/www/html/wp-content/x.php on line 3',
		);

		$result = $this->parse( $lines );

		$this->assertCount( 1, $result['items'] );
		$this->assertSame( 'Uncaught Exception: boom', $result['items'][0]['message'] );
		$this->assertSame( 'wp-content/x.php', $result['items'][0]['file'] );
		$this->assertSame( 3, $result['items'][0]['line'] );
		$this->assertSame( 4, $result['skipped_lines'] );
	}

	/**
	 * Parses one line with the test site's directories and a database name and table prefix, as ErrorLog passes them.
	 *
	 * @param string $line The line.
	 * @return array<string, mixed> The first item.
	 */
	private function first_item( string $line ): array {
		$parser = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'shop_db', 'wp7x_' );

		return $parser->parse( $line, 5 )['items'][0];
	}

	public function test_a_double_slash_path_is_reduced_to_its_base_name(): void {
		$item = $this->first_item( self::STAMP . ' PHP Warning:  boom at //srv/tools/secret/x.php here in /var/www/html/wp-content/a.php on line 3' );

		$this->assertSame( 'boom at x.php here', $item['message'] );
	}

	public function test_a_wrapper_scheme_with_an_underscore_is_reduced_to_its_base_name(): void {
		$item = $this->first_item( self::STAMP . ' PHP Warning:  boom at my_s:///srv/tools/secret/x.phar/src/A.php here in /var/www/html/wp-content/a.php on line 3' );

		$this->assertSame( 'boom at A.php here', $item['message'] );
		$this->assertStringNotContainsString( 'srv', $item['message'] );
	}

	public function test_a_path_with_a_space_is_reduced_whole(): void {
		$item = $this->first_item( self::STAMP . ' PHP Warning:  boom at /srv/my secret/x.php here in /var/www/html/wp-content/a.php on line 3' );

		$this->assertSame( 'boom at x.php here', $item['message'] );
		$this->assertStringNotContainsString( 'secret', $item['message'] );
	}

	public function test_a_windows_path_with_a_space_is_reduced_whole(): void {
		$item = $this->first_item( self::STAMP . ' PHP Warning:  boom at C:\\Program Files\\secret\\x.php here in /var/www/html/wp-content/a.php on line 3' );

		$this->assertSame( 'boom at x.php here', $item['message'] );
	}

	public function test_a_server_path_in_a_web_address_query_is_reduced_and_the_address_is_kept(): void {
		$item = $this->first_item( self::STAMP . ' PHP Warning:  fetch https://example.com/index.php?file=/srv/secret/config.php in /var/www/html/wp-content/a.php on line 3' );

		$this->assertSame( 'fetch https://example.com/index.php?file=config.php', $item['message'] );
	}

	public function test_userinfo_with_no_colon_is_masked_and_the_host_is_kept(): void {
		$item = $this->first_item( self::STAMP . ' PHP Warning:  fetch https://TOKENabc123@host/x in /var/www/html/wp-content/a.php on line 3' );

		$this->assertSame( 'fetch https://[redacted]@host/x', $item['message'] );
		$this->assertStringNotContainsString( 'TOKENabc123', $item['message'] );
	}

	public function test_a_table_and_a_database_name_are_masked(): void {
		$table    = $this->first_item( self::STAMP . " PHP Fatal error:  WordPress database error Table 'shop_db.wp7x_options' doesn't exist in /var/www/html/wp-content/a.php on line 3" );
		$database = $this->first_item( self::STAMP . " PHP Fatal error:  Unknown database 'shop_db' in /var/www/html/wp-content/a.php on line 3" );

		$this->assertStringNotContainsString( 'shop_db', $table['message'] );
		$this->assertStringNotContainsString( 'wp7x_', $table['message'] );
		$this->assertStringContainsString( "Table '[redacted]' doesn't exist", $table['message'] );
		$this->assertSame( "Unknown database '[redacted]'", $database['message'] );
	}

	public function test_the_token_a_syntax_error_names_is_masked_in_each_form(): void {
		$lines = array(
			self::STAMP . ' PHP Parse error:  syntax error, unexpected identifier "secretvalue", expecting ";" in /var/www/html/wp-content/wp-config.php on line 4',
			self::STAMP . " PHP Parse error:  syntax error, unexpected 'secretvalue' in /var/www/html/wp-content/wp-config.php on line 4",
			self::STAMP . ' PHP Parse error:  syntax error, unexpected double-quoted string "secretvalue", expecting ")" in /var/www/html/wp-content/wp-config.php on line 4',
		);

		foreach ( $lines as $line ) {
			$message = $this->first_item( $line )['message'];
			$this->assertStringNotContainsString( 'secretvalue', $message );
			$this->assertStringContainsString( 'syntax error, unexpected [redacted]', $message );
		}
	}

	public function test_unexpected_end_of_file_is_kept_as_a_control(): void {
		$item = $this->first_item( self::STAMP . ' PHP Parse error:  syntax error, unexpected end of file in /var/www/html/wp-content/a.php on line 3' );

		$this->assertSame( 'syntax error, unexpected end of file', $item['message'] );
	}

	public function test_ordinary_messages_and_plain_urls_still_read_usefully(): void {
		$undefined = $this->first_item( self::STAMP . ' PHP Warning:  Undefined array key "foo" in /var/www/html/wp-content/plugins/x/x.php on line 9' );
		$url       = $this->first_item( self::STAMP . ' PHP Warning:  fetch https://example.com/page?id=5 in /var/www/html/wp-content/a.php on line 3' );

		$this->assertSame( 'Undefined array key "foo"', $undefined['message'] );
		$this->assertSame( 'wp-content/plugins/x/x.php', $undefined['file'] );
		$this->assertSame( 'fetch https://example.com/page?id=5', $url['message'] );
	}

	/**
	 * Rows where a path or URL sits next to a secret: the secret is masked, and the path is reduced to its base name. Each row is
	 * the message as logged (with the location appended) and the message returned.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function secret_beside_a_path(): array {
		return array(
			'https userinfo'                            => array( 'open /srv/a/x.php https://user:SECRETpw@host/x', 'open x.php https://[redacted]@host/x' ),
			'ftp userinfo'                              => array( 'open /srv/a/x.php ftp://user:SECRETpw@host', 'open x.php ftp://[redacted]@host' ),
			'redis userinfo with a path'                => array( 'open /srv/a/x.php redis://user:SECRETpw@host/x', 'open x.php x' ),
			'redis userinfo, no path'                   => array( 'open /srv/a/x.php redis://user:SECRETpw@host', 'open x.php [redacted]@host' ),
			'redis empty user'                          => array( 'open /srv/a/x.php redis://:SECRETpw@host/x', 'open x.php x' ),
			'mysql userinfo'                            => array( 'open /srv/a/x.php mysql://user:SECRETpw@host', 'open x.php [redacted]@host' ),
			'amqp userinfo'                             => array( 'open /srv/a/x.php amqp://u:SECRETp@h', 'open x.php [redacted]@h' ),
			'windows path with a url'                   => array( 'C:\\srv\\x.php https://u:SECRETp@h/z', 'x.php https://[redacted]@h/z' ),
			'password pair after a path'                => array( 'open /srv/a/x.php password=SECRETa/SECRETb', 'open x.php password=[redacted]' ),
			'token pair with slashes'                   => array( 'open /srv/a/x.php token=SECRETa/SECRETb/SECRETc', 'open x.php token=[redacted]' ),
			'bearer token with a slash'                 => array( 'open /srv/a/x.php Bearer SECRET1a/SECRET2bcdef', 'open x.php [redacted]' ),
			'windows path, password pair'               => array( 'open C:\\srv\\x.php password=SECRETa/SECRETb', 'open x.php password=[redacted]' ),
			'unc path, password pair'                   => array( 'open \\\\srv\\share password=SECRETa\\SECRETb', 'open share password=[redacted]' ),
			'query value path, then password'           => array( 'https://x/?a=/b&password=SECRETa/SECRETb', 'https://x/?a=b&password=[redacted]' ),
			'double slash in query, password'           => array( 'https://x/?a=//k&password=SECRETa/x/SECRETb', 'https://x/?a=k&password=[redacted]' ),
			'url in a query value'                      => array( 'https://x/?a=redis://u:SECRETp@h', 'https://x/?a=[redacted]@h' ),
			'a file name then words then a plugin path' => array(
				'require /srv/a/b.php failed while loading wp-content/plugins/foo/bar.php now',
				'require b.php failed while loading wp-content/plugins/foo/bar.php now',
			),
		);
	}

	/**
	 * Every row keeps its secret out of the message, and returns the expected text.
	 *
	 * @dataProvider secret_beside_a_path
	 *
	 * @param string $logged   The message as logged, before the location.
	 * @param string $expected The message returned.
	 */
	public function test_a_path_next_to_a_secret_never_prints_the_secret( string $logged, string $expected ): void {
		$message = $this->first_item( self::STAMP . ' PHP Warning:  ' . $logged . ' in /var/www/html/wp-content/a.php on line 3' )['message'];

		$this->assertSame( $expected, $message );
		$this->assertStringNotContainsString( 'SECRET', $message );
	}

	/**
	 * Text after "unexpected" that is not a syntax error's token is kept, and the redactor masks a secret in it. Only the token of
	 * "syntax error, unexpected X" is replaced, and "end of file" is kept.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function unexpected_text(): array {
		return array(
			'key and value'          => array( 'unexpected password: SECRETv', 'unexpected password: [redacted]' ),
			'cookie pairs'           => array( 'unexpected Cookie: a=SECRETv; c=SECRETw', 'unexpected Cookie: [redacted]' ),
			'basic auth'             => array( 'unexpected Authorization: Basic SECRETv', 'unexpected Authorization: [redacted]' ),
			'json pair'              => array( 'unexpected "password": "SECRETv"', 'unexpected "password": "[redacted]"' ),
			'php array pair'         => array( "unexpected 'password' => 'SECRETv'", "unexpected 'password' => '[redacted]'" ),
			'token label'            => array( 'unexpected token: SECRETv', 'unexpected token: [redacted]' ),
			'bearer'                 => array( 'unexpected Bearer SECRET1v23456', 'unexpected [redacted]' ),
			'ordinary text, a word'  => array( 'An unexpected error occurred. Something may be wrong with WordPress.org', 'An unexpected error occurred. Something may be wrong with WordPress.org' ),
			'ordinary text, a count' => array( '3 characters of unexpected output', '3 characters of unexpected output' ),
		);
	}

	/**
	 * Each row keeps the secret out, and an ordinary "unexpected" message reads as it did.
	 *
	 * @dataProvider unexpected_text
	 *
	 * @param string $logged   The message as logged.
	 * @param string $expected The message returned.
	 */
	public function test_unexpected_text_is_masked_only_where_it_is_a_secret( string $logged, string $expected ): void {
		$message = $this->first_item( self::STAMP . ' PHP Warning:  ' . $logged . ' in /var/www/html/wp-content/a.php on line 3' )['message'];

		$this->assertSame( $expected, $message );
		$this->assertStringNotContainsString( 'SECRET', $message );
	}

	/**
	 * Every syntax error token, in each form PHP writes, is masked up to ", expecting " or the end, and nothing after it is kept.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function syntax_tokens(): array {
		return array(
			'single-quoted string with a quote inside'   => array( 'syntax error, unexpected single-quoted string "pa"sEcret3"' ),
			'double-quoted string with an escaped quote' => array( 'syntax error, unexpected double-quoted string "pa\\"sEcret2"' ),
			'namespaced name'                            => array( 'syntax error, unexpected namespaced name "Foo\\sEcret9"' ),
			'fully qualified name'                       => array( 'syntax error, unexpected fully qualified name "\\Bar\\sEcret8"' ),
			'string content'                             => array( 'syntax error, unexpected string content "SECRETv"' ),
			'heredoc content'                            => array( 'syntax error, unexpected heredoc content "SECRETv"' ),
			'old-style quoted token'                     => array( "syntax error, unexpected ''SECRETv''" ),
			'a name that starts with end'                => array( 'syntax error, unexpected endpointsecret' ),
		);
	}

	/**
	 * A syntax error token is replaced, and the rest of the message after ", expecting " is kept.
	 *
	 * @dataProvider syntax_tokens
	 *
	 * @param string $logged The message as logged.
	 */
	public function test_a_syntax_error_token_is_masked_to_the_expecting_clause( string $logged ): void {
		$message = $this->first_item( self::STAMP . ' PHP Parse error:  ' . $logged . ', expecting ";" in /var/www/html/wp-content/a.php on line 3' )['message'];

		$this->assertSame( 'syntax error, unexpected [redacted], expecting ";"', $message );
	}

	public function test_end_of_file_is_kept_and_a_database_name_is_masked_only_in_quotes_or_before_a_dot(): void {
		$parser  = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'token', 'wp7x_' );
		$message = $parser->parse( self::STAMP . ' PHP Warning:  token=SECRETv and token.x and wp7x_woocommerce_sessions in /var/www/html/wp-content/a.php on line 3', 5 )['items'][0]['message'];

		$this->assertSame( 'token=[redacted] and token.x and [redacted]', $message );
		$this->assertSame( 'syntax error, unexpected end of file', $this->first_item( self::STAMP . ' PHP Parse error:  syntax error, unexpected end of file in /var/www/html/wp-content/a.php on line 3' )['message'] );
	}

	public function test_a_database_name_and_a_prefix_are_not_masked_in_the_file_field(): void {
		$parser = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'shopdb', 'wp7x_' );
		$item   = $parser->parse( self::STAMP . ' PHP Warning:  x in /var/www/html/wp-content/plugins/shopdb-tools/plain.php on line 3', 5 )['items'][0];

		$this->assertSame( 'wp-content/plugins/shopdb-tools/plain.php', $item['file'] );
	}

	/**
	 * Parses one line with the default table prefix wp_ and a database named shop_db.
	 *
	 * @param string $message The message as logged, before the file.
	 * @return array<string, mixed>
	 */
	private function wp_item( string $message ): array {
		$parser = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'shop_db', 'wp_' );

		return $parser->parse( self::STAMP . ' PHP Warning:  ' . $message . ' in /var/www/html/wp-content/a.php on line 3', 5 )['items'][0];
	}

	/**
	 * With the default prefix wp_, every name that starts with it is WordPress's own and is kept, whatever its case or place.
	 *
	 * @dataProvider wordpress_names
	 *
	 * @param string $message The message as logged.
	 */
	public function test_names_that_start_with_the_default_prefix_are_kept( string $message ): void {
		$this->assertSame( $message, $this->wp_item( $message )['message'] );
	}

	/**
	 * The messages that name WordPress's own functions, classes, variables and paths, which the default prefix keeps.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function wordpress_names(): array {
		return array(
			'misspelt function' => array( 'Call to undefined function wp_get_curent_user()' ),
			'enqueue'           => array( 'Function wp_enqueue_script was called' ),
			'class'             => array( 'Class "WP_Query_X" not found' ),
			'constant'          => array( 'Undefined constant "WP_CACHE_X"' ),
			'argument'          => array( 'wp_kses_post(): Argument #1 must be of type string' ),
			'variable'          => array( 'Undefined variable $wp_query' ),
			'path'              => array( 'require(wp-content/plugins/wp_mailer/a.php)' ),
		);
	}

	/**
	 * A database name is masked only when it is wholly quoted or in backticks, or is followed by a dot and the table prefix. The
	 * quotes or backticks may sit on either side of the dot.
	 *
	 * @dataProvider database_names
	 *
	 * @param string $message  The message as logged.
	 * @param string $expected The message after masking.
	 */
	public function test_a_database_name_is_masked_only_when_quoted_or_before_a_dot_and_the_prefix( string $message, string $expected ): void {
		$this->assertSame( $expected, $this->wp_item( $message )['message'] );
	}

	/**
	 * Database names in quotes, backticks, or before a dot and the prefix, with the text each one gives.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function database_names(): array {
		return array(
			'dot and prefix'         => array( 'shop_db.wp_x', '[redacted].wp_x' ),
			'backticks around each'  => array( '`shop_db`.`wp_x`', '`[redacted]`.`wp_x`' ),
			'quote before the dot'   => array( "'shop_db'.wp_x", "'[redacted]'.wp_x" ),
			'table error keeps rule' => array( "Table 'shop_db.wp_x' doesn't exist", "Table '[redacted]' doesn't exist" ),
		);
	}

	/**
	 * A database named like WordPress's own name is kept where it is a word, a host name or a web address. The phpcs:ignore is for the database name, not a spelling of the product.
	 */
	public function test_a_common_database_name_in_a_word_or_an_address_is_kept(): void {
		// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the database name, as configured.
		$parser  = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'wordpress', 'wp_' );
		$message = $parser->parse( self::STAMP . ' PHP Warning:  WordPress.org and https://wordpress.org/x in /var/www/html/wp-content/a.php on line 3', 5 )['items'][0]['message'];

		$this->assertSame( 'WordPress.org and https://wordpress.org/x', $message );
	}

	/**
	 * A custom prefix masks the names that start with it, case-sensitively, but keeps a variable ($wp7x_var) and a function call
	 * (wp7x_fn()), which are not table names.
	 */
	public function test_a_custom_prefix_masks_table_names_and_keeps_variables_and_function_calls(): void {
		$parser  = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'shop_db', 'wp7x_' );
		$message = $parser->parse( self::STAMP . ' PHP Warning:  $wp7x_var and wp7x_fn() and wp7x_wc_orders in /var/www/html/wp-content/a.php on line 3', 5 )['items'][0]['message'];

		$this->assertSame( '$wp7x_var and wp7x_fn() and [redacted]', $message );
	}

	/**
	 * A directory named with an equals sign or an ampersand is reduced like any other directory.
	 */
	public function test_a_directory_with_an_equals_sign_or_an_ampersand_is_reduced(): void {
		$parser = new PhpErrorParser( self::CONTENT, self::ABSPATH );

		$this->assertSame( 'x.php', $parser->parse( self::STAMP . ' PHP Warning:  boom in /data/year=2026/client/x.php on line 3', 5 )['items'][0]['file'] );
		$this->assertSame( 'x.php', $parser->parse( self::STAMP . ' PHP Warning:  boom in /srv/R&D/client/x.php on line 3', 5 )['items'][0]['file'] );
		$this->assertSame( 'boom at x.php here', $this->first_item( self::STAMP . ' PHP Warning:  boom at /data/year=2026/client/x.php here in /var/www/html/wp-content/a.php on line 3' )['message'] );
	}

	/**
	 * A token that holds ", expecting " is masked up to the last ", expecting ", so no part of it is left in the message.
	 */
	public function test_a_token_with_expecting_inside_it_is_masked_to_the_last_expecting_clause(): void {
		$message = $this->first_item( self::STAMP . ' PHP Parse error:  syntax error, unexpected single-quoted string "a, expecting SECRETv", expecting ")" in /var/www/html/wp-content/a.php on line 3' )['message'];

		$this->assertSame( 'syntax error, unexpected [redacted], expecting ")"', $message );
		$this->assertStringNotContainsString( 'SECRETv', $message );
	}

	/**
	 * An equals sign does not join one path to the next: a path stops at an = that a new path or URL follows, so no directory of the
	 * second path is printed, and a query's parameters stay separate.
	 */
	public function test_an_equals_sign_before_a_new_path_or_url_ends_the_path(): void {
		$this->assertSame( 'boom at x.php&f=x.php here', $this->first_item( self::STAMP . ' PHP Warning:  boom at /srv/my app/x.php&f=C:\\Users\\bob\\x.php here in /var/www/html/wp-content/a.php on line 3' )['message'] );

		$fully = $this->first_item( self::STAMP . ' PHP Warning:  boom at /x&f=C:\\Users\\bob\\x.php here in /var/www/html/wp-content/a.php on line 3' )['message'];
		$this->assertStringNotContainsString( 'Users', $fully );
		$this->assertStringNotContainsString( 'bob', $fully );
		$this->assertSame( 'boom at x&f=x.php here', $fully );

		$url = $this->first_item( self::STAMP . ' PHP Warning:  fetch https://x/i.php?a=/x&f=file:///srv/client/x.php in /var/www/html/wp-content/a.php on line 3' )['message'];
		$this->assertStringNotContainsString( '/srv/client', $url );

		$wrapped = $this->first_item( self::STAMP . ' PHP Warning:  open /srv/a/x.php=file:///srv/client/y.php in /var/www/html/wp-content/a.php on line 3' )['message'];
		$this->assertStringNotContainsString( '/srv/client', $wrapped );
	}

	/**
	 * Each query value is reduced on its own: a path in one parameter does not take the next parameter with it.
	 */
	public function test_each_query_value_is_reduced_on_its_own(): void {
		$this->assertSame( 'fetch https://x/?a=c&d=f&g=1', $this->first_item( self::STAMP . ' PHP Warning:  fetch https://x/?a=/b/c&d=/e/f&g=1 in /var/www/html/wp-content/a.php on line 3' )['message'] );
	}

	/**
	 * A plain quoted word equal to the database name is kept (an array key, for one). Only a backtick-enclosed name is masked, and a
	 * database name after the word database is masked by its own rule.
	 */
	public function test_a_quoted_word_equal_to_the_database_name_is_kept_but_a_backticked_one_is_masked(): void {
		$parser  = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'shop', 'wp_' );
		$message = static function ( string $text ) use ( $parser ): string {
			return $parser->parse( self::STAMP . ' PHP Warning:  ' . $text . ' in /var/www/html/wp-content/a.php on line 3', 5 )['items'][0]['message'];
		};

		$this->assertSame( 'Undefined array key "shop"', $message( 'Undefined array key "shop"' ) );
		$this->assertSame( '`[redacted]`', $message( '`shop`' ) );
		$this->assertSame( "Unknown database '[redacted]'", $message( "Unknown database 'shop'" ) );
	}

	/**
	 * With the default prefix wp_, a name that is wp_ with any letter case is exempt, and so is a WordPress constant.
	 */
	public function test_the_default_prefix_is_exempt_in_any_letter_case(): void {
		$parser  = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'shop_db', 'WP_' );
		$message = $parser->parse( self::STAMP . ' PHP Warning:  Undefined constant WP_CACHE_X and wp_posts in /var/www/html/wp-content/a.php on line 3', 5 )['items'][0]['message'];

		$this->assertSame( 'Undefined constant WP_CACHE_X and wp_posts', $message );
	}

	/**
	 * With a custom prefix, only an empty pair of parentheses after a name keeps it: a table name followed by a column list is masked,
	 * and function calls (a bare name with () and a method) are kept.
	 */
	public function test_a_custom_prefix_masks_a_table_before_a_column_list_and_keeps_calls(): void {
		$parser  = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'shop_db', 'wp7x_' );
		$message = $parser->parse( self::STAMP . ' PHP Warning:  INSERT INTO wp7x_posts(id, a) and wp7x_fn(): Argument #1 and Foo::wp7x_fn() in /var/www/html/wp-content/a.php on line 3', 5 )['items'][0]['message'];

		$this->assertSame( 'INSERT INTO [redacted](id, a) and wp7x_fn(): Argument #1 and Foo::wp7x_fn()', $message );
	}

	/**
	 * A prefix with an upper-case letter is matched in that case and in lower case too, and case is otherwise significant.
	 */
	public function test_an_upper_case_prefix_is_also_matched_lower_cased(): void {
		$parser  = new PhpErrorParser( self::CONTENT, self::ABSPATH, 'shop_db', 'WP7X_' );
		$message = $parser->parse( self::STAMP . ' PHP Warning:  WP7X_posts and wp7x_orders and Wp7x_kept in /var/www/html/wp-content/a.php on line 3', 5 )['items'][0]['message'];

		$this->assertSame( '[redacted] and [redacted] and Wp7x_kept', $message );
	}
}
