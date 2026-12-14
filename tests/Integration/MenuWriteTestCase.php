<?php
/**
 * Shared base for the update-menu write tests: the menu fixtures, the write helpers of PostWriteTestCase, and the theme location.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Pipeline\Pipeline;
use Steadhand\Plugin;

/**
 * Base for the menu write tests. Fixtures are created as the current user (none, or the administrator when a test sets it), and the
 * agent is made the current user by act_as_agent() or by a test.
 */
abstract class MenuWriteTestCase extends PostWriteTestCase {

	use MenuFixtures;

	/**
	 * The name of the update-menu ability.
	 */
	protected const UPDATE = 'steadhand/update-menu';

	/**
	 * Theme location registered for these tests.
	 */
	protected const LOCATION = 'steadhand_primary';

	/**
	 * An ID no menu or item has.
	 */
	protected const MISSING_ID = 987654321;

	/**
	 * Filters and actions this test added, removed in tearDown().
	 *
	 * @var array<int, array{0: string, 1: callable, 2: int}>
	 */
	private array $added = array();

	/**
	 * Registers the location for each test.
	 */
	protected function setUp(): void {
		parent::setUp();
		register_nav_menus( array( self::LOCATION => 'Steadhand primary' ) );
	}

	/**
	 * Removes what the test added, and the location.
	 */
	protected function tearDown(): void {
		foreach ( $this->added as $entry ) {
			remove_filter( $entry[0], $entry[1], $entry[2] );
		}
		$this->added = array();

		remove_theme_mod( 'nav_menu_locations' );
		unregister_nav_menu( self::LOCATION );
		parent::tearDown();
	}

	/**
	 * Adds a filter or action that tearDown() removes. The arguments match add_filter().
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted arguments.
	 */
	protected function on( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
		add_filter( $hook, $callback, $priority, $args );
		$this->added[] = array( $hook, $callback, $priority );
	}

	/**
	 * The classic menu term, read fresh.
	 *
	 * @param int $menu_id Menu term ID.
	 */
	protected function menu_term( int $menu_id ): \WP_Term {
		$term = wp_get_nav_menu_object( $menu_id );
		$this->assertInstanceOf( \WP_Term::class, $term, 'The menu fixture must exist.' );

		return $term;
	}

	/**
	 * The text of the warning for a call that changed the menu with no record of the state before it.
	 */
	protected const NO_RECORD = 'Steadhand could not keep a record of the state before this change, so there is no record of it.';

	/**
	 * A new update-menu ability object from the plugin's registry. Registry::abilities() builds new objects on each call, so this is not
	 * the object the pipeline calls. A test that needs one object for snapshot() and execute() keeps the object it gets here.
	 *
	 * @throws \RuntimeException When the ability is not registered.
	 */
	protected function update_menu_ability(): object {
		foreach ( ( new Plugin() )->registry()->abilities() as $ability ) {
			if ( self::UPDATE === $ability->name() ) {
				return $ability;
			}
		}

		throw new \RuntimeException( 'The update-menu ability must be registered.' );
	}

	/**
	 * Runs $work as a write call of update-menu, the way the pipeline runs one: update-menu is the innermost call, and a write is under way,
	 * so the menu's grants apply and the writer runs. The pipeline runs snapshot() and execute() one after the other, so a test that needs
	 * a change between the two calls on one ability object cannot use the pipeline. Pipeline's enter, leave, enter_write and leave_write
	 * are private, so they are called by reflection, and each leave is in a finally block with its enter. Use it for nothing else.
	 *
	 * @param callable $work The work.
	 * @return mixed
	 */
	protected function as_update_menu_write( callable $work ): mixed {
		$enter       = new \ReflectionMethod( Pipeline::class, 'enter' );
		$leave       = new \ReflectionMethod( Pipeline::class, 'leave' );
		$enter_write = new \ReflectionMethod( Pipeline::class, 'enter_write' );
		$leave_write = new \ReflectionMethod( Pipeline::class, 'leave_write' );

		$enter->invoke( null, true, self::UPDATE );
		try {
			$enter_write->invoke( null );
			try {
				return $work();
			} finally {
				$leave_write->invoke( null );
			}
		} finally {
			$leave->invoke( null );
		}
	}

	/**
	 * Asserts a refusal with its code, and optionally its text, which must be the text without the code suffix.
	 *
	 * @param mixed       $result  The result.
	 * @param string      $code    Expected code.
	 * @param string|null $message Expected text, or null to skip it.
	 */
	protected function assert_refused( mixed $result, string $code, ?string $message = null ): void {
		$this->assertWPError( $result, 'The call must be refused.' );
		$this->assertSame( $code, $result->get_error_code() );
		if ( null !== $message ) {
			$this->assertSame( $message, $result->get_error_message() );
		}
	}

	/**
	 * Asserts the generic refusal for an item the caller may not change, or that is not in the menu.
	 *
	 * @param mixed $result The result.
	 */
	protected function assert_generic( mixed $result ): void {
		$this->assert_refused( $result, 'steadhand_forbidden', 'Not found, or this agent may not access it.' );
	}

	/**
	 * The number of rows WordPress holds for a meta key of a post, read uncached.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 */
	protected function rows_of( int $post_id, string $key ): int {
		wp_cache_delete( $post_id, 'post_meta' );

		return count( get_post_meta( $post_id, $key, false ) );
	}

	/**
	 * The raw stored row of a post, read uncached.
	 *
	 * @param int $post_id Post ID.
	 */
	protected function raw_row( int $post_id ): \WP_Post {
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		$this->assertInstanceOf( \WP_Post::class, $post, 'The post must exist.' );

		return $post;
	}
}
