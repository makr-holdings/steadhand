<?php
/**
 * A test-only AdminAction that runs a check while Pipeline::run_admin() executes it, so a test can ask a question from inside that call.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Closure;
use Steadhand\Abilities\Ability;
use Steadhand\Capabilities;
use Steadhand\Pipeline\AdminAction;

/**
 * Its object check allows the call, and execute() runs the check and reports its answer.
 */
final class GuardProbeAdminAction extends Ability implements AdminAction {

	/**
	 * Constructor.
	 *
	 * @param Closure $check Returns the value to report, called from execute().
	 */
	public function __construct( private Closure $check ) {}

	/**
	 * Returns the ability name.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'steadhand/zz-guard-probe-admin';
	}

	/**
	 * Returns the label.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Guard probe (administrator)';
	}

	/**
	 * Returns the description.
	 *
	 * @return string
	 */
	public function description(): string {
		return 'Test-only administrator ability.';
	}

	/**
	 * An empty input schema.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(),
		);
	}

	/**
	 * Output schema.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return array( 'type' => 'object' );
	}

	/**
	 * Annotations of a write.
	 *
	 * @return array{readonly: bool, destructive: bool, idempotent: bool}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => true,
		);
	}

	/**
	 * The Steadhand capability, held by an administrator.
	 *
	 * @return string
	 */
	public function capability(): string {
		return Capabilities::WRITE_DRAFTS;
	}

	/**
	 * Always allows the object.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return bool
	 */
	public function authorize_object( array $input ): bool {
		unset( $input );

		return true;
	}

	/**
	 * Runs the check and reports its answer.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public function execute( array $input ): array|\WP_Error {
		unset( $input );

		return array( 'answer' => ( $this->check )() );
	}
}
