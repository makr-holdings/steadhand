<?php
/**
 * Unit tests for Steadhand\Redactor. The class is pure, so these tests need no WordPress state.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Steadhand\Redactor;

/**
 * Covers the patterns Redactor::text() removes, the key rule, the value walker and the failure behaviour.
 */
final class RedactorTest extends TestCase {

	private const MASK = '[redacted]';

	/**
	 * Asserts the exact redacted output of one input.
	 *
	 * @param string $expected Expected output.
	 * @param string $input    Input text.
	 */
	private function assertText( string $expected, string $input ): void {
		$this->assertSame( $expected, Redactor::text( $input ) );
	}

	public function test_authorization_basic_header_value_is_masked(): void {
		$this->assertText(
			"GET /x\nAuthorization: [redacted]\nHost: example.test",
			"GET /x\nAuthorization: Basic dXNlcjpzM2NyZXQ=\nHost: example.test"
		);
	}

	public function test_authorization_bearer_header_value_is_masked(): void {
		$this->assertText( 'Authorization: [redacted]', 'Authorization: Bearer abc.def.ghi' );
	}

	public function test_authorization_header_is_masked_after_any_scheme_and_in_any_case(): void {
		$this->assertText( 'authorization: [redacted]', 'authorization: Token t0k3nValue' );
	}

	public function test_cookie_and_set_cookie_header_values_are_masked(): void {
		$this->assertText(
			"Cookie: [redacted]\nSet-Cookie: [redacted]",
			"Cookie: wp_logged_in=alice%7C123; theme=x\nSet-Cookie: sid=abc; Path=/"
		);
	}

	/**
	 * Userinfo with no colon, which is a bare token, is masked as a credential is, and the host is kept. A plain URL is not changed.
	 */
	public function test_bare_url_userinfo_is_masked_and_a_plain_url_is_not(): void {
		$this->assertText( 'https://[redacted]@host.example/x', 'https://TOKENabc123@host.example/x' );
		$this->assertText( 'https://example.com/page?id=5', 'https://example.com/page?id=5' );
	}

	/**
	 * A query with an address in it is not read as userinfo: the address is masked as an email, and the URL is kept. A bare token
	 * before the @ is still masked.
	 */
	public function test_an_address_in_a_query_is_not_userinfo(): void {
		$this->assertText( 'https://example.com?email=[email]&x=1', 'https://example.com?email=bob@corp.com&x=1' );
		$this->assertText( 'https://example.com/?email=[email]#top', 'https://example.com/?email=bob@corp.com#top' );
	}

	public function test_url_userinfo_is_masked_and_the_host_kept(): void {
		$this->assertText(
			'https://[redacted]@example.com/path',
			'https://u:LIVESECRET1@example.com/path'
		);
	}

	public function test_query_parameter_with_a_sensitive_name_is_masked(): void {
		$this->assertText( 'https://x.test/?token=[redacted]&x=1', 'https://x.test/?token=abc&x=1' );
	}

	public function test_query_parameter_with_an_ordinary_name_is_kept(): void {
		$this->assertText( 'https://x.test/?page=2&sort=asc', 'https://x.test/?page=2&sort=asc' );
	}

	public function test_key_equals_value_is_masked(): void {
		$this->assertText( 'user=bob password=[redacted]', 'user=bob password=hunter2' );
	}

	public function test_key_colon_value_is_masked(): void {
		$this->assertText( 'password: [redacted]', 'password: hunter2' );
	}

	public function test_json_key_value_is_masked(): void {
		$this->assertText( '{"api_key":"[redacted]","n":1}', '{"api_key":"abc123xyz","n":1}' );
	}

	public function test_json_value_with_spaces_is_masked_whole(): void {
		$this->assertText( '{"secret":"[redacted]"}', '{"secret":"two words here"}' );
	}

	public function test_php_array_dump_key_value_is_masked(): void {
		$this->assertText( "'secret' => '[redacted]'", "'secret' => 'hunter2'" );
	}

	public function test_php_array_dump_with_brackets_is_masked(): void {
		$this->assertText( "['token'] => '[redacted]'", "['token'] => 'abc'" );
	}

	public function test_json_web_token_is_masked(): void {
		$this->assertText(
			'jwt [redacted] done',
			'jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl done'
		);
	}

	public function test_pem_private_key_block_is_masked_across_lines(): void {
		$this->assertText(
			"before\n[redacted]\nafter",
			"before\n-----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEA\nabc+/==\n-----END RSA PRIVATE KEY-----\nafter"
		);
	}

	public function test_unterminated_pem_block_is_masked_to_its_end(): void {
		$this->assertText( "x\n[redacted]", "x\n-----BEGIN PRIVATE KEY-----\nMIIEvQIBAD" );
	}

	public function test_public_pem_blocks_are_not_masked(): void {
		$public = "-----BEGIN PUBLIC KEY-----\nabc\n-----END PUBLIC KEY-----";

		$this->assertText( $public, $public );
	}

	public function test_github_tokens_are_masked(): void {
		$this->assertText( 'a [redacted] b', 'a ghp_' . str_repeat( 'A1', 18 ) . ' b' );
		$this->assertText( '[redacted]', 'gho_' . str_repeat( 'B2', 18 ) );
		$this->assertText( '[redacted]', 'ghs_' . str_repeat( 'C3', 18 ) );
		$this->assertText( '[redacted]', 'github_pat_11ABCDEFG0_abcdefghijklmnop' );
	}

	public function test_aws_access_key_ids_are_masked(): void {
		$this->assertText( 'id [redacted]', 'id AKIAIOSFODNN7EXAMPLE' );
		$this->assertText( '[redacted]', 'ASIAIOSFODNN7EXAMPLE' );
	}

	public function test_slack_tokens_are_masked(): void {
		$this->assertText( '[redacted]', 'xoxb-1234567890-abcdefghijk' );
		$this->assertText( '[redacted]', 'xoxp-1234567890-abcdefghijk' );
	}

	public function test_stripe_keys_are_masked(): void {
		$this->assertText( '[redacted]', 'sk_live_' . str_repeat( 'a1', 12 ) );
		$this->assertText( '[redacted]', 'rk_live_' . str_repeat( 'b2', 12 ) );
		$this->assertText( '[redacted]', 'sk_test_' . str_repeat( 'c3', 12 ) );
	}

	public function test_google_api_key_is_masked(): void {
		$this->assertText( '[redacted]', 'AIza' . str_repeat( 'x', 35 ) );
	}

	public function test_application_password_in_the_compact_form_is_masked(): void {
		$this->assertText( 'pw [redacted]', 'pw abCD1234efGH5678ijKL9012' );
	}

	public function test_application_password_in_the_grouped_form_is_masked(): void {
		$this->assertText( '[redacted]', 'AbCd 1234 EfGh 5678 IjKl 9012' );
	}

	public function test_sixty_four_character_hex_digest_is_masked(): void {
		$this->assertText( 'hash [redacted]', 'hash ' . hash( 'sha256', 'x' ) );
	}

	public function test_long_base64_secret_with_digits_is_masked(): void {
		$this->assertText( '[redacted]', 'Zm9vYmFyYmF6cXV4MTIzNDU2Nzg5MGFiY2RlZmdoaWo=' );
	}

	public function test_file_path_is_not_masked(): void {
		$this->assertText( 'includes/Abilities/GetDiagnostics.php', 'includes/Abilities/GetDiagnostics.php' );
	}

	public function test_long_hyphenated_slug_of_letters_only_is_not_masked(): void {
		$slug = 'this-is-a-very-long-hyphenated-slug-of-letters-only-and-long';

		$this->assertText( $slug, $slug );
	}

	public function test_email_addresses_become_an_email_marker(): void {
		$this->assertText( 'mail [email] now', 'mail admin@example.com now' );
	}

	public function test_wordpress_salt_constants_are_masked(): void {
		$this->assertText(
			"define( 'AUTH_KEY', '[redacted]' );",
			"define( 'AUTH_KEY', 'put your unique phrase here' );"
		);
	}

	public function test_wordpress_database_password_constant_is_masked(): void {
		$this->assertText( "define( 'DB_PASSWORD', '[redacted]' );", "define( 'DB_PASSWORD', 'dbsecret' );" );
	}

	public function test_ordinary_wordpress_constants_are_not_masked(): void {
		$this->assertText( "define( 'WP_DEBUG', true );", "define( 'WP_DEBUG', true );" );
	}

	public function test_ordinary_text_is_unchanged(): void {
		$line = 'Call to undefined function foo() in /var/www/x.php on line 3';

		$this->assertText( $line, $line );
	}

	public function test_invalid_utf8_is_replaced_and_valid_characters_are_kept(): void {
		$result = Redactor::text( "caf\xC3\xA9 \xFF token=abc \xC3\x28" );

		$this->assertSame( 1, preg_match( '//u', $result ), 'The result must be valid UTF-8.' );
		$this->assertStringContainsString( 'café', $result );
		$this->assertStringContainsString( 'token=[redacted]', $result );
		$this->assertStringNotContainsString( 'abc', $result );
	}

	public function test_one_megabyte_of_letters_is_handled_quickly(): void {
		$input = str_repeat( 'a', 1048576 );

		$start  = microtime( true );
		$result = Redactor::text( $input );

		$this->assertLessThan( 1.0, microtime( true ) - $start );
		$this->assertSame( $input, $result );
	}

	public function test_two_hundred_kilobytes_of_equals_and_slashes_is_handled_quickly(): void {
		$input = str_repeat( '=/', 102400 );

		$start = microtime( true );
		Redactor::text( $input );

		$this->assertLessThan( 1.0, microtime( true ) - $start );
	}

	public function test_repeated_markers_and_separators_are_handled_quickly(): void {
		$inputs = array(
			str_repeat( '-----BEGIN PRIVATE KEY-----', 40000 ),
			str_repeat( 'a.', 300000 ),
			str_repeat( 'x://', 100000 ),
			str_repeat( 'a=', 200000 ),
			str_repeat( 'password ', 100000 ),
		);

		foreach ( $inputs as $input ) {
			$start = microtime( true );
			Redactor::text( $input );

			$this->assertLessThan( 1.0, microtime( true ) - $start );
		}
	}

	public function test_a_failed_regular_expression_masks_the_whole_string(): void {
		$previous = ini_get( 'pcre.backtrack_limit' );
		$jit      = ini_get( 'pcre.jit' );
		ini_set( 'pcre.jit', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Forces PCRE to honour the limit below for this test only.
		ini_set( 'pcre.backtrack_limit', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Simulates a regex failure. Restored in finally.

		try {
			$result = Redactor::text( 'a harmless line with token=abc and more words to scan' );
		} finally {
			ini_set( 'pcre.backtrack_limit', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the value read above.
			ini_set( 'pcre.jit', (string) $jit ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the value read above.
		}

		$this->assertSame( self::MASK, $result, 'A regex failure must fail closed, never return the original text.' );
	}

	public function test_sensitive_key_names_are_recognised(): void {
		$keys = array(
			'password',
			'PASSWORD',
			'user_pass',
			'db_password',
			'passwd',
			'pwd',
			'clientSecret',
			'secret_key',
			'x-api-key',
			'api_key',
			'apiKey',
			'apikey',
			'auth_key',
			'AUTH_SALT',
			'Authorization',
			'auth_token',
			'access_token',
			'credential',
			'credentials',
			'Set-Cookie',
			'session_id',
			'nonce',
			'signature',
			'private',
			'key',
			'key_count',
			'content_hash',
			'keys',
		);

		foreach ( $keys as $key ) {
			$this->assertTrue( Redactor::is_sensitive_key( $key ), "$key must be sensitive." );
		}
	}

	public function test_ordinary_key_names_are_not_sensitive(): void {
		$keys = array(
			'keyword',
			'monkey',
			'turkey',
			'author',
			'authorize',
			'post_title',
			'status',
			'count',
			'passage',
			'compass',
			'hostname',
			'wp_debug_log',
			'memory_limit',
			'',
		);

		foreach ( $keys as $key ) {
			$this->assertFalse( Redactor::is_sensitive_key( $key ), "$key must not be sensitive." );
		}
	}

	public function test_value_masks_values_under_sensitive_keys_whatever_their_type(): void {
		$value = array(
			'password' => 123,
			'token'    => null,
			'secret'   => array( 'a' => 1 ),
			'title'    => 'Hello',
		);

		$this->assertSame(
			array(
				'password' => self::MASK,
				'token'    => self::MASK,
				'secret'   => self::MASK,
				'title'    => 'Hello',
			),
			Redactor::value( $value )
		);
	}

	public function test_value_redacts_strings_at_any_depth(): void {
		$value = array(
			'items' => array(
				array( 'note' => 'Authorization: Basic abc' ),
			),
		);

		$this->assertSame(
			array( 'items' => array( array( 'note' => 'Authorization: [redacted]' ) ) ),
			Redactor::value( $value )
		);
	}

	public function test_value_passes_scalars_through(): void {
		$this->assertSame( 1, Redactor::value( 1 ) );
		$this->assertSame( 2.5, Redactor::value( 2.5 ) );
		$this->assertTrue( Redactor::value( true ) );
		$this->assertFalse( Redactor::value( false ) );
		$this->assertNull( Redactor::value( null ) );
	}

	public function test_value_casts_objects_to_arrays_and_redacts_them(): void {
		$object = (object) array(
			'name'    => 'site',
			'api_key' => 'abc',
		);

		$this->assertSame(
			array(
				'name'    => 'site',
				'api_key' => self::MASK,
			),
			Redactor::value( $object )
		);
	}

	public function test_value_masks_everything_beyond_the_depth_limit(): void {
		$value = 'leaf';
		for ( $i = 0; $i < 25; $i++ ) {
			$value = array( $value );
		}

		$node  = Redactor::value( $value );
		$depth = 0;
		while ( is_array( $node ) && $depth < 25 ) {
			$node = $node[0];
			++$depth;
		}

		$this->assertSame( self::MASK, $node );
	}

	public function test_value_masks_a_resource_instead_of_failing(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Opens an in-memory test stream, not a file on disk.
		$handle = fopen( 'php://memory', 'r' );

		try {
			$this->assertSame( self::MASK, Redactor::value( $handle ) );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the in-memory test stream opened above.
		}
	}

	/**
	 * Asserts that a redacted result is valid UTF-8 and can be encoded as JSON, which the tool output needs.
	 *
	 * @param string $result Redacted text.
	 */
	private function assertEncodable( string $result ): void {
		$this->assertSame( 1, preg_match( '//u', $result ), 'The redacted text must be valid UTF-8.' );
		$this->assertNotFalse( json_encode( $result ), 'The redacted text must encode as JSON.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The check is the raw encoder's own result.
	}

	public function test_a_long_bare_value_is_masked_whole_and_the_result_stays_valid_utf8(): void {
		$result = Redactor::text( 'password=' . str_repeat( 'a', 1023 ) . "\u{e9} tail" );

		$this->assertSame( 'password=[redacted] tail', $result );
		$this->assertEncodable( $result );
	}

	public function test_a_bare_value_of_any_length_leaks_nothing_past_the_first_kilobyte(): void {
		$result = Redactor::text( 'password=' . str_repeat( 'A', 2000 ) );

		$this->assertSame( 'password=[redacted]', $result );
		$this->assertStringNotContainsString( 'AAAA', $result );
	}

	public function test_a_double_quoted_value_longer_than_a_kilobyte_is_masked(): void {
		$result = Redactor::text( 'password="' . str_repeat( 'b', 1500 ) . '"' );

		$this->assertSame( 'password="[redacted]"', $result );
		$this->assertStringNotContainsString( 'bbbb', $result );
	}

	public function test_a_single_quoted_value_longer_than_a_kilobyte_is_masked(): void {
		$result = Redactor::text( "password='" . str_repeat( 'c', 1500 ) . "'" );

		$this->assertSame( "password='[redacted]'", $result );
		$this->assertStringNotContainsString( 'cccc', $result );
	}

	public function test_an_escaped_double_quote_inside_a_quoted_value_does_not_end_it(): void {
		$result = Redactor::text( 'password="hun\\"ter2x"' );

		$this->assertSame( 'password="[redacted]"', $result );
		$this->assertStringNotContainsString( 'ter2x', $result );
	}

	public function test_an_escaped_single_quote_inside_a_quoted_value_does_not_end_it(): void {
		$result = Redactor::text( "password='it\\'s-hun7er'" );

		$this->assertSame( "password='[redacted]'", $result );
		$this->assertStringNotContainsString( 'hun7er', $result );
	}

	public function test_database_access_denied_user_and_host_are_masked(): void {
		$this->assertText(
			"Access denied for user '[redacted]'@'[redacted]' (using password: [redacted])",
			"Access denied for user 'wp_dbuser'@'db-prod-7.internal' (using password: YES)"
		);
	}

	public function test_database_unknown_server_host_is_masked(): void {
		$this->assertText( "Unknown MySQL server host '[redacted]' (-2)", "Unknown MySQL server host 'db-prod-7.internal' (-2)" );
	}

	public function test_database_getaddrinfo_host_is_masked(): void {
		$this->assertText( 'getaddrinfo for [redacted] failed', 'getaddrinfo for db-prod-7.internal.example.net failed' );
	}

	public function test_database_cant_connect_host_and_port_are_masked(): void {
		$this->assertText( "Can't connect to MySQL server on '[redacted]' (111)", "Can't connect to MySQL server on 'db.internal:3306' (111)" );
	}

	public function test_database_sqlstate_with_a_getaddrinfo_host_is_masked(): void {
		$this->assertText(
			'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for [redacted] failed: Name or service not known',
			'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for db.internal failed: Name or service not known'
		);
	}

	public function test_database_getaddrinfo_failed_with_a_dotted_host_is_masked(): void {
		$this->assertText(
			'php_network_getaddresses: getaddrinfo failed: [redacted]',
			'php_network_getaddresses: getaddrinfo failed: db-prod-7.internal'
		);
	}

	public function test_database_connection_messages_without_a_host_are_kept(): void {
		$this->assertText( 'SQLSTATE[HY000] [2002] Connection refused', 'SQLSTATE[HY000] [2002] Connection refused' );
		$this->assertText( 'getaddrinfo failed: Name or service not known', 'getaddrinfo failed: Name or service not known' );
	}

	public function test_keys_beginning_with_underscores_are_sensitive(): void {
		$this->assertText( '_password=[redacted]', '_password=hunter2x' );
		$this->assertText( '_token=[redacted]', '_token=abc123' );
		$this->assertText( '_wpnonce=[redacted]', '_wpnonce=abc123' );
		$this->assertText( '_ajax_nonce: [redacted]', '_ajax_nonce: abc123' );
		$this->assertText( '__secret=[redacted]', '__secret=s3cr3t' );
	}

	public function test_additional_sensitive_key_words_mask_their_values(): void {
		$words = array( 'pw', 'pswd', 'passphrase', 'sig', 'sas', 'sid', 'sessid', 'phpsessid', 'dsn', 'connstr', 'conn_str', 'connection_string', 'jwt', 'bearer', 'otp', 'totp', 'mfa', 'recovery', 'license', 'licence', 'passwords', 'tokens', 'secrets', 'keys', 'credentials', 'wpnonce' );

		foreach ( $words as $word ) {
			$this->assertText( "$word=[redacted]", "$word=Zz9value" );
		}
	}

	public function test_sensitive_cookie_names_mask_the_whole_value(): void {
		$this->assertText( 'wordpress_logged_in_9f8e=[redacted]; path=/', 'wordpress_logged_in_9f8e=admin%7C1700000000%7Cabc; path=/' );
		$this->assertText( 'wordpress_sec_1a=[redacted]', 'wordpress_sec_1a=admin|1|x' );
		$this->assertText( 'wp-settings-1=[redacted]', 'wp-settings-1=libraryContent=browse' );
		$this->assertText( 'wordpress_test_cookie=[redacted]', 'wordpress_test_cookie=WP+Cookie+check' );
	}

	public function test_ordinary_key_words_that_only_look_similar_are_kept(): void {
		$this->assertText( 'keyword=abc', 'keyword=abc' );
		$this->assertText( 'monkey=banana', 'monkey=banana' );
		$this->assertText( 'author=jane', 'author=jane' );
	}

	public function test_a_basic_credential_in_an_array_dump_is_masked(): void {
		$this->assertText( '[HTTP_AUTHORIZATION] => [redacted]', '[HTTP_AUTHORIZATION] => Basic YWRtaW46cGFzcw==' );
	}

	public function test_bearer_negotiate_and_digest_credentials_are_masked_after_any_separator(): void {
		$this->assertText( 'header: [redacted]', 'header: Basic YWRtaW46cGFzcw==' );
		$this->assertText( 'auth=[redacted]', 'auth=Bearer tok3nValue1' );
		$this->assertText( '[redacted]', 'Negotiate YIIBgwYGKwYBBQUCoIIBdzCCAXOgDTALBgkqhkiG9w0BAQ==' );
		$this->assertText( '[redacted]', 'Digest username="bob", realm="x", response="abc123"' );
	}

	public function test_an_authentication_word_followed_by_plain_words_is_kept(): void {
		$this->assertText( 'Basic Authentication required', 'Basic Authentication required' );
	}

	public function test_url_userinfo_with_an_at_sign_in_the_password_is_masked_to_the_last_at(): void {
		$this->assertText( 'postgres://[redacted]@host/db', 'postgres://u:S3cr@tPass@host/db' );
	}

	public function test_url_userinfo_with_query_and_fragment_characters_is_masked(): void {
		$this->assertText( 'mysql://[redacted]@host/db', 'mysql://u:S3c?ret#Pass@host/db' );
	}

	public function test_an_email_address_in_a_url_path_is_not_taken_for_userinfo(): void {
		$this->assertText( 'https://example.com/users/[email]', 'https://example.com/users/bob@example.com' );
	}

	public function test_an_at_sign_in_a_query_string_after_the_host_is_not_taken_for_userinfo(): void {
		$this->assertText( 'https://example.com/?next=[email]', 'https://example.com/?next=bob@x.test' );
	}

	public function test_bracketed_values_under_sensitive_keys_are_masked_whole(): void {
		$this->assertText( 'auth_token: [redacted]', 'auth_token: [x]' );
		$this->assertText( '"tokens": [redacted]', '"tokens": ["a","b"]' );
		$this->assertText( "'secret' => [redacted]", "'secret' => array( 'a', 'b' )" );
		$this->assertText( 'token=[redacted]', 'token=(x)' );
		$this->assertText( 'token=[redacted]', 'token={x}' );
	}

	public function test_a_serialized_sensitive_pair_has_its_value_masked(): void {
		$this->assertText( 's:8:"password";s:10:"[redacted]";', 's:8:"password";s:10:"Hunter2xyz";' );
	}

	public function test_a_serialized_ordinary_pair_is_kept(): void {
		$this->assertText( 's:4:"name";s:5:"Alice";', 's:4:"name";s:5:"Alice";' );
	}

	public function test_phpass_bcrypt_wordpress_and_argon2_hashes_are_masked(): void {
		$this->assertText( '[redacted]', '$P$' . str_repeat( 'B', 31 ) );
		$this->assertText( '[redacted]', '$H$' . str_repeat( 'C', 31 ) );
		$this->assertText( '[redacted]', '$2y$10$abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJKLMNOPQ' );
		$this->assertText( '[redacted]', '$wp$2y$10$abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJKLMNOPQ' );
		$this->assertText( '[redacted]', '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$RdescudvJCsgt3ub+b+dWRWJTmaaJObG' );
		$this->assertText( '[redacted]', '$6$rounds$abcdefABCDEF0123' );
	}

	public function test_a_thirty_two_character_mixed_string_is_masked(): void {
		$this->assertText( '[redacted]', 'd41d8cd98f00b204e9800998ecf8427e' );
		$this->assertText( '[redacted]', 'a1' . str_repeat( 'b', 30 ) );
	}

	public function test_a_thirty_one_character_mixed_string_is_kept(): void {
		$this->assertText( 'abcdefghijklmnopqrstuvwxyz12345', 'abcdefghijklmnopqrstuvwxyz12345' );
	}

	public function test_prefixed_vendor_tokens_are_masked_whole(): void {
		$this->assertText( '[redacted]', 'glpat-abcdefghij0123456789' );
		$this->assertText( '[redacted]', 'whsec_abcdefghijklmnopqrstuvwx0123' );
		$this->assertText( '[redacted]', 'SK0123456789abcdef0123456789abcdef' );
		$this->assertText( '[redacted]', 'AC0123456789abcdef0123456789abcdef' );
		$this->assertText( '[redacted]', 'key-0123456789abcdef0123456789abcdef' );
		$this->assertText( '[redacted]', 'SG.abcdefghij1234.ABCDEFGHIJ0123456789abcd' );
		$this->assertText( '[redacted]', 'npm_abcdefghijklmnopqrstuvwxyz0123456789' );
		$this->assertText( '[redacted]', 'hf_abcdefghijklmnopqrstuvwxyz0123456' );
		$this->assertText( '[redacted]', 'sk-proj-abcdefghijklmnopqrstuvwxyz0123' );
		$this->assertText( '[redacted]', 'sk-ant-api03-abcdefghijklmnopqrstuv' );
	}

	public function test_a_uuid_and_a_css_class_list_are_kept(): void {
		$this->assertText( '550e8400-e29b-41d4-a716-446655440000', '550e8400-e29b-41d4-a716-446655440000' );
		$this->assertText(
			'class="wp-block-group has-text-color has-link-color col-md-6 col-lg-4"',
			'class="wp-block-group has-text-color has-link-color col-md-6 col-lg-4"'
		);
	}

	public function test_a_path_a_hook_name_a_version_and_an_undefined_key_message_are_kept(): void {
		$this->assertText( '/var/www/html/wp-content/plugins/steadhand/includes/Abilities/GetDiagnostics.php', '/var/www/html/wp-content/plugins/steadhand/includes/Abilities/GetDiagnostics.php' );
		$this->assertText( 'Hook my_token_refresh_hook fired', 'Hook my_token_refresh_hook fired' );
		$this->assertText( 'Version 6.9.1 of WordPress', 'Version 6.9.1 of WordPress' );
		$this->assertText( 'Undefined array key "token"', 'Undefined array key "token"' );
	}

	public function test_application_passwords_with_dashes_or_dots_are_masked(): void {
		$this->assertText( '[redacted]', 'abcd-1234-ijkl-mnop-qrst-uvwx' );
		$this->assertText( '[redacted]', 'abcd.1234.ijkl.mnop.qrst.uvwx' );
	}

	public function test_a_date_and_time_are_not_taken_for_an_application_password(): void {
		$this->assertText( '2026-11-22 10:00:00', '2026-11-22 10:00:00' );
	}

	public function test_a_define_value_with_the_other_quote_is_masked(): void {
		$this->assertText( 'define( \'AUTH_KEY\', "[redacted]" );', 'define( \'AUTH_KEY\', "it\'s a secret" );' );
	}

	public function test_a_define_value_with_escaped_quotes_is_masked(): void {
		$this->assertText( "define('DB_PASSWORD', '[redacted]' );", "define('DB_PASSWORD', 'pa\\'ss' );" );
	}

	public function test_a_define_of_an_ordinary_constant_is_kept(): void {
		$this->assertText( "define('WP_MEMORY_LIMIT', '256M');", "define('WP_MEMORY_LIMIT', '256M');" );
	}

	public function test_luhn_valid_card_numbers_are_masked_however_they_are_separated(): void {
		$this->assertText( 'card [card] on file', 'card 4111 1111 1111 1111 on file' );
		$this->assertText( '[card]', '4111-1111-1111-1111' );
		$this->assertText( '[card]', '4111111111111111' );
	}

	public function test_a_sixteen_digit_number_that_fails_luhn_is_kept(): void {
		$this->assertText( '4111111111111112', '4111111111111112' );
	}

	public function test_timestamps_line_numbers_and_ids_are_kept(): void {
		$this->assertText( 'at 1700000000 on line 1234', 'at 1700000000 on line 1234' );
		$this->assertText( 'ms 1732233600003', 'ms 1732233600003' );
		$this->assertText( 'id 123456789012', 'id 123456789012' );
	}

	public function test_punycode_and_utf8_email_domains_are_masked(): void {
		$this->assertText( 'mail [email] now', 'mail jane@xn--bcher-kva.example now' );
		$this->assertText( 'Contact [email] today', "Contact jos\u{e9}@b\u{fc}cher.de today" );
	}

	public function test_control_characters_and_ansi_sequences_are_removed(): void {
		$this->assertText( 'okdone', "ok\x07\x1b[2Jdone\x00" );
		$this->assertText( "a\tb\nc", "a\tb\nc" );
		$this->assertText( 'x31my', "x\u{9b}31my" );
	}

	/**
	 * Pathological inputs, each 1 MB: runs of one character or token that the rules scan for.
	 *
	 * @return array<string, string>
	 */
	public static function pathological_inputs(): array {
		$size = 1048576;

		return array(
			'equals'       => str_repeat( '=', $size ),
			'slash'        => str_repeat( '/', $size ),
			'colon'        => str_repeat( ':', $size ),
			'at'           => str_repeat( '@', $size ),
			'dollar'       => str_repeat( '$', $size ),
			'digits'       => str_repeat( '1', $size ),
			'jwt_prefix'   => str_repeat( 'eyJa.', (int) ( $size / 5 ) ),
			'key_equals'   => str_repeat( 'key=', (int) ( $size / 4 ) ),
			'quotes'       => str_repeat( '"', $size ),
			'basic'        => str_repeat( 'Basic ', (int) ( $size / 6 ) ),
			'serialized'   => str_repeat( 's:1:"', (int) ( $size / 6 ) ),
			'define'       => str_repeat( 'define(', (int) ( $size / 7 ) ),
			'userinfo'     => 'http://' . str_repeat( 'a:', (int) ( $size / 2 ) ) . '@',
			'at_in_scheme' => 'https://' . str_repeat( 'a@', (int) ( $size / 2 ) ),
		);
	}

	/**
	 * Every pathological input finishes in under three seconds, with the JIT on and with it off.
	 */
	public function test_pathological_inputs_finish_quickly_with_and_without_pcre_jit(): void {
		$jit = ini_get( 'pcre.jit' );

		try {
			foreach ( array( '1', '0' ) as $setting ) {
				ini_set( 'pcre.jit', $setting ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Test only: the guard must hold with the JIT on and off; restored in finally.

				foreach ( self::pathological_inputs() as $name => $input ) {
					$started = microtime( true );
					$result  = Redactor::text( $input );
					$elapsed = microtime( true ) - $started;

					$this->assertLessThan( 3.0, $elapsed, "The $name input took $elapsed seconds with pcre.jit=$setting." );
					$this->assertNotSame( '', $result, 'A pathological input must not disappear silently.' );
					$this->assertSame( 1, preg_match( '//u', $result ), "The $name result must be valid UTF-8." );
				}
			}
		} finally {
			ini_set( 'pcre.jit', (string) $jit ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the value read above.
		}
	}

	public function test_a_rule_that_cuts_a_multibyte_character_leaves_valid_utf8(): void {
		// A host of 200 characters, which is 400 bytes. It is masked whole, and the output stays valid UTF-8.
		$result = Redactor::text( 'getaddrinfo for ' . str_repeat( "\u{e9}", 200 ) . ' failed' );

		$this->assertSame( 'getaddrinfo for [redacted] failed', $result );
		$this->assertEncodable( $result );
	}

	public function test_escaped_quoted_key_and_value_are_masked(): void {
		$this->assertText( '{\"password\":\"[redacted]\"}', '{\"password\":\"hunter2secret\"}' );
		$this->assertText( '{\"api_key\": \"[redacted]\"}', '{\"api_key\": \"abc\"}' );
	}

	public function test_doubly_escaped_quoted_key_and_value_are_masked(): void {
		$this->assertText( '\\\\\\"password\\\\\\":\\\\\\"[redacted]\\\\\\"', '\\\\\\"password\\\\\\":\\\\\\"x\\\\\\"' );
	}

	public function test_escaped_quoted_value_under_a_plain_key_is_masked_to_its_closing_quote(): void {
		$this->assertText( 'password=\"[redacted]\"', 'password=\"hunter2\"' );
		$this->assertText( 'x=1 password=\"[redacted]\" y=2', 'x=1 password=\"hunter2\" y=2' );
	}

	public function test_an_unterminated_quoted_value_is_masked_to_the_end_of_its_line(): void {
		$this->assertText( 'password="[redacted]', 'password="hunter2' );
		$this->assertText( '{\"password\":\"[redacted]', '{\"password\":\"hunter2' );
		$this->assertText( "password='[redacted]\nnext line", "password='hunter2\nnext line" );
	}

	public function test_an_unterminated_double_quoted_value_with_a_backslash_quote_is_masked_to_its_line_end(): void {
		$this->assertText( 'password="[redacted]', 'password="hun\"ter2' );
	}

	public function test_a_letters_only_basic_bearer_or_negotiate_token_is_masked(): void {
		$this->assertText( 'got [redacted] here', 'got Basic dXNlcjpTZWNyZXQ here' );
		$this->assertText( 'got [redacted] here', 'got Bearer dXNlcjpTZWNyZXQ here' );
		$this->assertText( 'got [redacted] here', 'got Negotiate dXNlcjpTZWNyZXQ here' );
	}

	public function test_a_scheme_word_followed_by_plain_lower_case_words_or_a_short_token_is_kept(): void {
		$this->assertText( 'Basic authentication failed', 'Basic authentication failed' );
		$this->assertText( 'Bearer tokenvalue here', 'Bearer tokenvalue here' );
		$this->assertText( 'Basic AbCdEfG here', 'Basic AbCdEfG here' );
	}

	public function test_unquoted_value_runs_past_a_comma_semicolon_or_parenthesis_not_followed_by_space(): void {
		$this->assertText( 'password=[redacted]', 'password=ab,cd' );
		$this->assertText( 'pwd=[redacted]', 'pwd=ab;cd' );
		$this->assertText( 'secret=[redacted]', 'secret=a)b' );
		$this->assertText( 'token: [redacted]', 'token: abc,def' );
	}

	public function test_a_key_value_pair_after_a_comma_with_no_space_is_masked_too(): void {
		$this->assertText( 'password=[redacted]', 'password=abc,user=bob' );
		$this->assertText( 'password=[redacted]', 'password=abc,x=1,y=2' );
	}

	public function test_a_key_longer_than_64_characters_is_read_and_its_value_masked(): void {
		$this->assertText( str_repeat( 'a', 70 ) . '_password=[redacted]', str_repeat( 'a', 70 ) . '_password=secret' );
	}

	public function test_a_run_of_key_characters_longer_than_255_is_treated_as_sensitive(): void {
		$this->assertText( str_repeat( 'a', 300 ) . '=[redacted]', str_repeat( 'a', 300 ) . '=hunter2x' );
		$this->assertText( str_repeat( 'a.', 150 ) . '=[redacted]', str_repeat( 'a.', 150 ) . '=hunter2x' );
	}

	public function test_a_key_that_starts_with_a_digit_is_read(): void {
		$this->assertText( '2fa_secret=[redacted]', '2fa_secret=abc' );
		$this->assertText( '1password_token: [redacted]', '1password_token: x' );
	}

	public function test_a_number_before_a_separator_is_never_a_sensitive_key(): void {
		$this->assertText( 'time=12:30:45', 'time=12:30:45' );
		$this->assertText( '12:30:45 x=1', '12:30:45 x=1' );
		$this->assertText( 'host:8080', 'host:8080' );
		$this->assertText( '2026-12-03T10:00:00Z', '2026-12-03T10:00:00Z' );
		$this->assertText( '2001:db8::1', '2001:db8::1' );
		$this->assertText( 'ratio 3/4 and 1234=abc', 'ratio 3/4 and 1234=abc' );
		$this->assertText( '2024=ok', '2024=ok' );
		$this->assertFalse( Redactor::is_sensitive_key( '1234' ) );
	}

	public function test_compound_key_names_without_a_separator_are_masked(): void {
		$keys = array( 'passcode', 'authkey', 'accesskey', 'privkey', 'privatekey', 'secretkey', 'apisecret', 'authtoken', 'accesstoken', 'my_plugin_passcode' );

		foreach ( $keys as $key ) {
			$this->assertText( "$key=[redacted]", "$key=hunter2x" );
			$this->assertTrue( Redactor::is_sensitive_key( $key ), "$key must be sensitive." );
		}
	}

	public function test_compound_key_names_that_only_look_similar_are_not_sensitive(): void {
		$this->assertFalse( Redactor::is_sensitive_key( 'accessibility' ) );
		$this->assertFalse( Redactor::is_sensitive_key( 'keyboard' ) );
		$this->assertFalse( Redactor::is_sensitive_key( 'privateer' ) );
		$this->assertText( 'accessibility=on keyboard=us', 'accessibility=on keyboard=us' );
	}

	public function test_value_masks_compound_key_names(): void {
		$this->assertSame(
			array(
				'privatekey' => self::MASK,
				'title'      => 'Hello',
			),
			Redactor::value(
				array(
					'privatekey' => 'x',
					'title'      => 'Hello',
				)
			)
		);
	}

	public function test_database_account_in_double_quotes_or_backticks_is_masked(): void {
		$this->assertText( 'Access denied for user "[redacted]"@"[redacted]"', 'Access denied for user "wp_user"@"db.internal"' );
		$this->assertText( 'Access denied for user `[redacted]`@`[redacted]`', 'Access denied for user `wp_user`@`db.internal`' );
	}

	public function test_database_account_with_no_quotes_or_mixed_quotes_is_masked(): void {
		$this->assertText( 'Access denied for user [redacted]@[redacted]', 'Access denied for user wp_user@db.internal' );
		$this->assertText( 'Access denied for user [redacted]@[redacted]', 'Access denied for user wp_user@localhost' );
		$this->assertText( "Access denied for user '[redacted]'@[redacted]", "Access denied for user 'wp_user'@db.internal" );
	}

	public function test_ordinary_text_around_the_new_rules_is_kept(): void {
		$this->assertText( 'url=https://example.com/a,b', 'url=https://example.com/a,b' );
		$this->assertText( 'title: value, other: thing', 'title: value, other: thing' );
		$this->assertText( 'key: [redacted], other: thing', 'key: value, other: thing' );
		$this->assertText( 'author=Jane; editor=Bob', 'author=Jane; editor=Bob' );
		$this->assertText( '{"color":"red","margin":"0 auto"}', '{"color":"red","margin":"0 auto"}' );
		$this->assertText( 'user=bob', 'user=bob' );
	}

	public function test_a_double_quoted_key_after_a_literal_backslash_letter_is_masked(): void {
		$this->assertText( 'line1\n\"password\":\"[redacted]\"', 'line1\n\"password\":\"hunter2\"' );
		$this->assertText( 'x\t\"password\": \"[redacted]\"', 'x\t\"password\": \"hunter2\"' );
	}

	public function test_an_escaped_quote_with_a_deeper_backslash_run_does_not_end_an_escaped_value(): void {
		$b     = '\\';
		$input = '{' . $b . '"password' . $b . '":' . $b . '"ab' . str_repeat( $b, 3 ) . '"cd efgh' . $b . '"}';

		$this->assertText( '{' . $b . '"password' . $b . '":' . $b . '"[redacted]' . $b . '"}', $input );
	}

	public function test_an_escaped_quote_at_depth_three_is_read_to_its_own_closer(): void {
		$b   = '\\';
		$key = str_repeat( $b, 3 ) . '"';

		$input    = $key . 'password' . $key . ':' . $key . 'ab' . str_repeat( $b, 7 ) . '"cd' . str_repeat( $b, 3 ) . '"';
		$expected = $key . 'password' . $key . ':' . $key . '[redacted]' . str_repeat( $b, 3 ) . '"';

		$this->assertText( $expected, $input );
	}

	public function test_an_escaped_value_ending_in_an_escaped_backslash_is_masked_to_the_end_of_its_line(): void {
		$b = '\\';

		$this->assertText( 'password=' . $b . '"[redacted]' . "\nnext", 'password=' . $b . '"abc' . str_repeat( $b, 2 ) . "\nnext" );
	}

	public function test_a_letters_only_token_with_an_upper_case_letter_after_the_first_is_masked(): void {
		$this->assertText( 'x [redacted] y', 'x Basic YWRtaW5QYXNz y' );
		$this->assertText( 'x [redacted] y', 'x Bearer ABCDefgh y' );
		$this->assertText( 'x [redacted] y', 'x Negotiate ABCDEFGH y' );
	}

	public function test_plain_words_after_basic_bearer_or_negotiate_are_kept(): void {
		$this->assertText( 'Basic Realm required', 'Basic Realm required' );
		$this->assertText( 'Bearer authentication', 'Bearer authentication' );
		$this->assertText( 'Negotiate authentication failed', 'Negotiate authentication failed' );
	}

	public function test_a_run_of_more_than_255_key_characters_after_a_dot_or_dash_is_masked(): void {
		$run = str_repeat( 'a', 300 );

		$this->assertText( '.' . $run . '=[redacted]', '.' . $run . '=secret9' );
		$this->assertText( '-' . $run . '=[redacted]', '-' . $run . '=secret9' );
		$this->assertText( '(.' . $run . ': [redacted]', '(.' . $run . ': secret9' );
		$this->assertText( 'x-' . $run . '=[redacted]', 'x-' . $run . '=secret9' );
	}

	public function test_a_long_run_of_key_characters_with_no_separator_is_kept(): void {
		$run = str_repeat( 'a', 300 );

		$this->assertText( '.' . $run . ' is text', '.' . $run . ' is text' );
	}

	public function test_a_session_cookie_name_after_a_long_dotted_prefix_is_masked(): void {
		$prefix = 'x.' . str_repeat( 'a', 60 ) . '.';

		$this->assertText( $prefix . 'wordpress_logged_in_abc=[redacted]', $prefix . 'wordpress_logged_in_abc=admin|1700000000' );
		$this->assertTrue( Redactor::is_sensitive_key( 'x.wordpress_sec_1' ) );
		$this->assertTrue( Redactor::is_sensitive_key( 'a-wp-settings-1' ) );
	}

	public function test_database_account_with_spaces_or_at_signs_inside_quotes_is_masked(): void {
		$this->assertText( "Access denied for user '[redacted]'@'[redacted]' (using password: [redacted])", "Access denied for user 'my user'@'localhost' (using password: YES)" );
		$this->assertText( "for user '[redacted]'@'[redacted]'", "for user 'a@b'@'10.0.0.5'" );
		$this->assertText( "for user '[redacted]'@'[redacted]'", "for user 'john@example.com'@'10.0.0.5'" );
		$this->assertText( "for user '[redacted]'@'[redacted]'", "for user 'wp\"x'@'localhost'" );
		$this->assertText( "for user '[redacted]'@'[redacted]'", "for user 'wp'@'my host'" );
	}

	public function test_database_account_in_mixed_quote_styles_is_masked(): void {
		$this->assertText( 'for user "[redacted]"@\'[redacted]\'', 'for user "wp_user"@\'db.internal\'' );
		$this->assertText( 'for user \'[redacted]\'@[redacted]', 'for user \'wp_user\'@db.internal' );
		$this->assertText( 'for user [redacted]@\'[redacted]\'', 'for user wp_user@\'db.internal\'' );
		$this->assertText( 'for user `[redacted]`@"[redacted]"', 'for user `wp`@"db"' );
	}

	public function test_a_quoted_or_bracketed_value_glued_after_a_comma_is_masked_with_the_pair(): void {
		$this->assertText( 'password=[redacted]', 'password=abc,token="secret value"' );
		$this->assertText( 'password=[redacted]', "password=abc,token='secret value'" );
		$this->assertText( 'password=[redacted]', 'password=abc,token=[secret value]' );
		$this->assertText( 'password=[redacted]', 'password=abc,token={secret value}' );
		$this->assertText( 'password=[redacted]', 'password=abc,token=(secret value)' );
		$this->assertText( 'user=bob;password=[redacted]', 'user=bob;password=abc,api_key="sk live value"' );
		$this->assertText( 'pw=[redacted]', 'pw=x,y,secret="a b"' );
		$this->assertText( 'password=[redacted]', 'password=abc,"x y"' );
		$this->assertText( 'password=[redacted]', 'password=abc;token=\"s v\"' );
		$this->assertText( 'secret=[redacted]', 'secret=a(b c)d' );
		$this->assertText( 'password=[redacted]', 'password=abc,token="unterminated' );
		$this->assertText( 'password=[redacted]', 'password=ab,cd' );
	}

	public function test_a_closing_bracket_the_value_did_not_open_still_ends_it(): void {
		$this->assertText( 'password=[redacted]}', 'password=abc}' );
		$this->assertText( '{"a":{password=[redacted]}}', '{"a":{password=abc}}' );
		$this->assertText( 'password=[redacted] "next"', 'password=abc "next"' );
	}

	public function test_a_basic_key_name_is_left_to_the_key_rule(): void {
		$this->assertText( 'Bearer accessToken: [redacted]', 'Bearer accessToken: hunter9x' );
		$this->assertText( 'using Bearer refreshToken: [redacted]', 'using Bearer refreshToken: hunter9x' );
		$this->assertText( 'Basic authToken => [redacted]', 'Basic authToken => hunter9x' );
	}

	public function test_mixed_case_and_all_upper_case_letter_tokens_are_masked(): void {
		$this->assertText( 'x [redacted] y', 'x Basic Ytwoabcdefg y' );
		$this->assertText( 'x [redacted] y', 'x Basic ABCDEFGH y' );
	}

	public function test_all_lower_case_letter_tokens_and_listed_plain_words_are_kept(): void {
		$this->assertText( 'x Basic abcdefghijk y', 'x Basic abcdefghijk y' );
		$this->assertText( 'Bearer Authentication failed', 'Bearer Authentication failed' );
		$this->assertText( 'Basic Authorization failed', 'Basic Authorization failed' );
		$this->assertText( 'Negotiate Credentials ok', 'Negotiate Credentials ok' );
	}

	public function test_a_database_user_with_a_key_style_token_is_left_to_the_key_rule(): void {
		$this->assertText( 'connect for user token:[redacted]', 'connect for user token:abc@host' );
		$this->assertText( 'connect for user token:[redacted] secret`', 'connect for user token:abc@host`x secret`' );
	}

	public function test_unquoted_value_stops_at_a_comma_semicolon_or_parenthesis_followed_by_space_or_the_end(): void {
		$this->assertText( 'password=[redacted], user=bob', 'password=abc, user=bob' );
		$this->assertText( 'password=[redacted]; user=bob', 'password=abc; user=bob' );
		$this->assertText( 'password=[redacted]) done', 'password=abc) done' );
		$this->assertText( 'password=[redacted],', 'password=abc,' );
	}


	public function test_database_account_quoted_with_single_quotes_gives_the_output_main_gave(): void {
		$cases = array(
			"Access denied for user 'wp_dbuser'@'db-prod-7.internal' (using password: YES)" => "Access denied for user '[redacted]'@'[redacted]' (using password: [redacted])",
			"Access denied for user 'wp'@'localhost'" => "Access denied for user '[redacted]'@'[redacted]'",
			"for user 'a'@'b'"                        => "for user '[redacted]'@'[redacted]'",
		);

		foreach ( $cases as $input => $expected ) {
			$this->assertText( $expected, $input );
		}
	}

	public function test_a_value_that_runs_over_a_key_masks_the_value_after_that_key(): void {
		$this->assertText( 'password=[redacted] = [redacted]', 'password=abc;$token = hunter9' );
		$this->assertText( '$password=[redacted] = [redacted]', '$password=abc;$secret = hunter9' );
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc,@token: hunter9' );
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc,-token: hunter9' );
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc,.token: hunter9' );
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc,#token: hunter9' );
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc,?token: hunter9' );
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc,`token: hunter9' );
		$this->assertText( '(using password: [redacted]: [redacted]', '(using password: YES)-token: hunter9' );
		$this->assertText( 'password=[redacted]', 'password=ab,cd=hunter9' );
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc,token: hunter9' );
		$this->assertText( 'password=[redacted] = [redacted]', 'password=abc,token = hunter9' );
		$this->assertText( 'password=[redacted]', 'password=abc,token="secret value"' );
		$this->assertText( 'password=[redacted]', 'password=abc,user=bob' );
		$this->assertText( 'password=[redacted]', 'password=abc,x=1,y=2' );
	}

	public function test_separators_that_are_not_glued_to_a_value_or_that_stay_inside_one_are_kept(): void {
		$this->assertText( 'password=[redacted], user=bob', 'password=abc, user=bob' );
		$this->assertText( "password: [redacted]\nname: x", "password: abc\nname: x" );
		$this->assertText( 'token=[redacted]', 'token=https://example.com/a:b' );
		$this->assertText( 'time=12:30:45', 'time=12:30:45' );
		$this->assertText( 'password=[redacted]&user=bob', 'password=abc&user=bob' );
		$this->assertText( 'password=[redacted]', 'password=abc:' );
		$this->assertText( 'password=[redacted]', 'password=dGVzdA==' );
	}

	public function test_a_key_and_separator_after_a_delimiter_starts_a_new_pair(): void {
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc,token: hunter9' );
		$this->assertText( 'password=[redacted]: [redacted]', 'password=abc;token: hunter9' );
		$this->assertText( 'password=[redacted] = [redacted]', 'password=abc,token = hunter9' );
		$this->assertText( 'password=[redacted] => [redacted]', 'password=abc,api_key => hunter9' );
		$this->assertText( 'db_password=[redacted] : [redacted]', 'db_password=abc;db_token : hunter9' );
		$this->assertText( 'user=x&password=[redacted]: [redacted]', 'user=x&password=abc,secret: hunter9' );
		$this->assertText( '(using password: [redacted]: [redacted]', '(using password: YES)token: hunter9' );
		$this->assertText( 'password=[redacted]', 'password=abc,user=bob' );
		$this->assertText( 'password=[redacted]', 'password=abc,token="secret value"' );
		$this->assertText( 'password=[redacted]', 'password=abc,token=[secret value]' );
		$this->assertText( 'password=[redacted]', 'password=ab,cd' );
	}

	public function test_an_array_group_with_whitespace_before_its_bracket_is_one_value(): void {
		$this->assertText( "'password' => [redacted]", "'password' => array ( 'secret' )" );
		$this->assertText( "'password' => [redacted]", "'password' => array( 'a' => 'b' )" );
		$this->assertText( 'password = [redacted]', 'password = Array ( [0] => secret9 )' );
		$this->assertText( 'password=[redacted]', "password=array \t( secret9 )" );
	}

	public function test_a_key_after_a_scheme_word_is_left_to_the_key_rule_even_with_a_closing_bracket(): void {
		$this->assertText( 'Bearer accessToken]=[redacted]', 'Bearer accessToken]=hunter9' );
	}

	public function test_a_letters_only_token_followed_by_a_separator_that_is_not_a_key_is_masked(): void {
		$this->assertText( '[redacted]: rejected', 'Basic dXNlcjpTZWNyZXQ: rejected' );
		$this->assertText( 'Authorization scheme was [redacted]: rejected', 'Authorization scheme was Basic dXNlcjpTZWNyZXQ: rejected' );
	}

	/**
	 * Every input that main masked (the secret below is absent from main's output and must stay absent here). The
	 * outputs were taken from main's Redactor before this change.
	 *
	 * @return void
	 */
	public function test_every_secret_that_main_masked_stays_masked(): void {
		$rows = array(
			array( 'password=abc,token="secret value"', 'secret value' ),
			array( 'password=abc,token=\'secret value\'', 'secret value' ),
			array( 'password=abc,token=[secret value]', 'secret value' ),
			array( 'password=abc,token={secret value}', 'secret value' ),
			array( 'password=abc,token=(secret value)', 'secret value' ),
			array( 'user=bob;password=abc,api_key="sk live value"', 'sk live value' ),
			array( 'pw=x,y,secret="a b"', 'a b' ),
			array( 'Bearer accessToken: hunter9x', 'hunter9x' ),
			array( 'using Bearer refreshToken: hunter9x', 'hunter9x' ),
			array( 'Basic authToken => hunter9x', 'hunter9x' ),
			array( 'connect for user token:abc@host', 'abc@host' ),
			array( 'password=abc}', 'abc' ),
			array( 'password=hunter2', 'hunter2' ),
			array( 'password: hunter2', 'hunter2' ),
			array( 'user=bob password=hunter2', 'hunter2' ),
			array( 'token=abc123', 'abc123' ),
			array( '{"api_key":"abc123xyz","n":1}', 'abc123xyz' ),
			array( '{"secret":"two words here"}', 'two words here' ),
			array( '\'secret\' => \'hunter2\'', 'hunter2' ),
			array( '[\'token\'] => \'abc\'', 'abc' ),
			array( 'password="hun\\"ter2x"', 'ter2x' ),
			array( 'password=\'it\\\'s-hun7er\'', 'hun7er' ),
			array( 'https://x.test/?token=abc&x=1', 'abc' ),
			array( 'https://u:LIVESECRET1@example.com/path', 'LIVESECRET1' ),
			array( 'Authorization: Basic dXNlcjpzM2NyZXQ=', 'dXNlcjpzM2NyZXQ' ),
			array( 'password=abc, user=bob', 'abc' ),
			array( '_password=hunter2x', 'hunter2x' ),
			array( 'Access denied for user wp_user@db.internal', 'wp_user' ),
			array( 'Access denied for user \'my user\'@\'localhost\' (using password: YES)', 'my user' ),
			array( 'for user \'a@b\'@\'10.0.0.5\'', 'a@b' ),
			array( 'for user \'john@example.com\'@\'10.0.0.5\'', 'john@example.com' ),
			array( 'for user \'wp"x\'@\'localhost\'', 'wp"x' ),
			array( 'for user \'wp\'@\'my host\'', 'my host' ),
			array( 'Access denied for user \'wp_dbuser\'@\'db-prod-7.internal\' (using password: YES)', 'db-prod-7.internal' ),
			array( 'Bearer dXNlcjpTZWNyZXQ9', 'dXNlcjpTZWNyZXQ' ),
			array( 'key=abc&password=hunter2', 'hunter2' ),
			array( 'password="x" token=hunter3', 'hunter3' ),
			array( 'authorization: Token t0k3nValue', 't0k3nValue' ),
			array( 'session=abc123xyz789', 'abc123xyz789' ),
			array( 'wp_user_pass=hunter2x', 'hunter2x' ),
			array( 'define("DB_PASSWORD", "hunter2x");', 'hunter2x' ),
			array( 'api_key="sk_live_abc"', 'sk_live_abc' ),
			array( 'x=1 secret=a}b', 'a}b' ),
			array( 'password=abc&user=bob', 'abc' ),
			array( 'secret=alpha beta', 'alpha' ),
			array( 'password=abc\'def', 'abc' ),
			array( 'token=a(b)c', 'a(b)c' ),
			array( 'cookie=wp_session_val; path=/', 'wp_session_val' ),
			array( 'password=abc,token: hunter9', 'hunter9' ),
			array( 'password=abc;token: hunter9', 'hunter9' ),
			array( 'password=abc,token = hunter9', 'hunter9' ),
			array( 'password=abc,api_key => hunter9', 'hunter9' ),
			array( 'db_password=abc;db_token : hunter9', 'hunter9' ),
			array( 'user=x&password=abc,secret: hunter9', 'hunter9' ),
			array( '(using password: YES)token: hunter9', 'hunter9' ),
			array( '\'password\' => array ( \'secret\' )', 'secret' ),
			array( '\'password\' => array( \'a\' => \'secret9\' )', 'secret9' ),
			array( 'Bearer accessToken]=hunter9', 'hunter9' ),
			array( 'password=abc,token="secret value"', 'secret value' ),
			array( 'password=abc,token=[secret value]', 'secret value' ),
			array( 'password=abc,user=bob', 'abc' ),
			array( 'password=abc,token=(secret value)', 'secret value' ),
			array( '\'password\' => array ( \'a\' => \'b\' )', '\'b\'' ),
			array( 'password=abc;$token = hunter9', 'hunter9' ),
			array( '$password=abc;$secret = hunter9', 'hunter9' ),
			array( 'password=abc,@token: hunter9', 'hunter9' ),
			array( 'password=abc,-token: hunter9', 'hunter9' ),
			array( 'password=abc,.token: hunter9', 'hunter9' ),
			array( 'password=abc,#token: hunter9', 'hunter9' ),
			array( '(using password: YES)-token: hunter9', 'hunter9' ),
			array( 'password=ab,cd=hunter9', 'hunter9' ),
			array( 'password=abc,?token: hunter9', 'hunter9' ),
			array( 'password=abc,`token: hunter9', 'hunter9' ),
		);

		foreach ( $rows as $row ) {
			[ $input, $secret ] = $row;
			$this->assertStringNotContainsString( $secret, Redactor::text( $input ), "A secret main masked is exposed: $input" );
		}
	}

	/**
	 * Random glue of pairs around a marker secret, with a fixed seed, so every run is the same. A well-formed pair under a
	 * sensitive key must never let the marker through, whatever separators, key forms and wrappers surround it.
	 */
	public function test_random_glued_pairs_never_expose_a_marker_under_a_sensitive_key(): void {
		$state  = 20261203;
		$random = static function ( int $max ) use ( &$state ): int {
			$state = ( $state * 1103515245 + 12345 ) & 0x7fffffff;

			return $state % ( $max + 1 );
		};
		$pick   = static function ( array $items ) use ( $random ): mixed {
			return $items[ $random( count( $items ) - 1 ) ];
		};

		$marker    = 'ZqSecret9x';
		$sensitive = array( 'password', 'token', 'secret', 'api_key', 'pwd' );
		$ordinary  = array( 'user', 'title', 'author', 'page', 'color' );
		$delims    = array( ', ', ',', '; ', ';', ' & ', '&', ' ' );
		$seps      = array( '=', ': ', ' = ', ' => ', ':', ' : ' );
		$prefixes  = array( '', '$', '@', '-', '.', '#', '`', '?' );
		$key_forms = array( '%s', '"%s"', "'%s'", '\"%s\"', '%s]' );
		$wraps     = array(
			array( '', '' ),
			array( '"', '"' ),
			array( "'", "'" ),
			array( '[', ']' ),
			array( '{', '}' ),
			array( '(', ')' ),
			array( '\"', '\"' ),
			array( '\\\\\\"', '\\\\\\"' ),
			array( 'array (', ')' ),
			array( 'array( ', ' )' ),
		);

		for ( $i = 0; $i < 3000; $i++ ) {
			$key   = static fn ( string $name ): string => sprintf( $pick( $key_forms ), $name );
			$input = '';

			for ( $j = $random( 2 ); $j > 0; $j-- ) {
				$input .= $key( $pick( $ordinary ) ) . $pick( $seps ) . 'w' . $random( 99999 ) . $pick( $delims ) . $pick( $prefixes );
			}

			if ( 0 === $random( 2 ) ) {
				$input .= $key( $pick( $sensitive ) ) . $pick( $seps ) . 'p' . $random( 999 ) . $pick( $delims ) . $pick( $prefixes );
			}

			$wrap   = $pick( $wraps );
			$input .= $key( $pick( $sensitive ) ) . $pick( $seps ) . $wrap[0] . $marker . $wrap[1];

			if ( 0 === $random( 2 ) ) {
				$next_wrap = $pick( $wraps );
				$input    .= $pick( $delims ) . $pick( $prefixes ) . $key( $pick( $sensitive ) ) . $pick( $seps ) . $next_wrap[0] . $marker . $next_wrap[1];
			}

			for ( $j = $random( 2 ); $j > 0; $j-- ) {
				$input .= $pick( $delims ) . $pick( $prefixes ) . $key( $pick( $ordinary ) ) . $pick( $seps ) . 'w' . $random( 99999 );
			}

			$this->assertStringNotContainsString( $marker, Redactor::text( $input ), "The marker survived in: $input" );
		}
	}

	public function test_inputs_for_the_changed_rules_finish_quickly(): void {
		$size   = 200000;
		$inputs = array(
			'long key run'                     => str_repeat( 'a', $size ) . '=x',
			'dotted key run'                   => str_repeat( 'a.', intdiv( $size, 2 ) ) . '=x',
			'dotted key run, no separator'     => str_repeat( 'a.', intdiv( $size, 2 ) ),
			'dashed key run, no separator'     => str_repeat( 'a-', intdiv( $size, 2 ) ),
			'repeated database account'        => str_repeat( 'for user a@b ', intdiv( $size, 14 ) ),
			'run of escaped quote pairs'       => str_repeat( '\\"', intdiv( $size, 3 ) ),
			'glued quoted values after commas' => str_repeat( 'password=a,"b",', intdiv( $size, 15 ) ),
			'glued brackets after a pair'      => str_repeat( 'pw=a(', intdiv( $size, 5 ) ),
			'many commas'                      => 'password=' . str_repeat( 'a,', intdiv( $size, 2 ) ),
			'commas, semicolons, parens'       => 'password=' . str_repeat( 'a,;)', intdiv( $size, 4 ) ),
			'many backslashes'                 => 'password=' . str_repeat( '\\', $size ),
			'backslashes before a key'         => str_repeat( '\\', $size ) . 'password=x',
			'unterminated escaped quote'       => '{\"password\":\"' . str_repeat( 'a', $size ),
			'escaped pairs'                    => str_repeat( '\"password\":\"x', intdiv( $size, 16 ) ),
			'unterminated quote'               => 'password="' . str_repeat( 'a\"', intdiv( $size, 2 ) ),
			'letters-only basic token'         => 'Basic ' . str_repeat( 'Ab', intdiv( $size, 2 ) ),
			'repeated basic'                   => str_repeat( 'Basic ', intdiv( $size, 6 ) ),
			'pw=x,a: repeats'                  => str_repeat( 'pw=x,a: ', intdiv( $size, 8 ) ),
			'pw=a = repeats'                   => str_repeat( 'pw=a = ', intdiv( $size, 7 ) ),
			'pw=a: then colons'                => 'pw=a:' . str_repeat( ':', $size ),
		);

		foreach ( $inputs as $name => $input ) {
			$start  = microtime( true );
			$result = Redactor::text( $input );

			$this->assertLessThan( 1.0, microtime( true ) - $start, "The $name input is too slow." );
			$this->assertSame( 1, preg_match( '//u', $result ), "The $name result must be valid UTF-8." );
		}
	}

	public function test_a_var_dump_string_on_one_line_under_a_sensitive_key_is_masked(): void {
		// The type label is masked with the value, so the masked string is the only part of the secret left.
		$this->assertText( '["password"]=> [redacted] "[redacted]"', '["password"]=> string(8) "hunter22"' );
	}

	public function test_a_real_multi_line_var_dump_masks_its_secrets_and_keeps_ordinary_values(): void {
		ob_start();
		var_dump( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump -- Test only: real var_dump output is the input.
			array(
				'user'        => 'bob',
				'password'    => 'hunter22',
				'api_token'   => 'zzzzz',
				'pin_token'   => 12345,
				'rate_secret' => 1.5,
			)
		);
		$dump = ob_get_clean();

		$this->assertText(
			implode(
				"\n",
				array(
					'array(5) {',
					'  ["user"]=>',
					'  string(3) "bob"',
					'  ["password"]=>',
					'  string(8) "[redacted]"',
					'  ["api_token"]=>',
					'  string(5) "[redacted]"',
					'  ["pin_token"]=>',
					'  int([redacted])',
					'  ["rate_secret"]=>',
					'  float([redacted])',
					'}',
					'',
				)
			),
			$dump
		);
	}

	public function test_var_dump_property_forms_under_sensitive_names_are_masked(): void {
		$dump   = self::property_dump();
		$result = Redactor::text( $dump );

		$this->assertStringNotContainsString( 'pubsecret1', $result );
		$this->assertStringNotContainsString( 'protsecret', $result );
		$this->assertStringNotContainsString( 'privsecret', $result );
		// Each value is masked. The header's modifier and class name are not a key and value pair, so the key walk
		// garbles the header (["apiToken":[redacted]]=>): that is the behaviour main had, and it leaks nothing.
		$this->assertSame(
			"object(class@anonymous)#N (3) {\n  [\"secret\"]=>\n  string(10) \"[redacted]\"\n  [\"apiToken\":[redacted]]=>\n  string(10) \"[redacted]\"\n  [\"password\":\"[redacted]\":[redacted]]=>\n  string(10) \"[redacted]\"\n}\n",
			preg_replace( '/#\d+/', '#N', $result )
		);
	}

	public function test_a_var_dump_string_with_quotes_backslashes_and_a_line_break_is_masked_whole(): void {
		ob_start();
		var_dump( array( 'password' => "a\"b\\c\nd" ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump -- Test only: real var_dump output is the input.
		$dump = ob_get_clean();

		$this->assertText( "array(1) {\n  [\"password\"]=>\n  string(7) \"[redacted]\"\n}\n", $dump );
	}

	public function test_a_var_dump_string_whose_count_does_not_fit_is_masked_to_the_end_of_its_line(): void {
		$this->assertText( '["password"]=> [redacted] "[redacted]', '["password"]=> string(3) "hunter22"' );
		$this->assertText( '["password"]=> [redacted] "[redacted]', '["password"]=> string(99999) "hunter22"' );
		$this->assertText( '["password"]=> [redacted] "[redacted]', '["password"]=> string(8) "hunter22" trailing text' );
		// The line after a value whose count does not fit is untouched.
		$this->assertText(
			"[\"password\"]=> [redacted] \"[redacted]\n[\"user\"]=> string(3) \"bob\"",
			"[\"password\"]=> string(3) \"hunter22\"\n[\"user\"]=> string(3) \"bob\""
		);
	}

	public function test_a_var_dump_int_and_float_under_a_sensitive_key_are_masked(): void {
		$this->assertText( "[\"pin_token\"]=>\n  int([redacted])", "[\"pin_token\"]=>\n  int(12345)" );
		// On one line, key_values() also masks the type label with the value, as it does for a string.
		$this->assertText( '["pin_token"]=> [redacted]', '["pin_token"]=> int(12345)' );
		$this->assertText( '["rate_secret"]=> [redacted]', '["rate_secret"]=> float(1.5)' );
	}

	public function test_a_quoted_value_on_the_line_after_a_sensitive_key_is_masked(): void {
		$this->assertText( "\"password\":\n    \"[redacted]\"", "\"password\":\n    \"hunter22\"" );
		$this->assertText( "'token' =>\n\t'[redacted]'", "'token' =>\n\t'abcdef'" );
		// A carriage return is a control character, so it is removed before the rules run: CRLF arrives as LF.
		$this->assertText( "password:\n  \"[redacted]\"", "password:\r\n  \"x y z\"" );
		$this->assertText( "\"password\":\n\\\"[redacted]\\\"", "\"password\":\n\\\"hunter22\\\"" );
	}

	public function test_a_non_sensitive_var_dump_key_is_unchanged(): void {
		$this->assertText( "[\"user\"]=>\n  string(3) \"bob\"", "[\"user\"]=>\n  string(3) \"bob\"" );
		$this->assertText( "[\"count\"]=>\n int(5)", "[\"count\"]=>\n int(5)" );
	}

	public function test_a_bare_word_or_bracket_on_the_next_line_is_not_masked(): void {
		$this->assertText( "Password:\nNext log line here", "Password:\nNext log line here" );
		$this->assertText( "Token:\n[12-Dec-2026 10:00:00 UTC] PHP Warning: x", "Token:\n[12-Dec-2026 10:00:00 UTC] PHP Warning: x" );
	}

	public function test_a_blank_line_between_a_key_and_its_quoted_value_is_not_masked(): void {
		// The limit of the next-line rule: one line break only, so a blank line between key and value is not masked.
		$this->assertText( "\"password\":\n\n\"hunter22\"", "\"password\":\n\n\"hunter22\"" );
	}

	public function test_a_var_dump_bool_or_null_under_a_sensitive_key_on_the_next_line_is_unchanged(): void {
		$this->assertText( "[\"password\"]=>\n  bool(true)", "[\"password\"]=>\n  bool(true)" );
		$this->assertText( "[\"password\"]=>\n  NULL", "[\"password\"]=>\n  NULL" );
	}

	public function test_value_masks_a_multi_line_var_dump_string_under_a_sensitive_key(): void {
		ob_start();
		var_dump( array( 'password' => 'hunter22' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump -- Test only: real var_dump output is the input.
		$dump = ob_get_clean();

		$this->assertSame(
			array( 'dump' => "array(1) {\n  [\"password\"]=>\n  string(8) \"[redacted]\"\n}\n" ),
			Redactor::value( array( 'dump' => $dump ) )
		);
	}

	public function test_var_dump_and_next_line_inputs_finish_quickly(): void {
		$size   = 200000;
		$inputs = array(
			'key'    => str_repeat( "[\"password\"]=>\n", intdiv( $size, 15 ) ) . '  string(8) "hunter22"',
			'count'  => str_repeat( '["password"]=> string(9999999999) "', intdiv( $size, 35 ) ) . "\n[\"password\"]=> string(8) \"hunter22\"",
			'quoted' => str_repeat( "\"password\":\n", intdiv( $size, 12 ) ) . '"hunter22"',
		);

		foreach ( $inputs as $name => $input ) {
			$start  = microtime( true );
			$result = Redactor::text( $input );

			$this->assertLessThan( 1.0, microtime( true ) - $start, "The $name input is too slow." );
			$this->assertSame( 1, preg_match( '//u', $result ), "The $name result must be valid UTF-8." );
			$this->assertStringContainsString( self::MASK, $result, "The $name input must have a masked value." );
		}

		// The secret after the last key of each run is masked, so it does not survive the hostile input.
		$this->assertStringNotContainsString( 'hunter22', Redactor::text( $inputs['key'] ) );
		$this->assertStringNotContainsString( 'hunter22', Redactor::text( $inputs['count'] ) );
	}

	/**
	 * The var_dump of an object with one public, one protected and one private property under sensitive names.
	 *
	 * @return string
	 */
	private static function property_dump(): string {
		$sample = new class() {
			/**
			 * The public property.
			 *
			 * @var string
			 */
			public string $secret = 'pubsecret1';

			/**
			 * The protected property.
			 *
			 * @var string
			 */
			protected string $apiToken = 'protsecret'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- The name is the camelCase case the split must handle.

			/**
			 * The private property.
			 *
			 * @var string
			 */
			private string $password = 'privsecret';
		};

		ob_start();
		var_dump( $sample ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump -- Test only: real var_dump output is the input.

		return ob_get_clean();
	}

	public function test_a_var_dump_value_with_a_carriage_return_control_byte_or_invalid_utf8_is_masked_whole(): void {
		ob_start();
		var_dump( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump -- Test only: real var_dump output is the input.
			array(
				'password' => "first\r\nSECONDPART\x07THIRDPART",
				'user'     => 'bob',
				'token'    => "ab\xC3\x28SECRETTAIL",
				'secret'   => "x\x1b[31mANSIPART\x1b[0mend",
				'count'    => 7,
			)
		);
		$dump = ob_get_clean();

		// The counts are the raw byte counts, and each value is masked whole. The key lines after each value are intact.
		$this->assertText(
			implode(
				"\n",
				array(
					'array(5) {',
					'  ["password"]=>',
					'  string(27) "[redacted]"',
					'  ["user"]=>',
					'  string(3) "bob"',
					'  ["token"]=>',
					'  string(14) "[redacted]"',
					'  ["secret"]=>',
					'  string(21) "[redacted]"',
					'  ["count"]=>',
					'  int(7)',
					'}',
					'',
				)
			),
			$dump
		);
	}

	public function test_redacting_a_redacted_dump_changes_nothing(): void {
		ob_start();
		var_dump( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump -- Test only: real var_dump output is the input.
			array(
				'password'    => "a\r\nb",
				'user'        => 'bob',
				'pin_token'   => 12345,
				'rate_secret' => 1.5,
			)
		);
		$multi = ob_get_clean();

		$inputs = array(
			$multi,
			self::property_dump(),
			'["password"]=> string(8) "hunter22"',
			'["pin_token"]=> int(12345)',
			'["rate_secret"]=> float(1.5)',
			"[\"password\"]=>\n  string(8) \"hunter22\"",
			"[\"pin_token\"]=>\n  int(12345)",
		);

		foreach ( $inputs as $input ) {
			$once = Redactor::text( $input );
			$this->assertSame( $once, Redactor::text( $once ), "Redacting twice changes the output of: $input" );
		}

		// The first pass has its exact output: the property values are masked, and the header is garbled as main garbled it.
		$this->assertSame(
			"object(class@anonymous)#N (3) {\n  [\"secret\"]=>\n  string(10) \"[redacted]\"\n  [\"apiToken\":[redacted]]=>\n  string(10) \"[redacted]\"\n  [\"password\":\"[redacted]\":[redacted]]=>\n  string(10) \"[redacted]\"\n}\n",
			preg_replace( '/#\d+/', '#N', Redactor::text( self::property_dump() ) )
		);
	}

	public function test_a_chain_of_key_lines_before_a_quoted_value_masks_that_value(): void {
		foreach ( array( 2, 3, 4, 5 ) as $count ) {
			$this->assertStringNotContainsString(
				'hunter22',
				Redactor::text( str_repeat( "\"password\":\n", $count ) . '"hunter22"' ),
				"A chain of $count key lines leaks the value."
			);
		}

		$this->assertText( "password: \"[redacted]\":\n  \"[redacted]\"", "password: \"token\":\n  \"hunter22\"" );
		$this->assertText( "\"password\":\n\"[redacted]\":\n\"[redacted]\"", "\"password\":\n\"password\":\n\"hunter22\"" );
	}

	public function test_a_complete_pair_on_the_next_line_is_not_swallowed_by_a_chain(): void {
		$this->assertText( "\"password\": \"[redacted]\"\n\"user\": \"bob\"", "\"password\": \"x\"\n\"user\": \"bob\"" );
		$this->assertText( "\"password\":\n\"[redacted]\"\n\"bob\"", "\"password\":\n\"x\"\n\"bob\"" );
	}

	public function test_chains_of_key_lines_finish_quickly(): void {
		$size   = 200000;
		$inputs = array(
			'key lines'      => str_repeat( "\"password\":\n", intdiv( $size, 12 ) ),
			'key line pairs' => str_repeat( "\"password\":\n\"a\":\n", intdiv( $size, 17 ) ),
		);

		foreach ( $inputs as $name => $input ) {
			$start  = microtime( true );
			$result = Redactor::text( $input );

			$this->assertLessThan( 1.0, microtime( true ) - $start, "The $name input is too slow." );
			$this->assertSame( 1, preg_match( '//u', $result ), "The $name result must be valid UTF-8." );
		}
	}

	/**
	 * Asserts that no six-character piece of a marker is in the output. A marker that survives in part is a leak.
	 *
	 * @param string $marker Text that must not appear, even in part.
	 * @param string $output Redacted output.
	 * @param string $input  The input, for the failure message.
	 */
	private function assertNoPieceOfMarker( string $marker, string $output, string $input ): void {
		$length = strlen( $marker );
		for ( $i = 0; $i + 6 <= $length; $i++ ) {
			$this->assertStringNotContainsString( substr( $marker, $i, 6 ), $output, "A piece of the marker survived in the output of: $input" );
		}
	}

	public function test_shapes_that_look_like_var_dump_do_not_expose_what_was_masked_before(): void {
		$inputs = array(
			'["token":private]=> bool(true)S3CRETmarkerQQ',
			'["token":private]=> NULL;S3CRETmarkerQQ',
			'["token":private] => int(1)S3CRETmarkerQQ',
			'["secret":protected]=>double(1)S3CRETmarkerQQ',
			'["token":private]=> enum(A::S3CRETmarkerQQ)',
			'["token":private]=> object(S3CRETmarkerQQ)#1 (0) {',
			'["token":"S3CRETmarkerQQ":private]=> NULL',
			'["token":"S3CRETmarkerQQ":private]=> NULL bool(true)',
			"[\"token\":\"S3CRETmarkerQQ\":private]=>\n  string(13) \"S3CRETmarkerQQ\"",
			'["password"]=> int(a(b) S3CRETmarkerQQ',
			'["api_key"]=> double(string(13) "S3CRETmarkerQQ',
			"['password']=>double(bool(false): ['password']S3CRETmarkerQQ",
			"[\"token\"]=>\n  int(1)S3CRETmarkerQQ",
			'["token":private]=>secretvalueS3CRETmarkerQQ',
			'["x":"password":private]=> S3CRETmarkerQQ',
			'["password"]=> string(5) "[redacted]"S3CRETmarkerQQ',
			'["password"]=> string(99) "[redacted]" S3CRETmarkerQQ',
			"password:\n\"token= \", S3CRETmarkerQQ",
			"password:\n\"token= \",S3CRETmarkerQQ",
			"password:\n\"token= \")S3CRETmarkerQQ",
			"password:\n\"token= \": x S3CRETmarkerQQ",
			"password:\n\"token= \": a]S3CRETmarkerQQ",
			"password: \"x\":\n\"token= \", S3CRETmarkerQQ",
			"\"password\"=>\n  \"=:private]=> \":private]S3CRETmarkerQQ",
			"[\"password\"]=>\n  \"password=> [\")S3CRETmarkerQQ",
			"\":private]=>\n  \"'token':\",S3CRETmarkerQQ",
		);

		foreach ( $inputs as $input ) {
			$this->assertNoPieceOfMarker( 'S3CRETmarkerQQ', Redactor::text( $input ), $input );
		}
	}

	public function test_a_string_count_of_up_to_twenty_digits_is_read_and_never_overflows(): void {
		// A count too large for an int does not fit its line, so the line is masked from the opening quote.
		$this->assertText(
			"[\"password\"]=>\n  string(99999999999) \"[redacted]",
			"[\"password\"]=>\n  string(99999999999) \"S3CRETmarkerQQ\""
		);
		$this->assertNoPieceOfMarker(
			'S3CRETmarkerQQ',
			Redactor::text( "[\"password\"]=>\n  string(99999999999999999999) \"S3CRETmarkerQQ\"" ),
			'a 20-digit count'
		);
	}

	public function test_a_number_label_is_masked_only_when_its_content_is_a_number_that_ends_its_line(): void {
		$this->assertText( "[\"token\"]=>\n  int([redacted])", "[\"token\"]=>\n  int(1)" );
		$this->assertText( "[\"token\"]=>\n  int([redacted]) ", "[\"token\"]=>\n  int(1) " );
		$this->assertText( "[\"token\"]=>\n  int([redacted]", "[\"token\"]=>\n  int(1)S3CRET" );
		$this->assertText( "[\"token\"]=>\n  double([redacted]", "[\"token\"]=>\n  double(string(13) \"S3CRET\"" );
	}

	public function test_a_next_line_quoted_value_is_masked_only_when_nothing_readable_follows_it_on_its_line(): void {
		// Masked: the value ends its line, or is followed only by closing punctuation, or by a separator that ends the line.
		$this->assertText( "\"password\":\n    \"[redacted]\"", "\"password\":\n    \"hunter22\"" );
		$this->assertText( "\"password\":\n    \"[redacted]\",", "\"password\":\n    \"hunter22\"," );
		$this->assertText( "'token' =>\n\t'[redacted]'", "'token' =>\n\t'abcdef'" );
		$this->assertText( "password:\n  \"[redacted]\"", "password:\n  \"x y z\"" );
		$this->assertText( "\"password\":\n  \"[redacted]\" }", "\"password\":\n  \"hunter22\" }" );
		$this->assertText( "\"password\":\n\"[redacted]\":\n\"[redacted]\"", "\"password\":\n\"a\":\n\"hunter22\"" );
		$this->assertText( "password: \"[redacted]\":\n  \"[redacted]\"", "password: \"x\":\n  \"hunter22\"" );
		foreach ( array( 2, 3, 4, 5 ) as $count ) {
			$this->assertStringNotContainsString( 'hunter22', Redactor::text( str_repeat( "\"password\":\n", $count ) . '"hunter22"' ) );
		}

		// Not masked by this rule, as on main: other readable text follows the quoted value on its line.
		$this->assertText( "Password:\n\"admin\" is not allowed in /x.php on line 3", "Password:\n\"admin\" is not allowed in /x.php on line 3" );
		$this->assertText( "Token:\n'Cache hit' for /x", "Token:\n'Cache hit' for /x" );
		$this->assertText( "password:\n\"abc\" tail", "password:\n\"abc\" tail" );
		$this->assertText( "password:\n\"abc\", \"def\"", "password:\n\"abc\", \"def\"" );
	}

	/**
	 * Userinfo with an @ before the colon, or a ?, # or @ inside the password, is masked whole: the password never prints. The host
	 * and the path are kept.
	 *
	 * @dataProvider userinfo_with_an_at_before_the_colon
	 *
	 * @param string $input    The text.
	 * @param string $expected The text after masking.
	 */
	public function test_userinfo_with_an_at_before_the_colon_is_masked_whole( string $input, string $expected ): void {
		$this->assertText( $expected, $input );
	}

	/**
	 * Userinfo shapes with an @ before the colon, or a ?, # or @ in the password, with the text each one must become.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function userinfo_with_an_at_before_the_colon(): array {
		return array(
			'ftp with a bang'         => array( 'ftp://user@corp.com:S3cret!@localhost/x', 'ftp://[redacted]@localhost/x' ),
			'ftp with a question'     => array( 'ftp://user@corp.com:S3cret?x@localhost/x', 'ftp://[redacted]@localhost/x' ),
			'ftp with a hash'         => array( 'ftp://user@corp.com:S3cret#x@localhost/x', 'ftp://[redacted]@localhost/x' ),
			'https with two ats'      => array( 'https://a@b:SECRET@host/', 'https://[redacted]@host/' ),
			'mysql'                   => array( 'mysql://u@h:SECRET@db/x', 'mysql://[redacted]@db/x' ),
			'bare token with two ats' => array( 'https://a@b@host/', 'https://[redacted]@host/' ),
			'question mark in user'   => array( 'https://us?er:SECRET@host/', 'https://[redacted]@host/' ),
		);
	}

	/**
	 * An address in a query is still not userinfo, with the colon rule in place.
	 */
	public function test_an_address_in_a_query_stays_untouched_by_the_userinfo_rule(): void {
		$this->assertText( 'https://example.com?email=[email]&x=1', 'https://example.com?email=bob@corp.com&x=1' );
	}

	/**
	 * The userinfo rule stays fast on adversarial input of an @ and a colon in long runs.
	 */
	public function test_an_adversarial_userinfo_run_is_handled_quickly(): void {
		$inputs = array(
			'http://' . str_repeat( 'a@', 50000 ),
			'http://' . str_repeat( 'a:', 50000 ) . '@',
			'http://' . str_repeat( '@a', 50000 ) . ':',
			'http://' . str_repeat( 'a@:', 33000 ),
		);

		foreach ( $inputs as $input ) {
			$start = microtime( true );
			Redactor::text( $input );

			$this->assertLessThan( 1.0, microtime( true ) - $start );
		}
	}
}
