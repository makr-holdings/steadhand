<?php
/**
 * Plugin wiring: builds the services and hooks them into WordPress.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand;

defined( 'ABSPATH' ) || exit;

/**
 * Composes Steadhand's services and registers their hooks. Holds no logic of its own.
 */
final class Plugin {

	/**
	 * Ability registry.
	 *
	 * @var Abilities\Registry
	 */
	private Abilities\Registry $registry;

	/**
	 * MCP server registration.
	 *
	 * @var Server
	 */
	private Server $server;

	/**
	 * Agent lockdown: keeps agent credentials to the Steadhand endpoint.
	 *
	 * @var Lockdown
	 */
	private Lockdown $lockdown;

	/**
	 * Post capability mapping for dedicated agents (read_post in M1).
	 *
	 * @var MetaCaps
	 */
	private MetaCaps $meta_caps;

	/**
	 * Keeps user_has_cap filters from granting a Steadhand capability.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * The admin menu and the change-log screen.
	 *
	 * @var Admin\Admin
	 */
	private Admin\Admin $admin;

	/**
	 * The guardrail engine, which the Guardrails screen lists the built-in and third-party rules of.
	 *
	 * @var Guardrails\Engine
	 */
	private Guardrails\Engine $engine;

	/**
	 * Constructor. Builds the service graph; registers no hooks.
	 */
	public function __construct() {
		$change_log = new Log\DbLogger();

		// The rate limit reads the registry's write names when a write is checked, so it is built after the registry.
		$engine = new Guardrails\Engine(
			array(
				new Guardrails\Rules\RateLimit( $change_log, fn(): array => $this->registry->write_names() ),
				new Guardrails\Rules\DailyWriteLimit( $change_log, fn(): array => $this->registry->write_names() ),
				new Guardrails\Rules\DailyUploadLimit( $change_log ),
				new Guardrails\Rules\EditLock(),
				new Guardrails\Rules\ProtectedOptions(),
			),
			array(
				new Guardrails\Rules\ContentLimits(),
				new Guardrails\Rules\BlockMarkup(),
				new Guardrails\Rules\ColorSlugs(),
			)
		);

		$this->engine           = $engine;
		$pipeline               = new Pipeline\Pipeline( $change_log, $engine );
		$this->registry         = new Abilities\Registry( $pipeline, $change_log );
		$this->server           = new Server( $this->registry );
		$this->lockdown         = new Lockdown();
		$this->meta_caps        = new MetaCaps();
		$this->capability_guard = new CapabilityGuard();
		$this->admin            = new Admin\Admin(
			new Admin\LogScreen( $change_log, $this->registry ),
			new Admin\UndoHandler( $pipeline, $change_log ),
			new Admin\AgentsScreen( new Admin\AgentsHandler( $this->registry ) ),
			new Admin\GuardrailsScreen( $engine ),
			new Admin\GuardrailsHandler()
		);
	}

	/**
	 * Returns the ability registry.
	 *
	 * @return Abilities\Registry
	 */
	public function registry(): Abilities\Registry {
		return $this->registry;
	}

	/**
	 * Returns the guardrail engine. The Guardrails screen reads the built-in rules from it.
	 *
	 * @return Guardrails\Engine
	 */
	public function engine(): Guardrails\Engine {
		return $this->engine;
	}

	/**
	 * Returns the MCP server registration.
	 *
	 * @return Server
	 */
	public function server(): Server {
		return $this->server;
	}

	/**
	 * Hooks Steadhand into WordPress, or shows a notice if a dependency is missing.
	 *
	 * The lockdown, the capability guard, the change-log screen and the trash-marker listeners are registered first and whatever
	 * the requirements, because they depend only on WordPress core and the log table. Without the lockdown, an agent's application
	 * password would work on core REST and wp-login while the MCP Adapter is missing. Without the guard, a user_has_cap filter could
	 * grant a Steadhand capability. Without the screen, the audit trail could not be read while a dependency is missing. Without the
	 * marker listeners, a post that leaves the trash by a status update would keep its markers while Steadhand is loaded.
	 * Only the ability and server wiring needs the dependencies.
	 *
	 * @param Requirements $requirements The detected dependency state.
	 * @return bool True when the ability and server hooks were registered.
	 */
	public function boot( Requirements $requirements ): bool {
		$this->lockdown->register();
		$this->capability_guard->register();
		$this->admin->register();

		// Steadhand does not run on a multisite network (SPEC D13). Every network admin is told, whatever the requirements.
		if ( Agents::is_network() ) {
			add_action( 'admin_notices', array( Requirements::class, 'render_network_notice' ) );
		}

		// The trash markers are cleared by any route out of the trash, and before any new trash (see PostWriter). Core's own
		// restore, a status update and a new trash each reach one of these hooks.
		add_action( 'wp_trash_post', array( Pipeline\PostWriter::class, 'trash_starting' ), 10, 1 );
		add_action( 'transition_post_status', array( Pipeline\PostWriter::class, 'left_trash' ), 10, 3 );
		add_action( 'untrashed_post', array( Pipeline\PostWriter::class, 'untrashed' ), 10, 1 );

		// The hidden keys of a classic menu item are cleared when the item is published by any route, including a Save Menu in wp-admin.
		// Registered whatever the requirements, like the trash listeners above.
		add_action( 'transition_post_status', array( Pipeline\MenuWriter::class, 'became_published' ), 10, 3 );

		if ( ! $requirements->are_met() ) {
			add_action( 'admin_notices', array( $requirements, 'render_notice' ) );
			return false;
		}

		// Before any ability is registered, so the table exists when the first call is logged.
		Log\Schema::maybe_upgrade();

		$this->meta_caps->register();
		add_action( 'wp_abilities_api_categories_init', array( $this->registry, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this->registry, 'register_abilities' ) );
		add_action( 'mcp_adapter_init', array( $this->server, 'register' ) );

		return true;
	}
}
