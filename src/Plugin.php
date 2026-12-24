<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard;

use AryanX\Axle\StagingGuard\Admin\AdminBar;
use AryanX\Axle\StagingGuard\Admin\ChangesTab;
use AryanX\Axle\StagingGuard\Admin\FamilyLine;
use AryanX\Axle\StagingGuard\Admin\LockNotice;
use AryanX\Axle\StagingGuard\Admin\NetworkSites;
use AryanX\Axle\StagingGuard\Admin\ProfileNotice;
use AryanX\Axle\StagingGuard\Admin\SettingsPage;
use AryanX\Axle\StagingGuard\Changes\Baseline;
use AryanX\Axle\StagingGuard\Changes\Report;
use AryanX\Axle\StagingGuard\Cli\ChangesCommand;
use AryanX\Axle\StagingGuard\Cli\Command;
use AryanX\Axle\StagingGuard\Cli\GateCommand;
use AryanX\Axle\StagingGuard\Cli\HoldCommand;
use AryanX\Axle\StagingGuard\Cli\LinkCommand;
use AryanX\Axle\StagingGuard\Cli\ProfileCommand;
use AryanX\Axle\StagingGuard\Cli\TestModeCommand;
use AryanX\Axle\StagingGuard\Cron\Hold;
use AryanX\Axle\StagingGuard\Cron\Log as CronLog;
use AryanX\Axle\StagingGuard\Cron\Tasks;
use AryanX\Axle\StagingGuard\Gate\Gate;
use AryanX\Axle\StagingGuard\Gate\Links;
use AryanX\Axle\StagingGuard\Health\SiteHealth;
use AryanX\Axle\StagingGuard\Http\Guard as HttpGuard;
use AryanX\Axle\StagingGuard\Http\Log as HttpLog;
use AryanX\Axle\StagingGuard\Live\PushCheck;
use AryanX\Axle\StagingGuard\Mail\Guard;
use AryanX\Axle\StagingGuard\Mail\Log;
use AryanX\Axle\StagingGuard\Profile\Profile;
use AryanX\Axle\StagingGuard\Search\Robots;
use AryanX\Axle\StagingGuard\TestMode\Recipe;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the services once and registers their hooks.
 *
 * The admin screen, Site Health check and WP-CLI commands load everywhere.
 * The guards (mail, search engines, admin bar) only load when this copy of
 * the site is not production.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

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
	 * Email guard.
	 *
	 * @var Guard
	 */
	private Guard $mail;

	/**
	 * Outgoing request guard.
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
	 * Catches a staging database pushed to the live site.
	 *
	 * @var PushCheck
	 */
	private PushCheck $push;

	/**
	 * The starting point of a copy.
	 *
	 * @var Baseline
	 */
	private Baseline $baseline;

	/**
	 * What changed on a copy since its starting point.
	 *
	 * @var Report
	 */
	private Report $changes;

	/**
	 * A copy's own settings, kept across a refresh from live.
	 *
	 * @var Profile
	 */
	private Profile $profile;

	/**
	 * Runs once when the plugin is activated.
	 *
	 * A fresh install starts with outgoing requests set to "log only": nothing
	 * breaks, and the list shows which services the site calls, so the allowlist
	 * can be written from facts. Sites that already have settings keep "allow"
	 * (the default in Settings), so an update or a reactivation never changes
	 * what a staging site can reach.
	 */
	public static function activate(): void {
		if ( false === get_option( Settings::OPTION ) ) {
			$settings = new Settings();

			// Versions before 2.1 saved nothing on activation, so their clean-up task tells a reactivation from a new install.
			if ( ! wp_next_scheduled( Log::PURGE_HOOK ) ) {
				( new Environment( $settings ) )->decide_address_rules( true );
			}
			$settings->update(
				array(
					'http_mode'    => 'log',
					// First set up at this address, so there are no earlier settings to miss.
					'copy_profile' => array( 'fresh' => Environment::hash( ( new Environment( $settings ) )->domain() ) ),
				)
			);
		}
	}

	/**
	 * Starts the plugin. Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register();
		}
	}

	/**
	 * The running instance.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Builds the shared objects.
	 */
	private function __construct() {
		$this->settings    = new Settings();
		$this->environment = new Environment( $this->settings );
		// Before anything asks whether to guard. Only a site from before the address rules has nothing saved here.
		if ( ! wp_installing() ) {
			$this->environment->decide_address_rules();
		}
		$this->mail      = new Guard( $this->settings, $this->environment, new Log( $this->settings ) );
		$this->http      = new HttpGuard( $this->settings, $this->environment, new HttpLog( $this->mail->log() ) );
		$this->gate      = new Gate( $this->settings, $this->environment, new Links( $this->settings ) );
		$this->hold      = new Hold( $this->settings, new Tasks( $this->settings ), new CronLog( $this->mail->log() ) );
		$this->test_mode = new Recipe( $this->settings, $this->environment );
		$this->push      = new PushCheck( $this->settings, $this->environment, $this->test_mode, $this->hold->tasks() );
		$this->baseline  = new Baseline( $this->environment );
		$this->changes   = new Report( $this->baseline, $this->test_mode );
		$this->profile   = new Profile( $this->settings, $this->environment );
	}

	/**
	 * Environment detection, for other plugins.
	 *
	 * @return Environment
	 */
	public function environment(): Environment {
		return $this->environment;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		// Before anything reads the settings: a refresh from live took the copy's own back, and the gate below must see them.
		$this->profile->restore_if_needed();

		$services = array(
			$this->mail->log(),
			$this->http->log(),
			$this->hold->log(),
			$this->gate->links(),
			// Stamps every copy on its first request, and on the live site catches a copy's database that came back.
			$this->push,
			// Notes a copy's settings, plugins and roles on its first request, before the recipe changes anything. On the live site it only drops a record that came with a pushed database.
			$this->baseline,
			new SettingsPage( $this->settings, $this->environment, $this->mail, $this->http, $this->gate, $this->hold, $this->test_mode, $this->push, new ChangesTab( $this->environment, $this->changes ) ),
			new SiteHealth( $this->settings, $this->environment, $this->mail, $this->http, $this->gate, $this->hold, $this->test_mode, $this->push ),
			new LockNotice( $this->environment ),
			$this->profile,
			new ProfileNotice( $this->profile ),
			new Abilities( $this->settings, $this->environment, $this->mail, $this->http, $this->gate, $this->hold, $this->test_mode, $this->changes ),
			new FamilyLine(),
		);

		if ( $this->environment->is_guarded() ) {
			$services[] = $this->mail;
			$services[] = $this->http;
			$services[] = $this->hold;
			// Switches the ticked items to test mode on the first request on this copy. Never registered on the live site.
			$services[] = $this->test_mode;
			// Registered while guarded only. The gate then checks the switch and the password itself.
			if ( $this->settings->get( 'gate_enabled' ) || has_filter( 'axle_staging_guard_gate_enabled' ) ) {
				$services[] = $this->gate;
			}
			$services[] = new AdminBar( $this->environment, $this->mail );
			if ( $this->settings->get( 'noindex' ) ) {
				$services[] = new Robots();
			}
		}

		// Shared with the other Axle plugins through AxleUi::environment_type(). Registered everywhere: the answer is "production" on the live site.
		add_filter( 'axle_environment_type', array( $this->environment, 'publish_type' ) );
		add_action( 'init', array( $this->environment, 'announce_address_guard' ) );

		if ( is_multisite() ) {
			$services[] = new NetworkSites( $this->settings );
		}

		foreach ( $services as $service ) {
			$service->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'axle-staging-guard', new Command( $this->settings, $this->environment, $this->mail, $this->http ) );
			\WP_CLI::add_command( 'axle-staging-guard gate', new GateCommand( $this->settings, $this->gate ) );
			\WP_CLI::add_command( 'axle-staging-guard gate link', new LinkCommand( $this->gate ) );
			\WP_CLI::add_command( 'axle-staging-guard hold', new HoldCommand( $this->settings, $this->hold ) );
			\WP_CLI::add_command( 'axle-staging-guard profile', new ProfileCommand( $this->profile ) );
			\WP_CLI::add_command( 'axle-staging-guard changes', new ChangesCommand( $this->environment, $this->changes ) );
			\WP_CLI::add_command( 'axle-staging-guard test-mode', new TestModeCommand( $this->test_mode, $this->environment, $this->push ) );
		}
	}
}
