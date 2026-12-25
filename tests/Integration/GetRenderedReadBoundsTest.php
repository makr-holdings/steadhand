<?php
/**
 * Bounds on the reads a get-rendered call makes: a query loop's posts are primed in one batch (the_posts guard), and a synced
 * pattern is confirmed once per render, not once per child block (the per-render memo).
 *
 * Each bound is a count of statements, measured with $wpdb->num_queries or a query filter. The bounds have headroom over the
 * measured counts; the measured numbers are given where the tests are.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Covers the render's read counts for a cold query loop and for a synced pattern with many child blocks.
 */
final class GetRenderedReadBoundsTest extends ReadToolTestCase {

	private const TOOL_NAME = 'steadhand-get-rendered';
	private const POST_ROW  = 'steadhand:post_row';

	/**
	 * Largest number of statements a get-rendered call of a page with a 10-post query loop may make on a cold cache. Measured:
	 * 31 with the the_posts priming, 79 with the priming removed. The bound is between the two.
	 */
	private const LOOP_STATEMENT_BOUND = 45;

	/**
	 * Largest number of whole-row reads of one synced pattern in one render, however many child blocks it has. Measured: 1 with the
	 * per-render memo, 24 without it, for a pattern of 20 paragraphs.
	 */
	private const PATTERN_ROW_READ_BOUND = 2;

	/**
	 * The query filters this class adds, removed by tearDown().
	 *
	 * @var callable[]
	 */
	private array $query_filters = array();

	/**
	 * Removes the query filters this class added.
	 */
	protected function tearDown(): void {
		foreach ( $this->query_filters as $hook ) {
			remove_filter( 'query', $hook );
		}
		$this->query_filters = array();

		parent::tearDown();
	}

	/**
	 * A paragraph of block markup.
	 *
	 * @param string $text Text.
	 */
	private function paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * A query loop of ten posts, each shown with its title and content.
	 */
	private function query_loop_of_ten(): string {
		return '<!-- wp:query {"query":{"perPage":10,"postType":"post","inherit":false}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- wp:post-content /--><!-- /wp:post-template --><!-- /wp:query -->';
	}

	public function test_a_query_loop_of_ten_posts_on_a_cold_cache_stays_within_the_statement_bound(): void {
		global $wpdb;

		$this->act_as_agent();
		for ( $i = 1; $i <= 10; $i++ ) {
			$this->admin_post(
				array(
					'post_title'   => 'Bounds post ' . $i,
					'post_content' => $this->paragraph( 'Body ' . $i ),
				)
			);
		}
		$page = $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Bounds loop page',
				'post_content' => $this->query_loop_of_ten(),
			)
		);

		// A cold cache: nothing the render needs is cached, so every post, its meta and its terms must be loaded by the render.
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$html   = $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];
		$count  = $wpdb->num_queries - $before;

		$this->assertStringContainsString( 'Bounds post 10', $html, 'The fixture: the loop prints its posts.' );
		$this->assertLessThanOrEqual( self::LOOP_STATEMENT_BOUND, $count, "A ten-post loop on a cold cache made $count statements." );
	}

	public function test_a_post_that_a_site_filter_rewrote_in_the_query_is_not_written_to_the_object_cache(): void {
		$this->act_as_agent();
		$post = $this->admin_post(
			array(
				'post_title'   => 'Stored loop title',
				'post_content' => $this->paragraph( 'Stored loop body' ),
			)
		);
		$page = $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Rewritten loop page',
				'post_content' => $this->query_loop_of_ten(),
			)
		);

		$rewritten = 0;
		$rewrite   = static function ( mixed $posts ) use ( $post, &$rewritten ): mixed {
			foreach ( is_array( $posts ) ? $posts : array() as $item ) {
				if ( $item instanceof \WP_Post && (int) $item->ID === $post ) {
					$item->post_title = 'Rewritten by a site filter';
					++$rewritten;
				}
			}

			return $posts;
		};

		wp_cache_flush();
		add_filter( 'the_posts', $rewrite );
		try {
			$html = $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];
		} finally {
			remove_filter( 'the_posts', $rewrite );
		}

		$this->assertGreaterThan( 0, $rewritten, 'The fixture: the site filter really rewrote the queried post.' );
		$this->assertStringContainsString( 'Rewritten by a site filter', $html, 'The fixture: the render prints what the site filter returned.' );
		$this->assertSame( 'Stored loop title', get_post( $post )->post_title, 'The object cache holds the stored row, not the object the filter rewrote.' );
	}

	/**
	 * A synced pattern of twenty paragraphs, rendered through a core/block.
	 */
	private function pattern_of_twenty(): int {
		$content = '';
		for ( $i = 1; $i <= 20; $i++ ) {
			$content .= $this->paragraph( 'Pattern paragraph ' . $i );
		}

		return $this->admin_post(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Bounds pattern',
				'post_content' => $content,
			)
		);
	}

	public function test_a_synced_pattern_with_twenty_children_is_confirmed_once_per_render(): void {
		$this->act_as_agent();
		$pattern = $this->pattern_of_twenty();
		$page    = $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Bounds pattern page',
				'post_content' => '<!-- wp:block {"ref":' . $pattern . '} /-->',
			)
		);

		$reads = 0;
		$hook  = static function ( $query ) use ( &$reads, $pattern ): mixed {
			$text = (string) $query;
			if ( str_contains( $text, self::POST_ROW ) && 1 === preg_match( '/WHERE ID = ' . $pattern . '(?!\d)/', $text ) ) {
				++$reads;
			}

			return $query;
		};
		add_filter( 'query', $hook );
		$this->query_filters[] = $hook;

		$html = $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];

		$this->assertStringContainsString( 'Pattern paragraph 20', $html, 'The fixture: the pattern renders its last paragraph.' );
		$this->assertLessThanOrEqual( self::PATTERN_ROW_READ_BOUND, $reads, "The pattern's row was read $reads times in one render." );
	}

	public function test_a_pattern_set_to_draft_is_still_omitted_with_its_children_when_the_verdict_is_remembered(): void {
		global $wpdb;

		$this->act_as_agent();
		$pattern = $this->pattern_of_twenty();
		$page    = $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Bounds draft pattern page',
				'post_content' => '<!-- wp:block {"ref":' . $pattern . '} /-->',
			)
		);
		$this->assertStringContainsString( 'Pattern paragraph 1', $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'], 'The fixture: the published pattern renders.' );

		// Set to draft in its row only, so the stored row says draft and a cached object still says publish.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A change made behind the cache, on purpose.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $pattern ) );

		$html = $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];
		$this->assertStringNotContainsString( 'Pattern paragraph', $html, 'A pattern set to draft renders nothing, and none of its children.' );
	}
}
