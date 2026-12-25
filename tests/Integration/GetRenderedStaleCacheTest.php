<?php
/**
 * The steadhand/get-rendered check that a render does not print a post, page, synced pattern or template part that was set to
 * draft behind the caches (GetRendered::uncached_query(), the split_the_query guard, and synced_pattern_is_readable()).
 *
 * Each stale test warms the caches the way a normal request would: one tool render, the same blocks rendered outside the tool
 * (so WordPress's query cache and object cache hold the published posts), and get_post() on each item. It then changes the row
 * with $wpdb->update() and no cache clean. Before the second render it checks that the cache still holds the published object
 * and that the stored row says otherwise, so a pass cannot come from an empty cache. Every post the test needs is created before
 * the row changes, because an insert drops the query cache.
 *
 * Each negative test renders a control in the same page, so an empty output cannot pass.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Covers the query loop, latest posts, page list, synced pattern and template part blocks, with rows changed behind the cache.
 */
final class GetRenderedStaleCacheTest extends ReadToolTestCase {

	private const TOOL_NAME      = 'steadhand-get-rendered';
	private const POST_ROW       = 'steadhand:post_row';
	private const TEMPLATE_PART  = 'steadhand-stale-template-part';
	private const STORED_COLUMNS = array( 'post_status', 'post_title' );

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
	 * A published page whose content is the given block markup. A page, not a post, so the query loops below (which read
	 * posts) never list the page that holds them.
	 *
	 * @param string $content Post content.
	 */
	private function page( string $content ): int {
		return $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Stale cache page',
				'post_content' => $content,
			)
		);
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
	 * A paragraph, printed when the page renders.
	 *
	 * @param string $text Paragraph text.
	 */
	private function paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * A published post whose title and content carry the given markers.
	 *
	 * @param string $title Post title.
	 * @param string $body  Marker printed by the post's content.
	 */
	private function post( string $title, string $body ): int {
		return $this->admin_post(
			array(
				'post_title'   => $title,
				'post_content' => $this->paragraph( $body ),
			)
		);
	}

	/**
	 * A query loop over three posts, showing each one's title and content.
	 */
	private function query_loop(): string {
		return '<!-- wp:query {"query":{"perPage":3,"postType":"post","inherit":false}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- wp:post-content /--><!-- /wp:post-template --><!-- /wp:query -->';
	}

	/**
	 * The latest posts block, three posts.
	 */
	private function latest_posts(): string {
		return '<!-- wp:latest-posts {"postsToShow":3} /-->';
	}

	/**
	 * The page list block.
	 */
	private function page_list(): string {
		return '<!-- wp:page-list /-->';
	}

	/**
	 * A synced pattern (a wp_block) with one paragraph.
	 *
	 * @param string $text   Marker printed by the pattern.
	 * @param string $status Post status of the pattern.
	 */
	private function pattern( string $text, string $status = 'publish' ): int {
		return $this->admin_post(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Stale pattern',
				'post_content' => $this->paragraph( $text ),
				'post_status'  => $status,
			)
		);
	}

	/**
	 * A block that renders the synced pattern named by ref.
	 *
	 * @param int $pattern Pattern ID.
	 */
	private function synced( int $pattern ): string {
		return '<!-- wp:block {"ref":' . $pattern . '} /-->';
	}

	/**
	 * Skips the calling test when this WordPress has no template parts or no theme taxonomy to file one under.
	 */
	private function require_template_parts(): void {
		if ( ! post_type_exists( 'wp_template_part' ) || ! taxonomy_exists( 'wp_theme' ) ) {
			$this->markTestSkipped( 'Template parts or the wp_theme taxonomy are not registered in this WordPress version.' );
		}
	}

	/**
	 * A template part in the active theme, with the given content and status.
	 *
	 * @param string $content Template part content.
	 * @param string $status  Post status.
	 */
	private function template_part( string $content, string $status = 'publish' ): int {
		$id = $this->admin_post(
			array(
				'post_type'    => 'wp_template_part',
				'post_name'    => self::TEMPLATE_PART,
				'post_title'   => self::TEMPLATE_PART,
				'post_content' => $content,
				'post_status'  => $status,
			)
		);
		wp_set_object_terms( $id, get_stylesheet(), 'wp_theme' );

		return $id;
	}

	/**
	 * A block that renders the template part.
	 */
	private function template_part_block(): string {
		return '<!-- wp:template-part {"slug":"' . self::TEMPLATE_PART . '"} /-->';
	}

	/**
	 * A column of a post as its stored row says, read straight from the table, not through the object cache.
	 *
	 * @param int    $id     Post ID.
	 * @param string $column One of STORED_COLUMNS.
	 */
	private function stored_column( int $id, string $column ): string {
		global $wpdb;

		if ( ! in_array( $column, self::STORED_COLUMNS, true ) ) {
			$this->fail( 'Only the columns in STORED_COLUMNS may be read here.' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A test read of the stored row, which the cache must not answer. The column name is one of a fixed list.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT $column FROM $wpdb->posts WHERE ID = %d", $id ) );
	}

	/**
	 * Renders the blocks the way WordPress does outside Steadhand's render: no guards, so the queries use the query cache
	 * and the posts go into the object cache. Pages are asked for a hundred at most, the count the render's guard uses, so
	 * the query is the one the render makes.
	 *
	 * @param string $content Block markup.
	 */
	private function plain_render( string $content ): void {
		$limit = static fn( array $args ): array => array_merge( $args, array( 'posts_per_page' => 100 ) );
		add_filter( 'get_pages_query_args', $limit, PHP_INT_MAX, 1 );

		try {
			do_blocks( $content );
		} finally {
			remove_filter( 'get_pages_query_args', $limit, PHP_INT_MAX );
			wp_reset_postdata();
		}
	}

	/**
	 * Warms the caches for a page: the tool's render, the blocks rendered outside the tool, and get_post() on each item.
	 *
	 * @param int    $page    Page ID.
	 * @param string $content The page's block markup.
	 * @param int    ...$ids  Items whose objects must be cached.
	 */
	private function warm( int $page, string $content, int ...$ids ): void {
		$this->html_of( $page );
		$this->plain_render( $content );

		foreach ( $ids as $id ) {
			get_post( $id );
		}
	}

	/**
	 * Sets a published post to draft in its row only. The cached object keeps saying publish, and the test checks both before
	 * the second render.
	 *
	 * @param int $id Post ID.
	 */
	private function draft_behind_the_cache( int $id ): void {
		global $wpdb;

		$this->assertSame( 'publish', get_post( $id )->post_status, 'The cache must hold the published object before the row changes.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $id ) );

		$this->assertSame( 'publish', get_post( $id )->post_status, 'The cached object must still say publish after the row changes.' );
		$this->assertSame( 'draft', $this->stored_column( $id, 'post_status' ), 'The stored row must say draft.' );
	}

	/**
	 * Changes the title of a published post in its row only. The cached object keeps the old title.
	 *
	 * @param int    $id    Post ID.
	 * @param string $title New title, as the row will hold it.
	 */
	private function retitle_behind_the_cache( int $id, string $title ): void {
		global $wpdb;

		$old = get_post( $id )->post_title;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
		$wpdb->update( $wpdb->posts, array( 'post_title' => $title ), array( 'ID' => $id ) );

		$this->assertSame( $old, get_post( $id )->post_title, 'The cached object must still hold the old title after the row changes.' );
		$this->assertSame( $title, $this->stored_column( $id, 'post_title' ), 'The stored row must hold the new title.' );
	}

	/**
	 * Blanks the whole-row read of one post (steadhand:post_row), and counts how many were blanked. The page's own reads and
	 * core's reads still run, so only the post's row read fails.
	 *
	 * @param int $id    Post ID whose row read is blanked.
	 * @param int $count Incremented for each blanked statement.
	 */
	private function blank_row_read_of( int $id, int &$count ): void {
		$pattern = '/WHERE ID = ' . $id . '$/';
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

	// Query loop.

	/**
	 * Control: a query loop shows a published post's title and content.
	 */
	public function test_a_query_loop_renders_a_published_post_control(): void {
		$this->act_as_agent();
		$this->post( 'STALE-LOOP-TITLE-CONTROL', 'STALE-LOOP-BODY-CONTROL' );
		$page = $this->page( $this->query_loop() . "\n\n" . $this->paragraph( 'CONTROL-LOOP-PUBLISHED' ) );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'STALE-LOOP-TITLE-CONTROL', $html );
		$this->assertStringContainsString( 'STALE-LOOP-BODY-CONTROL', $html );
		$this->assertStringContainsString( 'CONTROL-LOOP-PUBLISHED', $html );
	}

	/**
	 * A post set to draft behind the cache is not shown by a query loop, title or content.
	 */
	public function test_a_query_loop_does_not_print_a_post_set_to_draft_behind_the_cache(): void {
		$this->act_as_agent();
		$post    = $this->post( 'STALE-LOOP-TITLE-DRAFT', 'STALE-LOOP-BODY-DRAFT' );
		$content = $this->query_loop() . "\n\n" . $this->paragraph( 'CONTROL-LOOP-DRAFT' );
		$page    = $this->page( $content );

		$this->warm( $page, $content, $post );
		$this->draft_behind_the_cache( $post );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STALE-LOOP-TITLE-DRAFT', $html );
		$this->assertStringNotContainsString( 'STALE-LOOP-BODY-DRAFT', $html );
		$this->assertStringContainsString( 'CONTROL-LOOP-DRAFT', $html );
	}

	/**
	 * A post whose title changed in the row, and still says publish, is shown with the row's title. This is the case that
	 * needs split_the_query to be off: the post objects of a split query come from the object cache.
	 */
	public function test_a_query_loop_prints_the_title_the_row_has_when_it_changed_behind_the_cache(): void {
		$this->act_as_agent();
		$post    = $this->post( 'STALE-LOOP-OLD-TITLE', 'STALE-LOOP-BODY-RETITLED' );
		$content = $this->query_loop() . "\n\n" . $this->paragraph( 'CONTROL-LOOP-RETITLED' );
		$page    = $this->page( $content );

		$this->warm( $page, $content, $post );
		$this->retitle_behind_the_cache( $post, 'STALE-LOOP-NEW-TITLE' );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'STALE-LOOP-NEW-TITLE', $html );
		$this->assertStringNotContainsString( 'STALE-LOOP-OLD-TITLE', $html );
		$this->assertStringContainsString( 'STALE-LOOP-BODY-RETITLED', $html, 'The post is still published, so it is still in the loop.' );
		$this->assertStringContainsString( 'CONTROL-LOOP-RETITLED', $html );
	}

	// Latest posts.

	/**
	 * Control: the latest posts block prints a published post's title.
	 */
	public function test_latest_posts_renders_a_published_post_control(): void {
		$this->act_as_agent();
		$this->post( 'STALE-LATEST-TITLE-CONTROL', 'STALE-LATEST-BODY-CONTROL' );
		$page = $this->page( $this->latest_posts() . "\n\n" . $this->paragraph( 'CONTROL-LATEST-PUBLISHED' ) );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'STALE-LATEST-TITLE-CONTROL', $html );
		$this->assertStringContainsString( 'CONTROL-LATEST-PUBLISHED', $html );
	}

	/**
	 * A post set to draft behind the cache is not shown by the latest posts block.
	 */
	public function test_latest_posts_does_not_print_a_post_set_to_draft_behind_the_cache(): void {
		$this->act_as_agent();
		$post    = $this->post( 'STALE-LATEST-TITLE-DRAFT', 'STALE-LATEST-BODY-DRAFT' );
		$content = $this->latest_posts() . "\n\n" . $this->paragraph( 'CONTROL-LATEST-DRAFT' );
		$page    = $this->page( $content );

		$this->warm( $page, $content, $post );
		$this->draft_behind_the_cache( $post );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STALE-LATEST-TITLE-DRAFT', $html );
		$this->assertStringContainsString( 'CONTROL-LATEST-DRAFT', $html );
	}

	// Page list.

	/**
	 * Control: the page list prints a published page's title.
	 */
	public function test_page_list_renders_a_published_page_control(): void {
		$this->act_as_agent();
		$this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'STALE-PAGE-LIST-TITLE-CONTROL',
			)
		);
		$page = $this->page( $this->page_list() . "\n\n" . $this->paragraph( 'CONTROL-PAGELIST-PUBLISHED' ) );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'STALE-PAGE-LIST-TITLE-CONTROL', $html );
		$this->assertStringContainsString( 'CONTROL-PAGELIST-PUBLISHED', $html );
	}

	/**
	 * A page set to draft behind the cache is not listed by the page list.
	 */
	public function test_page_list_does_not_print_a_page_set_to_draft_behind_the_cache(): void {
		$this->act_as_agent();
		$page_draft = $this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'STALE-PAGE-LIST-TITLE-DRAFT',
			)
		);

		$content = $this->page_list() . "\n\n" . $this->paragraph( 'CONTROL-PAGELIST-DRAFT' );
		$page    = $this->page( $content );

		$this->warm( $page, $content, $page_draft );
		$this->draft_behind_the_cache( $page_draft );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STALE-PAGE-LIST-TITLE-DRAFT', $html );
		$this->assertStringContainsString( 'CONTROL-PAGELIST-DRAFT', $html );
	}

	// Synced pattern.

	/**
	 * Control: a synced pattern that names a published wp_block by integer ref renders its marker.
	 */
	public function test_a_synced_pattern_renders_a_published_pattern_control(): void {
		$this->act_as_agent();
		$pattern = $this->pattern( 'STALE-PATTERN-PUBLISHED' );
		$page    = $this->page( $this->synced( $pattern ) . "\n\n" . $this->paragraph( 'CONTROL-PATTERN-PUBLISHED' ) );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'STALE-PATTERN-PUBLISHED', $html );
		$this->assertStringContainsString( 'CONTROL-PATTERN-PUBLISHED', $html );
	}

	/**
	 * A pattern set to draft behind the cache is not rendered. The cached object says publish, and core's own check would
	 * print it.
	 */
	public function test_a_synced_pattern_set_to_draft_behind_the_cache_renders_nothing(): void {
		$this->act_as_agent();
		$pattern = $this->pattern( 'STALE-PATTERN-DRAFT' );
		$content = $this->synced( $pattern ) . "\n\n" . $this->paragraph( 'CONTROL-PATTERN-DRAFT' );
		$page    = $this->page( $content );

		$this->warm( $page, $content, $pattern );
		$this->draft_behind_the_cache( $pattern );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STALE-PATTERN-DRAFT', $html );
		$this->assertStringContainsString( 'CONTROL-PATTERN-DRAFT', $html );
	}

	/**
	 * A pattern whose cached object holds other content renders neither the cached text nor the stored text.
	 */
	public function test_a_synced_pattern_whose_cached_content_differs_from_its_row_renders_nothing(): void {
		$this->act_as_agent();
		$pattern = $this->pattern( 'STALE-PATTERN-STORED' );
		$content = $this->synced( $pattern ) . "\n\n" . $this->paragraph( 'CONTROL-PATTERN-CACHED' );
		$page    = $this->page( $content );

		$this->warm( $page, $content, $pattern );

		$copy               = clone get_post( $pattern );
		$copy->post_content = $this->paragraph( 'STALE-PATTERN-OTHER' );
		wp_cache_set( $pattern, $copy, 'posts' );
		$this->assertStringContainsString( 'STALE-PATTERN-OTHER', get_post( $pattern )->post_content, 'The cached object must hold the other content.' );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STALE-PATTERN-OTHER', $html );
		$this->assertStringNotContainsString( 'STALE-PATTERN-STORED', $html );
		$this->assertStringContainsString( 'CONTROL-PATTERN-CACHED', $html );
	}

	/**
	 * A ref that is a string, not a JSON integer, renders nothing, even for a published pattern. Core would read the string.
	 */
	public function test_a_synced_pattern_with_a_string_ref_renders_nothing(): void {
		$this->act_as_agent();
		$pattern = $this->pattern( 'STALE-PATTERN-STRING-REF' );
		$page    = $this->page( '<!-- wp:block {"ref":"' . $pattern . '"} /-->' . "\n\n" . $this->paragraph( 'CONTROL-PATTERN-STRING' ) );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STALE-PATTERN-STRING-REF', $html );
		$this->assertStringContainsString( 'CONTROL-PATTERN-STRING', $html );
	}

	/**
	 * A pattern whose confirmation read fails renders nothing. The read is blanked for that one ID, so the cached object is
	 * the only source, and it would render without the check.
	 */
	public function test_a_synced_pattern_whose_row_cannot_be_read_renders_nothing(): void {
		$this->act_as_agent();
		$pattern = $this->pattern( 'STALE-PATTERN-UNREADABLE' );
		$content = $this->synced( $pattern ) . "\n\n" . $this->paragraph( 'CONTROL-PATTERN-UNREADABLE' );
		$page    = $this->page( $content );

		$this->warm( $page, $content, $pattern );

		$blanked = 0;
		$this->blank_row_read_of( $pattern, $blanked );

		$html = $this->html_of( $page );

		$this->assertGreaterThan( 0, $blanked, 'The confirmation read of the pattern must have been blanked.' );
		$this->assertStringNotContainsString( 'STALE-PATTERN-UNREADABLE', $html );
		$this->assertStringContainsString( 'CONTROL-PATTERN-UNREADABLE', $html );
	}

	// Template part.

	/**
	 * Control: a published template part in the active theme renders its marker.
	 */
	public function test_a_template_part_renders_a_published_part_control(): void {
		$this->require_template_parts();
		$this->act_as_agent();
		$this->template_part( $this->paragraph( 'STALE-PART-PUBLISHED' ) );
		$page = $this->page( $this->template_part_block() . "\n\n" . $this->paragraph( 'CONTROL-PART-PUBLISHED' ) );

		$html = $this->html_of( $page );

		$this->assertStringContainsString( 'STALE-PART-PUBLISHED', $html );
		$this->assertStringContainsString( 'CONTROL-PART-PUBLISHED', $html );
	}

	/**
	 * A template part set to draft behind the cache is not rendered by the template part block.
	 */
	public function test_a_template_part_set_to_draft_behind_the_cache_renders_nothing(): void {
		$this->require_template_parts();
		$this->act_as_agent();
		$part    = $this->template_part( $this->paragraph( 'STALE-PART-DRAFT' ) );
		$content = $this->template_part_block() . "\n\n" . $this->paragraph( 'CONTROL-PART-DRAFT' );
		$page    = $this->page( $content );

		$this->warm( $page, $content, $part );
		$this->draft_behind_the_cache( $part );

		$html = $this->html_of( $page );

		$this->assertStringNotContainsString( 'STALE-PART-DRAFT', $html );
		$this->assertStringContainsString( 'CONTROL-PART-DRAFT', $html );
	}

	// Healthy site.

	/**
	 * Regression control: a page with a query loop, latest posts and a page list, and nothing changed behind the cache, still
	 * renders all three in full.
	 */
	public function test_a_healthy_page_renders_the_query_loop_latest_posts_and_page_list(): void {
		$this->act_as_agent();
		$this->post( 'HEALTHY-POST-ONE', 'HEALTHY-BODY-ONE' );
		$this->post( 'HEALTHY-POST-TWO', 'HEALTHY-BODY-TWO' );
		$this->post( 'HEALTHY-POST-THREE', 'HEALTHY-BODY-THREE' );
		$this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'HEALTHY-PAGE-LIST',
			)
		);
		$page = $this->page( $this->query_loop() . "\n\n" . $this->latest_posts() . "\n\n" . $this->page_list() . "\n\n" . $this->paragraph( 'CONTROL-HEALTHY' ) );

		$html = $this->html_of( $page );

		foreach ( array( 'HEALTHY-POST-ONE', 'HEALTHY-POST-TWO', 'HEALTHY-POST-THREE', 'HEALTHY-BODY-ONE', 'HEALTHY-BODY-TWO', 'HEALTHY-BODY-THREE', 'HEALTHY-PAGE-LIST', 'CONTROL-HEALTHY' ) as $marker ) {
			$this->assertStringContainsString( $marker, $html, "The healthy page must render $marker." );
		}
	}
}
