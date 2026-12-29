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
 * walk stops after a fixed number of chunks or markers, and a container that cannot be walked to its end is never guessed at.
 *
 * A PNG is refused when a chunk's CRC does not match, when it has an unknown critical chunk (an uppercase first letter, and not
 * IHDR, PLTE, IDAT or IEND), when IEND is not empty, or when bytes other than NUL, CR or LF follow IEND. Any well-formed ancillary chunk is
 * kept, as the upload rule stores metadata as sent. A JPEG is refused when no end marker can be reached, or when bytes that are
 * other than NUL, CR or LF follow its end marker. The JPEG walk follows the decoder's resynchronisation: it skips to the next 0xFF, does not count
 * fill bytes, and treats a segment whose length is under 2 as a gap to skip.
 */
final class ImageFormat {

	/** The container is a still image. */
	public const STILL = 'still';

	/** The container is animated: a PNG with an acTL chunk. */
	public const ANIMATED = 'animated';

	/** The container cannot be walked to its end, or is damaged in a way that has no more specific reason. */
	public const MALFORMED = 'malformed';

	/** A PNG has bytes other than NUL, CR or LF after IEND. */
	public const TRAILING = 'trailing';

	/** A PNG chunk's CRC does not match its type and data. */
	public const CHECKSUM = 'checksum';

	/** A PNG has a critical chunk type that Steadhand does not know. */
	public const UNKNOWN_CRITICAL = 'unknown_critical';

	/** A JPEG walk reached its end marker, with nothing but NUL, CR or LF bytes after it (or nothing). */
	public const JPEG_OK = 'ok';

	/** A JPEG has bytes other than NUL, CR or LF after its end marker. */
	public const JPEG_TRAILING = 'trailing';

	/** A JPEG has no end marker that can be reached. */
	public const JPEG_NO_END = 'no_end';

	/** A JPEG walk ran out of its marker limit before it reached an end marker: the file is too complex to read, not shown to lack one. */
	public const JPEG_TOO_MANY = 'too_many';

	/** The most start-of-scan markers a JPEG may have. A progressive JPEG has one per scan. */
	public const MAX_JPEG_SCANS = 50;

	/** The most chunks or markers one container is walked through. Far more than any still image has; a bound, not a format rule. */
	private const MAX_CHUNKS = 4096;

	/** The eight bytes every PNG starts with. */
	private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

	/** Bytes a PNG chunk takes apart from its data: the length, the type and the CRC. */
	private const PNG_CHUNK_OVERHEAD = 12;

	/** The bytes that may pad a file after its end: NUL, line feed and carriage return. */
	private const PADDING = "\0\n\r";

	/** The critical PNG chunk types. Any other uppercase-first type is an unknown critical chunk. */
	private const PNG_CRITICAL = array( 'IHDR', 'PLTE', 'IDAT', 'IEND' );

	/**
	 * Reads a PNG container, chunk by chunk, from the signature to the end of IEND. Each chunk's length is read as unsigned, and a
	 * length that is negative (on a 32-bit build) or runs past the end of the file makes the container malformed, before the chunk's
	 * type is looked at. A type must be four ASCII letters. An unknown critical chunk is refused. Each CRC must match its type and
	 * data. IEND must be empty, and only padding (NUL, CR or LF) may follow it. An acTL chunk makes the file animated. A file that ends before IEND
	 * is malformed.
	 *
	 * @param string $bytes The file.
	 * @return string One of STILL, ANIMATED, MALFORMED, TRAILING, CHECKSUM or UNKNOWN_CRITICAL.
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

			if ( 1 !== preg_match( '/^[A-Za-z]{4}$/', $type ) ) {
				return self::MALFORMED;
			}

			// An uppercase first letter marks a critical chunk: a reader must understand it, so an unknown one is refused.
			if ( $type[0] >= 'A' && $type[0] <= 'Z' && ! in_array( $type, self::PNG_CRITICAL, true ) ) {
				return self::UNKNOWN_CRITICAL;
			}

			// The CRC covers the type and the data, not the length. A chunk whose CRC does not match is damaged.
			$crc = self::be32( $bytes, $offset + 8 + $size ) & 0xFFFFFFFF;
			if ( ( crc32( substr( $bytes, $offset + 4, $size + 4 ) ) & 0xFFFFFFFF ) !== $crc ) {
				return self::CHECKSUM;
			}

			if ( 'acTL' === $type ) {
				$animated = true;
			}

			$offset += self::PNG_CHUNK_OVERHEAD + $size;

			if ( 'IEND' === $type ) {
				if ( 0 !== $size ) {
					return self::MALFORMED;
				}

				// Only padding (NUL, CR, LF) may follow IEND: some tools pad a file with them, and anything else is not part of the image.
				if ( '' !== trim( substr( $bytes, $offset ), self::PADDING ) ) {
					return self::TRAILING;
				}

				return $animated ? self::ANIMATED : self::STILL;
			}
		}

		return self::MALFORMED;
	}

	/**
	 * Walks a JPEG by its markers to its end-of-image marker (FF D9). A marker inside a segment, such as an embedded thumbnail's, is
	 * not taken for the end, because the walk moves by segment length. Fill bytes (FF FF) do not count against the marker limit,
	 * and a segment whose length is under 2 is skipped to the next FF, as a decoder does.
	 *
	 * Returns JPEG_OK when the end marker is reached and only padding (NUL, CR or LF bytes, or nothing) follows it; JPEG_TRAILING when other bytes follow
	 * it; and JPEG_NO_END when no end marker can be reached, for example when the file is cut short or a segment runs past its end.
	 *
	 * @param string $bytes The file.
	 * @return string One of JPEG_OK, JPEG_TRAILING or JPEG_NO_END.
	 */
	public static function jpeg_end_state( string $bytes ): string {
		$length = strlen( $bytes );
		if ( $length < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			return self::JPEG_NO_END;
		}

		$offset  = 2;
		$markers = 0;
		while ( true ) {
			if ( $markers >= self::MAX_CHUNKS ) {
				return self::JPEG_TOO_MANY;
			}

			$at = strpos( $bytes, "\xFF", $offset );
			if ( false === $at ) {
				return self::JPEG_NO_END;
			}

			// Skip fill bytes: a run of FF before a marker. They are not counted against the limit.
			$m = $at + 1;
			while ( $m < $length && "\xFF" === $bytes[ $m ] ) {
				++$m;
			}
			if ( $m >= $length ) {
				return self::JPEG_NO_END;
			}

			$marker = ord( $bytes[ $m ] );
			$offset = $m + 1;

			// A stuffed zero (FF 00) is data, not a marker, and is not counted.
			if ( 0x00 === $marker ) {
				continue;
			}
			++$markers;

			// TEM, SOI and the restart markers RST0 to RST7 have no length.
			if ( 0x01 === $marker || 0xD8 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				continue;
			}

			if ( 0xD9 === $marker ) {
				return '' === trim( substr( $bytes, $offset ), self::PADDING ) ? self::JPEG_OK : self::JPEG_TRAILING;
			}

			if ( $offset + 2 > $length ) {
				return self::JPEG_NO_END;
			}

			$segment = ( ord( $bytes[ $offset ] ) << 8 ) | ord( $bytes[ $offset + 1 ] );
			if ( $segment < 2 ) {
				// Not a segment: the bytes after the marker are read again from the next FF.
				continue;
			}

			$offset += $segment;
			if ( $offset > $length ) {
				return self::JPEG_NO_END;
			}

			// Start of scan: entropy-coded data follows, to the next marker that is not a restart or a stuffed zero.
			if ( 0xDA === $marker ) {
				$next = self::next_jpeg_marker( $bytes, $offset );
				if ( null === $next ) {
					return self::JPEG_NO_END;
				}
				$offset = $next;
			}
		}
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
	 * The offset of the next marker in entropy-coded data, from an offset: an FF not followed by a zero, a restart marker, or
	 * another FF (a fill byte). Null if there is none before the end of the file.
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
			if ( 0xFF === $next ) {
				// A fill byte: the marker is the next FF along.
				++$at;
				continue;
			}

			if ( 0x00 === $next || ( $next >= 0xD0 && $next <= 0xD7 ) ) {
				$at = strpos( $bytes, "\xFF", $at + 2 );
				continue;
			}

			return $at;
		}

		return null;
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
