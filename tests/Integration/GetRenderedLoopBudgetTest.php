<?php
/**
 * The loop budget of one get-rendered render (GetRendered::MAX_LOOPS_PER_RENDER): at most ten loop blocks run in one render, and a
 * loop past the tenth renders as nothing. A loop nested in another loop is refused as before and does not use the budget.
 *
 * Each loop prints the one post title the fixture holds, so the number of times that title appears in the HTML is the number of loops
 * that rendered.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\GetRendered;

/**
 * The budget is a count per render. Each test renders through the real tool, as an agent that may read.
 */
final class GetRenderedLoopBudgetTest extends ReadToolTestCase {

	private const TOOL_NAME = 'steadhand-get-rendered';
	private const TITLE     = 'BUDGET-POST-7731';

	/**
	 * A query loop that prints the post title, with a marker paragraph after it so that a loop's place in the page can be seen.
	 *
	 * @param int $slot The marker's number.
	 */
	private function loop( int $slot ): string {
		return '<!-- wp:query {"query":{"perPage":1,"postType":"post","inherit":false}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- /wp:query -->'
			. "\n\n<!-- wp:paragraph --><p>SLOT-$slot</p><!-- /wp:paragraph -->\n\n";
	}

	/**
	 * A page holding the given content, rendered by the tool as the current agent. Returns the HTML.
	 *
	 * @param string $content Block markup.
	 */
	private function rendered( string $content ): string {
		$page = $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Loop budget page',
				'post_content' => $content,
			)
		);

		return $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];
	}

	/**
	 * Loops side by side, from one to $count, each followed by its marker.
	 *
	 * @param int $count How many loops.
	 */
	private function siblings( int $count ): string {
		$content = '';
		for ( $slot = 1; $slot <= $count; $slot++ ) {
			$content .= $this->loop( $slot );
		}

		return $content;
	}

	protected function setUp(): void {
		parent::setUp();

		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => self::TITLE ) );
	}

	/**
	 * Skips a test when the query blocks are not registered in this WordPress version.
	 *
	 * @param string $name Block name.
	 */
	private function require_block( string $name ): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			$this->markTestSkipped( "$name is not registered in this WordPress version." );
		}
	}

	/**
	 * Eleven sibling loops: the first ten render, and the eleventh renders as nothing while its marker still shows.
	 */
	public function test_eleven_sibling_loops_render_the_first_ten_and_the_eleventh_renders_nothing(): void {
		$html = $this->rendered( $this->siblings( 11 ) );

		$this->assertSame( GetRendered::MAX_LOOPS_PER_RENDER, substr_count( $html, self::TITLE ), 'Ten loops render their title; the eleventh does not.' );
		$this->assertStringContainsString( 'SLOT-11', $html, 'The eleventh loop\'s marker is outside the loop and still renders.' );
		$this->assertStringContainsString( 'SLOT-10', $html );
	}

	/**
	 * Ten sibling loops are within the budget, so every one renders.
	 */
	public function test_ten_sibling_loops_render_fully(): void {
		$html = $this->rendered( $this->siblings( GetRendered::MAX_LOOPS_PER_RENDER ) );

		$this->assertSame( GetRendered::MAX_LOOPS_PER_RENDER, substr_count( $html, self::TITLE ) );
	}

	/**
	 * A loop nested in a loop is refused before it is counted, so it does not use the budget. Here the outer loop is the first, a nested
	 * loop sits inside it, and nine siblings follow. The outer loop and the nine siblings are ten loops that render; the nested one
	 * renders nothing and does not take the tenth place. The ninth sibling still renders, so the budget was not spent on the nested loop.
	 */
	public function test_a_loop_nested_in_a_loop_does_not_use_the_budget(): void {
		$nested = $this->loop( 0 );
		$outer  = '<!-- wp:query {"query":{"perPage":1,"postType":"post","inherit":false}} --><!-- wp:post-template --><!-- wp:post-title /-->' . $nested . '<!-- /wp:post-template --><!-- /wp:query -->';

		$html = $this->rendered( $outer . "\n\n" . $this->siblings( 9 ) );

		$this->assertSame( 10, substr_count( $html, self::TITLE ), 'The outer loop and nine siblings render; the nested loop renders nothing.' );
		$this->assertStringContainsString( 'SLOT-9', $html, 'The ninth sibling is reached.' );
	}

	/**
	 * Two renders in one request each get a fresh budget: the counter belongs to one render, not to the process.
	 */
	public function test_two_renders_in_one_request_each_get_their_own_budget(): void {
		$first  = $this->rendered( $this->siblings( GetRendered::MAX_LOOPS_PER_RENDER ) );
		$second = $this->rendered( $this->siblings( GetRendered::MAX_LOOPS_PER_RENDER ) );

		$this->assertSame( GetRendered::MAX_LOOPS_PER_RENDER, substr_count( $first, self::TITLE ), 'The first render.' );
		$this->assertSame( GetRendered::MAX_LOOPS_PER_RENDER, substr_count( $second, self::TITLE ), 'The second render starts with a fresh budget.' );
	}
}
