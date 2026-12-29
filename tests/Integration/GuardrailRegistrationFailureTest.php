<?php
/**
 * What happens when a listener on steadhand_register_guardrails throws: every write in that request is refused, and reads are not.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Registry;
use Steadhand\Guardrails\Result;
use Steadhand\Guardrails\Rule;
use Steadhand\Plugin;

/**
 * Covers the fail-closed rule for the third-party guardrail registration (docs/HOOKS.md, steadhand_register_guardrails).
 */
final class GuardrailRegistrationFailureTest extends PostWriteTestCase {

	private const UPDATE = 'steadhand/update-post';
	private const GET    = 'steadhand/get-post';

	/** The refusal text for a call made while a guardrail add-on failed to load. */
	private const REFUSAL = "A guardrail add-on failed to load, so this call was refused. Ask the site owner to check the site's plugins.";

	/** The refusal text for a call an add-on made while the guardrails were loading. */
	private const NESTED = 'A guardrail add-on made this call while the guardrails were loading, so it was refused.';

	/** Text that must never appear in a refusal or in a change-log row, because it stands for an exception message. */
	private const MARKER = 'SECRET-MARKER-7431';

	/**
	 * Listeners added by this test, so tearDown() can remove them.
	 *
	 * @var array<int, array{0: string, 1: callable, 2: int}>
	 */
	private array $hooks = array();

	protected function tearDown(): void {
		foreach ( $this->hooks as [ $hook, $callback, $priority ] ) {
			remove_action( $hook, $callback, $priority );
		}
		$this->hooks = array();

		parent::tearDown();
	}

	/**
	 * Adds a listener to steadhand_register_guardrails and remembers it for tearDown().
	 *
	 * @param callable $callback Listener.
	 * @param int      $priority Priority.
	 */
	private function listen( callable $callback, int $priority = 10 ): void {
		add_action( 'steadhand_register_guardrails', $callback, $priority );
		$this->hooks[] = array( 'steadhand_register_guardrails', $callback, $priority );
	}

	/**
	 * Runs one ability call as the current user, through the given Plugin. Calls made through one Plugin share one guardrail
	 * engine, as they do in one real request, where steadhand.php builds a single Plugin.
	 *
	 * @param Plugin               $plugin The request's Plugin.
	 * @param string               $name   Ability name.
	 * @param array<string, mixed> $args   Input.
	 * @return mixed The output, or the refusal.
	 */
	private function call( Plugin $plugin, string $name, array $args ): mixed {
		foreach ( $plugin->registry()->abilities() as $ability ) {
			if ( $ability->name() !== $name ) {
				continue;
			}

			$callbacks = $plugin->registry()->args_for( $ability );
			$allowed   = $callbacks['permission_callback']( $args );
			if ( true !== $allowed ) {
				return $allowed;
			}

			return $callbacks['execute_callback']( $args );
		}

		$this->fail( "No ability named $name." );
	}

	/**
	 * Calls update-post for one post, through the given Plugin.
	 *
	 * @param Plugin $plugin  The request's Plugin.
	 * @param int    $post    Post ID.
	 * @param string $content New content.
	 * @return mixed The output, or the refusal.
	 */
	private function update( Plugin $plugin, int $post, string $content ): mixed {
		return $this->call(
			$plugin,
			self::UPDATE,
			array(
				'id'      => $post,
				'content' => $content,
			)
		);
	}

	/**
	 * Creates a draft owned by the fixture administrator, which the agent may write.
	 */
	private function draft(): int {
		return $this->admin_post( array( 'post_status' => 'draft' ) );
	}

	/**
	 * Asserts that a result is the add-on refusal, with its code, and nothing else.
	 *
	 * @param mixed $result The result of the call.
	 */
	private function assert_add_on_refusal( mixed $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'steadhand_guardrail_blocked', $result->get_error_code() );
		$this->assertStringStartsWith( self::REFUSAL, $result->get_error_message() );
		$this->assertStringNotContainsString( self::MARKER, $result->get_error_message() );
	}

	/**
	 * A listener that throws refuses a real write: the post is unchanged, and the change log holds one blocked row with the refusal.
	 */
	public function test_a_listener_that_throws_refuses_a_write_and_writes_nothing(): void {
		$this->listen(
			static function (): void {
				throw new \RuntimeException( 'Listener failed.' );
			}
		);
		$agent = $this->act_as_agent();

		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => 'Before the call.',
			)
		);

		$before = get_post( $post );

		$result = $this->update( new Plugin(), $post, 'Written by the agent.' );

		$this->assert_add_on_refusal( $result );
		$this->assertSame( 422, $result->get_error_data()['status'], 'The refusal is a 422.' );
		$after = get_post( $post );
		$this->assertSame( $before->post_content, $after->post_content, 'A refused write changes nothing.' );
		$this->assertSame( $before->post_title, $after->post_title );

		$row = $this->latest_row( $agent );
		$this->assertSame( 'steadhand/update-post', $row['ability'] );
		$this->assertSame( 'blocked', $row['result'] );
		$this->assertSame( self::REFUSAL, $row['message'] );
		$this->assertSame( 'steadhand/guardrail-registration: blocked', $row['guardrail_notes'] );
	}

	/**
	 * A rule added by a listener before the throw does not decide the call, and a listener after the throw does not run (counted
	 * in its own body): the refusal is the add-on refusal, not a block from a rule.
	 */
	public function test_a_listener_after_the_throw_does_not_run_and_an_earlier_rule_does_not_decide(): void {
		$allowed_runs = 0;
		$later_runs   = 0;

		$this->listen(
			static function ( Registry $registry ) use ( &$allowed_runs ): void {
				$registry->add(
					new FakeRule(
						'vendor/allow-first',
						static function () use ( &$allowed_runs ): Result {
							++$allowed_runs;
							return Result::allow();
						}
					)
				);
			},
			10
		);
		$this->listen(
			static function (): void {
				throw new \RuntimeException( 'Listener failed.' );
			},
			20
		);
		$this->listen(
			static function ( Registry $registry ) use ( &$later_runs ): void {
				++$later_runs;
				$registry->add(
					new FakeRule(
						'vendor/block-later',
						static fn(): Result => Result::block( 'Blocked by a later listener.' )
					)
				);
			},
			30
		);
		$this->act_as_agent();
		$post   = $this->draft();
		$before = get_post( $post )->post_content;

		$result = $this->update( new Plugin(), $post, 'Written by the agent.' );

		$this->assert_add_on_refusal( $result );
		$this->assertSame( 0, $allowed_runs, 'No rule runs once the registration has failed, not even one added before the throw.' );
		$this->assertSame( 0, $later_runs, 'A listener after the throw does not run.' );
		$this->assertSame( $before, get_post( $post )->post_content );
	}

	/**
	 * Two writes in one request, after a throwing listener, are both refused, and the listener runs only once.
	 */
	public function test_every_write_in_the_request_is_refused_and_the_listener_runs_once(): void {
		$calls = 0;
		$this->listen(
			static function () use ( &$calls ): void {
				++$calls;
				throw new \RuntimeException( 'Listener failed.' );
			}
		);
		$agent = $this->act_as_agent();

		$first = $this->draft();
		$other = $this->draft();

		$plugin = new Plugin();

		$one = $this->update( $plugin, $first, 'First write.' );
		$two = $this->update( $plugin, $other, 'Second write.' );

		$this->assert_add_on_refusal( $one );
		$this->assert_add_on_refusal( $two );
		$this->assertSame( 1, $calls, 'The registration action runs at most once per request.' );
		$this->assertSame( 2, $this->count_rows( $agent ), 'Each refused write is logged.' );
		$this->assertSame( 'blocked', $this->latest_row( $agent )['result'] );
	}

	/**
	 * A throwing listener does not refuse a read in the same request: a write is refused first, then a read of a post succeeds.
	 */
	public function test_a_throwing_listener_does_not_refuse_a_read_in_the_same_request(): void {
		$this->listen(
			static function (): void {
				throw new \RuntimeException( 'Listener failed.' );
			}
		);
		$this->act_as_agent();
		$draft  = $this->draft();
		$post   = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Readable title',
			)
		);
		$plugin = new Plugin();

		$this->assert_add_on_refusal( $this->update( $plugin, $draft, 'Refused.' ) );
		$read = $this->call( $plugin, self::GET, array( 'id' => $post ) );

		$this->assertIsArray( $read, 'A read is not refused by a failed registration.' );
		$this->assertSame( 'Readable title', $read['title'] ?? null );
	}

	/**
	 * Control: with no throwing listener, the same write succeeds. Without this, the refusals above could be a broken fixture.
	 */
	public function test_control_a_write_succeeds_when_no_listener_throws(): void {
		$agent = $this->act_as_agent();
		$post  = $this->draft();

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'      => $post,
				'content' => 'Written by the agent.',
			)
		);

		$this->assertIsArray( $result, 'A write with no failed registration is allowed.' );
		$this->assertStringContainsString( 'Written by the agent.', get_post( $post )->post_content );
		$this->assertSame( 'ok', $this->latest_row( $agent )['result'] );
	}

	/**
	 * A PHP \Error thrown by a listener is handled the same way as an exception.
	 */
	public function test_an_error_thrown_by_a_listener_is_refused_the_same_way(): void {
		$this->listen(
			static function (): void {
				throw new \Error( 'Fatal-like failure.' );
			}
		);
		$this->act_as_agent();
		$post   = $this->draft();
		$before = get_post( $post )->post_content;

		$result = $this->update( new Plugin(), $post, 'Refused.' );

		$this->assert_add_on_refusal( $result );
		$this->assertSame( $before, get_post( $post )->post_content );
	}

	/**
	 * The refusal and the change-log row hold no part of the exception message.
	 */
	public function test_the_refusal_and_the_log_row_hold_no_part_of_the_exception_message(): void {
		$this->listen(
			static function (): void {
				throw new \RuntimeException( 'Database password is SECRET-MARKER-7431' );
			}
		);
		$agent = $this->act_as_agent();
		$post  = $this->draft();

		$result = $this->update( new Plugin(), $post, 'Refused.' );

		$this->assert_add_on_refusal( $result );
		$this->assertStringNotContainsString( 'RuntimeException', $result->get_error_message(), 'The exception class is not returned.' );

		$row = $this->latest_row( $agent );
		foreach ( $row as $column => $value ) {
			$this->assertStringNotContainsString( self::MARKER, (string) $value, "The change-log column $column must not hold the exception message." );
			$this->assertStringNotContainsString( 'RuntimeException', (string) $value, "The change-log column $column must not name the exception class." );
		}
	}

	/**
	 * A rule whose id() throws is not added, and its failed registration refuses a real write: nothing is written, and the
	 * change log holds a blocked row with the add-on refusal.
	 */
	public function test_a_rule_whose_id_throws_refuses_a_real_write(): void {
		$added = null;
		$this->listen(
			static function ( Registry $registry ) use ( &$added ): void {
				$added = $registry->add(
					new class() implements Rule {
						public function id(): string {
							throw new \RuntimeException( 'Id failed.' );
						}

						public function evaluate( Context $context ): Result {
							unset( $context );
							return Result::allow();
						}
					}
				);
			}
		);
		$agent = $this->act_as_agent();

		$post = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => 'Before the call.',
			)
		);

		$before = get_post( $post )->post_content;

		$result = $this->update( new Plugin(), $post, 'Written by the agent.' );

		$this->assertFalse( $added, 'add() returns false for a rule whose id() throws, and does not throw.' );
		$this->assert_add_on_refusal( $result );
		$this->assertSame( $before, get_post( $post )->post_content, 'A refused write changes nothing.' );
		$row = $this->latest_row( $agent );
		$this->assertSame( 'blocked', $row['result'] );
		$this->assertSame( 'steadhand/guardrail-registration: blocked', $row['guardrail_notes'] );
	}

	/**
	 * A rule whose id() works when it is added, but throws on the duplicate check of the next rule, also refuses the write: the
	 * second add() cannot tell whether its ID is taken.
	 */
	public function test_a_rule_whose_id_throws_on_the_duplicate_check_refuses_a_real_write(): void {
		$this->listen(
			function ( Registry $registry ): void {
				$registry->add(
					new class() implements Rule {
						/**
						 * Reads of id() so far.
						 *
						 * @var int
						 */
						private int $calls = 0;

						public function id(): string {
							++$this->calls;
							if ( $this->calls > 1 ) {
								throw new \RuntimeException( 'Id failed on the second read.' );
							}

							return 'vendor/flaky';
						}

						public function evaluate( Context $context ): Result {
							unset( $context );
							return Result::allow();
						}
					}
				);
				$registry->add( new FakeRule( 'vendor/second', static fn(): Result => Result::allow() ) );
			}
		);
		$this->act_as_agent();
		$post   = $this->draft();
		$before = get_post( $post )->post_content;

		$result = $this->update( new Plugin(), $post, 'Written by the agent.' );

		$this->assert_add_on_refusal( $result );
		$this->assertSame( $before, get_post( $post )->post_content );
	}

	/**
	 * Control: a rule with a malformed ID is not added, add() returns false, and the write still succeeds. Only a throw from a
	 * rule's id() refuses writes; the other false returns do not.
	 */
	public function test_control_a_rule_with_an_invalid_id_does_not_refuse_the_write(): void {
		$added = null;
		$this->listen(
			static function ( Registry $registry ) use ( &$added ): void {
				$added = $registry->add( new FakeRule( 'Not A Valid ID', static fn(): Result => Result::block( 'Never applied.' ) ) );
			}
		);
		$agent = $this->act_as_agent();
		$post  = $this->draft();

		$result = $this->execute_ability(
			self::UPDATE,
			array(
				'id'      => $post,
				'content' => 'Written by the agent.',
			)
		);

		$this->assertFalse( $added, 'add() returns false for a malformed ID.' );
		$this->assertIsArray( $result, 'A malformed ID does not refuse writes: the rule is simply not added.' );
		$this->assertSame( 'ok', $this->latest_row( $agent )['result'] );
	}

	/**
	 * An agent write made from inside a listener, while the registration runs, is refused, whether or not any listener throws.
	 * The write is made through the same Plugin as the outer write, so it shares the outer call's engine, as in one request.
	 */
	public function test_a_write_made_from_inside_the_registration_is_refused_without_any_throw(): void {
		$plugin = new Plugin();
		$post   = $this->draft();
		$nested = null;
		$this->listen(
			function () use ( $plugin, &$nested, $post ): void {
				$nested = $this->update( $plugin, $post, 'Written from inside.' );
			}
		);
		$this->act_as_agent();

		$outer = $this->update( $plugin, $post, 'Outer write.' );

		$this->assertWPError( $nested, 'A write made while the registration runs is refused.' );
		$this->assertStringStartsWith( self::NESTED, $nested->get_error_message() );
		$this->assertSame( 422, $nested->get_error_data()['status'] );
		$this->assertIsArray( $outer, 'The outer write runs: no listener threw, and the nested refusal does not fail the registration.' );
		$this->assertStringContainsString( 'Outer write.', get_post( $post )->post_content );
	}
}
