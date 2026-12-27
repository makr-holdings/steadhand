<?php
/**
 * The steadhand/get-rendered render guard for core blocks that print data the agent may not read (omit_block()).
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

/**
 * Covers the render guards for legacy widgets, post-meta bindings, breadcrumbs, author links and bios, video dimensions,
 * and navigation links bound to posts or terms (SPEC §5, §14.1). It also covers the guards for navigation menus named
 * by ref or navigationMenuId, the fallback menu and calendar writes, term blocks, query loops and comment forms. Each
 * negative test names data the agent may not read,
 * with a marker string that must not render. Each has a positive control in the same post, so an empty render cannot
 * pass by accident.
 *
 * The wrapper tests put guarded blocks inside core/navigation, core/navigation-submenu and core/widget-group. Those
 * blocks render their children by calling render() directly, so pre_render_block never sees the children; only the
 * render_block layer can omit them. All three wrappers render every child type used here (their render code does not
 * filter children by type), so each wrapper test uses the same children.
 *
 * The priority test is weaker than its name suggests. The guards are attached at PHP_INT_MAX during the render, after
 * any callback a test registers before it, so a test callback at the same priority runs first and the guard still
 * wins. The render_block layer is proven by the wrapper tests, which never reach pre_render_block at all.
 *
 * A test whose block, binding source or taxonomy is not available in the running WordPress version is skipped, not failed.
 *
 * The caps on the list blocks (latest comments, comment templates, page lists, terms queries and tag clouds) are tested at
 * the end of the class. Their negative tests capture the count a query runs with, so the test shows the cap and not just
 * the absence of a marker.
 */
final class GetRenderedBlockGuardsTest extends MediaToolTestCase {

	private const TOOL_NAME = 'steadhand-get-rendered';

	/**
	 * Meta key registered for the post-meta binding tests, with show_in_rest so that core would return its value.
	 */
	private const META_KEY = 'steadhand_probe_meta';

	/**
	 * Taxonomy that is not publicly queryable, for the term-data binding test.
	 */
	private const PRIVATE_TAXONOMY = 'steadhand_secret_tax';

	/**
	 * A public taxonomy attached only to the non-allowed type, so Taxonomies::is_allowed() refuses it while core still
	 * filters queries on it.
	 */
	private const PUBLIC_TAXONOMY = 'steadhand_pub_tax';

	/**
	 * A public post type that is not on the post type allowlist (the query tests register it). Its posts are public, so
	 * core's query block reads them.
	 */
	private const PUBLIC_TYPE = 'steadhand_pub_test';

	/**
	 * A block type this class registers to make a render throw.
	 */
	private const THROWING_BLOCK = 'steadhand/probe-throws';

	/**
	 * A block type this class registers. It renders a query loop that holds THROWING_BLOCK, catches the throw, and returns a
	 * marker, so the render goes on after a loop block has thrown.
	 */
	private const CATCHER_BLOCK = 'steadhand/probe-catcher';

	/**
	 * Block that counts its own renders, so a test can see whether its code ran.
	 */
	private const COUNTER_BLOCK = 'steadhand/probe-counter';

	/**
	 * Renders of COUNTER_BLOCK since the last reset.
	 *
	 * @var int
	 */
	private static int $counter_renders = 0;

	/**
	 * Block bindings source that counts its own value callbacks, so a test can see whether core called it.
	 */
	private const BINDING_SOURCE = 'steadhand/probe-binding';

	/**
	 * Value callbacks of BINDING_SOURCE since the last reset.
	 *
	 * @var int
	 */
	private static int $binding_calls = 0;

	/**
	 * A post type that is registered only while a test creates a post of it, so the post is left with no registered type.
	 */
	private const ORPHAN_TYPE = 'steadhand_orphan';

	/**
	 * Block whose render runs get_comments( array( 'count' => true ) ), so a test can see that a counting query keeps its own number.
	 */
	private const COMMENT_COUNT_BLOCK = 'steadhand/probe-comment-count';

	/**
	 * Block whose render runs get_comments( array( 'number' => 0 ) ), a plain query with no limit.
	 */
	private const COMMENT_ZERO_BLOCK = 'steadhand/probe-comment-zero';

	/**
	 * Removes the registered meta key, the widget options, the sidebar assignments and the types and taxonomies this
	 * class registers.
	 */
	protected function tearDown(): void {
		unregister_meta_key( 'post', self::META_KEY );
		$this->set_plain_permalinks();
		delete_option( 'widget_text' );
		delete_option( 'widget_media_gallery' );
		wp_set_sidebars_widgets( array() );
		if ( post_type_exists( self::PUBLIC_TYPE ) ) {
			unregister_post_type( self::PUBLIC_TYPE );
		}
		if ( taxonomy_exists( self::PRIVATE_TAXONOMY ) ) {
			unregister_taxonomy( self::PRIVATE_TAXONOMY );
		}
		if ( taxonomy_exists( self::PUBLIC_TAXONOMY ) ) {
			unregister_taxonomy( self::PUBLIC_TAXONOMY );
		}
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( self::THROWING_BLOCK ) ) {
			unregister_block_type( self::THROWING_BLOCK );
		}
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( self::COUNTER_BLOCK ) ) {
			unregister_block_type( self::COUNTER_BLOCK );
		}
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( self::CATCHER_BLOCK ) ) {
			unregister_block_type( self::CATCHER_BLOCK );
		}
		if ( null !== get_block_bindings_source( self::BINDING_SOURCE ) ) {
			unregister_block_bindings_source( self::BINDING_SOURCE );
		}
		if ( post_type_exists( self::ORPHAN_TYPE ) ) {
			unregister_post_type( self::ORPHAN_TYPE );
		}
		foreach ( array( self::COMMENT_COUNT_BLOCK, self::COMMENT_ZERO_BLOCK ) as $name ) {
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}

		parent::tearDown();
	}

	/**
	 * Renders content in a new published post, as the agent, and returns the HTML.
	 *
	 * @param string               $content Post content.
	 * @param array<string, mixed> $fields  Other post fields.
	 */
	private function rendered( string $content, array $fields = array() ): string {
		$post = $this->admin_post( array_merge( array( 'post_content' => $content ), $fields ) );

		return $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];
	}

	/**
	 * Renders content in a new published post that has the probe meta value, as the agent, and returns the HTML. The
	 * meta is stored after the post exists, so the bindings read it for this post.
	 *
	 * @param string               $content Post content.
	 * @param array<string, mixed> $fields  Other post fields.
	 */
	private function rendered_with_meta( string $content, array $fields = array() ): string {
		register_post_meta(
			'post',
			self::META_KEY,
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
		$post = $this->admin_post( array_merge( array( 'post_content' => $content ), $fields ) );
		update_post_meta( $post, self::META_KEY, 'META-VALUE-MARKER-7731' );

		return $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];
	}

	/**
	 * Skips the calling test when the block is not registered in this WordPress version.
	 *
	 * @param string $name Block name, e.g. core/breadcrumbs.
	 */
	private function require_block( string $name ): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			$this->markTestSkipped( "$name is not registered in this WordPress version." );
		}
	}

	/**
	 * Skips the calling test when the block bindings source is not registered in this WordPress version.
	 *
	 * @param string $name Source name, e.g. core/post-data.
	 */
	private function require_binding_source( string $name ): void {
		if ( null === get_block_bindings_source( $name ) ) {
			$this->markTestSkipped( "$name is not registered in this WordPress version." );
		}
	}

	/**
	 * Stores one widget instance, places it in a registered probe sidebar, and registers the instance so that
	 * wp_render_widget() can find it. Core's widgets_init pass skips a widget base that is already registered, so the
	 * instance is registered directly. The sidebar is registered in full: the inactive-widgets pseudo sidebar has no
	 * wrapper markup, and a widget rendered into it raises a warning.
	 *
	 * @param string               $widget_class Widget class, e.g. WP_Widget_Text.
	 * @param string               $base      Widget base ID, e.g. text.
	 * @param int                  $number    Instance number.
	 * @param array<string, mixed> $instance  Instance settings.
	 */
	private function place_widget( string $widget_class, string $base, int $number, array $instance ): string {
		global $wp_widget_factory;

		register_sidebar(
			array(
				'id'            => 'steadhand-probe-sidebar',
				'name'          => 'Steadhand probe sidebar',
				'before_widget' => '<div class="%2$s">',
				'after_widget'  => '</div>',
				'before_title'  => '<h2>',
				'after_title'   => '</h2>',
			)
		);
		$widget_id = $base . '-' . $number;
		update_option(
			'widget_' . $base,
			array(
				'_multiwidget' => 1,
				$number        => $instance,
			)
		);
		// wp_set_sidebars_widgets() also clears core's cached copy of the assignments, which update_option() does not.
		wp_set_sidebars_widgets( array( 'steadhand-probe-sidebar' => array( $widget_id ) ) );
		$wp_widget_factory->widgets[ $widget_class ]->_register();

		return $widget_id;
	}

	/**
	 * Places a stored text widget and returns the legacy-widget block markup that points at it.
	 *
	 * @param string $marker Text that the widget prints, which the tests must not find in the HTML.
	 */
	private function legacy_text_widget_block( string $marker ): string {
		$widget = $this->place_widget(
			'WP_Widget_Text',
			'text',
			7,
			array(
				'title'  => '',
				'text'   => $marker,
				'filter' => false,
			)
		);

		return '<!-- wp:legacy-widget {"id":"' . $widget . '"} /-->';
	}

	/**
	 * Whether the HTML contains a gallery item for this attachment (its attachment link, as core prints it).
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $html Rendered HTML.
	 */
	private function shows_attachment( int $id, string $html ): bool {
		return 1 === preg_match( '/' . preg_quote( get_attachment_link( $id ), '/' ) . '(?!\d)/', $html );
	}

	/**
	 * An image under the given parent. Callers pass a private post of the non-allowed type, so get-media refuses the
	 * image and no render may show it.
	 *
	 * @param int $parent_id Parent post ID.
	 */
	private function secret_image_under( int $parent_id ): int {
		return $this->image( $parent_id, array( 'post_excerpt' => 'SECRET-CAPTION-BLOCK-GUARD' ) );
	}

	/**
	 * A post of the non-allowed type, private.
	 */
	private function secret_private_post(): int {
		return $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'private',
				'post_title'  => 'SECRET-PARENT-BLOCK-GUARD',
			)
		);
	}

	/**
	 * Pretty permalinks, so an author archive URL holds the nicename, as on a real site. With plain permalinks the URL
	 * holds the user ID instead, and a nicename check would pass for the wrong reason.
	 */
	private function use_pretty_permalinks(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Restores plain permalinks, the structure the test site starts with.
	 */
	private function set_plain_permalinks(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '' );
	}

	/**
	 * An author with a distinctive display name, nicename (which the archive URL holds) and biography. Also sets
	 * pretty permalinks, and checks that the author's archive URL really holds the nicename.
	 */
	private function probe_author(): int {
		$this->use_pretty_permalinks();
		$id = self::factory()->user->create(
			array(
				'role'          => 'author',
				'display_name'  => 'Probe Author Name',
				'user_nicename' => 'probe-nicename-7731',
				'description'   => 'BIO-MARKER-AUTHOR-7731',
			)
		);
		$this->assertStringContainsString( 'probe-nicename-7731', get_author_posts_url( $id ), 'The archive URL must hold the nicename for the link tests to mean anything.' );

		return $id;
	}

	/**
	 * How many callbacks are attached at PHP_INT_MAX to a hook. Used to check that the render guards are removed.
	 *
	 * @param string $hook Hook name.
	 */
	private function max_priority_callbacks( string $hook ): int {
		global $wp_filter;

		return isset( $wp_filter[ $hook ] ) ? count( $wp_filter[ $hook ]->callbacks[ PHP_INT_MAX ] ?? array() ) : 0;
	}

	/**
	 * Blocks that core's wrappers render directly, each printing data the agent may not read: a logout link, the author
	 * biography, a linked author name, and a value bound to post meta.
	 */
	private function guarded_children(): string {
		return implode(
			"\n\n",
			array(
				'<!-- wp:loginout /-->',
				'<!-- wp:post-author-biography /-->',
				'<!-- wp:post-author-name {"isLink":true,"linkTarget":"_self"} /-->',
				'<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"' . self::META_KEY . '"}}}}} --><p>FALLBACK-BOUND-TEXT</p><!-- /wp:paragraph -->',
			)
		);
	}

	/**
	 * A paragraph with the given text, as block markup.
	 *
	 * @param string $text Paragraph text.
	 */
	private function paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Asserts that none of the guarded children's data is in the HTML.
	 *
	 * @param string $html Rendered HTML.
	 */
	private function assert_guarded_children_absent( string $html ): void {
		$this->assertStringNotContainsString( 'action=logout', $html, 'The logout link must not render.' );
		$this->assertStringNotContainsString( 'BIO-MARKER-AUTHOR-7731', $html, 'The biography must not render.' );
		$this->assertStringNotContainsString( 'probe-nicename-7731', $html, 'The author archive link must not render.' );
		$this->assertStringNotContainsString( 'META-VALUE-MARKER-7731', $html, 'The bound meta value must not render.' );
	}


	/**
	 * A legacy widget with the id of a stored text widget prints that widget. Steadhand omits every legacy widget.
	 */
	public function test_a_legacy_widget_with_the_id_of_a_stored_text_widget_renders_nothing_of_it(): void {
		$this->act_as_agent();
		$widget = $this->place_widget(
			'WP_Widget_Text',
			'text',
			7,
			array(
				'title'  => '',
				'text'   => 'WIDGET-TEXT-MARKER-7731',
				'filter' => false,
			)
		);

		$html = $this->rendered(
			"<!-- wp:paragraph -->\n<p>CONTROL-BEFORE-WIDGET</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:legacy-widget {\"id\":\"$widget\"} /-->\n\n<!-- wp:paragraph -->\n<p>CONTROL-AFTER-WIDGET</p>\n<!-- /wp:paragraph -->"
		);

		$this->assertStringNotContainsString( 'WIDGET-TEXT-MARKER-7731', $html );
		$this->assertStringContainsString( 'CONTROL-BEFORE-WIDGET', $html );
		$this->assertStringContainsString( 'CONTROL-AFTER-WIDGET', $html );
	}

	/**
	 * A legacy widget inside a widget group is a child that core's widget group renders directly.
	 */
	public function test_a_legacy_widget_inside_a_widget_group_renders_nothing_of_it(): void {
		$this->require_block( 'core/widget-group' );
		$this->act_as_agent();

		$html = $this->rendered(
			'<!-- wp:widget-group -->' . "\n" . $this->legacy_text_widget_block( 'WIDGET-GROUP-MARKER-7731' ) . "\n" . '<!-- /wp:widget-group -->' . "\n\n" . $this->paragraph( 'CONTROL-WIDGET-GROUP' )
		);

		$this->assertStringNotContainsString( 'WIDGET-GROUP-MARKER-7731', $html );
		$this->assertStringContainsString( 'CONTROL-WIDGET-GROUP', $html );
	}

	/**
	 * A legacy widget inside a navigation block is a child that core's navigation renders directly.
	 */
	public function test_a_legacy_widget_inside_a_navigation_block_renders_nothing_of_it(): void {
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();

		$html = $this->rendered(
			'<!-- wp:navigation -->' . "\n" . $this->legacy_text_widget_block( 'NAVIGATION-WIDGET-MARKER-7731' ) . "\n" . $this->paragraph( 'CONTROL-IN-NAVIGATION' ) . "\n" . '<!-- /wp:navigation -->'
		);

		$this->assertStringNotContainsString( 'NAVIGATION-WIDGET-MARKER-7731', $html );
		$this->assertStringContainsString( 'CONTROL-IN-NAVIGATION', $html );
	}

	/**
	 * A media gallery widget calls gallery_shortcode() itself, so the shortcode guard does not see it. The legacy widget
	 * block is omitted, so the file of an attachment the agent may not read does not render.
	 */
	public function test_a_legacy_widget_with_the_id_of_a_media_gallery_widget_renders_no_file_of_a_secret_attachment(): void {
		$this->act_as_agent();
		$image  = $this->secret_image_under( $this->secret_private_post() );
		$widget = $this->place_widget(
			'WP_Widget_Media_Gallery',
			'media_gallery',
			4,
			array(
				'title'          => '',
				// Core's gallery prints nothing for an array of IDs in this version, so the string form is sent.
				'ids'            => (string) $image,
				'columns'        => 3,
				'size'           => 'thumbnail',
				'link_type'      => 'file',
				'orderby_random' => false,
			)
		);

		$html = $this->rendered(
			"<!-- wp:paragraph -->\n<p>CONTROL-GALLERY-WIDGET</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:legacy-widget {\"id\":\"$widget\"} /-->"
		);

		$this->assertStringNotContainsString( wp_basename( (string) wp_get_attachment_url( $image ) ), $html, 'The file must not render.' );
		$this->assertFalse( $this->shows_attachment( $image, $html ), 'The gallery item must not render.' );
		$this->assertStringContainsString( 'CONTROL-GALLERY-WIDGET', $html );
	}


	/**
	 * A paragraph whose content is bound to post meta prints the meta value. The binding is omitted with its block.
	 */
	public function test_a_paragraph_bound_to_post_meta_renders_no_meta_value(): void {
		register_post_meta(
			'post',
			self::META_KEY,
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
		$this->act_as_agent();
		$id = $this->admin_post(
			array(
				'post_content' => '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"' . self::META_KEY . '"}}}}} --><p>FALLBACK-TEXT-BINDING</p><!-- /wp:paragraph -->' . "\n\n" . '<!-- wp:paragraph -->' . "\n" . '<p>CONTROL-AFTER-BINDING</p>' . "\n" . '<!-- /wp:paragraph -->',
			)
		);
		update_post_meta( $id, self::META_KEY, 'META-VALUE-MARKER-7731' );

		$html = $this->output( self::TOOL_NAME, array( 'id' => $id ) )['html'];

		$this->assertStringNotContainsString( 'META-VALUE-MARKER-7731', $html, 'The bound meta value must not render.' );
		$this->assertStringContainsString( 'CONTROL-AFTER-BINDING', $html );
	}

	/**
	 * A paragraph with no bindings renders its own text, so the guard does not touch ordinary blocks.
	 */
	public function test_a_paragraph_without_bindings_renders_its_text(): void {
		$this->act_as_agent();

		$html = $this->rendered( "<!-- wp:paragraph -->\n<p>PLAIN-PARAGRAPH-CONTROL</p>\n<!-- /wp:paragraph -->" );

		$this->assertStringContainsString( 'PLAIN-PARAGRAPH-CONTROL', $html );
	}


	/**
	 * A page under a private parent of the non-allowed type: breadcrumbs print the parent's title with no status check.
	 */
	public function test_breadcrumbs_under_a_private_parent_of_a_secret_type_show_no_parent_title(): void {
		$this->require_block( 'core/breadcrumbs' );
		$this->act_as_agent();
		$parent = $this->secret_private_post();

		$html = $this->rendered(
			"<!-- wp:paragraph -->\n<p>CONTROL-BREADCRUMBS</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:breadcrumbs /-->",
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);

		$this->assertStringNotContainsString( 'SECRET-PARENT-BLOCK-GUARD', $html );
		$this->assertStringContainsString( 'CONTROL-BREADCRUMBS', $html );
	}

	/**
	 * A page under a trashed parent: breadcrumbs print the trashed title too.
	 */
	public function test_breadcrumbs_under_a_trashed_parent_show_no_parent_title(): void {
		$this->require_block( 'core/breadcrumbs' );
		$this->act_as_agent();
		$parent = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'trash',
				'post_title'  => 'TRASHED-PARENT-BLOCK-GUARD',
			)
		);

		$html = $this->rendered(
			'<!-- wp:breadcrumbs /-->',
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);

		$this->assertStringNotContainsString( 'TRASHED-PARENT-BLOCK-GUARD', $html );
	}


	/**
	 * A post author block with showBio prints the author's biography.
	 */
	public function test_a_post_author_block_with_show_bio_prints_no_biography(): void {
		$this->require_block( 'core/post-author' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$html = $this->rendered(
			"<!-- wp:post-author {\"showBio\":true} /-->\n\n<!-- wp:paragraph -->\n<p>CONTROL-AUTHOR-BIO</p>\n<!-- /wp:paragraph -->",
			array( 'post_author' => $author )
		);

		$this->assertStringNotContainsString( 'BIO-MARKER-AUTHOR-7731', $html );
		$this->assertStringContainsString( 'CONTROL-AUTHOR-BIO', $html );
	}

	/**
	 * A post author block with isLink links to the author archive, which holds the user's nicename.
	 */
	public function test_a_post_author_block_with_is_link_prints_no_author_archive_link(): void {
		$this->require_block( 'core/post-author' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$html = $this->rendered(
			"<!-- wp:post-author {\"isLink\":true,\"linkTarget\":\"_self\"} /-->\n\n<!-- wp:paragraph -->\n<p>CONTROL-AUTHOR-LINK</p>\n<!-- /wp:paragraph -->",
			array( 'post_author' => $author )
		);

		$this->assertStringNotContainsString( 'probe-nicename-7731', $html );
		$this->assertStringContainsString( 'CONTROL-AUTHOR-LINK', $html );
	}

	/**
	 * A post author name block with isLink links to the author archive.
	 */
	public function test_a_post_author_name_block_with_is_link_prints_no_author_archive_link(): void {
		$this->require_block( 'core/post-author-name' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$html = $this->rendered(
			"<!-- wp:post-author-name {\"isLink\":true,\"linkTarget\":\"_self\"} /-->\n\n<!-- wp:paragraph -->\n<p>CONTROL-NAME-LINK</p>\n<!-- /wp:paragraph -->",
			array( 'post_author' => $author )
		);

		$this->assertStringNotContainsString( 'probe-nicename-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAME-LINK', $html );
	}

	/**
	 * A post author biography block prints the biography, which is user data.
	 */
	public function test_a_post_author_biography_block_prints_no_biography_and_no_archive_link(): void {
		$this->require_block( 'core/post-author-biography' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$html = $this->rendered(
			"<!-- wp:post-author-biography /-->\n\n<!-- wp:paragraph -->\n<p>CONTROL-BIOGRAPHY</p>\n<!-- /wp:paragraph -->",
			array( 'post_author' => $author )
		);

		$this->assertStringNotContainsString( 'BIO-MARKER-AUTHOR-7731', $html );
		$this->assertStringNotContainsString( 'probe-nicename-7731', $html );
		$this->assertStringContainsString( 'CONTROL-BIOGRAPHY', $html );
	}

	/**
	 * Control: a plain post author name, with no link, still prints the author's name, which is already part of the tool's
	 * output.
	 */
	public function test_a_plain_post_author_name_still_prints_the_name(): void {
		$this->require_block( 'core/post-author-name' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$html = $this->rendered(
			'<!-- wp:post-author-name /-->',
			array( 'post_author' => $author )
		);

		$this->assertStringContainsString( 'Probe Author Name', $html );
	}


	/**
	 * Core's navigation renders its children directly, so the guarded children must be omitted there too.
	 */
	public function test_guarded_blocks_inside_a_navigation_block_render_nothing_of_them(): void {
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$html = $this->rendered_with_meta(
			'<!-- wp:navigation -->' . "\n" . $this->guarded_children() . "\n" . $this->paragraph( 'CONTROL-IN-NAVIGATION' ) . "\n" . '<!-- /wp:navigation -->' . "\n\n" . $this->paragraph( 'CONTROL-AFTER-NAVIGATION' ),
			array( 'post_author' => $author )
		);

		$this->assert_guarded_children_absent( $html );
		$this->assertStringContainsString( 'CONTROL-IN-NAVIGATION', $html );
		$this->assertStringContainsString( 'CONTROL-AFTER-NAVIGATION', $html );
	}

	/**
	 * Core's navigation submenu renders its children directly. It needs a label, or it renders nothing at all.
	 */
	public function test_guarded_blocks_inside_a_navigation_submenu_render_nothing_of_them(): void {
		$this->require_block( 'core/navigation-submenu' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$html = $this->rendered_with_meta(
			'<!-- wp:navigation -->' . "\n" . '<!-- wp:navigation-submenu {"label":"SUBMENU-LABEL-7731","kind":"custom","url":"https://example.org/submenu-7731"} -->' . "\n" . $this->guarded_children() . "\n" . $this->paragraph( 'CONTROL-IN-SUBMENU' ) . "\n" . '<!-- /wp:navigation-submenu -->' . "\n" . '<!-- /wp:navigation -->',
			array( 'post_author' => $author )
		);

		$this->assert_guarded_children_absent( $html );
		$this->assertStringContainsString( 'CONTROL-IN-SUBMENU', $html, 'The submenu must render its own children, or the test proves nothing.' );
	}

	/**
	 * Core's widget group renders its children directly.
	 */
	public function test_guarded_blocks_inside_a_widget_group_render_nothing_of_them(): void {
		$this->require_block( 'core/widget-group' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$html = $this->rendered_with_meta(
			'<!-- wp:widget-group -->' . "\n" . $this->guarded_children() . "\n" . $this->paragraph( 'CONTROL-IN-WIDGET-GROUP' ) . "\n" . '<!-- /wp:widget-group -->' . "\n\n" . $this->paragraph( 'CONTROL-AFTER-WIDGET-GROUP' ),
			array( 'post_author' => $author )
		);

		$this->assert_guarded_children_absent( $html );
		$this->assertStringContainsString( 'CONTROL-IN-WIDGET-GROUP', $html );
		$this->assertStringContainsString( 'CONTROL-AFTER-WIDGET-GROUP', $html );
	}

	/**
	 * A callback at a later priority that returns null, for pre_render_block, cannot put an omitted block back. The
	 * guards are attached at PHP_INT_MAX, so a test callback at PHP_INT_MAX registered before the render runs first; see
	 * the class docblock for what this does and does not prove.
	 */
	public function test_pre_render_block_callbacks_at_later_priorities_cannot_put_back_an_omitted_block(): void {
		$this->require_block( 'core/post-author-biography' );
		$this->act_as_agent();
		$author = $this->probe_author();

		$undo_at_11  = static fn(): mixed => null;
		$undo_at_max = static fn(): mixed => null;
		add_filter( 'pre_render_block', $undo_at_11, 11, 3 );
		add_filter( 'pre_render_block', $undo_at_max, PHP_INT_MAX, 3 );

		try {
			$html = $this->rendered(
				"<!-- wp:post-author-biography /-->\n\n<!-- wp:paragraph -->\n<p>CONTROL-PRIORITY</p>\n<!-- /wp:paragraph -->",
				array( 'post_author' => $author )
			);
		} finally {
			remove_filter( 'pre_render_block', $undo_at_11, 11 );
			remove_filter( 'pre_render_block', $undo_at_max, PHP_INT_MAX );
		}

		$this->assertStringNotContainsString( 'BIO-MARKER-AUTHOR-7731', $html );
		$this->assertStringContainsString( 'CONTROL-PRIORITY', $html );
	}


	/**
	 * A navigation link bound to core/post-data with the id of a published post of the non-allowed type would show that
	 * post's permalink, because the agent's role may read the post. Omitting the link keeps the permalink out.
	 *
	 * The post is published, not private: core's navigation link hides a link to an unpublished post before the binding
	 * is read, so a private post would pass with or without the rule.
	 */
	public function test_a_navigation_link_bound_to_post_data_renders_no_link_to_a_post_the_agent_may_not_read(): void {
		$this->require_block( 'core/navigation-link' );
		$this->require_binding_source( 'core/post-data' );
		$this->act_as_agent();
		$secret    = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
				'post_name'   => 'steadhand-secret-slug-7731',
				'post_title'  => 'SECRET-LINK-TARGET',
			)
		);
		$permalink = get_permalink( $secret );

		$html = $this->rendered(
			'<!-- wp:navigation -->' . "\n" . '<!-- wp:navigation-link {"label":"LINK-LABEL-7731","kind":"post-type","type":"' . self::SECRET_TYPE . '","id":' . $secret . ',"metadata":{"bindings":{"url":{"source":"core/post-data","args":{"field":"link"}}}}} /-->' . "\n" . $this->paragraph( 'CONTROL-IN-LINK-NAVIGATION' ) . "\n" . '<!-- /wp:navigation -->'
		);

		$this->assertIsString( $permalink );
		$this->assertStringNotContainsString( $permalink, $html, 'The permalink of the secret post must not render.' );
		$this->assertStringNotContainsString( 'steadhand-secret-slug-7731', $html, 'The slug of the secret post must not render.' );
		$this->assertStringContainsString( 'CONTROL-IN-LINK-NAVIGATION', $html );
	}

	/**
	 * A navigation link bound to core/term-data with the id of a term in a taxonomy that is not publicly queryable would
	 * show that term's link, because the agent has the read capability. Omitting the link keeps the term out.
	 */
	public function test_a_navigation_link_bound_to_term_data_renders_no_link_to_a_term_of_a_private_taxonomy(): void {
		$this->require_block( 'core/navigation-link' );
		$this->require_binding_source( 'core/term-data' );
		$this->act_as_agent();
		register_taxonomy(
			self::PRIVATE_TAXONOMY,
			'post',
			array(
				'public'             => false,
				'publicly_queryable' => false,
			)
		);

		try {
			$term = self::factory()->term->create(
				array(
					'taxonomy' => self::PRIVATE_TAXONOMY,
					'name'     => 'SECRET-TERM-7731',
					'slug'     => 'steadhand-secret-term-7731',
				)
			);
			$link = get_term_link( $term, self::PRIVATE_TAXONOMY );
			$this->assertIsString( $link );

			$html = $this->rendered(
				'<!-- wp:navigation -->' . "\n" . '<!-- wp:navigation-link {"label":"TERM-LABEL-7731","kind":"taxonomy","type":"' . self::PRIVATE_TAXONOMY . '","id":' . $term . ',"metadata":{"bindings":{"url":{"source":"core/term-data","args":{"field":"link"}}}}} /-->' . "\n" . $this->paragraph( 'CONTROL-IN-TERM-NAVIGATION' ) . "\n" . '<!-- /wp:navigation -->'
			);
		} finally {
			unregister_taxonomy( self::PRIVATE_TAXONOMY );
		}

		$this->assertStringNotContainsString( $link, $html, 'The link of the term must not render.' );
		$this->assertStringNotContainsString( 'steadhand-secret-term-7731', $html, 'The slug of the term must not render.' );
		$this->assertStringContainsString( 'CONTROL-IN-TERM-NAVIGATION', $html );
	}

	/**
	 * Control: core/post-date reads core/post-data for the current post, and is not omitted. The source rule for
	 * navigation blocks must not reach it.
	 */
	public function test_an_ordinary_block_using_post_data_for_the_current_post_still_renders(): void {
		$this->require_block( 'core/post-date' );
		$this->act_as_agent();

		$html = $this->rendered(
			"<!-- wp:post-date /-->\n\n<!-- wp:paragraph -->\n<p>CONTROL-POST-DATE</p>\n<!-- /wp:paragraph -->"
		);

		$this->assertStringContainsString( 'wp-block-post-date', $html );
		$this->assertStringContainsString( '<time', $html );
		$this->assertStringContainsString( 'CONTROL-POST-DATE', $html );
	}


	/**
	 * A video block with the id of a video under a private post of the non-allowed type gets its width and height from
	 * that attachment's metadata, so those numbers must not render.
	 */
	public function test_a_video_block_with_the_id_of_a_secret_attachment_prints_no_dimensions(): void {
		$this->act_as_agent();
		$video = $this->plain( 'video/mp4', $this->secret_private_post(), array( 'post_title' => 'SECRET-VIDEO' ) );
		wp_update_attachment_metadata(
			$video,
			array(
				'width'  => 7171,
				'height' => 3131,
				'file'   => 'steadhand-secret-video.mp4',
			)
		);

		$html = $this->rendered(
			'<!-- wp:video {"id":' . $video . '} --><figure class="wp-block-video"><video controls src="https://example.org/steadhand-secret-video.mp4"></video></figure><!-- /wp:video -->' . "\n\n" . '<!-- wp:paragraph -->' . "\n" . '<p>CONTROL-SECRET-VIDEO</p>' . "\n" . '<!-- /wp:paragraph -->'
		);

		$this->assertStringNotContainsString( '7171', $html, 'The width must not render.' );
		$this->assertStringNotContainsString( '3131', $html, 'The height must not render.' );
		$this->assertStringContainsString( 'CONTROL-SECRET-VIDEO', $html );
	}

	/**
	 * Control: a video with the id of a readable attachment gets its dimensions, as core adds them.
	 */
	public function test_a_video_block_with_the_id_of_a_readable_attachment_gets_its_dimensions(): void {
		$this->act_as_agent();
		$video = $this->plain( 'video/mp4', 0, array( 'post_title' => 'Readable video' ) );
		wp_update_attachment_metadata(
			$video,
			array(
				'width'  => 6161,
				'height' => 4141,
				'file'   => 'steadhand-readable-video.mp4',
			)
		);

		$html = $this->rendered(
			'<!-- wp:video {"id":' . $video . '} --><figure class="wp-block-video"><video controls src="https://example.org/steadhand-readable-video.mp4"></video></figure><!-- /wp:video -->'
		);

		$this->assertStringContainsString( 'width="6161"', $html );
		$this->assertStringContainsString( 'height="4141"', $html );
	}

	/**
	 * Control: a video with no id renders as it is saved, and no id means no attachment to check.
	 */
	public function test_a_video_block_without_an_id_renders(): void {
		$this->act_as_agent();

		$html = $this->rendered(
			'<!-- wp:video --><figure class="wp-block-video"><video controls src="https://example.org/no-id-video.mp4"></video></figure><!-- /wp:video -->'
		);

		$this->assertStringContainsString( 'https://example.org/no-id-video.mp4', $html );
	}


	/**
	 * Both render guards, the one on pre_render_block and the one on render_block, are attached only for the render: the
	 * number of callbacks at PHP_INT_MAX on each hook is the same after a render as before it.
	 */
	public function test_both_render_guards_are_removed_after_a_render(): void {
		$this->act_as_agent();
		$before = array(
			$this->max_priority_callbacks( 'pre_render_block' ),
			$this->max_priority_callbacks( 'render_block' ),
		);

		$this->rendered( $this->paragraph( 'CONTROL-GUARDS-REMOVED' ) );

		$this->assertSame(
			$before,
			array(
				$this->max_priority_callbacks( 'pre_render_block' ),
				$this->max_priority_callbacks( 'render_block' ),
			),
			'The guards must be removed after the render.'
		);
	}

	/**
	 * Registers the private taxonomy the term tests use: not public, so Taxonomies::allowed() leaves it out.
	 */
	private function register_private_taxonomy(): void {
		register_taxonomy(
			self::PRIVATE_TAXONOMY,
			'post',
			array(
				'public'             => false,
				'publicly_queryable' => false,
			)
		);
	}

	/**
	 * Creates a term and assigns it to a new published post, so that tag clouds and category lists with hide-empty on
	 * still show it.
	 *
	 * @param string $taxonomy    Taxonomy name.
	 * @param string $name        Term name (a marker).
	 * @param string $description Term description (a marker).
	 */
	private function assigned_term( string $taxonomy, string $name, string $description ): int {
		$term = self::factory()->term->create(
			array(
				'taxonomy'    => $taxonomy,
				'name'        => $name,
				'description' => $description,
			)
		);
		wp_set_object_terms( $this->admin_post(), array( $term ), $taxonomy );

		return $term;
	}

	/**
	 * Registers the public post type the query tests use.
	 */
	private function register_public_type(): void {
		register_post_type(
			self::PUBLIC_TYPE,
			array(
				'public'   => true,
				'label'    => 'Steadhand public test',
				'supports' => array( 'title', 'editor' ),
			)
		);
	}

	/**
	 * A core/query block with a post title loop. The attributes are the query object, or null for a block with no
	 * query attribute at all.
	 *
	 * @param array<string, mixed>|null $query Query object, or null for no query attribute.
	 */
	private function query_loop( ?array $query ): string {
		$attributes = null === $query ? '' : ' ' . wp_json_encode( array( 'query' => $query ) );

		return '<!-- wp:query' . $attributes . ' --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->';
	}

	/**
	 * Counts the navigation menu posts of every status.
	 */
	private function navigation_post_count(): int {
		return count(
			get_posts(
				array(
					'post_type'   => 'wp_navigation',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);
	}

	/**
	 * A navigation block with a navigationMenuId attribute, pointing at a post of the non-allowed type, prints that
	 * post's blocks, because core copies the attribute into ref and checks only that the post is published.
	 */
	public function test_a_navigation_block_with_a_navigation_menu_id_of_a_secret_post_renders_nothing_of_it(): void {
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$secret = $this->admin_post(
			array(
				'post_type'    => self::SECRET_TYPE,
				'post_status'  => 'publish',
				'post_content' => $this->paragraph( 'SECRET-NAVMENUID-BODY-7731' ),
			)
		);

		$html = $this->rendered(
			'<!-- wp:navigation {"navigationMenuId":' . $secret . '} /-->' . "\n\n" . $this->paragraph( 'CONTROL-NAVMENUID-SECRET' )
		);

		$this->assertStringNotContainsString( 'SECRET-NAVMENUID-BODY-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAVMENUID-SECRET', $html );
	}

	/**
	 * A navigationMenuId that is a string is not a JSON integer, so the block is omitted, even when the string names a
	 * published navigation menu.
	 */
	public function test_a_navigation_menu_id_that_is_a_string_omits_the_block(): void {
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$menu = $this->admin_post(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'String menu',
				'post_content' => '<!-- wp:navigation-link {"label":"STRING-MENU-LINK-7731","url":"https://example.org/string-7731"} /-->',
			)
		);

		$html = $this->rendered(
			'<!-- wp:navigation {"navigationMenuId":"' . $menu . '"} /-->' . "\n\n" . $this->paragraph( 'CONTROL-NAVMENUID-STRING' )
		);

		$this->assertStringNotContainsString( 'STRING-MENU-LINK-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAVMENUID-STRING', $html );
	}

	/**
	 * A navigationMenuId that is an array is omitted, as is a ref that is a string.
	 */
	public function test_a_navigation_menu_id_that_is_an_array_or_a_ref_that_is_a_string_omits_the_block(): void {
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$menu = $this->admin_post(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Array menu',
				'post_content' => '<!-- wp:navigation-link {"label":"ARRAY-MENU-LINK-7731","url":"https://example.org/array-7731"} /-->',
			)
		);

		$html = $this->rendered(
			'<!-- wp:navigation {"navigationMenuId":[' . $menu . ']} /-->' . "\n\n"
			. '<!-- wp:navigation {"ref":"' . $menu . '"} /-->' . "\n\n"
			. $this->paragraph( 'CONTROL-NAVMENUID-ARRAY' )
		);

		$this->assertStringNotContainsString( 'ARRAY-MENU-LINK-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAVMENUID-ARRAY', $html );
	}

	/**
	 * Control: a navigationMenuId that names a published navigation menu still renders its links.
	 */
	public function test_a_navigation_menu_id_that_names_a_published_navigation_menu_renders_its_links(): void {
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$menu = $this->admin_post(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Published menu',
				'post_content' => '<!-- wp:navigation-link {"label":"NAVMENUID-CONTROL-LINK-7731","url":"https://example.org/control-7731"} /-->',
			)
		);

		$html = $this->rendered( '<!-- wp:navigation {"navigationMenuId":' . $menu . '} /-->' );

		$this->assertStringContainsString( 'NAVMENUID-CONTROL-LINK-7731', $html );
	}

	/**
	 * A draft navigation menu named by navigationMenuId renders nothing: core checks the status, and so does the guard.
	 */
	public function test_a_navigation_menu_id_that_names_a_draft_navigation_menu_renders_nothing(): void {
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$menu = $this->admin_post(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'draft',
				'post_title'   => 'Draft menu',
				'post_content' => '<!-- wp:navigation-link {"label":"DRAFT-MENU-LINK-7731","url":"https://example.org/draft-7731"} /-->',
			)
		);

		$html = $this->rendered( '<!-- wp:navigation {"navigationMenuId":' . $menu . '} /-->' . "\n\n" . $this->paragraph( 'CONTROL-NAVMENUID-DRAFT' ) );

		$this->assertStringNotContainsString( 'DRAFT-MENU-LINK-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAVMENUID-DRAFT', $html );
	}

	/**
	 * A navigation block with no menu, while a classic menu is assigned to a location, makes core create a published
	 * wp_navigation post from that menu (WP_Navigation_Fallback::get_fallback()). Rendering must create none.
	 */
	public function test_a_navigation_block_with_no_menu_creates_no_navigation_post_and_leaves_no_filter(): void {
		$this->require_block( 'core/navigation' );
		$menu = wp_create_nav_menu( 'Steadhand probe menu' );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'  => 'CLASSIC-MENU-LINK-7731',
				'menu-item-url'    => 'https://example.org/classic-7731',
				'menu-item-status' => 'publish',
				'menu-item-type'   => 'custom',
			)
		);
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );
		$this->act_as_agent();
		$this->assertSame( 0, $this->navigation_post_count(), 'The test starts with no navigation posts.' );

		$html = $this->rendered( "<!-- wp:navigation /-->\n\n" . $this->paragraph( 'CONTROL-NO-NAVIGATION-MENU' ) );

		$this->assertSame( 0, $this->navigation_post_count(), 'Rendering must not create a navigation post.' );
		$this->assertFalse( has_filter( 'wp_navigation_should_create_fallback' ), 'The guard must not stay attached.' );
		$this->assertStringContainsString( 'CONTROL-NO-NAVIGATION-MENU', $html );
	}

	/**
	 * Core's calendar block stores whether the site has published posts, when the option is missing. A published post
	 * means that a write would store a value, so the option must stay missing.
	 */
	public function test_a_calendar_block_writes_no_option(): void {
		$this->require_block( 'core/calendar' );
		// Core stores this option whenever a post is published (transition_post_status), so the post is created first and
		// the option cleared after it, leaving the render as the only thing that could write it.
		$post = $this->admin_post( array( 'post_content' => "<!-- wp:calendar /-->\n\n" . $this->paragraph( 'CONTROL-CALENDAR' ) ) );
		delete_option( 'wp_calendar_block_has_published_posts' );
		$this->act_as_agent();

		$html = $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];

		$this->assertSame( 'MISSING', get_option( 'wp_calendar_block_has_published_posts', 'MISSING' ), 'Rendering must not store the option.' );
		$this->assertStringContainsString( 'CONTROL-CALENDAR', $html );
	}

	/**
	 * A categories block that names a private taxonomy prints the names and descriptions of its terms.
	 */
	public function test_terms_query_on_a_private_taxonomy_renders_no_term_name_or_description(): void {
		$this->require_block( 'core/terms-query' );
		$this->require_block( 'core/term-template' );
		$this->act_as_agent();
		$this->register_private_taxonomy();
		$this->assigned_term( self::PRIVATE_TAXONOMY, 'SECRET-TERM-NAME-7731', 'SECRET-TERM-DESC-7731' );

		$html = $this->rendered(
			'<!-- wp:terms-query {"termQuery":{"perPage":10,"taxonomy":"' . self::PRIVATE_TAXONOMY . '","order":"asc","orderBy":"name","include":[],"hideEmpty":false,"showNested":false,"inherit":false}} --><div class="wp-block-terms-query"><!-- wp:term-template --><!-- wp:term-name /--><!-- wp:term-description /--><!-- /wp:term-template --></div><!-- /wp:terms-query -->'
			. "\n\n" . $this->paragraph( 'CONTROL-TERMS-QUERY-PRIVATE' )
		);

		$this->assertStringNotContainsString( 'SECRET-TERM-NAME-7731', $html );
		$this->assertStringNotContainsString( 'SECRET-TERM-DESC-7731', $html );
		$this->assertStringContainsString( 'CONTROL-TERMS-QUERY-PRIVATE', $html );
	}

	/**
	 * Post terms that name a private taxonomy print nothing of its terms. Core would already refuse a taxonomy that is
	 * not publicly queryable, so this uses a public taxonomy that is attached to no allowed post type.
	 */
	public function test_post_terms_on_a_taxonomy_attached_to_no_allowed_type_render_no_term(): void {
		$this->require_block( 'core/post-terms' );
		$this->act_as_agent();
		$taxonomy = 'steadhand_public_secret_tax';
		register_taxonomy( $taxonomy, self::SECRET_TYPE, array( 'public' => true ) );

		try {
			$term = self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'name'     => 'SECRET-POST-TERM-7731',
				)
			);
			$post = $this->admin_post(
				array(
					'post_content' => '<!-- wp:post-terms {"term":"' . $taxonomy . '"} /-->' . "\n\n" . $this->paragraph( 'CONTROL-POST-TERMS' ),
				)
			);
			wp_set_object_terms( $post, array( $term ), $taxonomy );

			$html = $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];
		} finally {
			unregister_taxonomy( $taxonomy );
		}

		$this->assertStringNotContainsString( 'SECRET-POST-TERM-7731', $html );
		$this->assertStringContainsString( 'CONTROL-POST-TERMS', $html );
	}

	/**
	 * Categories that name a private taxonomy print the names and descriptions of its terms.
	 */
	public function test_categories_on_a_private_taxonomy_render_no_term(): void {
		$this->require_block( 'core/categories' );
		$this->act_as_agent();
		$this->register_private_taxonomy();
		$this->assigned_term( self::PRIVATE_TAXONOMY, 'SECRET-LIST-NAME-7731', 'SECRET-LIST-DESC-7731' );

		$html = $this->rendered(
			'<!-- wp:categories {"taxonomy":"' . self::PRIVATE_TAXONOMY . '","showEmpty":true} /-->' . "\n\n" . $this->paragraph( 'CONTROL-CATEGORIES-PRIVATE' )
		);

		$this->assertStringNotContainsString( 'SECRET-LIST-NAME-7731', $html );
		$this->assertStringNotContainsString( 'SECRET-LIST-DESC-7731', $html );
		$this->assertStringContainsString( 'CONTROL-CATEGORIES-PRIVATE', $html );
	}

	/**
	 * A tag cloud that names a private taxonomy prints the names of its terms.
	 */
	public function test_tag_cloud_on_a_private_taxonomy_renders_no_term(): void {
		$this->require_block( 'core/tag-cloud' );
		$this->act_as_agent();
		$this->register_private_taxonomy();
		$this->assigned_term( self::PRIVATE_TAXONOMY, 'SECRET-CLOUD-NAME-7731', 'SECRET-CLOUD-DESC-7731' );

		$html = $this->rendered(
			'<!-- wp:tag-cloud {"taxonomy":"' . self::PRIVATE_TAXONOMY . '"} /-->' . "\n\n" . $this->paragraph( 'CONTROL-CLOUD-PRIVATE' )
		);

		$this->assertStringNotContainsString( 'SECRET-CLOUD-NAME-7731', $html );
		$this->assertStringContainsString( 'CONTROL-CLOUD-PRIVATE', $html );
	}

	/**
	 * Control: categories on the category taxonomy, which is allowed, still render a public term.
	 */
	public function test_categories_on_category_still_render_a_public_term(): void {
		$this->require_block( 'core/categories' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'PUBLIC-CATEGORY-7731', 'PUBLIC-CATEGORY-DESC-7731' );

		$html = $this->rendered( '<!-- wp:categories {"taxonomy":"category","showEmpty":true} /-->' );

		$this->assertStringContainsString( 'PUBLIC-CATEGORY-7731', $html );
	}

	/**
	 * Control: a tag cloud on the category taxonomy, which is allowed, still renders a public term.
	 */
	public function test_tag_cloud_on_category_still_renders_a_public_term(): void {
		$this->require_block( 'core/tag-cloud' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'PUBLIC-CLOUD-CATEGORY-7731', 'PUBLIC-CLOUD-CATEGORY-DESC-7731' );

		$html = $this->rendered( '<!-- wp:tag-cloud {"taxonomy":"category"} /-->' );

		$this->assertStringContainsString( 'PUBLIC-CLOUD-CATEGORY-7731', $html );
	}

	/**
	 * Control: with no taxonomy attribute, categories use the default, category, and it renders.
	 */
	public function test_categories_with_no_taxonomy_attribute_use_the_default_category(): void {
		$this->require_block( 'core/categories' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'DEFAULT-CATEGORY-7731', 'DEFAULT-CATEGORY-DESC-7731' );

		$html = $this->rendered( '<!-- wp:categories /-->' );

		$this->assertStringContainsString( 'DEFAULT-CATEGORY-7731', $html );
	}

	/**
	 * Control: with no termQuery attribute, a terms query uses the default, category, and it renders.
	 */
	public function test_terms_query_with_no_term_query_attribute_uses_the_default_category(): void {
		$this->require_block( 'core/terms-query' );
		$this->require_block( 'core/term-template' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'DEFAULT-QUERY-CATEGORY-7731', 'DEFAULT-QUERY-CATEGORY-DESC-7731' );

		$html = $this->rendered(
			'<!-- wp:terms-query --><div class="wp-block-terms-query"><!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template --></div><!-- /wp:terms-query -->'
		);

		$this->assertStringContainsString( 'DEFAULT-QUERY-CATEGORY-7731', $html );
	}

	/**
	 * A categories block whose taxonomy is an array or an integer is not a taxonomy name, so it is omitted.
	 */
	public function test_categories_with_a_taxonomy_that_is_not_a_string_render_nothing(): void {
		$this->require_block( 'core/categories' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'NONSTRING-CATEGORY-7731', 'NONSTRING-CATEGORY-DESC-7731' );

		$html = $this->rendered(
			'<!-- wp:categories {"taxonomy":["category"],"showEmpty":true} /-->' . "\n\n"
			. '<!-- wp:categories {"taxonomy":5,"showEmpty":true} /-->' . "\n\n"
			. $this->paragraph( 'CONTROL-NONSTRING-CATEGORIES' )
		);

		$this->assertStringNotContainsString( 'NONSTRING-CATEGORY-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NONSTRING-CATEGORIES', $html );
	}

	/**
	 * A terms-query whose taxonomy is an array, or whose termQuery has no taxonomy key, is omitted. Core would not
	 * restrict the second query, so the key must be present and a string.
	 */
	public function test_a_terms_query_with_a_taxonomy_that_is_not_a_string_renders_nothing(): void {
		$this->require_block( 'core/terms-query' );
		$this->require_block( 'core/term-template' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'NONSTRING-QUERY-7731', 'NONSTRING-QUERY-DESC-7731' );

		$html = $this->rendered(
			'<!-- wp:terms-query {"termQuery":{"perPage":10,"taxonomy":["category"],"order":"asc","orderBy":"name","include":[],"hideEmpty":false,"showNested":false,"inherit":false}} --><div class="wp-block-terms-query"><!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template --></div><!-- /wp:terms-query -->' . "\n\n"
			. '<!-- wp:terms-query {"termQuery":{"perPage":10,"order":"asc","orderBy":"name","include":[],"hideEmpty":false,"showNested":false,"inherit":false}} --><div class="wp-block-terms-query"><!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template --></div><!-- /wp:terms-query -->' . "\n\n"
			. $this->paragraph( 'CONTROL-NONSTRING-TERMS-QUERY' )
		);

		$this->assertStringNotContainsString( 'NONSTRING-QUERY-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NONSTRING-TERMS-QUERY', $html );
	}

	/**
	 * A terms-query with inherit set reads the taxonomy of the page's own query, so it is omitted.
	 */
	public function test_a_terms_query_with_inherit_renders_nothing(): void {
		$this->require_block( 'core/terms-query' );
		$this->require_block( 'core/term-template' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'INHERIT-CATEGORY-7731', 'INHERIT-CATEGORY-DESC-7731' );

		$html = $this->rendered(
			'<!-- wp:terms-query {"termQuery":{"perPage":10,"taxonomy":"category","order":"asc","orderBy":"name","include":[],"hideEmpty":false,"showNested":false,"inherit":true}} --><div class="wp-block-terms-query"><!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template --></div><!-- /wp:terms-query -->'
			. "\n\n" . $this->paragraph( 'CONTROL-TERMS-INHERIT' )
		);

		$this->assertStringNotContainsString( 'INHERIT-CATEGORY-7731', $html );
		$this->assertStringContainsString( 'CONTROL-TERMS-INHERIT', $html );
	}

	/**
	 * The term blocks that read a term's ID and taxonomy from context have no source for it outside a terms-query, so a
	 * stand-alone one renders nothing.
	 */
	public function test_a_term_name_outside_a_terms_query_renders_nothing(): void {
		$this->require_block( 'core/term-name' );
		$this->act_as_agent();

		$html = $this->rendered( "<!-- wp:term-name /-->\n\n" . $this->paragraph( 'CONTROL-STANDALONE-TERM' ) );

		$this->assertStringNotContainsString( 'wp-block-term-name', $html );
		$this->assertStringContainsString( 'CONTROL-STANDALONE-TERM', $html );
	}

	/**
	 * A query loop over a public post type that is not on the post type allowlist prints the titles of its posts.
	 */
	public function test_a_query_loop_over_a_type_off_the_allowlist_renders_no_title(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->register_public_type();
		$this->admin_post(
			array(
				'post_type'  => self::PUBLIC_TYPE,
				'post_title' => 'OFFLIST-QUERY-TITLE-7731',
			)
		);
		$this->act_as_agent();

		$html = $this->rendered(
			$this->query_loop(
				array(
					'postType' => self::PUBLIC_TYPE,
					'inherit'  => false,
					'perPage'  => 10,
				)
			) . "\n\n" . $this->paragraph( 'CONTROL-QUERY-OFFLIST' )
		);

		$this->assertStringNotContainsString( 'OFFLIST-QUERY-TITLE-7731', $html );
		$this->assertStringNotContainsString( 'wp-block-query', $html );
		$this->assertStringContainsString( 'CONTROL-QUERY-OFFLIST', $html );
	}

	/**
	 * A query with a postType that is an array is not a type name, so the block is omitted. Core would read it as "post".
	 */
	public function test_a_query_with_a_post_type_that_is_an_array_renders_nothing(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'ARRAY-TYPE-QUERY-TITLE-7731' ) );

		$html = $this->rendered(
			$this->query_loop(
				array(
					'postType' => array( 'post' ),
					'inherit'  => false,
					'perPage'  => 10,
				)
			) . "\n\n" . $this->paragraph( 'CONTROL-QUERY-ARRAY-TYPE' )
		);

		$this->assertStringNotContainsString( 'ARRAY-TYPE-QUERY-TITLE-7731', $html );
		$this->assertStringNotContainsString( 'wp-block-query', $html );
		$this->assertStringContainsString( 'CONTROL-QUERY-ARRAY-TYPE', $html );
	}

	/**
	 * A query with inherit set reads the page's own query, so it is omitted.
	 */
	public function test_a_query_with_inherit_renders_nothing(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();

		$html = $this->rendered(
			$this->query_loop(
				array(
					'postType' => 'post',
					'inherit'  => true,
					'perPage'  => 10,
				)
			) . "\n\n" . $this->paragraph( 'CONTROL-QUERY-INHERIT' )
		);

		$this->assertStringNotContainsString( 'wp-block-query', $html );
		$this->assertStringContainsString( 'CONTROL-QUERY-INHERIT', $html );
	}

	/**
	 * A query block with no query attribute has core's default, inherit true, so it is omitted.
	 */
	public function test_a_query_block_with_no_query_attribute_renders_nothing(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();

		$html = $this->rendered( $this->query_loop( null ) . "\n\n" . $this->paragraph( 'CONTROL-QUERY-NO-ATTRIBUTE' ) );

		$this->assertStringNotContainsString( 'wp-block-query', $html );
		$this->assertStringContainsString( 'CONTROL-QUERY-NO-ATTRIBUTE', $html );
	}


	/**
	 * A query that filters on a public taxonomy outside the allowlist would show which allowed posts carry one of its
	 * terms, so it is omitted. Without the guard, core lists only the tagged post, which is what the test checks for.
	 */
	public function test_a_query_that_filters_on_a_disallowed_public_taxonomy_renders_nothing(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->register_public_taxonomy();
		$tagged = $this->admin_post( array( 'post_title' => 'TAXQUERY-TAGGED-TITLE-7731' ) );
		$this->admin_post( array( 'post_title' => 'TAXQUERY-UNTAGGED-TITLE-7731' ) );
		$term = self::factory()->term->create(
			array(
				'taxonomy' => self::PUBLIC_TAXONOMY,
				'name'     => 'TAXQUERY-TERM-7731',
			)
		);
		wp_set_object_terms( $tagged, array( $term ), self::PUBLIC_TAXONOMY );
		$this->act_as_agent();

		$html = $this->rendered(
			$this->query_loop(
				array(
					'postType' => 'post',
					'inherit'  => false,
					'perPage'  => 10,
					'taxQuery' => array( self::PUBLIC_TAXONOMY => array( $term ) ),
				)
			) . "\n\n" . $this->paragraph( 'CONTROL-QUERY-PUBLIC-TAX' )
		);

		$this->assertStringNotContainsString( 'TAXQUERY-TAGGED-TITLE-7731', $html, 'The tagged post must not be listed.' );
		$this->assertStringNotContainsString( 'TAXQUERY-UNTAGGED-TITLE-7731', $html );
		$this->assertStringNotContainsString( 'wp-block-query', $html );
		$this->assertStringContainsString( 'CONTROL-QUERY-PUBLIC-TAX', $html );
	}

	/**
	 * Control: a query over post renders its published posts, so the guard does not touch an allowed query.
	 */
	public function test_a_query_loop_over_posts_still_renders_an_allowed_published_post(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'ALLOWED-QUERY-TITLE-7731' ) );

		$html = $this->rendered(
			$this->query_loop(
				array(
					'postType' => 'post',
					'inherit'  => false,
					'perPage'  => 10,
					'pages'    => 0,
					'offset'   => 0,
					'order'    => 'desc',
					'orderBy'  => 'date',
					'author'   => '',
					'search'   => '',
					'exclude'  => array(),
					'sticky'   => '',
					'taxQuery' => null,
					'parents'  => array(),
					'format'   => array(),
				)
			)
		);

		$this->assertStringContainsString( 'ALLOWED-QUERY-TITLE-7731', $html );
	}


	/**
	 * The post-comments form prints a "logged in as" line with a logout link and its nonce, on a post with comments open.
	 * The form itself must not print either: the block is omitted, so no comment form (class comment-form) renders.
	 */
	public function test_the_post_comments_form_prints_no_logout_link_or_nonce(): void {
		$this->require_block( 'core/post-comments-form' );
		$this->act_as_agent();

		$html = $this->rendered(
			'<!-- wp:post-comments-form /-->' . "\n\n" . $this->paragraph( 'CONTROL-COMMENT-FORM' ),
			array( 'comment_status' => 'open' )
		);

		$this->assertStringNotContainsString( 'class="comment-form', $html, 'The comment form must not render.' );
		$this->assertStringNotContainsString( 'action=logout', $html );
		$this->assertStringNotContainsString( '_wpnonce', $html );
		$this->assertStringContainsString( 'CONTROL-COMMENT-FORM', $html );
	}

	/**
	 * The comments block, not legacy, renders its inner blocks, and the comment form among them is omitted.
	 */
	public function test_the_comments_block_with_an_inner_comment_form_prints_no_logout_link_or_nonce(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/post-comments-form' );
		$this->act_as_agent();

		$html = $this->rendered(
			'<!-- wp:comments --><div class="wp-block-comments"><!-- wp:post-comments-form /--></div><!-- /wp:comments -->' . "\n\n" . $this->paragraph( 'CONTROL-COMMENTS-INNER' ),
			array( 'comment_status' => 'open' )
		);

		$this->assertStringNotContainsString( 'action=logout', $html );
		$this->assertStringNotContainsString( '_wpnonce', $html );
		$this->assertStringContainsString( 'CONTROL-COMMENTS-INNER', $html );
	}

	/**
	 * A render that throws inside a block callback still removes every guard, including the new ones.
	 */
	public function test_no_new_guard_is_left_attached_after_a_block_throws(): void {
		$this->act_as_agent();
		register_block_type(
			self::THROWING_BLOCK,
			array(
				'render_callback' => static function (): string {
					throw new \RuntimeException( 'PROBE-THROW-DETAIL' );
				},
			)
		);
		$hooks  = array( 'wp_navigation_should_create_fallback', 'comment_form_logged_in' );
		$before = array_merge(
			array(
				$this->max_priority_callbacks( 'pre_render_block' ),
				$this->max_priority_callbacks( 'render_block' ),
			),
			array_map( 'has_filter', $hooks )
		);
		$id     = $this->admin_post( array( 'post_content' => '<!-- wp:paragraph --><p>CONTROL-THROW</p><!-- /wp:paragraph --><!-- wp:' . self::THROWING_BLOCK . ' /-->' ) );

		$result = $this->tool_result( self::TOOL_NAME, array( 'id' => $id ) );

		$this->refusal_text( $result );
		$this->assertStringNotContainsString( 'PROBE-THROW-DETAIL', wp_json_encode( $result ) );
		$this->assertSame(
			$before,
			array_merge(
				array(
					$this->max_priority_callbacks( 'pre_render_block' ),
					$this->max_priority_callbacks( 'render_block' ),
				),
				array_map( 'has_filter', $hooks )
			),
			'Every guard must be removed after a render that throws.'
		);
	}


	/**
	 * Registers the public taxonomy that is attached only to the non-allowed type.
	 */
	private function register_public_taxonomy(): void {
		register_taxonomy( self::PUBLIC_TAXONOMY, self::SECRET_TYPE, array( 'public' => true ) );
	}

	/**
	 * Limits the post types Steadhand allows to the given ones, through the steadhand_allowed_post_types filter. The
	 * caller removes the returned callback in a finally block.
	 *
	 * @param string[] $types Post types to allow.
	 * @return callable The filter callback, for remove_filter().
	 */
	private function allow_only( array $types ): callable {
		$filter = static fn(): array => $types;
		add_filter( 'steadhand_allowed_post_types', $filter, PHP_INT_MAX );

		return $filter;
	}

	/**
	 * Adds an approved comment to a post.
	 *
	 * @param int    $post Post ID.
	 * @param string $text Comment text, a marker.
	 */
	private function approved_comment( int $post, string $text ): void {
		self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => $text,
				'comment_approved'     => '1',
				'comment_author'       => 'Probe Commenter',
				'comment_author_email' => 'probe-commenter@example.test',
			)
		);
	}

	/**
	 * Renders legacy comments markup in a published post with comments open, as an agent with unfiltered_html. The
	 * comments_template filter points at CommentFormTemplate.php, which calls comment_form(), and $withcomments is set,
	 * because a REST render is neither a single post nor a page. Without the guard, a comment form with its logout link
	 * and its unfiltered-HTML nonce would render, so the tests can fail for the right reason.
	 *
	 * @param string $markup Post content.
	 */
	private function legacy_comments_html( string $markup ): string {
		global $withcomments;
		$previous        = $withcomments;
		$withcomments    = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core's own switch for comments_template().
		$template_filter = static fn(): string => __DIR__ . '/CommentFormTemplate.php';
		add_filter( 'comments_template', $template_filter, PHP_INT_MAX );

		try {
			$post = $this->admin_post(
				array(
					'post_content'   => $markup,
					'comment_status' => 'open',
				)
			);
			$this->act_as_agent( array( 'unfiltered_html' => true ) );

			return $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];
		} finally {
			remove_filter( 'comments_template', $template_filter, PHP_INT_MAX );
			$withcomments = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the global set above.
		}
	}

	/**
	 * Asserts that legacy comments output carries no comment form, logout link or nonce.
	 *
	 * @param string $html Rendered HTML.
	 */
	private function assert_no_legacy_comment_form( string $html ): void {
		$this->assertStringNotContainsString( 'class="comment-form', $html, 'The comment form must not render.' );
		$this->assertStringNotContainsString( 'action=logout', $html );
		$this->assertStringNotContainsString( '_wpnonce', $html );
		$this->assertStringNotContainsString( '_wp_unfiltered_html_comment', $html );
	}

	/**
	 * Legacy core/comments runs the theme's comments.php, which prints the comment form, with a logout link and, for a
	 * user with unfiltered_html, an unfiltered-HTML nonce. The block is omitted, so none of that renders.
	 */
	public function test_legacy_comments_render_no_comment_form_logout_link_or_nonce(): void {
		$this->require_block( 'core/comments' );

		$html = $this->legacy_comments_html( '<!-- wp:comments {"legacy":true} /-->' . "\n\n" . $this->paragraph( 'CONTROL-LEGACY-COMMENTS' ) );

		$this->assert_no_legacy_comment_form( $html );
		$this->assertStringContainsString( 'CONTROL-LEGACY-COMMENTS', $html );
	}

	/**
	 * The deprecated core/post-comments block runs the same theme template, so it is omitted too.
	 */
	public function test_the_deprecated_post_comments_block_renders_no_comment_form(): void {
		$this->require_block( 'core/post-comments' );

		$html = $this->legacy_comments_html( '<!-- wp:post-comments /-->' . "\n\n" . $this->paragraph( 'CONTROL-DEPRECATED-COMMENTS' ) );

		$this->assert_no_legacy_comment_form( $html );
		$this->assertStringContainsString( 'CONTROL-DEPRECATED-COMMENTS', $html );
	}

	/**
	 * Second layer: any other caller of comment_form() during a render gets its logout link emptied by the
	 * comment_form_logged_in guard. The shortcode prints the form, so the test also proves that the form rendered.
	 */
	public function test_a_comment_form_printed_by_a_shortcode_during_a_render_has_no_logout_link(): void {
		add_shortcode(
			'steadhand_probe_comment_form',
			static function (): string {
				ob_start();
				comment_form( array(), get_the_ID() );

				return (string) ob_get_clean();
			}
		);

		try {
			$this->act_as_agent();
			$post = $this->admin_post(
				array(
					'post_content'   => '[steadhand_probe_comment_form]' . "\n\n" . $this->paragraph( 'CONTROL-SHORTCODE-FORM' ),
					'comment_status' => 'open',
				)
			);
			$html = $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];
		} finally {
			remove_shortcode( 'steadhand_probe_comment_form' );
		}

		$this->assertStringContainsString( 'class="comment-form', $html, 'The form must render, or the test proves nothing.' );
		$this->assertStringNotContainsString( 'action=logout', $html );
		$this->assertStringNotContainsString( '_wpnonce', $html );
		$this->assertStringContainsString( 'CONTROL-SHORTCODE-FORM', $html );
	}

	/**
	 * Core's latest-comments block lists approved comments of every post type. A comment on a post the agent may not
	 * read shows the post's title and the comment text, so neither renders. A comment on an allowed post still does.
	 */
	public function test_latest_comments_renders_no_comment_on_a_post_of_a_disallowed_type(): void {
		$this->require_block( 'core/latest-comments' );
		$this->act_as_agent();
		$secret = $this->admin_post(
			array(
				'post_type'  => self::SECRET_TYPE,
				'post_title' => 'SECRET-COMMENT-POST-7731',
			)
		);
		$this->approved_comment( $secret, 'SECRET-COMMENT-TEXT-7731' );
		$allowed = $this->admin_post( array( 'post_title' => 'ALLOWED-COMMENT-POST-7731' ) );
		$this->approved_comment( $allowed, 'ALLOWED-COMMENT-TEXT-7731' );

		$html = $this->rendered( '<!-- wp:latest-comments /-->' . "\n\n" . $this->paragraph( 'CONTROL-LATEST-COMMENTS' ) );

		$this->assertStringNotContainsString( 'SECRET-COMMENT-POST-7731', $html );
		$this->assertStringNotContainsString( 'SECRET-COMMENT-TEXT-7731', $html );
		$this->assertStringContainsString( 'ALLOWED-COMMENT-TEXT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-LATEST-COMMENTS', $html );
	}

	/**
	 * With post removed from the allowlist, a standalone post template (no query block, so the post type is the default),
	 * latest posts and archives list no post. The target is a page, the one type that is still allowed.
	 */
	public function test_post_template_latest_posts_and_archives_render_no_post_when_post_is_not_allowed(): void {
		$this->require_block( 'core/post-template' );
		$this->require_block( 'core/latest-posts' );
		$this->require_block( 'core/archives' );
		$this->admin_post( array( 'post_title' => 'DISALLOWED-POST-MARKER-7731' ) );
		// A sticky post: WP_Query adds published sticky posts to the home query even when its post__in matches nothing.
		$sticky = $this->admin_post( array( 'post_title' => 'STICKY-POST-MARKER-7731' ) );
		stick_post( $sticky );
		$this->act_as_agent();
		$filter = $this->allow_only( array( 'page' ) );

		try {
			$html = $this->rendered(
				"<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->\n\n<!-- wp:latest-posts /-->\n\n<!-- wp:archives /-->\n\n" . $this->paragraph( 'CONTROL-POST-REMOVED' ),
				array( 'post_type' => 'page' )
			);
		} finally {
			remove_filter( 'steadhand_allowed_post_types', $filter, PHP_INT_MAX );
			unstick_post( $sticky );
		}

		$this->assertStringNotContainsString( 'DISALLOWED-POST-MARKER-7731', $html );
		$this->assertStringNotContainsString( 'STICKY-POST-MARKER-7731', $html, 'A sticky post of a removed type must not be listed.' );
		$this->assertStringNotContainsString( 'wp-block-archives', $html );
		$this->assertStringContainsString( 'CONTROL-POST-REMOVED', $html );
	}

	/**
	 * Control: with the default allowlist, the same blocks still list the published post and the archive.
	 */
	public function test_post_template_latest_posts_archives_and_page_list_still_render_with_the_defaults(): void {
		$this->require_block( 'core/post-template' );
		$this->require_block( 'core/latest-posts' );
		$this->require_block( 'core/archives' );
		$this->require_block( 'core/page-list' );
		$this->admin_post( array( 'post_title' => 'DEFAULT-POST-CONTROL-7731' ) );
		$this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'DEFAULT-PAGE-CONTROL-7731',
			)
		);
		$this->act_as_agent();

		$html = $this->rendered(
			"<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->\n\n<!-- wp:latest-posts /-->\n\n<!-- wp:archives /-->\n\n<!-- wp:page-list /-->"
		);

		$this->assertStringContainsString( 'DEFAULT-POST-CONTROL-7731', $html );
		$this->assertStringContainsString( 'wp-block-archives', $html );
		$this->assertStringContainsString( 'DEFAULT-PAGE-CONTROL-7731', $html );
	}

	/**
	 * With page removed from the allowlist, a page list renders no page, and neither does a navigation block with no menu,
	 * which would fall back to a page list. The target is a post, the type that is still allowed.
	 */
	public function test_page_list_and_a_navigation_with_no_menu_render_no_page_when_page_is_not_allowed(): void {
		$this->require_block( 'core/page-list' );
		$this->require_block( 'core/navigation' );
		$this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'DISALLOWED-PAGE-MARKER-7731',
			)
		);
		$this->act_as_agent();
		$filter = $this->allow_only( array( 'post' ) );

		try {
			$html = $this->rendered( "<!-- wp:page-list /-->\n\n<!-- wp:navigation /-->\n\n" . $this->paragraph( 'CONTROL-PAGE-REMOVED' ) );
		} finally {
			remove_filter( 'steadhand_allowed_post_types', $filter, PHP_INT_MAX );
		}

		$this->assertStringNotContainsString( 'DISALLOWED-PAGE-MARKER-7731', $html );
		$this->assertStringContainsString( 'CONTROL-PAGE-REMOVED', $html );
	}

	/**
	 * Core's navigation renders its children directly. A terms block on a private taxonomy and a query over a disallowed
	 * type, both nested in it, render nothing, because only the render_block layer can drop them there.
	 */
	public function test_disallowed_term_and_query_blocks_nested_in_navigation_render_nothing(): void {
		$this->require_block( 'core/navigation' );
		$this->require_block( 'core/categories' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->register_private_taxonomy();
		$this->assigned_term( self::PRIVATE_TAXONOMY, 'NESTED-TERM-NAME-7731', 'NESTED-TERM-DESC-7731' );
		$this->admin_post(
			array(
				'post_type'  => self::SECRET_TYPE,
				'post_title' => 'NESTED-SECRET-TITLE-7731',
			)
		);

		$html = $this->rendered(
			'<!-- wp:navigation -->' . "\n"
			. '<!-- wp:categories {"taxonomy":"' . self::PRIVATE_TAXONOMY . '","showEmpty":true} /-->' . "\n"
			. $this->query_loop(
				array(
					'postType' => self::SECRET_TYPE,
					'inherit'  => false,
					'perPage'  => 10,
				)
			) . "\n"
			. '<!-- /wp:navigation -->' . "\n\n"
			. $this->paragraph( 'CONTROL-NESTED-NAVIGATION' )
		);

		$this->assertStringNotContainsString( 'NESTED-TERM-NAME-7731', $html );
		$this->assertStringNotContainsString( 'NESTED-SECRET-TITLE-7731', $html );
		$this->assertStringNotContainsString( 'wp-block-query', $html );
		$this->assertStringContainsString( 'CONTROL-NESTED-NAVIGATION', $html );
	}

	/**
	 * A valid ref does not make a navigationMenuId that names a post of another type acceptable: the block is omitted.
	 */
	public function test_a_valid_ref_with_a_navigation_menu_id_of_a_secret_post_renders_no_secret_content(): void {
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$menu   = $this->admin_post(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Valid menu',
				'post_content' => '<!-- wp:navigation-link {"label":"REF-VALID-LINK-7731","url":"https://example.org/ref-7731"} /-->',
			)
		);
		$secret = $this->admin_post(
			array(
				'post_type'    => self::SECRET_TYPE,
				'post_status'  => 'publish',
				'post_content' => $this->paragraph( 'SECRET-PAIR-BODY-7731' ),
			)
		);

		$html = $this->rendered(
			'<!-- wp:navigation {"ref":' . $menu . ',"navigationMenuId":' . $secret . '} /-->' . "\n\n" . $this->paragraph( 'CONTROL-PAIR-NAVIGATION' )
		);

		$this->assertStringNotContainsString( 'SECRET-PAIR-BODY-7731', $html );
		$this->assertStringContainsString( 'CONTROL-PAIR-NAVIGATION', $html );
	}

	/**
	 * A calendar nested in a navigation block (which renders its children directly) leaves the option missing as it was.
	 */
	public function test_a_calendar_nested_in_navigation_writes_no_option(): void {
		$this->require_block( 'core/navigation' );
		$this->require_block( 'core/calendar' );
		// Publishing a post stores the option (transition_post_status), so the option is cleared after the post exists.
		$post = $this->admin_post(
			array(
				'post_content' => '<!-- wp:navigation --><!-- wp:calendar /--><!-- /wp:navigation -->' . "\n\n" . $this->paragraph( 'CONTROL-NESTED-CALENDAR' ),
			)
		);
		delete_option( 'wp_calendar_block_has_published_posts' );
		$this->act_as_agent();

		$html = $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];

		$this->assertSame( 'MISSING', get_option( 'wp_calendar_block_has_published_posts', 'MISSING' ), 'Rendering must not store the option.' );
		$this->assertStringContainsString( 'CONTROL-NESTED-CALENDAR', $html );
	}

	/**
	 * A calendar nested in a widget group, with the option missing, leaves it missing.
	 */
	public function test_a_calendar_nested_in_a_widget_group_writes_no_option(): void {
		$this->require_block( 'core/widget-group' );
		$this->require_block( 'core/calendar' );
		$post = $this->admin_post(
			array(
				'post_content' => '<!-- wp:widget-group --><!-- wp:calendar /--><!-- /wp:widget-group -->' . "\n\n" . $this->paragraph( 'CONTROL-NESTED-GROUP-MISSING' ),
			)
		);
		delete_option( 'wp_calendar_block_has_published_posts' );
		$this->act_as_agent();

		$html = $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];

		$this->assertSame( 'MISSING', get_option( 'wp_calendar_block_has_published_posts', 'MISSING' ), 'Rendering must not store the option.' );
		$this->assertStringContainsString( 'CONTROL-NESTED-GROUP-MISSING', $html );
	}

	/**
	 * Block markup for a navigation block that holds one item with the given attributes, and a paragraph that must render,
	 * so an empty render cannot pass by accident.
	 *
	 * @param string               $block Block name, e.g. core/navigation-link.
	 * @param array<string, mixed> $attrs Block attributes.
	 */
	private function navigation_with_item( string $block, array $attrs ): string {
		return '<!-- wp:navigation -->' . "\n" . '<!-- wp:' . substr( $block, strlen( 'core/' ) ) . ' ' . wp_json_encode( $attrs ) . ' /-->' . "\n" . $this->paragraph( 'CONTROL-NAV-ITEM' ) . "\n" . '<!-- /wp:navigation -->';
	}

	/**
	 * A post ID that is not in the database: a post created and then deleted.
	 */
	private function missing_post_id(): int {
		$id = $this->admin_post();
		wp_delete_post( $id, true );

		return $id;
	}

	/**
	 * A navigation link to a published post of the non-allowed type is omitted: core would show the link only because the
	 * post is published, so the label would tell the agent that such a post exists.
	 */
	public function test_a_navigation_link_to_a_published_post_the_agent_cannot_read_renders_no_label(): void {
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$secret = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);

		$html = $this->rendered(
			$this->navigation_with_item(
				'core/navigation-link',
				array(
					'label' => 'NAV-SECRET-LABEL-7731',
					'kind'  => 'post-type',
					'type'  => self::SECRET_TYPE,
					'id'    => $secret,
				)
			)
		);

		$this->assertStringNotContainsString( 'NAV-SECRET-LABEL-7731', $html, 'The link to a post the agent cannot read must not render.' );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $html );
	}

	/**
	 * A navigation link to a published post the agent can read renders its label: the rule removes only what the agent
	 * could not read.
	 */
	public function test_a_navigation_link_to_a_published_post_the_agent_can_read_renders_its_label(): void {
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$post = $this->admin_post(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);

		$html = $this->rendered(
			$this->navigation_with_item(
				'core/navigation-link',
				array(
					'label' => 'NAV-ALLOWED-LABEL-7731',
					'kind'  => 'post-type',
					'type'  => 'post',
					'id'    => $post,
				)
			)
		);

		$this->assertStringContainsString( 'NAV-ALLOWED-LABEL-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $html );
	}

	/**
	 * A link to a post that exists but the agent cannot read renders exactly what a link to a post that does not exist
	 * renders. The two must not differ, or the output would show whether the ID exists.
	 */
	public function test_a_navigation_link_to_an_unreadable_post_renders_the_same_as_a_missing_one(): void {
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$secret  = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);
		$missing = $this->missing_post_id();

		$attrs = static fn( int $id ): array => array(
			'label' => 'NAV-PROBE-LABEL-7731',
			'kind'  => 'post-type',
			'type'  => 'post',
			'id'    => $id,
		);

		$with_secret = $this->rendered( $this->navigation_with_item( 'core/navigation-link', $attrs( $secret ) ) );
		$with_gone   = $this->rendered( $this->navigation_with_item( 'core/navigation-link', $attrs( $missing ) ) );

		$this->assertStringNotContainsString( 'NAV-PROBE-LABEL-7731', $with_secret );
		$this->assertStringNotContainsString( 'NAV-PROBE-LABEL-7731', $with_gone );
		// Core numbers each navigation block on the page (modal-14, aria-label " 14"), so those numbers are left out.
		$without_numbers = static fn( string $html ): string => (string) preg_replace( array( '/modal-\d+/', '/aria-label=" \d+"/' ), array( 'modal-N', 'aria-label=" N"' ), $html );
		$this->assertSame( $without_numbers( $with_gone ), $without_numbers( $with_secret ), 'An unreadable post and a missing post must give the same output.' );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $with_secret );
	}

	/**
	 * With type page and no kind, core applies the same check, so a link to an unreadable post is omitted.
	 */
	public function test_a_navigation_link_of_type_page_with_no_kind_to_an_unreadable_post_renders_no_label(): void {
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$secret = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);

		$html = $this->rendered(
			$this->navigation_with_item(
				'core/navigation-link',
				array(
					'label' => 'NAV-PAGE-TYPE-LABEL-7731',
					'type'  => 'page',
					'id'    => $secret,
				)
			)
		);

		$this->assertStringNotContainsString( 'NAV-PAGE-TYPE-LABEL-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $html );
	}

	/**
	 * A navigation submenu to a published post the agent cannot read is omitted.
	 */
	public function test_a_navigation_submenu_to_a_published_post_the_agent_cannot_read_renders_no_label(): void {
		$this->require_block( 'core/navigation-submenu' );
		$this->act_as_agent();
		$secret = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);

		$html = $this->rendered(
			$this->navigation_with_item(
				'core/navigation-submenu',
				array(
					'label' => 'SUBMENU-SECRET-LABEL-7731',
					'kind'  => 'post-type',
					'type'  => self::SECRET_TYPE,
					'id'    => $secret,
				)
			)
		);

		$this->assertStringNotContainsString( 'SUBMENU-SECRET-LABEL-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $html );
	}

	/**
	 * A navigation submenu to a published page the agent can read renders its label.
	 */
	public function test_a_navigation_submenu_to_a_published_page_the_agent_can_read_renders_its_label(): void {
		$this->require_block( 'core/navigation-submenu' );
		$this->act_as_agent();
		$page = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);

		$html = $this->rendered(
			$this->navigation_with_item(
				'core/navigation-submenu',
				array(
					'label' => 'SUBMENU-ALLOWED-LABEL-7731',
					'kind'  => 'post-type',
					'type'  => 'page',
					'id'    => $page,
				)
			)
		);

		$this->assertStringContainsString( 'SUBMENU-ALLOWED-LABEL-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $html );
	}

	/**
	 * A navigation link with no id (a custom URL) is not a post reference, so it renders as before.
	 */
	public function test_a_navigation_link_with_no_id_renders_its_label(): void {
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();

		$html = $this->rendered(
			$this->navigation_with_item(
				'core/navigation-link',
				array(
					'label' => 'CUSTOM-URL-LABEL-7731',
					'url'   => 'https://example.org/custom-7731',
				)
			)
		);

		$this->assertStringContainsString( 'CUSTOM-URL-LABEL-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $html );
	}

	/**
	 * Block markup for a post navigation link with the given attributes, followed by a paragraph that must render.
	 *
	 * @param array<string, mixed> $attrs Block attributes, besides the type, which is always previous.
	 */
	private function post_navigation_markup( array $attrs ): string {
		// Core's default type is next, and the fixture neighbour is older, so the block names the previous post. showTitle
		// prints the neighbour's title, which the tests look for.
		$json = ' ' . wp_json_encode(
			array_merge(
				array(
					'type'      => 'previous',
					'showTitle' => true,
				),
				$attrs
			)
		);

		return '<!-- wp:post-navigation-link' . $json . ' /-->' . "\n\n" . $this->paragraph( 'CONTROL-POST-NAVIGATION' );
	}

	/**
	 * Renders a post beside a published neighbour dated before it. Core's post navigation link prints nothing without a
	 * previous post, so the neighbour is what makes a rendered link visible. When a taxonomy and term are given, both posts
	 * carry the term, so the neighbour is one that shares it. Returns the HTML.
	 *
	 * @param string      $content  Post content.
	 * @param string|null $taxonomy Taxonomy the neighbour and the post share a term in, or null for no term.
	 * @param int         $term     Term ID, when a taxonomy is given.
	 */
	private function rendered_beside_neighbour( string $content, ?string $taxonomy = null, int $term = 0 ): string {
		$neighbour = $this->admin_post(
			array(
				'post_title' => 'PREV-NEIGHBOUR-TITLE-7731',
				'post_date'  => '2020-01-01 00:00:00',
			)
		);
		$post      = $this->admin_post( array( 'post_content' => $content ) );
		if ( null !== $taxonomy ) {
			wp_set_object_terms( $neighbour, array( $term ), $taxonomy );
			wp_set_object_terms( $post, array( $term ), $taxonomy );
		}
		// Core's post navigation link prints nothing unless the main query is a single post, as on a page view.
		$this->go_to( get_permalink( $post ) );

		return $this->output( self::TOOL_NAME, array( 'id' => $post ) )['html'];
	}

	/**
	 * A post navigation link that names a taxonomy outside the allowlist shows the neighbouring posts that share a term in
	 * that taxonomy, so it is omitted. The wrapper class is absent.
	 */
	public function test_a_post_navigation_link_with_a_taxonomy_outside_the_allowlist_renders_nothing(): void {
		$this->require_block( 'core/post-navigation-link' );
		$this->act_as_agent();
		$this->register_private_taxonomy();

		try {
			$term = self::factory()->term->create( array( 'taxonomy' => self::PRIVATE_TAXONOMY ) );
			$html = $this->rendered_beside_neighbour( $this->post_navigation_markup( array( 'taxonomy' => self::PRIVATE_TAXONOMY ) ), self::PRIVATE_TAXONOMY, $term );
		} finally {
			unregister_taxonomy( self::PRIVATE_TAXONOMY );
		}

		$this->assertStringNotContainsString( 'PREV-NEIGHBOUR-TITLE-7731', $html, 'The neighbour that shares the term must not render.' );
		$this->assertStringNotContainsString( 'wp-block-post-navigation-link', $html );
		$this->assertStringContainsString( 'CONTROL-POST-NAVIGATION', $html );
	}

	/**
	 * A post navigation link with the category taxonomy, which is on the allowlist, is not omitted.
	 */
	public function test_a_post_navigation_link_with_the_category_taxonomy_renders(): void {
		$this->require_block( 'core/post-navigation-link' );
		$this->act_as_agent();

		$term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$html = $this->rendered_beside_neighbour( $this->post_navigation_markup( array( 'taxonomy' => 'category' ) ), 'category', $term );

		$this->assertStringContainsString( 'PREV-NEIGHBOUR-TITLE-7731', $html, 'The neighbour sharing the category must render.' );
		$this->assertStringContainsString( 'wp-block-post-navigation-link', $html );
		$this->assertStringContainsString( 'CONTROL-POST-NAVIGATION', $html );
	}

	/**
	 * A post navigation link with no taxonomy is unchanged, so it is not omitted.
	 */
	public function test_a_post_navigation_link_with_no_taxonomy_renders(): void {
		$this->require_block( 'core/post-navigation-link' );
		$this->act_as_agent();

		$html = $this->rendered_beside_neighbour( $this->post_navigation_markup( array() ) );

		$this->assertStringContainsString( 'PREV-NEIGHBOUR-TITLE-7731', $html, 'The previous post must render.' );
		$this->assertStringContainsString( 'wp-block-post-navigation-link', $html );
		$this->assertStringContainsString( 'CONTROL-POST-NAVIGATION', $html );
	}

	/**
	 * A post navigation link whose taxonomy is an array is not a taxonomy name, so it is omitted.
	 */
	public function test_a_post_navigation_link_with_a_taxonomy_that_is_an_array_renders_nothing(): void {
		$this->require_block( 'core/post-navigation-link' );
		$this->act_as_agent();

		$html = $this->rendered( $this->post_navigation_markup( array( 'taxonomy' => array( 'category' ) ) ) );

		$this->assertStringNotContainsString( 'wp-block-post-navigation-link', $html );
		$this->assertStringContainsString( 'CONTROL-POST-NAVIGATION', $html );
	}

	/**
	 * Renders a query loop as the agent and records the posts_per_page of every WP_Query that runs during the render.
	 *
	 * @param string $content Post content.
	 * @return array{html: string, per_page: array<int, mixed>}
	 */
	private function rendered_recording_per_page( string $content ): array {
		$per_page = array();
		$record   = static function ( \WP_Query $query ) use ( &$per_page ): void {
			$per_page[] = $query->get( 'posts_per_page' );
		};

		add_action( 'pre_get_posts', $record );
		try {
			$html = $this->rendered( $content );
		} finally {
			remove_action( 'pre_get_posts', $record );
		}

		return array(
			'html'     => $html,
			'per_page' => $per_page,
		);
	}

	/**
	 * A query loop with a perPage far above the cap runs its query with the cap, not the requested count.
	 */
	public function test_a_query_loop_with_a_per_page_above_the_cap_runs_with_the_cap(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'CAP-QUERY-TITLE-7731' ) );

		$result = $this->rendered_recording_per_page(
			$this->query_loop(
				array(
					'postType' => 'post',
					'inherit'  => false,
					'perPage'  => 100000,
				)
			) . "\n\n" . $this->paragraph( 'CONTROL-QUERY-CAP' )
		);

		$this->assertContains( 100, $result['per_page'], 'The query must run with the cap.' );
		$this->assertNotContains( 100000, $result['per_page'], 'The requested count must not reach the query.' );
		$this->assertStringContainsString( 'CONTROL-QUERY-CAP', $result['html'] );
	}

	/**
	 * A perPage within the cap is kept as it is.
	 */
	public function test_a_query_loop_with_a_per_page_within_the_cap_keeps_it(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'SMALL-QUERY-TITLE-7731' ) );

		$result = $this->rendered_recording_per_page(
			$this->query_loop(
				array(
					'postType' => 'post',
					'inherit'  => false,
					'perPage'  => 5,
				)
			) . "\n\n" . $this->paragraph( 'CONTROL-QUERY-SMALL' )
		);

		$this->assertContains( 5, $result['per_page'], 'A perPage within the cap must reach the query unchanged.' );
		$this->assertStringContainsString( 'SMALL-QUERY-TITLE-7731', $result['html'] );
		$this->assertStringContainsString( 'CONTROL-QUERY-SMALL', $result['html'] );
	}

	/**
	 * Registers the probe block that counts its own renders, and resets the count.
	 */
	private function register_counter_block(): void {
		self::$counter_renders = 0;
		register_block_type(
			self::COUNTER_BLOCK,
			array(
				'render_callback' => static function (): string {
					++self::$counter_renders;

					return 'COUNTER-BLOCK-OUTPUT';
				},
			)
		);
	}

	/**
	 * A widget group holding a navigation submenu that names a post, with a nested navigation (a float id link) inside it.
	 *
	 * @param int $id Post ID the submenu names.
	 */
	private function submenu_with_inner_navigation( int $id ): string {
		return '<!-- wp:widget-group --><!-- wp:navigation-submenu ' . wp_json_encode(
			array(
				'label' => 'SUB',
				'kind'  => 'post-type',
				'type'  => 'post',
				'id'    => $id,
			)
		) . ' --><!-- wp:navigation --><!-- wp:navigation-link {"label":"INNER","kind":"post-type","id":1.5} /--><!-- /wp:navigation --><!-- /wp:navigation-submenu --><!-- /wp:widget-group -->' . "\n\n" . $this->paragraph( 'CONTROL-SUBMENU-INNER' );
	}

	/**
	 * Renders a post and returns the HTML and the number of doing_it_wrong_run actions that fired during the render.
	 *
	 * @param string $content Post content.
	 * @return array{html: string, incorrect: int}
	 */
	private function rendered_counting_incorrect_usage( string $content ): array {
		$count  = 0;
		$record = static function () use ( &$count ): void {
			++$count;
		};

		add_action( 'doing_it_wrong_run', $record );
		try {
			$html = $this->rendered( $content );
		} finally {
			remove_action( 'doing_it_wrong_run', $record );
		}

		return array(
			'html'      => $html,
			'incorrect' => $count,
		);
	}

	/**
	 * A submenu to a published post of a type the agent cannot read, with a nested navigation inside it, runs no more code
	 * than a submenu to a missing post: the same number of incorrect-usage notices fires in both cases, and the output
	 * matches. The submenu is omitted before core's render code runs, so the nested link never reaches core's code.
	 */
	public function test_a_submenu_with_an_inner_navigation_runs_the_same_for_an_unreadable_post_and_a_missing_one(): void {
		$this->require_block( 'core/navigation-submenu' );
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$secret  = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);
		$missing = $this->missing_post_id();

		$with_secret = $this->rendered_counting_incorrect_usage( $this->submenu_with_inner_navigation( $secret ) );
		$with_gone   = $this->rendered_counting_incorrect_usage( $this->submenu_with_inner_navigation( $missing ) );

		$this->assertSame( $with_gone['incorrect'], $with_secret['incorrect'], 'An unreadable post and a missing post must fire the same incorrect-usage notices.' );
		$this->assertSame( $with_gone['html'], $with_secret['html'], 'An unreadable post and a missing post must give the same output.' );
		$this->assertStringContainsString( 'CONTROL-SUBMENU-INNER', $with_secret['html'] );
	}

	/**
	 * A nested navigation link with a float id that names an unreadable post is omitted: its label does not render, and its
	 * sibling does. Core's navigation block primes the post cache for every child's id before the children render, and it
	 * reports a float id as incorrect usage. That notice fires here whatever Steadhand omits, because the navigation block
	 * itself is not omitted, so the test declares it with setExpectedIncorrectUsage(). If core stops reporting it, this test
	 * fails and the declaration goes.
	 */
	public function test_a_nested_navigation_link_with_a_float_id_of_an_unreadable_post_renders_no_label(): void {
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$secret = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);

		$this->setExpectedIncorrectUsage( '_get_non_cached_ids' );
		$html = $this->rendered(
			'<!-- wp:navigation -->' . "\n" . '<!-- wp:navigation-link ' . wp_json_encode(
				array(
					'label' => 'NAV-NESTED-FLOAT-7731',
					'kind'  => 'post-type',
					'type'  => 'post',
					'id'    => $secret + 0.7,
				)
			) . ' /-->' . "\n" . $this->paragraph( 'CONTROL-NAV-ITEM' ) . "\n" . '<!-- /wp:navigation -->'
		);

		$this->assertStringNotContainsString( 'NAV-NESTED-FLOAT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $html );
	}

	/**
	 * A counting block inside a submenu that names an unreadable post never renders, and neither does one under a
	 * submenu that names a missing post. Its count is zero in both cases. A submenu to a readable page renders it, which
	 * is the control that shows the counter works. The count there is not pinned: core renders a submenu's children more
	 * than once in one request.
	 */
	public function test_a_block_inside_a_submenu_to_an_unreadable_or_missing_post_runs_no_render(): void {
		$this->require_block( 'core/navigation-submenu' );
		$this->register_counter_block();
		$this->act_as_agent();
		$secret  = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);
		$missing = $this->missing_post_id();
		$page    = $this->admin_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$content = static fn( int $id ): string => '<!-- wp:widget-group --><!-- wp:navigation-submenu ' . wp_json_encode(
			array(
				'label' => 'SUB',
				'kind'  => 'post-type',
				'type'  => 'page',
				'id'    => $id,
			)
		) . ' --><!-- wp:steadhand/probe-counter /--><!-- /wp:navigation-submenu --><!-- /wp:widget-group -->';

		$this->output( self::TOOL_NAME, array( 'id' => $this->admin_post( array( 'post_content' => $content( $secret ) ) ) ) );
		$unreadable            = self::$counter_renders;
		self::$counter_renders = 0;
		$this->output( self::TOOL_NAME, array( 'id' => $this->admin_post( array( 'post_content' => $content( $missing ) ) ) ) );
		$gone                  = self::$counter_renders;
		self::$counter_renders = 0;
		$this->output( self::TOOL_NAME, array( 'id' => $this->admin_post( array( 'post_content' => $content( $page ) ) ) ) );
		$readable = self::$counter_renders;

		$this->assertSame( 0, $unreadable, 'A block under a submenu to an unreadable post must not render.' );
		$this->assertSame( 0, $gone, 'A block under a submenu to a missing post must not render.' );
		$this->assertGreaterThan( 0, $readable, 'Control: a block under a submenu to a readable page renders.' );
	}

	/**
	 * The core/latest-posts block with postsToShow of -1, nested in core/navigation or core/widget-group, runs no unbounded query:
	 * every query recorded during the render, for the post type post, has a count other than -1 and no nopaging, and the
	 * block's posts are absent.
	 */
	public function test_a_latest_posts_block_with_an_unbounded_count_nested_in_a_wrapper_runs_no_unbounded_query(): void {
		$this->require_block( 'core/latest-posts' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'NESTED-LATEST-TITLE-7731' ) );

		foreach ( array( 'navigation', 'widget-group' ) as $wrapper ) {
			$queries = array();
			$record  = static function ( \WP_Query $query ) use ( &$queries ): void {
				$queries[] = array(
					'post_type'      => $query->get( 'post_type' ),
					'posts_per_page' => $query->get( 'posts_per_page' ),
					'nopaging'       => $query->get( 'nopaging' ),
				);
			};

			add_action( 'pre_get_posts', $record );
			try {
				$html = $this->rendered(
					'<!-- wp:' . $wrapper . ' --><!-- wp:latest-posts {"postsToShow":-1} /--><!-- /wp:' . $wrapper . ' -->' . "\n\n" . $this->paragraph( 'CONTROL-NESTED-LATEST' )
				);
			} finally {
				remove_action( 'pre_get_posts', $record );
			}

			// Unbounded: a count of -1, or nopaging with no positive count. Core's navigation block runs its own queries during
			// the render, and one of them sets nopaging with a positive count or none, so only a query with no bound is refused.
			foreach ( $queries as $query ) {
				$count     = $query['posts_per_page'];
				$unbounded = -1 === $count || ( ! empty( $query['nopaging'] ) && ( ! is_numeric( $count ) || $count < 1 ) );
				$this->assertFalse( $unbounded, "A $wrapper wrapper must not run an unbounded query." );
			}
			$this->assertStringNotContainsString( 'NESTED-LATEST-TITLE-7731', $html, "A latest-posts block with -1 inside $wrapper must render nothing of its posts." );
			$this->assertStringContainsString( 'CONTROL-NESTED-LATEST', $html );
		}
	}

	/**
	 * The render_callback of every registered block type is the same object after a render as before it, including a
	 * render that throws. The render wrapper is removed on every exit path.
	 */
	public function test_every_render_callback_is_restored_after_a_render_and_after_a_throw(): void {
		$this->act_as_agent();
		$this->register_counter_block();
		register_block_type(
			self::THROWING_BLOCK,
			array(
				'render_callback' => static function (): string {
					throw new \RuntimeException( 'PROBE-RESTORE-THROW' );
				},
			)
		);
		$before = $this->render_callbacks();

		$this->rendered( '<!-- wp:navigation --><!-- wp:latest-posts /--><!-- /wp:navigation -->' . "\n\n" . $this->paragraph( 'CONTROL-RESTORE' ) );
		$this->assertSame( $before, $this->render_callbacks(), 'Every render_callback must be restored after a render.' );

		$this->tool_result( self::TOOL_NAME, array( 'id' => $this->admin_post( array( 'post_content' => '<!-- wp:' . self::THROWING_BLOCK . ' /-->' ) ) ) );
		$this->assertSame( $before, $this->render_callbacks(), 'Every render_callback must be restored after a render that throws.' );
	}

	/**
	 * The render_callback of every registered block type, keyed by block name.
	 *
	 * @return array<string, mixed>
	 */
	private function render_callbacks(): array {
		$callbacks = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			$callbacks[ $name ] = $type->render_callback;
		}

		return $callbacks;
	}

	/**
	 * Registers the probe binding source, which counts its value callbacks and returns a marker URL.
	 */
	private function register_probe_binding(): void {
		self::$binding_calls = 0;
		register_block_bindings_source(
			self::BINDING_SOURCE,
			array(
				'label'              => 'Steadhand probe',
				'get_value_callback' => static function (): string {
					++self::$binding_calls;

					return 'PROBE-BOUND-URL-7731';
				},
			)
		);
	}

	/**
	 * A navigation link bound to core/post-data, nested in a widget group, whose id names a post. With an id of a post
	 * whose post type has since been unregistered, core's binding callback reports incorrect usage in map_meta_cap. With a
	 * missing id it reports nothing. Steadhand's binding guard keeps core from calling the source at all, so both give the
	 * same notices (none) and the same output.
	 */
	public function test_a_navigation_link_bound_to_post_data_gives_the_same_notices_for_an_orphaned_type_and_a_missing_id(): void {
		$this->require_block( 'core/widget-group' );
		$this->require_block( 'core/navigation-link' );
		$this->require_binding_source( 'core/post-data' );
		wp_set_current_user( $this->admin_id() );
		// The post is made of the ordinary type, then moved to a type that is not registered, which is the state the
		// binding sees: a post whose type no longer exists.
		$orphan = $this->admin_post( array( 'post_status' => 'publish' ) );
		set_post_type( $orphan, self::ORPHAN_TYPE );
		$missing = $this->missing_post_id();
		$this->act_as_agent();

		$link = fn( int $id ): string => '<!-- wp:widget-group --><!-- wp:navigation-link ' . wp_json_encode(
			array(
				'label'    => 'ORPHAN-LINK-7731',
				'kind'     => 'post-type',
				'type'     => 'post',
				'id'       => $id,
				'metadata' => array(
					'bindings' => array(
						'url' => array(
							'source' => 'core/post-data',
							'args'   => array( 'field' => 'link' ),
						),
					),
				),
			)
		) . ' /--><!-- /wp:widget-group -->' . "\n\n" . $this->paragraph( 'CONTROL-ORPHAN-LINK' );

		$with_orphan = $this->rendered_counting_incorrect_usage( $link( $orphan ) );
		$with_gone   = $this->rendered_counting_incorrect_usage( $link( $missing ) );

		$this->assertSame( 0, $with_orphan['incorrect'], 'A binding on an orphaned post type must report no incorrect usage.' );
		$this->assertSame( 0, $with_gone['incorrect'], 'A binding on a missing id must report no incorrect usage.' );
		$this->assertSame( $with_gone['html'], $with_orphan['html'], 'An orphaned post type and a missing id must give the same output.' );
		$this->assertStringContainsString( 'CONTROL-ORPHAN-LINK', $with_orphan['html'] );
	}

	/**
	 * A probe binding on the url of a navigation link nested in a widget group is never evaluated, for a readable post and
	 * for an unreadable one. The readable link still renders its label: the control shows the link itself is not dropped.
	 */
	public function test_a_probe_binding_on_a_nested_navigation_link_is_not_evaluated_for_a_readable_or_unreadable_id(): void {
		$this->require_block( 'core/widget-group' );
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$this->register_probe_binding();
		$readable = $this->admin_post(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);
		$secret   = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);

		$link = fn( int $id, string $label ): string => '<!-- wp:widget-group --><!-- wp:navigation-link ' . wp_json_encode(
			array(
				'label'    => $label,
				'kind'     => 'post-type',
				'type'     => 'post',
				'id'       => $id,
				'metadata' => array(
					'bindings' => array(
						'url' => array( 'source' => self::BINDING_SOURCE ),
					),
				),
			)
		) . ' /--><!-- /wp:widget-group -->' . "\n\n" . $this->paragraph( 'CONTROL-PROBE-NESTED' );

		$readable_html = $this->rendered( $link( $readable, 'PROBE-READABLE-7731' ) );
		$this->assertSame( 0, self::$binding_calls, 'The probe source must not be called for a readable id.' );
		$this->assertStringContainsString( 'PROBE-READABLE-7731', $readable_html );

		$secret_html = $this->rendered( $link( $secret, 'PROBE-SECRET-7731' ) );
		$this->assertSame( 0, self::$binding_calls, 'The probe source must not be called for an unreadable id.' );
		$this->assertStringNotContainsString( 'PROBE-SECRET-7731', $secret_html );
		$this->assertStringNotContainsString( 'PROBE-BOUND-URL-7731', $readable_html . $secret_html );
	}

	/**
	 * Documents the cost of the binding guard: a navigation link at the top level, inside core/navigation and not omitted,
	 * renders its stored url, and the probe source's value is not applied. The probe source is not called either.
	 */
	public function test_a_bound_navigation_link_renders_its_stored_url_because_bindings_on_navigation_items_are_not_applied(): void {
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$this->register_probe_binding();

		$html = $this->rendered(
			'<!-- wp:navigation --><!-- wp:navigation-link ' . wp_json_encode(
				array(
					'label'    => 'PROBE-TOP-LABEL-7731',
					'url'      => 'https://example.org/stored-7731',
					'metadata' => array(
						'bindings' => array(
							'url' => array( 'source' => self::BINDING_SOURCE ),
						),
					),
				)
			) . ' /--><!-- /wp:navigation -->' . "\n\n" . $this->paragraph( 'CONTROL-PROBE-TOP' )
		);

		$this->assertSame( 0, self::$binding_calls, 'The probe source must not be called for a navigation item.' );
		$this->assertStringContainsString( 'PROBE-TOP-LABEL-7731', $html );
		$this->assertStringContainsString( 'https://example.org/stored-7731', $html, 'The stored url must render.' );
		$this->assertStringNotContainsString( 'PROBE-BOUND-URL-7731', $html );
	}

	/**
	 * A query loop with perPage 0 runs with the site's posts_per_page setting, as the front end does, not with the cap.
	 */
	public function test_a_query_loop_with_a_per_page_of_zero_runs_with_the_site_setting(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'ZERO-QUERY-TITLE-7731' ) );
		$previous = get_option( 'posts_per_page' );
		update_option( 'posts_per_page', 7 );

		try {
			$result = $this->rendered_recording_per_page(
				$this->query_loop(
					array(
						'postType' => 'post',
						'inherit'  => false,
						'perPage'  => 0,
					)
				) . "\n\n" . $this->paragraph( 'CONTROL-QUERY-ZERO' )
			);
		} finally {
			update_option( 'posts_per_page', $previous );
		}

		$this->assertContains( 7, $result['per_page'], 'A perPage of 0 must run with the site setting.' );
		$this->assertNotContains( 0, $result['per_page'], 'A perPage of 0 must not reach the query.' );
		$this->assertStringContainsString( 'CONTROL-QUERY-ZERO', $result['html'] );
	}

	/**
	 * A latest-posts block with postsToShow of -1 or 100000 is omitted, because core passes the count straight to
	 * posts_per_page. The title of an allowed post stays out, and a control paragraph in the same post still renders.
	 *
	 * @param string $posts_to_show Attribute value as JSON, e.g. -1.
	 */
	private function latest_posts_with_count_is_omitted( string $posts_to_show ): void {
		$this->require_block( 'core/latest-posts' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'LATEST-COUNT-TITLE-7731' ) );

		$html = $this->rendered( '<!-- wp:latest-posts {"postsToShow":' . $posts_to_show . '} /-->' . "\n\n" . $this->paragraph( 'CONTROL-LATEST-COUNT' ) );

		$this->assertStringNotContainsString( 'LATEST-COUNT-TITLE-7731', $html, "postsToShow $posts_to_show must omit the block." );
		$this->assertStringNotContainsString( 'wp-block-latest-posts', $html );
		$this->assertStringContainsString( 'CONTROL-LATEST-COUNT', $html );
	}

	/**
	 * A postsToShow of -1 would load every post, so the block is omitted.
	 */
	public function test_a_latest_posts_block_with_a_posts_to_show_of_minus_one_renders_nothing(): void {
		$this->latest_posts_with_count_is_omitted( '-1' );
	}

	/**
	 * A postsToShow above the cap is omitted.
	 */
	public function test_a_latest_posts_block_with_a_posts_to_show_of_one_hundred_thousand_renders_nothing(): void {
		$this->latest_posts_with_count_is_omitted( '100000' );
	}

	/**
	 * A postsToShow within the cap renders its posts.
	 */
	public function test_a_latest_posts_block_with_a_posts_to_show_of_three_renders_its_posts(): void {
		$this->require_block( 'core/latest-posts' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'LATEST-SMALL-TITLE-7731' ) );

		$html = $this->rendered( '<!-- wp:latest-posts {"postsToShow":3} /-->' . "\n\n" . $this->paragraph( 'CONTROL-LATEST-SMALL' ) );

		$this->assertStringContainsString( 'LATEST-SMALL-TITLE-7731', $html );
		$this->assertStringContainsString( 'CONTROL-LATEST-SMALL', $html );
	}

	/**
	 * A navigation link whose id is a numeric string, or a float with the post's ID as its whole part, names the same
	 * unreadable post. Core reads both as that ID, so both are omitted like the integer form.
	 */
	public function test_a_navigation_link_with_a_numeric_string_or_float_id_of_an_unreadable_post_renders_no_label(): void {
		$this->require_block( 'core/navigation-link' );
		$this->act_as_agent();
		$secret = $this->admin_post(
			array(
				'post_type'   => self::SECRET_TYPE,
				'post_status' => 'publish',
			)
		);

		$as_string = $this->rendered(
			$this->navigation_with_item(
				'core/navigation-link',
				array(
					'label' => 'NAV-STRING-ID-7731',
					'kind'  => 'post-type',
					'type'  => 'post',
					'id'    => (string) $secret,
				)
			)
		);
		// Top level, not inside core/navigation: pre_render_block omits the link before core's render code can call get_post()
		// with a float, which core reports as incorrect usage.
		$as_float = $this->rendered(
			'<!-- wp:navigation-link ' . wp_json_encode(
				array(
					'label' => 'NAV-FLOAT-ID-7731',
					'kind'  => 'post-type',
					'type'  => 'post',
					'id'    => $secret + 0.7,
				)
			) . ' /-->' . "\n\n" . $this->paragraph( 'CONTROL-NAV-ITEM' )
		);

		$this->assertStringNotContainsString( 'NAV-STRING-ID-7731', $as_string, 'A numeric string id of an unreadable post must omit the link.' );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $as_string );
		$this->assertStringNotContainsString( 'NAV-FLOAT-ID-7731', $as_float, 'A float id of an unreadable post must omit the link.' );
		$this->assertStringContainsString( 'CONTROL-NAV-ITEM', $as_float );
	}

	/**
	 * The clamp for each value a query can carry, checked on the method directly. A count that is absent, below 1 or not
	 * numeric runs with the site's posts_per_page setting, as WP_Query would use it. The chosen count is then capped: a
	 * value from 1 to 100 is kept as an integer, and anything else (above the cap, or a site setting below 1 or above
	 * the cap) becomes 100. nopaging is cleared.
	 */
	public function test_the_query_cap_keeps_one_to_one_hundred_and_caps_every_other_value(): void {
		$method = new \ReflectionMethod( \Steadhand\Abilities\GetRendered::class, 'query_loop_query_vars' );

		$previous = get_option( 'posts_per_page' );
		update_option( 'posts_per_page', 7 );
		try {
			// A count of 0, a negative number, a non-numeric value or no value runs with the site's setting (7 here).
			$cases = array(
				array( 0, 7 ),
				array( -1, 7 ),
				array( 0.5, 7 ),
				array( 'abc', 7 ),
				array( 'NaN', 7 ),
				array( 100000, 100 ),
				array( 100.5, 100 ),
				array( 1, 1 ),
				array( '5', 5 ),
				array( 100, 100 ),
			);
			foreach ( $cases as [ $input, $expected ] ) {
				$result = $method->invoke( null, array( 'posts_per_page' => $input ) );
				$this->assertSame( $expected, $result['posts_per_page'], 'posts_per_page ' . (string) $input . ' must become ' . $expected . '.' );
			}

			$absent = $method->invoke( null, array( 'post_type' => 'post' ) );
			$this->assertSame( 7, $absent['posts_per_page'], 'A query with no posts_per_page runs with the site setting.' );

			// The site setting itself goes through the same cap: below 1 or above 100 becomes 100.
			update_option( 'posts_per_page', -1 );
			$this->assertSame( 100, $method->invoke( null, array() )['posts_per_page'], 'A site setting of -1 must become 100.' );
			$this->assertSame( 100, $method->invoke( null, array( 'posts_per_page' => -1 ) )['posts_per_page'], 'A count of -1 with a site setting of -1 must become 100.' );
			update_option( 'posts_per_page', 500 );
			$this->assertSame( 100, $method->invoke( null, array() )['posts_per_page'], 'A site setting of 500 must become 100.' );
		} finally {
			update_option( 'posts_per_page', $previous );
		}

		$paged = $method->invoke(
			null,
			array(
				'posts_per_page' => 5,
				'nopaging'       => true,
			)
		);
		$this->assertFalse( $paged['nopaging'], 'nopaging must be cleared.' );
	}

	/**
	 * The inner markup of a query loop block that lists posts of the given type, with its inner blocks in the post template.
	 *
	 * @param string $children  Inner markup of the post template.
	 * @param string $post_type Post type the query reads.
	 */
	private function loop_of( string $children, string $post_type = 'post' ): string {
		return '<!-- wp:query ' . wp_json_encode(
			array(
				'query' => array(
					'postType' => $post_type,
					'inherit'  => false,
				),
			)
		) . ' --><div class="wp-block-query"><!-- wp:post-template -->' . $children . '<!-- /wp:post-template --></div><!-- /wp:query -->';
	}

	/**
	 * The markup of the counter block, which counts its renders in self::$counter_renders.
	 */
	private function counter_marker(): string {
		return '<!-- wp:' . self::COUNTER_BLOCK . ' /-->';
	}

	/**
	 * A query loop nested in a query loop runs its inner post template for no post: the inner counter never renders, the
	 * outer loop's own post still renders, and a counter in a single loop renders (the control).
	 */
	public function test_a_query_loop_nested_in_a_query_loop_runs_no_inner_post_template(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->register_counter_block();
		$this->admin_post( array( 'post_title' => 'NESTED-OUTER-TITLE-7731' ) );
		$inner = $this->loop_of( '<!-- wp:post-title /-->' . $this->counter_marker() );

		$html          = $this->rendered( $this->loop_of( '<!-- wp:post-title /-->' . $inner ) . "\n\n" . $this->paragraph( 'CONTROL-NESTED-LOOPS' ) );
		$inner_renders = self::$counter_renders;

		self::$counter_renders = 0;
		$this->rendered( $this->loop_of( $this->counter_marker() ) );
		$single_renders = self::$counter_renders;

		$this->assertSame( 0, $inner_renders, 'The inner post template of a loop nested in a loop must not run.' );
		$this->assertGreaterThan( 0, $single_renders, 'Control: a counter in a single loop renders.' );
		$this->assertStringContainsString( 'NESTED-OUTER-TITLE-7731', $html );
		$this->assertStringContainsString( 'CONTROL-NESTED-LOOPS', $html );
	}

	/**
	 * A query loop over posts whose post content holds a query loop: the inner loop runs for no post, and the rest of that
	 * post's content still renders. The host post is listed by the outer loop too, so without the rule its inner loop runs.
	 */
	public function test_a_loop_nested_in_the_content_of_a_listed_post_runs_no_inner_post_template(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->require_block( 'core/post-content' );
		$this->act_as_agent();
		$this->register_counter_block();
		$this->admin_post(
			array(
				'post_title'   => 'CONTENT-HOST-TITLE-7731',
				'post_content' => $this->paragraph( 'A-BEFORE-7731' ) . $this->loop_of( '<!-- wp:post-title /-->' . $this->counter_marker() ) . $this->paragraph( 'A-AFTER-7731' ),
			)
		);

		$html          = $this->rendered( $this->loop_of( '<!-- wp:post-title /--><!-- wp:post-content /-->' ) );
		$inner_renders = self::$counter_renders;

		self::$counter_renders = 0;
		$this->rendered( $this->loop_of( $this->counter_marker() ) );
		$single_renders = self::$counter_renders;

		$this->assertSame( 0, $inner_renders, 'A loop in the content of a post shown by a loop must not run.' );
		$this->assertGreaterThan( 0, $single_renders, 'Control: a counter in a single loop renders.' );
		$this->assertStringContainsString( 'CONTENT-HOST-TITLE-7731', $html );
		$this->assertStringContainsString( 'A-BEFORE-7731', $html );
		$this->assertStringContainsString( 'A-AFTER-7731', $html );
	}

	/**
	 * A core/latest-posts block inside a post template renders no post. The outer loop lists pages, so its own title still
	 * renders. A top-level latest-posts block (the control) lists the post.
	 */
	public function test_latest_posts_nested_in_a_post_template_renders_no_post(): void {
		$this->require_block( 'core/latest-posts' );
		$this->act_as_agent();
		$this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'OUTER-PAGE-TITLE-7731',
			)
		);
		$this->admin_post( array( 'post_title' => 'LATEST-INNER-TITLE-7731' ) );

		$html = $this->rendered( $this->loop_of( '<!-- wp:post-title /--><!-- wp:latest-posts /-->', 'page' ) . "\n\n" . $this->paragraph( 'CONTROL-LATEST-NESTED' ) );

		$control = $this->rendered( '<!-- wp:latest-posts /-->' . "\n\n" . $this->paragraph( 'CONTROL-LATEST-TOP' ) );

		$this->assertStringNotContainsString( 'LATEST-INNER-TITLE-7731', $html, 'A latest-posts block nested in a post template must render no post.' );
		$this->assertStringContainsString( 'OUTER-PAGE-TITLE-7731', $html );
		$this->assertStringContainsString( 'CONTROL-LATEST-NESTED', $html );
		$this->assertStringContainsString( 'LATEST-INNER-TITLE-7731', $control, 'Control: a top-level latest-posts block lists the post.' );
	}

	/**
	 * A term template inside a terms query runs a query loop for each term: the inner post template never runs, while the
	 * term name still renders.
	 */
	public function test_a_query_loop_inside_a_term_template_runs_no_inner_post_template(): void {
		$this->require_block( 'core/terms-query' );
		$this->require_block( 'core/term-template' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->register_counter_block();
		self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'TERM-OUTER-NAME-7731',
			)
		);
		$this->admin_post( array( 'post_title' => 'TERM-INNER-TITLE-7731' ) );
		$terms = '<!-- wp:terms-query {"termQuery":{"perPage":10,"taxonomy":"category","order":"asc","orderBy":"name","include":[],"hideEmpty":false,"showNested":false,"inherit":false}} --><div class="wp-block-terms-query"><!-- wp:term-template --><!-- wp:term-name /-->' . $this->loop_of( '<!-- wp:post-title /-->' . $this->counter_marker() ) . '<!-- /wp:term-template --></div><!-- /wp:terms-query -->';

		$term_type     = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/term-template' );
		$skip_before   = (bool) $term_type->skip_inner_blocks;
		$html          = $this->rendered( $terms . "\n\n" . $this->paragraph( 'CONTROL-TERMS-LOOP' ) );
		$skip_after    = (bool) $term_type->skip_inner_blocks;
		$inner_renders = self::$counter_renders;

		$this->assertSame( 0, $inner_renders, 'A query loop inside a term template must not run.' );
		$this->assertSame( $skip_before, $skip_after, 'The skip_inner_blocks flag of the term template must be restored after a render.' );
		$this->assertStringNotContainsString( 'TERM-INNER-TITLE-7731', $html );
		$this->assertStringContainsString( 'TERM-OUTER-NAME-7731', $html );
		$this->assertStringContainsString( 'CONTROL-TERMS-LOOP', $html );
	}

	/**
	 * A query loop placed inside a comment template runs for no comment: the inner counter never renders. The comment
	 * text still renders, and the comment template's own content is the control.
	 */
	public function test_a_query_loop_inside_a_comment_template_runs_no_inner_post_template(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/comment-template' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->register_counter_block();
		$this->admin_post( array( 'post_title' => 'COMMENT-INNER-TITLE-7731' ) );
		$host = $this->admin_post(
			array(
				'comment_status' => 'open',
				'post_content'   => '<!-- wp:comments --><div class="wp-block-comments"><!-- wp:comment-template --><!-- wp:comment-content /-->' . $this->loop_of( '<!-- wp:post-title /-->' . $this->counter_marker() ) . '<!-- /wp:comment-template --></div><!-- /wp:comments -->' . "\n\n" . $this->paragraph( 'CONTROL-COMMENT-LOOP' ),
			)
		);
		$this->approved_comment( $host, 'COMMENT-OUTER-TEXT-7731' );

		$html          = $this->output( self::TOOL_NAME, array( 'id' => $host ) )['html'];
		$inner_renders = self::$counter_renders;

		$this->assertSame( 0, $inner_renders, 'A query loop inside a comment template must not run.' );
		$this->assertStringNotContainsString( 'COMMENT-INNER-TITLE-7731', $html );
		$this->assertStringContainsString( 'COMMENT-OUTER-TEXT-7731', $html, 'Control: the comment still renders.' );
		$this->assertStringContainsString( 'CONTROL-COMMENT-LOOP', $html );
	}

	/**
	 * A synced pattern that holds a query loop, placed in a query loop's post template with core/block: the pattern's loop
	 * never runs there. The same pattern at the top level (the control) runs its loop.
	 */
	public function test_a_synced_pattern_with_a_query_loop_runs_no_loop_inside_a_post_template(): void {
		$this->require_block( 'core/block' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->register_counter_block();
		$this->admin_post( array( 'post_title' => 'PATTERN-INNER-TITLE-7731' ) );
		$pattern = $this->admin_post(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Steadhand probe pattern',
				'post_content' => $this->loop_of( '<!-- wp:post-title /-->' . $this->counter_marker() ),
			)
		);

		$html          = $this->rendered( $this->loop_of( $this->paragraph( 'PATTERN-OUTER-TEXT-7731' ) . '<!-- wp:block {"ref":' . $pattern . '} /-->' ) . "\n\n" . $this->paragraph( 'CONTROL-PATTERN' ) );
		$inner_renders = self::$counter_renders;

		self::$counter_renders = 0;
		$this->rendered( '<!-- wp:block {"ref":' . $pattern . '} /-->' );
		$top_renders = self::$counter_renders;

		$this->assertSame( 0, $inner_renders, 'A synced pattern with a query loop, inside a post template, must not run the loop.' );
		$this->assertGreaterThan( 0, $top_renders, 'Control: the pattern at the top level runs its loop.' );
		$this->assertStringContainsString( 'PATTERN-OUTER-TEXT-7731', $html );
		$this->assertStringContainsString( 'CONTROL-PATTERN', $html );
	}

	/**
	 * Two query loops side by side are siblings, not nested: each one renders the post.
	 */
	public function test_two_query_loops_side_by_side_both_render(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'SIBLING-TITLE-7731' ) );

		$html = $this->rendered( $this->loop_of( '<!-- wp:post-title /-->' ) . $this->loop_of( '<!-- wp:post-title /-->' ) . "\n\n" . $this->paragraph( 'CONTROL-SIBLINGS' ) );

		$this->assertGreaterThanOrEqual( 2, substr_count( $html, 'SIBLING-TITLE-7731' ), 'Both sibling loops must render the post.' );
		$this->assertStringContainsString( 'CONTROL-SIBLINGS', $html );
	}

	/**
	 * A query loop whose post template holds the title and the content renders both, for posts that hold no loop.
	 */
	public function test_a_query_loop_renders_the_title_and_content_of_each_post(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->require_block( 'core/post-content' );
		$this->act_as_agent();
		$this->admin_post(
			array(
				'post_title'   => 'PLAIN-LOOP-TITLE-7731',
				'post_content' => $this->paragraph( 'PLAIN-LOOP-BODY-7731' ),
			)
		);

		$html = $this->rendered( $this->loop_of( '<!-- wp:post-title /--><!-- wp:post-content /-->' ) );

		$this->assertStringContainsString( 'PLAIN-LOOP-TITLE-7731', $html );
		$this->assertStringContainsString( 'PLAIN-LOOP-BODY-7731', $html );
	}

	/**
	 * A top-level core/comments block with a comment template still renders the comment text.
	 */
	public function test_a_top_level_comments_block_still_renders_its_comments(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/comment-template' );
		$this->act_as_agent();
		$host = $this->admin_post(
			array(
				'comment_status' => 'open',
				'post_content'   => '<!-- wp:comments --><div class="wp-block-comments"><!-- wp:comment-template --><!-- wp:comment-content /--><!-- /wp:comment-template --></div><!-- /wp:comments -->',
			)
		);
		$this->approved_comment( $host, 'TOP-COMMENT-TEXT-7731' );

		$html = $this->output( self::TOOL_NAME, array( 'id' => $host ) )['html'];

		$this->assertStringContainsString( 'TOP-COMMENT-TEXT-7731', $html );
	}

	/**
	 * After a render in which a loop block's child throws, a later render runs a top-level loop normally. This shows only
	 * that a later render works. It cannot show that the count went back down, because the count is a local of render()
	 * and every render starts at 0. The check inside one render is test_a_loop_that_throws_is_undone_for_a_later_loop_in_the_same_render.
	 */
	public function test_a_later_render_after_a_loop_block_throws_runs_a_top_level_loop(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		register_block_type(
			self::THROWING_BLOCK,
			array(
				'render_callback' => static function (): string {
					throw new \RuntimeException( 'LOOP-THROW-DETAIL' );
				},
			)
		);
		$this->admin_post( array( 'post_title' => 'AFTER-THROW-TITLE-7731' ) );
		$throwing = $this->admin_post( array( 'post_content' => $this->loop_of( '<!-- wp:' . self::THROWING_BLOCK . ' /-->' ) ) );

		$result = $this->tool_result( self::TOOL_NAME, array( 'id' => $throwing ) );
		$this->refusal_text( $result );
		$this->assertStringNotContainsString( 'LOOP-THROW-DETAIL', wp_json_encode( $result ) );

		$html = $this->rendered( $this->loop_of( '<!-- wp:post-title /-->' ) . "\n\n" . $this->paragraph( 'CONTROL-AFTER-THROW' ) );

		$this->assertStringContainsString( 'AFTER-THROW-TITLE-7731', $html, 'A render after a loop throws must run a top-level loop.' );
		$this->assertStringContainsString( 'CONTROL-AFTER-THROW', $html );
	}

	/**
	 * Renders the content of a post, and counts the WP_Query objects that were run for the render (pre_get_posts fires
	 * once per query).
	 *
	 * @param int    $id   Post ID to render.
	 * @param string $hook Action to count: pre_get_posts for post queries, pre_get_comments for comment queries.
	 * @return array{html: string, queries: int}
	 */
	private function render_counting_queries( int $id, string $hook = 'pre_get_posts' ): array {
		$count  = 0;
		$record = static function () use ( &$count ): void {
			++$count;
		};

		add_action( $hook, $record );
		try {
			$html = $this->output( self::TOOL_NAME, array( 'id' => $id ) )['html'];
		} finally {
			remove_action( $hook, $record );
		}

		return array(
			'html'    => $html,
			'queries' => $count,
		);
	}

	/**
	 * The state of skip_inner_blocks on a block type: whether the property exists, and its value when it does.
	 *
	 * @param string $name Block name.
	 * @return array{bool, mixed}
	 */
	private function skip_state( string $name ): array {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );

		return array( property_exists( $type, 'skip_inner_blocks' ), property_exists( $type, 'skip_inner_blocks' ) ? $type->skip_inner_blocks : null );
	}

	/**
	 * Query blocks nested in a query loop's post template (pagination, total and no-results, all with excludeCurrent) run no
	 * WP_Query of their own: the nested render runs exactly as many queries as the same outer loop without them. Both posts
	 * are created before either render, so both renders list the same posts.
	 */
	public function test_query_total_pagination_and_no_results_nested_in_a_loop_run_no_query(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->require_block( 'core/query-total' );
		$this->require_block( 'core/query-pagination-numbers' );
		$this->require_block( 'core/query-no-results' );
		$this->act_as_agent();
		foreach ( array( 'A', 'B', 'C' ) as $letter ) {
			$this->admin_post( array( 'post_title' => "NESTED-LIST-$letter-7731" ) );
		}
		// The search matches no post, so the no-results block has something to show: its paragraph renders only when it runs.
		$nested              = '<!-- wp:query {"query":{"postType":"post","inherit":false,"excludeCurrent":true,"search":"NO-SUCH-SEARCH-7731-ZZ"}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- wp:query-total /--><!-- wp:query-pagination-numbers /--><!-- wp:query-pagination-previous /--><!-- wp:query-pagination-next /--><!-- wp:query-no-results --><!-- wp:paragraph --><p>NO-RESULTS-MARKER-7731</p><!-- /wp:paragraph --><!-- /wp:query-no-results --></div><!-- /wp:query -->';
		$host_with_nested    = $this->admin_post( array( 'post_content' => $this->loop_of( '<!-- wp:post-title /-->' . $nested ) ) );
		$host_without_nested = $this->admin_post( array( 'post_content' => $this->loop_of( '<!-- wp:post-title /-->' ) ) );

		$with_nested = $this->render_counting_queries( $host_with_nested );
		$without     = $this->render_counting_queries( $host_without_nested );

		$this->assertSame( $without['queries'], $with_nested['queries'], 'Query blocks nested in a loop must run no query of their own.' );
		$this->assertStringContainsString( 'NESTED-LIST-A-7731', $with_nested['html'] );
		$this->assertStringNotContainsString( 'NO-RESULTS-MARKER-7731', $with_nested['html'], 'A query no-results block inside a loop must render nothing.' );
	}

	/**
	 * A query total block in a single query loop, beside its post template (not inside it), still renders.
	 */
	public function test_query_total_beside_the_post_template_of_a_single_loop_still_renders(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->require_block( 'core/query-total' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'TOTAL-SINGLE-TITLE-7731' ) );

		$html = $this->rendered(
			'<!-- wp:query {"query":{"postType":"post","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- wp:query-total /--></div><!-- /wp:query -->'
			. "\n\n" . $this->paragraph( 'CONTROL-TOTAL-SINGLE' )
		);

		$this->assertStringContainsString( 'TOTAL-SINGLE-TITLE-7731', $html );
		$this->assertStringContainsString( 'wp-block-query-total', $html, 'A query total beside the post template must render.' );
	}

	/**
	 * A page list inside a post template renders no page. The top-level page list (the control) lists the page.
	 */
	public function test_page_list_nested_in_a_post_template_renders_no_page(): void {
		$this->require_block( 'core/page-list' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'NESTED-PAGE-LIST-7731',
			)
		);
		$this->admin_post( array( 'post_title' => 'OUTER-PAGE-LIST-POST-7731' ) );

		$html    = $this->rendered( $this->loop_of( '<!-- wp:post-title /--><!-- wp:page-list /-->' ) . "\n\n" . $this->paragraph( 'CONTROL-PAGE-LIST-NESTED' ) );
		$control = $this->rendered( '<!-- wp:page-list /-->' . "\n\n" . $this->paragraph( 'CONTROL-PAGE-LIST-TOP' ) );

		$this->assertStringNotContainsString( 'NESTED-PAGE-LIST-7731', $html, 'A page list inside a post template must render no page.' );
		$this->assertStringContainsString( 'OUTER-PAGE-LIST-POST-7731', $html );
		$this->assertStringContainsString( 'NESTED-PAGE-LIST-7731', $control, 'Control: a top-level page list lists the page.' );
	}

	/**
	 * A latest comments block inside a post template renders no comment. The top-level block (the control) lists it.
	 */
	public function test_latest_comments_nested_in_a_post_template_renders_no_comment(): void {
		$this->require_block( 'core/latest-comments' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$host = $this->admin_post( array( 'post_title' => 'OUTER-COMMENT-HOST-7731' ) );
		$this->approved_comment( $host, 'NESTED-LATEST-COMMENT-7731' );

		$html    = $this->rendered( $this->loop_of( '<!-- wp:post-title /--><!-- wp:latest-comments /-->' ) . "\n\n" . $this->paragraph( 'CONTROL-LATEST-COMMENTS-NESTED' ) );
		$control = $this->rendered( '<!-- wp:latest-comments /-->' . "\n\n" . $this->paragraph( 'CONTROL-LATEST-COMMENTS-TOP' ) );

		$this->assertStringNotContainsString( 'NESTED-LATEST-COMMENT-7731', $html, 'A latest comments block inside a post template must render no comment.' );
		$this->assertStringContainsString( 'OUTER-COMMENT-HOST-7731', $html );
		$this->assertStringContainsString( 'NESTED-LATEST-COMMENT-7731', $control, 'Control: a top-level latest comments block lists the comment.' );
	}

	/**
	 * Latest posts as the outer loop, with full post content: a post whose content holds a query loop runs no inner loop
	 * (the counter is 0). The control shows that the post's own paragraphs render in full.
	 */
	public function test_latest_posts_with_full_post_content_runs_no_loop_in_a_listed_post(): void {
		$this->require_block( 'core/latest-posts' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->register_counter_block();
		$this->admin_post(
			array(
				'post_title'   => 'FULLPOST-HOST-7731',
				'post_content' => $this->paragraph( 'FULLPOST-BEFORE-7731' ) . $this->loop_of( '<!-- wp:post-title /-->' . $this->counter_marker() ) . $this->paragraph( 'FULLPOST-AFTER-7731' ),
			)
		);

		$html          = $this->rendered( '<!-- wp:latest-posts {"displayPostContent":true,"displayPostContentRadio":"full_post"} /-->' . "\n\n" . $this->paragraph( 'CONTROL-FULLPOST' ) );
		$inner_renders = self::$counter_renders;

		$this->assertSame( 0, $inner_renders, 'A loop in the full content of a post shown by latest posts must not run.' );
		$this->assertStringContainsString( 'FULLPOST-BEFORE-7731', $html, 'Control: the full post content renders its paragraphs.' );
		$this->assertStringContainsString( 'FULLPOST-AFTER-7731', $html );
	}

	/**
	 * A comments block with a comment template, placed inside a post template, renders no comment.
	 */
	public function test_comments_block_nested_in_a_post_template_renders_no_comment(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/comment-template' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$nested_host = $this->admin_post(
			array(
				'post_title'     => 'NESTED-COMMENTS-HOST-7731',
				'comment_status' => 'open',
			)
		);
		$this->approved_comment( $nested_host, 'NESTED-COMMENTS-TEXT-7731' );
		$top_host = $this->admin_post(
			array(
				'comment_status' => 'open',
				'post_content'   => '<!-- wp:comments --><div class="wp-block-comments"><!-- wp:comment-template --><!-- wp:comment-content /--><!-- /wp:comment-template --></div><!-- /wp:comments -->',
			)
		);
		$this->approved_comment( $top_host, 'TOP-COMMENTS-TEXT-7731' );

		$html    = $this->rendered( $this->loop_of( '<!-- wp:post-title /--><!-- wp:comments --><div class="wp-block-comments"><!-- wp:comment-template --><!-- wp:comment-content /--><!-- /wp:comment-template --></div><!-- /wp:comments -->' ) . "\n\n" . $this->paragraph( 'CONTROL-COMMENTS-NESTED' ) );
		$control = $this->output( self::TOOL_NAME, array( 'id' => $top_host ) )['html'];

		$this->assertStringNotContainsString( 'NESTED-COMMENTS-TEXT-7731', $html, 'A comments block inside a post template must render no comment.' );
		$this->assertStringContainsString( 'NESTED-COMMENTS-HOST-7731', $html );
		$this->assertStringContainsString( 'TOP-COMMENTS-TEXT-7731', $control, 'Control: a top-level comments block renders its comment.' );
	}

	/**
	 * A query loop inside a widget group, or inside a navigation block, that sits inside a post template runs no loop of its
	 * own. The same wrapper at the top level (the control) runs the loop. The widget group case is the one that depends on
	 * the loop rule: nothing refuses a widget group, so only the loop rule stops the inner loop. The navigation case is
	 * refused by its REFUSED_IN_LOOP entry, which has its own data set in test_a_listed_block_renders_nothing_inside_a_loop.
	 * Either way the inner loop does not run, so this test passes with the loop rule or the list entry alone.
	 */
	public function test_a_loop_inside_a_wrapper_inside_a_loop_runs_no_inner_loop(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->require_block( 'core/widget-group' );
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$this->register_counter_block();
		$this->admin_post( array( 'post_title' => 'WRAPPER-OUTER-TITLE-7731' ) );

		foreach ( array( 'widget-group', 'navigation' ) as $wrapper ) {
			$inside = '<!-- wp:' . $wrapper . ' -->' . $this->loop_of( $this->counter_marker() ) . '<!-- /wp:' . $wrapper . ' -->';

			self::$counter_renders = 0;
			$html                  = $this->rendered( $this->loop_of( '<!-- wp:post-title /-->' . $inside ) . "\n\n" . $this->paragraph( 'CONTROL-WRAPPER-LOOP' ) );
			$nested_renders        = self::$counter_renders;

			self::$counter_renders = 0;
			$this->rendered( $inside );
			$top_renders = self::$counter_renders;

			$this->assertSame( 0, $nested_renders, "A loop inside $wrapper inside a loop must not run." );
			$this->assertGreaterThan( 0, $top_renders, "Control: a loop inside $wrapper at the top level runs." );
			$this->assertStringContainsString( 'WRAPPER-OUTER-TITLE-7731', $html );
			$this->assertStringContainsString( 'CONTROL-WRAPPER-LOOP', $html );
		}
	}

	/**
	 * A loop block that throws inside a render, where a block catches the throw and the render goes on, leaves the count
	 * back at 0: a top-level loop after the caught throw still renders. Without the finally that lowers the count, the
	 * count stays raised and the sibling loop is refused.
	 */
	public function test_a_loop_that_throws_is_undone_for_a_later_loop_in_the_same_render(): void {
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'CATCH-SIBLING-TITLE-7731' ) );
		register_block_type(
			self::THROWING_BLOCK,
			array(
				'render_callback' => static function (): string {
					throw new \RuntimeException( 'CATCH-LOOP-THROW-DETAIL' );
				},
			)
		);
		register_block_type(
			self::CATCHER_BLOCK,
			array(
				'render_callback' => static function (): string {
					$blocks = parse_blocks( '<!-- wp:query {"query":{"postType":"post","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:' . self::THROWING_BLOCK . ' /--><!-- /wp:post-template --></div><!-- /wp:query -->' );
					try {
						return (string) ( new \WP_Block( $blocks[0] ) )->render();
					} catch ( \Throwable ) {
						return 'CAUGHT-LOOP-THROW';
					}
				},
			)
		);

		$html = $this->rendered(
			'<!-- wp:' . self::CATCHER_BLOCK . ' /-->' . "\n\n" . $this->loop_of( '<!-- wp:post-title /-->' ) . "\n\n" . $this->paragraph( 'CONTROL-CATCH' )
		);

		$this->assertStringContainsString( 'CAUGHT-LOOP-THROW', $html, 'Control: the catcher caught the throw.' );
		$this->assertStringContainsString( 'CATCH-SIBLING-TITLE-7731', $html, 'A loop after a caught loop throw must still run in the same render.' );
		$this->assertStringNotContainsString( 'CATCH-LOOP-THROW-DETAIL', $html );
	}

	/**
	 * The skip_inner_blocks flag is restored after a render for the loop types, and for a block type that is not a loop
	 * (core/archives and core/navigation, which get no flag written). A type with no flag before the render has none after.
	 */
	public function test_skip_inner_blocks_is_restored_for_loop_types_and_not_written_on_other_types(): void {
		$this->require_block( 'core/latest-posts' );
		$this->require_block( 'core/archives' );
		$this->require_block( 'core/navigation' );
		$this->act_as_agent();
		$names  = array( 'core/post-template', 'core/comment-template', 'core/term-template', 'core/latest-posts', 'core/archives', 'core/navigation' );
		$before = array();
		foreach ( $names as $name ) {
			$before[ $name ] = $this->skip_state( $name );
		}

		$this->rendered( '<!-- wp:latest-posts /-->' . "\n\n" . $this->paragraph( 'CONTROL-SKIP-STATE' ) );

		$after = array();
		foreach ( $names as $name ) {
			$after[ $name ] = $this->skip_state( $name );
		}
		$this->assertSame( $before, $after, 'skip_inner_blocks must be restored for loop types, and not written on other types.' );
	}

	/**
	 * The blocks of REFUSED_IN_LOOP that have no test of their own: the block name, its markup, and a marker that shows
	 * only when the block runs. The categories and tag cloud marker is a term name; the archives marker is the month and
	 * year of the post made in the test; the navigation marker is the label of a custom link.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function refused_list_blocks(): array {
		return array(
			'categories' => array( 'core/categories', '<!-- wp:categories /-->', 'LISTED-TERM-7731' ),
			'tag-cloud'  => array( 'core/tag-cloud', '<!-- wp:tag-cloud {"taxonomy":"category"} /-->', 'LISTED-TERM-7731' ),
			'archives'   => array( 'core/archives', '<!-- wp:archives /-->', date_i18n( 'F Y' ) ),
			'navigation' => array( 'core/navigation', '<!-- wp:navigation --><!-- wp:navigation-link {"label":"LISTED-NAV-LABEL-7731","url":"https://example.test/listed"} /--><!-- /wp:navigation -->', 'LISTED-NAV-LABEL-7731' ),
		);
	}

	/**
	 * Each block in the data set renders nothing inside a loop: its marker is absent from the loop's render. At the top level
	 * (the control) the same block renders the marker. Removing its entry from REFUSED_IN_LOOP makes that data set fail.
	 *
	 * @dataProvider refused_list_blocks
	 * @param string $block  Block name.
	 * @param string $markup Block markup.
	 * @param string $marker Text that appears only when the block runs.
	 */
	public function test_a_listed_block_renders_nothing_inside_a_loop( string $block, string $markup, string $marker ): void {
		$this->require_block( $block );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'LISTED-TERM-7731', '' );
		$this->admin_post( array( 'post_title' => 'LISTED-OUTER-TITLE-7731' ) );

		$html    = $this->rendered( $this->loop_of( '<!-- wp:post-title /-->' . $markup ) . "\n\n" . $this->paragraph( 'CONTROL-LISTED-LOOP' ) );
		$control = $this->rendered( $markup . "\n\n" . $this->paragraph( 'CONTROL-LISTED-TOP' ) );

		$this->assertStringContainsString( $marker, $control, "Control: $block at the top level renders its marker." );
		$this->assertStringNotContainsString( $marker, $html, "$block inside a loop must render nothing." );
		$this->assertStringContainsString( 'LISTED-OUTER-TITLE-7731', $html );
		$this->assertStringContainsString( 'CONTROL-LISTED-LOOP', $html );
	}

	/**
	 * Comments pagination blocks (previous, numbers and next) inside a comments block that sits in a loop run no comment
	 * query of their own: the loop runs as many comment queries as the same loop without them.
	 */
	public function test_comments_pagination_blocks_nested_in_a_loop_run_no_comment_query(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/comment-template' );
		$this->require_block( 'core/comments-pagination' );
		$this->require_block( 'core/comments-pagination-numbers' );
		$this->require_block( 'core/comments-pagination-next' );
		$this->require_block( 'core/comments-pagination-previous' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$comments = '<!-- wp:comments {"pageComments":true,"commentsPerPage":1} --><div class="wp-block-comments"><!-- wp:comment-template --><!-- wp:comment-content /--><!-- /wp:comment-template -->';
		$paging   = '<!-- wp:comments-pagination --><!-- wp:comments-pagination-previous /--><!-- wp:comments-pagination-numbers /--><!-- wp:comments-pagination-next /--><!-- /wp:comments-pagination -->';
		$hosts    = array();
		foreach ( array( 'with', 'without' ) as $variant ) {
			$inside  = 'with' === $variant ? $comments . $paging . '</div><!-- /wp:comments -->' : $comments . '</div><!-- /wp:comments -->';
			$hosts[] = $this->admin_post(
				array(
					'post_title'     => strtoupper( $variant ) . '-PAGING-HOST-7731',
					'comment_status' => 'open',
					'post_content'   => $this->loop_of( '<!-- wp:post-title /-->' . $inside ),
				)
			);
		}
		foreach ( $hosts as $host ) {
			foreach ( array( 'one', 'two', 'three' ) as $word ) {
				$this->approved_comment( $host, "PAGING-COMMENT-$word-7731" );
			}
		}

		$with    = $this->render_counting_queries( $hosts[0], 'pre_get_comments' );
		$without = $this->render_counting_queries( $hosts[1], 'pre_get_comments' );

		$this->assertSame( $without['queries'], $with['queries'], 'Comment pagination blocks inside a loop must run no comment query of their own.' );
		$this->assertStringContainsString( 'WITH-PAGING-HOST-7731', $with['html'] );
	}

	/**
	 * A static gallery (no dynamicContent) inside a loop still renders its image: the rule covers only a dynamic gallery.
	 */
	public function test_a_static_gallery_inside_a_loop_still_renders_its_image(): void {
		$this->require_block( 'core/gallery' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'STATIC-GALLERY-OUTER-7731' ) );
		$gallery = '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default is-cropped"><!-- wp:image {"url":"https://example.test/static-gallery.jpg","alt":"STATIC-GALLERY-ALT-7731","linkDestination":"none"} --><figure class="wp-block-image"><img src="https://example.test/static-gallery.jpg" alt="STATIC-GALLERY-ALT-7731"/></figure><!-- /wp:image --></figure><!-- /wp:gallery -->';

		$html = $this->rendered( $this->loop_of( '<!-- wp:post-title /-->' . $gallery ) . "\n\n" . $this->paragraph( 'CONTROL-STATIC-GALLERY' ) );

		$this->assertStringContainsString( 'STATIC-GALLERY-ALT-7731', $html, 'A static gallery inside a loop must still render its image.' );
		$this->assertStringContainsString( 'STATIC-GALLERY-OUTER-7731', $html );
		$this->assertStringContainsString( 'CONTROL-STATIC-GALLERY', $html );
	}

	/**
	 * A dynamic gallery (dynamicContent, which resolves the attachments of the context post with a query) inside a loop
	 * renders no image of any listed post. The control is a dynamic gallery at the top level of a post that holds an image.
	 */
	public function test_a_dynamic_gallery_inside_a_loop_runs_no_attachment_query(): void {
		if ( ! function_exists( 'block_core_gallery_resolve_dynamic_source' ) ) {
			$this->markTestSkipped( 'This WordPress version has no dynamic gallery (block_core_gallery_resolve_dynamic_source).' );
		}
		$this->require_block( 'core/gallery' );
		$this->require_block( 'core/query' );
		$this->require_block( 'core/post-template' );
		$this->act_as_agent();
		$gallery = '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->';
		$host_a  = $this->admin_post( array( 'post_title' => 'DYN-HOST-A-7731' ) );
		$image_a = $this->image( $host_a );
		$host_b  = $this->admin_post( array( 'post_title' => 'DYN-HOST-B-7731' ) );
		$image_b = $this->image( $host_b );
		$control = $this->admin_post( array( 'post_content' => $gallery ) );
		$image_c = $this->image( $control );

		$html        = $this->rendered( $this->loop_of( '<!-- wp:post-title /-->' . $gallery ) . "\n\n" . $this->paragraph( 'CONTROL-DYNAMIC-GALLERY' ) );
		$top_control = $this->output( self::TOOL_NAME, array( 'id' => $control ) )['html'];

		$this->assertStringContainsString( 'wp-image-' . $image_c, $top_control, 'Control: a top-level dynamic gallery renders its post\'s image.' );
		$this->assertStringNotContainsString( 'wp-image-' . $image_a, $html, 'A dynamic gallery inside a loop must not render the images of a listed post.' );
		$this->assertStringNotContainsString( 'wp-image-' . $image_b, $html, 'A dynamic gallery inside a loop must not render the images of a listed post.' );
		$this->assertStringContainsString( 'CONTROL-DYNAMIC-GALLERY', $html );
	}

	/**
	 * Whether the HTML contains the image with this attachment ID (its wp-image-ID class, as core's gallery prints it).
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $html Rendered HTML.
	 */
	private function shows_image( int $id, string $html ): bool {
		return 1 === preg_match( '/wp-image-' . $id . '(?!\d)/', $html );
	}

	/**
	 * Renders a post as the agent, with the postId block context of its gallery block set by a filter that is removed
	 * afterwards. Only the gallery block's context is changed.
	 *
	 * @param int   $host    Post to render.
	 * @param mixed $post_id Value of the gallery block's postId context.
	 */
	private function render_with_gallery_post_id( int $host, mixed $post_id ): string {
		$filter = static function ( mixed $context, mixed $parsed_block ) use ( $post_id ): mixed {
			if ( is_array( $context ) && is_array( $parsed_block ) && 'core/gallery' === ( $parsed_block['blockName'] ?? null ) ) {
				$context['postId'] = $post_id;
			}

			return $context;
		};
		add_filter( 'render_block_context', $filter, 10, 2 );
		try {
			return $this->output( self::TOOL_NAME, array( 'id' => $host ) )['html'];
		} finally {
			remove_filter( 'render_block_context', $filter, 10 );
		}
	}

	/**
	 * A top-level dynamic gallery on a post shows that post's image attachment.
	 */
	public function test_a_top_level_dynamic_gallery_shows_the_image_of_the_rendered_post(): void {
		if ( ! function_exists( 'block_core_gallery_resolve_dynamic_source' ) ) {
			$this->markTestSkipped( 'This WordPress version has no dynamic gallery (block_core_gallery_resolve_dynamic_source).' );
		}
		$this->require_block( 'core/gallery' );
		$this->act_as_agent();
		$host  = $this->admin_post( array( 'post_content' => '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->' ) );
		$image = $this->image( $host );

		$html = $this->output( self::TOOL_NAME, array( 'id' => $host ) )['html'];

		$this->assertTrue( $this->shows_image( $image, $html ), 'The rendered post\'s image must show in its dynamic gallery.' );
	}

	/**
	 * A dynamic gallery shows only the rendered post's own images. An image of another readable post, and an image with no
	 * parent, do not show.
	 */
	public function test_a_top_level_dynamic_gallery_shows_only_the_rendered_posts_own_images(): void {
		if ( ! function_exists( 'block_core_gallery_resolve_dynamic_source' ) ) {
			$this->markTestSkipped( 'This WordPress version has no dynamic gallery (block_core_gallery_resolve_dynamic_source).' );
		}
		$this->require_block( 'core/gallery' );
		$this->act_as_agent();
		$host    = $this->admin_post( array( 'post_content' => '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->' ) );
		$own     = $this->image( $host );
		$other   = $this->admin_post( array( 'post_title' => 'OTHER-READABLE-POST-7731' ) );
		$foreign = $this->image( $other );
		$loose   = $this->image( 0 );

		$html = $this->output( self::TOOL_NAME, array( 'id' => $host ) )['html'];

		$this->assertTrue( $this->shows_image( $own, $html ), 'The rendered post\'s own image must show.' );
		$this->assertFalse( $this->shows_image( $foreign, $html ), 'An image of another post must not show.' );
		$this->assertFalse( $this->shows_image( $loose, $html ), 'An image with no parent must not show.' );
	}

	/**
	 * A context postId that names a post the agent may not read lists none of that post's images. Control: the same gallery
	 * with a context postId naming a readable post shows that post's image.
	 */
	public function test_a_dynamic_gallery_whose_context_names_an_unreadable_post_shows_none_of_its_images(): void {
		if ( ! function_exists( 'block_core_gallery_resolve_dynamic_source' ) ) {
			$this->markTestSkipped( 'This WordPress version has no dynamic gallery (block_core_gallery_resolve_dynamic_source).' );
		}
		$this->require_block( 'core/gallery' );
		$this->act_as_agent();
		$host       = $this->admin_post( array( 'post_content' => '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->' ) );
		$secret     = $this->secret_private_post();
		$secret_img = $this->secret_image_under( $secret );
		$readable   = $this->admin_post( array( 'post_title' => 'READABLE-CONTEXT-POST-7731' ) );
		$readable_i = $this->image( $readable );

		$with_secret   = $this->render_with_gallery_post_id( $host, $secret );
		$with_readable = $this->render_with_gallery_post_id( $host, $readable );

		$this->assertFalse( $this->shows_image( $secret_img, $with_secret ), 'A context naming an unreadable post must not list its image.' );
		$this->assertTrue( $this->shows_image( $readable_i, $with_readable ), 'Control: a context naming a readable post lists its image.' );
	}

	/**
	 * A string of digits naming a readable post is accepted as the context postId, and its image shows.
	 */
	public function test_a_dynamic_gallery_accepts_a_string_of_digits_naming_a_readable_post(): void {
		if ( ! function_exists( 'block_core_gallery_resolve_dynamic_source' ) ) {
			$this->markTestSkipped( 'This WordPress version has no dynamic gallery (block_core_gallery_resolve_dynamic_source).' );
		}
		$this->require_block( 'core/gallery' );
		$this->act_as_agent();
		$host  = $this->admin_post( array( 'post_content' => '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->' ) );
		$image = $this->image( $host );

		$html = $this->render_with_gallery_post_id( $host, (string) $host );

		$this->assertTrue( $this->shows_image( $image, $html ), 'A string of digits naming a readable post must list its image.' );
	}

	/**
	 * Creates the rendered post with a dynamic gallery, and three images: one attached to that post, one under a private
	 * post of a type the agent cannot read, and one with no parent. Skips the test when this WordPress version has no
	 * dynamic gallery.
	 *
	 * @return array{0: int, 1: int, 2: int, 3: int} Rendered post, its own image, the secret image, the unattached image.
	 */
	private function dynamic_gallery_fixture(): array {
		if ( ! function_exists( 'block_core_gallery_resolve_dynamic_source' ) ) {
			$this->markTestSkipped( 'This WordPress version has no dynamic gallery (block_core_gallery_resolve_dynamic_source).' );
		}
		$this->require_block( 'core/gallery' );
		$this->act_as_agent();
		$host   = $this->admin_post( array( 'post_content' => '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->' ) );
		$image  = $this->image( $host );
		$secret = $this->secret_image_under( $this->secret_private_post() );
		$loose  = $this->image( 0 );

		return array( $host, $image, $secret, $loose );
	}

	/**
	 * The context postId value for a kind name. The test builds each value from the rendered post's ID.
	 *
	 * @param string $kind Kind name from a data provider.
	 * @param int    $host Rendered post ID.
	 */
	private function gallery_post_id_value( string $kind, int $host ): mixed {
		$id = (string) $host;

		return match ( $kind ) {
			'suffix'   => $id . 'abc',
			'space'    => ' ' . $id,
			'float'    => (float) $host,
			'zero'     => 0,
			'negative' => -$host,
			'array'    => array( $host ),
			'text'     => 'abc',
			'true'     => true,
			default    => '',
		};
	}

	/**
	 * A context postId that is not numeric makes core drop the post_parent filter, so the gallery lists the newest images on
	 * the whole site: a suffix, an array, text or true. The fixture's secret image and unattached image are listed then, as
	 * well as the rendered post's own image. The rule refuses each of these, so none of the three shows. With the rule off,
	 * each case fails on the secret image.
	 *
	 * @dataProvider gallery_post_ids_that_core_reads_as_every_image
	 * @param string $kind Which invalid value to use.
	 */
	public function test_a_dynamic_gallery_whose_context_post_id_is_not_numeric_shows_no_image( string $kind ): void {
		list( $host, $image, $secret, $loose ) = $this->dynamic_gallery_fixture();

		$html = $this->render_with_gallery_post_id( $host, $this->gallery_post_id_value( $kind, $host ) );

		$this->assertFalse( $this->shows_image( $secret, $html ), "A context postId of kind '$kind' must not list a private image of an unreadable type." );
		$this->assertFalse( $this->shows_image( $loose, $html ), "A context postId of kind '$kind' must not list an unattached image." );
		$this->assertFalse( $this->shows_image( $image, $html ), "A context postId of kind '$kind' must list no image of the rendered post." );
	}

	/**
	 * A context postId that names the rendered post in a form core still reads as that post: a number with a leading space,
	 * or a float. Core lists only that post's images for these. The rule refuses them, so the rendered post's own image does
	 * not show. With the rule off, each case fails on that image.
	 *
	 * @dataProvider gallery_post_ids_that_core_reads_as_this_post
	 * @param string $kind Which invalid value to use.
	 */
	public function test_a_dynamic_gallery_whose_context_post_id_names_the_post_in_another_form_shows_no_image( string $kind ): void {
		list( $host, $image ) = $this->dynamic_gallery_fixture();

		$html = $this->render_with_gallery_post_id( $host, $this->gallery_post_id_value( $kind, $host ) );

		$this->assertFalse( $this->shows_image( $image, $html ), "A context postId of kind '$kind' must list no image." );
	}

	/**
	 * Pins, not proofs: a context postId of zero, a negative number or an empty string. Core already lists nothing for these,
	 * so these tests pass with the rule off too. They are kept so that a future change to core, or to the rule, is caught.
	 *
	 * @dataProvider gallery_post_ids_that_core_reads_as_nothing
	 * @param string $kind Which invalid value to use.
	 */
	public function test_a_dynamic_gallery_whose_context_post_id_is_zero_negative_or_empty_shows_no_image( string $kind ): void {
		list( $host, $image, $secret, $loose ) = $this->dynamic_gallery_fixture();

		$html = $this->render_with_gallery_post_id( $host, $this->gallery_post_id_value( $kind, $host ) );

		$this->assertFalse( $this->shows_image( $image, $html ), "A context postId of kind '$kind' must list no image." );
		$this->assertFalse( $this->shows_image( $secret, $html ), "A context postId of kind '$kind' must not list a secret image." );
		$this->assertFalse( $this->shows_image( $loose, $html ), "A context postId of kind '$kind' must not list an unattached image." );
	}

	/**
	 * Context postId values core reads as every image on the site (its post_parent filter is dropped).
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function gallery_post_ids_that_core_reads_as_every_image(): array {
		return array(
			'digits followed by letters' => array( 'suffix' ),
			'an array'                   => array( 'array' ),
			'a non-numeric string'       => array( 'text' ),
			'true'                       => array( 'true' ),
		);
	}

	/**
	 * Context postId values core reads as the rendered post.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function gallery_post_ids_that_core_reads_as_this_post(): array {
		return array(
			'digits with a leading space' => array( 'space' ),
			'a float of the post ID'      => array( 'float' ),
		);
	}

	/**
	 * Context postId values core reads as nothing.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function gallery_post_ids_that_core_reads_as_nothing(): array {
		return array(
			'zero'            => array( 'zero' ),
			'a negative ID'   => array( 'negative' ),
			'an empty string' => array( 'empty' ),
		);
	}

	/**
	 * The dynamicContent values that are not core/attached-media: an unknown source, a missing source and a non-string
	 * source. A string dynamicContent is not in this list: core's attribute schema (type object) drops it before the
	 * wrapper runs, so the callback gets no dynamicContent and the rule never sees it.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function refused_dynamic_content(): array {
		return array(
			'another source'      => array( '{"dynamicContent":{"source":"core/other"}}' ),
			'a missing source'    => array( '{"dynamicContent":{"args":{"orderBy":"date"}}}' ),
			'a non-string source' => array( '{"dynamicContent":{"source":5}}' ),
			'a source of true'    => array( '{"dynamicContent":{"source":true}}' ),
		);
	}

	/**
	 * A dynamic gallery whose source is not core/attached-media never reaches the gallery's own callback. The callback is
	 * replaced for the render with one that counts its calls and returns a marker, and it is restored afterwards.
	 *
	 * @dataProvider refused_dynamic_content
	 * @param string $attributes Gallery block attributes, as block comment JSON.
	 */
	public function test_a_dynamic_gallery_with_a_refused_source_runs_no_callback( string $attributes ): void {
		$this->require_block( 'core/gallery' );
		$this->act_as_agent();
		$calls = 0;
		$type  = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/gallery' );
		$saved = $type->render_callback;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A registry object's own property, restored in finally.
		$type->render_callback = static function () use ( &$calls ): string {
			++$calls;
			return 'GALLERY-CALLBACK-MARKER-7731';
		};
		try {
			$html = $this->rendered( '<!-- wp:gallery ' . $attributes . ' /-->' );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the registry object's own property.
			$type->render_callback = $saved;
		}

		$this->assertSame( 0, $calls, 'A gallery with a refused source must not reach its callback.' );
		$this->assertStringNotContainsString( 'GALLERY-CALLBACK-MARKER-7731', $html );
	}

	/**
	 * Control for the test above: a dynamic gallery with core/attached-media on the rendered post reaches its callback once. Where this
	 * WordPress version has no block_core_gallery_resolve_dynamic_source() (WordPress 6.9 has none), Steadhand cannot work out which images
	 * core would print, so the gallery is refused on purpose: the callback is not reached and its marker is not printed.
	 */
	public function test_a_dynamic_gallery_with_the_attached_media_source_on_the_rendered_post_reaches_its_callback(): void {
		$this->require_block( 'core/gallery' );
		$this->act_as_agent();
		$host = $this->admin_post( array( 'post_content' => '<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->' ) );
		$this->image( $host );
		$calls = 0;
		$type  = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/gallery' );
		$saved = $type->render_callback;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A registry object's own property, restored in finally.
		$type->render_callback = static function () use ( &$calls ): string {
			++$calls;
			return 'GALLERY-CALLBACK-MARKER-7731';
		};
		try {
			$html = $this->output( self::TOOL_NAME, array( 'id' => $host ) )['html'];
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the registry object's own property.
			$type->render_callback = $saved;
		}

		if ( function_exists( 'block_core_gallery_resolve_dynamic_source' ) ) {
			$this->assertSame( 1, $calls, 'A core/attached-media gallery on the rendered post must reach its callback once.' );
			$this->assertStringContainsString( 'GALLERY-CALLBACK-MARKER-7731', $html );
			return;
		}

		$this->assertSame( 0, $calls, 'Without block_core_gallery_resolve_dynamic_source() the gallery is refused, so it must not reach its callback.' );
		$this->assertStringNotContainsString( 'GALLERY-CALLBACK-MARKER-7731', $html, 'The refused gallery prints no marker.' );
	}

	/**
	 * Runs $run and returns the query vars of every comment query it runs. comments_pre_query runs after the
	 * pre_get_comments guards, so each recorded value is the one the query runs with.
	 *
	 * @param callable $run Code that runs the comment queries.
	 * @return array<int, array{number: mixed, count: mixed, post_id: mixed, parent__in: mixed}>
	 */
	private function comment_queries_during( callable $run ): array {
		$queries = array();
		$record  = static function ( mixed $data, \WP_Comment_Query $query ) use ( &$queries ): mixed {
			$queries[] = array(
				'number'     => $query->query_vars['number'],
				'count'      => $query->query_vars['count'],
				'post_id'    => $query->query_vars['post_id'] ?? null,
				'parent__in' => $query->query_vars['parent__in'] ?? null,
			);

			return $data;
		};

		add_filter( 'comments_pre_query', $record, 10, 2 );
		try {
			$run();
		} finally {
			remove_filter( 'comments_pre_query', $record, 10 );
		}

		return $queries;
	}

	/**
	 * The number of each comment query on one post that is not a query for descendants (parent__in is empty).
	 *
	 * @param array<int, array<string, mixed>> $queries Recorded queries.
	 * @param int                              $post    Post ID.
	 * @return array<int, mixed>
	 */
	private function top_level_numbers( array $queries, int $post ): array {
		$numbers = array();
		foreach ( $queries as $query ) {
			if ( (int) $query['post_id'] === $post && empty( $query['parent__in'] ) ) {
				$numbers[] = $query['number'];
			}
		}

		return $numbers;
	}

	/**
	 * Renders a post as the agent, and returns its HTML with the comment queries the render ran.
	 *
	 * @param int $id Post ID.
	 * @return array{html: string, queries: array<int, array<string, mixed>>}
	 */
	private function rendered_recording_comment_queries( int $id ): array {
		$html    = '';
		$queries = $this->comment_queries_during(
			function () use ( $id, &$html ): void {
				$html = $this->output( self::TOOL_NAME, array( 'id' => $id ) )['html'];
			}
		);

		return array(
			'html'    => $html,
			'queries' => $queries,
		);
	}

	/**
	 * Runs $run and returns the posts_per_page of every page query it runs (post type page), read at pre_get_posts. The
	 * get_pages_query_args guard runs before that, so these are the values the query runs with.
	 *
	 * @param callable $run Code that runs the queries.
	 * @return array<int, mixed>
	 */
	private function page_query_sizes( callable $run ): array {
		$sizes  = array();
		$record = static function ( \WP_Query $query ) use ( &$sizes ): void {
			if ( 'page' === $query->get( 'post_type' ) ) {
				$sizes[] = $query->get( 'posts_per_page' );
			}
		};

		add_action( 'pre_get_posts', $record );
		try {
			$run();
		} finally {
			remove_action( 'pre_get_posts', $record );
		}

		return $sizes;
	}

	/**
	 * Runs $run and returns how many term queries it runs. terms_pre_query runs for every WP_Term_Query.
	 *
	 * @param callable $run Code that runs the queries.
	 */
	private function term_query_count( callable $run ): int {
		$count  = 0;
		$record = static function ( mixed $terms ) use ( &$count ): mixed {
			++$count;

			return $terms;
		};

		add_filter( 'terms_pre_query', $record, 10, 1 );
		try {
			$run();
		} finally {
			remove_filter( 'terms_pre_query', $record, 10 );
		}

		return $count;
	}

	/**
	 * Registers a block type whose render runs one get_comments() call with the given arguments.
	 *
	 * @param string               $name Block name.
	 * @param array<string, mixed> $args Arguments for get_comments() in the render.
	 */
	private function register_comment_query_block( string $name, array $args ): void {
		register_block_type(
			$name,
			array(
				'render_callback' => static function () use ( $args ): string {
					get_comments( $args );

					return 'COMMENT-QUERY-BLOCK-OUTPUT';
				},
			)
		);
	}

	/**
	 * The markup of a comments block with a comment template that shows each comment's text.
	 */
	private function comments_markup(): string {
		return '<!-- wp:comments --><div class="wp-block-comments"><!-- wp:comment-template --><!-- wp:comment-content /--><!-- /wp:comment-template --></div><!-- /wp:comments -->';
	}

	/**
	 * Sets the given options and returns their values before the change, so the caller can put them back.
	 *
	 * @param array<string, mixed> $values Option values.
	 * @return array<string, mixed>
	 */
	private function set_options( array $values ): array {
		$previous = array();
		foreach ( $values as $name => $value ) {
			$previous[ $name ] = get_option( $name );
			update_option( $name, $value );
		}

		return $previous;
	}

	/**
	 * With 101 approved comments on allowed published posts, the latest-comments block lists 100 when commentsToShow is
	 * 100, and lists 5 when commentsToShow is 500. Core's block.json schema (maximum 100) makes WP_Block_Type revert 500
	 * to the default of 5 before render, so the block never reaches the cap with 500. The cap itself is tested on its own
	 * in test_the_latest_comments_number_is_capped_to_one_to_one_hundred_on_its_own.
	 */
	public function test_latest_comments_lists_one_hundred_for_a_count_of_one_hundred_and_the_default_for_five_hundred(): void {
		$this->require_block( 'core/latest-comments' );
		$this->act_as_agent();
		$post = $this->admin_post( array( 'post_title' => 'LATEST-CAP-POST-7731' ) );
		self::factory()->comment->create_many(
			101,
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => 'LATEST-CAP-COMMENT-7731',
				'comment_approved'     => '1',
				'comment_author'       => 'Probe Commenter',
				'comment_author_email' => 'probe-commenter@example.test',
			)
		);

		$html = $this->rendered( '<!-- wp:latest-comments {"commentsToShow":100} /-->' . "\n\n" . $this->paragraph( 'CONTROL-LATEST-CAP' ) );
		$this->assertSame( 100, substr_count( $html, '<li class="wp-block-latest-comments__comment">' ), 'A commentsToShow of 100 lists 100 comments.' );
		$this->assertStringContainsString( 'CONTROL-LATEST-CAP', $html );

		$html = $this->rendered( '<!-- wp:latest-comments {"commentsToShow":500} /-->' . "\n\n" . $this->paragraph( 'CONTROL-LATEST-CAP' ) );
		$this->assertSame( 5, substr_count( $html, '<li class="wp-block-latest-comments__comment">' ), 'A commentsToShow of 500 fails the schema, so the default of 5 is listed.' );
		$this->assertStringContainsString( 'CONTROL-LATEST-CAP', $html );
	}

	/**
	 * The latest-comments number rule on its own: 0, a negative number, a number above the cap, a non-number and an
	 * absent number become 100; 1 to 100 is kept as an integer.
	 */
	public function test_the_latest_comments_number_is_capped_to_one_to_one_hundred_on_its_own(): void {
		$method = new \ReflectionMethod( \Steadhand\Abilities\GetRendered::class, 'latest_comments_args' );

		$cases = array(
			array( 0, 100 ),
			array( -1, 100 ),
			array( 500, 100 ),
			array( 'abc', 100 ),
			array( null, 100 ),
			array( 1, 1 ),
			array( 3, 3 ),
			array( '3', 3 ),
			array( 100, 100 ),
		);
		foreach ( $cases as [ $input, $expected ] ) {
			$args = $method->invoke( null, array( 'number' => $input ) );
			$this->assertSame( $expected, $args['number'], 'number ' . wp_json_encode( $input ) . ' must become ' . $expected . '.' );
		}

		$absent = $method->invoke( null, array() );
		$this->assertSame( 100, $absent['number'], 'A query with no number key must get 100.' );
	}

	/**
	 * The latest-comments block runs its comment query with the count core passes it. Core's schema replaces 0, -1 and 500
	 * with the default of 5 before render, so those run with 5. A count of 3 runs with 3, 100 with 100, and an absent
	 * count with 5. Each case also checks that the approved comment is listed, so the block is shown to render.
	 */
	public function test_latest_comments_runs_its_query_with_the_count_core_passes_it(): void {
		$this->require_block( 'core/latest-comments' );
		$this->act_as_agent();
		$post = $this->admin_post( array( 'post_title' => 'LATEST-NUMBER-POST-7731' ) );
		$this->approved_comment( $post, 'LATEST-NUMBER-COMMENT-7731' );

		$cases = array(
			array( '{"commentsToShow":0}', 5 ),
			array( '{"commentsToShow":-1}', 5 ),
			array( '{"commentsToShow":500}', 5 ),
			array( '{"commentsToShow":3}', 3 ),
			array( '{"commentsToShow":100}', 100 ),
			array( '', 5 ),
		);
		foreach ( $cases as [ $attributes, $expected ] ) {
			$markup = '' === $attributes ? '<!-- wp:latest-comments /-->' : '<!-- wp:latest-comments ' . $attributes . ' /-->';
			$host   = $this->admin_post( array( 'post_content' => $markup . "\n\n" . $this->paragraph( 'CONTROL-LATEST-NUMBER' ) ) );

			$result = $this->rendered_recording_comment_queries( $host );

			$this->assertContains( $expected, array_column( $result['queries'], 'number' ), 'commentsToShow ' . ( '' === $attributes ? 'absent' : $attributes ) . ' must run with ' . $expected . '.' );
			$this->assertStringContainsString( 'LATEST-NUMBER-COMMENT-7731', $result['html'] );
			$this->assertStringContainsString( 'CONTROL-LATEST-NUMBER', $result['html'] );
		}
	}

	/**
	 * A comment template with page_comments off loads its comments with no per-page number, which core reads as no limit.
	 * The guard gives its query 100.
	 */
	public function test_comment_template_without_page_comments_runs_its_query_with_one_hundred(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/comment-template' );
		$this->act_as_agent();
		$previous = $this->set_options( array( 'page_comments' => '0' ) );
		try {
			$host = $this->admin_post(
				array(
					'comment_status' => 'open',
					'post_content'   => $this->comments_markup(),
				)
			);
			$this->approved_comment( $host, 'COMMENT-CAP-TEXT-7731' );

			$result = $this->rendered_recording_comment_queries( $host );
		} finally {
			$this->set_options( $previous );
		}

		$this->assertStringContainsString( 'COMMENT-CAP-TEXT-7731', $result['html'] );
		$this->assertContains( 100, $this->top_level_numbers( $result['queries'], $host ), 'The comment query must run with 100.' );
	}

	/**
	 * With page_comments on and five comments per page, the comment template's query keeps its own number, 5.
	 */
	public function test_comment_template_with_page_comments_on_and_five_per_page_runs_with_five(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/comment-template' );
		$this->act_as_agent();
		$previous = $this->set_options(
			array(
				'page_comments'         => '1',
				'comments_per_page'     => 5,
				'default_comments_page' => 'oldest',
			)
		);
		try {
			$host = $this->admin_post(
				array(
					'comment_status' => 'open',
					'post_content'   => $this->comments_markup(),
				)
			);
			$this->approved_comment( $host, 'PAGED-COMMENT-TEXT-7731' );

			$result = $this->rendered_recording_comment_queries( $host );
		} finally {
			$this->set_options( $previous );
		}

		$this->assertStringContainsString( 'PAGED-COMMENT-TEXT-7731', $result['html'] );
		$numbers = $this->top_level_numbers( $result['queries'], $host );
		$this->assertContains( 5, $numbers, 'The comment query must run with the per-page count of 5.' );
		$this->assertNotContains( 100, $numbers, 'A per-page count of 5 must not become 100.' );
	}

	/**
	 * A threaded reply to a comment on a later comments page still renders. Core copies paged into the query for the
	 * replies. If the reply query were capped, that copied page would give it an offset and hide the reply.
	 */
	public function test_a_threaded_reply_on_a_later_comments_page_still_renders(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/comment-template' );
		$this->act_as_agent();
		$previous = $this->set_options(
			array(
				'thread_comments'       => '1',
				'page_comments'         => '1',
				'comments_per_page'     => 1,
				'default_comments_page' => 'newest',
			)
		);
		try {
			$host   = $this->admin_post(
				array(
					'comment_status' => 'open',
					'post_content'   => $this->comments_markup(),
				)
			);
			$author = array(
				'comment_post_ID'      => $host,
				'comment_approved'     => '1',
				'comment_author'       => 'Probe Commenter',
				'comment_author_email' => 'probe-commenter@example.test',
			);
			self::factory()->comment->create(
				$author + array(
					'comment_content'  => 'FIRST-PAGE-COMMENT-7731',
					'comment_date_gmt' => '2020-01-01 00:00:00',
					'comment_date'     => '2020-01-01 00:00:00',
				)
			);
			$second = self::factory()->comment->create(
				$author + array(
					'comment_content'  => 'LATER-PAGE-COMMENT-7731',
					'comment_date_gmt' => '2020-01-02 00:00:00',
					'comment_date'     => '2020-01-02 00:00:00',
				)
			);
			self::factory()->comment->create(
				$author + array(
					'comment_parent'   => $second,
					'comment_content'  => 'LATER-PAGE-REPLY-7731',
					'comment_date_gmt' => '2020-01-03 00:00:00',
					'comment_date'     => '2020-01-03 00:00:00',
				)
			);

			$html = $this->output( self::TOOL_NAME, array( 'id' => $host ) )['html'];
		} finally {
			$this->set_options( $previous );
		}

		$this->assertStringContainsString( 'LATER-PAGE-COMMENT-7731', $html, 'The comment on the later page must render (the control).' );
		$this->assertStringContainsString( 'LATER-PAGE-REPLY-7731', $html, 'The reply to it must render.' );
	}

	/**
	 * A count query run during a render keeps its own number (''), and a plain query with number 0 runs with 100.
	 */
	public function test_a_counting_query_in_a_render_keeps_its_number_and_a_zero_number_query_gets_one_hundred(): void {
		$this->register_comment_query_block( self::COMMENT_COUNT_BLOCK, array( 'count' => true ) );
		$this->register_comment_query_block( self::COMMENT_ZERO_BLOCK, array( 'number' => 0 ) );
		$this->act_as_agent();
		$host = $this->admin_post(
			array(
				'post_content' => '<!-- wp:' . self::COMMENT_COUNT_BLOCK . ' /-->' . "\n\n" . '<!-- wp:' . self::COMMENT_ZERO_BLOCK . ' /-->',
			)
		);

		$queries = $this->comment_queries_during(
			function () use ( $host ): void {
				$this->output( self::TOOL_NAME, array( 'id' => $host ) );
			}
		);

		$counting = array_values( array_filter( $queries, static fn( array $query ): bool => ! empty( $query['count'] ) ) );
		$plain    = array_values( array_filter( $queries, static fn( array $query ): bool => empty( $query['count'] ) ) );
		$this->assertCount( 1, $counting, 'The counting query must run once.' );
		$this->assertSame( '', $counting[0]['number'], 'A counting query must keep its own number.' );
		$this->assertCount( 1, $plain, 'The plain query must run once.' );
		$this->assertSame( 100, $plain[0]['number'], 'A plain query with number 0 must run with 100.' );
	}

	/**
	 * After a render, the guards are gone. A plain comment query with number 0 and a plain get_pages() run with their own
	 * values, 0 and -1.
	 */
	public function test_after_a_render_plain_comment_and_page_queries_run_with_their_own_values(): void {
		$this->require_block( 'core/page-list' );
		$this->act_as_agent();
		$host = $this->admin_post( array( 'post_content' => '<!-- wp:page-list /-->' ) );
		$this->output( self::TOOL_NAME, array( 'id' => $host ) );

		$comments = $this->comment_queries_during(
			static function (): void {
				get_comments( array( 'number' => 0 ) );
			}
		);
		$sizes    = $this->page_query_sizes(
			static function (): void {
				get_pages();
			}
		);

		$this->assertSame( array( 0 ), array_column( $comments, 'number' ), 'A comment query after the render must keep number 0.' );
		$this->assertSame( array( -1 ), $sizes, 'get_pages() after the render must keep posts_per_page -1.' );
	}

	/**
	 * A page list runs its page query with 100 pages, not -1 (which loads every page). Its page title shows.
	 */
	public function test_page_list_runs_its_page_query_with_one_hundred_not_minus_one(): void {
		$this->require_block( 'core/page-list' );
		$this->act_as_agent();
		$this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'PAGE-LIST-CAP-TITLE-7731',
			)
		);
		$host = $this->admin_post( array( 'post_content' => '<!-- wp:page-list /-->' . "\n\n" . $this->paragraph( 'CONTROL-PAGE-LIST-CAP' ) ) );

		$html  = '';
		$sizes = $this->page_query_sizes(
			function () use ( $host, &$html ): void {
				$html = $this->output( self::TOOL_NAME, array( 'id' => $host ) )['html'];
			}
		);

		$this->assertStringContainsString( 'PAGE-LIST-CAP-TITLE-7731', $html );
		$this->assertStringContainsString( 'CONTROL-PAGE-LIST-CAP', $html );
		$this->assertContains( 100, $sizes, 'The page query must run with 100.' );
		$this->assertNotContains( -1, $sizes, 'The page query must not run with -1.' );
	}

	/**
	 * The page rule on its own: posts_per_page 0, -1, 500, a non-number or an absent value becomes 100; 1 to 100 is kept.
	 * nopaging is set to false when present. A value that is not an array is returned unchanged.
	 */
	public function test_the_page_query_rule_caps_posts_per_page_and_clears_nopaging(): void {
		$method = new \ReflectionMethod( \Steadhand\Abilities\GetRendered::class, 'pages_query_args' );

		$cases = array(
			array( -1, 100 ),
			array( 0, 100 ),
			array( 500, 100 ),
			array( 'abc', 100 ),
			array( 7, 7 ),
			array( '7', 7 ),
		);
		foreach ( $cases as [ $input, $expected ] ) {
			$args = $method->invoke( null, array( 'posts_per_page' => $input ) );
			$this->assertSame( $expected, $args['posts_per_page'], 'posts_per_page ' . wp_json_encode( $input ) . ' must become ' . $expected . '.' );
		}

		$this->assertSame( 100, $method->invoke( null, array() )['posts_per_page'], 'An absent posts_per_page must become 100.' );
		$this->assertFalse(
			$method->invoke(
				null,
				array(
					'posts_per_page' => 5,
					'nopaging'       => true,
				)
			)['nopaging'],
			'nopaging must be cleared.'
		);
		$this->assertArrayNotHasKey( 'nopaging', $method->invoke( null, array( 'posts_per_page' => 5 ) ), 'An absent nopaging must not be added.' );
		$this->assertSame( 'not an array', $method->invoke( null, 'not an array' ), 'A value that is not an array is returned unchanged.' );
	}

	/**
	 * A terms query whose perPage is 0, -1, 500, a string that is not a number, an array, or absent is omitted, so its
	 * term name does not render. A perPage of 10 is the control. The term is in the category taxonomy, which is allowed.
	 */
	public function test_a_terms_query_whose_per_page_is_not_bounded_renders_no_term(): void {
		$this->require_block( 'core/terms-query' );
		$this->require_block( 'core/term-template' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'TERMS-CAP-NAME-7731', 'TERMS-CAP-DESC-7731' );

		$base   = array(
			'taxonomy'   => 'category',
			'order'      => 'asc',
			'orderBy'    => 'name',
			'include'    => array(),
			'hideEmpty'  => false,
			'showNested' => false,
			'inherit'    => false,
		);
		$render = function ( array $query ): string {
			return $this->rendered(
				'<!-- wp:terms-query ' . wp_json_encode( array( 'termQuery' => $query ) ) . ' --><div class="wp-block-terms-query"><!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template --></div><!-- /wp:terms-query -->'
				. "\n\n" . $this->paragraph( 'CONTROL-TERMS-CAP' )
			);
		};

		$cases = array(
			'zero'     => array( 'perPage', 0 ),
			'negative' => array( 'perPage', -1 ),
			'large'    => array( 'perPage', 500 ),
			'text'     => array( 'perPage', 'abc' ),
			'array'    => array( 'perPage', array( 10 ) ),
		);
		foreach ( $cases as $label => [ $key, $value ] ) {
			$query         = $base;
			$query[ $key ] = $value;
			$html          = $render( $query );

			$this->assertStringNotContainsString( 'TERMS-CAP-NAME-7731', $html, "perPage $label must omit the terms query." );
			$this->assertStringContainsString( 'CONTROL-TERMS-CAP', $html );
		}

		$html = $render( $base );
		$this->assertStringNotContainsString( 'TERMS-CAP-NAME-7731', $html, 'A terms query with no perPage must be omitted.' );
		$this->assertStringContainsString( 'CONTROL-TERMS-CAP', $html );

		$query            = $base;
		$query['perPage'] = 10;
		$html             = $render( $query );
		$this->assertStringContainsString( 'TERMS-CAP-NAME-7731', $html, 'The control: a perPage of 10 shows the term.' );
	}

	/**
	 * A term template with no terms query around it returns before any query runs, so it runs no term query. A terms query
	 * with perPage 10 runs one (the control).
	 */
	public function test_a_term_template_with_no_terms_query_runs_no_term_query(): void {
		$this->require_block( 'core/term-template' );
		$this->require_block( 'core/terms-query' );
		$this->act_as_agent();
		$this->assigned_term( 'category', 'STANDALONE-TERM-NAME-7731', 'STANDALONE-TERM-DESC-7731' );
		$standalone = $this->admin_post( array( 'post_content' => '<!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template -->' ) );
		$control    = $this->admin_post(
			array(
				'post_content' => '<!-- wp:terms-query {"termQuery":{"perPage":10,"taxonomy":"category","order":"asc","orderBy":"name","include":[],"hideEmpty":false,"showNested":false,"inherit":false}} --><div class="wp-block-terms-query"><!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template --></div><!-- /wp:terms-query -->',
			)
		);

		$standalone_queries = $this->term_query_count(
			function () use ( $standalone ): void {
				$this->output( self::TOOL_NAME, array( 'id' => $standalone ) );
			}
		);
		$control_queries    = $this->term_query_count(
			function () use ( $control ): void {
				$this->output( self::TOOL_NAME, array( 'id' => $control ) );
			}
		);

		$this->assertSame( 0, $standalone_queries, 'A stand-alone term template must run no term query.' );
		$this->assertGreaterThan( 0, $control_queries, 'The control: a terms query runs a term query.' );
	}

	/**
	 * A tag cloud whose numberOfTags is 0, 500 or not a number is omitted, so its tag does not render. Absent (core's 45)
	 * and 10 are the controls.
	 */
	public function test_a_tag_cloud_whose_number_of_tags_is_not_bounded_renders_no_tag(): void {
		$this->require_block( 'core/tag-cloud' );
		$this->act_as_agent();
		$this->assigned_term( 'post_tag', 'TAG-CLOUD-CAP-NAME-7731', 'TAG-CLOUD-CAP-DESC-7731' );

		foreach ( array( 0, 500, 'abc' ) as $number ) {
			$html = $this->rendered( '<!-- wp:tag-cloud ' . wp_json_encode( array( 'numberOfTags' => $number ) ) . ' /-->' . "\n\n" . $this->paragraph( 'CONTROL-TAG-CLOUD-CAP' ) );

			$this->assertStringNotContainsString( 'TAG-CLOUD-CAP-NAME-7731', $html, 'numberOfTags ' . wp_json_encode( $number ) . ' must omit the tag cloud.' );
			$this->assertStringContainsString( 'CONTROL-TAG-CLOUD-CAP', $html );
		}

		$absent = $this->rendered( '<!-- wp:tag-cloud /-->' );
		$this->assertStringContainsString( 'TAG-CLOUD-CAP-NAME-7731', $absent, 'An absent numberOfTags keeps core\'s default.' );

		$ten = $this->rendered( '<!-- wp:tag-cloud {"numberOfTags":10} /-->' );
		$this->assertStringContainsString( 'TAG-CLOUD-CAP-NAME-7731', $ten, 'A numberOfTags of 10 shows the tag.' );
	}

	/**
	 * Archive lists run with at most 100 rows. With 101 published posts, postbypost and alpha (the list and the dropdown)
	 * each print 100 post links, not 101. The dropdown has one placeholder option, so it has 101 option tags.
	 */
	public function test_archive_lists_print_at_most_one_hundred_posts_in_the_postbypost_and_alpha_types(): void {
		$this->require_block( 'core/archives' );
		$this->act_as_agent();
		self::factory()->post->create_many(
			101,
			array(
				'post_status' => 'publish',
				'post_title'  => 'ARCHIVE-CAP-POST-7731',
			)
		);

		$list = $this->rendered( '<!-- wp:archives {"type":"postbypost"} /-->' . "\n\n" . $this->paragraph( 'CONTROL-ARCHIVES-LIST' ) );
		$this->assertSame( 100, substr_count( $list, '<li>' ), 'A postbypost archive must list 100 posts.' );
		$this->assertStringContainsString( 'CONTROL-ARCHIVES-LIST', $list );

		$alpha = $this->rendered( '<!-- wp:archives {"type":"alpha","displayAsDropdown":true} /-->' . "\n\n" . $this->paragraph( 'CONTROL-ARCHIVES-DROPDOWN' ) );
		$this->assertSame( 101, substr_count( $alpha, '<option' ), 'An alpha dropdown must list 100 posts and its placeholder.' );
		$this->assertStringContainsString( 'CONTROL-ARCHIVES-DROPDOWN', $alpha );
	}

	/**
	 * A monthly archive still renders with the limit. Every post is in the current month, so the list has at least one row.
	 */
	public function test_a_monthly_archive_still_renders_with_the_limit(): void {
		$this->require_block( 'core/archives' );
		$this->act_as_agent();
		$this->admin_post( array( 'post_title' => 'MONTHLY-ARCHIVE-POST-7731' ) );

		$html = $this->rendered( '<!-- wp:archives /-->' . "\n\n" . $this->paragraph( 'CONTROL-ARCHIVES-MONTHLY' ) );

		$this->assertGreaterThan( 0, substr_count( $html, '<li>' ), 'A monthly archive must list at least one month.' );
		$this->assertStringContainsString( 'CONTROL-ARCHIVES-MONTHLY', $html );
	}

	/**
	 * Unthreaded comments with a reply chain of 30 comments: with thread_comments and page_comments off, the template lists
	 * all 30 comments, and each one asks for its children. Each children query names one parent and is flat, so no query has
	 * parent__in set, and the total is the main query plus one per listed comment, with a small constant. Without the fix
	 * every children query walked the rest of the chain, one query per level.
	 */
	public function test_unthreaded_comments_with_a_reply_chain_run_a_bounded_number_of_comment_queries(): void {
		$this->require_block( 'core/comments' );
		$this->require_block( 'core/comment-template' );
		$this->act_as_agent();
		$previous = $this->set_options(
			array(
				'thread_comments' => '0',
				'page_comments'   => '0',
			)
		);
		try {
			$host   = $this->admin_post(
				array(
					'comment_status' => 'open',
					'post_content'   => $this->comments_markup(),
				)
			);
			$parent = 0;
			for ( $i = 1; $i <= 30; $i++ ) {
				$parent = self::factory()->comment->create(
					array(
						'comment_post_ID'      => $host,
						'comment_parent'       => $parent,
						'comment_approved'     => '1',
						'comment_content'      => 'CHAIN-COMMENT-' . $i . '-7731',
						'comment_author'       => 'Probe Commenter',
						'comment_author_email' => 'probe-commenter@example.test',
						'comment_date_gmt'     => sprintf( '2020-01-%02d 00:00:00', $i ),
						'comment_date'         => sprintf( '2020-01-%02d 00:00:00', $i ),
					)
				);
			}

			$result = $this->rendered_recording_comment_queries( $host );
		} finally {
			$this->set_options( $previous );
		}

		$this->assertSame( 30, substr_count( $result['html'], 'CHAIN-COMMENT-' ), 'The template must list all 30 comments (the control).' );
		foreach ( $result['queries'] as $query ) {
			$this->assertEmpty( $query['parent__in'], 'No comment query may walk the reply tree with parent__in.' );
		}
		$this->assertLessThanOrEqual( 33, count( $result['queries'] ), 'The queries must be the main query plus one per listed comment, with a small constant.' );
	}

	/**
	 * Documents a side effect, it does not test a wanted behaviour. get_pages() takes the first 100 pages in core's order
	 * (menu_order, then title) and builds the tree from them. With 101 pages sorted before a parent, the parent and its child
	 * are both outside the first 100, so a page list with that parentPageID renders no child. The control is a paragraph: it
	 * shows that the post rendered, not that the page list did.
	 */
	public function test_documents_that_a_page_list_drops_a_child_whose_parent_is_past_the_first_hundred_pages(): void {
		$this->require_block( 'core/page-list' );
		$this->act_as_agent();
		for ( $i = 1; $i <= 101; $i++ ) {
			$this->admin_post(
				array(
					'post_type'  => 'page',
					'post_title' => 'AAA-FILLER-' . sprintf( '%03d', $i ),
				)
			);
		}
		$parent = $this->admin_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'ZZZ-PIN-PARENT-7731',
			)
		);
		$this->admin_post(
			array(
				'post_type'   => 'page',
				'post_title'  => 'ZZZ-PIN-CHILD-7731',
				'post_parent' => $parent,
			)
		);

		$html = $this->rendered( '<!-- wp:page-list {"parentPageID":' . $parent . '} /-->' . "\n\n" . $this->paragraph( 'CONTROL-PIN-PAGE-LIST' ) );

		$this->assertStringNotContainsString( 'ZZZ-PIN-CHILD-7731', $html, 'The child is outside the first 100 pages, so it is not listed.' );
		$this->assertStringContainsString( 'CONTROL-PIN-PAGE-LIST', $html );
	}
}
