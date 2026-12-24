<?php
/**
 * The steadhand/get-rendered check that the navigation menu a core/navigation block names is confirmed against its stored row
 * (FreshPost::confirmed_post(), SPEC §14.1).
 *
 * A cached post object can say published while its row says draft, or the cache key of a draft can hold another menu's object.
 * Each negative test first shows that the cached object really is the wrong one (at the gate, before the block is judged), so a
 * pass cannot come from another cause. Each negative test has a positive control in the same post, so an empty render cannot pass
 * by accident. The menus carry their own marker text, which must not render.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Covers the navigation menu a core/navigation block names by ref, and by the legacy navigationMenuId attribute.
 */
final class GetRenderedNavigationStoredRowTest extends ReadToolTestCase {

	private const TOOL_NAME  = 'steadhand-get-rendered';
	private const POST_CHECK = 'steadhand:post_check';
	private const NAV_BLOCK  = 'core/navigation';

	/**
	 * Query filters this class adds, removed in tearDown().
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	/**
	 * Other filters this class adds (name, callback), removed in tearDown().
	 *
	 * @var array<int, array{0: string, 1: callable}>
	 */
	private array $filters = array();

	/**
	 * Removes every filter this class added, so later reads are honest again.
	 */
	protected function tearDown(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();

		foreach ( $this->filters as $filter ) {
			remove_filter( $filter[0], $filter[1] );
		}
		$this->filters = array();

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
	 * @return int Menu ID.
	 */
	private function menu( string $marker, string $status = 'publish' ): int {
		return $this->admin_post(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => $status,
				'post_title'   => 'Menu ' . $marker,
				'post_content' => '<!-- wp:navigation-link {"label":"' . $marker . '","url":"https://example.org/menu"} /-->',
			)
		);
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
	 * A navigation block that names the menu by ref.
	 *
	 * @param int $menu Menu ID.
	 */
	private function ref_block( int $menu ): string {
		return '<!-- wp:navigation {"ref":' . $menu . '} /-->';
	}

	/**
	 * A navigation block that names the menu by the legacy navigationMenuId attribute.
	 *
	 * @param int $menu Menu ID.
	 */
	private function legacy_block( int $menu ): string {
		return '<!-- wp:navigation {"navigationMenuId":' . $menu . '} /-->';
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
	 * Renders a page as the agent and returns its HTML.
	 *
	 * @param int $page Page ID.
	 */
	private function html_of( int $page ): string {
		return $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];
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
	 * Records what get_post() returns for a menu when the navigation block reaches pre_render_block, which is before the
	 * navigation check runs for it. Returns the record, filled in during the render.
	 *
	 * @param int $menu Menu ID.
	 * @return object{hits: int, id: int|null, status: string|null}
	 */
	private function record_menu_at_the_gate( int $menu ): object {
		$seen = (object) array(
			'hits'   => 0,
			'id'     => null,
			'status' => null,
		);

		$hook = static function ( $pre, $parsed ) use ( $menu, $seen ) {
			if ( self::NAV_BLOCK === ( $parsed['blockName'] ?? null ) ) {
				$post         = get_post( $menu );
				$seen->hits   = $seen->hits + 1;
				$seen->id     = $post instanceof \WP_Post ? (int) $post->ID : null;
				$seen->status = $post instanceof \WP_Post ? (string) $post->post_status : null;
			}

			return $pre;
		};
		add_filter( 'pre_render_block', $hook, PHP_INT_MIN, 2 );
		$this->filters[] = array( 'pre_render_block', $hook );

		return $seen;
	}

	/**
	 * Blanks the stored-row check of one menu, and counts how many were blanked. The page's own check and core's reads still run,
	 * so the page is still readable and only the menu's check fails.
	 *
	 * @param int $menu  Menu ID whose check is blanked.
	 * @param int $count Incremented for each blanked statement.
	 */
	private function blank_post_check_of( int $menu, int &$count ): void {
		$pattern = '/WHERE ID = ' . $menu . '$/';
		$hook    = static function ( $query ) use ( &$count, $pattern ): string {
			$text = trim( (string) $query );
			if ( str_contains( $text, self::POST_CHECK ) && 1 === preg_match( $pattern, $text ) ) {
				++$count;

				return '';
			}

			return (string) $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;
	}

	/**
	 * Control: a navigation block whose ref names a published menu still prints the menu's link.
	 */
	public function test_a_ref_to_a_published_menu_still_renders_its_link(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'STORED-ROW-REF-CONTROL-7731' );
		$page = $this->page( $this->ref_block( $menu ) . "\n\n" . $this->control_paragraph( 'CONTROL-REF-PUBLISHED' ) );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'STORED-ROW-REF-CONTROL-7731', $html );
		$this->assertStringContainsString( 'CONTROL-REF-PUBLISHED', $html );
	}

	/**
	 * A draft menu named by ref renders nothing: the status check refuses it, as it did before the stored-row check.
	 */
	public function test_a_ref_to_a_draft_menu_renders_nothing(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'STORED-ROW-DRAFT-7731', 'draft' );
		$page = $this->page( $this->ref_block( $menu ) . "\n\n" . $this->control_paragraph( 'CONTROL-REF-DRAFT' ) );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STORED-ROW-DRAFT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-REF-DRAFT', $html );
	}

	/**
	 * A draft menu whose cached object says publish renders nothing. The gate reads the cached object, which is the wrong one:
	 * the row says draft. The check against the stored row refuses the block.
	 */
	public function test_a_ref_to_a_draft_menu_whose_cached_object_says_publish_renders_nothing(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'STORED-ROW-POISONED-7731', 'draft' );
		$page = $this->page( $this->ref_block( $menu ) . "\n\n" . $this->control_paragraph( 'CONTROL-REF-POISONED' ) );
		$this->poison_cached_status( $menu, 'publish' );

		$seen = $this->record_menu_at_the_gate( $menu );
		$html = $this->html_of( $page );

		$this->assertGreaterThan( 0, $seen->hits, 'The navigation block must reach the gate.' );
		$this->assertSame( 'publish', $seen->status, 'At the gate, get_post() must still return the cached object that says publish.' );
		$this->assertSame( 'draft', $this->stored_status( $menu ), 'The stored row must still be a draft.' );
		$this->assertStringNotContainsString( 'STORED-ROW-POISONED-7731', $html );
		$this->assertStringContainsString( 'CONTROL-REF-POISONED', $html );
	}

	/**
	 * The cache key of a draft menu holds a published menu's object. get_post() returns that other post, so the object's ID is not
	 * the menu's. Neither menu renders: the draft is refused, and the other menu is not what the block names.
	 */
	public function test_a_draft_menu_whose_cache_key_holds_another_published_menu_renders_neither(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$published = $this->menu( 'STORED-ROW-OTHER-PUBLISHED-7731' );
		$draft     = $this->menu( 'STORED-ROW-KEY-DRAFT-7731', 'draft' );
		$control   = $this->page( $this->ref_block( $published ) . "\n\n" . $this->control_paragraph( 'CONTROL-KEY-OTHER' ) );
		$page      = $this->page( $this->ref_block( $draft ) . "\n\n" . $this->control_paragraph( 'CONTROL-KEY-DRAFT' ) );

		$this->assertStringContainsString( 'STORED-ROW-OTHER-PUBLISHED-7731', $this->html_of( $control ), 'Control: the published menu renders when it is named.' );

		wp_cache_set( $draft, clone get_post( $published ), 'posts' );
		$this->assertSame( $published, (int) get_post( $draft )->ID, 'At the gate, the cache key of the draft must hold the other menu.' );

		$seen = $this->record_menu_at_the_gate( $draft );
		$html = $this->html_of( $page );

		$this->assertGreaterThan( 0, $seen->hits, 'The navigation block must reach the gate.' );
		$this->assertSame( $published, $seen->id, 'At the gate, get_post() must return the other menu for the draft ID.' );
		$this->assertStringNotContainsString( 'STORED-ROW-OTHER-PUBLISHED-7731', $html );
		$this->assertStringNotContainsString( 'STORED-ROW-KEY-DRAFT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-KEY-DRAFT', $html );
	}

	/**
	 * A published menu whose stored-row check read is blanked renders nothing. Unblanked, the same menu renders, so the blanking is
	 * what refuses it. The blanked reads are counted.
	 */
	public function test_a_published_menu_whose_stored_row_read_is_blanked_renders_nothing(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'STORED-ROW-BLANKED-7731' );
		$page = $this->page( $this->ref_block( $menu ) . "\n\n" . $this->control_paragraph( 'CONTROL-REF-BLANKED' ) );

		$this->assertStringContainsString( 'STORED-ROW-BLANKED-7731', $this->html_of( $page ), 'Control: unblanked, the menu renders.' );

		$blanked = 0;
		$this->blank_post_check_of( $menu, $blanked );
		$html = $this->html_of( $page );

		$this->assertGreaterThan( 0, $blanked, 'The stored-row read of the menu must have been blanked.' );
		$this->assertStringNotContainsString( 'STORED-ROW-BLANKED-7731', $html );
		$this->assertStringContainsString( 'CONTROL-REF-BLANKED', $html );
	}

	/**
	 * The same cached-object case through the legacy navigationMenuId attribute: a draft menu whose cached object says publish
	 * renders nothing.
	 */
	public function test_a_navigation_menu_id_naming_a_draft_menu_whose_cached_object_says_publish_renders_nothing(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'STORED-ROW-LEGACY-POISONED-7731', 'draft' );
		$page = $this->page( $this->legacy_block( $menu ) . "\n\n" . $this->control_paragraph( 'CONTROL-LEGACY-POISONED' ) );
		$this->poison_cached_status( $menu, 'publish' );

		$seen = $this->record_menu_at_the_gate( $menu );
		$html = $this->html_of( $page );

		$this->assertGreaterThan( 0, $seen->hits, 'The navigation block must reach the gate.' );
		$this->assertSame( 'publish', $seen->status, 'At the gate, get_post() must still return the cached object that says publish.' );
		$this->assertStringNotContainsString( 'STORED-ROW-LEGACY-POISONED-7731', $html );
		$this->assertStringContainsString( 'CONTROL-LEGACY-POISONED', $html );
	}

	/**
	 * The same blanked-read case through the legacy navigationMenuId attribute: a published menu whose stored-row read is blanked
	 * renders nothing, and unblanked it renders.
	 */
	public function test_a_navigation_menu_id_naming_a_published_menu_whose_stored_row_read_is_blanked_renders_nothing(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'STORED-ROW-LEGACY-BLANKED-7731' );
		$page = $this->page( $this->legacy_block( $menu ) . "\n\n" . $this->control_paragraph( 'CONTROL-LEGACY-BLANKED' ) );

		$this->assertStringContainsString( 'STORED-ROW-LEGACY-BLANKED-7731', $this->html_of( $page ), 'Control: unblanked, the menu renders.' );

		$blanked = 0;
		$this->blank_post_check_of( $menu, $blanked );
		$html = $this->html_of( $page );

		$this->assertGreaterThan( 0, $blanked, 'The stored-row read of the menu must have been blanked.' );
		$this->assertStringNotContainsString( 'STORED-ROW-LEGACY-BLANKED-7731', $html );
		$this->assertStringContainsString( 'CONTROL-LEGACY-BLANKED', $html );
	}
}
