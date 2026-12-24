<?php
/**
 * The steadhand/get-rendered check of the navigation menu WordPress falls back to, for a core/navigation block that names no menu
 * and has no inner blocks (FreshPost::confirmed_post(), SPEC §14.1).
 *
 * Core takes that menu from WP_Navigation_Fallback::get_fallback(), a WP_Query whose result and post objects come from the caches. A
 * menu set to draft in its row, or a cached object that differs from its row, must not render through that fallback. Each negative
 * test first shows the bad state at the point core reads it (the fallback is the menu, and its cached object is the wrong one), so a
 * pass cannot come from another cause. Each negative test has a positive control in the same post, so an empty render cannot pass by
 * accident. The menus carry their own marker text, which must not render.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Covers the fallback menu of a core/navigation block with neither ref nor navigationMenuId.
 */
final class GetRenderedNavigationFallbackTest extends ReadToolTestCase {

	private const TOOL_NAME = 'steadhand-get-rendered';
	private const POST_ROW  = 'steadhand:post_row';
	private const NAV_BLOCK = 'core/navigation';

	/**
	 * Query filters this class adds, removed in tearDown().
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	/**
	 * Removes every filter this class added, so later reads are honest again.
	 */
	protected function tearDown(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();

		parent::tearDown();
	}

	/**
	 * Skips the calling test when the navigation block is not registered in this WordPress version.
	 */
	private function require_navigation_block(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( self::NAV_BLOCK ) ) {
			$this->markTestSkipped( self::NAV_BLOCK . ' is not registered in this WordPress version.' );
		}
	}

	/**
	 * Creates a navigation menu whose only link carries the marker as its label.
	 *
	 * @param string $marker Text printed by the menu's link.
	 * @param string $status Post status of the menu.
	 * @param string $date   Post date, or empty for the current time. Use a past date so a published menu stays published.
	 * @return int Menu ID.
	 */
	private function menu( string $marker, string $status = 'publish', string $date = '' ): int {
		$fields = array(
			'post_type'    => 'wp_navigation',
			'post_status'  => $status,
			'post_title'   => 'Menu ' . $marker,
			'post_content' => '<!-- wp:navigation-link {"label":"' . $marker . '","url":"https://example.org/menu"} /-->',
		);
		if ( '' !== $date ) {
			$fields['post_date']     = $date;
			$fields['post_date_gmt'] = $date;
		}

		return $this->admin_post( $fields );
	}

	/**
	 * Creates a published page whose content is the given block markup.
	 *
	 * @param string $content Post content.
	 * @return int Page ID.
	 */
	private function page( string $content ): int {
		return $this->admin_post( array( 'post_content' => $content ) );
	}

	/**
	 * A paragraph that is printed when the page renders, so a render that prints nothing of the menus is still seen to render.
	 *
	 * @param string $text Paragraph text.
	 */
	private function control_paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * A navigation block that names no menu and has no inner blocks, so core renders the fallback menu.
	 */
	private function bare_navigation(): string {
		return '<!-- wp:navigation /-->';
	}

	/**
	 * Renders a page as the agent and returns its HTML.
	 *
	 * @param int $page Page ID.
	 */
	private function html_of( int $page ): string {
		return $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];
	}

	/**
	 * What WordPress's fallback lookup returns at render time, with the creation filter on as render_guards() sets it, so that
	 * nothing is created by this read. Null when there is no published navigation menu.
	 */
	private function fallback_menu(): ?\WP_Post {
		$no_create = static fn(): bool => false;
		add_filter( 'wp_navigation_should_create_fallback', $no_create, PHP_INT_MAX );

		try {
			return \WP_Navigation_Fallback::get_fallback();
		} finally {
			remove_filter( 'wp_navigation_should_create_fallback', $no_create, PHP_INT_MAX );
		}
	}

	/**
	 * Runs core's fallback query outside the render, so that the query cache names the fallback menu before its row changes.
	 * A render's own query is uncached (GetRendered::uncached_query()), so a warm render no longer fills that cache. The
	 * tests that need the query cache to name a menu call this first.
	 */
	private function warm_fallback_query(): void {
		$this->fallback_menu();
	}

	/**
	 * Replaces the cached object of a post with a copy whose post_status is the given status, and checks that get_post()
	 * now returns that copy.
	 *
	 * @param int    $id     Post ID whose cache entry is replaced.
	 * @param string $status Status the cached object claims.
	 */
	private function poison_cached_status( int $id, string $status ): void {
		$copy              = clone get_post( $id );
		$copy->post_status = $status;
		wp_cache_set( $id, $copy, 'posts' );

		$this->assertSame( $status, get_post( $id )->post_status, 'The poisoned object must be what get_post() returns.' );
	}

	/**
	 * Replaces the cached object of a post with a copy whose given fields have the given values. Every other field is unchanged.
	 *
	 * @param int                   $id     Post ID whose cache entry is replaced.
	 * @param array<string, string> $fields Field name and the value the cached object gets.
	 */
	private function poison_cached_fields( int $id, array $fields ): void {
		$copy = clone get_post( $id );
		foreach ( $fields as $field => $value ) {
			$copy->{$field} = $value;
		}
		wp_cache_set( $id, $copy, 'posts' );
	}

	/**
	 * The post_status of a post as its stored row says, read straight from the table, not through the object cache.
	 *
	 * @param int $id Post ID.
	 */
	private function stored_status( int $id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A test read of the stored row, which the cache must not answer.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM $wpdb->posts WHERE ID = %d", $id ) );
	}

	/**
	 * The number of wp_navigation rows in the table, read straight from it.
	 */
	private function navigation_row_count(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A test count of the stored rows.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s", 'wp_navigation' ) );
	}

	/**
	 * Blanks the whole-row read of one menu (steadhand:post_row), and counts how many were blanked. The page's own reads and
	 * core's reads still run, so the page is still readable and only the menu's row read fails.
	 *
	 * @param int $menu  Menu ID whose row read is blanked.
	 * @param int $count Incremented for each blanked statement.
	 */
	private function blank_row_read_of( int $menu, int &$count ): void {
		$pattern = '/WHERE ID = ' . $menu . '$/';
		$hook    = static function ( $query ) use ( &$count, $pattern ): string {
			$text = trim( (string) $query );
			if ( str_contains( $text, self::POST_ROW ) && 1 === preg_match( $pattern, $text ) ) {
				++$count;

				return '';
			}

			return (string) $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Control: a navigation block with no menu named renders the fallback menu's link.
	 */
	public function test_a_navigation_with_no_menu_named_renders_the_fallback_menu(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'FALLBACK-CONTROL-7731' );
		$page = $this->page( $this->bare_navigation() . "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-PUBLISHED' ) );

		$this->assertSame( $menu, (int) $this->fallback_menu()->ID, 'The fallback menu must be the one published menu.' );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'FALLBACK-CONTROL-7731', $html );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-PUBLISHED', $html );
	}

	/**
	 * The only navigation menu is set to draft in its row after a render has warmed the caches, with no cache clean. The query
	 * cache still names it and its cached object still says publish, so core would render it. The stored row refuses it.
	 */
	public function test_a_fallback_menu_set_to_draft_in_its_row_after_a_warm_render_renders_nothing(): void {
		global $wpdb;

		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'FALLBACK-DRAFT-7731' );
		$page = $this->page( $this->bare_navigation() . "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-DRAFT' ) );

		$this->assertStringContainsString( 'FALLBACK-DRAFT-7731', $this->html_of( $page ), 'Control: the warm render prints the menu.' );
		$this->warm_fallback_query();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A test change to the stored row that leaves the object cache alone.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $menu ) );

		$this->assertSame( 'draft', $this->stored_status( $menu ), 'The stored row must be a draft.' );
		$fallback = $this->fallback_menu();
		$this->assertInstanceOf( \WP_Post::class, $fallback, 'Core must still find the fallback from the warm query cache.' );
		$this->assertSame( $menu, (int) $fallback->ID );
		$this->assertSame( 'publish', $fallback->post_status, 'The cached object must still say publish, which is what core would read.' );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'FALLBACK-DRAFT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-DRAFT', $html );
	}

	/**
	 * The fallback menu's cached object holds other content and title, with every other field unchanged. Core would print the cached
	 * text, so neither the cached text nor the stored text renders.
	 */
	public function test_a_fallback_menu_whose_cached_content_and_title_differ_from_its_row_renders_nothing(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'FALLBACK-CONTENT-7731' );
		$page = $this->page( $this->bare_navigation() . "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-CONTENT' ) );

		$this->assertStringContainsString( 'FALLBACK-CONTENT-7731', $this->html_of( $page ), 'Control: the stored menu renders.' );

		$this->poison_cached_fields(
			$menu,
			array(
				'post_content' => '<!-- wp:navigation-link {"label":"CACHED-FALLBACK-CONTENT-7731","url":"https://example.org/menu"} /-->',
			)
		);

		$fallback = $this->fallback_menu();
		$this->assertInstanceOf( \WP_Post::class, $fallback );
		$this->assertSame( $menu, (int) $fallback->ID, 'Core must read the poisoned menu as its fallback.' );
		$this->assertStringContainsString( 'CACHED-FALLBACK-CONTENT-7731', (string) $fallback->post_content, 'The fallback must hold the cached text.' );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'CACHED-FALLBACK-CONTENT-7731', $html );
		$this->assertStringNotContainsString( 'FALLBACK-CONTENT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-CONTENT', $html );
	}

	/**
	 * The fallback menu's stored-row read is blanked. Unblanked, the menu renders, so the blanking is what refuses it. The blanked
	 * reads are counted.
	 */
	public function test_a_fallback_menu_whose_stored_row_read_is_blanked_renders_nothing(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'FALLBACK-BLANKED-7731' );
		$page = $this->page( $this->bare_navigation() . "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-BLANKED' ) );

		$this->assertStringContainsString( 'FALLBACK-BLANKED-7731', $this->html_of( $page ), 'Control: unblanked, the menu renders.' );
		$this->assertSame( $menu, (int) $this->fallback_menu()->ID, 'Core must read this menu as its fallback.' );

		$blanked = 0;
		$this->blank_row_read_of( $menu, $blanked );
		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'FALLBACK-BLANKED-7731', $html );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-BLANKED', $html );
		$this->assertGreaterThan( 0, $blanked, 'The stored-row read of the fallback menu must have been blanked.' );
	}

	/**
	 * With no navigation menu at all, a navigation block with no menu named still renders what it rendered before: core's page list
	 * of the published pages. No navigation menu is created: the creation filter in render_guards() keeps get_fallback() from making one.
	 */
	public function test_with_no_navigation_menu_the_block_renders_the_page_list_and_creates_none(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'FALLBACK-LISTED-PAGE-7731',
			)
		);
		$page = $this->page( $this->bare_navigation() . "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-NONE' ) );

		$this->assertSame( 0, $this->navigation_row_count(), 'The test starts with no navigation menu.' );
		$this->assertNull( $this->fallback_menu(), 'Core must find no fallback menu, so it renders its page list.' );

		$html = $this->html_of( $page );

		$this->assertSame( 0, $this->navigation_row_count(), 'Rendering must not create a navigation menu.' );
		$this->assertStringContainsString( 'FALLBACK-LISTED-PAGE-7731', $html, 'The page-list fallback must still list the published page.' );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-NONE', $html );
	}

	/**
	 * A navigation block with inner blocks renders them, and does not use the fallback menu, so a draft fallback menu whose cached
	 * object says publish does not block it. Every post is created before the row is changed, because creating a post clears the
	 * query cache. The fallback state is asserted before the render, so core would read the draft menu as its fallback.
	 */
	public function test_a_navigation_with_inner_blocks_ignores_a_draft_fallback_menu_whose_cached_object_says_publish(): void {
		global $wpdb;

		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'FALLBACK-INNER-DRAFT-7731' );
		$warm = $this->page( $this->bare_navigation() );
		$page = $this->page(
			'<!-- wp:navigation --><!-- wp:navigation-link {"label":"FALLBACK-INNER-LINK-7731","url":"https://example.org/inner"} /--><!-- /wp:navigation -->'
			. "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-INNER' )
		);
		$this->html_of( $warm );
		$this->warm_fallback_query();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A test change to the stored row that leaves the object cache alone.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $menu ) );
		$this->poison_cached_status( $menu, 'publish' );

		$fallback = $this->fallback_menu();
		$this->assertInstanceOf( \WP_Post::class, $fallback );
		$this->assertSame( $menu, (int) $fallback->ID, 'Core must read the draft menu as its fallback.' );
		$this->assertSame( 'publish', $fallback->post_status, 'The fallback must be the cached object that says publish.' );
		$this->assertSame( 'draft', $this->stored_status( $menu ), 'The stored row must be a draft.' );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'FALLBACK-INNER-LINK-7731', $html, 'The block with inner blocks renders its own links.' );
		$this->assertStringNotContainsString( 'FALLBACK-INNER-DRAFT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-INNER', $html );
	}

	/**
	 * A navigation block that names a good published menu by ref renders that menu, while the fallback menu is a draft behind a warm
	 * cache. The fallback is not the menu the block names, so it must not block the block.
	 */
	public function test_a_navigation_naming_a_good_menu_renders_it_while_the_fallback_is_a_draft_behind_a_warm_cache(): void {
		global $wpdb;

		$this->require_navigation_block();
		$this->act_as_agent();
		$good     = $this->menu( 'FALLBACK-REF-GOOD-7731', 'publish', '2020-01-01 00:00:00' );
		$menu     = $this->menu( 'FALLBACK-REF-DRAFT-7731', 'publish', '2020-01-02 00:00:00' );
		$ref_page = $this->page( '<!-- wp:navigation {"ref":' . $good . '} /-->' . "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-REF-GOOD' ) );
		$warm     = $this->page( $this->bare_navigation() );
		$this->html_of( $warm );
		$this->warm_fallback_query();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A test change to the stored row that leaves the object cache alone.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $menu ) );

		$fallback = $this->fallback_menu();
		$this->assertInstanceOf( \WP_Post::class, $fallback );
		$this->assertSame( $menu, (int) $fallback->ID, 'Core must read the draft menu as its fallback.' );
		$this->assertSame( 'publish', $fallback->post_status, 'The fallback must be the cached object that says publish.' );
		$this->assertSame( 'draft', $this->stored_status( $menu ), 'The stored row must be a draft.' );

		$html = $this->html_of( $ref_page );

		$this->assertStringContainsString( 'FALLBACK-REF-GOOD-7731', $html, 'The good menu named by ref must still render.' );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-REF-GOOD', $html );
		$this->assertStringNotContainsString( 'FALLBACK-REF-DRAFT-7731', $html );
	}

	/**
	 * The fallback menu is set to draft in its row with no cache clean, and its cached object is then deleted, so the object is read
	 * from the row and says draft. The query cache still names the menu. The status check refuses the block, which would otherwise
	 * render.
	 */
	public function test_a_fallback_menu_set_to_draft_with_a_fresh_object_is_left_out(): void {
		global $wpdb;

		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'FALLBACK-FRESH-DRAFT-7731' );
		$page = $this->page( $this->bare_navigation() . "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-FRESH-DRAFT' ) );

		$this->assertStringContainsString( 'FALLBACK-FRESH-DRAFT-7731', $this->html_of( $page ), 'Control: the warm render prints the menu.' );
		$this->warm_fallback_query();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A test change to the stored row that leaves the object cache alone.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $menu ) );
		wp_cache_delete( $menu, 'posts' );

		$fallback = $this->fallback_menu();
		$this->assertInstanceOf( \WP_Post::class, $fallback );
		$this->assertSame( $menu, (int) $fallback->ID, 'Core must still name the menu from the warm query cache.' );
		$this->assertSame( 'draft', $fallback->post_status, 'The object read after the cache delete must come from the draft row.' );
		$this->assertSame( 'draft', $this->stored_status( $menu ), 'The stored row must be a draft.' );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'FALLBACK-FRESH-DRAFT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-FRESH-DRAFT', $html );
	}

	/**
	 * The fallback menu's row is changed to another post type with no cache clean, and its cached object is then deleted, so the
	 * object is read from the row and has that type. The query cache still names the menu. The type check refuses the block, which
	 * would otherwise render.
	 */
	public function test_a_fallback_menu_changed_to_another_post_type_with_a_fresh_object_is_left_out(): void {
		global $wpdb;

		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'FALLBACK-FRESH-TYPE-7731' );
		$page = $this->page( $this->bare_navigation() . "\n\n" . $this->control_paragraph( 'CONTROL-FALLBACK-FRESH-TYPE' ) );

		$this->assertStringContainsString( 'FALLBACK-FRESH-TYPE-7731', $this->html_of( $page ), 'Control: the warm render prints the menu.' );
		$this->warm_fallback_query();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A test change to the stored row that leaves the object cache alone.
		$wpdb->update( $wpdb->posts, array( 'post_type' => 'post' ), array( 'ID' => $menu ) );
		wp_cache_delete( $menu, 'posts' );

		$fallback = $this->fallback_menu();
		$this->assertInstanceOf( \WP_Post::class, $fallback );
		$this->assertSame( $menu, (int) $fallback->ID, 'Core must still name the menu from the warm query cache.' );
		$this->assertSame( 'post', $fallback->post_type, 'The object read after the cache delete must come from the changed row.' );
		$this->assertSame( 'publish', $fallback->post_status, 'The status is still publish, so only the type can refuse.' );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'FALLBACK-FRESH-TYPE-7731', $html );
		$this->assertStringContainsString( 'CONTROL-FALLBACK-FRESH-TYPE', $html );
	}
}
