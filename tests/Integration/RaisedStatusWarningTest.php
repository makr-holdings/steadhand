<?php
/**
 * Steadhand – Secure AI Agent Access for WordPress
 *
 * @package     Steadhand
 * @copyright   2026 MAKR Holdings LLC
 * @license     GPL-2.0-or-later
 * @link        https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Steadhand is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published
 * by the Free Software Foundation, either version 2 of the License, or (at your option) any later version.
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Capabilities;

/**
 * A save that starts at a draft-like status and that another plugin raises to a live status in its wp_insert_post_data filter. The
 * result of the call says so in its warnings, for update-post, edit-blocks and create-post (PostFields::raised_status_warning()). A save
 * that is not raised, and a call that asks for a live status itself, get no such warning.
 */
final class RaisedStatusWarningTest extends TrashTestCase {

	private const UPDATE_TOOL = 'steadhand-update-post';
	private const EDIT_TOOL   = 'steadhand-edit-blocks';
	private const CREATE_TOOL = 'steadhand-create-post';
	private const MARKER      = 'Another plugin on this site changed the status during the save';
	private const HIDDEN      = 'steadhand_unlisted';

	/**
	 * Content with two paragraphs, for the edit-blocks calls.
	 */
	private const CONTENT = "<!-- wp:paragraph -->\n<p>One</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Two</p>\n<!-- /wp:paragraph -->";

	/**
	 * Adds a filter that raises a save from one status to another, as another plugin's filter does. A future status also takes a date
	 * in the future, as a scheduled post has.
	 *
	 * @param string $from   The status the save holds.
	 * @param string $to     The status the save stores.
	 * @param int    $offset The date offset in seconds, for a future status, or 0.
	 */
	private function raise( string $from, string $to, int $offset = 0 ): void {
		$this->on(
			'wp_insert_post_data',
			static function ( array $data ) use ( $from, $to, $offset ): array {
				if ( $from === $data['post_status'] ) {
					$data['post_status'] = $to;
					if ( $offset > 0 ) {
						$data['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', time() + $offset );
						$data['post_date']     = get_date_from_gmt( $data['post_date_gmt'] );
					}
				}

				return $data;
			},
			10,
			1
		);
	}

	/**
	 * A draft post with the two-paragraph content, owned by the fixture administrator.
	 */
	private function draft(): int {
		return $this->admin_post(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Raised draft',
				'post_content' => self::CONTENT,
			)
		);
	}

	/**
	 * The warnings of a result that name the status another plugin set.
	 *
	 * @param string[] $warnings The warnings a call returned.
	 * @return string[]
	 */
	private function raised_warnings( array $warnings ): array {
		return array_values( array_filter( $warnings, static fn( string $warning ): bool => str_contains( $warning, self::MARKER ) ) );
	}

	protected function tearDown(): void {
		// WordPress has no unregister_post_status(); the registry is a global array, so the status the test registers is removed here.
		unset( $GLOBALS['wp_post_statuses'][ self::HIDDEN ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core has no unregister function for statuses.

		parent::tearDown();
	}

	/**
	 * Gives the agent the capabilities the calls below need.
	 */
	private function agent(): void {
		$this->act_as_agent(
			array(
				Capabilities::PUBLISH      => true,
				Capabilities::WRITE_DRAFTS => true,
			)
		);
	}

	/**
	 * Raised title-only update of a draft: the warning names the status the post now has.
	 *
	 * @dataProvider raised_statuses
	 *
	 * @param string $to     The status the plugin raises the save to.
	 * @param int    $offset The date offset for a future status, or 0.
	 */
	public function test_a_raised_title_only_update_of_a_draft_warns_that_the_post_is_now_live( string $to, int $offset ): void {
		$draft = $this->draft();
		$this->agent();
		$this->raise( 'draft', $to, $offset );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $draft,
				'title' => 'Raised title',
			)
		);

		$this->assertSame( $to, $out['status'], 'The post is stored at the raised status.' );
		$found = $this->raised_warnings( $out['warnings'] );
		$this->assertCount( 1, $found, 'One warning says another plugin changed the status.' );
		$this->assertStringContainsString( "the post is now $to,", $found[0] );
	}

	/**
	 * Raised edit-blocks save of a draft: the warning comes through the edit-blocks result as well.
	 */
	public function test_a_raised_edit_blocks_save_of_a_draft_warns_that_the_post_is_now_live(): void {
		$draft = $this->draft();
		$this->agent();
		$this->raise( 'draft', 'publish' );

		$out = $this->output_of(
			self::EDIT_TOOL,
			array(
				'id'         => $draft,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => "<!-- wp:paragraph -->\n<p>Changed</p>\n<!-- /wp:paragraph -->",
					),
				),
			)
		);

		$this->assertSame( 'publish', $out['status'], 'The post is stored at the raised status.' );
		$this->assertCount( 1, $this->raised_warnings( $out['warnings'] ), 'The edit-blocks result names the raised status once.' );
	}

	/**
	 * Raised create-post, asked for as a draft: the warning names the status the post now has.
	 */
	public function test_a_raised_create_asked_for_as_a_draft_warns_that_the_post_is_now_live(): void {
		$this->agent();
		$this->raise( 'draft', 'publish' );

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'   => 'Raised create',
				'content' => "<!-- wp:paragraph -->\n<p>Made</p>\n<!-- /wp:paragraph -->",
				'status'  => 'draft',
			)
		);

		$this->assertSame( 'publish', $out['status'], 'The new post is stored at the raised status.' );
		$this->assertCount( 1, $this->raised_warnings( $out['warnings'] ), 'The create result names the raised status once.' );
	}

	/**
	 * Control: the same title-only update, not raised, gives no such warning, and the post stays a draft.
	 */
	public function test_a_title_only_update_that_is_not_raised_gives_no_such_warning(): void {
		$draft = $this->draft();
		$this->agent();

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $draft,
				'title' => 'Not raised',
			)
		);

		$this->assertSame( 'draft', $out['status'] );
		$this->assertSame( array(), $this->raised_warnings( $out['warnings'] ) );
	}

	/**
	 * Control: the same edit-blocks save, not raised, gives no such warning.
	 */
	public function test_an_edit_blocks_save_that_is_not_raised_gives_no_such_warning(): void {
		$draft = $this->draft();
		$this->agent();

		$out = $this->output_of(
			self::EDIT_TOOL,
			array(
				'id'         => $draft,
				'operations' => array(
					array(
						'op'     => 'replace',
						'path'   => '1',
						'name'   => 'core/paragraph',
						'markup' => "<!-- wp:paragraph -->\n<p>Changed</p>\n<!-- /wp:paragraph -->",
					),
				),
			)
		);

		$this->assertSame( 'draft', $out['status'] );
		$this->assertSame( array(), $this->raised_warnings( $out['warnings'] ) );
	}

	/**
	 * Control: the same create, asked for as a draft and not raised, gives no such warning.
	 */
	public function test_a_create_that_is_not_raised_gives_no_such_warning(): void {
		$this->agent();

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'   => 'Not raised create',
				'content' => "<!-- wp:paragraph -->\n<p>Made</p>\n<!-- /wp:paragraph -->",
				'status'  => 'draft',
			)
		);

		$this->assertSame( 'draft', $out['status'] );
		$this->assertSame( array(), $this->raised_warnings( $out['warnings'] ) );
	}

	/**
	 * A call that asks for publish itself, and gets it: no warning. The save already holds publish when it reaches the filter, so no plugin
	 * raises it here, and the call asked for a live status, so it did not ask for a draft.
	 */
	public function test_an_update_that_asks_for_publish_gives_no_such_warning(): void {
		$draft = $this->draft();
		$this->agent();
		$this->raise( 'draft', 'publish' );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'     => $draft,
				'title'  => 'Asked live',
				'status' => 'publish',
			)
		);

		$this->assertSame( 'publish', $out['status'] );
		$this->assertSame( array(), $this->raised_warnings( $out['warnings'] ), 'A call that asked for a live status gets no raised-status warning.' );
	}

	/**
	 * A call that asks for a live status and is given a live one: no warning for the same reason as above, for a create too.
	 */
	public function test_a_create_that_asks_for_publish_gives_no_such_warning(): void {
		$this->agent();

		$out = $this->output_of(
			self::CREATE_TOOL,
			array(
				'title'   => 'Asked live create',
				'content' => "<!-- wp:paragraph -->\n<p>Made</p>\n<!-- /wp:paragraph -->",
				'status'  => 'publish',
			)
		);

		$this->assertSame( 'publish', $out['status'] );
		$this->assertSame( array(), $this->raised_warnings( $out['warnings'] ) );
	}

	/**
	 * A raise to a live status a plugin registers as not public and not private: the warning still names the status, and says the status
	 * may not be seen on the site, rather than that the post may be seen.
	 */
	public function test_a_raise_to_a_registered_status_that_is_not_public_says_to_check_what_it_means(): void {
		register_post_status(
			self::HIDDEN,
			array(
				'public'  => false,
				'private' => false,
			)
		);

		$draft = $this->draft();
		$this->agent();
		$this->raise( 'draft', self::HIDDEN );

		$out = $this->output_of(
			self::UPDATE_TOOL,
			array(
				'id'    => $draft,
				'title' => 'Raised hidden',
			)
		);

		$this->assertSame( self::HIDDEN, $out['status'], 'The post is stored at the raised status.' );
		$found = $this->raised_warnings( $out['warnings'] );
		$this->assertCount( 1, $found, 'One warning says another plugin changed the status.' );
		$this->assertSame(
			'Another plugin on this site changed the status during the save: the post is now ' . self::HIDDEN . ', not the draft status this call saved it with. Check what that status means on this site.',
			$found[0]
		);
		$this->assertStringNotContainsString( 'may be seen', $found[0] );
	}

	/**
	 * The live statuses a raise can give, with the date offset a future status needs.
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	public static function raised_statuses(): array {
		return array(
			'publish' => array( 'publish', 0 ),
			'future'  => array( 'future', 3600 ),
			'private' => array( 'private', 0 ),
		);
	}
}
