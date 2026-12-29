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
	 * Registers the test container: a block whose callback renders its children itself, with WP_Block::render() and no
	 * pre_render_block call.
	 */
	private function register_direct_container(): void {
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
	}

	/**
	 * Navigation blocks that a callback renders directly and that are past the budget cost no statement: their menus are not read.
	 */
	public function test_navigation_blocks_a_callback_renders_directly_past_the_budget_cost_no_statement(): void {
		$this->register_direct_container();
		$menu = $this->menu( 'DIRECT-COST-MARK' );

		$eleven  = $this->statements_of( '<!-- wp:' . self::TEST_CONTAINER . ' -->' . $this->repeat( 11, fn(): string => $this->ref_nav( $menu ) ) . '<!-- /wp:' . self::TEST_CONTAINER . ' -->' );
		$hundred = $this->statements_of( '<!-- wp:' . self::TEST_CONTAINER . ' -->' . $this->repeat( 300, fn(): string => $this->ref_nav( $menu ) ) . '<!-- /wp:' . self::TEST_CONTAINER . ' -->' );

		$this->assertSame( $eleven, $hundred, 'Three hundred directly rendered navigation blocks cost what eleven cost.' );
	}

	/**
	 * A block whose callback renders its children itself, with WP_Block::render() and no pre_render_block call. The wrapper counts
	 * those, so twelve navigation blocks inside it render ten.
	 */
	public function test_navigation_blocks_a_callback_renders_directly_share_the_budget(): void {
		$this->register_direct_container();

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

	/**
	 * A nest of $depth navigation blocks, each naming the same published menu by ref and each inside the one before it. The
	 * outermost block prints the menu's link; the inner blocks are its children, which core walks before it decides.
	 *
	 * @param int $menu  Menu ID.
	 * @param int $depth Number of nested navigation blocks.
	 */
	private function nested_ref_nav( int $menu, int $depth ): string {
		return str_repeat( '<!-- wp:navigation {"ref":' . $menu . '} -->', $depth ) . str_repeat( '<!-- /wp:navigation -->', $depth );
	}

	/**
	 * A navigation block that names a menu by ref and has $count links inside it, which core walks as its children.
	 *
	 * @param int $menu  Menu ID.
	 * @param int $count Number of links.
	 */
	private function ref_nav_with_children( int $menu, int $count ): string {
		return '<!-- wp:navigation {"ref":' . $menu . '} -->' . str_repeat( '<!-- wp:navigation-link {"label":"CHILD","url":"https://example.org/child"} /-->', $count ) . '<!-- /wp:navigation -->';
	}

	/**
	 * Past the budget a nest costs the same at every depth: the blocks past the tenth render as nothing before their menus are
	 * read, so a nest of 300 costs what a nest of 11 costs.
	 */
	public function test_a_nest_costs_the_same_past_the_budget(): void {
		$menu = $this->menu( 'NEST-MARK' );

		$at_11  = $this->statements_of( $this->nested_ref_nav( $menu, 11 ) );
		$at_20  = $this->statements_of( $this->nested_ref_nav( $menu, 20 ) );
		$at_300 = $this->statements_of( $this->nested_ref_nav( $menu, 300 ) );

		$this->assertSame( $at_11, $at_20, 'A nest of 20 costs what a nest of 11 costs.' );
		$this->assertSame( $at_11, $at_300, 'A nest of 300 costs what a nest of 11 costs.' );
	}

	/**
	 * The outermost block prints its menu at any depth, and a readable block after a deep nest still prints, because the nest
	 * spends one place in the budget, not one for each level.
	 */
	public function test_the_outermost_block_prints_at_any_depth_and_a_sibling_after_a_deep_nest_still_prints(): void {
		$menu    = $this->menu( 'NEST-OUTER-MARK' );
		$sibling = $this->menu( 'NEST-SIBLING-MARK' );

		foreach ( array( 11, 300 ) as $depth ) {
			$html = $this->rendered( $this->nested_ref_nav( $menu, $depth ) . $this->ref_nav( $sibling ) );

			$this->assertStringContainsString( 'NEST-OUTER-MARK', $html, "The outermost block prints at depth $depth." );
			$this->assertStringContainsString( 'NEST-SIBLING-MARK', $html, "A readable block after a nest of $depth still prints." );
		}
	}

	/**
	 * One navigation block with 30 children costs the same as one with 300: the children are not checked against their parent
	 * one by one.
	 */
	public function test_one_navigation_block_costs_the_same_for_thirty_and_three_hundred_children(): void {
		$menu = $this->menu( 'CHILDREN-MARK' );

		$thirty = $this->statements_of( $this->ref_nav_with_children( $menu, 30 ) );
		$three  = $this->statements_of( $this->ref_nav_with_children( $menu, 300 ) );

		$this->assertSame( $thirty, $three, 'Thirty children and three hundred children cost the same statements.' );
	}

	/**
	 * An unreadable parent prints nothing, its children included, and a readable navigation block beside it still prints.
	 */
	public function test_an_unreadable_parent_omits_its_children_and_a_readable_sibling_still_prints(): void {
		$draft   = $this->menu( 'DRAFT-PARENT-MARK', 'draft' );
		$private = $this->menu( 'PRIVATE-PARENT-MARK', 'private' );
		$html    = $this->rendered(
			$this->ref_nav( $draft )
			. $this->ref_nav( $private )
			. '<!-- wp:navigation {"ref":999999} --><!-- wp:navigation-link {"label":"NO-MENU-CHILD-MARK","url":"https://example.org/x"} /--><!-- /wp:navigation -->'
			. "\n"
			. $this->ref_nav( $this->menu( 'READABLE-MARK' ) )
		);

		$this->assertStringNotContainsString( 'DRAFT-PARENT-MARK', $html, 'A draft menu prints nothing.' );
		$this->assertStringNotContainsString( 'PRIVATE-PARENT-MARK', $html, 'A private menu prints nothing.' );
		$this->assertStringNotContainsString( 'NO-MENU-CHILD-MARK', $html, 'A child of a navigation block with no menu prints nothing.' );
		$this->assertStringContainsString( 'READABLE-MARK', $html, 'A readable navigation block prints.' );
	}

	/**
	 * A navigation block that pre_render_block admits leaves no flag set after its callback runs. Otherwise the next navigation
	 * block rendered directly, with no pre_render_block call, would be taken as admitted and would not count.
	 */
	public function test_a_flat_navigation_block_does_not_leave_the_next_direct_render_uncounted(): void {
		$this->register_direct_container();

		$html = $this->rendered(
			$this->ref_nav( $this->menu( 'PENDING-TOP-MARK' ) )
			. '<!-- wp:' . self::TEST_CONTAINER . ' -->' . "\n"
			. $this->repeat( 12, fn( int $i ): string => $this->inner_nav( sprintf( 'DIRECT-%02d', $i ) ) )
			. '<!-- /wp:' . self::TEST_CONTAINER . ' -->'
		);

		$this->assertStringContainsString( 'PENDING-TOP-MARK', $html, 'The flat block renders.' );
		$this->assertStringContainsString( 'DIRECT-09', $html, 'The flat block takes one place, so nine directly rendered blocks fit.' );
		$this->assertStringNotContainsString( 'DIRECT-10', $html, 'The tenth directly rendered block is past the budget of ten.' );
	}

	/**
	 * The skip_inner_blocks flag of each forced type (the loop blocks and core/navigation) is what it was before the render, after
	 * a successful render and after a nested render: set to the same value, or absent again when it was absent.
	 */
	public function test_the_forced_skip_flag_is_restored_after_a_render_and_after_a_nested_render(): void {
		$names = $this->forced_type_names();
		$saved = $this->clear_skip_flags( $names );

		try {
			$before = array_map( fn( string $name ): array => $this->skip_state( $name ), $names );

			$this->rendered( $this->ref_nav( $this->menu( 'SKIP-RESTORE-MARK' ) ) );
			$this->assertSame( $before, array_map( fn( string $name ): array => $this->skip_state( $name ), $names ), 'After a render.' );

			$this->rendered( $this->nested_ref_nav( $this->menu( 'SKIP-NEST-MARK' ), 3 ) );
			$this->assertSame( $before, array_map( fn( string $name ): array => $this->skip_state( $name ), $names ), 'After a nested render.' );
		} finally {
			$this->put_back_skip_flags( $names, $saved );
		}
	}

	/**
	 * The skip_inner_blocks flag is restored after a render that throws, for each forced type.
	 */
	public function test_the_forced_skip_flag_is_restored_after_a_render_that_throws(): void {
		$names = $this->forced_type_names();
		$saved = $this->clear_skip_flags( $names );

		try {
			$before = array_map( fn( string $name ): array => $this->skip_state( $name ), $names );
			$page   = $this->admin_post(
				array(
					'post_type'    => 'page',
					'post_title'   => 'Throwing render page',
					'post_content' => $this->ref_nav( $this->menu( 'SKIP-THROW-MARK' ) ),
				)
			);

			$throw = static function (): string {
				throw new \RuntimeException( 'A filter that throws during the render.' );
			};
			add_filter( 'the_content', $throw, 0 );
			try {
				$result = $this->tool_result( self::TOOL_NAME, array( 'id' => $page ) );
			} finally {
				remove_filter( 'the_content', $throw, 0 );
			}

			$this->assertNotSame( array(), $result, 'The fixture: the call returned.' );
			$this->assertSame( $before, array_map( fn( string $name ): array => $this->skip_state( $name ), $names ), 'After a render that threw.' );
		} finally {
			$this->put_back_skip_flags( $names, $saved );
		}
	}

	/**
	 * A skip_inner_blocks value that was set before the render (false here) comes back as it was set, not as absent.
	 */
	public function test_a_preset_skip_inner_blocks_value_comes_back_unchanged(): void {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/navigation' );

		$type->skip_inner_blocks = false; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test sets the registry object's own property, then removes it.

		try {
			$this->rendered( $this->ref_nav( $this->menu( 'PRESET-MARK' ) ) );

			$this->assertSame( array( true, false ), $this->skip_state( 'core/navigation' ), 'A preset false stays false.' );
		} finally {
			unset( $type->skip_inner_blocks ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Removes the property the test added.
		}
	}

	/**
	 * A parent that is refused does not refuse a sibling parent that is allowed: each parent's verdict is its own.
	 */
	public function test_a_refused_parent_does_not_refuse_an_allowed_sibling_parent(): void {
		$trashed   = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'trash',
				'post_title'  => 'Trashed parent',
			)
		);
		$published = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Published parent',
			)
		);

		$html = $this->rendered(
			'<!-- wp:navigation -->'
			. $this->submenu( $trashed, 'REFUSED-PARENT-MARK', 'REFUSED-CHILD-MARK' )
			. $this->submenu( $published, 'ALLOWED-PARENT-MARK', 'ALLOWED-CHILD-MARK' )
			. '<!-- /wp:navigation -->'
		);

		$this->assertStringNotContainsString( 'REFUSED-CHILD-MARK', $html, 'The children of a refused parent are absent.' );
		$this->assertStringContainsString( 'ALLOWED-PARENT-MARK', $html, 'The allowed parent prints.' );
		$this->assertStringContainsString( 'ALLOWED-CHILD-MARK', $html, 'The children of an allowed parent print, although a refused parent came first.' );
	}

	/**
	 * A parent with a post ID costs the same for thirty children as for three hundred: its verdict is judged once, not for each child.
	 */
	public function test_a_parent_with_a_post_id_costs_the_same_for_thirty_and_three_hundred_children(): void {
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Submenu parent',
			)
		);

		$thirty = $this->statements_of( '<!-- wp:navigation -->' . $this->submenu_with_children( $page, 30 ) . '<!-- /wp:navigation -->' );
		$three  = $this->statements_of( '<!-- wp:navigation -->' . $this->submenu_with_children( $page, 300 ) . '<!-- /wp:navigation -->' );

		$this->assertSame( $thirty, $three, 'Thirty children and three hundred children of a parent with a post ID cost the same statements.' );
	}

	/**
	 * The names of the types whose skip_inner_blocks the plugin forces: core/navigation and the loop blocks that are registered.
	 *
	 * @return string[]
	 */
	private function forced_type_names(): array {
		$names = array( 'core/navigation', 'core/post-template', 'core/latest-posts', 'core/term-template', 'core/comment-template' );

		return array_values( array_filter( $names, fn( string $name ): bool => \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) );
	}

	/**
	 * Removes the skip_inner_blocks property of each named type, the state core gives them, so a test starts from it whatever an
	 * earlier test left. Returns the states to put back with put_back_skip_flags().
	 *
	 * @param string[] $names Block type names.
	 * @return array<int, array{0: bool, 1: mixed}>
	 */
	private function clear_skip_flags( array $names ): array {
		$saved = array_map( fn( string $name ): array => $this->skip_state( $name ), $names );
		foreach ( $names as $name ) {
			$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
			unset( $type->skip_inner_blocks ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A registry object's own property, put back by put_back_skip_flags().
		}

		return $saved;
	}

	/**
	 * Puts back the states clear_skip_flags() returned.
	 *
	 * @param string[] $names Block type names.
	 * @param array    $saved What clear_skip_flags() returned.
	 */
	private function put_back_skip_flags( array $names, array $saved ): void {
		foreach ( $names as $i => $name ) {
			$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
			if ( $saved[ $i ][0] ) {
				$type->skip_inner_blocks = $saved[ $i ][1]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A registry object's own property.
			} else {
				unset( $type->skip_inner_blocks ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A registry object's own property.
			}
		}
	}

	/**
	 * Whether a block type has its own skip_inner_blocks property, and its value when it has one.
	 *
	 * @param string $name Block type name.
	 * @return array{0: bool, 1: mixed}
	 */
	private function skip_state( string $name ): array {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );

		return array( property_exists( $type, 'skip_inner_blocks' ), $type->skip_inner_blocks ?? null );
	}

	/**
	 * A navigation-submenu that links to a post, with one child link.
	 *
	 * @param int    $post  Post ID the submenu names.
	 * @param string $label Submenu label.
	 * @param string $child Child link label.
	 */
	private function submenu( int $post, string $label, string $child ): string {
		return '<!-- wp:navigation-submenu {"id":' . $post . ',"label":"' . $label . '","url":"https://example.org/p","kind":"post-type"} -->'
			. '<!-- wp:navigation-link {"label":"' . $child . '","url":"https://example.org/c"} /-->'
			. '<!-- /wp:navigation-submenu -->';
	}

	/**
	 * A navigation-submenu that links to a post, with $count child links.
	 *
	 * @param int $post  Post ID the submenu names.
	 * @param int $count Number of child links.
	 */
	private function submenu_with_children( int $post, int $count ): string {
		return '<!-- wp:navigation-submenu {"id":' . $post . ',"label":"PARENT","url":"https://example.org/p","kind":"post-type"} -->'
			. str_repeat( '<!-- wp:navigation-link {"label":"CHILD","url":"https://example.org/c"} /-->', $count )
			. '<!-- /wp:navigation-submenu -->';
	}
}
