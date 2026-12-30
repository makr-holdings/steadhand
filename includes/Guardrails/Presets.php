<?php
/**
 * The guardrail presets: a fixed list of optional rules, each on or off, stored in one option.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Guardrails;

defined( 'ABSPATH' ) || exit;

/**
 * The presets an administrator turns on and off on the Guardrails screen (SPEC §6.2, D27). The list is fixed in code, and no filter
 * adds a preset in this version. The state is one option, steadhand_presets, an array of id => bool, and every known id is stored
 * in it explicitly.
 *
 * Reading is defensive. A stored value that is not an array gives the defaults; an unknown ID is ignored; a value for a known ID that
 * is not exactly true or false gives that preset's default. Nothing is cached, so a save is seen by the next read.
 */
final class Presets {

	/** The option that stores the state. OptionRules' steadhand_ prefix block keeps every agent from writing it. */
	public const OPTION = 'steadhand_presets';

	/** The Rank Math preset. */
	public const RANK_MATH = 'rank-math-options';

	/** The color slugs preset (D35). */
	public const COLOR_SLUGS = 'color-slugs';

	/** Shape of a preset ID. */
	public const ID_PATTERN = '/^[a-z0-9-]{1,40}\z/';

	/**
	 * The known presets, in display order: ID => default.
	 *
	 * @var array<string, bool>
	 */
	private const DEFAULTS = array(
		self::RANK_MATH   => true,
		self::COLOR_SLUGS => true,
	);

	/**
	 * The IDs of the known presets, in display order.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return array_keys( self::DEFAULTS );
	}

	/**
	 * Whether a preset is on. An unknown ID is off.
	 *
	 * @param string $id The preset ID.
	 * @return bool
	 */
	public static function enabled( string $id ): bool {
		return self::states()[ $id ] ?? false;
	}

	/**
	 * Every known preset with its text and state: id, label, description, default and enabled.
	 *
	 * @return array<int, array{id: string, label: string, description: string, default: bool, enabled: bool}>
	 */
	public static function all(): array {
		$states = self::states();
		$texts  = self::texts();
		$all    = array();

		foreach ( self::DEFAULTS as $id => $default ) {
			$all[] = array(
				'id'          => $id,
				'label'       => $texts[ $id ]['label'],
				'description' => $texts[ $id ]['description'],
				'default'     => $default,
				'enabled'     => $states[ $id ],
			);
		}

		return $all;
	}

	/**
	 * The state of every known preset, as id => bool, read from the option. Defaults fill every value the option does not hold as a
	 * plain true or false.
	 *
	 * @return array<string, bool>
	 */
	public static function states(): array {
		try {
			$stored = get_option( self::OPTION, null );
		} catch ( \Throwable ) {
			// A callback on the option read that throws gives the defaults. The Rank Math preset is on by default, so this fails closed.
			$stored = null;
		}
		$stored = is_array( $stored ) ? $stored : array();

		$states = array();
		foreach ( self::DEFAULTS as $id => $default ) {
			$value         = $stored[ $id ] ?? null;
			$states[ $id ] = is_bool( $value ) ? $value : $default;
		}

		return $states;
	}

	/**
	 * Stores the state. Only known IDs are read, and every known ID is stored as true or false. A value that is not exactly true counts
	 * as off. Returns true only when the option reads back as the state that was stored.
	 *
	 * @param array<string, mixed> $state The state, as id => bool.
	 * @return bool
	 */
	public static function save( array $state ): bool {
		$clean = array();
		foreach ( self::ids() as $id ) {
			$clean[ $id ] = true === ( $state[ $id ] ?? false );
		}

		// update_option() returns false when the value is unchanged, so the stored value is read back instead. A callback that throws
		// on the write or the read makes the save fail, and nothing is reported as saved.
		try {
			update_option( self::OPTION, $clean, true );
			$stored = get_option( self::OPTION, null );
		} catch ( \Throwable ) {
			return false;
		}

		return is_array( $stored ) && $stored === $clean;
	}

	/**
	 * Deletes the option. Called by uninstall.php.
	 *
	 * @return void
	 */
	public static function uninstall(): void {
		delete_option( self::OPTION );
	}

	/**
	 * The label and the description of each known preset, translated when this is called.
	 *
	 * @return array<string, array{label: string, description: string}>
	 */
	private static function texts(): array {
		return array(
			self::RANK_MATH   => array(
				'label'       => __( 'Rank Math options', 'steadhand' ),
				'description' => __( 'Refuses an update-option call for an option whose name starts with rank-math, rankmath or rank_math, in any letter case, while it is on. The main Rank Math settings are stored as structured data, which Steadhand already refuses whatever this preset says. This preset refuses Rank Math\'s plain-text options when other code adds them to the allowlist with the steadhand_allowed_options filter. The built-in allowlist has none of them. Routing SEO data through post meta is not part of this preset, because no tool writes post meta.', 'steadhand' ),
			),
			self::COLOR_SLUGS => array(
				'label'       => __( 'Color slugs', 'steadhand' ),
				'description' => __( 'Refuses a create-post, update-post or edit-blocks call while it is on, when a core block names a text, background, border or overlay color, or a gradient, that the site\'s palette does not have. It checks five attributes of core blocks only, with an exact match. Slugs the post already holds are allowed. Nothing is rewritten: the call is refused, and the message lists as many valid slugs as fit.', 'steadhand' ),
			),
		);
	}
}
