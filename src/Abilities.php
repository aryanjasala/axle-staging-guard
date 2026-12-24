<?php
/**
 * Abilities: read-only environment checks for AI agents and other Abilities API clients.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard;

use AryanX\Axle\StagingGuard\Admin\SettingsPage;
use AryanX\Axle\StagingGuard\Changes\Report;
use AryanX\Axle\StagingGuard\Cron\Hold;
use AryanX\Axle\StagingGuard\Gate\Gate;
use AryanX\Axle\StagingGuard\Http\Guard as HttpGuard;
use AryanX\Axle\StagingGuard\Mail\Guard;
use AryanX\Axle\StagingGuard\TestMode\Recipe;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Axle Staging Guard's abilities on WordPress 6.9 and later.
 *
 * Every ability only reads. Nothing that changes a setting, sends email,
 * clears a list, holds a task, makes a share link or switches test mode can be
 * called remotely: those stay in wp-admin, behind a nonce and the capability,
 * and in WP-CLI. Each ability checks a capability, and none returns email
 * addresses, message bodies, request paths, share link names or anything
 * secret.
 *
 * The most useful one for an agent is get-environment: "is this the live site,
 * and what happens to email here?", asked before doing anything risky.
 */
final class Abilities implements Service {

	public const CATEGORY = 'axle-staging-guard';

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Environment detection.
	 *
	 * @var Environment
	 */
	private Environment $environment;

	/**
	 * Email handling.
	 *
	 * @var Guard
	 */
	private Guard $mail;

	/**
	 * Outgoing request handling.
	 *
	 * @var HttpGuard
	 */
	private HttpGuard $http;

	/**
	 * The password gate.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * Holds scheduled tasks.
	 *
	 * @var Hold
	 */
	private Hold $hold;

	/**
	 * The test-mode recipe.
	 *
	 * @var Recipe
	 */
	private Recipe $test_mode;

	/**
	 * What changed on this copy.
	 *
	 * @var Report
	 */
	private Report $changes;

	/**
	 * Sets up the abilities.
	 *
	 * @param Settings    $settings    Saved settings.
	 * @param Environment $environment Environment detection.
	 * @param Guard       $mail        Email handling.
	 * @param HttpGuard   $http        Outgoing request handling.
	 * @param Gate        $gate        The password gate.
	 * @param Hold        $hold        Holds scheduled tasks.
	 * @param Recipe      $test_mode   The test-mode recipe.
	 * @param Report      $changes     What changed on this copy.
	 */
	public function __construct( Settings $settings, Environment $environment, Guard $mail, HttpGuard $http, Gate $gate, Hold $hold, Recipe $test_mode, Report $changes ) {
		$this->settings    = $settings;
		$this->environment = $environment;
		$this->mail        = $mail;
		$this->http        = $http;
		$this->gate        = $gate;
		$this->hold        = $hold;
		$this->test_mode   = $test_mode;
		$this->changes     = $changes;
	}

	/**
	 * Hooks into the Abilities API when WordPress has it.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the Axle Staging Guard category.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Axle Staging Guard', 'axle-staging-guard' ),
				'description' => __( 'Which environment this copy of the site is, and what it does with email, outgoing requests to other services, search engines, visitors without a password and scheduled tasks.', 'axle-staging-guard' ),
			)
		);
	}

	/**
	 * Registers the abilities. Read-only, every one.
	 */
	public function register_abilities(): void {
		$can_manage = static function (): bool {
			return current_user_can( SettingsPage::capability() );
		};

		$this->ability(
			'get-environment',
			__( 'Get environment', 'axle-staging-guard' ),
			__( 'Whether this copy of the site is production, staging, development or local, how that was decided, and what happens to email, outgoing API calls and search engines here. Check this before sending email, calling an outside service, importing data or changing settings.', 'axle-staging-guard' ),
			array(),
			array(
				'type'       => 'object',
				'properties' => array(
					'environment'  => array(
						'type' => 'string',
						'enum' => array( 'production', 'staging', 'development', 'local' ),
					),
					'label'        => array( 'type' => 'string' ),
					'is_live_site' => array( 'type' => 'boolean' ),
					'source'       => array(
						'type'        => 'string',
						'description' => 'constant, hosts, lock, address, default or filter.',
					),
					'explanation'  => array( 'type' => 'string' ),
					'email'        => array(
						'type'        => 'string',
						'description' => 'block, redirect or allow. Always allow on the live site.',
					),
					'email_detail' => array( 'type' => 'string' ),
					'http'         => array(
						'type'        => 'string',
						'description' => 'allow, log or block: what happens to outgoing requests made through the WordPress HTTP API. Always allow on the live site.',
					),
					'noindex'      => array( 'type' => 'boolean' ),
				),
			),
			array( $this, 'get_environment' ),
			static function (): bool {
				return current_user_can( 'edit_posts' );
			},
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'test-url',
			__( 'Test a URL', 'axle-staging-guard' ),
			__( 'Says what would happen to an outgoing request to a URL on this copy: allowed, logged or blocked, and why. Nothing is sent and nothing is recorded. Use it before running something that calls an outside service.', 'axle-staging-guard' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'url'    => array(
						'type'   => 'string',
						'format' => 'uri',
					),
					'method' => array(
						'type'    => 'string',
						'default' => 'GET',
					),
				),
				'required'             => array( 'url' ),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'result'      => array(
						'type' => 'string',
						'enum' => array( 'allowed', 'logged', 'blocked' ),
					),
					'reason'      => array( 'type' => 'string' ),
					'host'        => array( 'type' => 'string' ),
					'explanation' => array( 'type' => 'string' ),
				),
			),
			array( $this, 'test_url' ),
			$can_manage,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-gate',
			__( 'Get the password gate', 'axle-staging-guard' ),
			__( 'Whether the password gate is on for this copy of the site, whether a password is set, and how many share links work. The gate never runs on the live site.', 'axle-staging-guard' ),
			array(),
			array(
				'type'       => 'object',
				'properties' => array(
					'active'       => array( 'type' => 'boolean' ),
					'switched_on'  => array( 'type' => 'boolean' ),
					'password_set' => array( 'type' => 'boolean' ),
					'allowed_ips'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'open_paths'   => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'active_links' => array( 'type' => 'integer' ),
				),
			),
			array( $this, 'get_gate' ),
			$can_manage,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-changes',
			__( 'Get what changed on this copy', 'axle-staging-guard' ),
			__( 'The settings, plugins, theme, roles and edited posts that changed on this copy since its first request. Setting values are left out. Names that look like secrets are marked hidden. Empty on the live site.', 'axle-staging-guard' ),
			array(),
			array(
				'type'       => 'object',
				'properties' => array(
					'tracked' => array( 'type' => 'boolean' ),
					'since'   => array( 'type' => 'string' ),
					'total'   => array( 'type' => 'integer' ),
					'cut'     => array( 'type' => 'boolean' ),
					'options' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
					'plugins' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
					'theme'   => array( 'type' => array( 'object', 'null' ) ),
					'roles'   => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
					'content' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
				),
			),
			array( $this, 'get_changes' ),
			$can_manage,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'list-held-tasks',
			__( 'List held scheduled tasks', 'axle-staging-guard' ),
			__( 'The scheduled tasks this copy holds instead of running, and the runs that were held recently, newest first. Only the task name, the owner and a summary of its arguments are kept.', 'axle-staging-guard' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'limit' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'held' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'log'  => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'time'      => array( 'type' => 'string' ),
								'hook'      => array( 'type' => 'string' ),
								'owner'     => array( 'type' => 'string' ),
								'due'       => array( 'type' => 'string' ),
								'arguments' => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
			array( $this, 'list_held_tasks' ),
			$can_manage,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$item_schema = array(
			'type'       => 'object',
			'properties' => array(
				'id'     => array( 'type' => 'string' ),
				'label'  => array( 'type' => 'string' ),
				'ticked' => array( 'type' => 'boolean' ),
				'mode'   => array(
					'type'        => 'string',
					'description' => 'What the plugin itself reads now: test, live, off (still on its live account and kept off this copy) or missing (not set up here).',
				),
				'state'  => array(
					'type'        => 'string',
					'description' => 'none, pending, applied, skipped, held, failed (written but the plugin still reads live), missing or undone on this copy.',
				),
			),
		);
		$items_out   = array(
			'type'       => 'object',
			'properties' => array(
				'items' => array(
					'type'  => 'array',
					'items' => $item_schema,
				),
			),
		);

		$this->ability(
			'list-test-mode',
			__( 'List test-mode items', 'axle-staging-guard' ),
			__( 'The payment and mail plugins Staging Guard can switch to test mode on a copy: which are set up here, which are ticked in the recipe, whether each is in test or live mode now, and what happened on this copy. Only items the caller manages are listed.', 'axle-staging-guard' ),
			array(),
			$items_out,
			array( $this, 'list_test_mode' ),
			$can_manage,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);
	}

	/**
	 * Ability: the environment.
	 *
	 * @return array
	 */
	public function get_environment(): array {
		$guarded = $this->environment->is_guarded();
		$policy  = $this->mail->policy();

		return array(
			'environment'  => $this->environment->type(),
			'label'        => $this->environment->label(),
			'is_live_site' => ! $guarded,
			'source'       => $this->environment->source(),
			'explanation'  => $this->environment->explain(),
			'email'        => $guarded ? (string) $policy['mode'] : 'allow',
			// Where redirected email goes is for people who manage Axle Staging Guard only.
			'email_detail' => $guarded && current_user_can( SettingsPage::capability() ) ? $this->mail->describe() : '',
			'http'         => $guarded ? (string) $this->http->policy()['mode'] : 'allow',
			'noindex'      => $guarded && (bool) $this->settings->get( 'noindex' ),
		);
	}

	/**
	 * Ability: what would happen to a URL.
	 *
	 * @param array|null $input Ability input.
	 * @return array|\WP_Error
	 */
	public function test_url( $input = null ) {
		$input = (array) $input;
		$url   = trim( (string) ( $input['url'] ?? '' ) );
		if ( ! Http\Rules::is_url( $url ) ) {
			return new \WP_Error( 'axle_staging_guard_invalid_url', __( 'That is not a valid http or https URL.', 'axle-staging-guard' ) );
		}

		$decision = $this->http->evaluate( $url, (string) ( $input['method'] ?? 'GET' ) );
		$results  = array(
			'allow' => 'allowed',
			'log'   => 'logged',
			'block' => 'blocked',
		);

		return array(
			'result'      => $results[ $decision['action'] ],
			'reason'      => $decision['reason'],
			'host'        => $decision['host'],
			'explanation' => $this->http->explain( $decision ),
		);
	}

	/**
	 * Ability: the gate's state.
	 *
	 * @return array
	 */
	public function get_gate(): array {
		return array(
			'active'       => $this->gate->is_active(),
			'switched_on'  => (bool) $this->settings->get( 'gate_enabled' ),
			'password_set' => $this->gate->has_password(),
			'allowed_ips'  => $this->gate->open_ips(),
			'open_paths'   => $this->gate->open_paths(),
			'active_links' => count(
				array_filter(
					$this->gate->links()->all(),
					function ( array $link ): bool {
						return $this->gate->links()->is_active( $link );
					}
				)
			),
		);
	}

	/**
	 * Ability: what changed on this copy. No option values.
	 *
	 * @return array
	 */
	public function get_changes(): array {
		$report = $this->environment->is_guarded() ? $this->changes->compute() : array();

		if ( ! $report ) {
			return array(
				'tracked' => false,
				'since'   => '',
				'total'   => 0,
				'cut'     => false,
				'options' => array(),
				'plugins' => array(),
				'theme'   => null,
				'roles'   => array(),
				'content' => array(),
			);
		}

		return array(
			'tracked' => true,
			'since'   => gmdate( 'c', (int) $report['since'] ),
			'total'   => Report::count( $report ),
			'cut'     => ! empty( $report['cut'] ),
			'options' => array_map(
				static function ( array $row ): array {
					return array(
						'name'   => $row['name'],
						'change' => $row['change'],
						'secret' => $row['secret'],
					);
				},
				$report['options']
			),
			'plugins' => $report['plugins'],
			'theme'   => $report['theme'],
			'roles'   => $report['roles'],
			'content' => array_map(
				static function ( array $row ): array {
					return array(
						'id'          => $row['id'],
						'title'       => $row['title'],
						'type'        => $row['type'],
						'site_editor' => $row['site_editor'],
						'modified'    => gmdate( 'c', $row['modified'] ),
					);
				},
				$report['content']
			),
		);
	}

	/**
	 * Ability: held tasks.
	 *
	 * @param array|null $input Ability input.
	 * @return array
	 */
	public function list_held_tasks( $input = null ): array {
		$limit = max( 1, min( 100, (int) ( ( (array) $input )['limit'] ?? 20 ) ) );

		return array(
			'held' => $this->hold->tasks()->held(),
			'log'  => array_map(
				static function ( array $entry ): array {
					return array(
						'time'      => gmdate( 'c', $entry['time'] ),
						'hook'      => $entry['hook'],
						'owner'     => $entry['owner'],
						'due'       => $entry['due'] > 0 ? gmdate( 'c', $entry['due'] ) : '',
						'arguments' => $entry['args'],
					);
				},
				$this->hold->log()->all( $limit )
			),
		);
	}

	/**
	 * Ability: the test-mode items.
	 *
	 * @return array
	 */
	public function list_test_mode(): array {
		return array( 'items' => $this->test_mode->items() );
	}

	/**
	 * Registers one ability in the Axle Staging Guard category.
	 *
	 * @param string   $name        Name without the namespace.
	 * @param string   $label       Label.
	 * @param string   $description What it does, for people and agents.
	 * @param array    $input       Input schema, or empty for none.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Execute callback.
	 * @param callable $permission  Permission callback.
	 * @param array    $annotations readonly, destructive, idempotent.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, callable $permission, array $annotations ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => self::CATEGORY,
			'output_schema'       => $output,
			'execute_callback'    => $execute,
			'permission_callback' => $permission,
			'meta'                => array(
				'annotations'  => $annotations,
				'show_in_rest' => true,
				// Clients such as the MCP adapter only list abilities marked public:
				// `public` from WordPress 7.1, `mcp.public` for the adapter on 6.9 and 7.0.
				'public'       => true,
				'mcp'          => array( 'public' => true ),
			),
		);
		if ( $input ) {
			$args['input_schema'] = $input;
		}

		wp_register_ability( self::CATEGORY . '/' . $name, $args );
	}
}
