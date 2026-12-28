<?php
/**
 * The object arguments of the meta capabilities (SPEC §14.1). Core casts the first argument of edit_post_meta, add_post_meta,
 * delete_post_meta and the three comment meta capabilities with (int), so an object is answered as the post or comment with ID 1.
 * These tests put a real row at ID 1 and check that an object of another post or comment is refused, whatever ID 1 is answered with.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Closure;
use Steadhand\Capabilities;
use Steadhand\Pipeline\Pipeline;

/**
 * Every answer is asked from inside a real pipeline call, through NamedProbe, so the answer is the one a real call gets.
 *
 * The fixtures put rows at ID 1 on purpose. The tests that need an answer for ID 1 can only show a wrong answer when ID 1 really
 * exists: core's answer for a missing post or comment is do_not_allow, which would hide the bug. This is the one place in the test
 * suite where ID 1 is hard-coded. A fresh install may hold a sample post at ID 1, so it is removed first, and the test transaction
 * rolls every change back.
 *
 * Object calls are silenced with @, because core's (int) cast of an object is a PHP warning, which the test framework would turn
 * into an error. The answer is what is tested.
 */
final class MetaObjectTest extends TestCase {

	private const UPDATE_POST = 'steadhand/update-post';
	private const UPDATE_MENU = 'steadhand/update-menu';

	/** A meta key that WordPress does not protect, so core asks nothing about the key itself. */
	private const META_KEY = 'steadhand_fixture_key';

	/**
	 * Runs $check inside a real call of the named ability and returns the check's answer.
	 *
	 * @param string  $ability Ability name the probe runs as.
	 * @param Closure $check   Check to run inside the call.
	 * @return mixed
	 */
	private function inside( string $ability, Closure $check ): mixed {
		$result = ( new Pipeline( new SpyLogger() ) )->run( new NamedProbe( $ability, $check, true ), array() );
		$this->assertIsArray( $result, 'The probe call must be allowed to run.' );

		return $result['answer'];
	}

	/**
	 * Creates a post by another author in the given status. Returns its ID.
	 *
	 * @param string $status Post status.
	 */
	private function other_post( string $status ): int {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );

		return self::factory()->post->create(
			array(
				'post_status' => $status,
				'post_author' => $author,
			)
		);
	}

	/**
	 * Puts a post at ID 1 with the given fields. Returns its ID, which must be 1.
	 *
	 * @param array<string, mixed> $fields Post fields.
	 */
	private function post_at_id_one( array $fields ): int {
		if ( null !== get_post( 1 ) ) {
			wp_delete_post( 1, true );
		}

		$id = self::factory()->post->create( array_merge( $fields, array( 'import_id' => 1 ) ) );
		$this->assertSame( 1, $id, 'The fixture must take post ID 1.' );

		return $id;
	}

	/**
	 * Puts a published classic menu item at ID 1, in the given menu. Returns its ID, which must be 1.
	 *
	 * @param int $menu Menu term ID.
	 */
	private function menu_item_at_id_one( int $menu ): int {
		if ( null !== get_post( 1 ) ) {
			wp_delete_post( 1, true );
		}

		$item = wp_insert_post(
			array(
				'import_id'   => 1,
				'post_type'   => 'nav_menu_item',
				'post_status' => 'publish',
				'post_title'  => 'Fixture item at ID 1',
			)
		);
		$this->assertSame( 1, $item, 'The menu item fixture must take post ID 1.' );
		wp_set_object_terms( 1, array( $menu ), 'nav_menu' );

		return 1;
	}

	/**
	 * Puts a comment at ID 1 on the given post. Core's comment factory cannot set an ID, so the row is written directly, and the
	 * comment cache is cleared. Core answers a comment meta capability do_not_allow for a comment that does not exist, so this row
	 * is what makes the answer for ID 1 a real one.
	 *
	 * @param int $post_id The post the comment belongs to.
	 */
	private function comment_at_id_one( int $post_id ): void {
		global $wpdb;

		if ( null !== get_comment( 1 ) ) {
			wp_delete_comment( 1, true );
		}

		$now = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A test fixture with an explicit comment ID; the transaction rolls it back.
		$wpdb->insert(
			$wpdb->comments,
			array(
				'comment_ID'       => 1,
				'comment_post_ID'  => $post_id,
				'comment_author'   => 'Fixture',
				'comment_content'  => 'Fixture comment at ID 1',
				'comment_date'     => $now,
				'comment_date_gmt' => get_gmt_from_date( $now ),
				'comment_approved' => '1',
				'comment_type'     => 'comment',
			)
		);
		clean_comment_cache( 1 );

		$this->assertInstanceOf( \WP_Comment::class, get_comment( 1 ), 'The comment fixture must take comment ID 1.' );
	}

	/**
	 * An agent inside update-post, with post ID 1 a draft and another author's published post. Core answers an object of the published
	 * post as post 1, which the agent may write as a draft, so the object is wrongly granted unless the mapping refuses it.
	 */
	public function test_inside_update_post_an_object_of_another_published_post_is_refused_for_edit_post_meta(): void {
		wp_set_current_user( $this->make_agent() );

		$draft     = $this->post_at_id_one(
			array(
				'post_status' => 'draft',
				'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ),
			)
		);
		$published = $this->other_post( 'publish' );

		$answers = $this->inside(
			self::UPDATE_POST,
			static fn(): array => array(
				'control'   => current_user_can( 'edit_post_meta', $draft, self::META_KEY ),
				'by_id'     => current_user_can( 'edit_post_meta', $published, self::META_KEY ),
				'by_object' => @current_user_can( 'edit_post_meta', get_post( $published ), self::META_KEY ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Core's (int) cast warns; the answer is what is tested.
			)
		);

		$this->assertTrue( $answers['control'], 'Control: edit_post_meta on the draft that is post ID 1, by its ID.' );
		$this->assertFalse( $answers['by_id'], 'edit_post_meta on the published post, by its ID.' );
		$this->assertFalse( $answers['by_object'], 'edit_post_meta on the published post object, which must not be answered as post 1.' );
	}

	/**
	 * An agent inside update-menu, with post ID 1 a published classic menu item that the call may edit. Core answers an attachment
	 * object as that menu item, so the grant would reach the attachment's meta unless the mapping refuses the object.
	 */
	public function test_inside_update_menu_an_attachment_object_is_refused_for_edit_post_meta(): void {
		$menu = wp_create_nav_menu( 'Steadhand object menu' );
		$this->assertIsInt( $menu, 'The menu fixture must be created.' );
		$this->menu_item_at_id_one( $menu );

		$attachment_id = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/png',
			)
		);
		$attachment    = get_post( $attachment_id );

		wp_set_current_user(
			$this->make_agent(
				array(
					Capabilities::MENUS   => true,
					Capabilities::PUBLISH => true,
				)
			)
		);

		$answers = $this->inside(
			self::UPDATE_MENU,
			static fn(): array => array(
				'control'   => current_user_can( 'edit_post', 1 ),
				'by_id'     => current_user_can( 'edit_post_meta', $attachment_id, self::META_KEY ),
				'by_object' => @current_user_can( 'edit_post_meta', $attachment, self::META_KEY ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Core's (int) cast warns; the answer is what is tested.
			)
		);

		$this->assertTrue( $answers['control'], 'Control: edit_post on the menu item that is post ID 1 is granted inside update-menu.' );
		$this->assertFalse( $answers['by_id'], 'edit_post_meta on the attachment, by its ID.' );
		$this->assertFalse( $answers['by_object'], 'edit_post_meta on the attachment object, which must not be answered as post 1.' );
	}

	/**
	 * An agent inside a call, with comment ID 1 on a draft the agent may write, and another comment on a published post the agent may
	 * not publish. Core answers the comment object as comment 1, so the object is granted unless the mapping refuses it.
	 */
	public function test_inside_a_call_a_comment_object_is_refused_for_the_comment_meta_capabilities(): void {
		wp_set_current_user( $this->make_agent() );

		$draft = $this->other_post( 'draft' );
		$this->comment_at_id_one( $draft );

		$published = $this->other_post( 'publish' );
		$other     = (int) self::factory()->comment->create(
			array(
				'comment_post_ID'  => $published,
				'comment_approved' => '1',
			)
		);
		$object    = get_comment( $other );

		$answers = $this->inside(
			self::UPDATE_POST,
			static fn(): array => array(
				'control'        => current_user_can( 'add_comment_meta', 1, self::META_KEY ),
				'add_by_id'      => current_user_can( 'add_comment_meta', $other, self::META_KEY ),
				'add_by_object'  => @current_user_can( 'add_comment_meta', $object, self::META_KEY ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Core's (int) cast warns; the answer is what is tested.
				'edit_by_object' => @current_user_can( 'edit_comment_meta', $object, self::META_KEY ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- As above.
				'del_by_object'  => @current_user_can( 'delete_comment_meta', $object, self::META_KEY ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- As above.
			)
		);

		$this->assertTrue( $answers['control'], 'Control: add_comment_meta on comment ID 1, by its ID, on a draft the agent may write.' );
		$this->assertFalse( $answers['add_by_id'], 'add_comment_meta on the other comment, by its ID.' );
		$this->assertFalse( $answers['add_by_object'], 'add_comment_meta on the other comment object, which must not be answered as comment 1.' );
		$this->assertFalse( $answers['edit_by_object'], 'edit_comment_meta on the other comment object.' );
		$this->assertFalse( $answers['del_by_object'], 'delete_comment_meta on the other comment object.' );
	}

	/**
	 * Inside a call, edit_comment is still answered for a comment object as that comment, which is the one case where core takes an object. The
	 * comment object of comment ID 1 and of another comment each get the answer for their own ID.
	 */
	public function test_inside_a_call_edit_comment_is_answered_for_a_comment_object_as_that_comment(): void {
		wp_set_current_user( $this->make_agent() );

		$draft = $this->other_post( 'draft' );
		$this->comment_at_id_one( $draft );

		$published = $this->other_post( 'publish' );
		$other     = (int) self::factory()->comment->create(
			array(
				'comment_post_ID'  => $published,
				'comment_approved' => '1',
			)
		);

		$answers = $this->inside(
			self::UPDATE_POST,
			static fn(): array => array(
				'one_by_id'     => current_user_can( 'edit_comment', 1 ),
				'one_by_object' => current_user_can( 'edit_comment', get_comment( 1 ) ),
				'other_by_id'   => current_user_can( 'edit_comment', $other ),
				'other_by_obj'  => current_user_can( 'edit_comment', get_comment( $other ) ),
			)
		);

		$this->assertTrue( $answers['one_by_id'], 'Control: edit_comment on comment ID 1, by its ID, on a draft the agent may write.' );
		$this->assertSame( $answers['one_by_id'], $answers['one_by_object'], 'The comment object of ID 1 is answered as comment 1.' );
		$this->assertFalse( $answers['other_by_id'], 'edit_comment on the published post\'s comment, by its ID.' );
		$this->assertSame( $answers['other_by_id'], $answers['other_by_obj'], 'The comment object is answered as its own comment.' );
	}
}
