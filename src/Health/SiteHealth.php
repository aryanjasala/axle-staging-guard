<?php
/**
 * Site Health check.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Health;

use AryanX\Axle\StagingGuard\Admin\SettingsPage;
use AryanX\Axle\StagingGuard\Cron\Hold;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Gate\Gate;
use AryanX\Axle\StagingGuard\Http\Guard as HttpGuard;
use AryanX\Axle\StagingGuard\Live\PushCheck;
use AryanX\Axle\StagingGuard\Mail\Guard;
use AryanX\Axle\StagingGuard\Service;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Recipe;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a Axle Staging Guard test to Tools > Site Health.
 */
final class SiteHealth implements Service {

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
	 * Sets up the check.
	 *
	 * @param Settings    $settings    Saved settings.
	 * @param Environment $environment Environment detection.
	 * @param Guard       $mail        Email guard.
	 * @param HttpGuard   $http        Outgoing request guard.
	 * @param Gate        $gate        The password gate.
	 * @param Hold        $hold        Holds scheduled tasks.
	 * @param Recipe      $test_mode   The test-mode recipe.
	 * @param PushCheck   $push        Catches a staging database pushed to the live site.
	 */
	public function __construct( Settings $settings, Environment $environment, Guard $mail, HttpGuard $http, Gate $gate, Hold $hold, Recipe $test_mode, PushCheck $push ) {
		$this->settings    = $settings;
		$this->environment = $environment;
		$this->mail        = $mail;
		$this->http        = $http;
		$this->gate        = $gate;
		$this->hold        = $hold;
		$this->test_mode   = $test_mode;
		$this->push        = $push;
	}

	/**
	 * Registers the test.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * Adds the test to the direct (server-side) tests.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function add_test( array $tests ): array {
		$tests['direct']['axle_staging_guard'] = array(
			'label' => __( 'Axle Staging Guard', 'axle-staging-guard' ),
			'test'  => array( $this, 'run' ),
		);

		// These two only make sense on a copy that is not the live site.
		if ( $this->environment->is_guarded() ) {
			$tests['direct']['axle_staging_guard_gate']      = array(
				'label' => __( 'Axle Staging Guard password gate', 'axle-staging-guard' ),
				'test'  => array( $this, 'run_gate' ),
			);
			$tests['direct']['axle_staging_guard_tasks']     = array(
				'label' => __( 'Axle Staging Guard scheduled tasks', 'axle-staging-guard' ),
				'test'  => array( $this, 'run_tasks' ),
			);
			$tests['direct']['axle_staging_guard_test_mode'] = array(
				'label' => __( 'Axle Staging Guard test mode', 'axle-staging-guard' ),
				'test'  => array( $this, 'run_test_mode' ),
			);
		} else {
			// A copy's database pushed back to live brings the test-mode values the copy switched.
			$tests['direct']['axle_staging_guard_live_values'] = array(
				'label' => __( 'Axle Staging Guard settings from a copy on the live site', 'axle-staging-guard' ),
				'test'  => array( $this, 'run_live_values' ),
			);
		}

		return $tests;
	}

	/**
	 * Tests whether a copy's database brought test mode, "Discourage search engines" or its own choices to the live site.
	 *
	 * @return array Site Health result.
	 */
	public function run_live_values(): array {
		$action = sprintf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'tools.php?page=' . SettingsPage::SLUG ) ), esc_html__( 'Put the live values back', 'axle-staging-guard' ) );
		// Everything counts here, also what the viewer does not manage: the site is affected either way.
		$found = $this->push->findings( false );

		if ( $found ) {
			$lines = '';
			foreach ( $found as $item ) {
				$lines .= '<li><strong>' . esc_html( $item['label'] ) . ':</strong> ' . esc_html( $item['now'] ) . '</li>';
			}
			// Test mode, no email and no search engines hurt the live site now. The gate and the held list only shape the next copy.
			$hurts  = array_intersect( wp_list_pluck( $found, 'kind' ), array( 'test', 'mail', 'search' ) );
			$result = $this->result(
				$hurts ? 'critical' : 'recommended',
				__( 'Settings from a staging copy are on the live site', 'axle-staging-guard' ),
				'',
				$action,
				'axle_staging_guard_live_values'
			);

			$result['description'] = '<p>' . esc_html__( 'This database came from a copy of the site, for example when staging was pushed to live, and brought these with it:', 'axle-staging-guard' ) . '</p><ul class="ul-disc">' . $lines . '</ul><p>' . esc_html__( 'Tools > Staging Guard puts the live values back in one click.', 'axle-staging-guard' ) . '</p>';

			return $result;
		}

		return $this->result( 'good', __( 'No settings from a staging copy on the live site', 'axle-staging-guard' ), __( 'None of the settings a copy switches or tends to change came to the live site with a copy\'s database.', 'axle-staging-guard' ), '', 'axle_staging_guard_live_values' );
	}

	/**
	 * Tests whether this copy is open to anyone with its address.
	 *
	 * @return array Site Health result.
	 */
	public function run_gate(): array {
		$action = sprintf( '<p><a href="%s">%s</a></p>', esc_url( add_query_arg( 'tab', 'gate', admin_url( 'tools.php?page=' . SettingsPage::SLUG ) ) ), esc_html__( 'Open the password gate', 'axle-staging-guard' ) );

		if ( $this->gate->is_active() ) {
			return $this->result( 'good', __( 'This copy is behind a password', 'axle-staging-guard' ), __( 'Visitors who are not logged in need the password or a share link to see this copy.', 'axle-staging-guard' ), $action, 'axle_staging_guard_gate' );
		}

		return $this->result( 'recommended', __( 'This staging copy is open to anyone with its address', 'axle-staging-guard' ), __( 'Staging addresses show up in certificate logs and link lists, so people who were never told about this copy can find it. Turn on the password gate to keep them out, and let a client in with a share link.', 'axle-staging-guard' ), $action, 'axle_staging_guard_gate' );
	}

	/**
	 * Tests whether payment and mail plugins on this copy still hold live settings.
	 *
	 * @return array Site Health result.
	 */
	public function run_test_mode(): array {
		$action = sprintf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'tools.php?page=' . SettingsPage::SLUG . '#axle-sg-test-mode' ) ), esc_html__( 'Open test mode', 'axle-staging-guard' ) );
		$failed = $this->test_mode->failed();
		$live   = $this->test_mode->live_items();

		if ( $failed ) {
			return $this->result(
				'critical',
				__( 'Test mode could not be confirmed on this copy', 'axle-staging-guard' ),
				sprintf(
					/* translators: %s: names of plugins, separated by commas. */
					__( 'These were ticked for test mode, but the plugin itself still reads live settings on this copy: %s. Real cards can be charged or real email sent. Turn on test mode in each plugin on this copy.', 'axle-staging-guard' ),
					implode( ', ', $failed )
				),
				$action,
				'axle_staging_guard_test_mode'
			);
		}

		if ( $live ) {
			return $this->result(
				'recommended',
				__( 'Live payment or mail settings are still on this copy', 'axle-staging-guard' ),
				sprintf(
					/* translators: %s: names of plugins, separated by commas. */
					__( 'These plugins are not in test mode on this copy: %s. A copy of the live site can charge real cards or send real email through them. Tick them on the live site, so every copy switches them by itself, or switch them here.', 'axle-staging-guard' ),
					implode( ', ', $live )
				),
				$action,
				'axle_staging_guard_test_mode'
			);
		}

		$held = array_intersect_key( wp_list_pluck( $this->test_mode->items( false ), 'label', 'id' ), $this->test_mode->held() );
		$note = $held
			? sprintf(
				/* translators: %s: names of plugins, separated by commas. */
				__( 'Every supported payment and mail plugin that is set up here is in test mode, or kept off this copy because its live account is connected: %s.', 'axle-staging-guard' ),
				implode( ', ', $held )
			)
			: __( 'Every supported payment and mail plugin that is set up here is in test mode, or none is installed.', 'axle-staging-guard' );

		return $this->result( 'good', __( 'No live payment or mail settings found on this copy', 'axle-staging-guard' ), $note, $action, 'axle_staging_guard_test_mode' );
	}

	/**
	 * Tests whether tasks that look risky are still running on this copy.
	 *
	 * @return array Site Health result.
	 */
	public function run_tasks(): array {
		$action = sprintf( '<p><a href="%s">%s</a></p>', esc_url( add_query_arg( 'tab', 'tasks', admin_url( 'tools.php?page=' . SettingsPage::SLUG ) ) ), esc_html__( 'Open scheduled tasks', 'axle-staging-guard' ) );
		$tasks  = $this->hold->tasks();
		$open   = array_values( array_diff( $tasks->undecided_suggestions(), $tasks->held() ) );

		if ( $open ) {
			return $this->result(
				'recommended',
				__( 'Scheduled tasks that may reach the outside world are still running', 'axle-staging-guard' ),
				sprintf(
					/* translators: %s: names of scheduled tasks, separated by commas. */
					__( 'These tasks look like they send, export or sync data and nothing has been decided about them on this copy: %s. Hold the ones that should not run here.', 'axle-staging-guard' ),
					implode( ', ', array_slice( $open, 0, 5 ) ) . ( count( $open ) > 5 ? '...' : '' )
				),
				$action,
				'axle_staging_guard_tasks'
			);
		}

		return $this->result( 'good', __( 'Scheduled tasks on this copy are accounted for', 'axle-staging-guard' ), __( 'Every task that looks like it reaches the outside world has been held or left running on purpose.', 'axle-staging-guard' ), $action, 'axle_staging_guard_tasks' );
	}

	/**
	 * Runs the test.
	 *
	 * @return array Site Health result.
	 */
	public function run(): array {
		$guarded = $this->environment->is_guarded();
		$action  = sprintf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'tools.php?page=' . SettingsPage::SLUG ) ), esc_html__( 'Open Axle Staging Guard', 'axle-staging-guard' ) );

		if ( $guarded && $this->mail->wp_mail_is_replaced() ) {
			return $this->result( 'critical', __( 'Email from this staging copy can reach real people', 'axle-staging-guard' ), __( 'Another plugin has replaced wp_mail(), so Axle Staging Guard cannot stop email here. Turn off sending in that plugin on this copy.', 'axle-staging-guard' ), $action );
		}

		if ( $guarded && 'allow' === $this->mail->policy()['mode'] ) {
			return $this->result( 'recommended', __( 'This staging copy sends email normally', 'axle-staging-guard' ), __( 'Axle Staging Guard is set to send email normally, so customers can receive email from this copy.', 'axle-staging-guard' ), $action );
		}

		$http_open = $guarded && 'allow' === $this->http->policy()['mode'];
		$http_note = __( 'Outgoing requests are set to allow all, so payment gateways, CRM and marketing syncs, webhooks and other services can still be reached from this copy with live keys. Block all except the hosts you list, or switch to log only to see what this site calls.', 'axle-staging-guard' );

		$summary = sprintf(
			/* translators: 1: what happens to email, e.g. "Blocked", 2: what happens to outgoing requests, e.g. "Logged, not blocked", 3: "hidden" or "not hidden". */
			__( 'Email: %1$s. Outgoing requests: %2$s. Search engines: %3$s.', 'axle-staging-guard' ),
			$this->mail->describe(),
			$this->http->describe(),
			$this->settings->get( 'noindex' ) ? __( 'hidden', 'axle-staging-guard' ) : __( 'not hidden', 'axle-staging-guard' )
		);

		if ( $this->environment->is_staging_by_lock() ) {
			return $this->result(
				'recommended',
				__( 'This site is treated as staging because of the production lock', 'axle-staging-guard' ),
				$this->environment->explain() . ' ' . $summary . ' ' . __( 'If this is the live site and its address changed, lock it to this domain again. On a real staging copy, set WP_ENVIRONMENT_TYPE to staging in its wp-config.php to make it explicit.', 'axle-staging-guard' ) . ( $http_open ? ' ' . $http_note : '' ),
				$action
			);
		}

		if ( $http_open ) {
			return $this->result( 'recommended', __( 'This staging copy can call any outside service', 'axle-staging-guard' ), $http_note, $action );
		}

		if ( $guarded ) {
			return $this->result(
				'good',
				/* translators: %s: environment name, e.g. "Staging". */
				sprintf( __( 'This copy is guarded (%s)', 'axle-staging-guard' ), $this->environment->label() ),
				$summary,
				$action
			);
		}

		if ( 'default' === $this->environment->source() ) {
			$description = __( 'Nothing marks this site as the live one, so a copy of it on staging would also count as production and send real email. Set the production lock, or set WP_ENVIRONMENT_TYPE on each environment.', 'axle-staging-guard' );

			if ( null !== $this->environment->address_match() ) {
				/* translators: %s: site address. */
				$description .= ' ' . sprintf( __( 'The address %s looks like a copy\'s. Say on the Staging Guard screen whether it is one.', 'axle-staging-guard' ), $this->environment->address() );
				$action       = sprintf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'tools.php?page=' . SettingsPage::SLUG . '#axle-sg-address' ) ), esc_html__( 'Open Axle Staging Guard', 'axle-staging-guard' ) );
			}

			return $this->result( 'recommended', __( 'Staging copies of this site will not be detected', 'axle-staging-guard' ), $description, $action );
		}

		if ( 'constant' === $this->environment->source() && ! $this->environment->is_locked() && ! $this->environment->production_hosts() ) {
			return $this->result( 'recommended', __( 'A copy made with wp-config.php would count as the live site', 'axle-staging-guard' ), __( 'WP_ENVIRONMENT_TYPE says production here. A host\'s "clone site" and a backup restored on another server copy wp-config.php too, so such a copy would also say production and send real email. Set the production lock as well: a copy on another domain then counts as staging, whatever its wp-config.php says.', 'axle-staging-guard' ), $action );
		}

		return $this->result( 'good', __( 'Staging copies of this site will be guarded', 'axle-staging-guard' ), $this->environment->explain(), $action );
	}

	/**
	 * Builds a Site Health result.
	 *
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Heading.
	 * @param string $description Explanation.
	 * @param string $actions     Action links HTML.
	 * @param string $test        Name of the test.
	 * @return array
	 */
	private function result( string $status, string $label, string $description, string $actions, string $test = 'axle_staging_guard' ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'axle-staging-guard' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $actions,
			'test'        => $test,
		);
	}
}
