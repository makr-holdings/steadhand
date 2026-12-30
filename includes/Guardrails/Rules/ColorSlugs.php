<?php
/**
 * Refuses a core block whose color or gradient slug is not in the site's palette.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Guardrails\Rules;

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
 * - Every block whose name starts with core/, at any depth. Freeform HTML (a null block name) and other namespaces are skipped.
 * - Five attributes, when each is a non-empty string: backgroundColor, textColor, borderColor and overlayColor must equal a
 *   slug of the color palette; gradient must equal a slug of the gradients list. The match is exact and case-sensitive.
 * - The palette is every slug of every origin (default, theme and custom). It is read at most once per call, and only when a
 *   checked attribute is found. A read that throws, or a palette that is not an array, refuses the call.
 *
 * What it does NOT check: the style attribute (a hex value there is fine), the saved HTML's has-…-color classes, blocks outside
 * core/, and a slug that a theme switch has made invalid since the content was stored.
 *
 * Order: it runs after ContentLimits and BlockMarkup. A call that either refuses is refused before this rule runs, so the
 * markup it walks is already within the size and nesting limits and structurally valid. The walk uses an explicit stack, and
 * it stops at the first problem found.
 */
final class ColorSlugs implements Rule {

	/** The attributes checked against the color palette, and the attributes checked against the gradients list. */
	private const CHECKED = array(
		'backgroundColor' => 'color',
		'textColor'       => 'color',
		'borderColor'     => 'color',
		'overlayColor'    => 'color',
		'gradient'        => 'gradient',
	);

	/** Most slugs listed in a refusal. */
	private const MAX_LISTED = 60;

	/** Longest slug shown in a refusal, in bytes. */
	private const MAX_SHOWN = 60;

	/** Longest refusal text the engine keeps, in bytes. The list is shortened to fit under it (see refusal()). */
	private const MAX_MESSAGE_BYTES = 500;

	/**
	 * Returns the rule's ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'steadhand/color-slugs';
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

		// The palettes read by this call, by kind ('color' or 'gradient'). Each is read at most once.
		$sets = array();

		foreach ( $context->content as $field => $markup ) {
			if ( ! is_string( $markup ) ) {
				continue;
			}

			// Parsed in document order. The stack holds the blocks still to visit, so the first one is on top.
			$stack = array_reverse( parse_blocks( $markup ) );
			while ( array() !== $stack ) {
				$block = array_pop( $stack );
				if ( ! is_array( $block ) ) {
					continue;
				}

				$name = $block['blockName'] ?? null;
				if ( is_string( $name ) && str_starts_with( $name, 'core/' ) && is_array( $block['attrs'] ?? null ) ) {
					foreach ( self::CHECKED as $attribute => $kind ) {
						$value = $block['attrs'][ $attribute ] ?? null;
						if ( ! is_string( $value ) || '' === $value ) {
							continue;
						}

						if ( ! array_key_exists( $kind, $sets ) ) {
							$sets[ $kind ] = $this->read( $kind );
						}

						if ( null === $sets[ $kind ] ) {
							return Result::block( $this->unchecked() );
						}

						if ( ! isset( $sets[ $kind ][ $value ] ) ) {
							return Result::block( $this->refusal( (string) $field, $name, $attribute, $value, $kind, $sets[ $kind ] ) );
						}
					}
				}

				$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
				foreach ( array_reverse( $inner ) as $child ) {
					$stack[] = $child;
				}
			}
		}

		return Result::allow();
	}

	/**
	 * The slugs of one palette, as a set. Null when the palette cannot be read.
	 *
	 * The palette is normally keyed by origin (default, theme, custom), each a list of entries. A flat list of entries is also
	 * accepted. Only an entry with a non-empty string slug counts.
	 *
	 * @param string $kind 'color' for the palette, 'gradient' for the gradients list.
	 * @return array<string, true>|null
	 */
	private function read( string $kind ): ?array {
		try {
			$settings = wp_get_global_settings( array( 'color', 'gradient' === $kind ? 'gradients' : 'palette' ) );
		} catch ( \Throwable ) {
			return null;
		}

		if ( ! is_array( $settings ) ) {
			return null;
		}

		$set = array();
		foreach ( $settings as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}

			if ( $this->is_entry( $group ) ) {
				$set[ $group['slug'] ] = true;
				continue;
			}

			foreach ( $group as $entry ) {
				if ( is_array( $entry ) && $this->is_entry( $entry ) ) {
					$set[ $entry['slug'] ] = true;
				}
			}
		}

		return $set;
	}

	/**
	 * Whether an array is one palette entry: it has a non-empty string slug.
	 *
	 * @param array<mixed> $value The array.
	 * @return bool
	 */
	private function is_entry( array $value ): bool {
		return isset( $value['slug'] ) && is_string( $value['slug'] ) && '' !== $value['slug'];
	}

	/**
	 * The refusal for a slug the palette does not have. The message names the field, the block, the attribute and the slug, then
	 * lists the valid slugs, sorted. The list is shortened when the text would pass the engine's byte limit, and it says so.
	 *
	 * @param string             $field     Content field name.
	 * @param string             $block     Block name, core/ prefixed.
	 * @param string             $attribute The attribute that holds the slug.
	 * @param string             $slug      The slug the call sent.
	 * @param string             $kind      'color' or 'gradient'.
	 * @param array<string,true> $valid     The valid slugs, as a set.
	 * @return string
	 */
	private function refusal( string $field, string $block, string $attribute, string $slug, string $kind, array $valid ): string {
		$names = array_map( 'strval', array_keys( $valid ) );
		sort( $names, SORT_STRING );

		$field = $this->plain( $field, '.' );
		$block = $this->plain( $block, '/' );
		$shown = $this->shown( $slug );

		$total = count( $names );
		$count = min( self::MAX_LISTED, $total );
		while ( true ) {
			$text = $this->message( $field, $block, $attribute, $shown, $kind, array_slice( $names, 0, $count ), $total );
			if ( strlen( $text ) <= self::MAX_MESSAGE_BYTES || 0 === $count ) {
				return $text;
			}

			--$count;
		}
	}

	/**
	 * Builds the refusal text with the first slugs of the list.
	 *
	 * @param string   $field     Content field name.
	 * @param string   $block     Block name.
	 * @param string   $attribute Attribute name.
	 * @param string   $shown     The offending slug as shown, or the placeholder.
	 * @param string   $kind      'color' or 'gradient'.
	 * @param string[] $listed    The valid slugs to list, sorted, from the start of the full list.
	 * @param int      $total     How many valid slugs the palette has.
	 * @return string
	 */
	private function message( string $field, string $block, string $attribute, string $shown, string $kind, array $listed, int $total ): string {
		$is_color = 'color' === $kind;
		$cut      = $total - count( $listed );

		if ( 0 === $total ) {
			$list = $is_color
				? __( 'The site has no color slugs.', 'steadhand' )
				: __( 'The site has no gradient slugs.', 'steadhand' );
		} elseif ( array() === $listed ) {
			$list = $is_color
				? __( 'The site has color slugs, but they are not listed here because the text would be too long.', 'steadhand' )
				: __( 'The site has gradient slugs, but they are not listed here because the text would be too long.', 'steadhand' );
		} else {
			$list = sprintf(
				/* translators: 1: 'color' or 'gradient'. 2: comma-separated slugs, sorted. */
				__( 'Valid %1$s slugs: %2$s.', 'steadhand' ),
				$is_color ? __( 'color', 'steadhand' ) : __( 'gradient', 'steadhand' ),
				implode( ', ', $listed )
			);

			if ( $cut > 0 ) {
				$list .= ' ' . sprintf(
					/* translators: %d: number of valid slugs that are not listed. */
					_n( 'The list is cut: %d more slug is not shown.', 'The list is cut: %d more slugs are not shown.', $cut, 'steadhand' ),
					$cut
				);
			}
		}

		return sprintf(
			/* translators: 1: content field name, such as post_content. 2: block name, such as core/group. 3: attribute name, such as backgroundColor. 4: the slug the call sent, or (not shown). 5: the list of valid slugs, or the statement that there are none. */
			__( 'The %1$s field has a block that uses a slug the site does not have. Block %2$s sets %3$s to "%4$s". %5$s Nothing was written. Send the call again with one of the valid slugs above in %3$s.', 'steadhand' ),
			$field,
			$block,
			$attribute,
			$shown,
			$list
		);
	}

	/**
	 * The slug as it may appear in a refusal: itself when it is at most MAX_SHOWN characters of A-Z, a-z, 0-9, _ and -, otherwise
	 * the placeholder. The text the agent sent is never shown as it was sent.
	 *
	 * @param string $slug The slug the call sent.
	 * @return string
	 */
	private function shown( string $slug ): string {
		if ( strlen( $slug ) > self::MAX_SHOWN || 1 !== preg_match( '/^[A-Za-z0-9_-]+\z/', $slug ) ) {
			return __( '(not shown)', 'steadhand' );
		}

		return $slug;
	}

	/**
	 * A field or block name, reduced to the characters it may hold in a refusal, and cut to MAX_SHOWN characters.
	 *
	 * @param string $name  The name.
	 * @param string $extra A character to keep in addition to letters, digits, _ and -.
	 * @return string
	 */
	private function plain( string $name, string $extra ): string {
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
