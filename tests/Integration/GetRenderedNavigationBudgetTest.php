<?php
/**
 * The navigation budget of one get-rendered render (GetRendered::MAX_NAVIGATION_BLOCKS_PER_RENDER): at most ten core/navigation
 * blocks read their menus in one render, and a navigation block past the tenth renders as nothing without a menu read.
 *
 * Tests that count markers use one marker per block, so a marker that appears shows that its block rendered. Blocks that name
 * one menu share its marker, and the count tests compare ten blocks with eleven rather than count the markers. The
 * statement counts are of $wpdb->num_queries, measured after a warm-up render (the first render of a process runs one-time
 * lookups that a later render does not).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Covers the three block forms (a ref, no ref with the fallback menu, and inner blocks), nesting in a group, a synced pattern and a
 * block whose callback renders its children itself, loops, unreadable menus, and the per-render count.
 */
final class GetRenderedNavigationBudgetTest extends ReadToolTestCase {

	private const TOOL_NAME      = 'steadhand-get-rendered';
	private const TEST_CONTAINER = 'steadhand-test/nav-container';

	/**
	 * The budget the tests pin: ten navigation blocks per render. test_the_budget_is_ten() checks the constant against it.
	 */
	private const BUDGET = 10;

	/**
	 * Statement bounds for a whole call that renders ten navigation blocks. Measured on main: 49 with a ref, 89 with no ref (the
	 * fallback lookup), 17 with inner blocks. Every allowed call also makes two statements for the per-minute render limit
	 * (ReadLimit: the write and the read back), so each bound is main's count plus two. The navigation work is unchanged.
	 */
	private const TEN_REF_STATEMENTS   = 51;
	private const TEN_BARE_STATEMENTS  = 91;
	private const TEN_INNER_STATEMENTS = 19;

	/**
	 * Sets up the fixture user, and removes the test container after each test.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->require_navigation();
		$this->act_as_agent();
	}

	protected function tearDown(): void {
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( self::TEST_CONTAINER ) ) {
			unregister_block_type( self::TEST_CONTAINER );
		}

		parent::tearDown();
	}

	/**
	 * Skips the calling test when core/navigation is not registered in this WordPress version.
	 */
	private function require_navigation(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'core/navigation' ) ) {
			$this->markTestSkipped( 'core/navigation is not registered in this WordPress version.' );
		}
	}

	/**
	 * A published navigation menu whose one link prints the marker.
	 *
	 * @param string $marker Link label, which the menu prints.
	 * @param string $status Post status of the menu.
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
	 * A navigation block that names a menu by ref.
	 *
	 * @param int $menu Menu ID.
	 */
	private function ref_nav( int $menu ): string {
		return '<!-- wp:navigation {"ref":' . $menu . '} /-->' . "\n";
	}

	/**
	 * A navigation block that names no menu and has no inner blocks, so core renders the fallback menu.
	 */
	private function bare_nav(): string {
		return "<!-- wp:navigation /-->\n";
	}

	/**
	 * A navigation block with one inner link, which prints the marker.
	 *
	 * @param string $marker Link label.
	 */
	private function inner_nav( string $marker ): string {
		return '<!-- wp:navigation --><!-- wp:navigation-link {"label":"' . $marker . '","url":"https://example.org/inner"} /--><!-- /wp:navigation -->' . "\n";
	}

	/**
	 * A page with the given content, rendered by the tool as the current agent. Returns the HTML.
	 *
	 * @param string $content Block markup.
	 */
	private function rendered( string $content ): string {
		$page = $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Navigation budget page',
				'post_content' => $content,
			)
		);

		return $this->output( self::TOOL_NAME, array( 'id' => $page ) )['html'];
	}

	/**
	 * The statements one render of the given content makes, measured after a warm-up render of the same content.
	 *
	 * @param string $content Block markup.
	 */
	private function statements_of( string $content ): int {
		global $wpdb;

		$this->rendered( $content );

		$page = $this->admin_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Navigation budget measured page',
				'post_content' => $content,
			)
		);
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->output( self::TOOL_NAME, array( 'id' => $page ) );

		return $wpdb->num_queries - $before;
	}

	/**
	 * The same navigation block repeated $count times, built by $block( $i ).
	 *
	 * @param int      $count Number of blocks.
	 * @param callable $block Builds block $i, from its number.
	 */
	private function repeat( int $count, callable $block ): string {
		$content = '';
		for ( $i = 1; $i <= $count; $i++ ) {
			$content .= $block( $i );
		}

		return $content;
	}

	/**
	 * The public constant is the budget these tests pin.
	 */
	public function test_the_budget_is_ten(): void {
		$this->assertSame( self::BUDGET, \Steadhand\Abilities\GetRendered::MAX_NAVIGATION_BLOCKS_PER_RENDER );
	}

	/**
	 * Eleven navigation blocks with inner links: the first ten render their links and the eleventh renders nothing.
	 */
	public function test_eleven_inner_blocks_render_the_first_ten(): void {
		$html = $this->rendered( $this->repeat( 11, fn( int $i ): string => $this->inner_nav( sprintf( 'NAVMARK-%02d', $i ) ) ) );

		$this->assertStringContainsString( 'NAVMARK-10', $html, 'The tenth block is within the budget.' );
		$this->assertStringNotContainsString( 'NAVMARK-11', $html, 'The eleventh block is past the budget and renders as nothing.' );
	}

	/**
	 * Eleven navigation blocks with a ref: the menu prints its marker once per block, so ten copies appear.
	 */
	public function test_eleven_ref_blocks_render_ten_menus(): void {
		$menu = $this->menu( 'REFMENU-MARK' );

		$ten    = $this->rendered( $this->repeat( self::BUDGET, fn(): string => $this->ref_nav( $menu ) ) );
		$eleven = $this->rendered( $this->repeat( 11, fn(): string => $this->ref_nav( $menu ) ) );

		$this->assertGreaterThan( 0, substr_count( $ten, 'REFMENU-MARK' ), 'The fixture: the menu renders.' );
		$this->assertSame( substr_count( $ten, 'REFMENU-MARK' ), substr_count( $eleven, 'REFMENU-MARK' ), 'The eleventh block adds no menu.' );
	}

	/**
	 * Eleven navigation blocks with no ref: each renders the fallback menu, so the fallback's marker appears ten times.
	 */
	public function test_eleven_fallback_blocks_render_ten_menus(): void {
		$this->menu( 'BAREMENU-MARK' );

		$ten    = $this->rendered( $this->repeat( self::BUDGET, fn(): string => $this->bare_nav() ) );
		$eleven = $this->rendered( $this->repeat( 11, fn(): string => $this->bare_nav() ) );

		$this->assertGreaterThan( 0, substr_count( $ten, 'BAREMENU-MARK' ), 'The fixture: the fallback menu renders.' );
		$this->assertSame( substr_count( $ten, 'BAREMENU-MARK' ), substr_count( $eleven, 'BAREMENU-MARK' ), 'The eleventh block adds no fallback menu.' );
	}

	/**
	 * Past the budget, a navigation block costs no statement, in each form. Thirty blocks cost what ten cost: the twenty past the
	 * budget read nothing. A block with a menu that is a draft costs the same, because that block is also counted and refused.
	 */
	public function test_blocks_past_the_budget_cost_no_statement_for_each_form(): void {
		$menu  = $this->menu( 'COST-MENU-MARK' );
		$draft = $this->menu( 'COST-DRAFT-MARK', 'draft' );

		$forms = array(
			'ref'   => fn(): string => $this->ref_nav( $menu ),
			'bare'  => fn(): string => $this->bare_nav(),
			'inner' => fn( int $i ): string => $this->inner_nav( 'COST-' . $i ),
			'draft' => fn(): string => $this->ref_nav( $draft ),
		);

		foreach ( $forms as $form => $block ) {
			$ten    = $this->statements_of( $this->repeat( self::BUDGET, $block ) );
			$thirty = $this->statements_of( $this->repeat( 30, $block ) );

			$this->assertSame( $ten, $thirty, "The $form form: the twenty blocks past the budget must cost no statement." );
		}
	}

	/**
	 * Ten navigation blocks with a ref cost no more statements than they did on main (49), and so do the other two forms (89 and 17).
	 */
	public function test_ten_navigation_blocks_keep_their_statement_bounds(): void {
		$menu = $this->menu( 'TEN-MENU-MARK' );

		$ref   = $this->statements_of( $this->repeat( 10, fn(): string => $this->ref_nav( $menu ) ) );
		$bare  = $this->statements_of( $this->repeat( 10, fn(): string => $this->bare_nav() ) );
		$inner = $this->statements_of( $this->repeat( 10, fn( int $i ): string => $this->inner_nav( 'TEN-' . $i ) ) );

		$this->assertLessThanOrEqual( self::TEN_REF_STATEMENTS, $ref, 'Ten ref blocks.' );
		$this->assertLessThanOrEqual( self::TEN_BARE_STATEMENTS, $bare, 'Ten fallback blocks.' );
		$this->assertLessThanOrEqual( self::TEN_INNER_STATEMENTS, $inner, 'Ten inner-block navigations.' );
	}

	/**
	 * A navigation block that points at a draft menu is refused, and it still counts. So eleven of them use the budget, and nothing
	 * past the tenth reads the menu.
	 */
	public function test_an_unreadable_menu_counts_against_the_budget(): void {
		$draft = $this->menu( 'UNREADABLE-MARK', 'draft' );
		$good  = $this->menu( 'AFTER-MARK' );

		$html = $this->rendered( $this->repeat( 10, fn(): string => $this->ref_nav( $draft ) ) . $this->ref_nav( $good ) );

		$this->assertStringNotContainsString( 'UNREADABLE-MARK', $html, 'A draft menu is never printed.' );
		$this->assertStringNotContainsString( 'AFTER-MARK', $html, 'The eleventh navigation block is past the budget, even though its menu is published.' );
	}

	/**
	 * Navigation blocks inside a group share the one budget with the blocks outside it: six at the top level and six in a group
	 * make twelve, so the last two in the group render nothing.
	 */
	public function test_navigation_blocks_in_a_group_share_the_budget(): void {
		$content = $this->repeat( 6, fn( int $i ): string => $this->inner_nav( sprintf( 'TOP-%02d', $i ) ) )
			. '<!-- wp:group -->' . "\n" . $this->repeat( 6, fn( int $i ): string => $this->inner_nav( sprintf( 'GRP-%02d', $i ) ) ) . '<!-- /wp:group -->';

		$html = $this->rendered( $content );

		$this->assertStringContainsString( 'TOP-06', $html );
		$this->assertStringContainsString( 'GRP-04', $html, 'The fourth block in the group is the tenth overall.' );
		$this->assertStringNotContainsString( 'GRP-05', $html, 'The fifth block in the group is the eleventh overall.' );
		$this->assertStringNotContainsString( 'GRP-06', $html );
	}

	/**
	 * Navigation blocks inside a synced pattern share the budget: a pattern of twelve navigation blocks renders ten.
	 */
	public function test_navigation_blocks_in_a_synced_pattern_share_the_budget(): void {
		$pattern = $this->admin_post(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Navigation pattern',
				'post_content' => $this->repeat( 12, fn( int $i ): string => $this->inner_nav( sprintf( 'PAT-%02d', $i ) ) ),
			)
		);

		$html = $this->rendered( '<!-- wp:block {"ref":' . $pattern . '} /-->' );

		$this->assertStringContainsString( 'PAT-10', $html );
		$this->assertStringNotContainsString( 'PAT-11', $html, 'The eleventh navigation block of the pattern is past the budget.' );
	}

	/**
	 * A navigation block inside a query loop renders nothing (as before), and it does not use the budget: ten navigation blocks after
	 * the loop all still render.
	 */
	public function test_a_navigation_block_inside_a_loop_renders_nothing_and_uses_no_budget(): void {
		$this->admin_post( array( 'post_title' => 'Loop post for navigation' ) );
		$loop = '<!-- wp:query {"query":{"perPage":2,"postType":"post","inherit":false}} --><!-- wp:post-template -->'
			. $this->inner_nav( 'LOOPNAV-MARK' )
			. '<!-- /wp:post-template --><!-- /wp:query -->' . "\n";

		$html = $this->rendered( $loop . $this->repeat( self::BUDGET, fn( int $i ): string => $this->inner_nav( sprintf( 'AFTER-%02d', $i ) ) ) );

		$this->assertStringNotContainsString( 'LOOPNAV-MARK', $html, 'A navigation block in a loop renders nothing.' );
		$this->assertStringContainsString( 'AFTER-10', $html, 'Blocks inside a loop do not use the budget.' );
	}

	/**
	 * A block whose callback renders its children itself, with WP_Block::render() and no pre_render_block call. The wrapper counts
	 * those, so twelve navigation blocks inside it render ten.
	 */
	public function test_navigation_blocks_a_callback_renders_directly_share_the_budget(): void {
		register_block_type(
			self::TEST_CONTAINER,
			array(
				'api_version'       => 3,
				'skip_inner_blocks' => true,
				'render_callback'   => static function ( array $attributes, string $content, \WP_Block $block ): string {
					$html = '';
					foreach ( $block->inner_blocks as $inner ) {
						$html .= $inner->render();
					}

					return $html;
				},
			)
		);

		$html = $this->rendered(
			'<!-- wp:' . self::TEST_CONTAINER . ' -->' . "\n"
			. $this->repeat( 12, fn( int $i ): string => $this->inner_nav( sprintf( 'DIRECT-%02d', $i ) ) )
			. '<!-- /wp:' . self::TEST_CONTAINER . ' -->'
		);

		$this->assertStringContainsString( 'DIRECT-10', $html, 'The container renders its children itself.' );
		$this->assertStringNotContainsString( 'DIRECT-11', $html, 'A navigation block the container renders directly is counted too.' );
	}

	/**
	 * The count belongs to one render: a second render in the same request gets its own ten.
	 */
	public function test_two_renders_in_one_request_each_get_their_own_budget(): void {
		$menu   = $this->menu( 'TWICE-MENU-MARK' );
		$block  = fn(): string => $this->ref_nav( $menu );
		$ten    = substr_count( $this->rendered( $this->repeat( self::BUDGET, $block ) ), 'TWICE-MENU-MARK' );
		$first  = substr_count( $this->rendered( $this->repeat( 11, $block ) ), 'TWICE-MENU-MARK' );
		$second = substr_count( $this->rendered( $this->repeat( 11, $block ) ), 'TWICE-MENU-MARK' );

		$this->assertGreaterThan( 0, $ten, 'The fixture: the menu renders.' );
		$this->assertSame( $ten, $first, 'The first render of eleven gets the ten-block budget.' );
		$this->assertSame( $ten, $second, 'The second render starts with a fresh budget.' );
	}
}
