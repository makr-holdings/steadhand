<?php
/**
 * Reads the parts of an uploaded image that its header and its decoder do not check: whether a PNG is animated, whether its
 * container is whole (every chunk's CRC, only the chunk types Steadhand accepts, and nothing after IEND), and whether a JPEG
 * has bytes after its end-of-image marker or more scans than a still image needs.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * The readers stay inside the string they are given. Every length is checked against the bytes left before it is used, the
 * walk stops after a fixed number of chunks, and a container that cannot be walked to its end is MALFORMED, never guessed at.
 * A PNG that has bytes after IEND is MALFORMED. A JPEG that has bytes after its end-of-image marker is refused by
 * jpeg_has_trailing_bytes(); a JPEG that cannot be walked to its end is not refused here, as a damaged file is stored.
 */
final class ImageFormat {

	/** The container is a still image. */
	public const STILL = 'still';

	/** The container is animated: a PNG with an acTL chunk. */
	public const ANIMATED = 'animated';

	/** The container cannot be walked to its end. */
	public const MALFORMED = 'malformed';

	/** The most start-of-scan markers a JPEG may have. A progressive JPEG has one per scan. */
	public const MAX_JPEG_SCANS = 50;

	/** The most chunks one container is walked through. Far more than any still image has; a bound, not a format rule. */
	private const MAX_CHUNKS = 4096;

	/**
	 * The PNG chunk types Steadhand accepts. The text and metadata chunks (tEXt, zTXt, iTXt, eXIf) are kept, as the upload rule
	 * stores metadata as sent; any other type makes the container malformed.
	 */
	private const PNG_CHUNKS = array(
		'IHDR',
		'PLTE',
		'IDAT',
		'IEND',
		'tRNS',
		'cHRM',
		'gAMA',
		'iCCP',
		'sBIT',
		'sRGB',
		'cICP',
		'bKGD',
		'hIST',
		'pHYs',
		'sPLT',
		'tIME',
		'tEXt',
		'zTXt',
		'iTXt',
		'eXIf',
		'acTL',
		'fcTL',
		'fdAT',
	);

	/** The eight bytes every PNG starts with. */
	private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

	/** Bytes a PNG chunk takes apart from its data: the length, the type and the CRC. */
	private const PNG_CHUNK_OVERHEAD = 12;

	/**
	 * Reads a PNG container, chunk by chunk, from the signature to the end of IEND. Each chunk's length is read as unsigned, and a
	 * length that is negative (on a 32-bit build) or runs past the end of the file makes the container malformed, before the chunk's
	 * type is looked at. Each chunk's CRC must match its type and data, each type must be in PNG_CHUNKS, and IEND must be the last
	 * thing in the file. An acTL chunk makes the file animated. A file that ends before IEND is malformed.
	 *
	 * @param string $bytes The file.
	 * @return string One of STILL, ANIMATED or MALFORMED.
	 */
	public static function png_kind( string $bytes ): string {
		$length = strlen( $bytes );
		if ( $length < 8 || self::PNG_SIGNATURE !== substr( $bytes, 0, 8 ) ) {
			return self::MALFORMED;
		}

		$offset   = 8;
		$animated = false;

		for ( $count = 0; $count < self::MAX_CHUNKS; ++$count ) {
			if ( $offset + self::PNG_CHUNK_OVERHEAD > $length ) {
				return self::MALFORMED;
			}

			$size = self::be32( $bytes, $offset );
			$type = substr( $bytes, $offset + 4, 4 );

			// The data and the CRC after it must lie inside the file. A negative length is refused here too.
			if ( $size < 0 || $size > $length - $offset - self::PNG_CHUNK_OVERHEAD ) {
				return self::MALFORMED;
			}

			if ( ! in_array( $type, self::PNG_CHUNKS, true ) ) {
				return self::MALFORMED;
			}

			// The CRC covers the type and the data, not the length. A chunk whose CRC does not match is damaged.
			$crc = self::be32( $bytes, $offset + 8 + $size ) & 0xFFFFFFFF;
			if ( ( crc32( substr( $bytes, $offset + 4, $size + 4 ) ) & 0xFFFFFFFF ) !== $crc ) {
				return self::MALFORMED;
			}

			if ( 'acTL' === $type ) {
				$animated = true;
			}

			$offset += self::PNG_CHUNK_OVERHEAD + $size;

			if ( 'IEND' === $type ) {
				// Nothing may follow IEND: bytes after the end are refused, as they are not part of the image.
				return $offset === $length ? ( $animated ? self::ANIMATED : self::STILL ) : self::MALFORMED;
			}
		}

		return self::MALFORMED;
	}

	/**
	 * Whether a JPEG has bytes after its end-of-image marker (FF D9). The file is walked by its segments, so an FF D9 inside a
	 * segment, such as in an embedded thumbnail, is not taken for the end. Only a file whose end marker is found, with bytes after
	 * it, is true; a file that cannot be walked to its end is false, and is not refused here.
	 *
	 * @param string $bytes The file.
	 * @return bool
	 */
	public static function jpeg_has_trailing_bytes( string $bytes ): bool {
		$length = strlen( $bytes );
		if ( $length < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			return false;
		}

		$offset = 2;
		for ( $count = 0; $count < self::MAX_CHUNKS; ++$count ) {
			if ( $offset + 1 >= $length || "\xFF" !== $bytes[ $offset ] ) {
				return false;
			}

			$marker = ord( $bytes[ $offset + 1 ] );
			if ( 0xFF === $marker ) {
				++$offset; // Fill byte before a marker.
				continue;
			}

			$offset += 2;
			if ( 0xD9 === $marker ) {
				return $offset < $length;
			}

			// Markers with no length: stuffed zero, TEM, SOI, and the restart markers RST0 to RST7.
			if ( 0x00 === $marker || 0x01 === $marker || 0xD8 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				continue;
			}

			if ( $offset + 2 > $length ) {
				return false;
			}

			$segment = ( ord( $bytes[ $offset ] ) << 8 ) | ord( $bytes[ $offset + 1 ] );
			if ( $segment < 2 ) {
				return false;
			}

			$offset += $segment;

			// Start of scan: entropy-coded data follows, and it runs to the next marker that is not a restart or a stuffed zero.
			if ( 0xDA === $marker ) {
				$next = self::next_jpeg_marker( $bytes, $offset );
				if ( null === $next ) {
					return false;
				}
				$offset = $next;
			}

			if ( $offset > $length ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * The offset of the next marker in entropy-coded data, from an offset: an FF not followed by a zero, a restart marker, or
	 * another FF (a fill byte). Null if there is none.
	 *
	 * @param string $bytes  The file.
	 * @param int    $offset Where the entropy-coded data starts.
	 * @return int|null
	 */
	private static function next_jpeg_marker( string $bytes, int $offset ): ?int {
		$length = strlen( $bytes );
		if ( $offset >= $length ) {
			return null;
		}

		$at = strpos( $bytes, "\xFF", $offset );

		while ( false !== $at && $at + 1 < $length ) {
			$next = ord( $bytes[ $at + 1 ] );
			if ( 0x00 !== $next && ! ( $next >= 0xD0 && $next <= 0xD7 ) ) {
				return $at;
			}

			$at = strpos( $bytes, "\xFF", $at + 1 );
		}

		return null;
	}

	/**
	 * Whether a JPEG has more start-of-scan markers (FF DA) than MAX_JPEG_SCANS. Entropy-coded data never holds FF DA, because
	 * an FF inside it is always followed by a zero byte or a restart marker, so each scan adds one.
	 *
	 * @param string $bytes The file.
	 * @return bool
	 */
	public static function jpeg_has_too_many_scans( string $bytes ): bool {
		return substr_count( $bytes, "\xFF\xDA" ) > self::MAX_JPEG_SCANS;
	}

	/**
	 * The unsigned big-endian 32-bit value at an offset. The caller has checked that four bytes are there. On a 32-bit build a
	 * value above 2^31 is negative, and the caller refuses it.
	 *
	 * @param string $bytes  The file.
	 * @param int    $offset Offset of the first byte.
	 * @return int
	 */
	private static function be32( string $bytes, int $offset ): int {
		$values = unpack( 'N', substr( $bytes, $offset, 4 ) );

		return is_array( $values ) ? (int) $values[1] : -1;
	}
}
