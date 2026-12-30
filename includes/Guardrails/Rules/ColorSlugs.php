<?php
/**
 * Refuses a core block whose color or gradient slug is not in the site's palette.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Guardrails\Rules;

use Steadhand\Abilities\PostReader;
use Steadhand\Guardrails\Context;
use Steadhand\Guardrails\Presets;
use Steadhand\Guardrails\Result;
use Steadhand\Guardrails\Rule;

defined( 'ABSPATH' ) || exit;

/**
 * The Color slugs preset (SPEC §6.2, D35). While the preset is on, a write whose block markup names a color or gradient slug
 * that the site's palette does not have is refused. Nothing is rewritten.
 *
 * What it checks, for each content field:
 * - Each block whose name starts with core/, for five attributes when each holds a non-empty string: backgroundColor, textColor,
 *   borderColor and overlayColor against the color palette, and gradient against the gradients list. The match is exact and
 *   case-sensitive. Freeform HTML and other namespaces are not checked, but a core block inside another block is.
 * - The descendants of a core/group block whose settings.color.palette or settings.color.gradients is a non-empty array are not
 *   checked.
 *   Any other settings value changes nothing.
 * - The valid slugs for a block are the union of the global palette and the block's own palette (settings.blocks.<name> in
 *   theme.json). A slug in either is valid. Only the default, theme and custom origins count. The blocks origin, and any other
 *   string-keyed group, is ignored, because core prints no CSS for those slugs.
 * - A few core/table background values that core still ships CSS for are accepted (BUILT_IN).
 * - A slug the post already holds in its stored content, for the same kind, is tolerated. The stored content is read only when a
 *   slug would otherwise be refused, and only for an existing post. A post that cannot be read tolerates nothing.
 *
 * Palettes are read through a settings callable, at most once per (block name, kind) per call. A read that throws, or a palette
 * that is not an array, refuses the call; it is never taken as empty.
 */
final class ColorSlugs implements Rule {

	/** The rule's ID. */
	public const ID = 'steadhand/color-slugs';

	/** The attributes checked, with the kind of list each one is checked against. */
	private const CHECKED = array(
		'backgroundColor' => 'color',
		'textColor'       => 'color',
		'borderColor'     => 'color',
		'overlayColor'    => 'color',
		'gradient'        => 'gradient',
	);

	/** Values core still ships CSS for, accepted without being in the palette: block name, attribute, values. */
	private const BUILT_IN = array(
		'core/table' => array(
			'backgroundColor' => array( 'subtle-pale-blue', 'subtle-light-gray', 'subtle-pale-green', 'subtle-pale-pink' ),
		),
	);

	/** Origin rank of a palette entry. A lower rank is listed first. */
	private const RANKS = array(
		'custom'  => 0,
		'theme'   => 1,
		'default' => 2,
	);

	/** Rank of an entry in a flat list, which has no origin. */
	private const RANK_FLAT = 3;

	/** Most slugs listed in a refusal. */
	private const MAX_LISTED = 60;

	/** Longest slug or name shown in a refusal, in bytes. */
	private const MAX_SHOWN = 60;

	/** Longest refusal text the engine keeps, in bytes. The list is shortened to fit under it. */
	private const MAX_MESSAGE_BYTES = 500;

	/**
	 * Reads a settings path the way wp_get_global_settings() does. Tests replace it.
	 *
	 * @var \Closure
	 */
	private \Closure $settings;

	/**
	 * Constructor.
	 *
	 * @param callable|null $settings Reads a settings path, fn( array $path, array $options ): mixed. Null uses wp_get_global_settings().
	 */
	public function __construct( ?callable $settings = null ) {
		$this->settings = null === $settings
			? static fn( array $path, array $options ): mixed => wp_get_global_settings( $path, $options )
			: \Closure::fromCallable( $settings );
	}

	/**
	 * Returns the rule's ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Checks every content field.
	 *
	 * @param Context $context The call.
	 * @return Result
	 */
	public function evaluate( Context $context ): Result {
		if ( ! Presets::enabled( Presets::COLOR_SLUGS ) ) {
			return Result::allow();
		}

		$cache  = array();
		$stored = null;

		foreach ( $context->content as $field => $markup ) {
			if ( ! is_string( $markup ) ) {
				continue;
			}

			foreach ( $this->values( $markup ) as list( $block, $attribute, $kind, $value ) ) {
				if ( self::built_in( $block, $attribute, $value ) ) {
					continue;
				}

				$valid = $this->set_for( $block, $kind, $cache );
				if ( null === $valid ) {
					return Result::block( $this->unchecked() );
				}

				if ( isset( $valid[ $value ] ) ) {
					continue;
				}

				$stored ??= $this->stored( $context );
				if ( isset( $stored[ $kind ][ $value ] ) ) {
					continue;
				}

				return Result::block( $this->refusal( (string) $field, $block, $attribute, $value, $kind, $valid ) );
			}
		}

		return Result::allow();
	}

	/**
	 * Every value the rule checks in one markup string, in document order, as [ block name, attribute, kind, value ]. The walk uses
	 * an explicit stack. The descendants of a core block with a non-empty settings attribute are not yielded.
	 *
	 * @param string $markup Block markup.
	 * @return \Generator<int, array{0: string, 1: string, 2: string, 3: string}>
	 */
	private function values( string $markup ): \Generator {
		$stack = array_reverse( parse_blocks( $markup ) );

		while ( array() !== $stack ) {
			$block = array_pop( $stack );
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name     = $block['blockName'] ?? null;
			$attrs    = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$inner    = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$children = true;

			if ( is_string( $name ) && str_starts_with( $name, 'core/' ) ) {
				foreach ( self::CHECKED as $attribute => $kind ) {
					$value = $attrs[ $attribute ] ?? null;
					if ( is_string( $value ) && '' !== $value ) {
						yield array( $name, $attribute, $kind, $value );
					}
				}

				if ( self::holds_palette_settings( $name, $attrs ) ) {
					$children = false;
				}
			}

			if ( $children ) {
				foreach ( array_reverse( $inner ) as $child ) {
					$stack[] = $child;
				}
			}
		}
	}

	/**
	 * Whether a core/group block carries its own color palette or gradients in its settings attribute. Its descendants are then not
	 * checked (SPEC §6.2, limit (h)). Any other settings value, on any block, changes nothing.
	 *
	 * @param string               $name  Block name.
	 * @param array<string, mixed> $attrs The block's attributes.
	 * @return bool
	 */
	private static function holds_palette_settings( string $name, array $attrs ): bool {
		if ( 'core/group' !== $name || ! is_array( $attrs['settings'] ?? null ) ) {
			return false;
		}

		$color = $attrs['settings']['color'] ?? null;
		if ( ! is_array( $color ) ) {
			return false;
		}

		foreach ( array( 'palette', 'gradients' ) as $key ) {
			if ( is_array( $color[ $key ] ?? null ) && array() !== $color[ $key ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The valid slugs for one block and kind: the global palette merged with the block's own, as slug => rank. Null when either
	 * cannot be read.
	 *
	 * @param string               $block The block name, or '' for the global palette.
	 * @param string               $kind  'color' or 'gradient'.
	 * @param array<string, mixed> $cache The reads of this call.
	 * @return array<string, int>|null
	 */
	private function set_for( string $block, string $kind, array &$cache ): ?array {
		$key = 'set|' . $block . '|' . $kind;
		if ( ! array_key_exists( $key, $cache ) ) {
			$global = $this->palette( '', $kind, $cache );
			$own    = '' === $block ? array() : $this->palette( $block, $kind, $cache );

			$cache[ $key ] = ( null === $global || null === $own ) ? null : self::merge( $global, $own );
		}

		return $cache[ $key ];
	}

	/**
	 * One palette as core reports it, read at most once per (block name, kind) in a call. Null when it cannot be read.
	 *
	 * @param string               $block The block name, or '' for the global palette.
	 * @param string               $kind  'color' or 'gradient'.
	 * @param array<string, mixed> $cache The reads of this call.
	 * @return array<string, int>|null
	 */
	private function palette( string $block, string $kind, array &$cache ): ?array {
		$key = 'raw|' . $block . '|' . $kind;
		if ( ! array_key_exists( $key, $cache ) ) {
			$path    = array( 'color', 'gradient' === $kind ? 'gradients' : 'palette' );
			$options = '' === $block ? array() : array( 'block_name' => $block );

			try {
				$settings = ( $this->settings )( $path, $options );
			} catch ( \Throwable ) {
				$settings = null;
			}

			$cache[ $key ] = $this->entries( $settings );
		}

		return $cache[ $key ];
	}

	/**
	 * The slugs of a palette value, as slug => rank. Core's whole settings array, which it returns for a missing path, has a color key:
	 * it is not a palette, so it yields no slugs. Otherwise a flat list of entries counts as a palette, and so does an array keyed by
	 * origin: only the default, theme and custom origins are read, every array element of each that holds a slug counts, and every
	 * other key is ignored, including the blocks origin and any string-keyed group, which print no CSS. An entry counts when its slug
	 * is a non-empty string or an integer. Null when the value is not an array.
	 *
	 * @param mixed $settings The value read.
	 * @param int   $flat     Rank given to a flat entry.
	 * @return array<string, int>|null
	 */
	private function entries( mixed $settings, int $flat = self::RANK_FLAT ): ?array {
		if ( ! is_array( $settings ) ) {
			return null;
		}

		$set = array();

		if ( array_key_exists( 'color', $settings ) ) {
			return $set;
		}

		if ( array_is_list( $settings ) ) {
			foreach ( $settings as $entry ) {
				self::add_entry( $set, $entry, $flat );
			}

			return $set;
		}

		foreach ( self::RANKS as $origin => $rank ) {
			if ( ! isset( $settings[ $origin ] ) || ! is_array( $settings[ $origin ] ) ) {
				continue;
			}

			foreach ( $settings[ $origin ] as $entry ) {
				self::add_entry( $set, $entry, $rank );
			}
		}

		return $set;
	}

	/**
	 * Adds one palette entry's slug to a map, when the entry is an array with a usable slug.
	 *
	 * @param array<string, int> $set   The map.
	 * @param mixed              $entry The entry.
	 * @param int                $rank  The rank.
	 */
	private static function add_entry( array &$set, mixed $entry, int $rank ): void {
		$slug = is_array( $entry ) ? self::slug_of( $entry['slug'] ?? null ) : null;
		if ( null !== $slug ) {
			self::put( $set, $slug, $rank );
		}
	}

	/**
	 * Adds a slug to a map, keeping the lower rank when it is already there.
	 *
	 * @param array<string, int> $set  The map.
	 * @param string             $slug The slug.
	 * @param int                $rank The rank.
	 */
	private static function put( array &$set, string $slug, int $rank ): void {
		$set[ $slug ] = isset( $set[ $slug ] ) ? min( $set[ $slug ], $rank ) : $rank;
	}

	/**
	 * Two maps as one. A slug in both keeps the lower rank.
	 *
	 * @param array<string, int> $first  One map.
	 * @param array<string, int> $second The other map.
	 * @return array<string, int>
	 */
	private static function merge( array $first, array $second ): array {
		foreach ( $second as $slug => $rank ) {
			self::put( $first, (string) $slug, $rank );
		}

		return $first;
	}

	/**
	 * A slug as a string, when it is a non-empty string or an integer. Null otherwise.
	 *
	 * @param mixed $value The slug as read.
	 * @return string|null
	 */
	private static function slug_of( mixed $value ): ?string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}

		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Whether a value is one core still ships CSS for, on that block and attribute.
	 *
	 * @param string $block     Block name.
	 * @param string $attribute Attribute name.
	 * @param string $value     The value.
	 * @return bool
	 */
	private static function built_in( string $block, string $attribute, string $value ): bool {
		return in_array( $value, self::BUILT_IN[ $block ][ $attribute ] ?? array(), true );
	}

	/**
	 * The slugs the post already holds in its stored content, as kind => slug => true. Empty for a call that is not for an existing
	 * post, and when the post cannot be read.
	 *
	 * @param Context $context The call.
	 * @return array<string, array<string, bool>>
	 */
	private function stored( Context $context ): array {
		if ( 'post' !== $context->object_type || $context->object_id <= 0 ) {
			return array();
		}

		$post = PostReader::readable_post( $context->object_id );
		if ( null === $post ) {
			return array();
		}

		$held = array();
		foreach ( $this->values( (string) $post->post_content ) as list( , , $kind, $value ) ) {
			$held[ $kind ][ $value ] = true;
		}

		return $held;
	}

	/**
	 * The refusal for a slug the palette does not have. It names the field, the block, the attribute and the slug, says that nothing
	 * was written, and then lists the valid slugs: custom first, then theme, then default, each sorted. Only names that can be shown
	 * are listed; the others count in the "not shown" number. The list is shortened to fit the engine's byte limit, and it comes last.
	 *
	 * @param string             $field     Content field name.
	 * @param string             $block     Block name, core/ prefixed.
	 * @param string             $attribute The attribute that holds the slug.
	 * @param string             $slug      The slug the call sent.
	 * @param string             $kind      'color' or 'gradient'.
	 * @param array<string, int> $valid     The valid slugs, as slug => rank.
	 * @return string
	 */
	private function refusal( string $field, string $block, string $attribute, string $slug, string $kind, array $valid ): string {
		$names = array();
		foreach ( $valid as $name => $rank ) {
			$names[] = array( (string) $name, $rank );
		}
		usort(
			$names,
			static function ( array $a, array $b ): int {
				if ( $a[1] !== $b[1] ) {
					return $a[1] <=> $b[1];
				}

				return strcmp( $a[0], $b[0] );
			}
		);

		$printable = array();
		foreach ( $names as $name ) {
			if ( null !== self::printable( $name[0] ) ) {
				$printable[] = $name[0];
			}
		}

		$field = self::plain( $field, '.' );
		$block = self::plain( $block, '/' );
		$shown = self::printable( $slug ) ?? __( '(not shown)', 'steadhand' );

		$total = count( $names );
		$count = min( self::MAX_LISTED, count( $printable ) );
		while ( true ) {
			$text = $this->message( $field, $block, $attribute, $shown, $kind, array_slice( $printable, 0, $count ), $total );
			if ( strlen( $text ) <= self::MAX_MESSAGE_BYTES || 0 === $count ) {
				return $text;
			}

			--$count;
		}
	}

	/**
	 * Builds the refusal text with the first printable slugs. The instruction comes before the list, so a cut can only hit the list.
	 *
	 * @param string   $field     Content field name.
	 * @param string   $block     Block name.
	 * @param string   $attribute Attribute name.
	 * @param string   $shown     The offending slug as shown, or the placeholder.
	 * @param string   $kind      'color' or 'gradient'.
	 * @param string[] $listed    The slugs to list, in order.
	 * @param int      $total     How many valid slugs there are, printable or not.
	 * @return string
	 */
	private function message( string $field, string $block, string $attribute, string $shown, string $kind, array $listed, int $total ): string {
		$kind_word = 'color' === $kind ? __( 'color', 'steadhand' ) : __( 'gradient', 'steadhand' );

		$text = sprintf(
			/* translators: 1: content field name, such as post_content. 2: block name, such as core/group. 3: attribute name, such as backgroundColor. 4: the slug the call sent, or (not shown). */
			__( 'The %1$s field has a block that uses a slug the site does not have. Block %2$s sets %3$s to "%4$s". Nothing was written.', 'steadhand' ),
			$field,
			$block,
			$attribute,
			$shown
		);

		if ( 0 === $total ) {
			return $text . ' ' . sprintf(
				/* translators: 1: 'color' or 'gradient'. 2: attribute name, such as textColor. */
				__( 'The site has no %1$s slugs, so remove the %2$s attribute from this block.', 'steadhand' ),
				$kind_word,
				$attribute
			);
		}

		if ( array() === $listed ) {
			return $text . ' ' . sprintf(
				/* translators: 1: 'color' or 'gradient'. 2: attribute name, such as textColor. */
				__( 'Send the call again with a valid %1$s slug in %2$s. The valid slugs cannot be shown here.', 'steadhand' ),
				$kind_word,
				$attribute
			);
		}

		$text .= ' ' . sprintf(
			/* translators: %s: attribute name, such as textColor. */
			__( 'Send the call again with one of the valid slugs below in %s.', 'steadhand' ),
			$attribute
		);

		$text .= ' ' . sprintf(
			/* translators: 1: 'color' or 'gradient'. 2: comma-separated slugs, in order. */
			__( 'Valid %1$s slugs: %2$s.', 'steadhand' ),
			$kind_word,
			implode( ', ', $listed )
		);

		$cut = $total - count( $listed );
		if ( $cut > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of valid slugs that are not listed. */
				_n( 'The list is cut: %d more slug is not shown.', 'The list is cut: %d more slugs are not shown.', $cut, 'steadhand' ),
				$cut
			);
		}

		return $text;
	}

	/**
	 * The slug as it may be printed: itself when it is 1 to 60 characters of A-Z, a-z, 0-9, _ and -, otherwise null.
	 *
	 * @param string $slug The slug.
	 * @return string|null
	 */
	private static function printable( string $slug ): ?string {
		if ( strlen( $slug ) > self::MAX_SHOWN || 1 !== preg_match( '/^[A-Za-z0-9_-]+\z/', $slug ) ) {
			return null;
		}

		return $slug;
	}

	/**
	 * A field or block name, reduced to letters, digits, _ and - plus one extra character, and cut to MAX_SHOWN bytes.
	 *
	 * @param string $name  The name.
	 * @param string $extra The one extra character to keep: '.' for a field, '/' for a block.
	 * @return string
	 */
	private static function plain( string $name, string $extra ): string {
		$kept = (string) preg_replace( '/[^A-Za-z0-9_\-' . preg_quote( $extra, '/' ) . ']/', '', $name );

		return substr( $kept, 0, self::MAX_SHOWN );
	}

	/**
	 * The message for a palette that could not be read. Fails closed.
	 *
	 * @return string
	 */
	private function unchecked(): string {
		return __( 'The color slugs of this call could not be checked, because the site\'s color palette could not be read, so it was refused. Nothing was written. Try again.', 'steadhand' );
	}
}
