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
	 * Bytes after IEND, a chunk whose CRC does not match, and a chunk type that is not on the list are each malformed.
	 */
	public function test_a_png_with_bytes_after_iend_a_bad_crc_or_an_unlisted_chunk_is_malformed(): void {
		$png = $this->still_png();

		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( $png . "\x00" ), 'Bytes after IEND are malformed.' );
		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( substr( $png, 0, 17 ) . chr( ord( $png[17] ) ^ 1 ) . substr( $png, 18 ) ), 'A flipped byte in IHDR breaks its CRC.' );
		$this->assertSame( ImageFormat::MALFORMED, ImageFormat::png_kind( $this->png_with_chunk( $png, 'abcd', 'x' ) ), 'A chunk type that is not listed is malformed.' );
	}

	/**
	 * The text, metadata and colour-profile chunks on the list are kept: a still PNG with them is still.
	 */
	public function test_text_metadata_and_colour_chunks_on_the_list_are_kept(): void {
		$png = $this->still_png();

		$with = $this->png_with_chunk( $png, 'tEXt', "Comment\0hello" );
		$with = $this->png_with_chunk( $with, 'iTXt', "Title\0\0\0\0\0hello" );
		$with = $this->png_with_chunk( $with, 'zTXt', "Note\0\0" . gzcompress( 'text' ) );
		$with = $this->png_with_chunk( $with, 'eXIf', "II*\0\x08\0\0\0\0\0\0\0" );
		$with = $this->png_with_chunk( $with, 'iCCP', "sRGB\0\0" . gzcompress( 'profile' ) );

		$this->assertSame( ImageFormat::STILL, ImageFormat::png_kind( $with ) );
	}

	/**
	 * Every PNG core ships for its own tests is read without a refusal: none is malformed. These include text chunks and an
	 * embedded colour profile. A missing directory skips the test.
	 */
	public function test_core_png_test_images_are_not_refused(): void {
		$files = glob( '/wordpress-phpunit/data/images/png-tests/*.png' );
		if ( ! is_array( $files ) || array() === $files ) {
			$this->markTestSkipped( 'Core test images are not installed here.' );
		}

		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local core test fixture.
			$kind = ImageFormat::png_kind( (string) file_get_contents( $file ) );
			$this->assertNotSame( ImageFormat::MALFORMED, $kind, basename( $file ) . ' must not be refused.' );
		}
	}

	/**
	 * Bytes after a JPEG's end marker are detected. A file whose end marker is inside a segment is not taken for its end, and a
	 * file with no end marker found is not refused here.
	 */
	public function test_bytes_after_a_jpeg_end_marker_are_detected_and_the_rest_is_not(): void {
		$jpeg = $this->encode_image( 'jpeg' );

		$this->assertFalse( ImageFormat::jpeg_has_trailing_bytes( $jpeg ), 'A plain JPEG has no trailing bytes.' );
		$this->assertTrue( ImageFormat::jpeg_has_trailing_bytes( $jpeg . "\x00\x00" ), 'Bytes after EOI are detected.' );
		$this->assertFalse( ImageFormat::jpeg_has_trailing_bytes( $this->jpeg_with_comment( $jpeg, "\xFF\xD9" ) ), 'An end marker inside a segment is not the end.' );
		$this->assertFalse( ImageFormat::jpeg_has_trailing_bytes( substr( $jpeg, 0, -30 ) ), 'A truncated JPEG is not refused here.' );
	}

	/**
	 * A JPEG with EXIF in an APP1 segment (with an embedded thumbnail's end marker inside it) has no trailing bytes.
	 */
	public function test_a_jpeg_with_an_exif_segment_has_no_trailing_bytes(): void {
		$jpeg = $this->encode_image( 'jpeg' );
		$tiff = "II*\0\x08\0\0\0\0\0\0\0\0\0\0\0\0\0";
		$app1 = "\xFF\xE1" . pack( 'n', 2 + 6 + strlen( $tiff ) ) . "Exif\0\0" . $tiff;
		$exif = substr( $jpeg, 0, 2 ) . $app1 . substr( $jpeg, 2 );

		$this->assertFalse( ImageFormat::jpeg_has_trailing_bytes( $exif ) );
	}

	/**
	 * Core's own JPEG test images have no trailing bytes.
	 */
	public function test_core_jpeg_test_images_have_no_trailing_bytes(): void {
		$files = array( '/wordpress-phpunit/data/images/test-image-grayscale.jpg', '/wordpress-phpunit/data/images/a2-small.jpg' );
		if ( ! is_file( $files[0] ) ) {
			$this->markTestSkipped( 'Core test images are not installed here.' );
		}

		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local core test fixture.
			$this->assertFalse( ImageFormat::jpeg_has_trailing_bytes( (string) file_get_contents( $file ) ), basename( $file ) );
		}
	}

	/**
	 * A start-of-scan segment that runs past the end of the file is not refused here, and it does not throw. The walk stops at
	 * the end of the file.
	 */
	public function test_a_start_of_scan_that_runs_past_the_end_does_not_throw(): void {
		$this->assertFalse( ImageFormat::jpeg_has_trailing_bytes( "\xFF\xD8\xFF\xDA\x00\x08abc" ) );
		$this->assertFalse( ImageFormat::jpeg_has_trailing_bytes( "\xFF\xD8\xFF\xDA\xFF\xFF\xFF\xFF" ) );
	}

	/**
	 * Files Imagick writes, with EXIF properties in a JPEG and a comment in a PNG, are not refused. A host without Imagick skips.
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
		$this->assertFalse( ImageFormat::jpeg_has_trailing_bytes( $jpeg ), 'An Imagick JPEG with EXIF has no trailing bytes.' );

		$image->setImageProperty( 'comment', 'hello' );
		$image->setImageFormat( 'png' );
		$png = $image->getImageBlob();

		$this->assertNotSame( ImageFormat::MALFORMED, ImageFormat::png_kind( $png ), 'An Imagick PNG must not be refused.' );
	}
}
