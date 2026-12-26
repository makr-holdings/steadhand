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
		$this->blank_row_read_of( $menu, $blanked );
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
		$this->blank_row_read_of( $menu, $blanked );
		$html = $this->html_of( $page );

		$this->assertGreaterThan( 0, $blanked, 'The stored-row read of the menu must have been blanked.' );
		$this->assertStringNotContainsString( 'STORED-ROW-LEGACY-BLANKED-7731', $html );
		$this->assertStringContainsString( 'CONTROL-LEGACY-BLANKED', $html );
	}

	/**
	 * A published menu whose cached object has other post_content and post_title, with every other field unchanged, is left out.
	 * Core prints the menu from the cached object, so neither the cached text nor the stored text renders.
	 */
	public function test_a_published_menu_whose_cached_content_and_title_differ_from_its_row_renders_nothing(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'STORED-ROW-CONTENT-7731' );
		$page = $this->page( $this->ref_block( $menu ) . "\n\n" . $this->control_paragraph( 'CONTROL-REF-CONTENT' ) );

		$this->assertStringContainsString( 'STORED-ROW-CONTENT-7731', $this->html_of( $page ), 'Control: the stored menu renders.' );

		$this->poison_cached_fields(
			$menu,
			array(
				'post_title'   => 'CACHED-TITLE-7731',
				'post_content' => '<!-- wp:navigation-link {"label":"CACHED-CONTENT-7731","url":"https://example.org/menu"} /-->',
			)
		);
		$this->assertStringContainsString( 'CACHED-CONTENT-7731', (string) get_post( $menu )->post_content, 'The cached object must hold the other text.' );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'CACHED-CONTENT-7731', $html );
		$this->assertStringNotContainsString( 'CACHED-TITLE-7731', $html );
		$this->assertStringNotContainsString( 'STORED-ROW-CONTENT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-REF-CONTENT', $html );
	}

	/**
	 * A published menu whose row is changed in the table with no cache clean is left out. The cached object still holds the old
	 * text, which core would print if the check approved the row, so the old text must not render.
	 */
	public function test_a_published_menu_whose_row_changed_without_a_cache_clean_renders_no_cached_text(): void {
		global $wpdb;

		$this->require_navigation_block();
		$this->act_as_agent();
		$menu = $this->menu( 'STORED-ROW-STALE-OLD-7731' );
		$page = $this->page( $this->ref_block( $menu ) . "\n\n" . $this->control_paragraph( 'CONTROL-REF-STALE' ) );

		$this->assertStringContainsString( 'STORED-ROW-STALE-OLD-7731', $this->html_of( $page ), 'Control: the stored menu renders.' );
		$this->assertStringContainsString( 'STORED-ROW-STALE-OLD-7731', (string) get_post( $menu )->post_content, 'The object must be cached with the old text.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A test change to the stored row that leaves the object cache alone.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_content'      => '<!-- wp:navigation-link {"label":"STORED-ROW-STALE-NEW-7731","url":"https://example.org/menu"} /-->',
				'post_modified'     => '2030-01-01 00:00:00',
				'post_modified_gmt' => '2030-01-01 00:00:00',
			),
			array( 'ID' => $menu )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A test read of the stored row, which the cache must not answer.
		$row_content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM $wpdb->posts WHERE ID = %d", $menu ) );
		$this->assertStringContainsString( 'STORED-ROW-STALE-NEW-7731', $row_content, 'The stored row must hold the new text.' );
		$this->assertStringContainsString( 'STORED-ROW-STALE-OLD-7731', (string) get_post( $menu )->post_content, 'The cached object must still hold the old text.' );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STORED-ROW-STALE-OLD-7731', $html );
		$this->assertStringNotContainsString( 'STORED-ROW-STALE-NEW-7731', $html );
		$this->assertStringContainsString( 'CONTROL-REF-STALE', $html );
	}

	/**
	 * A draft menu whose stored read fails renders no other menu in its place. The draft's cache entry is cleared, and the
	 * query filter, when it sees the read of the draft's object, first reads another published menu's row, so that row is left as
	 * the previous query's result, and then blanks the read. get_post() would return the other menu for the draft's ID.
	 */
	public function test_a_draft_menu_whose_object_read_fails_renders_no_other_menu_in_its_place(): void {
		global $wpdb;

		$this->require_navigation_block();
		$this->act_as_agent();
		$other = $this->menu( 'STORED-ROW-FAILOVER-OTHER-7731' );
		$draft = $this->menu( 'STORED-ROW-FAILOVER-DRAFT-7731', 'draft' );
		$page  = $this->page( $this->ref_block( $draft ) . "\n\n" . $this->control_paragraph( 'CONTROL-REF-FAILOVER' ) );
		wp_cache_delete( $draft, 'posts' );

		$statement = "SELECT * FROM $wpdb->posts WHERE ID = $draft LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, matched on purpose.
		$fired     = 0;
		$inside    = false;
		$hook      = static function ( $query ) use ( &$fired, &$inside, $statement, $other, $wpdb ) {
			if ( ! $inside && str_contains( (string) $query, $statement ) ) {
				++$fired;
				$inside = true;
				// Seeds the previous query's result with another published menu's row, as a blanked statement would leave it.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's table name; a fixture read that leaves another menu's row as the last result.
				$wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d LIMIT 1", $other ) );
				$inside = false;

				return '';
			}

			return (string) $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;

		$html = $this->html_of( $page );

		$this->assertGreaterThan( 0, $fired, 'The read of the draft object must have been blanked.' );
		$this->assertStringNotContainsString( 'STORED-ROW-FAILOVER-OTHER-7731', $html );
		$this->assertStringNotContainsString( 'STORED-ROW-FAILOVER-DRAFT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-REF-FAILOVER', $html );
	}

	/**
	 * Both keys in one block, in both orders: a good published menu under one key and a draft whose cached object says publish
	 * under the other. The block is left out either way, so neither menu renders.
	 */
	public function test_a_block_with_a_good_menu_and_a_poisoned_draft_under_either_key_renders_neither(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$good  = $this->menu( 'STORED-ROW-PAIR-GOOD-7731' );
		$draft = $this->menu( 'STORED-ROW-PAIR-DRAFT-7731', 'draft' );
		$this->poison_cached_status( $draft, 'publish' );

		$control   = $this->page( '<!-- wp:navigation {"ref":' . $good . '} /-->' . "\n\n" . $this->control_paragraph( 'CONTROL-PAIR-GOOD' ) );
		$ref_good  = $this->page( '<!-- wp:navigation {"ref":' . $good . ',"navigationMenuId":' . $draft . '} /-->' . "\n\n" . $this->control_paragraph( 'CONTROL-PAIR-REF-GOOD' ) );
		$ref_draft = $this->page( '<!-- wp:navigation {"ref":' . $draft . ',"navigationMenuId":' . $good . '} /-->' . "\n\n" . $this->control_paragraph( 'CONTROL-PAIR-REF-DRAFT' ) );

		$this->assertStringContainsString( 'STORED-ROW-PAIR-GOOD-7731', $this->html_of( $control ), 'Control: the good menu renders alone.' );

		$html_ref_good  = $this->html_of( $ref_good );
		$html_ref_draft = $this->html_of( $ref_draft );

		$this->assertStringNotContainsString( 'STORED-ROW-PAIR-GOOD-7731', $html_ref_good );
		$this->assertStringNotContainsString( 'STORED-ROW-PAIR-DRAFT-7731', $html_ref_good );
		$this->assertStringContainsString( 'CONTROL-PAIR-REF-GOOD', $html_ref_good );
		$this->assertStringNotContainsString( 'STORED-ROW-PAIR-GOOD-7731', $html_ref_draft );
		$this->assertStringNotContainsString( 'STORED-ROW-PAIR-DRAFT-7731', $html_ref_draft );
		$this->assertStringContainsString( 'CONTROL-PAIR-REF-DRAFT', $html_ref_draft );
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
	 * A navigation link to a published page renders when its cached object says draft. The link's check reads the stored row (published),
	 * and core's own check reads the cached object, so the cache is made fresh first: both then read the published row, and the link shows.
	 * The control shows the page's own content.
	 */
	public function test_a_post_link_to_a_published_page_whose_cached_object_says_draft_is_shown(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$target = $this->page( 'TARGET-PAGE-BODY-7731' );
		$page   = $this->page( $this->post_link_block( $target, 'LINK-CACHE-PUBLISHED-7731' ) . "\n\n" . $this->control_paragraph( 'CONTROL-LINK-PUBLISHED' ) );
		$this->poison_cached_status( $target, 'draft' );
		$this->assertSame( 'publish', $this->stored_status( $target ), 'The stored row must be published.' );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'CONTROL-LINK-PUBLISHED', $html );
		$this->assertStringContainsString( 'LINK-CACHE-PUBLISHED-7731', $html, 'The link shows: the stored row and the object core reads agree.' );
	}

	/**
	 * A navigation link to a draft page renders nothing, even when its cached object says publish: the stored row is the draft.
	 */
	public function test_a_post_link_to_a_draft_page_whose_cached_object_says_publish_is_not_shown(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$target = $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_content' => 'TARGET-DRAFT-BODY-7731',
			)
		);
		$page   = $this->page( $this->post_link_block( $target, 'LINK-CACHE-DRAFT-7731' ) . "\n\n" . $this->control_paragraph( 'CONTROL-LINK-DRAFT' ) );
		$this->poison_cached_status( $target, 'publish' );
		$this->assertSame( 'draft', $this->stored_status( $target ), 'The stored row must be a draft.' );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'CONTROL-LINK-DRAFT', $html );
		$this->assertStringNotContainsString( 'LINK-CACHE-DRAFT-7731', $html, 'A draft is not linked.' );
	}

	/**
	 * While core's cache invalidation is suspended, a fresh read of a post is refused, so a navigation link to a published post is refused
	 * too: the check cannot make the cached post fresh. The control, with the suspension off, shows the link. The setting is restored.
	 */
	public function test_a_post_link_is_refused_while_cache_invalidation_is_suspended(): void {
		$this->require_navigation_block();
		$this->act_as_agent();
		$target = $this->admin_post(
			array(
				'post_status'  => 'publish',
				'post_content' => 'TARGET-SUSPENDED-BODY-7731',
			)
		);

		$page = $this->page( $this->post_link_block( $target, 'LINK-SUSPENDED-7731' ) . "\n\n" . $this->control_paragraph( 'CONTROL-LINK-SUSPENDED' ) );

		$control = $this->html_of( $page );
		$this->assertStringContainsString( 'LINK-SUSPENDED-7731', $control, 'Control: a published post is linked.' );

		wp_suspend_cache_invalidation( true );
		try {
			$html = $this->html_of( $page );
		} finally {
			wp_suspend_cache_invalidation( false );
		}

		$this->assertStringContainsString( 'CONTROL-LINK-SUSPENDED', $html, 'The page still renders while the invalidation is suspended.' );
		$this->assertStringNotContainsString( 'LINK-SUSPENDED-7731', $html, 'The link is refused while the cache cannot be made fresh.' );
	}

	/**
	 * A navigation block with one link to a post, by ID, as core stores it.
	 *
	 * @param int    $post  The linked post's ID.
	 * @param string $label The link's label.
	 */
	private function post_link_block( int $post, string $label ): string {
		return '<!-- wp:navigation --><!-- wp:navigation-link {"label":"' . $label . '","id":' . $post . ',"kind":"post-type","type":"page","url":"https://example.org/p"} /--><!-- /wp:navigation -->';
	}
}
