<?php
/**
 * Undo, snapshot and term reads that are checked before a write: a cached object that differs from its stored row, or another
 * term, revision or row, is refused, and nothing wrong is written.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Tests\Integration;

use Steadhand\Abilities\UndoChange;
use Steadhand\Admin\UndoEntry;
use Steadhand\Admin\UndoHandler;
use Steadhand\Capabilities;
use Steadhand\Log\DbLogger;
use Steadhand\Log\Schema;
use Steadhand\Pipeline\PostWriter;
use Steadhand\Pipeline\Snapshots;
use Steadhand\Pipeline\TermWriter;

/**
 * Covers the confirmed reads of the administrator's undo (UndoEntry), the agent's undo (UndoChange), the snapshots, holds_text()
 * and the term-ID checks of TermWriter and set-post-terms. Every negative test poisons the object cache, or rewrites a read, so
 * that the read returns something other than the stored row, and then checks the outcome and the stored state.
 */
final class UndoAndTermReadsBatchTest extends PostWriteTestCase {

	use BlanksReads;

	private const UNDO_TOOL  = 'steadhand-undo-change';
	private const UNDO       = 'steadhand/undo-change';
	private const UPDATE     = 'steadhand-update-post';
	private const TERMS_TOOL = 'steadhand-set-post-terms';

	/** The refusal for a saved state that cannot be confirmed (UndoRules::saved_revision() and the rules above it), as both undo paths give it. */
	private const NO_SAVED_STATE = 'This change has no saved state that Steadhand can restore, so it cannot be undone. Nothing was changed.';

	/** The refusal for a state that names a term that is no longer usable. */
	private const RESTORE_BLOCKED = 'Steadhand cannot undo this change, because the state it would restore is no longer valid: a term or image it names is missing or not usable, or the post can no longer hold it. Nothing was changed.';

	/** The administrator's undo notice codes (UndoHandler::code_for()). */
	private const DONE         = 'done';
	private const NOT_UNDOABLE = 'not_undoable';

	/**
	 * The die handler this file adds, removed in tearDown.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $die_filter = null;

	protected function setUp(): void {
		parent::setUp();

		// A test double: a die in the admin handler throws, so a refused request cannot print a page.
		$handler          = static function ( $message ): void {
			throw new \WPDieException( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double; the message is never printed.
		};
		$this->die_filter = static fn() => $handler;
		add_filter( 'wp_die_handler', $this->die_filter, PHP_INT_MAX );
	}

	protected function tearDown(): void {
		remove_all_filters( 'query' );
		if ( null !== $this->die_filter ) {
			remove_filter( 'wp_die_handler', $this->die_filter, PHP_INT_MAX );
		}
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tearDown();
	}

	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * A draft by the administrator with a known title, content and excerpt.
	 *
	 * @param array<string, mixed> $fields Overrides.
	 */
	private function fixture( array $fields = array() ): int {
		return $this->admin_post(
			array_merge(
				array(
					'post_status'  => 'draft',
					'post_title'   => 'Before title',
					'post_content' => self::paragraph( 'Before' ),
					'post_excerpt' => 'Before excerpt',
				),
				$fields
			)
		);
	}

	/**
	 * The fields of the text change the undo tests make: the title, content and excerpt that replace the fixture's.
	 *
	 * @return array<string, string>
	 */
	private static function after_fields(): array {
		return array(
			'title'   => 'After title',
			'content' => self::paragraph( 'After' ),
			'excerpt' => 'After excerpt',
		);
	}

	/**
	 * Makes a text change as the agent with update-post, and returns the change-log entry it wrote.
	 *
	 * @param int                  $post   Post ID.
	 * @param array<string, mixed> $fields Fields to send.
	 */
	private function agent_text_change( int $post, array $fields ): int {
		$agent = $this->act_as_agent();
		$this->output_of( self::UPDATE, array( 'id' => $post ) + $fields );

		return (int) $this->latest_row( $agent )['id'];
	}

	/**
	 * Sets the tags of a post as the agent with set-post-terms, and returns the change-log entry it wrote. The agent stays the
	 * current user, so that its undo of the entry is the caller's own.
	 *
	 * @param int   $post  Post ID.
	 * @param int[] $terms Term IDs to set.
	 */
	private function agent_terms_change( int $post, array $terms ): int {
		$agent = $this->act_as_agent();
		$this->output_of(
			self::TERMS_TOOL,
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => $terms,
				'mode'     => 'replace',
			)
		);

		return (int) $this->latest_row( $agent )['id'];
	}

	/**
	 * Calls undo-change as the current user, through the pipeline, and returns the result.
	 *
	 * @param int $entry Change-log entry ID.
	 */
	private function agent_undo( int $entry ): mixed {
		return $this->execute_ability( self::UNDO, array( 'id' => $entry ) );
	}

	/**
	 * Posts the administrator's undo form through UndoHandler::process(), as the current user, and returns the redirect URL.
	 *
	 * @param int $entry Change-log entry ID.
	 */
	private function admin_undo( int $entry ): string {
		wp_set_current_user( $this->admin_id() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'action'   => UndoHandler::ACTION,
			'entry'    => (string) $entry,
			'_wpnonce' => wp_create_nonce( UndoHandler::NONCE_PREFIX . $entry ),
		);
		$_REQUEST                  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture: the request the handler reads.

		$logger  = new DbLogger();
		$handler = new UndoHandler( new \Steadhand\Pipeline\Pipeline( $logger ), $logger );

		return $handler->process();
	}

	/**
	 * The undo notice code in a redirect URL of the administrator's undo.
	 *
	 * @param string $url Redirect URL.
	 */
	private static function notice_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return (string) ( $query['undo'] ?? '' );
	}

	/**
	 * Whether the change-log entry is marked as undone.
	 *
	 * @param int $entry Entry ID.
	 */
	private function entry_is_marked( int $entry ): bool {
		global $wpdb;

		return 0 !== (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reads the change-log row directly.
			$wpdb->prepare( 'SELECT undone_by FROM %i WHERE id = %d', Schema::table(), $entry )
		);
	}

	/**
	 * The post's tag IDs, ascending.
	 *
	 * @param int $post Post ID.
	 * @return int[]
	 */
	private function tag_ids( int $post ): array {
		$ids = array_map( 'intval', (array) wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) ) );
		sort( $ids, SORT_NUMERIC );

		return $ids;
	}

	private function tag( string $name ): int {
		return (int) self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => $name,
			)
		);
	}

	/**
	 * Replaces the object cache entry of a post with a copy that holds the given fields, as another object would. The copy is what
	 * get_post() returns from now on, until the cache is cleaned.
	 *
	 * @param int                  $id     Post ID.
	 * @param array<string, mixed> $fields Fields the copy holds.
	 */
	private function poison_post( int $id, array $fields ): void {
		$object = clone get_post( $id );
		foreach ( $fields as $field => $value ) {
			$object->$field = $value;
		}
		wp_cache_set( $id, $object, 'posts' );
	}

	/**
	 * Counts the revisions of a post whose content is the given text.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content Content.
	 */
	private function revisions_with_content( int $post_id, string $content ): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test counts the revision rows directly.
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = %d AND post_content = %s", $post_id, $content ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is core's.
		);
	}

	/**
	 * A deleted term, with the post holding the second tag: the change-log state names the first (now deleted) term, and the
	 * object cache for that ID is then made to return the second term, as another object would.
	 *
	 * @return array{post: int, first: int, second: int, entry: int}
	 */
	private function terms_undo_fixture(): array {
		$first  = $this->tag( 'Gone' );
		$second = $this->tag( 'Kept' );
		$post   = $this->fixture();
		wp_set_object_terms( $post, array( $first ), 'post_tag', false );

		$entry = $this->agent_terms_change( $post, array( $second ) );
		$this->assertSame( array( $second ), $this->tag_ids( $post ), 'The change must have been made.' );

		wp_delete_term( $first, 'post_tag' );
		wp_cache_set( $first, get_term( $second, 'post_tag' ), 'terms' );
		$this->assertSame( $second, (int) get_term( $first, 'post_tag' )->term_id, 'The cache must now return the other term for the deleted ID.' );

		return array(
			'post'   => $post,
			'first'  => $first,
			'second' => $second,
			'entry'  => $entry,
		);
	}


	public function test_admin_text_undo_control_restores_the_before_text(): void {
		$post  = $this->fixture();
		$entry = $this->agent_text_change( $post, self::after_fields() );

		$url = $this->admin_undo( $entry );

		$this->assertSame( self::DONE, self::notice_of( $url ), 'The undo must succeed.' );
		$restored = get_post( $post );
		$this->assertSame( 'Before title', $restored->post_title );
		$this->assertSame( self::paragraph( 'Before' ), $restored->post_content );
		$this->assertSame( 'Before excerpt', $restored->post_excerpt );
		$this->assertTrue( $this->entry_is_marked( $entry ) );
	}

	public function test_admin_text_undo_refuses_a_before_revision_the_cache_holds_with_other_text(): void {
		$post   = $this->fixture();
		$entry  = $this->agent_text_change( $post, self::after_fields() );
		$before = (int) $this->latest_row( get_current_user_id() )['snapshot_id'];

		$this->poison_post(
			$before,
			array(
				'post_content' => self::paragraph( 'Poisoned' ),
				'post_title'   => 'Poisoned title',
			)
		);
		$this->assertSame( 'Poisoned title', get_post( $before )->post_title, 'The cache must return the other text.' );

		$url = $this->admin_undo( $entry );

		$this->assertSame( self::NOT_UNDOABLE, self::notice_of( $url ), 'An unconfirmed revision is refused.' );
		$this->assertSame( 'After title', get_post( $post )->post_title, 'Nothing is restored from the poisoned revision.' );
		$this->assertSame( self::paragraph( 'After' ), get_post( $post )->post_content );
		$this->assertFalse( $this->entry_is_marked( $entry ), 'A refused undo does not mark the entry.' );
	}

	public function test_admin_text_undo_refuses_an_after_revision_the_cache_holds_with_other_text(): void {
		$post  = $this->fixture();
		$entry = $this->agent_text_change( $post, self::after_fields() );
		$after = (int) $this->latest_row( get_current_user_id() )['after_snapshot_id'];

		$this->poison_post( $after, array( 'post_title' => 'Poisoned after title' ) );
		$this->assertSame( 'Poisoned after title', get_post( $after )->post_title );

		$url = $this->admin_undo( $entry );

		$this->assertSame( self::NOT_UNDOABLE, self::notice_of( $url ) );
		$this->assertSame( 'After title', get_post( $post )->post_title, 'Nothing is restored.' );
		$this->assertFalse( $this->entry_is_marked( $entry ) );
	}

	public function test_admin_text_undo_refuses_a_cached_revision_of_another_post(): void {
		$post = $this->fixture();

		$other = $this->fixture( array( 'post_title' => 'Other post' ) );

		$entry = $this->agent_text_change( $post, array( 'title' => 'After title' ) );

		$before = (int) $this->latest_row( get_current_user_id() )['snapshot_id'];

		// Another post's revision, stored under this revision's ID in the cache.
		$foreign = wp_save_post_revision( $other );
		$this->assertIsInt( $foreign );

		$object     = clone get_post( $foreign );
		$object->ID = $before;
		wp_cache_set( $before, $object, 'posts' );
		$this->assertSame( $other, (int) get_post( $before )->post_parent, 'The cache must return the other post\'s revision.' );

		$url = $this->admin_undo( $entry );

		$this->assertSame( self::NOT_UNDOABLE, self::notice_of( $url ) );
		$this->assertSame( 'After title', get_post( $post )->post_title, 'Nothing of the other post is restored.' );
		$this->assertFalse( $this->entry_is_marked( $entry ) );
	}

	public function test_admin_terms_undo_refuses_a_saved_term_the_cache_returns_as_another_term(): void {
		$fixture = $this->terms_undo_fixture();

		$url = $this->admin_undo( $fixture['entry'] );

		$this->assertSame( self::NOT_UNDOABLE, self::notice_of( $url ), 'A saved term that is not the term asked for is refused.' );
		$this->assertSame( array( $fixture['second'] ), $this->tag_ids( $fixture['post'] ), 'The post keeps its terms.' );
		$this->assertFalse( $this->entry_is_marked( $fixture['entry'] ) );
	}


	public function test_agent_text_undo_control_restores_the_before_text(): void {
		$post  = $this->fixture();
		$entry = $this->agent_text_change( $post, array( 'title' => 'After title' ) );

		$result = $this->output_of( self::UNDO_TOOL, array( 'id' => $entry ) );

		$this->assertTrue( $result['undone'] );
		$this->assertSame( 'Before title', get_post( $post )->post_title );
	}

	public function test_agent_text_undo_refuses_a_before_revision_the_cache_holds_with_other_text(): void {
		$post   = $this->fixture();
		$entry  = $this->agent_text_change( $post, array( 'title' => 'After title' ) );
		$before = (int) $this->latest_row( get_current_user_id() )['snapshot_id'];

		$this->poison_post(
			$before,
			array(
				'post_content' => self::paragraph( 'Poisoned' ),
				'post_title'   => 'Poisoned title',
			)
		);
		$this->assertSame( 'Poisoned title', get_post( $before )->post_title );

		$result = $this->tool_result( self::UNDO_TOOL, array( 'id' => $entry ) );

		$this->assertTrue( $result['isError'], 'The undo must be refused.' );
		$this->assertSame( self::NO_SAVED_STATE, $this->refusal_text( $result ) );
		$this->assertSame( 'After title', get_post( $post )->post_title, 'Nothing is restored from the poisoned revision.' );
		$this->assertSame( self::paragraph( 'Before' ), get_post( $post )->post_content );
		$this->assertFalse( $this->entry_is_marked( $entry ) );
	}

	public function test_agent_text_undo_refuses_an_after_revision_the_cache_holds_with_other_text(): void {
		$post  = $this->fixture();
		$entry = $this->agent_text_change( $post, array( 'title' => 'After title' ) );
		$after = (int) $this->latest_row( get_current_user_id() )['after_snapshot_id'];

		$this->poison_post( $after, array( 'post_title' => 'Poisoned after title' ) );
		$this->assertSame( 'Poisoned after title', get_post( $after )->post_title );

		$result = $this->tool_result( self::UNDO_TOOL, array( 'id' => $entry ) );

		$this->assertTrue( $result['isError'] );
		$this->assertSame( self::NO_SAVED_STATE, $this->refusal_text( $result ) );
		$this->assertSame( 'After title', get_post( $post )->post_title );
		$this->assertFalse( $this->entry_is_marked( $entry ) );
	}

	public function test_agent_text_undo_refuses_a_cached_revision_of_another_post(): void {
		$post   = $this->fixture();
		$other  = $this->fixture( array( 'post_title' => 'Other post' ) );
		$entry  = $this->agent_text_change( $post, array( 'title' => 'After title' ) );
		$before = (int) $this->latest_row( get_current_user_id() )['snapshot_id'];

		$foreign    = wp_save_post_revision( $other );
		$object     = clone get_post( $foreign );
		$object->ID = $before;
		wp_cache_set( $before, $object, 'posts' );

		$result = $this->tool_result( self::UNDO_TOOL, array( 'id' => $entry ) );

		$this->assertTrue( $result['isError'] );
		$this->assertSame( 'After title', get_post( $post )->post_title, 'Nothing of the other post is restored.' );
		$this->assertFalse( $this->entry_is_marked( $entry ) );
	}

	public function test_agent_terms_undo_refuses_a_saved_term_the_cache_returns_as_another_term(): void {
		$fixture = $this->terms_undo_fixture();

		$result = $this->tool_result( self::UNDO_TOOL, array( 'id' => $fixture['entry'] ) );

		$this->assertTrue( $result['isError'], 'The undo must be refused.' );
		$this->assertSame( self::RESTORE_BLOCKED, $this->refusal_text( $result ) );
		$this->assertSame( array( $fixture['second'] ), $this->tag_ids( $fixture['post'] ), 'The post keeps its terms.' );
		$this->assertFalse( $this->entry_is_marked( $fixture['entry'] ) );
	}


	public function test_set_post_terms_control_adds_the_terms_and_keeps_the_others(): void {
		$first  = $this->tag( 'One' );
		$second = $this->tag( 'Two' );
		$post   = $this->fixture();
		wp_set_object_terms( $post, array( $first ), 'post_tag', false );

		$this->act_as_agent();
		$out = $this->output_of(
			self::TERMS_TOOL,
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => array( $second ),
				'mode'     => 'add',
			)
		);

		$this->assertTrue( $out['changed'] );
		$this->assertSame( array( min( $first, $second ), max( $first, $second ) ), $this->tag_ids( $post ), 'Add keeps the stored terms and adds the new one.' );
	}

	public function test_set_post_terms_refuses_a_term_the_cache_returns_as_another_term_and_writes_nothing(): void {
		$gone = $this->tag( 'Gone' );

		$kept = $this->tag( 'Kept' );

		$post = $this->fixture();

		wp_set_object_terms( $post, array( $kept ), 'post_tag', false );
		wp_delete_term( $gone, 'post_tag' );
		wp_cache_set( $gone, get_term( $kept, 'post_tag' ), 'terms' );

		$this->act_as_agent();
		$result = $this->tool_result(
			self::TERMS_TOOL,
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => array( $gone ),
				'mode'     => 'replace',
			)
		);

		$this->assertTrue( $result['isError'], 'A term that is not the one asked for is refused.' );
		// The call's own input check refuses it, with its taxonomy text, before the writer is reached.
		$this->assertStringContainsString( 'is not a term of the taxonomy post_tag', $this->refusal_text( $result ) );
		$this->assertSame( array( $kept ), $this->tag_ids( $post ), 'Nothing is written.' );
	}

	public function test_term_writer_refuses_a_term_the_cache_returns_as_another_term_and_writes_nothing(): void {
		$gone = $this->tag( 'Gone' );
		$kept = $this->tag( 'Kept' );
		$post = $this->fixture();
		wp_set_object_terms( $post, array( $kept ), 'post_tag', false );
		wp_delete_term( $gone, 'post_tag' );
		wp_cache_set( $gone, get_term( $kept, 'post_tag' ), 'terms' );

		$this->act_as_agent();
		$result = $this->in_write(
			static fn(): mixed => TermWriter::set( $post, 'post_tag', array( $gone ), array( $kept ), static fn(): bool => true )
		);

		$this->assertWPError( $result, 'The writer must refuse a term that is not the one asked for.' );
		$this->assertSame( 'steadhand_invalid_input', $result->get_error_code() );
		$this->assertSame( array( $kept ), $this->tag_ids( $post ), 'Nothing is written.' );
	}


	public function test_a_write_records_a_before_and_after_revision_of_the_post(): void {
		$post  = $this->fixture();
		$entry = $this->agent_text_change( $post, array( 'title' => 'After title' ) );
		$row   = $this->latest_row( get_current_user_id() );

		$this->assertSame( $entry, (int) $row['id'] );
		$this->assertGreaterThan( 0, (int) $row['snapshot_id'] );
		$this->assertGreaterThan( (int) $row['snapshot_id'], (int) $row['after_snapshot_id'] );
		$this->assertSame( 'revision', get_post( (int) $row['snapshot_id'] )->post_type );
		$this->assertSame( $post, (int) get_post( (int) $row['after_snapshot_id'] )->post_parent );
	}

	public function test_post_revision_names_no_revision_for_a_cached_post_that_differs_from_its_row(): void {
		$post = $this->fixture(
			array(
				'post_title'   => 'Stored title',
				'post_content' => self::paragraph( 'Stored' ),
				'post_excerpt' => 'Stored excerpt',
			)
		);
		$old  = wp_save_post_revision( $post );

		$this->assertIsInt( $old, 'The fixture revision must be made.' );

		// The row changes without a revision, as another request would. The cache still holds the text of the old revision.
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request's change, with no revision.
			$wpdb->posts,
			array(
				'post_title'   => 'Row title',
				'post_content' => self::paragraph( 'Row' ),
				'post_excerpt' => 'Row excerpt',
			),
			array( 'ID' => $post )
		);
		$this->poison_post(
			$post,
			array(
				'post_title'   => 'Stored title',
				'post_content' => self::paragraph( 'Stored' ),
				'post_excerpt' => 'Stored excerpt',
			)
		);
		$this->act_as_agent();

		$snapshot = $this->in_write( static fn(): int => Snapshots::post_revision( $post ) );

		$this->assertSame( 0, $snapshot, 'The old revision is not named for a row it does not match.' );
		$this->assertSame( 'Row title', $this->row( $post )['post_title'], 'The stored row is not changed.' );
	}

	public function test_post_revision_fails_closed_when_the_revision_listing_cannot_be_read(): void {
		$post = $this->fixture();
		$this->act_as_agent();

		$blanked = 0;
		add_filter(
			'query',
			static function ( $query ) use ( &$blanked ): string {
				$query = (string) $query;
				if ( ! str_contains( $query, 'steadhand:snapshot_revisions' ) ) {
					return $query;
				}
				++$blanked;

				return '';
			}
		);

		$snapshot = $this->in_write( static fn(): int => Snapshots::post_revision( $post ) );

		$this->assertGreaterThan( 0, $blanked, 'The fault must really have happened at the revision listing.' );
		$this->assertSame( 0, $snapshot, 'A snapshot is not named when the revision listing cannot be read.' );
	}

	public function test_holds_text_is_false_for_another_post_row_that_matches_the_text(): void {
		$post  = $this->fixture( array( 'post_title' => 'Post A title' ) );
		$other = $this->fixture( array( 'post_title' => 'Post B title' ) );
		$text  = $this->text_of_row( $other );

		$this->assertTrue( PostWriter::holds_text( $other, $text ), 'Control: the post holds its own text.' );

		$needle = 'WHERE ID = ' . $post;
		$to     = 'WHERE ID = ' . $other;
		$fired  = 0;
		add_filter(
			'query',
			static function ( $query ) use ( $needle, $to, &$fired ): string {
				$query = (string) $query;
				if ( str_contains( $query, 'post_title, post_content, post_excerpt FROM' ) && str_contains( $query, $needle ) ) {
					++$fired;

					return str_replace( $needle, $to, $query );
				}

				return $query;
			}
		);

		$this->assertFalse( PostWriter::holds_text( $post, $text ), 'A row that is not this post\'s does not hold its text.' );
		$this->assertGreaterThan( 0, $fired, 'The fault must really have happened at the text read.' );
	}

	/**
	 * The title, content and excerpt of a post, from its row.
	 *
	 * @param int $post Post ID.
	 * @return array{post_title: string, post_content: string, post_excerpt: string}
	 */
	private function text_of_row( int $post ): array {
		$row = $this->row( $post );

		return array(
			'post_title'   => (string) $row['post_title'],
			'post_content' => (string) $row['post_content'],
			'post_excerpt' => (string) $row['post_excerpt'],
		);
	}

	/**
	 * Makes the post's text change, then runs the administrator's undo with the reads of one caller failing. Asserts that the fault
	 * happened, that the undo is not done, and that the post keeps the changed text.
	 *
	 * @param string $owner  Class of the caller whose reads fail.
	 * @param string $method Method of the caller.
	 * @param string $via    The function that runs the read.
	 */
	private function admin_text_undo_with_failed_read( string $owner, string $method, string $via = 'confirmed_post' ): void {
		$post  = $this->fixture();
		$entry = $this->agent_text_change( $post, self::after_fields() );

		$this->blank_reads_from( 'steadhand:post_row', $owner, $method, $via );
		$url = $this->admin_undo( $entry );
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $this->blanked, 'The fault must really have happened at the read.' );
		$this->assertNotSame( self::DONE, self::notice_of( $url ), 'A post that cannot be confirmed is not undone.' );
		$this->assertSame( 'After title', $this->row( $post )['post_title'], 'Nothing is restored.' );
		$this->assertFalse( $this->entry_is_marked( $entry ), 'A refused undo does not mark the entry.' );
	}

	public function test_newest_revision_names_no_revision_whose_cached_object_holds_other_text_than_its_row(): void {
		global $wpdb;

		$post = $this->fixture( array( 'post_title' => 'X' ) );
		wp_set_current_user( $this->admin_id() );
		$revision = wp_save_post_revision( $post );
		$this->assertIsInt( $revision, 'The fixture revision must be made.' );

		// The row changes to T without a revision, as another request would. The cached revision says T, its stored row says X.
		$wpdb->update( $wpdb->posts, array( 'post_title' => 'T' ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request's change, with no revision.
		clean_post_cache( $post );
		$this->poison_post( $revision, array( 'post_title' => 'T' ) );
		$this->assertSame( 'T', get_post( $revision )->post_title, 'The cache must return the other text.' );
		$this->assertSame( 'X', $this->row( $revision )['post_title'], 'The stored revision holds X.' );

		$this->act_as_agent();
		add_filter( 'split_the_query', '__return_true' );
		try {
			$snapshot = $this->in_write( static fn(): int => Snapshots::post_revision( $post ) );
		} finally {
			remove_filter( 'split_the_query', '__return_true' );
		}

		$this->assertSame( 0, $snapshot, 'The revision whose stored row holds X is not named for a post that holds T.' );
		$this->assertSame( 'T', $this->row( $post )['post_title'], 'The post row is not changed.' );
	}

	public function test_newest_revision_stops_at_a_revision_its_cached_object_does_not_confirm(): void {
		$post = $this->fixture( array( 'post_title' => 'Same text' ) );
		wp_set_current_user( $this->admin_id() );
		$older = _wp_put_post_revision( $post );
		$newer = _wp_put_post_revision( $post );
		$this->assertIsInt( $older, 'The older revision must be made.' );
		$this->assertIsInt( $newer, 'The newer revision must be made.' );

		// Both revisions hold the post's text. The newer one's cached object has another author, so it does not confirm against its row,
		// and the older revision, which holds the same text, is not taken in its place.
		$this->poison_post( $newer, array( 'post_author' => '77' ) );
		$this->assertSame( '77', get_post( $newer )->post_author, 'The cache must return the other author.' );

		$this->act_as_agent();
		add_filter( 'split_the_query', '__return_true' );
		try {
			$snapshot = $this->in_write( static fn(): int => Snapshots::post_revision( $post ) );
		} finally {
			remove_filter( 'split_the_query', '__return_true' );
		}

		$this->assertSame( 0, $snapshot, 'An unconfirmed newest revision stops the search: nothing is named, not the older revision either.' );
	}

	public function test_snapshot_names_no_after_revision_when_its_before_revision_cannot_be_read(): void {
		$post  = $this->fixture();
		$agent = $this->act_as_agent();

		$this->blank_reads_from( 'steadhand:post_row', Snapshots::class, 'after_revision' );
		$this->output_of(
			self::UPDATE,
			array(
				'id'    => $post,
				'title' => 'After title',
			)
		);
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $this->blanked, 'The fault must really have happened at the before-revision read.' );
		$this->assertSame( 0, (int) $this->latest_row( $agent )['after_snapshot_id'], 'No after-revision is named, so the change cannot be undone.' );
	}

	public function test_undo_change_refuses_when_the_current_post_read_fails_and_writes_nothing(): void {
		$post  = $this->fixture();
		$entry = $this->agent_text_change( $post, self::after_fields() );

		$this->blank_reads_from( 'steadhand:post_row', UndoChange::class, 'restore_text' );
		$result = $this->agent_undo( $entry );
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $this->blanked, 'The fault must really have happened at the current-post read.' );
		$this->assertWPError( $result, 'A post that cannot be confirmed is refused.' );
		$this->assertSame( self::NO_SAVED_STATE, $result->get_error_message() );
		$this->assertSame( 'After title', $this->row( $post )['post_title'], 'Nothing is restored.' );
		$this->assertFalse( $this->entry_is_marked( $entry ) );
	}

	public function test_undo_change_refuses_a_terms_undo_when_the_post_type_read_fails_and_writes_nothing(): void {
		$first  = $this->tag( 'One' );
		$second = $this->tag( 'Two' );
		$post   = $this->fixture();
		wp_set_object_terms( $post, array( $first ), 'post_tag', false );
		$entry = $this->agent_terms_change( $post, array( $second ) );

		$this->blank_reads_from( 'steadhand:post_row', UndoChange::class, 'post_type_allowed' );
		$result = $this->agent_undo( $entry );
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $this->blanked, 'The fault must really have happened at the post-type read.' );
		$this->assertWPError( $result, 'A post type that cannot be confirmed is refused.' );
		$this->assertSame( array( $second ), $this->tag_ids( $post ), 'The post keeps its terms.' );
		$this->assertFalse( $this->entry_is_marked( $entry ) );
	}

	public function test_administrator_undo_refuses_when_the_post_read_fails_at_the_check(): void {
		$this->admin_text_undo_with_failed_read( UndoEntry::class, 'check' );
	}

	public function test_administrator_undo_refuses_when_a_revision_read_fails_in_the_text_decision(): void {
		$this->admin_text_undo_with_failed_read( UndoEntry::class, 'text_decision', 'saved_revision' );
	}

	public function test_administrator_undo_refuses_when_a_revision_read_fails_in_the_restore(): void {
		$this->admin_text_undo_with_failed_read( UndoEntry::class, 'restore_text', 'saved_revision' );
	}

	public function test_administrator_undo_refuses_when_the_featured_image_read_fails_and_writes_nothing(): void {
		$before = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', 0 );
		$after  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', 0 );
		$post   = $this->fixture();
		set_post_thumbnail( $post, $before );
		$agent = $this->act_as_agent( array( Capabilities::MEDIA => true ) );
		$this->output_of(
			'steadhand-set-featured-image',
			array(
				'id'       => $post,
				'media_id' => $after,
			)
		);
		$entry = (int) $this->latest_row( $agent )['id'];

		$this->blank_reads_from( 'steadhand:post_row', UndoEntry::class, 'featured_decision' );
		$url = $this->admin_undo( $entry );
		$this->stop_blanking();

		$this->assertGreaterThan( 0, $this->blanked, 'The fault must really have happened at the image read.' );
		$this->assertNotSame( self::DONE, self::notice_of( $url ), 'An image that cannot be confirmed is not restored.' );
		$this->assertSame( $after, (int) get_post_thumbnail_id( $post ), 'The featured image is not changed.' );
		$this->assertFalse( $this->entry_is_marked( $entry ) );
	}
}
