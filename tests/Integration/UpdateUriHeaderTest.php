<?php
/**
 * Tests for the Update URI header in the source steadhand.php (SPEC §11).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * The header points WordPress at this repository, so core never asks WordPress.org about the slug. The WordPress.org
 * build has the line removed by bin/build.sh, because WordPress.org refuses the header.
 */
final class UpdateUriHeaderTest extends TestCase {

	private const EXPECTED_URI = 'https://github.com/makr-holdings/steadhand';

	public function test_source_header_is_the_repository(): void {
		$data = get_file_data( STEADHAND_FILE, array( 'UpdateURI' => 'Update URI' ), 'plugin' );

		$this->assertSame( self::EXPECTED_URI, $data['UpdateURI'] );
	}

	public function test_update_uri_host_is_not_wordpress_org(): void {
		$data = get_file_data( STEADHAND_FILE, array( 'UpdateURI' => 'Update URI' ), 'plugin' );
		$host = strtolower( (string) wp_parse_url( $data['UpdateURI'], PHP_URL_HOST ) );

		$is_wporg = in_array( $host, array( 'wordpress.org', 'w.org' ), true )
			|| str_ends_with( $host, '.wordpress.org' )
			|| str_ends_with( $host, '.w.org' );

		$this->assertFalse( $is_wporg, "Update URI host '$host' is a WordPress.org host." );
	}
}
