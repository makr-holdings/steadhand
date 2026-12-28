<?php
/**
 * Maps WordPress's post capabilities to Steadhand's for dedicated agents, during Steadhand calls only.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

use Steadhand\Abilities\MediaReader;
use Steadhand\Log\CheckedRead;
use Steadhand\Pipeline\MenuRules;
use Steadhand\Pipeline\Pipeline;
use Steadhand\Pipeline\TrashRules;

defined( 'ABSPATH' ) || exit;

/**
 * The map_meta_cap mapping (SPEC §4.2, §14.1, D6). It covers read_post, edit_post, publish_post and delete_post.
 *
 * The mapping applies only when all of these hold: a Steadhand call is authorizing or executing (Pipeline::is_running()),
 * the capability is one of those four, the user is a dedicated agent (Agents::is_agent()), and a post ID is given.
 * Anything else returns the capabilities core chose. The agent role never holds WordPress's general editing capabilities,
 * so outside a Steadhand call the answers are core's own.
 *
 * edit_post and publish_post are mapped only inside a write call (Pipeline::is_write_call()). A read tool, such as
 * get-rendered, runs shortcodes and other code that may ask these questions, so inside a read they keep core's answer.
 * read_post is mapped in every Steadhand call.
 *
 * For a post that is missing, every mapped capability is refused. For a post in the trash, every mapped capability is refused
 * except delete_post inside steadhand/restore-post (see delete_post below). A post whose type is not allowed is refused too. An attachment is handled by the media rule for read_post and refused for the other three.
 *
 * A post type registered with map_meta_cap off is never allowed (PostTypes::allowed()), whatever the owner's filter says.
 * Core makes none of its per-post checks for such a type (author, status, privacy page), and for some of them core
 * renames the capability before this filter runs, so this layer would not see it. The allowlist is the real refusal.
 * The refusal in unmapped_refusal() is a second layer and is not reached through is_allowed() (SPEC §14.1).
 *
 * - read_post: steadhand_read.
 * - edit_post: steadhand_write_drafts for a draft, pending or auto-draft; steadhand_publish for a published, scheduled
 *   or private post; refused for any other status (see edit_capability()). A draft, pending or auto-draft post that carries the
 *   Customizer marker, or that a published classic menu item links to, needs steadhand_publish instead (edit_capability_for(); the
 *   rules are in SPEC §14.1).
 * - publish_post: steadhand_publish, whatever the status.
 * - delete_post: mapped only inside a write call of steadhand/trash-post or steadhand/restore-post (SPEC §5, §14.1). Everywhere
 *   else core's answer stands, and the agent role holds nothing that grants it, so it is refused.
 *   - trash-post, for a post that is not missing, not an attachment, of an allowed type, uses meta caps, is not in the trash
 *     and is not auto-draft: steadhand_trash AND the edit capability for the post (edit_capability_for()), both required. For
 *     a post core asks more of (a protected page, for one), or an auto-draft, or a status with no rule: refused. A protected
 *     page (the front page, the posts page, or the privacy policy page, TrashRules::protected_page()) is refused too, so the
 *     mapping refuses it even where core would not. A post in the trash is refused (do_not_allow), as for every other mapped
 *     capability.
 *   - restore-post, for a post in the trash that is not an attachment, is of an allowed type and uses meta caps, and that the
 *     calling user trashed through steadhand/trash-post while that trash is still the current one (TrashRules::own_trash()):
 *     steadhand_trash only, and only when core asks nothing more. Any other trashed post, whoever trashed it, is refused.
 *     This is the one exception to the rule that a trashed post is refused for every mapped capability. read_post, edit_post
 *     and publish_post stay refused for a trashed post in every call. For a post that is not in the trash, restore-post is
 *     refused.
 *   Anything else asked during either call is refused as well; the mapping never grants more than those capabilities.
 *
 * Classic menus (SPEC §5, the update-menu ability) have two branches, and only inside a write call of steadhand/update-menu
 * (is_menu_call()). Both grant steadhand_menus and steadhand_publish and nothing else. Core's answer for them is
 * edit_theme_options, which the agent role never holds, so the grant is what lets the call change a menu.
 * - assign_term on a classic menu term (the term is in nav_menu), when core's answer is exactly edit_theme_options.
 *   Core asks for that answer for any assign_term on a nav_menu term, so this is the only grant for a menu term.
 * - edit_post on a nav_menu_item whose status is publish or draft, that belongs to exactly one classic menu (MenuRules::menu_of()),
 *   and for which core asks nothing beyond the item type's own capabilities. Every other status, and every item in no menu
 *   or in two, is refused.
 * Every other capability on a menu or a menu item keeps the refusal it had: edit_term and delete_term on a menu,
 * read_post, publish_post and delete_post on a menu item, and edit_theme_options itself. A trashed menu item is refused.
 * edit_post_meta, add_post_meta and delete_post_meta on a menu item are refused for a dedicated agent during any Steadhand call, for
 * every key, because core derives them from edit_post. So are edit_comment and the comment meta capabilities on a comment of a menu
 * item (map_menu_comment()), which core derives from edit_post on the comment's post.
 *
 * Core's extra requirements survive. The mapping replaces the post type's own capabilities (every value in
 * get_post_type_object()->cap), and never anything stricter. If core asks for anything else as well, for example
 * manage_privacy_options for the privacy policy page, or a capability another plugin added, edit_post and publish_post
 * are refused.
 */
final class MetaCaps {

	/**
	 * The capabilities this class maps.
	 */
	private const MAPPED = array( 'read_post', 'edit_post', 'publish_post', 'delete_post' );

	/**
	 * What edit, publish and delete are refused with where the refusal is not a plain do_not_allow. Core's read_post check
	 * asks for edit_post when a post is neither public nor private and is not the agent's own, and it hands that answer
	 * back to read_post. A do_not_allow there would stop read_post as well, so a post that may be read would be refused.
	 * This name is held by no user, so the check fails exactly as it does for do_not_allow, and read_post still gets
	 * the answer its own rule gives.
	 */
	private const NO_GRANT = Capabilities::NO_GRANT;

	/**
	 * Statuses that edit_post maps to steadhand_write_drafts.
	 */
	private const DRAFT_STATUSES = array( 'draft', 'pending', 'auto-draft' );

	/**
	 * Statuses that edit_post maps to steadhand_publish.
	 */
	private const LIVE_STATUSES = array( 'publish', 'future', 'private' );

	/**
	 * The capabilities that only a write call may map (see the class comment).
	 */
	private const WRITE_ONLY = array( 'edit_post', 'publish_post' );

	/**
	 * The two abilities that may be granted delete_post, and only inside their write call (see the class comment).
	 */
	private const TRASH_ABILITY   = 'steadhand/trash-post';
	private const RESTORE_ABILITY = 'steadhand/restore-post';

	/**
	 * The ability that may be granted the classic menu branches (see the class comment). Its write call is the only one.
	 */
	private const MENU_ABILITY = 'steadhand/update-menu';

	/**
	 * The statuses of a classic menu item that the menu branch may grant edit_post for.
	 */
	private const MENU_ITEM_STATUSES = array( 'publish', 'draft' );

	/**
	 * The post meta capabilities. Core derives each from edit_post, so the classic menu grant would reach them too. They are refused
	 * for a classic menu item inside a Steadhand call (see map_menu_item_meta()).
	 */
	private const POST_META_CAPS = array( 'edit_post_meta', 'add_post_meta', 'delete_post_meta' );

	/**
	 * The comment capabilities. Core answers each from edit_post on the comment's post (edit_comment directly, and the comment meta
	 * capabilities through edit_comment), so the classic menu grant would reach a comment on a menu item. They are refused for such a
	 * comment inside a Steadhand call (see map_menu_comment()).
	 */
	private const COMMENT_CAPS = array( 'edit_comment', 'edit_comment_meta', 'add_comment_meta', 'delete_comment_meta' );

	/**
	 * The meta key WordPress's Customizer puts on the auto-draft stub of a menu's new page (and on the post it later saves as a draft).
	 * Its publish is driven by the changeset's list of stubs, not by this value, so the key alone is the marker.
	 */
	private const CUSTOMIZER_MARKER = '_customize_changeset_uuid';

	/**
	 * How many unpublished changesets the list lookup reads. With more, every draft-like post counts as a stub (see listed_stub_ids()).
	 */
	public const MAX_CHANGESETS = 100;

	/**
	 * The setting that lists the posts a changeset may publish (core's nav_menus_created_posts, whose value is a list of post IDs).
	 */
	private const LISTED_SETTING = 'nav_menus_created_posts';

	/**
	 * Whether a post is a Customizer stub, which is the one definition of the rule. It is true when the post has at least one
	 * _customize_changeset_uuid row, whatever its value (the marker), or when its ID is listed by an unpublished changeset (see
	 * listed_stub_ids()). The marker is checked first, and the changeset list is read only when it is absent. Each read is checked:
	 * when a read fails, or there are more than MAX_CHANGESETS changesets, the post is a stub.
	 *
	 * The marker and the list are read from the table on every call, with no cache, so a marker or a listing added after a check
	 * is honoured by the writer's own check.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_customizer_stub( int $post_id ): bool {
		if ( $post_id < 1 ) {
			return false;
		}

		$marked = self::marked_ids( array( $post_id ) );
		if ( null === $marked || array() !== $marked ) {
			return true;
		}

		$listed = self::listed_stub_ids();

		return null === $listed || in_array( $post_id, $listed, true );
	}

	/**
	 * The IDs that an unpublished changeset lists for publishing, read from the database on each call (there is no cache). A changeset
	 * counts when its status is neither publish nor trash. The list is its nav_menus_created_posts value, which WordPress reads from the
	 * changeset's JSON post content, as core does (WP_Customize_Manager::get_changeset_post_data()). The value is read with
	 * wp_parse_id_list(), as core reads it, so a list, an object with any keys, a bare ID or a comma-separated string all count.
	 * JSON that does not decode to an array lists nothing. When the setting is present but its entry, or the entry's value, is
	 * of any other type, the read fails closed (null). The read takes at most MAX_CHANGESETS + 1 changesets, newest first.
	 *
	 * @return int[]|null The listed IDs, or null when there are more than MAX_CHANGESETS such changesets, the read failed, or a
	 *                    listing could not be read. Null means every draft-like post is treated as a stub, which refuses in the
	 *                    safe direction.
	 */
	public static function listed_stub_ids(): ?array {
		global $wpdb;

		// A changeset's listed posts must be read from the table, uncached, at each check.
		$rows = CheckedRead::rows(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN (%s, %s) ORDER BY post_modified_gmt DESC, ID DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name; every value goes through prepare().
				'customize_changeset',
				'publish',
				'trash',
				self::MAX_CHANGESETS + 1
			)
		);

		// A failed read returns null, which would otherwise look like "nothing is listed". Only a clean read may say that.
		if ( null === $rows || count( $rows ) > self::MAX_CHANGESETS ) {
			return null;
		}

		$listed = array();
		foreach ( $rows as $row ) {
			$data = json_decode( (string) $row['post_content'], true );
			if ( ! is_array( $data ) || ! array_key_exists( self::LISTED_SETTING, $data ) ) {
				continue;
			}

			// Core reads the value with wp_parse_id_list(), so this does the same. An entry or value of any other type is not
			// something core can read reliably, so it fails closed: every draft-like post is then a stub.
			$entry = $data[ self::LISTED_SETTING ];
			if ( ! is_array( $entry ) || ! array_key_exists( 'value', $entry ) ) {
				return null;
			}

			$value = $entry['value'];
			if ( ! is_array( $value ) && ! is_int( $value ) && ! is_string( $value ) ) {
				return null;
			}

			foreach ( wp_parse_id_list( $value ) as $id ) {
				$listed[] = (int) $id;
			}
		}

		return array_values( array_unique( $listed ) );
	}

	/**
	 * Which of the given posts carry the Customizer marker, read in one query through CheckedRead::rows(), so a read that does not run
	 * cleanly (a failed query, or one that query() returns false for with no error set) gives null. A caller then treats every
	 * given post as a stub.
	 *
	 * @param int[] $post_ids At least one positive ID.
	 * @return int[]|null
	 */
	private static function marked_ids( array $post_ids ): ?array {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

		// The marker is read from the table, uncached, for the posts a check is about. Its first column is the post ID. A failed read is
		// null, never "no marker", so every given post is then a stub.
		$rows = CheckedRead::rows(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table name, and one %d placeholder per ID.
				...array_merge( array( self::CUSTOMIZER_MARKER ), $post_ids )
			)
		);

		if ( null === $rows ) {
			return null;
		}

		return array_map( static fn( array $row ): int => (int) reset( $row ), $rows );
	}

	/**
	 * Which of the given posts are Customizer stubs: each one that has the marker, or that is listed (see listed_stub_ids()). The
	 * marker is read for all of them in one query. With $listed null, every given post is a stub, as listed_stub_ids() says, and
	 * so is every given post when the marker read fails.
	 *
	 * @param int[]      $post_ids The post IDs, at most a few hundred.
	 * @param int[]|null $listed The listed IDs, or null for "every post".
	 * @return int[] The IDs among $post_ids that are stubs.
	 */
	public static function stubs_among( array $post_ids, ?array $listed ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}

		if ( null === $listed ) {
			return $ids;
		}

		$marked = self::marked_ids( $ids );
		if ( null === $marked ) {
			return $ids;
		}

		return array_values(
			array_filter(
				$ids,
				static fn( int $id ): bool => in_array( $id, $marked, true ) || in_array( $id, $listed, true )
			)
		);
	}

	/**
	 * The object ID a capability check was made with. Core accepts a post or comment object as well as an ID (get_post() and
	 * get_comment() take either), and PHP casts any object to the integer 1, so a plain cast would answer a check made with an object
	 * for post 1. An object of the expected class gives its own ID, which is how the four post capabilities and edit_comment answer
	 * an object. An integer or a string of digits gives that number. Anything else gives PHP_INT_MAX, an ID no row has, so each caller
	 * refuses it, never answers it for another object. An object whose ID is below 1 (an unsaved one) is refused the same way, not left
	 * to core's answer.
	 *
	 * The post meta and comment meta capabilities do not take an object at all: they are refused first, with is_plain_id(), so this
	 * method is never asked about one of their objects. A term object is refused by the term path for the same reason. Core casts a
	 * term argument with (int), so its answer to an object is the answer for term 1.
	 *
	 * @param mixed  $value The first extra argument of the capability check.
	 * @param string $type  The class of object the check is about: WP_Post or WP_Comment. An object of another class is refused.
	 * @return int
	 */
	private static function object_id( mixed $value, string $type ): int {
		if ( \WP_Post::class === $type && $value instanceof \WP_Post ) {
			return $value->ID > 0 ? (int) $value->ID : PHP_INT_MAX;
		}

		if ( \WP_Comment::class === $type && $value instanceof \WP_Comment ) {
			return $value->comment_ID > 0 ? (int) $value->comment_ID : PHP_INT_MAX;
		}

		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,18}\z/', $value ) ) {
			return (int) $value;
		}

		return null === $value ? 0 : PHP_INT_MAX;
	}

	/**
	 * The Steadhand capability edit_post needs for a post in this status, or null when no status rule covers it. This is the
	 * one place where the status decision is made. UpdatePost uses it too, so the object check and the mapping cannot drift.
	 *
	 * This is the status rule alone. A caller that has the post must use edit_capability_for(), which also applies the Customizer
	 * stub rule.
	 *
	 * @param string $status The post's status.
	 * @return string|null One of the Capabilities constants, or null.
	 */
	public static function edit_capability( string $status ): ?string {
		if ( in_array( $status, self::DRAFT_STATUSES, true ) ) {
			return Capabilities::WRITE_DRAFTS;
		}

		if ( in_array( $status, self::LIVE_STATUSES, true ) ) {
			return Capabilities::PUBLISH;
		}

		return null;
	}

	/**
	 * The Steadhand capability edit_post needs for this post, or null when no rule covers it. A draft, pending or auto-draft post that
	 * is a Customizer stub (is_customizer_stub()) is treated as a live post: it needs steadhand_publish, because WordPress may publish it
	 * with a Customizer changeset, with no person opening it. So is a draft, pending or auto-draft post that a published classic menu item
	 * links to (is_menu_linked()), because the public menu prints its title. So is a draft-like post that is public through its place in the
	 * site: the posts page, or a post with a live descendant (is_shown_through_descendants()). Any other post gets edit_capability() for its status.
	 *
	 * @param \WP_Post $post The post, as it is now.
	 * @return string|null One of the Capabilities constants, or null.
	 */
	public static function edit_capability_for( \WP_Post $post ): ?string {
		if ( in_array( (string) $post->post_status, self::DRAFT_STATUSES, true ) && null !== self::draft_publish_reason( $post ) ) {
			return Capabilities::PUBLISH;
		}

		return self::edit_capability( (string) $post->post_status );
	}

	/**
	 * Why a draft-like post needs steadhand_publish, whatever its status is now, or null when no reason applies: 'stub' for a Customizer stub
	 * (is_customizer_stub()), 'menu' for a post a published classic menu item links to (is_menu_linked()), and 'shown' for a post shown
	 * through its place in the site (is_shown_through_descendants()). The reasons are tried in that order, and the first one is returned.
	 *
	 * Unlike edit_capability_for(), this does not look at the post's status, so a restore (the post is in the trash, and comes back as a
	 * draft) and an untrash use it too. The caller decides whether the status it writes is a draft.
	 *
	 * @param \WP_Post $post The post, as it is now.
	 * @return string|null 'stub', 'menu', 'shown', or null.
	 */
	public static function draft_publish_reason( \WP_Post $post ): ?string {
		if ( self::is_customizer_stub( (int) $post->ID ) ) {
			return 'stub';
		}

		if ( self::is_menu_linked( (int) $post->ID ) ) {
			return 'menu';
		}

		return self::is_shown_through_descendants( $post ) ? 'shown' : null;
	}

	/**
	 * Whether a draft, pending or auto-draft post is public through its place in the site: it is the posts page (page_for_posts), whose
	 * title the blog page prints, or it has a live descendant, whose breadcrumbs print each ancestor's title (breadcrumbs.php, the
	 * ancestors' loop and the posts-page label). The rule is TrashRules::shown_through_descendants(): the posts page (page_for_posts,
	 * read from one stored-rows read the walk shares) or a descendant the walk finds shown (the walk of has_live_children(), with the
	 * attachment rule of TrashRules::is_shown()). The walk reads the tables fresh, at every level, so it answers true when any read fails
	 * or the tree is over its size limit: a draft is then refused.
	 *
	 * @param \WP_Post $post The post, as it is now.
	 * @return bool
	 */
	public static function is_shown_through_descendants( \WP_Post $post ): bool {
		return TrashRules::shown_through_descendants( $post );
	}

	/**
	 * Whether a published classic menu item links to this post as a post (a `post_type` item). WordPress prints such an item in the public
	 * menu, and with no label of its own it prints the linked post's current title, whatever the post's status (wp_setup_nav_menu_item()
	 * in nav-menu.php). Only a trashed target is left out. So a draft a menu links to is public in that one respect, and the rule
	 * (edit_capability_for()) asks for steadhand_publish to change it. An item with its own label does not show the post's title, but the
	 * link is still printed, so the rule applies to it too.
	 *
	 * Core stores the target ID in `_menu_item_object_id` for a post, a term (a `taxonomy` item) and an item's own ID (a custom link). The
	 * query also requires `_menu_item_type` to be `post_type`, so a term with the same numeric ID does not make an unrelated draft need
	 * publish. The item must be published: a hidden item is a draft and is not printed, and a trashed one is not printed either.
	 *
	 * The read goes to the tables, uncached, through CheckedRead::rows(), and it is one statement. A read that does not run cleanly
	 * answers true, which refuses in the safe direction.
	 *
	 * @param int $post_id The post's ID.
	 * @return bool
	 */
	public static function is_menu_linked( int $post_id ): bool {
		global $wpdb;

		if ( $post_id < 1 ) {
			return false;
		}

		// The comment is the statement's name for tests that blank exactly this read (steadhand:menu_linked).
		$rows = CheckedRead::rows(
			$wpdb->prepare(
				"SELECT /* steadhand:menu_linked */ item.ID FROM {$wpdb->postmeta} link INNER JOIN {$wpdb->postmeta} kind ON kind.post_id = link.post_id AND kind.meta_key = %s AND kind.meta_value = %s INNER JOIN {$wpdb->posts} item ON item.ID = link.post_id WHERE link.meta_key = %s AND link.meta_value = %s AND item.post_type = %s AND item.post_status = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's table names; every value goes through prepare().
				'_menu_item_type',
				'post_type',
				'_menu_item_object_id',
				(string) $post_id,
				'nav_menu_item',
				'publish'
			)
		);

		return null === $rows || array() !== $rows;
	}

	/**
	 * Attaches the mapping to map_meta_cap.
	 */
	public function register(): void {
		add_filter( 'map_meta_cap', array( $this, 'map' ), 10, 4 );
	}

	/**
	 * Replaces the primitive capabilities for a post capability when a dedicated agent asks inside a Steadhand call.
	 *
	 * A post that does not exist, whose type is not allowed, or that is in the trash is refused, and so is a read that returns a post
	 * with another ID. An attachment is
	 * readable only within the media rule (see the comment in map()). Any other post is
	 * readable, whatever its author or status, through steadhand_read, which the agent must hold at user level
	 * as well as through its role. Because the array returned here is what WP_User::has_cap() checks against
	 * the user's allcaps, a user-level denial of steadhand_read still refuses the call.
	 *
	 * @param array  $caps    Primitive capabilities core has worked out so far.
	 * @param string $cap     The meta capability being checked.
	 * @param int    $user_id The user being checked.
	 * @param array  $args    Extra arguments; the first is the post ID for the post capabilities.
	 * @return array The capabilities the check must satisfy.
	 */
	public function map( array $caps, string $cap, int $user_id, array $args ): array {
		// Another component's denial is final. Steadhand only ever narrows or replaces core's answer for an agent; it
		// must never turn a do_not_allow from core or from an earlier map_meta_cap filter into a grant.
		if ( in_array( 'do_not_allow', $caps, true ) ) {
			return $caps;
		}

		if ( ! Pipeline::is_running() ) {
			return $caps;
		}

		// assign_term on a classic menu is the one term grant. It is not a post capability, so it is handled before MAPPED.
		if ( 'assign_term' === $cap ) {
			return $this->map_menu_term( $caps, $user_id, $args );
		}

		// Post meta is refused for an agent during a call unless its first argument is a plain post ID, and on a classic menu item for
		// every key. See map_menu_item_meta().
		if ( in_array( $cap, self::POST_META_CAPS, true ) ) {
			return $this->map_menu_item_meta( $caps, $user_id, $args );
		}

		// The comment meta capabilities take a plain comment ID only, and a comment on a classic menu item is refused for every comment
		// capability. See map_menu_comment().
		if ( in_array( $cap, self::COMMENT_CAPS, true ) ) {
			return $this->map_menu_comment( $caps, $cap, $user_id, $args );
		}

		if ( ! in_array( $cap, self::MAPPED, true ) ) {
			return $caps;
		}

		// Outside a write call, edit and publish keep core's answer (S1).
		if ( in_array( $cap, self::WRITE_ONLY, true ) && ! Pipeline::is_write_call() ) {
			return $caps;
		}

		// delete_post is mapped only inside a write call of the two abilities that trash and restore a post. Everywhere else
		// it keeps core's answer, which the agent role never satisfies.
		if ( 'delete_post' === $cap && ! self::is_trash_call() ) {
			return $caps;
		}

		$user = get_userdata( $user_id );
		// A user object for another ID cannot be checked: the call is refused, as the post and comment reads below are.
		if ( $user instanceof \WP_User && (int) $user->ID !== $user_id ) {
			return array( 'do_not_allow' );
		}

		if ( ! $user instanceof \WP_User ) {
			return $caps;
		}

		// A user that is not the dedicated agent is still refused when Lockdown treats it as an agent: no roles, and a stored map that
		// holds the agent role or cannot be read (Agents::is_locked_agent()). Core's answer is not given to such a user. Healthy
		// non-agents are not locked, so they keep core's answer.
		if ( ! Agents::is_agent( $user ) ) {
			return Agents::is_locked_agent( $user ) ? array( 'do_not_allow' ) : $caps;
		}

		$post_id = self::object_id( $args[0] ?? 0, \WP_Post::class );
		if ( $post_id < 1 ) {
			return $caps;
		}

		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && (int) $post->ID !== $post_id ) {
			$post = null;
		}

		if ( 'delete_post' === $cap ) {
			return self::map_delete( $post, $caps, Pipeline::current_ability_name(), $user_id );
		}

		if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) {
			return array( 'do_not_allow' );
		}

		// Attachments are excluded from the post tools (PostTypes::ALWAYS_EXCLUDED), so the post rule below would refuse
		// them. The media tools read them instead. For them this layer requires steadhand_read only and the media rule
		// (MediaReader::within_rule(), SPEC §14.1): own status inherit, and a parent that is none, missing, or of an
		// allowed type and not trashed. Core's answer for the parent is discarded here on purpose: core resolves an
		// attachment to its parent's status, so a draft parent would otherwise refuse the file. The shared rule is
		// also checked by readable_attachment(), so each layer refuses what the other refuses. Edit, publish and delete
		// are never granted on an attachment.
		if ( 'attachment' === $post->post_type ) {
			if ( 'read_post' === $cap && MediaReader::within_rule( $post ) ) {
				return array( Capabilities::READ );
			}

			return array( 'read_post' === $cap ? 'do_not_allow' : self::NO_GRANT );
		}

		// A classic menu item is not an allowed type, so the allowlist below would refuse it. Only edit_post is granted, and only
		// inside steadhand/update-menu (see map_menu_item()). read_post and publish_post fall through to the refusal below.
		if ( 'nav_menu_item' === $post->post_type && 'edit_post' === $cap ) {
			return $this->map_menu_item( $post, $caps );
		}

		// The allowlist refuses every type registered with map_meta_cap off, so the branch below is the second layer.
		if ( ! PostTypes::is_allowed( $post->post_type ) ) {
			return array( 'do_not_allow' );
		}

		if ( ! self::uses_meta_caps( $post ) ) {
			return self::unmapped_refusal( $cap, $caps );
		}

		return $this->map_post( $cap, $post, $caps );
	}

	/**
	 * Whether the innermost Steadhand call is a write call of steadhand/trash-post or steadhand/restore-post. Only then may
	 * delete_post be mapped.
	 *
	 * @return bool
	 */
	private static function is_trash_call(): bool {
		return Pipeline::is_write_call() && in_array( Pipeline::current_ability_name(), array( self::TRASH_ABILITY, self::RESTORE_ABILITY ), true );
	}

	/**
	 * Whether the innermost Steadhand call is a write call of steadhand/update-menu. Only then may the classic menu branches grant.
	 *
	 * @return bool
	 */
	private static function is_menu_call(): bool {
		return Pipeline::is_write_call() && self::MENU_ABILITY === Pipeline::current_ability_name();
	}

	/**
	 * Maps assign_term on a term, inside steadhand/update-menu only. The grant is for a classic menu (a nav_menu term) and only when
	 * core's answer is exactly edit_theme_options, which is what core returns for assign_term on any nav_menu term. Any other term, any
	 * other answer, any other call and any other user keeps core's answer. A term argument that is not an ID (a term object, an array,
	 * a stdClass) is refused as do_not_allow, before core's answer is looked at: core casts a term argument with (int), so its answer to
	 * an object is the answer for term 1. An earlier do_not_allow never reaches this method (map() returns it first).
	 *
	 * @param array $caps    Core's answer.
	 * @param int   $user_id The user the check is about.
	 * @param array $args    Extra arguments; the first is the term ID.
	 * @return array
	 */
	private function map_menu_term( array $caps, int $user_id, array $args ): array {
		if ( ! self::is_menu_call() ) {
			return $caps;
		}

		$user = get_userdata( $user_id );
		if ( $user instanceof \WP_User && (int) $user->ID !== $user_id ) {
			return array( 'do_not_allow' );
		}

		if ( ! $user instanceof \WP_User || ! Agents::is_agent( $user ) ) {
			return $caps;
		}

		$term_id = self::object_id( $args[0] ?? 0, \WP_Term::class );
		if ( PHP_INT_MAX === $term_id ) {
			return array( 'do_not_allow' );
		}

		if ( array( 'edit_theme_options' ) !== array_values( $caps ) ) {
			return $caps;
		}

		$term = get_term( $term_id );
		// The term must be the menu asked for: the same ID, and a nav_menu term. A cached object for another term keeps core's answer.
		if ( ! $term instanceof \WP_Term || 'nav_menu' !== $term->taxonomy || (int) $term->term_id !== $term_id ) {
			return $caps;
		}

		return array( Capabilities::MENUS, Capabilities::PUBLISH );
	}

	/**
	 * Whether a capability's first argument is a plain ID: an integer, a string, or null (no ID). Core casts this argument with (int)
	 * (capabilities.php), so an object, an array or a float cannot be answered as the thing it stands for. The answer it gives one is the
	 * answer for post or comment 1, so the meta capabilities refuse anything else.
	 *
	 * @param mixed $value The first extra argument of the capability check.
	 * @return bool
	 */
	private static function is_plain_id( mixed $value ): bool {
		return is_int( $value ) || is_string( $value ) || null === $value;
	}

	/**
	 * Refuses edit_post_meta, add_post_meta and delete_post_meta for a dedicated agent inside a Steadhand call, in two cases. The first
	 * argument must be a plain post ID: an object, an array or a float is refused whatever post it names, because core answers it as post
	 * 1 (is_plain_id()). A classic menu item is refused for every key, because core answers these from edit_post, which the classic menu
	 * grant maps to steadhand_menus and steadhand_publish, so without this refusal every menu item would take its meta in an update-menu call.
	 * This runs for every Steadhand call, not only update-menu. Any other post, any key, any non-agent and any answer outside a call keep
	 * core's answer. An earlier do_not_allow never reaches this method (map() returns it first). A read that returns a post with another ID
	 * is refused, because that row cannot be checked, and so is a post ID whose post cannot be read at all.
	 *
	 * @param array $caps    Core's answer.
	 * @param int   $user_id The user the check is about.
	 * @param array $args    Extra arguments; the first is the post ID.
	 * @return array
	 */
	private function map_menu_item_meta( array $caps, int $user_id, array $args ): array {
		$user = get_userdata( $user_id );
		if ( $user instanceof \WP_User && (int) $user->ID !== $user_id ) {
			return array( 'do_not_allow' );
		}

		if ( ! $user instanceof \WP_User || ! Agents::is_agent( $user ) ) {
			return $caps;
		}

		if ( ! self::is_plain_id( $args[0] ?? 0 ) ) {
			return array( 'do_not_allow' );
		}

		$post_id = self::object_id( $args[0] ?? 0, \WP_Post::class );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		// A read that returns a row other than the post asked for is refused as do_not_allow: the row cannot be checked.
		if ( $post instanceof \WP_Post && (int) $post->ID !== $post_id ) {
			return array( 'do_not_allow' );
		}

		if ( $post instanceof \WP_Post && 'nav_menu_item' === $post->post_type ) {
			return array( 'do_not_allow' );
		}

		// A post ID whose post cannot be read is refused: it cannot be told from a menu item. Core refuses a post it cannot read too, so
		// this changes an answer only when core's read worked and this one did not.
		if ( $post_id > 0 && ! $post instanceof \WP_Post ) {
			return array( 'do_not_allow' );
		}

		return $caps;
	}

	/**
	 * Refuses edit_comment, edit_comment_meta, add_comment_meta and delete_comment_meta on a comment whose post is a classic menu item, for
	 * a dedicated agent inside a Steadhand call. Core answers each one from edit_post on the comment's post, which the classic menu grant
	 * maps, so without this refusal the grant would reach the comments of every menu item. A comment on any other post, any other user and
	 * any answer outside a call keep core's answer. An earlier do_not_allow never reaches this method (map() returns it first).
	 *
	 * The three comment meta capabilities also refuse any first argument that is not a plain ID (is_plain_id()), a comment object included,
	 * because core answers such an argument as comment 1. edit_comment is answered for a comment object as that comment (object_id()).
	 *
	 * Also refused: a comment ID above 0 whose comment cannot be read, and a comment whose comment_post_ID is above 0 when that post cannot
	 * be read. Each of these cannot be told from a menu item's comment, so it is refused as do_not_allow, as map_menu_item_meta() does.
	 *
	 * @param array  $caps    Core's answer.
	 * @param string $cap     The comment capability being checked.
	 * @param int    $user_id The user the check is about.
	 * @param array  $args    Extra arguments; the first is the comment ID.
	 * @return array
	 */
	private function map_menu_comment( array $caps, string $cap, int $user_id, array $args ): array {
		$user = get_userdata( $user_id );
		if ( $user instanceof \WP_User && (int) $user->ID !== $user_id ) {
			return array( 'do_not_allow' );
		}

		if ( ! $user instanceof \WP_User || ! Agents::is_agent( $user ) ) {
			return $caps;
		}

		if ( 'edit_comment' !== $cap && ! self::is_plain_id( $args[0] ?? 0 ) ) {
			return array( 'do_not_allow' );
		}

		$comment_id = self::object_id( $args[0] ?? 0, \WP_Comment::class );
		$comment    = $comment_id > 0 ? get_comment( $comment_id ) : null;

		// A read that returns a comment other than the one asked for is refused as do_not_allow: the comment cannot be checked.
		if ( $comment instanceof \WP_Comment && (int) $comment->comment_ID !== $comment_id ) {
			return array( 'do_not_allow' );
		}

		// A comment ID whose comment cannot be read is refused: it cannot be told from the comment of a menu item. Core refuses a comment
		// it cannot read too, so this changes an answer only when core's read worked and this one did not.
		if ( ! $comment instanceof \WP_Comment ) {
			return $comment_id > 0 ? array( 'do_not_allow' ) : $caps;
		}

		$post_id = (int) $comment->comment_post_ID;
		$post    = get_post( $post_id );

		// The same for the comment's post: a post other than the one the comment belongs to is refused.
		if ( $post instanceof \WP_Post && (int) $post->ID !== $post_id ) {
			return array( 'do_not_allow' );
		}

		if ( $post instanceof \WP_Post && 'nav_menu_item' === $post->post_type ) {
			return array( 'do_not_allow' );
		}

		// A comment whose post cannot be read is refused when its post ID is set: that post cannot be told from a menu item either.
		if ( $post_id > 0 && ! $post instanceof \WP_Post ) {
			return array( 'do_not_allow' );
		}

		return $caps;
	}

	/**
	 * Maps edit_post on a classic menu item. Inside steadhand/update-menu the grant is for an item in publish or draft that belongs to
	 * exactly one classic menu, and only when core asks nothing beyond the item type's own capabilities. Every other case is NO_GRANT:
	 * outside that call, in a status other than publish or draft, in no menu or in two, and with an extra requirement. A trashed item
	 * never gets here (map() refuses it first).
	 *
	 * @param \WP_Post $post The menu item.
	 * @param array    $caps Core's answer.
	 * @return array
	 */
	private function map_menu_item( \WP_Post $post, array $caps ): array {
		if ( ! self::is_menu_call() ) {
			return array( self::NO_GRANT );
		}

		if ( ! in_array( (string) $post->post_status, self::MENU_ITEM_STATUSES, true ) ) {
			return array( self::NO_GRANT );
		}

		if ( self::has_extra_requirement( $post, $caps ) || null === MenuRules::menu_of( $post ) ) {
			return array( self::NO_GRANT );
		}

		return array( Capabilities::MENUS, Capabilities::PUBLISH );
	}

	/**
	 * Maps delete_post inside a call of steadhand/trash-post or steadhand/restore-post (see the class comment). A missing post is
	 * refused as do_not_allow. Every other refusal is NO_GRANT, so no filter can turn it into a grant.
	 *
	 * Restore grants delete_post only for a trashed post that $user_id trashed, and only while that trash is the current one
	 * (TrashRules::own_trash()). The user is the one map() was asked about, not necessarily the current user. Trash refuses a
	 * protected page (the front page, the posts page and the privacy policy page) at this layer too.
	 *
	 * @param \WP_Post|null $post     The post, or null when it is missing.
	 * @param array         $caps     Core's answer.
	 * @param string        $ability  The innermost ability's name.
	 * @param int           $user_id  The user the check is about.
	 * @return array
	 */
	private static function map_delete( ?\WP_Post $post, array $caps, string $ability, int $user_id ): array {
		if ( null === $post ) {
			return array( 'do_not_allow' );
		}

		if ( 'attachment' === $post->post_type || ! PostTypes::is_allowed( (string) $post->post_type ) || ! self::uses_meta_caps( $post ) ) {
			return array( self::NO_GRANT );
		}

		if ( self::has_extra_requirement( $post, $caps ) ) {
			return array( self::NO_GRANT );
		}

		// Restore grants only steadhand_trash. The status the post comes back to decides a second capability: steadhand_write_drafts for a
		// draft or pending restore, and steadhand_publish for a live one. That is checked where the status is known, in
		// RestorePost::authorize_object() and PostWriter::untrash(), and not here, because this layer is asked only for the post.
		// Ownership is required here in every case, so the grant is for the agent's own trash alone.
		if ( self::RESTORE_ABILITY === $ability ) {
			$own = 'trash' === $post->post_status && TrashRules::own_trash( (int) $post->ID, $user_id );

			return $own ? array( Capabilities::TRASH ) : array( self::NO_GRANT );
		}

		// steadhand/trash-post: a trashed post is refused as every other mapped capability is, and an auto-draft has no grant.
		if ( 'trash' === $post->post_status ) {
			return array( 'do_not_allow' );
		}

		if ( null !== TrashRules::protected_page( (int) $post->ID ) ) {
			return array( self::NO_GRANT );
		}

		$needed = self::edit_capability_for( $post );
		if ( 'auto-draft' === $post->post_status || null === $needed ) {
			return array( self::NO_GRANT );
		}

		return array( Capabilities::TRASH, $needed );
	}

	/**
	 * Whether the post's type is registered with map_meta_cap on, so that core runs its per-post checks for it. The
	 * definition is PostTypes::uses_meta_caps(), shared with the allowlist.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	private static function uses_meta_caps( \WP_Post $post ): bool {
		return PostTypes::uses_meta_caps( (string) $post->post_type );
	}

	/**
	 * The answer for a post type registered with map_meta_cap off. Core skips its own per-post checks for such a type, so
	 * Steadhand refuses read_post, edit_post and publish_post. delete_post is left to core, which the agent role never
	 * satisfies (see map_post()).
	 *
	 * This is a second layer. PostTypes::allowed() never lists such a type, and map() refuses a type that is not allowed
	 * first, so this branch is not reached through is_allowed(). It stays so that a refusal exists here even if the
	 * allowlist ever changed.
	 *
	 * Why not map it: for these types core does not check the author, the status or the privacy page. A mapping to a
	 * Steadhand capability would then grant the post without any of those checks. SPEC §14.1.
	 *
	 * @param string $cap  The meta capability.
	 * @param array  $caps Core's answer, returned unchanged for delete_post.
	 * @return array
	 */
	private static function unmapped_refusal( string $cap, array $caps ): array {
		switch ( $cap ) {
			case 'read_post':
				return array( 'do_not_allow' );

			case 'edit_post':
			case 'publish_post':
				return array( self::NO_GRANT );

			default:
				return $caps;
		}
	}

	/**
	 * Whether core asks for anything beyond the post type's own capabilities. Core's list for edit_post on the privacy
	 * policy page includes manage_privacy_options. The mapping replaces the type's own capabilities, so that extra
	 * requirement must still hold for the agent, and it never does.
	 *
	 * @param \WP_Post $post The post.
	 * @param array    $caps Core's answer for the capability.
	 * @return bool True when core asks for a capability the post type does not own.
	 */
	private static function has_extra_requirement( \WP_Post $post, array $caps ): bool {
		$type = get_post_type_object( (string) $post->post_type );
		if ( ! $type instanceof \WP_Post_Type ) {
			return true;
		}

		$own = array_values( (array) $type->cap );
		foreach ( $caps as $required ) {
			if ( ! in_array( $required, $own, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Maps a capability for a post that is not an attachment, is not in the trash and has an allowed type.
	 *
	 * @param string   $cap   The meta capability.
	 * @param \WP_Post $post  The post.
	 * @param array    $caps  Core's answer, returned unchanged where Steadhand has no mapping.
	 * @return array
	 */
	private function map_post( string $cap, \WP_Post $post, array $caps ): array {
		switch ( $cap ) {
			case 'read_post':
				return array( Capabilities::READ );

			case 'edit_post':
				$needed = self::edit_capability_for( $post );

				return null === $needed || self::has_extra_requirement( $post, $caps ) ? array( self::NO_GRANT ) : array( $needed );

			case 'publish_post':
				return self::has_extra_requirement( $post, $caps ) ? array( self::NO_GRANT ) : array( Capabilities::PUBLISH );

			default:
				// delete_post is mapped by map_delete(), never here. Core's answer stands for anything else.
				return $caps;
		}
	}
}
