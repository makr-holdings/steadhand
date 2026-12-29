<?php
/**
 * Steadhand\Abilities\ImageFormat: the PNG container reader and the JPEG scan count, on crafted bytes.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\ImageFormat;

/**
 * Covers the container rules of SPEC §5 (animation, malformed containers, scan count). The reader must answer for every
 * prefix of a file without reading past the string, so the truncation sweep runs every cut of a real file.
 */
final class ImageFormatTest extends TestCase {

	use ImageBytes;

	/**
	 * A still PNG made by GD.
	 */
	private function still_png(): string {
		return $this->encode_image( 'png' );
	}

	/**
	 * A PNG with an acTL chunk is animated; a still PNG is still; a chunk past the end, a missing IEND and a bad signature are
	 * malformed.
	 */
	public function test_png_containers_are_read_chunk_by_chunk(): void {
		$png  = $this->still_png();
		$apng = $this->png_with_chunk( $png, 'acTL', pack( 'NN', 2, 0 ) );

		$this->assertSame( ImageFormat::STILL, ImageFormat::png_kind( $png ) );
		$this->assertSame( ImageFormat::ANIMATED, ImageFormat::png_kind( $apng ) );
		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( substr( $png, 0, -12 ) ), 'No IEND is malformed.' );
		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( substr( $png, 0, 33 ) . pack( 'N', 999 ) . 'tEXt' ), 'A chunk past the end is malformed.' );
		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( 'GIF89a' . $png ), 'A bad signature is malformed.' );
	}

	/**
	 * A chunk length of 0x80000000 or 0xFFFFFFFF, which a 32-bit build would read as negative, is malformed. The length is refused
	 * before the chunk's type is looked at, so an IEND or an acTL chunk with such a length is not taken as the end or as animation.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function huge_chunk_lengths(): array {
		$lengths = array( 0x80000000, 0xFFFFFFFF );
		$cases   = array();

		foreach ( $lengths as $length ) {
			$hex = sprintf( '0x%08X', $length );

			$cases[ "tEXt length $hex" ] = array( 'tEXt', $length );
			$cases[ "IEND length $hex" ] = array( 'IEND', $length );
			$cases[ "acTL length $hex" ] = array( 'acTL', $length );
		}

		return $cases;
	}

	/**
	 * Each chunk whose length cannot fit in the file is malformed, whatever its type.
	 *
	 * @dataProvider huge_chunk_lengths
	 *
	 * @param string $type   The chunk type.
	 * @param int    $length The length the chunk header claims.
	 */
	public function test_a_chunk_length_that_cannot_fit_is_malformed( string $type, int $length ): void {
		$png = $this->still_png();
		// The chunk header, one data byte and a four-byte CRC: enough bytes that the length, not the end of the file, is what refuses it.
		$bad = substr( $png, 0, 33 ) . pack( 'N', $length ) . $type . 'x' . "\0\0\0\0";

		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( $bad ) );
	}

	/**
	 * Every cut of a real still PNG answers without a warning: only the whole file is still, and every shorter one is malformed.
	 */
	public function test_every_cut_of_a_real_png_is_answered_without_reading_past_the_end(): void {
		$png = $this->still_png();

		for ( $cut = 0, $end = strlen( $png ); $cut < $end; $cut++ ) {
			$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( substr( $png, 0, $cut ) ), "PNG cut at $cut" );
		}

		$this->assertSame( ImageFormat::STILL, ImageFormat::png_kind( $png ) );
	}

	/**
	 * A JPEG with 50 start-of-scan markers passes; 51 is refused.
	 */
	public function test_a_jpeg_with_more_than_fifty_scan_markers_is_refused(): void {
		$jpeg = $this->encode_image( 'jpeg' );
		$have = substr_count( $jpeg, "\xFF\xDA" );

		$this->assertFalse( ImageFormat::jpeg_has_too_many_scans( $jpeg . str_repeat( "\xFF\xDA", 50 - $have ) ) );
		$this->assertTrue( ImageFormat::jpeg_has_too_many_scans( $jpeg . str_repeat( "\xFF\xDA", 51 - $have ) ) );
	}

	/**
	 * Bytes after IEND that are not NUL are TRAILING; NUL bytes after it are accepted (some tools pad). A flipped byte breaks a CRC.
	 */
	public function test_bytes_after_iend_and_a_bad_crc_are_refused_and_nul_padding_is_not(): void {
		$png = $this->still_png();

		$this->assertSame( ImageFormat::TRAILING, ImageFormat::png_kind( $png . 'x' ) );
		$this->assertSame( ImageFormat::STILL, ImageFormat::png_kind( $png . str_repeat( "\0", 64 ) ), 'NUL padding after IEND is accepted.' );
		$this->assertSame( ImageFormat::CHECKSUM, ImageFormat::png_kind( substr( $png, 0, 17 ) . chr( ord( $png[17] ) ^ 1 ) . substr( $png, 18 ) ) );
	}

	/**
	 * An unknown critical chunk (uppercase first letter) is refused. Unknown ancillary chunks are accepted: the spec's own, and the
	 * ones tools write (macOS iDOT, Photoshop caBX, Fireworks, orNT, mDCV, cLLI, oFFs, pCAL, sCAL, sTER).
	 */
	public function test_an_unknown_critical_chunk_is_refused_and_ancillary_ones_are_kept(): void {
		$png = $this->still_png();

		$this->assertSame( ImageFormat::UNKNOWN_CRITICAL, ImageFormat::png_kind( $this->png_with_chunk( $png, 'ABCD', 'x' ) ) );
		foreach ( array( 'iDOT', 'caBX', 'orNT', 'mDCV', 'cLLI', 'oFFs', 'pCAL', 'sCAL', 'sTER', 'abcd' ) as $type ) {
			$this->assertSame( ImageFormat::STILL, ImageFormat::png_kind( $this->png_with_chunk( $png, $type, 'data' ) ), $type );
		}
	}

	/**
	 * A chunk type that is not four letters is malformed, and an IEND with data is malformed.
	 */
	public function test_a_non_letter_chunk_type_and_a_non_empty_iend_are_malformed(): void {
		$png = $this->still_png();

		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( $this->png_with_chunk( $png, 'ab1d', 'x' ) ) );
		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( substr( $png, 0, -12 ) . $this->png_chunk( 'IEND', 'x' ) ) );
	}

	/**
	 * The text, metadata and colour-profile chunks are kept, as are the ancillary ones: a still PNG with them is still.
	 */
	public function test_text_metadata_and_colour_chunks_are_kept(): void {
		$png = $this->still_png();

		$with = $this->png_with_chunk( $png, 'tEXt', "Comment\0hello" );
		$with = $this->png_with_chunk( $with, 'iTXt', "Title\0\0\0\0\0hello" );
		$with = $this->png_with_chunk( $with, 'zTXt', "Note\0\0" . gzcompress( 'text' ) );
		$with = $this->png_with_chunk( $with, 'eXIf', "II*\0\x08\0\0\0\0\0\0\0" );
		$with = $this->png_with_chunk( $with, 'iCCP', "sRGB\0\0" . gzcompress( 'profile' ) );

		$this->assertSame( ImageFormat::STILL, ImageFormat::png_kind( $with ) );
	}

	/**
	 * Every PNG core ships for its own tests is not refused. A missing directory skips the test.
	 */
	public function test_core_png_test_images_are_not_refused(): void {
		$files = glob( '/wordpress-phpunit/data/images/png-tests/*.png' );
		if ( ! is_array( $files ) || array() === $files ) {
			$this->markTestSkipped( 'Core test images are not installed here.' );
		}

		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local core test fixture.
			$kind = ImageFormat::png_kind( (string) file_get_contents( $file ) );
			$this->assertSame( ImageFormat::STILL, $kind, basename( $file ) . ' must be a still image.' );
		}
	}

	/**
	 * A JPEG with bytes after its end marker is TRAILING, a JPEG with no reachable end marker is NO_END, and a plain JPEG and a
	 * comment that holds an end marker are OK.
	 */
	public function test_a_jpeg_end_is_ok_trailing_or_missing(): void {
		$jpeg = $this->encode_image( 'jpeg' );

		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $jpeg ) );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $jpeg . "\x00\x00" ), 'NUL bytes after EOI are accepted.' );
		$this->assertSame( ImageFormat::JPEG_TRAILING, ImageFormat::jpeg_end_state( $jpeg . 'x' ) );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $this->jpeg_with_comment( $jpeg, "\xFF\xD9" ) ), 'An end marker inside a segment is not the end.' );
		$this->assertSame( ImageFormat::JPEG_NO_END, ImageFormat::jpeg_end_state( substr( $jpeg, 0, -30 ) ) );
		$this->assertSame( ImageFormat::JPEG_NO_END, ImageFormat::jpeg_end_state( substr( $jpeg, 0, -2 ) . 'junkjunk' ), 'Junk in place of the end marker is not an end.' );
	}

	/**
	 * Attempts to hide appended data: fill bytes, a marker that does not count, a zero-length APP segment, and a second end marker.
	 */
	public function test_the_jpeg_walk_resynchronises_and_is_not_fooled(): void {
		$jpeg = $this->encode_image( 'jpeg' );
		$head = substr( $jpeg, 0, -2 );

		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $head . str_repeat( "\xFF", 5000 ) . "\xFF\xD9" ), 'Fill bytes do not count against the limit.' );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $head . "\xFF\xEF\x00\x00\xFF\xD9" ), 'A zero-length segment is skipped.' );
		$this->assertSame( ImageFormat::JPEG_TOO_MANY, ImageFormat::jpeg_end_state( $head . str_repeat( "\xFF\x01", 4100 ) . "\xFF\xD9" ), 'A flood of markers is too complex, not shown to lack an end.' );
		$this->assertSame( ImageFormat::JPEG_TRAILING, ImageFormat::jpeg_end_state( $head . "\xFF\xD9" . $jpeg ), 'A second JPEG after the end is trailing data.' );
		$this->assertSame( ImageFormat::JPEG_NO_END, ImageFormat::jpeg_end_state( "\xFF\xD8\xFF\xDA\x00\x08abc" ), 'A scan segment past the end does not throw.' );
		$this->assertSame( ImageFormat::JPEG_NO_END, ImageFormat::jpeg_end_state( "\xFF\xD8\xFF\xDA\xFF\xFF\xFF\xFF" ) );
	}

	/**
	 * Real files are not refused: GD baseline and progressive, a JPEG with an EXIF segment, one with a JFXX thumbnail, and core's
	 * own JPEGs. The progressive file is the same image written with the interlace flag set.
	 */
	public function test_real_jpeg_files_are_not_refused(): void {
		$image = imagecreatetruecolor( 16, 16 );
		ob_start();
		imagejpeg( $image );
		$baseline = (string) ob_get_clean();
		imageinterlace( $image, true );
		ob_start();
		imagejpeg( $image );
		$progressive = (string) ob_get_clean();

		$tiff = "II*\0\x08\0\0\0\0\0\0\0\0\0\0\0\0\0";
		$exif = substr( $baseline, 0, 2 ) . "\xFF\xE1" . pack( 'n', 2 + 6 + strlen( $tiff ) ) . "Exif\0\0" . $tiff . substr( $baseline, 2 );
		$jfxx = substr( $baseline, 0, 2 ) . "\xFF\xE0" . pack( 'n', 8 ) . "JFXX\0\x10" . substr( $baseline, 2 );

		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $baseline ) );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $progressive ), 'A progressive JPEG is not refused.' );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $exif ) );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $jfxx ) );

		foreach ( array( '/wordpress-phpunit/data/images/test-image-grayscale.jpg', '/wordpress-phpunit/data/images/a2-small.jpg' ) as $file ) {
			if ( ! is_file( $file ) ) {
				$this->markTestSkipped( 'Core test images are not installed here.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local core test fixture.
			$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( (string) file_get_contents( $file ) ), basename( $file ) );
		}
	}

	/**
	 * Files Imagick writes, with EXIF properties in a JPEG and a comment in a PNG, are not refused. A host without Imagick, or without
	 * JPEG and PNG support in it, skips.
	 */
	public function test_imagick_written_files_are_not_refused(): void {
		if ( ! class_exists( 'Imagick' ) || array() === \Imagick::queryFormats( 'JPEG' ) || array() === \Imagick::queryFormats( 'PNG' ) ) {
			$this->markTestSkipped( 'Imagick with JPEG and PNG support is not installed here.' );
		}

		$image = new \Imagick();
		$image->newImage( 8, 8, 'red' );
		$image->setImageProperty( 'exif:Make', 'Steadhand' );
		$image->setImageFormat( 'jpeg' );
		$jpeg = $image->getImageBlob();

		$this->assertStringContainsString( 'Exif', $jpeg );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $jpeg ) );

		$image->setImageProperty( 'comment', 'hello' );
		$image->setImageFormat( 'png' );
		$png = $image->getImageBlob();

		$this->assertNotSame( ImageFormat::MALFORMED, ImageFormat::png_kind( $png ), 'An Imagick PNG must not be refused.' );
	}

	/**
	 * Random truncations and mutations of real images are never a fatal error, a thrown exception, or a warning or notice.
	 */
	// phpcs:disable WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand,WordPress.WP.AlternativeFunctions.rand_mt_rand,WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler,WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a seeded fuzz run must repeat, and the handler turns a warning into a failure; the exception is not output.
	public function test_mutated_images_are_answered_without_an_exception_or_a_warning(): void {
		$png  = $this->still_png();
		$jpeg = $this->encode_image( 'jpeg' );
		mt_srand( 20261229 );

		set_error_handler(
			static function ( int $number, string $message ): bool {
				throw new \ErrorException( $message, 0, $number );
			}
		);

		try {
			for ( $i = 0; $i < 2000; ++$i ) {
				foreach ( array( $png, $jpeg ) as $image ) {
					$size   = strlen( $image );
					$mutant = $image;
					switch ( $i % 3 ) {
						case 0:
							$mutant = substr( $image, 0, mt_rand( 0, $size ) );
							break;
						case 1:
							$at     = mt_rand( 0, $size - 1 );
							$mutant = substr( $image, 0, $at ) . chr( mt_rand( 0, 255 ) ) . substr( $image, $at + 1 );
							break;
						default:
							$at     = mt_rand( 0, $size );
							$mutant = substr( $image, 0, $at ) . random_bytes( mt_rand( 1, 8 ) ) . substr( $image, $at );
							break;
					}

					ImageFormat::png_kind( $mutant );
					ImageFormat::jpeg_end_state( $mutant );
					ImageFormat::jpeg_has_too_many_scans( $mutant );
				}
			}
		} finally {
			restore_error_handler();
		}

		$this->assertTrue( true, 'No mutation threw or warned.' );
	}
	// phpcs:enable

	/**
	 * A stuffed zero (FF 00) inside entropy-coded data is data: it is not counted as a marker, so a scan with many of them still ends
	 * with its end marker. Runs of fill bytes before a stuffed zero (FF FF 00) are data too.
	 */
	public function test_stuffed_zeros_in_a_scan_are_not_counted_as_markers(): void {
		$jpeg = $this->encode_image( 'jpeg' );
		$head = substr( $jpeg, 0, -2 );

		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $head . str_repeat( "\xFF\x00", 20000 ) . "\xFF\xD9" ) );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $head . "\xFF\xFF\x00" . str_repeat( "\xFF\x00", 20000 ) . "\xFF\xD9" ) );
	}

	/**
	 * Carriage returns and line feeds after a JPEG's or a PNG's end are padding, like NUL bytes. Other bytes are not.
	 */
	public function test_crlf_padding_after_a_jpeg_or_a_png_is_accepted(): void {
		$jpeg = $this->encode_image( 'jpeg' );
		$png  = $this->still_png();

		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $jpeg . "\r\n" ) );
		$this->assertSame( ImageFormat::JPEG_OK, ImageFormat::jpeg_end_state( $jpeg . "\r\n\n\r\x00" ) );
		$this->assertSame( ImageFormat::JPEG_TRAILING, ImageFormat::jpeg_end_state( $jpeg . "\r\nx" ) );
		$this->assertSame( ImageFormat::STILL, ImageFormat::png_kind( $png . "\r\n" ) );
		$this->assertSame( ImageFormat::TRAILING, ImageFormat::png_kind( $png . "\r\nx" ) );
	}
}
