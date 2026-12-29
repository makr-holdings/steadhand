<?php
/**
 * The list of third-party guardrail rules, as an add-on sees it while registering.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Guardrails;

defined( 'ABSPATH' ) || exit;

/**
 * Handed to listeners of the steadhand_register_guardrails action. Public API.
 */
final class Registry {

	/** Shape of a rule ID: vendor/name in lowercase letters, digits and hyphens. */
	private const ID_PATTERN = '/^[a-z0-9-]{1,40}\/[a-z0-9-]{1,60}\z/';

	/**
	 * Rules in the order they were added.
	 *
	 * @var Rule[]
	 */
	private array $rules = array();

	/**
	 * Whether a rule threw while add() read it. Set for the rest of the request; read by the Engine only.
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Adds a rule.
	 *
	 * Returns false, and adds nothing, when the rule's ID is malformed, starts with steadhand/ (reserved for built-in
	 * rules), or is already used. Those rules are not added, and the calls still run. Never throws.
	 *
	 * A rule whose id() throws is not added either, and add() returns false. That throw is a failure of the registration:
	 * the engine then refuses every agent write in the request, as it does for a listener that throws.
	 *
	 * @param Rule $rule The rule.
	 * @return bool True if the rule was added.
	 */
	public function add( Rule $rule ): bool {
		try {
			$id = $rule->id();
		} catch ( \Throwable ) {
			$this->failed = true;

			return false;
		}

		if ( 1 !== preg_match( self::ID_PATTERN, $id ) || str_starts_with( $id, 'steadhand/' ) ) {
			return false;
		}

		foreach ( $this->rules as $existing ) {
			$existing_id = $this->id_of( $existing );

			// A rule already accepted whose ID cannot be read now: the duplicate check cannot be made, so the rule is not added.
			if ( null === $existing_id ) {
				return false;
			}

			if ( $existing_id === $id ) {
				return false;
			}
		}

		$this->rules[] = $rule;

		return true;
	}

	/**
	 * The rules added so far, in the order they were added.
	 *
	 * @return Rule[]
	 */
	public function rules(): array {
		return $this->rules;
	}

	/**
	 * Whether a rule threw while add() read it, in this request. Read by the Engine. Not for add-ons.
	 *
	 * @internal
	 * @return bool
	 */
	public function failed_to_add(): bool {
		return $this->failed;
	}

	/**
	 * The ID of a rule that is already in the list, or null if it cannot be read now (which is a failure, as for add()).
	 *
	 * @param Rule $rule A rule that was accepted by add().
	 * @return string|null
	 */
	private function id_of( Rule $rule ): ?string {
		try {
			return $rule->id();
		} catch ( \Throwable ) {
			$this->failed = true;

			return null;
		}
	}
}
