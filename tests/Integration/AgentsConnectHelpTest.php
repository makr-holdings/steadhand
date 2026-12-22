<?php
/**
 * The connection help of the Agents screen: the "Connect a client" section of the detail view, and the finished command and header in the
 * one-time panel. The detail view never shows a password. The panel shows the finished values for one response only.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Admin\AgentsHandler;
use Steadhand\Admin\AgentsScreen;
use Steadhand\Plugin;
use Steadhand\Roles;

/**
 * Negative tests first: the detail view must show no password, no real header value and no command for an unsafe address, and a GET must
 * never show the one-time values again.
 */
final class AgentsConnectHelpTest extends TestCase {

	/**
	 * Filters and actions this test added, removed in tearDown.
	 *
	 * @var array<int, array{0: string, 1: callable, 2: int}>
	 */
	private array $added = array();

	/**
	 * The screen under test.
	 *
	 * @var AgentsScreen
	 */
	private AgentsScreen $screen;

	/**
	 * The handler the screen uses.
	 *
	 * @var AgentsHandler
	 */
	private AgentsHandler $handler;

	/**
	 * The endpoint the rest_url filter returns for the Steadhand route, or null for WordPress's own URL.
	 *
	 * @var string|null
	 */
	private ?string $endpoint_override = null;

	protected function setUp(): void {
		parent::setUp();

		$this->handler = new AgentsHandler( ( new Plugin() )->registry() );
		$this->screen  = new AgentsScreen( $this->handler );

		// A test double: a refusal throws instead of printing a page, and the test catches it.
		$thrower = static function ( $message ): void {
			throw new \WPDieException( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double; the message is never printed.
		};
		$this->on( 'wp_die_handler', static fn() => $thrower, PHP_INT_MAX );
		$this->on( 'wp_is_application_passwords_available', '__return_true' );

		// A plain endpoint, so the command is not quoted, unless a test sets its own address.
		$this->endpoint_override = 'https://example.org/wp-json/steadhand/mcp';
		$this->on(
			'rest_url',
			fn( $url ) => null !== $this->endpoint_override && str_contains( (string) $url, 'steadhand/mcp' ) ? $this->endpoint_override : $url,
			10
		);

		$_POST                     = array();
		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	protected function tearDown(): void {
		foreach ( $this->added as $added ) {
			remove_filter( $added[0], $added[1], $added[2] );
		}
		$this->added = array();

		$_POST                     = array();
		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Adds a filter or action this test removes again in tearDown.
	 *
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 */
	private function on( string $hook, callable $callback, int $priority = 10 ): void {
		add_filter( $hook, $callback, $priority, 10 );
		$this->added[] = array( $hook, $callback, $priority );
	}

	/**
	 * A dedicated agent with the given number of Application Passwords.
	 *
	 * @param string $login     Login name, or '' for a generated one.
	 * @param int    $passwords Number of Application Passwords to create.
	 * @return int The user ID.
	 */
	private function agent( string $login = '', int $passwords = 0 ): int {
		$id = self::factory()->user->create(
			array(
				'role'       => Roles::ROLE,
				'user_login' => '' === $login ? 'agent' . wp_rand( 1000, 999999 ) : $login,
			)
		);
		for ( $i = 1; $i <= $passwords; $i++ ) {
			\WP_Application_Passwords::create_new_application_password( $id, array( 'name' => 'Password ' . $i ) );
		}

		return $id;
	}

	private function admin(): int {
		return self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Sends a POST of one action to the screen, as the browser would. Returns what process_post() returns, or 'died' when refused.
	 *
	 * @param string              $action One of the AgentsHandler::ACTION_* values.
	 * @param array<string,mixed> $fields The other form fields.
	 * @return mixed
	 */
	private function post( string $action, array $fields ): mixed {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array_merge( array( AgentsHandler::FIELD => $action ), $fields );

		try {
			return $this->screen->process_post();
		} catch ( \WPDieException ) {
			return 'died';
		}
	}

	/**
	 * The nonce for an action on a target (or create).
	 *
	 * @param string $action One of the AgentsHandler::ACTION_* values.
	 * @param int    $target The target user, or 0.
	 * @return string
	 */
	private function nonce( string $action, int $target = 0 ): string {
		return wp_create_nonce( AgentsHandler::nonce_action( $action, $target ) );
	}

	/**
	 * The rendered page as the current user, for the current $_GET.
	 *
	 * @return string
	 */
	private function render(): string {
		ob_start();
		try {
			$this->screen->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * The password shown in the one-time panel of a page, or '' when there is none.
	 *
	 * @param string $html The page.
	 * @return string
	 */
	private function password_on_screen( string $html ): string {
		return 1 === preg_match( '/Application password: <code>([^<]+)<\/code>/', $html, $match ) ? $match[1] : '';
	}

	/**
	 * Every Base64 value that follows "Authorization: Basic " in a page. The placeholder BASE64_OF_USERNAME_AND_PASSWORD is not matched,
	 * because the underscore after its first six characters is not a Base64 character.
	 *
	 * @param string $html The page.
	 * @return array<int, string>
	 */
	private function real_header_values( string $html ): array {
		preg_match_all( '/Authorization: Basic ([A-Za-z0-9+\/]+={0,2})(?![A-Za-z0-9+\/=_])/', $html, $matches );

		return $matches[1];
	}

	/**
	 * The command as the page shows it, escaped the way the page escapes it, for a Base64 value.
	 *
	 * @param string $value The value, or its placeholder.
	 * @return string
	 */
	private function escaped_command( string $value ): string {
		return esc_html( 'claude mcp add --transport http ' . $this->connector() . ' "' . rest_url( 'steadhand/mcp' ) . '" --header "Authorization: Basic ' . $value . '"' );
	}

	/**
	 * The connector name the screen gives this test site: built from its home URL.
	 *
	 * @return string
	 */
	private function connector(): string {
		return AgentsScreen::connector_name( home_url() );
	}

	/**
	 * Makes a user's login a value WordPress would not write, directly in the database (as a login created elsewhere could be).
	 *
	 * @param int    $user  The user.
	 * @param string $login The login to write.
	 * @return void
	 */
	private function set_login_directly( int $user, string $login ): void {
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'user_login' => $login ), array( 'ID' => $user ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a login WordPress would not write.
		clean_user_cache( $user );
	}

	/**
	 * Sends a POST of one action through load(), which is what WordPress calls on the load-{hook}. Returns 'loaded', or 'died' when refused.
	 *
	 * @param string              $action One of the AgentsHandler::ACTION_* values.
	 * @param array<string,mixed> $fields The other form fields.
	 * @return string
	 */
	private function load_post( string $action, array $fields ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array_merge( array( AgentsHandler::FIELD => $action ), $fields );

		try {
			$this->screen->load();
			return 'loaded';
		} catch ( \WPDieException ) {
			return 'died';
		}
	}

	public function test_the_detail_view_has_the_facts_the_placeholder_command_the_check_sentence_and_the_warning(): void {
		$agent = $this->agent( 'help-facts' );
		$this->as_admin_viewing( $agent );

		$html = $this->render();

		$this->assertStringContainsString( 'Connect a client', $html );
		$this->assertStringContainsString( esc_html( rest_url( 'steadhand/mcp' ) ), $html, 'The endpoint.' );
		$this->assertStringContainsString( 'Streamable HTTP', $html );
		$this->assertStringContainsString( esc_html( 'HTTP Basic: the agent\'s username and one of its Application Passwords' ), $html );
		$this->assertStringContainsString( '<code>help-facts</code>', $html, 'The username.' );
		$this->assertStringContainsString( '<pre><code>' . $this->escaped_command( 'BASE64_OF_USERNAME_AND_PASSWORD' ) . '</code></pre>', $html );
		$this->assertStringContainsString( esc_html( 'The name after "http" is this site\'s connector name in Claude Code. Each site needs its own name. If Claude Code says the name already exists, remove that connector first with "claude mcp remove" and the name, or use another name.' ), $html );
		$this->assertStringNotContainsString( 'mcp add --transport http steadhand "', $html, 'The fixed name is gone.' );
		$this->assertStringContainsString( esc_html( 'Ask the client to call the tool' ), $html );
		$this->assertStringContainsString( '<code>steadhand-get-site-info</code>', $html );
		$this->assertStringContainsString( 'notice notice-warning inline', $html );
		$this->assertStringContainsString( esc_html( 'The command and the header contain the agent\'s password in a form anyone can decode.' ), $html );
		$this->assertStringContainsString( esc_html( 'A connection\'s password is shown once, when the connection is added.' ), $html );
	}

	public function test_the_detail_view_never_shows_a_password_or_a_real_header_value(): void {
		$this->as_user( $this->admin() );
		$result = $this->handler->create( $this->nonce( AgentsHandler::ACTION_CREATE ), 'detail-secret', 'Secret test' );
		$this->assertSame( 'created', $result['code'] );
		$login    = $result['secret']['username'];
		$password = $result['secret']['password'];
		$stripped = preg_replace( '/\s+/', '', $password ) ?? '';
		$created  = (int) $result['user_id'];

		// A later GET of the detail view: a new screen, as a new request would have.
		$this->screen              = new AgentsScreen( $this->handler );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->as_admin_viewing( $created );
		$html = $this->render();

		$this->assertStringContainsString( 'Connect a client', $html );
		$this->assertStringNotContainsString( $password, $html );
		$this->assertStringNotContainsString( $stripped, $html );
		$this->assertStringNotContainsString( base64_encode( $login . ':' . $password ), $html ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test: the value the detail view must not show.
		$this->assertSame( array(), $this->real_header_values( $html ), 'No Authorization header with a real value.' );
	}

	public function test_the_one_time_panel_after_create_shows_the_finished_command_and_header_that_decode_to_the_credentials(): void {
		$this->as_user( $this->admin() );
		$this->assertNull(
			$this->post(
				AgentsHandler::ACTION_CREATE,
				array(
					'_wpnonce' => $this->nonce( AgentsHandler::ACTION_CREATE ),
					'username' => 'panel-agent',
					'label'    => 'Panel test',
				)
			)
		);

		$html     = $this->render();
		$password = $this->password_on_screen( $html );
		$this->assertNotSame( '', $password );

		$expected = base64_encode( 'panel-agent:' . $password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test: the expected header value.
		$this->assertStringContainsString( 'Connect Claude Code', $html );
		$this->assertStringContainsString( '<pre><code>' . $this->escaped_command( $expected ) . '</code></pre>', $html );
		$this->assertStringContainsString( esc_html( 'mcp add --transport http ' . $this->connector() . ' "' ), $html, 'The name comes from this site\'s home URL.' );
		$this->assertStringNotContainsString( 'mcp add --transport http steadhand "', $html );
		$this->assertStringContainsString( esc_html( 'The name after "http" is this site\'s connector name in Claude Code. Each site needs its own name. If Claude Code says the name already exists, remove that connector first with "claude mcp remove" and the name, or use another name.' ), $html );
		$this->assertStringContainsString( 'Authorization: Basic ' . $expected, $html, 'The header line under Other MCP clients.' );
		$this->assertStringContainsString( 'This command and this header are shown once, with the password. They cannot be shown again.', $html );

		$values = $this->real_header_values( $html );
		$this->assertCount( 2, $values, 'The command and the header line.' );
		foreach ( $values as $value ) {
			$this->assertSame( $expected, $value );
			$this->assertSame( 'panel-agent:' . $password, base64_decode( $value, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test: decodes the value the panel shows.
		}
	}

	public function test_the_one_time_panel_after_add_password_shows_the_finished_command_and_header(): void {
		$agent = $this->agent( 'panel-second' );
		$this->as_user( $this->admin() );
		$this->assertNull(
			$this->post(
				AgentsHandler::ACTION_ADD_PASSWORD,
				array(
					'user_id'  => (string) $agent,
					'_wpnonce' => $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ),
					'label'    => 'Second',
				)
			)
		);

		$html     = $this->render();
		$password = $this->password_on_screen( $html );
		$this->assertNotSame( '', $password );

		$expected = base64_encode( 'panel-second:' . $password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test: the expected header value.
		$this->assertStringContainsString( '<pre><code>' . $this->escaped_command( $expected ) . '</code></pre>', $html );
		$values = $this->real_header_values( $html );
		$this->assertCount( 2, $values );
		foreach ( $values as $value ) {
			$this->assertSame( $expected, $value );
		}
	}

	public function test_the_list_and_the_add_view_show_no_command_and_no_authorization_text(): void {
		$this->agent( 'help-list' );
		$this->as_user( $this->admin() );

		$list = $this->render();
		$this->assertStringNotContainsString( 'claude mcp add', $list );
		$this->assertStringNotContainsString( 'Authorization:', $list );
		$this->assertStringNotContainsString( 'Connect a client', $list );

		$_GET = array( 'view' => 'new' );
		$add  = $this->render();
		$this->assertStringContainsString( 'Create an agent', $add );
		$this->assertStringNotContainsString( 'claude mcp add', $add );
		$this->assertStringNotContainsString( 'Authorization:', $add );
	}

	public function test_a_disabled_agent_is_told_it_cannot_connect_until_it_is_enabled(): void {
		$agent = $this->agent( 'help-disabled', 1 );
		$this->as_user( $this->admin() );
		$this->handler->disable( $this->nonce( AgentsHandler::ACTION_DISABLE, $agent ), $agent );
		$this->as_admin_viewing( $agent );

		$html = $this->render();

		$this->assertStringContainsString( 'This agent is disabled, so it cannot connect until it is enabled.', $html );
		$this->assertStringContainsString( 'Connect a client', $html );
	}

	public function test_an_enabled_agent_has_no_disabled_sentence_in_the_connect_section(): void {
		$agent = $this->agent( 'help-enabled' );
		$this->as_admin_viewing( $agent );

		$this->assertStringNotContainsString( 'cannot connect until it is enabled', $this->render() );
	}

	public function test_an_unsafe_login_gets_no_command_in_the_detail_view_or_the_one_time_panel(): void {
		// WordPress strips $, double quotes, backticks and backslashes from a login it creates, so the login is written directly, as a login
		// created elsewhere could be.
		global $wpdb;
		$agent = $this->agent( 'unsafe-seed' );
		$login = 'unsafe$agent';
		$wpdb->update( $wpdb->users, array( 'user_login' => $login ), array( 'ID' => $agent ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a login WordPress would not write.
		clean_user_cache( $agent );

		$this->as_admin_viewing( $agent );
		$detail = $this->render();
		$this->assertStringContainsString( 'The command cannot be shown safely for this username or address', $detail );
		$this->assertStringNotContainsString( 'claude mcp add', $detail );
		$this->assertSame( array(), $this->real_header_values( $detail ) );

		$this->as_user( $this->admin() );
		$this->assertNull(
			$this->post(
				AgentsHandler::ACTION_ADD_PASSWORD,
				array(
					'user_id'  => (string) $agent,
					'_wpnonce' => $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ),
					'label'    => 'Unsafe',
				)
			)
		);
		$panel    = $this->render();
		$password = $this->password_on_screen( $panel );
		$this->assertNotSame( '', $password );
		$this->assertStringContainsString( 'The command cannot be shown safely for this username or address', $panel );
		$this->assertStringNotContainsString( 'claude mcp add', $panel );
		$this->assertSame( array( base64_encode( $login . ':' . $password ) ), $this->real_header_values( $panel ), 'Only the header value.' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test: the expected header value.
	}

	public function test_connector_name_follows_the_rule_for_the_examples(): void {
		$cases = array(
			'https://example.com'           => 'steadhand-example-com',
			'https://www.Example.com/'      => 'steadhand-example-com',
			'https://example.com/blog/'     => 'steadhand-example-com-blog',
			'https://example.com/Blog'      => 'steadhand-example-com-blog',
			'http://[::1]:8080'             => 'steadhand-1-8080',
			'http://localhost:8888'         => 'steadhand-localhost-8888',
			'https://xn--bcher-kva.example' => 'steadhand-xn-bcher-kva-example',
			"https://b\u{00fc}cher.example" => 'steadhand-b-cher-example', // The two bytes of ü are one run outside a-z0-9, so one "-".
			''                              => 'steadhand',
			'not a url'                     => 'steadhand',
			'https://www./'                 => 'steadhand',
		);
		foreach ( $cases as $home => $expected ) {
			$this->assertSame( $expected, AgentsScreen::connector_name( $home ), 'Home URL: ' . bin2hex( $home ) );
		}
	}

	public function test_connector_name_is_capped_at_64_characters_and_never_ends_in_a_dash(): void {
		// "steadhand-" is 10 characters, so a 100-character host keeps 54 of its characters.
		$this->assertSame( 'steadhand-' . str_repeat( 'a', 54 ), AgentsScreen::connector_name( 'https://' . str_repeat( 'a', 100 ) . '.example' ) );
		// Here the 64th character is the "-" after the host, which is then trimmed.
		$this->assertSame( 'steadhand-' . str_repeat( 'a', 53 ), AgentsScreen::connector_name( 'https://' . str_repeat( 'a', 53 ) . '.example' ) );
	}

	public function test_connector_name_is_always_plain_letters_digits_and_dashes_even_for_hostile_urls(): void {
		$hostile = array(
			'https://example.com/"; rm -rf $(id) `x` | ; ',
			"https://exa mple.com/\nline\r\n\t",
			'https://ex`ample.com/$(whoami)',
			'https://user:pa\'ss@example.com:99999/a b;c|d&e',
			'https://example.com/\\"quoted\\"',
			'https://[::1]:8080/x',
			'https://ex' . "\x00" . 'ample.com',
			'javascript:alert(1)',
			"https://b\u{00fc}cher.example/\u{2603}",
			'https://' . str_repeat( '!', 200 ),
			'https://' . str_repeat( 'a.', 80 ) . 'example',
		);
		foreach ( $hostile as $home ) {
			$name = AgentsScreen::connector_name( $home );
			$this->assertMatchesRegularExpression( '/\A[a-z0-9-]+\z/', $name, 'Home URL: ' . bin2hex( $home ) );
			$this->assertLessThanOrEqual( 64, strlen( $name ) );
			$this->assertStringStartsWith( 'steadhand', $name );
			$this->assertFalse( str_ends_with( $name, '-' ), 'Home URL: ' . bin2hex( $home ) );
		}
	}

	public function test_the_safety_decision_refuses_each_unsafe_character_in_either_value_and_allows_plain_ones(): void {
		$endpoint = 'https://example.org/wp-json/steadhand/mcp';

		$this->assertTrue( AgentsScreen::command_is_safe( 'agent-1', $endpoint ) );
		$this->assertTrue( AgentsScreen::command_is_safe( 'Claude Desktop', $endpoint ), 'A space is not in the unsafe set: the username is only ever encoded.' );

		foreach ( array( '"', '`', '$', '\\', "\n", "\t", "\x00", "\x7F", ':' ) as $bad ) {
			$this->assertFalse( AgentsScreen::command_is_safe( 'agent' . $bad, $endpoint ), 'Username with ' . bin2hex( $bad ) );
			$this->assertFalse( AgentsScreen::command_is_safe( 'agent', $endpoint . $bad ), 'Endpoint with ' . bin2hex( $bad ) );
		}
	}

	public function test_the_endpoint_allowlist_refuses_every_character_outside_the_plain_set(): void {
		$bad_characters = array( '!', '%', '#', ';', '|', "'", ' ', '(', '*', '"', '`', '$', '\\', '@', '[', '<', '>', "\u{00E9}", "\n", "\t", "\x7F" );
		foreach ( $bad_characters as $bad ) {
			$this->assertFalse( AgentsScreen::command_is_safe( 'agent', 'https://example.org/wp-json/' . $bad . 'steadhand/mcp' ), 'Path with ' . bin2hex( $bad ) );
			$this->assertFalse( AgentsScreen::command_is_safe( 'agent', 'https://example.org/wp-json/steadhand/mcp?x=' . $bad ), 'Query with ' . bin2hex( $bad ) );
			$this->assertFalse( AgentsScreen::command_is_safe( 'agent', 'https://ex' . $bad . 'ample.org/wp-json/steadhand/mcp' ), 'Host with ' . bin2hex( $bad ) );
		}
	}

	public function test_the_endpoint_allowlist_refuses_other_schemes_and_ipv6_hosts(): void {
		foreach ( array( 'ftp://example.org/wp-json/steadhand/mcp', 'https://[::1]/wp-json/steadhand/mcp', 'javascript:alert(1)', 'http:/example.org/steadhand/mcp' ) as $endpoint ) {
			$this->assertFalse( AgentsScreen::command_is_safe( 'agent', $endpoint ), $endpoint );
		}
	}

	public function test_the_endpoint_allowlist_accepts_the_plain_forms_a_site_gives(): void {
		foreach ( array(
			'https://example.org/wp-json/steadhand/mcp',
			'http://localhost:8888/wp-json/steadhand/mcp',
			'https://example.org/sub-dir/index.php?rest_route=/steadhand/mcp',
			'https://example.org/?rest_route=/steadhand/mcp&x=1',
		) as $endpoint ) {
			$this->assertTrue( AgentsScreen::command_is_safe( 'agent', $endpoint ), $endpoint );
		}
	}

	public function test_the_endpoint_is_always_in_double_quotes_in_the_command(): void {
		$agent = $this->agent( 'help-quote' );
		$this->as_admin_viewing( $agent );

		$plain = $this->render();
		$this->assertStringContainsString( esc_html( $this->connector() . ' "https://example.org/wp-json/steadhand/mcp" --header' ), $plain );
		$this->assertStringNotContainsString( $this->connector() . ' https://', $plain, 'A plain endpoint is quoted too.' );

		$this->endpoint_override = 'https://example.org/wp-json/steadhand/mcp?x=1';
		$query                   = $this->render();
		$this->assertStringContainsString( esc_html( $this->connector() . ' "https://example.org/wp-json/steadhand/mcp?x=1" --header' ), $query );
	}

	public function test_an_endpoint_with_angle_brackets_gets_no_command_and_is_escaped_in_the_page(): void {
		$agent                   = $this->agent( 'help-escape-angle' );
		$this->endpoint_override = 'https://example.org/<b>x</b>/steadhand/mcp';
		$this->as_admin_viewing( $agent );

		$html = $this->render();

		$this->assertStringNotContainsString( '<b>x</b>', $html );
		$this->assertStringContainsString( esc_html( 'https://example.org/<b>x</b>/steadhand/mcp' ), $html );
		// Angle brackets are outside the allowlist, so no command is printed.
		$this->assertStringNotContainsString( 'claude mcp add', $html );
		$this->assertStringContainsString( 'The command cannot be shown safely for this username or address', $html );
	}

	public function test_an_endpoint_with_history_and_cmd_expansion_characters_gets_no_command_in_the_panel_or_the_detail_view(): void {
		// '!!' is bash and zsh history expansion inside double quotes, and '%' is variable expansion in Windows cmd.
		$this->endpoint_override = 'https://example.org/!!/wp-json/steadhand/mcp%PATH%';
		$agent                   = $this->agent( 'bang-agent', 1 );
		$this->as_user( $this->admin() );
		$this->assertNull(
			$this->post(
				AgentsHandler::ACTION_ADD_PASSWORD,
				array(
					'user_id'  => (string) $agent,
					'_wpnonce' => $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ),
					'label'    => 'Bang',
				)
			)
		);

		$panel    = $this->render();
		$password = $this->password_on_screen( $panel );
		$this->assertNotSame( '', $password );
		$this->assertStringNotContainsString( 'claude mcp add', $panel );
		$this->assertStringContainsString( 'The command cannot be shown safely for this username or address, so only the endpoint and the header value are shown here.', $panel );
		$this->assertStringContainsString( esc_html( 'https://example.org/!!/wp-json/steadhand/mcp%PATH%' ), $panel, 'The facts still show the endpoint.' );
		$this->assertSame( array( base64_encode( 'bang-agent:' . $password ) ), $this->real_header_values( $panel ), 'The header value is still shown.' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test: the expected header value.

		// A later GET of the detail view: a new screen, as a new request would have, so the panel's outcome is not held over.
		$this->screen = new AgentsScreen( $this->handler );
		$this->as_admin_viewing( $agent );
		$detail = $this->render();
		$this->assertStringNotContainsString( 'claude mcp add', $detail, 'The detail view prints no placeholder command either.' );
		$this->assertStringContainsString( 'The command cannot be shown safely for this username or address', $detail );
		$this->assertSame( array(), $this->real_header_values( $detail ) );
	}

	public function test_a_login_with_a_colon_gets_no_command_and_no_header_value_in_the_panel(): void {
		// HTTP Basic reads the username up to its first colon, so no header can be built for this login. It is written directly.
		$agent = $this->agent( 'colon-seed' );
		$this->set_login_directly( $agent, 'colon:agent' );

		$this->as_admin_viewing( $agent );
		$detail = $this->render();
		$this->assertStringNotContainsString( 'claude mcp add', $detail );
		$this->assertSame( array(), $this->real_header_values( $detail ) );

		$this->as_user( $this->admin() );
		$this->assertNull(
			$this->post(
				AgentsHandler::ACTION_ADD_PASSWORD,
				array(
					'user_id'  => (string) $agent,
					'_wpnonce' => $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ),
					'label'    => 'Colon',
				)
			)
		);

		$panel    = $this->render();
		$password = $this->password_on_screen( $panel );
		$this->assertNotSame( '', $password );
		$this->assertStringContainsString( 'The header cannot be built for this username, because HTTP Basic reads the username only up to its first colon. So neither the command nor the header value is shown here.', $panel );
		$this->assertStringNotContainsString( 'claude mcp add', $panel );
		$this->assertStringNotContainsString( 'Send this header on every request:', $panel, 'The panel has no header line (the detail view has the label text, not a value).' );
		$this->assertSame( array(), $this->real_header_values( $panel ) );
		$this->assertStringNotContainsString( base64_encode( 'colon:agent:' . $password ), $panel ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test: the value that must not be shown.
		$this->assertStringNotContainsString( 'shown once, with the password', $panel );
	}

	public function test_the_scope_project_warning_is_in_the_detail_view_and_the_one_time_panel(): void {
		$sentence = 'Do not add --scope project to the command: that writes the password into a .mcp.json file in the current folder, where it can be committed to a repository.';
		$agent    = $this->agent( 'scope-agent', 1 );

		$this->as_admin_viewing( $agent );
		$this->assertStringContainsString( esc_html( $sentence ), $this->render(), 'The detail view.' );

		$this->as_user( $this->admin() );
		$this->assertNull(
			$this->post(
				AgentsHandler::ACTION_ADD_PASSWORD,
				array(
					'user_id'  => (string) $agent,
					'_wpnonce' => $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ),
					'label'    => 'Scope',
				)
			)
		);
		$this->assertStringContainsString( esc_html( $sentence ), $this->render(), 'The one-time panel.' );
	}

	public function test_the_connection_sentence_points_at_the_add_form_when_that_form_is_printed(): void {
		$agent = $this->agent( 'sentence-add' );
		$this->as_admin_viewing( $agent );

		$html = $this->render();

		$this->assertStringContainsString( 'If you no longer have it, add a new connection above and revoke the old one.', $html );
		$this->assertStringNotContainsString( 'a new connection has to be added', $html );
	}

	public function test_the_connection_sentence_does_not_point_above_when_application_passwords_are_unavailable(): void {
		$agent = $this->agent( 'sentence-unavailable' );
		$this->on( 'wp_is_application_passwords_available', '__return_false', PHP_INT_MAX );
		$this->as_admin_viewing( $agent );

		$html = $this->render();

		$this->assertStringContainsString( 'If you no longer have it, a new connection has to be added and the old one revoked.', $html );
		$this->assertStringNotContainsString( 'add a new connection above', $html );
	}

	public function test_the_connection_sentence_does_not_point_above_for_a_viewer_who_cannot_edit_the_agent(): void {
		$agent = $this->agent( 'sentence-no-edit' );
		$this->on(
			'map_meta_cap',
			static fn( $caps, $cap ) => 'edit_user' === $cap ? array( 'do_not_allow' ) : $caps,
			10
		);
		$this->as_admin_viewing( $agent );

		$html = $this->render();

		$this->assertStringContainsString( 'If you no longer have it, a new connection has to be added and the old one revoked.', $html );
		$this->assertStringNotContainsString( 'add a new connection above', $html );
	}

	/**
	 * Core's nocache_headers() returns before it reads the filter when headers were already sent, and PHPUnit's own output has sent them in
	 * the shared process. So this runs in its own process, as core's header tests do, and counts the calls of the nocache_headers filter.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_create_and_add_password_responses_are_sent_uncached_and_a_plain_get_is_not_required_to_be(): void {
		// core applies the nocache_headers filter inside wp_get_nocache_headers(), which nocache_headers() calls.
		$calls = 0;
		$this->on(
			'nocache_headers',
			static function ( $headers ) use ( &$calls ) {
				++$calls;
				return $headers;
			}
		);

		$this->as_user( $this->admin() );
		$this->assertSame(
			'loaded',
			$this->load_post(
				AgentsHandler::ACTION_CREATE,
				array(
					'_wpnonce' => $this->nonce( AgentsHandler::ACTION_CREATE ),
					'username' => 'nocache-agent',
					'label'    => 'Cache test',
				)
			)
		);
		$this->assertGreaterThan( 0, $calls, 'The create response that shows a password is sent with no-cache headers.' );

		$agent = $this->agent( 'nocache-second' );
		$calls = 0;
		$this->assertSame(
			'loaded',
			$this->load_post(
				AgentsHandler::ACTION_ADD_PASSWORD,
				array(
					'user_id'  => (string) $agent,
					'_wpnonce' => $this->nonce( AgentsHandler::ACTION_ADD_PASSWORD, $agent ),
					'label'    => 'Cache second',
				)
			)
		);
		$this->assertGreaterThan( 0, $calls, 'The add-password response that shows a password is sent with no-cache headers.' );

		// A plain GET of the list shows no password, and load() sends no headers for it. Asserted as the code does it.
		$calls                     = 0;
		$this->screen              = new AgentsScreen( $this->handler ); // A new request: the POST's outcome is not held over.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST                     = array();
		$this->screen->load();
		$this->assertSame( 0, $calls, 'A GET of the list sends no no-cache headers, because it has no password to protect.' );
	}

	public function test_an_endpoint_with_a_double_quote_gets_no_command_and_is_escaped_in_the_facts(): void {
		$agent                   = $this->agent( 'help-escape-quote' );
		$this->endpoint_override = 'https://example.org/"<i>/steadhand/mcp';
		$this->as_admin_viewing( $agent );

		$html = $this->render();

		$this->assertStringNotContainsString( '<i>', $html );
		$this->assertStringContainsString( esc_html( 'https://example.org/"<i>/steadhand/mcp' ), $html );
		$this->assertStringNotContainsString( 'claude mcp add', $html );
		$this->assertStringContainsString( 'The command cannot be shown safely for this username or address', $html );
	}

	public function test_a_get_with_the_success_code_in_the_query_string_shows_no_password_command_or_header(): void {
		$this->as_user( $this->admin() );
		$result = $this->handler->create( $this->nonce( AgentsHandler::ACTION_CREATE ), 'reload-agent', 'Reload test' );
		$this->assertSame( 'created', $result['code'] );
		$password = $result['secret']['password'];
		$login    = $result['secret']['username'];
		$created  = (int) $result['user_id'];

		$this->screen = new AgentsScreen( $this->handler );
		$this->as_user( $this->admin() );

		$detail = $this->render_with_query(
			array(
				'agent'  => (string) $created,
				'agents' => 'created',
			)
		);

		$add = $this->render_with_query(
			array(
				'view'   => 'new',
				'agents' => 'password_added',
			)
		);

		foreach ( array( $detail, $add ) as $html ) {
			$this->assertStringNotContainsString( $password, $html );
			$this->assertStringNotContainsString( base64_encode( $login . ':' . $password ), $html ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test: the value a reload must not show.
			$this->assertSame( array(), $this->real_header_values( $html ) );
			$this->assertStringNotContainsString( 'shown once, with the password', $html );
		}

		// The detail view keeps its placeholder command, which has no value. The add view has no command at all.
		$this->assertStringContainsString( 'BASE64_OF_USERNAME_AND_PASSWORD', $detail );
		$this->assertStringNotContainsString( 'claude mcp add', $add );
	}

	public function test_the_row_action_fires_once_and_after_the_connect_section_and_the_disable_section(): void {
		$agent = $this->agent( 'help-hook', 1 );
		$calls = 0;
		$this->on(
			'steadhand_admin_agent_row',
			static function () use ( &$calls ): void {
				++$calls;
				echo '<!--row-hook-->';
			}
		);
		$this->as_admin_viewing( $agent );

		$html = $this->render();

		$this->assertSame( 1, $calls, 'The action fires once.' );
		$this->assertSame( 1, substr_count( $html, '<!--row-hook-->' ) );
		$connect  = strpos( $html, 'Connect a client' );
		$disable  = strpos( $html, 'Disable or delete' );
		$row_hook = strpos( $html, '<!--row-hook-->' );
		$this->assertIsInt( $connect );
		$this->assertIsInt( $disable );
		$this->assertIsInt( $row_hook );
		$this->assertGreaterThan( $connect, $disable, 'The disable section follows the connect section.' );
		$this->assertGreaterThan( $disable, $row_hook, 'The row action stays last.' );
	}

	/**
	 * Renders the page for a GET with the given query values, as a new request would.
	 *
	 * @param array<string, string> $query The query values, besides the page.
	 * @return string
	 */
	private function render_with_query( array $query ): string {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array_merge( array( 'page' => AgentsScreen::SLUG ), $query );

		return $this->render();
	}

	/**
	 * Makes an administrator the current user and points the GET at one agent's detail view.
	 *
	 * @param int $agent The agent.
	 * @return void
	 */
	private function as_admin_viewing( int $agent ): void {
		wp_set_current_user( $this->admin() );
		$_GET                      = array( 'agent' => (string) $agent );
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/**
	 * Makes the given user the current user.
	 *
	 * @param int $id The user.
	 */
	private function as_user( int $id ): void {
		wp_set_current_user( $id );
	}
}
