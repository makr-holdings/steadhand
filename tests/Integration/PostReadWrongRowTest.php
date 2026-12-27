<?php
/**
 * The per-object read checks when a read by ID returns another post's row (SPEC §14.1).
 *
 * WP_Post::get_instance() reads an uncached post with get_row(). When that statement is blanked by a query filter, core's query()
 * returns false with no error and keeps the rows of the previous query, so get_row() returns the first of those rows. A read of post
 * X can therefore return post Y. Each check must refuse a post that is not the one asked for, as it refuses a missing post.
 *
 * Each test first shows that get_post( X ) really returns Y with the read blanked, so a pass cannot come from another cause.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Closure;
use Steadhand\Abilities\MediaReader;
use Steadhand\Abilities\MenuReader;
use Steadhand\Abilities\PostReader;
use Steadhand\Capabilities;
use Steadhand\Pipeline\FreshPost;
use Steadhand\Pipeline\Pipeline;

/**
 * Every query filter this class adds is removed by clear_reads() and tearDown(), so later reads are honest again.
 */
final class PostReadWrongRowTest extends MediaToolTestCase {

	private const GET_POST      = 'steadhand-get-post';
	private const RENDERED      = 'steadhand-get-rendered';
	private const MEDIA         = 'steadhand-get-media';
	private const WRITE_ABILITY = 'steadhand/update-post';

	/**
	 * The query filters this class adds.
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	/**
	 * Removes the query filters this class added.
	 */
	protected function tearDown(): void {
		$this->clear_reads();

		parent::tearDown();
	}

	/**
	 * Removes the query filters this class added, so reads are honest again.
	 */
	private function clear_reads(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();
	}

	/**
	 * Makes the read of post $x by ID return the row of post $y. The filter runs a read of $y's row just before it blanks the statement
	 * for $x, so the rows of that previous query are $y's, and the blanked read returns the first of them. Setting the row inside the
	 * filter keeps it the last query before the blanked read, even when a pipeline call runs other queries first.
	 *
	 * Inside a Steadhand call the pipeline's query guard clears those leftover rows (Pipeline::with_query_guard()), so there the blanked
	 * read returns no post. Outside a call it returns $y's row, as assert_get_post_returns_row_of() shows.
	 *
	 * @param int $x The post whose read is blanked.
	 * @param int $y The post whose row the blanked read returns.
	 */
	private function read_of_returns_row_of( int $x, int $y ): void {
		global $wpdb;

		$statement = "WHERE ID = $x LIMIT 1";
		$hook      = static function ( $query ) use ( $wpdb, $statement, $y ) {
			if ( ! str_contains( (string) $query, $statement ) ) {
				return $query;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A fixture read that leaves post $y's row as the last result, for the blanked read to return.
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d", $y ) );

			return '';
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Asserts that, with the read blanked, get_post( $x ) returns a post whose ID is $y. Leaves $x uncached, so the next read of $x
	 * goes to the database again and is blanked again.
	 *
	 * @param int $x Post asked for.
	 * @param int $y Post the blanked read must return.
	 */
	private function assert_get_post_returns_row_of( int $x, int $y ): void {
		wp_cache_delete( $x, 'posts' );
		$post = get_post( $x );
		$this->assertInstanceOf( \WP_Post::class, $post, 'With the read blanked, get_post() must return a post.' );
		$this->assertSame( $y, (int) $post->ID, 'With the read blanked, get_post() must return the other post, so the test is about a wrong row.' );
		wp_cache_delete( $x, 'posts' );
	}

	/**
	 * Runs a check inside a real read call of steadhand/get-post, or a write call of $ability, and returns what it reported.
	 *
	 * @param Closure $check   Returns the value to report.
	 * @param string  $ability Ability name, which decides which mapping applies.
	 * @param bool    $write   Whether the call writes.
	 * @return mixed
	 */
	private function inside_call( Closure $check, string $ability = 'steadhand/get-post', bool $write = false ): mixed {
		$result = ( new Pipeline( new SpyLogger() ) )->run( new NamedProbe( $ability, $check, $write ), array() );
		$this->assertIsArray( $result, 'The probe call must be allowed to run.' );

		return $result['answer'];
	}

	/**
	 * The ID of the post PostReader::readable_post() returns for the ID, inside a read call, or null.
	 *
	 * @param int $id Post ID.
	 */
	private function readable_post_id( int $id ): ?int {
		return $this->inside_call(
			static function () use ( $id ): ?int {
				$post = PostReader::readable_post( $id );

				return null === $post ? null : (int) $post->ID;
			}
		);
	}

	/**
	 * The ID of the attachment MediaReader::readable_attachment() returns for the ID, inside a read call, or null.
	 *
	 * @param int $id Attachment ID.
	 */
	private function readable_attachment_id( int $id ): ?int {
		return $this->inside_call(
			static function () use ( $id ): ?int {
				$post = MediaReader::readable_attachment( $id );

				return null === $post ? null : (int) $post->ID;
			}
		);
	}

	/**
	 * Whether the HTML contains an item for this attachment, as core's gallery prints it: each item links to the attachment page,
	 * which names the ID.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $html Rendered HTML.
	 */
	private function shows_image( int $id, string $html ): bool {
		return 1 === preg_match( '/' . preg_quote( get_attachment_link( $id ), '/' ) . '(?!\d)/', $html );
	}

	/**
	 * Renders a published post as the current agent and returns the HTML.
	 *
	 * @param int $post Post ID.
	 */
	private function rendered_html( int $post ): string {
		return $this->output( self::RENDERED, array( 'id' => $post ) )['html'];
	}

	public function test_readable_post_refuses_a_trashed_post_whose_read_returns_a_readable_post(): void {
		$this->act_as_agent();
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$readable = $this->admin_post();

		$this->read_of_returns_row_of( $trashed, $readable );
		$this->assert_get_post_returns_row_of( $trashed, $readable );

		$this->assertNull( $this->readable_post_id( $trashed ), 'A read that returns a readable post is not the trashed post asked for.' );
	}

	public function test_readable_post_refuses_a_post_of_a_disallowed_type_whose_read_returns_a_readable_post(): void {
		$this->act_as_agent();
		$secret   = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'private',
			)
		);
		$readable = $this->admin_post();

		$this->read_of_returns_row_of( $secret, $readable );
		$this->assert_get_post_returns_row_of( $secret, $readable );

		$this->assertNull( $this->readable_post_id( $secret ), 'A read that returns an allowed post is not the disallowed post asked for.' );
	}

	public function test_readable_post_refuses_a_readable_post_whose_read_returns_another_readable_post(): void {
		$this->act_as_agent();
		$asked = $this->admin_post();
		$other = $this->admin_post();

		$this->read_of_returns_row_of( $asked, $other );
		$this->assert_get_post_returns_row_of( $asked, $other );

		$this->assertNull( $this->readable_post_id( $asked ), 'A readable post asked for is refused while its read returns another post.' );

		$this->clear_reads();
		$this->assertSame( $asked, $this->readable_post_id( $asked ), 'Once the read is honest again, the post asked for is readable.' );
	}

	public function test_readable_post_returns_the_post_asked_for_on_clean_reads(): void {
		$this->act_as_agent();
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$readable = $this->admin_post();

		$this->assertSame( $readable, $this->readable_post_id( $readable ), 'Control: a readable post on clean reads.' );
		$this->assertNull( $this->readable_post_id( $trashed ), 'Control: a trashed post on clean reads.' );
	}

	public function test_readable_attachment_refuses_an_attachment_whose_read_returns_a_readable_attachment(): void {
		$this->act_as_agent();
		$parent   = $this->admin_post( array( 'post_status' => 'trash' ) );
		$refused  = $this->image( $parent );
		$readable = $this->image();

		$this->read_of_returns_row_of( $refused, $readable );
		$this->assert_get_post_returns_row_of( $refused, $readable );

		$this->assertNull( $this->readable_attachment_id( $refused ), 'An attachment whose parent is trashed is refused while its read returns a readable attachment.' );
	}

	public function test_readable_attachment_returns_the_attachment_asked_for_on_clean_reads(): void {
		$this->act_as_agent();
		$parent   = $this->admin_post( array( 'post_status' => 'trash' ) );
		$refused  = $this->image( $parent );
		$readable = $this->image();

		$this->assertSame( $readable, $this->readable_attachment_id( $readable ), 'Control: a readable attachment on clean reads.' );
		$this->assertNull( $this->readable_attachment_id( $refused ), 'Control: an attachment whose parent is trashed on clean reads.' );
	}

	public function test_block_navigation_refuses_a_trashed_navigation_post_whose_read_returns_a_published_one(): void {
		$trashed   = self::factory()->post->create(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'trash',
				'post_author' => $this->admin_id(),
			)
		);
		$published = self::factory()->post->create(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
				'post_author' => $this->admin_id(),
			)
		);

		$this->read_of_returns_row_of( $trashed, $published );
		$this->assert_get_post_returns_row_of( $trashed, $published );

		$this->assertNull( MenuReader::block_navigation( $trashed ), 'A trashed navigation post is refused while its read returns a published one.' );
	}

	public function test_block_navigation_returns_the_navigation_post_asked_for_on_clean_reads(): void {
		$trashed   = self::factory()->post->create(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'trash',
				'post_author' => $this->admin_id(),
			)
		);
		$published = self::factory()->post->create(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
				'post_author' => $this->admin_id(),
			)
		);

		$found = MenuReader::block_navigation( $published );
		$this->assertInstanceOf( \WP_Post::class, $found, 'Control: a published navigation post on clean reads.' );
		$this->assertSame( $published, (int) $found->ID );
		$this->assertNull( MenuReader::block_navigation( $trashed ), 'Control: a trashed navigation post on clean reads.' );
	}

	public function test_fresh_post_read_refuses_a_post_whose_read_returns_another_post(): void {
		$asked = $this->admin_post();
		$other = $this->admin_post();

		$this->read_of_returns_row_of( $asked, $other );
		$this->assert_get_post_returns_row_of( $asked, $other );

		$this->assertNull( FreshPost::read( $asked ), 'A fresh read that returns another post is refused.' );
	}

	public function test_fresh_post_read_returns_the_post_asked_for_on_clean_reads(): void {
		$asked = $this->admin_post();

		$post = FreshPost::read( $asked );
		$this->assertInstanceOf( \WP_Post::class, $post, 'Control: a fresh read on clean reads returns the post.' );
		$this->assertSame( $asked, (int) $post->ID );
	}

	public function test_read_post_is_refused_for_the_agent_when_the_read_returns_a_readable_post(): void {
		$this->act_as_agent();
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$readable = $this->admin_post();

		$this->read_of_returns_row_of( $trashed, $readable );
		$this->assert_get_post_returns_row_of( $trashed, $readable );

		$answer = $this->inside_call( static fn(): bool => current_user_can( 'read_post', $trashed ) );
		$this->assertFalse( $answer, 'read_post on a post asked for is refused while its read returns a readable post.' );

		$this->clear_reads();
		$this->assertTrue( $this->inside_call( static fn(): bool => current_user_can( 'read_post', $readable ) ), 'Control: read_post on the readable post on clean reads.' );
	}

	public function test_delete_post_is_refused_for_the_agent_when_the_read_returns_a_post_it_may_trash(): void {
		$this->act_as_agent(
			array(
				Capabilities::TRASH   => true,
				Capabilities::PUBLISH => true,
			)
		);
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$readable = $this->admin_post();

		$this->read_of_returns_row_of( $trashed, $readable );
		$this->assert_get_post_returns_row_of( $trashed, $readable );

		$answer = $this->inside_call( static fn(): bool => current_user_can( 'delete_post', $trashed ), 'steadhand/trash-post', true );
		$this->assertFalse( $answer, 'delete_post on a post asked for is refused while its read returns a post the agent may trash.' );

		$this->clear_reads();
		$this->assertTrue( $this->inside_call( static fn(): bool => current_user_can( 'delete_post', $readable ), 'steadhand/trash-post', true ), 'Control: delete_post on the post the agent may trash, on clean reads.' );
	}

	public function test_edit_post_and_publish_post_are_refused_for_the_agent_when_the_read_returns_a_post_it_may_edit(): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$editable = $this->admin_post();

		foreach ( array( 'edit_post', 'publish_post' ) as $cap ) {
			$this->read_of_returns_row_of( $trashed, $editable );
			$this->assert_get_post_returns_row_of( $trashed, $editable );

			$answer = $this->inside_call( static fn(): bool => current_user_can( $cap, $trashed ), 'steadhand/update-post', true );
			$this->assertFalse( $answer, "$cap on a post asked for is refused while its read returns a post the agent may edit." );

			$this->clear_reads();
			$this->assertTrue( $this->inside_call( static fn(): bool => current_user_can( $cap, $editable ), 'steadhand/update-post', true ), "Control: $cap on the post the agent may edit, on clean reads." );
		}
	}

	public function test_add_post_meta_is_refused_for_the_agent_when_the_read_returns_a_readable_post(): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$readable = $this->admin_post();

		$this->read_of_returns_row_of( $trashed, $readable );
		$this->assert_get_post_returns_row_of( $trashed, $readable );

		$answer = $this->inside_call( static fn(): bool => current_user_can( 'add_post_meta', $trashed, 'steadhand_wrong_row', 'x' ), self::WRITE_ABILITY, true );
		$this->assertFalse( $answer, 'add_post_meta on a post asked for is refused while its read returns a readable post.' );
	}

	/**
	 * The answer of MetaCaps::map() for add_post_meta on a post, given core's answer of edit_post, inside a Steadhand call.
	 *
	 * @param int $agent   The agent.
	 * @param int $post_id Post ID.
	 * @return array<int, string>
	 */
	private function mapped_post_meta_answer( int $agent, int $post_id ): array {
		return $this->inside_call(
			static fn(): array => apply_filters( 'map_meta_cap', array( 'edit_post' ), 'add_post_meta', $agent, array( $post_id, 'steadhand_wrong_row' ) ),
			'steadhand/update-post',
			true
		);
	}

	/**
	 * Applies the map_meta_cap filter to core's answer for a post meta capability, so the answer of the menu item meta branch is seen
	 * alone: core's own answer is passed in, and the branch must not return it for a post asked for whose read returned another row.
	 */
	public function test_post_meta_cap_on_a_post_whose_read_returns_another_post_is_refused_whatever_core_answered(): void {
		$this->act_as_agent( array( Capabilities::PUBLISH => true ) );
		$agent    = get_current_user_id();
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$readable = $this->admin_post();

		$this->read_of_returns_row_of( $trashed, $readable );
		$this->assert_get_post_returns_row_of( $trashed, $readable );

		$answer = $this->mapped_post_meta_answer( $agent, $trashed );
		$this->assertSame( array( 'do_not_allow' ), $answer, 'A post asked for whose read returned another post gets do_not_allow, not core\'s answer.' );

		$this->clear_reads();
		$this->assertSame( array( 'edit_post' ), $this->mapped_post_meta_answer( $agent, $readable ), 'Control: a post that is not a menu item keeps core\'s answer on clean reads.' );
	}

	public function test_gallery_with_a_refused_image_whose_read_returns_a_readable_image_renders_nothing_of_it(): void {
		$this->act_as_agent();
		$parent  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$refused = $this->image( $parent, array( 'post_excerpt' => 'REFUSED-CAPTION' ) );
		$good    = $this->image( 0, array( 'post_excerpt' => 'GOOD-CAPTION' ) );
		$post    = $this->admin_post( array( 'post_content' => '[gallery ids="' . $good . ',' . $refused . '"]' ) );

		// Clean reads: a gallery that names a refused image is refused whole.
		$clean = $this->rendered_html( $post );
		$this->assertFalse( $this->shows_image( $refused, $clean ), 'Control: the refused image does not render on clean reads.' );
		$this->assertFalse( $this->shows_image( $good, $clean ), 'Control: the gallery is omitted on clean reads.' );

		$this->read_of_returns_row_of( $refused, $good );
		$this->assert_get_post_returns_row_of( $refused, $good );

		$html = $this->rendered_html( $post );
		$this->assertFalse( $this->shows_image( $refused, $html ), 'The refused image must not render when its read returns the readable one.' );
		$this->assertStringNotContainsString( 'REFUSED-CAPTION', $html, 'The refused caption must not render.' );
		$this->assertFalse( $this->shows_image( $good, $html ), 'The gallery is omitted, as it is on clean reads.' );

		$this->clear_reads();
		$this->assertSame( self::NOT_FOUND, $this->refusal_text( $this->tool_result( self::MEDIA, array( 'id' => $refused ) ) ), 'get-media refuses the same attachment on clean reads.' );
	}

	public function test_get_post_refuses_a_trashed_post_whose_read_returns_a_readable_post(): void {
		$this->act_as_agent();
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$readable = $this->admin_post( array( 'post_title' => 'READABLE-TITLE' ) );

		$this->read_of_returns_row_of( $trashed, $readable );
		$this->assert_get_post_returns_row_of( $trashed, $readable );

		$result = $this->tool_result( self::GET_POST, array( 'id' => $trashed ) );
		$this->assertSame( self::NOT_FOUND, $this->refusal_text( $result ), 'get-post refuses the trashed post asked for, with the standard refusal.' );
		$this->assertArrayNotHasKey( 'structuredContent', $result, 'No data of the readable post is returned.' );
	}

	public function test_get_post_returns_the_post_asked_for_on_clean_reads(): void {
		$this->act_as_agent();
		$trashed  = $this->admin_post( array( 'post_status' => 'trash' ) );
		$readable = $this->admin_post();

		$this->assertSame( $readable, $this->output( self::GET_POST, array( 'id' => $readable ) )['id'], 'Control: get-post returns the readable post on clean reads.' );
		$this->assertSame( self::NOT_FOUND, $this->refusal_text( $this->tool_result( self::GET_POST, array( 'id' => $trashed ) ) ), 'Control: get-post refuses the trashed post on clean reads.' );
	}
}
