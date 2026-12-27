<?php
/**
 * Steadhand – Secure AI Agent Access for WordPress
 *
 * @package     Steadhand
 * @copyright   2026 MAKR Holdings LLC
 * @license     GPL-2.0-or-later
 * @link        https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Steadhand is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published
 * by the Free Software Foundation, either version 2 of the License, or (at your option) any later version.
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Pipeline\PostWriter;

/**
 * The wording of the slug fault message (PostWriter::slug_fault_error()), for each fault kind. A message never quotes an empty slug, and
 * names no slug when the row cannot be read. A kept slug is described as the one the post already had only when the stored slug is that
 * slug; a stored slug that differs, or an empty one, is said to have changed after the save.
 * Each case calls the writer's own message builder, with a real row where the row matters.
 */
final class SlugFaultWordingTest extends PostWriteTestCase {

	/**
	 * Builds the fault message for a post and a fault record, as the writer does after a save.
	 *
	 * @param int                              $post_id The post's ID.
	 * @param array{kind: string, set: string} $fault   The fault record.
	 */
	private function message_for( int $post_id, array $fault ): string {
		$method = new \ReflectionMethod( PostWriter::class, 'slug_fault_error' );
		$error  = $method->invoke( null, $post_id, $fault );

		$this->assertInstanceOf( \WP_Error::class, $error );

		return $error->get_error_message();
	}

	/**
	 * A kept slug that is still the stored one is described as the slug the post already had (the existing wording).
	 */
	public function test_a_kept_slug_that_is_still_stored_is_described_as_the_slug_the_post_already_had(): void {
		$post    = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'keep-me',
			)
		);
		$message = $this->message_for(
			$post,
			array(
				'kind' => 'kept',
				'set'  => 'keep-me',
			)
		);

		$this->assertStringContainsString( 'kept the slug "keep-me" the post already had', $message );
		$this->assertStringNotContainsString( 'now', $message );
	}

	/**
	 * A kept slug that the stored row no longer has keeps its own wording, and the stored slug is named as the one the post has now.
	 */
	public function test_a_kept_slug_that_differs_from_the_stored_slug_names_the_stored_slug_neutrally(): void {
		$post    = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'now-this',
			)
		);
		$message = $this->message_for(
			$post,
			array(
				'kind' => 'kept',
				'set'  => 'keep-me',
			)
		);

		$this->assertStringContainsString( 'kept the slug "keep-me" the post already had', $message );
		$this->assertStringContainsString( 'The post now has the slug "now-this", so something changed the slug after Steadhand kept it.', $message );
		$this->assertStringNotContainsString( '""', $message );
	}

	/**
	 * A kept slug whose stored row has an empty slug keeps its own wording, and says the post now has no slug.
	 */
	public function test_a_kept_slug_with_an_empty_stored_slug_names_no_slug(): void {
		$post = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'keep-me',
			)
		);
		$this->set_stored_slug( $post, '' );

		$message = $this->message_for(
			$post,
			array(
				'kind' => 'kept',
				'set'  => 'keep-me',
			)
		);

		$this->assertStringContainsString( 'kept the slug "keep-me" the post already had', $message );
		$this->assertStringContainsString( 'The post now has no slug, so something changed the slug after Steadhand kept it.', $message );
		$this->assertStringNotContainsString( '""', $message );
	}

	/**
	 * A kept fault that holds no slug names none in quotes: the message says the post kept its existing slug.
	 */
	public function test_a_kept_fault_with_no_kept_slug_names_no_slug(): void {
		$post    = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'stored-now',
			)
		);
		$message = $this->message_for(
			$post,
			array(
				'kind' => 'kept',
				'set'  => '',
			)
		);

		$this->assertStringContainsString( 'so it kept the post\'s existing slug.', $message );
		$this->assertStringNotContainsString( '""', $message );
		$this->assertStringNotContainsString( '"stored-now"', $message );
	}

	/**
	 * The unreachable case of a checked fault with no set slug and an empty stored slug prints no empty quoted slug.
	 */
	public function test_a_checked_fault_with_no_slug_on_either_side_names_no_empty_slug(): void {
		$post = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'something',
			)
		);
		$this->set_stored_slug( $post, '' );

		$message = $this->message_for(
			$post,
			array(
				'kind' => 'checked',
				'set'  => '',
			)
		);

		$this->assertStringContainsString( 'The post now has no slug.', $message );
		$this->assertStringNotContainsString( '""', $message );
	}

	/**
	 * A draft saved with no slug is described without an empty quoted slug.
	 */
	public function test_a_draft_saved_with_no_slug_names_no_slug(): void {
		$post    = $this->admin_post(
			array(
				'post_status' => 'draft',
				'post_name'   => '',
			)
		);
		$message = $this->message_for(
			$post,
			array(
				'kind' => 'draft',
				'set'  => '',
			)
		);

		$this->assertStringContainsString( 'saved the post as draft, with no slug', $message );
		$this->assertStringNotContainsString( '""', $message );
	}

	/**
	 * A guard-set slug that the row no longer has is described without an empty quoted slug.
	 */
	public function test_a_checked_slug_the_row_no_longer_has_names_no_empty_slug(): void {
		$post = $this->admin_post(
			array(
				'post_status' => 'publish',
				'post_name'   => 'set-by-guard',
			)
		);
		$this->set_stored_slug( $post, '' );

		$message = $this->message_for(
			$post,
			array(
				'kind' => 'checked',
				'set'  => 'set-by-guard',
			)
		);

		$this->assertStringContainsString( 'The post now has no slug, so something changed the slug after Steadhand set it.', $message );
		$this->assertStringNotContainsString( '""', $message );
	}

	/**
	 * A fault whose row cannot be read names no slug, whatever the kind.
	 *
	 * @dataProvider kinds
	 *
	 * @param string $kind The fault kind.
	 */
	public function test_a_fault_whose_row_cannot_be_read_names_no_slug( string $kind ): void {
		$message = $this->message_for(
			99999999,
			array(
				'kind' => $kind,
				'set'  => 'abc',
			)
		);

		$this->assertStringContainsString( 'could not read the post with ID 99999999', $message );
		$this->assertStringNotContainsString( '""', $message );
	}

	/**
	 * The fault kinds the writer records.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function kinds(): array {
		return array(
			'checked' => array( 'checked' ),
			'kept'    => array( 'kept' ),
			'draft'   => array( 'draft' ),
		);
	}

	/**
	 * Sets a post's stored slug in its row, for a case where the stored slug must be empty.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $slug    The slug to store.
	 */
	private function set_stored_slug( int $post_id, string $slug ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the row is set directly so the stored slug is what the case needs.
		$wpdb->update( $wpdb->posts, array( 'post_name' => $slug ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}
}
