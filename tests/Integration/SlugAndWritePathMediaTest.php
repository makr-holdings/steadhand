<?php
/**
 * The media list keeps the attachments whose parent is allowed, by the same rule the single read uses. A parent whose type is stored
 * in another case is not an allowed type, so the list and the single read both leave its attachments out.
 *
 * Each negative test first shows that the parent row really has the other case, so a pass cannot come from another cause.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Covers list-media's parent rule (ListMedia::parent_rule_clauses()) with a parent whose type is stored upper-cased.
 */
final class SlugAndWritePathMediaTest extends MediaToolTestCase {

	private const TOOL_NAME = 'steadhand-list-media';

	/**
	 * A published post by the fixture administrator, and an attachment under it.
	 *
	 * @return int[] The parent ID and the attachment ID.
	 */
	private function attachment_under_a_post(): array {
		$parent = (int) self::factory()->post->create(
			array(
				'post_author' => $this->admin_id(),
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);

		return array( $parent, $this->plain( 'application/pdf', $parent ) );
	}

	/**
	 * Stores the parent's type in the given case, as a row the database's collation would still match.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $type    The stored type.
	 */
	private function store_type( int $post_id, string $type ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a parent row whose type is stored in another case.
		$wpdb->update( $wpdb->posts, array( 'post_type' => $type ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	/**
	 * The stored type of a post, read from the table itself.
	 *
	 * @param int $post_id Post ID.
	 */
	private function stored_type( int $post_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table name; the ID is prepared.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_type FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	}

	/**
	 * Control: an attachment whose parent is an allowed type is listed, and its single read succeeds.
	 */
	public function test_control_an_attachment_under_an_allowed_parent_is_listed(): void {
		$this->act_as_agent();
		list( , $attachment ) = $this->attachment_under_a_post();

		$ids = wp_list_pluck( $this->output( self::TOOL_NAME )['items'], 'id' );

		$this->assertContains( $attachment, $ids, 'Control: the parent type is allowed as stored.' );
	}

	/**
	 * A parent stored as an upper-cased type is not an allowed type. The database's collation matches it, but the single read compares
	 * exactly and refuses it, so the list must leave its attachments out too.
	 */
	public function test_an_attachment_under_a_parent_stored_with_an_upper_cased_type_is_left_out_of_the_list(): void {
		$this->act_as_agent();
		list( $parent, $attachment ) = $this->attachment_under_a_post();
		$this->store_type( $parent, 'POST' );

		$this->assertSame( 'POST', $this->stored_type( $parent ), 'The fault: the parent row has an upper-cased type.' );

		$output = $this->output( self::TOOL_NAME );
		$ids    = wp_list_pluck( $output['items'], 'id' );

		$this->assertNotContains( $attachment, $ids, 'The list keeps only the attachments the single read allows.' );
		$this->assertSame( count( $output['items'] ), $output['total'], 'The total counts the rows the rule keeps, as the items do.' );

		$single = $this->tool_result( 'steadhand-get-media', array( 'id' => $attachment ) );
		$this->assertTrue( $single['isError'], 'The single read refuses the same attachment, so the two reads agree.' );
	}

	/**
	 * Control for the negative: the same parent, stored with the allowed type again, is listed again.
	 */
	public function test_control_the_attachment_is_listed_again_once_the_parent_type_is_allowed(): void {
		$this->act_as_agent();
		list( $parent, $attachment ) = $this->attachment_under_a_post();
		$this->store_type( $parent, 'POST' );
		$this->store_type( $parent, 'post' );

		$ids = wp_list_pluck( $this->output( self::TOOL_NAME )['items'], 'id' );

		$this->assertContains( $attachment, $ids );
	}
}
