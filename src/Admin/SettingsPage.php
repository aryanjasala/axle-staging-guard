<?php
/**
 * Tools > Staging Guard.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Admin;

use AryanX\Axle\StagingGuard\Cron\Hold;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Gate\Gate;
use AryanX\Axle\StagingGuard\Http\Guard as HttpGuard;
use AryanX\Axle\StagingGuard\Http\Rules as HttpRules;
use AryanX\Axle\StagingGuard\Live\PushCheck;
use AryanX\Axle\StagingGuard\Mail\Guard;
use AryanX\Axle\StagingGuard\Request;
use AryanX\Axle\StagingGuard\Service;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Adapters;
use AryanX\Axle\StagingGuard\TestMode\Recipe;
use const AryanX\Axle\StagingGuard\PLUGIN_FILE;
use const AryanX\Axle\StagingGuard\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Status, settings, production lock, test email, test URL and the stopped email and request lists,
 * with tabs for the password gate and the scheduled tasks.
 */
final class SettingsPage implements Service {

	public const SLUG = 'axle-staging-guard';

	private const ACTION = 'axle_staging_guard';

	public const UNDO_ACTION = 'axle_staging_guard_undo';

	private const STEPS_META = 'axle_staging_guard_steps_dismissed';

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
	 * The Password gate tab.
	 *
	 * @var GateTab
	 */
	private GateTab $gate_tab;

	/**
	 * The Scheduled tasks tab.
	 *
	 * @var TasksTab
	 */
	private TasksTab $tasks_tab;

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
	 * The Changes tab.
	 *
	 * @var ChangesTab
	 */
	private ChangesTab $changes_tab;

	/**
	 * The card about an address that looks like a copy's.
	 *
	 * @var AddressCard
	 */
	private AddressCard $address_card;

	/**
	 * Sets up the screen.
	 *
	 * @param Settings    $settings    Saved settings.
	 * @param Environment $environment Environment detection.
	 * @param Guard       $mail        Email guard.
	 * @param HttpGuard   $http        Outgoing request guard.
	 * @param Gate        $gate        The password gate.
	 * @param Hold        $hold        Holds scheduled tasks.
	 * @param Recipe      $test_mode   The test-mode recipe.
	 * @param PushCheck   $push        Catches a staging database pushed to the live site.
	 * @param ChangesTab  $changes_tab The Changes tab.
	 */
	public function __construct( Settings $settings, Environment $environment, Guard $mail, HttpGuard $http, Gate $gate, Hold $hold, Recipe $test_mode, PushCheck $push, ChangesTab $changes_tab ) {
		$this->settings    = $settings;
		$this->environment = $environment;
		$this->mail        = $mail;
		$this->http        = $http;
		$this->gate        = $gate;
		$this->hold        = $hold;
		$this->test_mode   = $test_mode;
		$this->push        = $push;
		$this->gate_tab    = new GateTab( $settings, $environment, $gate );
		$this->tasks_tab   = new TasksTab( $settings, $environment, $hold );
		$this->changes_tab = $changes_tab;

		$this->address_card = new AddressCard( $environment );
	}

	/**
	 * Adds the menu entry and form handler.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_form' ) );
		add_action( 'admin_post_' . self::UNDO_ACTION, array( $this, 'handle_undo' ) );
		$this->gate_tab->register();
		$this->tasks_tab->register();
		$this->changes_tab->register();
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'add_settings_link' ) );
	}

	/**
	 * Capability needed to see and change Axle Staging Guard.
	 *
	 * On multisite only network admins may, so one site admin on a staging
	 * network cannot switch email back on for everyone.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to see and change Axle Staging Guard.
		 *
		 * @param string $capability Default manage_options, or manage_network_options on multisite.
		 */
		return (string) apply_filters( 'axle_staging_guard_capability', is_multisite() ? 'manage_network_options' : 'manage_options' );
	}

	/**
	 * Registers Tools > Staging Guard.
	 */
	public function add_page(): void {
		$hook = add_management_page(
			__( 'Axle Staging Guard', 'axle-staging-guard' ),
			__( 'Staging Guard', 'axle-staging-guard' ),
			self::capability(),
			self::SLUG,
			array( $this, 'render' )
		);

		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( $this, 'enqueue_styles' ) );
			add_action( "admin_print_scripts-{$hook}", array( $this, 'enqueue_scripts' ) );
			add_action( "load-{$hook}", array( $this, 'add_help' ) );
		}
	}

	/**
	 * The tab being shown: settings, gate, tasks, changes or logs.
	 *
	 * @return string
	 */
	private function current_tab(): string {
		$tab = Request::key( 'tab' );

		return in_array( $tab, array( 'settings', 'gate', 'tasks', 'changes', 'logs' ), true ) ? $tab : 'settings';
	}

	/**
	 * Adds the Help tabs for the tab being shown.
	 */
	public function add_help(): void {
		switch ( $this->current_tab() ) {
			case 'gate':
				AxleUi::help_tabs( GateTab::help() );
				return;

			case 'tasks':
				AxleUi::help_tabs( TasksTab::help() );
				return;

			case 'changes':
				AxleUi::help_tabs( ChangesTab::help() );
				return;

			case 'logs':
				AxleUi::help_tabs(
					array(
						array(
							'id'      => 'logs',
							'title'   => __( 'Logs', 'axle-staging-guard' ),
							'content' => '<p>' . esc_html__( 'The email and outgoing requests this copy stopped or recorded. Test a URL shows what would happen to an address without sending anything. Send a test email shows what happens to email from this copy.', 'axle-staging-guard' ) . '</p>',
						),
					)
				);
				return;
		}

		AxleUi::help_tabs(
			array(
				array(
					'id'      => 'overview',
					'title'   => __( 'Overview', 'axle-staging-guard' ),
					'content' => '<p>' . esc_html__( 'Staging Guard makes a copy of your site safe to work on. On any copy that is not the live site it stops email from reaching real people, can stop calls to other services, asks search engines to stay away and labels the admin bar. On the live site it does nothing.', 'axle-staging-guard' ) . '</p>',
				),
				array(
					'id'      => 'lock',
					'title'   => __( 'Production lock', 'axle-staging-guard' ),
					'content' => '<p>' . esc_html__( 'WordPress cannot tell a copy from the live site unless you say so. Lock production once, on the live site. Every copy of its database on another domain is then treated as staging, with no change to wp-config.php.', 'axle-staging-guard' ) . '</p>',
				),
				array(
					'id'      => 'email',
					'title'   => __( 'Email', 'axle-staging-guard' ),
					'content' => '<p>' . esc_html__( 'Blocking is the safe choice. Redirect sends every email to one test address. The "always deliver to" list lets your own team receive real email. Stopped email is listed at the bottom, and message bodies are only kept if you turn that on.', 'axle-staging-guard' ) . '</p>',
				),
				array(
					'id'      => 'test-mode',
					'title'   => __( 'Test mode on copies', 'axle-staging-guard' ),
					'content' => '<p>' . esc_html__( 'On the live site, tick the payment and mail plugins that every copy should switch to test mode. The choice is saved in the database and does nothing on the live site. On the first request on a copy, each ticked item switches to test mode once, the old value is kept, and you can undo each item.', 'axle-staging-guard' ) . '</p>',
				),
				array(
					'id'      => 'requests',
					'title'   => __( 'Calls to other services', 'axle-staging-guard' ),
					'content' => '<p>' . esc_html__( 'Start with log only to see which services this site calls. Then block everything except the hosts you list. Use Test a URL to check what would happen to an address before anything is sent.', 'axle-staging-guard' ) . '</p>',
				),
			)
		);
	}

	/**
	 * Screen script: copy buttons, in-place confirm steps and live announcements.
	 */
	public function enqueue_scripts(): void {
		wp_enqueue_script( 'axle-staging-guard-admin', plugins_url( 'assets/admin.js', PLUGIN_FILE ), array( 'wp-a11y', 'wp-i18n', 'wp-hooks' ), VERSION, true );
		wp_set_script_translations( 'axle-staging-guard-admin', 'axle-staging-guard' );
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Action links.
	 * @return string[]
	 */
	public function add_settings_link( array $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ), esc_html__( 'Settings', 'axle-staging-guard' ) ) );

		return $links;
	}

	/**
	 * Screen styles.
	 */
	public function enqueue_styles(): void {
		AxleUi::enqueue();
		wp_enqueue_style( 'axle-staging-guard-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
	}

	/**
	 * Prints the screen: header, tabs and the tab being shown.
	 */
	public function render(): void {
		$tab   = $this->current_tab();
		$tones = array(
			'production'  => 'neutral',
			'staging'     => 'warning',
			'development' => 'info',
			'local'       => 'good',
		);
		$tone  = $tones[ $this->environment->type() ] ?? 'neutral';
		?>
		<div class="wrap axle-ui axle-sg-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Staging Guard', 'axle-staging-guard' ); ?></h1>
			<span class="axle-status"><span class="axle-badge axle-badge--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $this->environment->found_label() ); ?></span></span>
			<hr class="wp-header-end">

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Staging Guard sections', 'axle-staging-guard' ); ?>">
				<?php
				$tabs = array(
					'settings' => __( 'Guards', 'axle-staging-guard' ),
					'gate'     => __( 'Password gate', 'axle-staging-guard' ),
					'tasks'    => __( 'Scheduled tasks', 'axle-staging-guard' ),
					'changes'  => __( 'Changes', 'axle-staging-guard' ),
					'logs'     => __( 'Logs', 'axle-staging-guard' ),
				);
				foreach ( $tabs as $slug => $label ) {
					if ( $slug === $tab ) {
						printf(
							'<a href="%1$s" class="nav-tab nav-tab-active" aria-current="page">%2$s</a>',
							esc_url( add_query_arg( 'tab', $slug, admin_url( 'tools.php?page=' . self::SLUG ) ) ),
							esc_html( $label )
						);
					} else {
						printf(
							'<a href="%1$s" class="nav-tab">%2$s</a>',
							esc_url( add_query_arg( 'tab', $slug, admin_url( 'tools.php?page=' . self::SLUG ) ) ),
							esc_html( $label )
						);
					}
				}
				?>
			</nav>

			<?php
			$this->address_card->render(
				function ( string $task, string $label, string $classes ): void {
					$this->render_button( $task, $label, $classes );
				},
				static function ( string $task ): void {
					wp_nonce_field( self::ACTION );
					printf( '<input type="hidden" name="action" value="%1$s"><input type="hidden" name="task" value="%2$s">', esc_attr( self::ACTION ), esc_attr( $task ) );
				}
			);

			if ( 'gate' === $tab ) {
				$this->gate_tab->render();
			} elseif ( 'tasks' === $tab ) {
				$this->tasks_tab->render();
			} elseif ( 'changes' === $tab ) {
				$this->changes_tab->render();
			} elseif ( 'logs' === $tab ) {
				$this->render_logs_tab();
			} else {
				$this->render_overview();
			}
			?>

			<?php AxleUi::footer(); ?>
		</div>
		<?php
	}

	/**
	 * Prints the first tab: what the guards do and their settings.
	 */
	private function render_overview(): void {
		$guarded = $this->environment->is_guarded();
		$policy  = $this->mail->policy();
		$today   = $this->mail->log()->count_since( time() - DAY_IN_SECONDS );
		$mail_on = $guarded && 'allow' !== $policy['mode'];
		$http    = $this->http->policy();
		$http_in = $this->http->log()->count_since( time() - DAY_IN_SECONDS );
		$http_ui = array(
			'block' => 'good',
			'log'   => 'info',
			'allow' => 'warning',
		);
		$hide_on = $guarded && $this->settings->get( 'noindex' );
		?>
			<?php $this->render_notices(); ?>

			<?php $this->render_live_values(); ?>

			<p class="axle-intro"><?php esc_html_e( 'On every copy of your site that is not the live one, this stops email from reaching real people, can stop or record calls to other services such as payment gateways and CRMs, asks search engines to stay away and labels the admin bar. On the live site it does nothing.', 'axle-staging-guard' ); ?></p>

			<?php $this->render_steps(); ?>

			<div class="axle-grid axle-sg-states">
				<section class="axle-card axle-sg-state">
					<h2 class="axle-card__title"><?php esc_html_e( 'This copy', 'axle-staging-guard' ); ?></h2>
					<p><span class="axle-badge axle-badge--<?php echo esc_attr( $guarded ? 'good' : 'neutral' ); ?>"><?php echo $guarded ? esc_html__( 'Guards on', 'axle-staging-guard' ) : esc_html__( 'Guards off', 'axle-staging-guard' ); ?></span></p>
					<p><?php echo esc_html( $this->environment->explain() ); ?></p>
				</section>
				<section class="axle-card axle-sg-state">
					<h2 class="axle-card__title"><?php esc_html_e( 'Email', 'axle-staging-guard' ); ?></h2>
					<p><span class="axle-badge axle-badge--<?php echo esc_attr( $mail_on ? 'good' : ( $guarded ? 'warning' : 'neutral' ) ); ?>"><?php echo esc_html( $guarded ? $this->mail->describe() : __( 'Sent normally (live site)', 'axle-staging-guard' ) ); ?></span></p>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of emails. */
								_n( '%d email stopped in the last 24 hours.', '%d emails stopped in the last 24 hours.', $today, 'axle-staging-guard' ),
								$today
							)
						);
						?>
					</p>
				</section>
				<section class="axle-card axle-sg-state">
					<h2 class="axle-card__title"><?php esc_html_e( 'Outgoing requests', 'axle-staging-guard' ); ?></h2>
					<p><span class="axle-badge axle-badge--<?php echo esc_attr( $guarded ? $http_ui[ $http['mode'] ] : 'neutral' ); ?>"><?php echo esc_html( $guarded ? $this->http->describe() : __( 'Not changed (live site)', 'axle-staging-guard' ) ); ?></span></p>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of different requests. */
								_n( '%d different request stopped or recorded in the last 24 hours.', '%d different requests stopped or recorded in the last 24 hours.', $http_in, 'axle-staging-guard' ),
								$http_in
							)
						);
						?>
					</p>
				</section>
				<section class="axle-card axle-sg-state">
					<h2 class="axle-card__title"><?php esc_html_e( 'Search engines', 'axle-staging-guard' ); ?></h2>
					<p>
						<span class="axle-badge axle-badge--<?php echo esc_attr( $hide_on ? 'good' : ( $guarded ? 'warning' : 'neutral' ) ); ?>">
							<?php
							if ( ! $guarded ) {
								esc_html_e( 'Not changed (live site)', 'axle-staging-guard' );
							} elseif ( $this->settings->get( 'noindex' ) ) {
								esc_html_e( 'Hidden', 'axle-staging-guard' );
							} else {
								esc_html_e( 'Not hidden', 'axle-staging-guard' );
							}
							?>
						</span>
					</p>
					<p><?php esc_html_e( 'Noindex header and meta tag, a blocking robots.txt, and no sitemap.', 'axle-staging-guard' ); ?></p>
				</section>
			</div>

			<?php if ( $this->mail->wp_mail_is_replaced() ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'Another plugin has replaced the wp_mail() function, so Axle Staging Guard cannot stop or redirect email on this site. Turn off sending in that plugin on staging.', 'axle-staging-guard' ); ?></p></div>
			<?php endif; ?>

			<div class="axle-sg-columns">
				<div class="axle-sg-main">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( self::ACTION ); ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
						<input type="hidden" name="task" value="save">

						<section class="axle-card">
							<h2 class="axle-card__title"><?php esc_html_e( 'When this is not the live site', 'axle-staging-guard' ); ?></h2>
							<?php $this->render_mail_fields( $policy ); ?>
						</section>

						<section class="axle-card axle-sg-http" id="axle-sg-http">
							<h2 class="axle-card__title"><?php esc_html_e( 'Calls to other services', 'axle-staging-guard' ); ?></h2>
							<?php $this->render_http_fields( $http ); ?>
						</section>

						<section class="axle-card axle-sg-test-mode" id="axle-sg-test-mode">
							<h2 class="axle-card__title"><?php esc_html_e( 'Test mode on every copy', 'axle-staging-guard' ); ?></h2>
							<?php $this->render_test_mode_fields(); ?>
						</section>

						<?php submit_button( __( 'Save settings', 'axle-staging-guard' ) ); ?>
					</form>

					<?php $this->render_test_mode_results(); ?>
				</div>

				<div class="axle-sg-side">
					<section class="axle-card axle-sg-lock">
						<h2 class="axle-card__title" id="axle-sg-lock"><?php esc_html_e( 'Production lock', 'axle-staging-guard' ); ?></h2>
						<?php $this->render_lock(); ?>
					</section>
				</div>
			</div>
		<?php
	}

	/**
	 * Prints the production lock card. It shows on every site, also when WP_ENVIRONMENT_TYPE is set.
	 */
	private function render_lock(): void {
		$guarded = $this->environment->is_guarded();

		if ( $this->environment->is_locked() ) {
			echo '<p>' . esc_html( $guarded ? __( 'The lock names the live site\'s domain, and this is not it, so this copy counts as staging.', 'axle-staging-guard' ) : __( 'Set on this domain. Every copy of this database on another domain counts as staging, whatever its wp-config.php says.', 'axle-staging-guard' ) ) . '</p>';
			Confirm::render(
				array(
					'id'      => 'axle-sg-unlock',
					'action'  => self::ACTION,
					'fields'  => array( 'task' => 'unlock' ),
					'open'    => __( 'Remove production lock', 'axle-staging-guard' ),
					'message' => $guarded
						? __( 'Every guard on this copy turns off, and email from it goes to real people. You can undo it on the next screen.', 'axle-staging-guard' )
						: __( 'Copies of this site are then no longer told apart from the live site, unless WP_ENVIRONMENT_TYPE or AXLE_STAGING_GUARD_PRODUCTION_HOSTS says so. You can undo it on the next screen.', 'axle-staging-guard' ),
					'submit'  => __( 'Remove the lock', 'axle-staging-guard' ),
					'cancel'  => __( 'Keep the lock', 'axle-staging-guard' ),
					'style'   => '',
					'class'   => 'button',
				)
			);
			return;
		}

		if ( 'address' === $this->environment->source() ) {
			echo '<p>' . esc_html__( 'This site counts as a copy because of its address. Set the lock only if this is the live site.', 'axle-staging-guard' ) . '</p>';
			if ( ! $this->address_card->is_shown() ) {
				/* translators: %s: domain name. */
				$this->render_button( 'address_live', sprintf( __( 'This is the live site: lock to %s', 'axle-staging-guard' ), $this->environment->domain() ) );
			}
			return;
		}

		if ( $guarded ) {
			// Locking here would name this copy as the live site, and the lock travels with the database.
			echo '<p>' . esc_html__( 'This copy already counts as staging. Set the lock on the live site, so every copy of its database is told apart, with no change to wp-config.php.', 'axle-staging-guard' ) . '</p>';
			return;
		}

		echo '<p>' . esc_html__( 'Set this once on the live site. Every copy of its database on another domain is then treated as staging, with no change to wp-config.php.', 'axle-staging-guard' ) . '</p>';
		if ( 'constant' === $this->environment->source() ) {
			echo '<p class="description">' . esc_html__( 'WP_ENVIRONMENT_TYPE says production here. A host\'s "clone site" or a backup restored elsewhere copies wp-config.php too, so the copy would say production as well. The lock tells it apart.', 'axle-staging-guard' ) . '</p>';
		}
		/* translators: %s: domain name. */
		$this->render_button( 'lock', sprintf( __( 'This is the live site: lock to %s', 'axle-staging-guard' ), $this->environment->domain() ) );
	}

	/**
	 * Prints the email and search engine fields. They sit inside the one settings form.
	 *
	 * @param array $policy Mail policy in effect.
	 */
	private function render_mail_fields( array $policy ): void {
		$settings = $this->settings->all();
		?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Outgoing email', 'axle-staging-guard' ); ?></th>
					<td>
						<fieldset <?php disabled( $policy['locked'] ); ?>>
							<legend class="screen-reader-text"><?php esc_html_e( 'Outgoing email', 'axle-staging-guard' ); ?></legend>
							<label><input type="radio" name="mail_mode" value="block" <?php checked( 'block', $settings['mail_mode'] ); ?>> <?php esc_html_e( 'Block (recommended)', 'axle-staging-guard' ); ?></label><br>
							<label><input type="radio" name="mail_mode" value="redirect" <?php checked( 'redirect', $settings['mail_mode'] ); ?>> <?php esc_html_e( 'Send everything to one test address', 'axle-staging-guard' ); ?></label><br>
							<label for="axle-sg-redirect-to" class="screen-reader-text"><?php esc_html_e( 'Test address', 'axle-staging-guard' ); ?></label>
							<input type="email" id="axle-sg-redirect-to" class="regular-text axle-sg-indent" name="redirect_to" value="<?php echo esc_attr( $settings['redirect_to'] ); ?>" placeholder="qa@example.com"><br>
							<label><input type="radio" name="mail_mode" value="allow" <?php checked( 'allow', $settings['mail_mode'] ); ?>> <?php esc_html_e( 'Send normally', 'axle-staging-guard' ); ?></label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="axle-sg-allowlist"><?php esc_html_e( 'Always deliver to', 'axle-staging-guard' ); ?></label></th>
					<td>
						<textarea id="axle-sg-allowlist" name="allowlist" rows="3" class="large-text code" placeholder="@youragency.com&#10;client@example.com" <?php disabled( $policy['locked'] ); ?>><?php echo esc_textarea( implode( "\n", (array) $settings['allowlist'] ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One address or @domain per line. These recipients get email normally, so your team can test real flows. Everyone else is blocked or redirected.', 'axle-staging-guard' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Email log', 'axle-staging-guard' ); ?></th>
					<td>
						<label><input type="checkbox" name="keep_bodies" value="1" <?php checked( $settings['keep_bodies'] ); ?> <?php disabled( $this->settings->is_fixed( 'keep_bodies' ) ); ?>> <?php esc_html_e( 'Keep message bodies in the log', 'axle-staging-guard' ); ?></label>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of days. */
									_n( 'Useful for checking email content on staging. Off by default because emails can contain personal data and password reset links. Entries are deleted after %d day.', 'Useful for checking email content on staging. Off by default because emails can contain personal data and password reset links. Entries are deleted after %d days.', $this->mail->log()->days(), 'axle-staging-guard' ),
									$this->mail->log()->days()
								)
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Search engines', 'axle-staging-guard' ); ?></th>
					<td>
						<label><input type="checkbox" name="noindex" value="1" <?php checked( $settings['noindex'] ); ?> <?php disabled( $this->settings->is_fixed( 'noindex' ) ); ?>> <?php esc_html_e( 'Hide from search engines', 'axle-staging-guard' ); ?></label>
					</td>
				</tr>
			</table>
			<?php if ( $policy['locked'] ) : ?>
				<p class="description"><?php esc_html_e( 'Email settings are fixed in wp-config.php (AXLE_STAGING_GUARD_MAIL_MODE, AXLE_STAGING_GUARD_REDIRECT_TO or AXLE_STAGING_GUARD_ALLOWLIST).', 'axle-staging-guard' ); ?></p>
			<?php endif; ?>
			<?php if ( $this->settings->is_fixed( 'keep_bodies' ) || $this->settings->is_fixed( 'noindex' ) ) : ?>
				<p class="description"><?php esc_html_e( 'Greyed-out settings are fixed in wp-config.php (AXLE_STAGING_GUARD_KEEP_BODIES or AXLE_STAGING_GUARD_NOINDEX).', 'axle-staging-guard' ); ?></p>
			<?php endif; ?>
		<?php
	}

	/**
	 * Prints the stopped email log.
	 *
	 * @param array[] $log Log entries.
	 */
	private function render_log( array $log ): void {
		$actions = array(
			'blocked'        => __( 'Blocked', 'axle-staging-guard' ),
			'redirected'     => __( 'Redirected', 'axle-staging-guard' ),
			'partly_blocked' => __( 'Partly blocked', 'axle-staging-guard' ),
		);
		$tones   = array(
			'blocked'        => 'error',
			'redirected'     => 'info',
			'partly_blocked' => 'warning',
		);
		?>
		<section class="axle-card axle-sg-log">
			<h2 class="axle-card__title"><?php esc_html_e( 'Stopped email', 'axle-staging-guard' ); ?></h2>
			<?php if ( ! $log ) : ?>
				<div class="axle-empty">
					<p><?php esc_html_e( 'No email has been stopped yet. Email that this copy blocks or redirects is listed here.', 'axle-staging-guard' ); ?></p>
				</div>
			<?php else : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Stopped email', 'axle-staging-guard' ); ?>">
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'When', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'To', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Subject', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What happened', 'axle-staging-guard' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $log as $entry ) : ?>
							<tr class="axle-sg-log__row">
								<td>
									<?php echo wp_kses( AxleUi::relative_time( (int) $entry['time'] ), Html::allowed() ); ?>
								</td>
								<td><?php echo esc_html( $entry['to'] ); ?></td>
								<td>
									<?php if ( ! empty( $entry['body'] ) ) : ?>
										<details>
											<summary><?php echo esc_html( $entry['subject'] ); ?></summary>
											<pre class="axle-sg-log__body"><?php echo esc_html( $entry['body'] ); ?></pre>
										</details>
									<?php else : ?>
										<?php echo esc_html( $entry['subject'] ); ?>
									<?php endif; ?>
								</td>
								<td>
									<span class="axle-badge axle-badge--<?php echo esc_attr( $tones[ $entry['action'] ] ?? 'neutral' ); ?>"><?php echo esc_html( $actions[ $entry['action'] ] ?? $entry['action'] ); ?></span>
									<?php if ( ! empty( $entry['delivered'] ) ) : ?>
										<br><small>
											<?php
											/* translators: %s: email addresses. */
											echo esc_html( sprintf( __( 'Still delivered to %s', 'axle-staging-guard' ), $entry['delivered'] ) );
											?>
										</small>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
		</section>

		<?php if ( $log ) : ?>
			<section class="axle-card axle-card--danger">
				<h2 class="axle-card__title"><?php esc_html_e( 'Clear the email list', 'axle-staging-guard' ); ?></h2>
				<p><?php esc_html_e( 'Removes every entry from the list above, including saved message bodies. The emails themselves are not affected. This cannot be undone.', 'axle-staging-guard' ); ?></p>
				<?php
				Confirm::render(
					array(
						'id'      => 'axle-sg-clear-mail',
						'action'  => self::ACTION,
						'fields'  => array( 'task' => 'clear_log' ),
						'open'    => __( 'Clear list', 'axle-staging-guard' ),
						'message' => __( 'This removes every stopped email from the list, including saved message bodies. The emails themselves are not affected. It cannot be undone.', 'axle-staging-guard' ),
						'submit'  => __( 'Clear list', 'axle-staging-guard' ),
						'cancel'  => __( 'Keep the list', 'axle-staging-guard' ),
						'class'   => 'button axle-button--danger',
					)
				);
				?>
			</section>
		<?php endif; ?>
		<?php
	}

	/**
	 * Prints the outgoing request fields. They sit inside the one settings form.
	 *
	 * @param array $http Outgoing request policy in effect.
	 */
	private function render_http_fields( array $http ): void {
		$saved = $this->settings->all();
		$fixed = HttpGuard::fixed();
		?>
		<p><?php esc_html_e( 'Payment gateways, CRM and marketing syncs, webhooks and license checks make requests from the server, so a copy of the live site can still reach them with live keys. This applies to requests made through the WordPress HTTP API.', 'axle-staging-guard' ); ?></p>
			<input type="hidden" name="http_present" value="1">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Outgoing requests', 'axle-staging-guard' ); ?></th>
					<td>
						<fieldset <?php disabled( $fixed['mode'] ); ?>>
							<legend class="screen-reader-text"><?php esc_html_e( 'Outgoing requests', 'axle-staging-guard' ); ?></legend>
							<label><input type="radio" name="http_mode" value="block" <?php checked( 'block', $saved['http_mode'] ); ?>> <?php esc_html_e( 'Block all except allowed hosts', 'axle-staging-guard' ); ?></label><br>
							<label><input type="radio" name="http_mode" value="log" <?php checked( 'log', $saved['http_mode'] ); ?>> <?php esc_html_e( 'Log only: let everything through and record it', 'axle-staging-guard' ); ?></label><br>
							<label><input type="radio" name="http_mode" value="allow" <?php checked( 'allow', $saved['http_mode'] ); ?>> <?php esc_html_e( 'Allow all', 'axle-staging-guard' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'A blocked request fails with an error, so the plugin that made it handles it like a network problem. Start with log only to see which services this site calls.', 'axle-staging-guard' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="axle-sg-http-allow"><?php esc_html_e( 'Allowed hosts', 'axle-staging-guard' ); ?></label></th>
					<td>
						<textarea id="axle-sg-http-allow" name="http_allowlist" rows="3" class="large-text code" placeholder="sandbox.paypal.com&#10;*.youragency.com" <?php disabled( $fixed['allowlist'] ); ?>><?php echo esc_textarea( implode( "\n", (array) $saved['http_allowlist'] ) ); ?></textarea>
						<p class="description">
							<?php esc_html_e( 'One host per line. Requests to these always go through. A name like *.example.com covers every subdomain but not example.com itself.', 'axle-staging-guard' ); ?>
						</p>
						<p class="description axle-sg-always">
							<?php
							/* translators: %s: list of host names. */
							echo esc_html( sprintf( __( 'Always allowed: %s, and this machine (localhost, 127.0.0.1).', 'axle-staging-guard' ), implode( ', ', $http['defaults'] ) ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="axle-sg-http-block"><?php esc_html_e( 'Blocked hosts', 'axle-staging-guard' ); ?></label></th>
					<td>
						<textarea id="axle-sg-http-block" name="http_blocklist" rows="3" class="large-text code" placeholder="api.stripe.com&#10;*.mailchimp.com" <?php disabled( $fixed['blocklist'] ); ?>><?php echo esc_textarea( implode( "\n", (array) $saved['http_blocklist'] ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Optional. One host per line. These are blocked in every mode, even in allow all and log only, and even when they are also allowed above.', 'axle-staging-guard' ); ?></p>
					</td>
				</tr>
			</table>
			<?php if ( $http['locked'] ) : ?>
				<p class="description"><?php esc_html_e( 'Greyed-out request settings are fixed in wp-config.php (AXLE_STAGING_GUARD_HTTP_MODE, AXLE_STAGING_GUARD_HTTP_ALLOWED_HOSTS or AXLE_STAGING_GUARD_HTTP_BLOCKED_HOSTS).', 'axle-staging-guard' ); ?></p>
			<?php endif; ?>
		<?php
	}

	/**
	 * Prints the list of stopped and recorded requests.
	 *
	 * @param array $http Outgoing request policy in effect.
	 */
	private function render_http_log( array $http ): void {
		$log     = $this->http->log()->all();
		$actions = array(
			'blocked' => __( 'Blocked', 'axle-staging-guard' ),
			'logged'  => __( 'Logged', 'axle-staging-guard' ),
		);
		$tones   = array(
			'blocked' => 'error',
			'logged'  => 'info',
		);
		$callers = array(
			'plugin'    => __( 'Plugin', 'axle-staging-guard' ),
			'mu-plugin' => __( 'Must-use plugin', 'axle-staging-guard' ),
			'theme'     => __( 'Theme', 'axle-staging-guard' ),
		);
		?>
		<section class="axle-card axle-sg-log axle-sg-http-log">
			<h2 class="axle-card__title"><?php esc_html_e( 'Stopped and recorded requests', 'axle-staging-guard' ); ?></h2>
			<?php if ( ! $log ) : ?>
				<div class="axle-empty">
					<p>
						<?php
						echo esc_html(
							'allow' === $http['mode'] && ! $http['blocklist']
								? __( 'Nothing is listed because outgoing requests are set to allow all. Switch to log only to see which services this site calls.', 'axle-staging-guard' )
								: __( 'No outgoing request has been stopped or recorded yet. Requests to other services that this copy blocks or logs are listed here, with how often they repeat.', 'axle-staging-guard' )
						);
						?>
					</p>
				</div>
			<?php else : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Stopped and recorded requests', 'axle-staging-guard' ); ?>">
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Last seen', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Request', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Made by', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Times', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What happened', 'axle-staging-guard' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $log as $entry ) :
							list( $caller_type, $caller_slug ) = array_pad( explode( ':', (string) $entry['caller'], 2 ), 2, '' );
							?>
							<tr class="axle-sg-http-row">
								<td>
									<?php echo wp_kses( AxleUi::relative_time( (int) $entry['time'] ), Html::allowed() ); ?>
									<br><small>
										<?php
										/* translators: %s: how long ago, such as "2 hours ago". */
										echo wp_kses( sprintf( esc_html__( 'First seen %s', 'axle-staging-guard' ), AxleUi::relative_time( (int) $entry['first'] ) ), Html::allowed() );
										?>
									</small>
								</td>
								<td><code class="axle-sg-http-url"><?php echo esc_html( $entry['method'] . ' ' . $entry['host'] . $entry['path'] ); ?></code></td>
								<td>
									<?php
									if ( isset( $callers[ $caller_type ] ) && '' !== $caller_slug ) {
										echo esc_html( $callers[ $caller_type ] . ': ' . $caller_slug );
									} else {
										esc_html_e( 'Not found', 'axle-staging-guard' );
									}
									?>
								</td>
								<td><?php echo esc_html( number_format_i18n( (int) $entry['count'] ) ); ?></td>
								<td><span class="axle-badge axle-badge--<?php echo esc_attr( $tones[ $entry['action'] ] ?? 'neutral' ); ?>"><?php echo esc_html( $actions[ $entry['action'] ] ?? $entry['action'] ); ?></span></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of days. */
							_n( 'No query strings, bodies or headers are kept, and parts of the path that look like keys or email hashes are hidden. Entries are deleted after %d day.', 'No query strings, bodies or headers are kept, and parts of the path that look like keys or email hashes are hidden. Entries are deleted after %d days.', $this->http->log()->days(), 'axle-staging-guard' ),
							$this->http->log()->days()
						)
					);
					?>
				</p>
			<?php endif; ?>
		</section>

		<?php if ( $log ) : ?>
			<section class="axle-card axle-card--danger">
				<h2 class="axle-card__title"><?php esc_html_e( 'Clear the request list', 'axle-staging-guard' ); ?></h2>
				<p><?php esc_html_e( 'Removes every entry from the request list above. The requests themselves are not affected. This cannot be undone.', 'axle-staging-guard' ); ?></p>
				<?php
				Confirm::render(
					array(
						'id'      => 'axle-sg-clear-http',
						'action'  => self::ACTION,
						'fields'  => array( 'task' => 'clear_http_log' ),
						'open'    => __( 'Clear request list', 'axle-staging-guard' ),
						'message' => __( 'This removes every stopped or recorded request from the list. The requests themselves are not affected. It cannot be undone.', 'axle-staging-guard' ),
						'submit'  => __( 'Clear request list', 'axle-staging-guard' ),
						'cancel'  => __( 'Keep the list', 'axle-staging-guard' ),
						'class'   => 'button axle-button--danger',
					)
				);
				?>
			</section>
		<?php endif; ?>
		<?php
	}

	/**
	 * Prints the Logs tab: the two tools, then both logs with their Clear buttons.
	 */
	private function render_logs_tab(): void {
		$guarded = $this->environment->is_guarded();
		?>
			<?php $this->render_notices(); ?>

			<div class="axle-grid axle-sg-tools">
				<section class="axle-card">
					<h2 class="axle-card__title"><?php esc_html_e( 'Send a test email', 'axle-staging-guard' ); ?></h2>
					<p><?php echo esc_html( $guarded ? __( 'See what happens to email from this copy.', 'axle-staging-guard' ) : __( 'This is the live site, so the test email is really sent.', 'axle-staging-guard' ) ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="axle-sg-inline-form">
						<?php wp_nonce_field( self::ACTION ); ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
						<input type="hidden" name="task" value="test_email">
						<label for="axle-sg-test-to" class="screen-reader-text"><?php esc_html_e( 'Send to', 'axle-staging-guard' ); ?></label>
						<input type="email" id="axle-sg-test-to" name="test_to" class="regular-text" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" required>
						<?php submit_button( __( 'Send', 'axle-staging-guard' ), 'secondary', 'submit', false ); ?>
					</form>
				</section>

				<section class="axle-card">
					<h2 class="axle-card__title"><?php esc_html_e( 'Test a URL', 'axle-staging-guard' ); ?></h2>
					<p><?php esc_html_e( 'See what would happen to a request to an address. Nothing is sent and nothing is recorded.', 'axle-staging-guard' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="axle-sg-inline-form">
						<?php wp_nonce_field( self::ACTION ); ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
						<input type="hidden" name="task" value="test_url">
						<label for="axle-sg-test-url" class="screen-reader-text"><?php esc_html_e( 'Address to test', 'axle-staging-guard' ); ?></label>
						<input type="url" id="axle-sg-test-url" name="test_url" class="regular-text" placeholder="https://api.stripe.com/v1/charges" required>
						<?php submit_button( __( 'Test URL', 'axle-staging-guard' ), 'secondary', 'submit', false ); ?>
					</form>
				</section>
			</div>

			<?php $this->render_log( $this->mail->log()->all() ); ?>

			<?php $this->render_http_log( $this->http->policy() ); ?>
		<?php
	}

	/**
	 * Prints the recipe checkboxes. They sit inside the one settings form.
	 */
	private function render_test_mode_fields(): void {
		$guarded = $this->environment->is_guarded();
		$items   = $this->test_mode->items();
		// Test mode is right on a copy and wrong on the live site, so the colours follow the site.
		$modes = array(
			'test'    => $guarded ? array( 'good', __( 'In test mode', 'axle-staging-guard' ) ) : array( 'warning', __( 'Test mode on the live site', 'axle-staging-guard' ) ),
			'live'    => array( $guarded ? 'warning' : 'neutral', __( 'Live', 'axle-staging-guard' ) ),
			'off'     => array( 'info', __( 'Off on this copy', 'axle-staging-guard' ) ),
			'missing' => array( 'neutral', __( 'Not set up here', 'axle-staging-guard' ) ),
		);
		?>
		<p>
			<?php
			echo esc_html(
				$guarded
					? __( 'These were ticked on the live site. The first request on this copy switches each ticked item to test mode, once.', 'axle-staging-guard' )
					: __( 'Tick what every copy of this site should switch to test mode on its first request. This changes nothing on the live site. The choice is saved in the database, so it travels with every copy.', 'axle-staging-guard' )
			);
			?>
		</p>
		<input type="hidden" name="tm_present" value="1">
		<?php if ( ! $this->test_mode->is_enabled() ) : ?>
			<p class="description"><?php esc_html_e( 'Switching copies to test mode is turned off by a filter on this site.', 'axle-staging-guard' ); ?></p>
		<?php endif; ?>
		<?php if ( ! $items ) : ?>
			<div class="axle-empty">
				<p><?php esc_html_e( 'No supported plugin is set up on this site yet. Supported: WooPayments, Stripe for WooCommerce, PayPal Payments, Gravity Forms Stripe Add-On and WP Mail SMTP.', 'axle-staging-guard' ); ?></p>
			</div>
		<?php else : ?>
			<fieldset class="axle-sg-test-items">
				<legend class="screen-reader-text"><?php esc_html_e( 'Switch these to test mode on every copy', 'axle-staging-guard' ); ?></legend>
				<ul class="axle-sg-test-list">
					<?php foreach ( $items as $item ) : ?>
						<li>
							<label>
								<input type="checkbox" name="test_mode_items[]" value="<?php echo esc_attr( $item['id'] ); ?>" <?php checked( $item['ticked'] ); ?>>
								<strong><?php echo esc_html( $item['label'] ); ?></strong>
							</label>
							<span class="axle-badge axle-badge--<?php echo esc_attr( $modes[ $item['mode'] ][0] ); ?>"><?php echo esc_html( $modes[ $item['mode'] ][1] ); ?></span>
							<br><span class="description"><?php echo esc_html( $item['note'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			</fieldset>
			<p class="description"><?php esc_html_e( 'Only the one test-mode switch is changed. Keys and every other setting stay as they are, and the old value is kept so you can undo each item.', 'axle-staging-guard' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Prints what the first request on this copy changed, with Undo as a row action. Copies only.
	 */
	private function render_test_mode_results(): void {
		if ( ! $this->environment->is_guarded() ) {
			return;
		}

		$states = array(
			'applied' => array( 'good', __( 'Switched to test mode', 'axle-staging-guard' ) ),
			'skipped' => array( 'info', __( 'Was already in test mode', 'axle-staging-guard' ) ),
			'held'    => array( 'info', __( 'Off on this copy', 'axle-staging-guard' ) ),
			'failed'  => array( 'error', __( 'Not in test mode: still live', 'axle-staging-guard' ) ),
			'missing' => array( 'neutral', __( 'Not set up on this copy', 'axle-staging-guard' ) ),
			'undone'  => array( 'warning', __( 'Undone: back to what it was', 'axle-staging-guard' ) ),
			'pending' => array( 'neutral', __( 'Waiting for the next request', 'axle-staging-guard' ) ),
		);

		$rows = array();
		foreach ( $this->test_mode->items() as $item ) {
			if ( isset( $states[ $item['state'] ] ) ) {
				$rows[] = $item;
			}
		}

		if ( ! $rows ) {
			return;
		}

		$pending = $this->test_mode->pending();
		?>
		<section class="axle-card axle-sg-test-results" aria-labelledby="axle-sg-test-results-title">
			<h2 class="axle-card__title" id="axle-sg-test-results-title"><?php esc_html_e( 'What changed on this copy', 'axle-staging-guard' ); ?></h2>
			<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'What changed on this copy', 'axle-staging-guard' ); ?>">
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Item', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What happened', 'axle-staging-guard' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td>
									<strong><?php echo esc_html( $row['label'] ); ?></strong>
									<?php $undo = $this->test_mode->undo_link( $row['id'] ); ?>
									<?php if ( '' !== $undo ) : ?>
										<div class="row-actions visible"><span class="undo"><?php echo wp_kses( $undo, Html::allowed() ); ?></span></div>
									<?php endif; ?>
								</td>
								<td>
									<span class="axle-badge axle-badge--<?php echo esc_attr( $states[ $row['state'] ][0] ); ?>"><?php echo esc_html( $states[ $row['state'] ][1] ); ?></span>
									<?php if ( 'held' === $row['state'] ) : ?>
										<?php $adapter = Adapters::get( $row['id'] ); ?>
										<p class="description"><?php echo esc_html( $adapter['hold']['note'] ?? '' ); ?></p>
									<?php elseif ( 'failed' === $row['state'] ) : ?>
										<p class="description"><?php esc_html_e( 'After the switch the plugin itself still reads live settings, for example because wp-config.php fixes them or the change did not save. Turn on test mode in the plugin on this copy.', 'axle-staging-guard' ); ?></p>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php if ( $pending && $this->test_mode->is_enabled() ) : ?>
				<?php $this->render_button( 'test_mode_apply', __( 'Switch the waiting items now', 'axle-staging-guard' ) ); ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Prints what a copy's database brought to the live site, with the one-click fix. Live site only.
	 */
	private function render_live_values(): void {
		$found = $this->push->findings();

		if ( ! $found ) {
			return;
		}

		$seen    = $this->push->found_at();
		$overdue = isset( $found[ PushCheck::HELD ] ) ? $this->push->overdue_held() : array();
		$fixable = array_filter( wp_list_pluck( $found, 'restorable' ) );
		?>
		<section class="axle-card axle-card--danger axle-sg-live-values" aria-labelledby="axle-sg-live-values-title">
			<h2 class="axle-card__title" id="axle-sg-live-values-title"><?php esc_html_e( 'Settings from a staging copy are on the live site', 'axle-staging-guard' ); ?></h2>
			<p>
				<?php
				if ( $this->push->stamp_found() ) {
					echo wp_kses(
						sprintf(
							/* translators: %s: how long ago, such as "2 hours ago". */
							esc_html__( 'This database last ran on a staging copy: staging was pushed to the live site, or a copy was restored here. Staging Guard noticed it %s. These came with it:', 'axle-staging-guard' ),
							AxleUi::relative_time( $seen > 0 ? $seen : time() )
						),
						Html::allowed()
					);
				} else {
					esc_html_e( 'Staging Guard switched these to test mode on a copy of this site, and they came here with the copy\'s database, for example when staging was pushed to live:', 'axle-staging-guard' );
				}
				?>
			</p>
			<ul class="ul-disc axle-sg-live-list">
				<?php foreach ( $found as $id => $item ) : ?>
					<li data-finding="<?php echo esc_attr( (string) $id ); ?>">
						<strong><?php echo esc_html( $item['label'] ); ?>:</strong> <?php echo esc_html( $item['now'] ); ?>
						<br><span class="description">
							<?php
							echo esc_html(
								$item['restorable']
									/* translators: %s: what the setting goes back to, such as "Live mode, as before the copy." */
									? sprintf( __( 'Puts back: %s', 'axle-staging-guard' ), $item['back'] )
									/* translators: %s: where to change the setting, such as "Turn it off under Settings > Reading." */
									: sprintf( __( 'The live value is not known, so it is not changed. %s', 'axle-staging-guard' ), $item['how'] )
							);
							?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $overdue ) : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: names of scheduled tasks, separated by commas. */
							__( 'The copy held these tasks, so their runs are overdue here and start on the next cron run: %s. If the live site already ran them before the push, check them now.', 'axle-staging-guard' ),
							implode( ', ', array_slice( $overdue, 0, 5 ) ) . ( count( $overdue ) > 5 ? '...' : '' )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<p class="description">
				<?php
				$minutes = max( 1, (int) round( $this->test_mode->restore_undo_seconds() / MINUTE_IN_SECONDS ) );
				echo esc_html(
					sprintf(
						/* translators: %d: number of minutes. */
						_n( 'Each setting goes back to the value the live site had before the copy was made. Nothing else changes, and you can undo it for %d minute. If these values are meant to stay, keep them: Staging Guard then takes them as the live site\'s own.', 'Each setting goes back to the value the live site had before the copy was made. Nothing else changes, and you can undo it for %d minutes. If these values are meant to stay, keep them: Staging Guard then takes them as the live site\'s own.', $minutes, 'axle-staging-guard' ),
						$minutes
					)
				);
				?>
			</p>
			<div class="axle-actions">
				<?php if ( $fixable ) : ?>
					<?php $this->render_button( 'restore_live', __( 'Put the live values back', 'axle-staging-guard' ), 'button button-primary' ); ?>
				<?php endif; ?>
				<?php $this->render_button( 'keep_live', __( 'Keep these values', 'axle-staging-guard' ) ); ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Name of the short-lived transient that carries a "test a URL" result to the next page view.
	 *
	 * @return string
	 */
	private function url_result_key(): string {
		return 'axle_sg_url_' . get_current_user_id();
	}

	/**
	 * Prints a one-button form that runs a task.
	 *
	 * @param string $task  Task name.
	 * @param string $label Button text.
	 * @param string $classes Button classes.
	 */
	private function render_button( string $task, string $label, string $classes = 'button' ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="axle-sg-button-form">
			<?php wp_nonce_field( self::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="task" value="<?php echo esc_attr( $task ); ?>">
			<button type="submit" class="<?php echo esc_attr( $classes ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Prints the "Get started" card until every step is done or the user dismisses it.
	 */
	private function render_steps(): void {
		$dismissed = (array) get_user_meta( get_current_user_id(), self::STEPS_META, true );
		if ( in_array( 'overview', $dismissed, true ) ) {
			return;
		}

		$tab_url = static function ( string $tab ): string {
			return add_query_arg( 'tab', $tab, admin_url( 'tools.php?page=' . self::SLUG ) );
		};
		$steps   = array(
			array(
				'title' => __( 'Tell Staging Guard which copy is the live site', 'axle-staging-guard' ),
				'text'  => __( 'Lock production once, on the live site. Without it, a copy of the site cannot tell it is a copy.', 'axle-staging-guard' ),
				'done'  => $this->environment->is_locked() || $this->environment->production_hosts() || $this->environment->is_guarded(),
				'url'   => '#axle-sg-lock',
				'label' => __( 'Set the lock', 'axle-staging-guard' ),
			),
			array(
				'title' => __( 'See which services this site calls', 'axle-staging-guard' ),
				'text'  => __( 'Keep outgoing requests on log only for a day, then block everything except the hosts you list.', 'axle-staging-guard' ),
				'done'  => 'block' === $this->http->policy()['mode'] || $this->http->log()->count_since( 0 ) > 0,
				'url'   => '#axle-sg-http',
				'label' => __( 'Open request settings', 'axle-staging-guard' ),
			),
			array(
				'title' => __( 'Put a password in front of the copy', 'axle-staging-guard' ),
				'text'  => __( 'Keep the public out and let a client in with one link.', 'axle-staging-guard' ),
				'done'  => $this->gate->is_active(),
				'url'   => $tab_url( 'gate' ),
				'label' => __( 'Set up the gate', 'axle-staging-guard' ),
			),
		);

		if ( ! in_array( false, wp_list_pluck( $steps, 'done' ), true ) ) {
			return;
		}
		?>
		<section class="axle-card axle-card--dismissible axle-sg-steps" aria-labelledby="axle-sg-steps-title">
			<h2 class="axle-card__title" id="axle-sg-steps-title"><?php esc_html_e( 'Get started', 'axle-staging-guard' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="task" value="dismiss_steps">
				<?php AxleUi::dismiss_button(); ?>
			</form>
			<ol class="axle-steps">
				<?php foreach ( $steps as $step ) : ?>
					<li class="axle-step">
						<div class="axle-step__body">
							<strong class="axle-step__title"><?php echo esc_html( $step['title'] ); ?></strong>
							<p><?php echo esc_html( $step['text'] ); ?></p>
						</div>
						<?php if ( $step['done'] ) : ?>
							<span class="axle-badge axle-badge--good"><?php esc_html_e( 'Done', 'axle-staging-guard' ); ?></span>
						<?php else : ?>
							<a class="button" href="<?php echo esc_url( $step['url'] ); ?>"><?php echo esc_html( $step['label'] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
		</section>
		<?php
	}

	/**
	 * The Undo link for a notice.
	 *
	 * @param string $what What to undo: gate_on, gate_off, lock, unlock, tasks, live_values or confirm_copy. Anything else gives no link.
	 * @param string $tab  Tab to return to.
	 * @return string Escaped HTML, or an empty string.
	 */
	public static function undo_link( string $what, string $tab ): string {
		if ( ! in_array( $what, array( 'gate_on', 'gate_off', 'lock', 'unlock', 'tasks', 'live_values', 'confirm_copy' ), true ) ) {
			return '';
		}

		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action' => self::UNDO_ACTION,
							'what'   => $what,
							'tab'    => $tab,
						),
						admin_url( 'admin-post.php' )
					),
					self::UNDO_ACTION
				)
			),
			esc_html__( 'Undo', 'axle-staging-guard' )
		);
	}

	/**
	 * Undoes the last change that offered an Undo link.
	 */
	public function handle_undo(): void {
		check_admin_referer( self::UNDO_ACTION );

		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'axle-staging-guard' ), 403 );
		}

		$what = isset( $_GET['what'] ) ? sanitize_key( wp_unslash( $_GET['what'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$item = isset( $_GET['item'] ) ? sanitize_key( wp_unslash( $_GET['item'] ) ) : '';
		$args = array( 'tab' => $tab );

		switch ( $what ) {
			case 'confirm_copy':
				$this->environment->forget_copy();
				$args['axle_sg_message'] = 'undone';
				break;

			case 'gate_on':
				$result = $this->gate->enable();
				if ( is_wp_error( $result ) ) {
					$args['axle_sg_error'] = $result->get_error_code();
				}
				break;

			case 'gate_off':
				$this->gate->disable();
				break;

			case 'lock':
				$this->environment->lock();
				break;

			case 'unlock':
				$this->environment->unlock();
				break;

			case 'test_mode':
				$adapter = Adapters::get( $item );
				if ( null === $adapter || ! Adapters::user_can( $item, $adapter ) ) {
					wp_die( esc_html__( 'Sorry, you are not allowed to change this item.', 'axle-staging-guard' ), 403 );
				}
				$result = $this->test_mode->undo( $item );
				if ( is_wp_error( $result ) ) {
					$args['axle_sg_error'] = 'nothing_to_undo';
				}
				break;

			case 'live_values':
				if ( is_wp_error( $this->push->undo() ) ) {
					$args['axle_sg_error'] = 'nothing_to_undo';
				}
				break;

			case 'tasks':
				$state = get_transient( TasksTab::undo_key() );
				if ( is_array( $state ) && 2 === count( $state ) ) {
					delete_transient( TasksTab::undo_key() );
					$this->hold->save( (array) $state[0], array() );
					$this->settings->update( array( 'cron_decided' => (array) $state[1] ), false );
				} else {
					$args['axle_sg_error'] = 'nothing_to_undo';
				}
				break;
		}

		if ( ! isset( $args['axle_sg_error'] ) ) {
			$args['axle_sg_message'] = 'undone';
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'tools.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Prints the result of the last action.
	 */
	private function render_notices(): void {
		$message = Request::key( 'axle_sg_message' );
		$result  = Request::key( 'axle_sg_test' );

		$messages = array(
			'saved'          => __( 'Settings saved.', 'axle-staging-guard' ),
			'locked'         => __( 'Production is locked to this domain. Copies on other domains are now treated as staging.', 'axle-staging-guard' ),
			'unlocked'       => __( 'Production lock removed.', 'axle-staging-guard' ),
			'cleared'        => __( 'Email list cleared.', 'axle-staging-guard' ),
			'http_saved'     => __( 'Request settings saved.', 'axle-staging-guard' ),
			'http_cleared'   => __( 'Request list cleared.', 'axle-staging-guard' ),
			'undone'         => __( 'Undone.', 'axle-staging-guard' ),
			'steps_hidden'   => __( 'The Get started card is hidden for you.', 'axle-staging-guard' ),
			'tm_applied'     => __( 'The waiting items were switched. The table shows what each plugin reads now.', 'axle-staging-guard' ),
			'live_values'    => __( 'The live values are back.', 'axle-staging-guard' ),
			'copy_confirmed' => __( 'This address counts as a copy now, and the guards are on.', 'axle-staging-guard' ),
			'address_hidden' => __( 'Hidden for you until the address changes.', 'axle-staging-guard' ),
			'live_kept'      => __( 'Kept. Staging Guard takes these values as the live site\'s own now.', 'axle-staging-guard' ),
		);
		$errors   = array(
			'bad_url'         => __( 'That is not a valid http or https address.', 'axle-staging-guard' ),
			'nothing_to_undo' => __( 'There is nothing to undo any more. The saved choice was kept for ten minutes.', 'axle-staging-guard' ),
			'live_failed'     => __( 'The saved values were put back, but a plugin still reads test mode. Check its own settings.', 'axle-staging-guard' ),
		);
		$tests    = array(
			'blocked'        => __( 'Test email blocked. It is listed under Stopped email.', 'axle-staging-guard' ),
			'redirected'     => __( 'Test email redirected to the test address.', 'axle-staging-guard' ),
			'partly_blocked' => __( 'Test email partly blocked.', 'axle-staging-guard' ),
			'sent'           => __( 'Test email handed to the mail server.', 'axle-staging-guard' ),
			'failed'         => __( 'WordPress could not send the test email. Check the site\'s mail setup.', 'axle-staging-guard' ),
		);

		if ( isset( $messages[ $message ] ) ) {
			printf(
				'<div class="notice notice-success is-dismissible axle-sg-notice" role="status"><p>%1$s %2$s</p></div>',
				esc_html( $messages[ $message ] ),
				wp_kses( self::undo_link( Request::key( 'axle_sg_undo' ), 'settings' ), Html::allowed() )
			);
		}

		$checked = '' !== Request::text( 'axle_sg_url' ) ? get_transient( $this->url_result_key() ) : false;
		if ( is_array( $checked ) ) {
			delete_transient( $this->url_result_key() );
			printf(
				'<div class="notice notice-info is-dismissible axle-sg-notice axle-sg-url-result" role="status"><p><strong>%1$s</strong> %2$s</p></div>',
				esc_html( sprintf( /* translators: %s: address without query string. */ __( 'Result for %s:', 'axle-staging-guard' ), $checked['host'] . $checked['path'] ) ),
				esc_html( $checked['explanation'] )
			);
		}

		$error = '' !== Request::key( 'axle_sg_error' ) ? Request::key( 'axle_sg_error' ) : $message;
		if ( isset( $errors[ $error ] ) ) {
			printf( '<div class="notice notice-error is-dismissible axle-sg-notice" role="alert"><p>%s</p></div>', esc_html( $errors[ $error ] ) );
		}

		if ( isset( $tests[ $result ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible axle-sg-notice axle-sg-test-result" role="status"><p>%2$s</p></div>', esc_attr( 'failed' === $result ? 'error' : 'info' ), esc_html( $tests[ $result ] ) );
		}
	}

	/**
	 * Handles every form on the screen.
	 */
	public function handle_form(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'axle-staging-guard' ), 403 );
		}

		$task = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		$args = array();

		switch ( $task ) {
			case 'address_live':
				$this->environment->lock();
				$this->environment->address_answered( 'live' );
				$args['axle_sg_message'] = 'locked';
				$args['axle_sg_undo']    = 'unlock';
				break;

			case 'confirm_copy':
				$this->environment->confirm_copy();
				$args['axle_sg_message'] = 'copy_confirmed';
				$args['axle_sg_undo']    = 'confirm_copy';
				break;

			case 'dismiss_address':
				$this->address_card->dismiss();
				$args['axle_sg_message'] = 'address_hidden';
				break;

			case 'lock':
				$this->environment->lock();
				$args['axle_sg_message'] = 'locked';
				$args['axle_sg_undo']    = 'unlock';
				break;

			case 'unlock':
				$this->environment->unlock();
				$args['axle_sg_message'] = 'unlocked';
				$args['axle_sg_undo']    = 'lock';
				break;

			case 'clear_log':
				$this->mail->log()->clear();
				$args['axle_sg_message'] = 'cleared';
				$args['tab']             = 'logs';
				break;

			case 'clear_http_log':
				$this->http->log()->clear();
				$args['axle_sg_message'] = 'http_cleared';
				$args['tab']             = 'logs';
				break;

			case 'dismiss_steps':
				$dismissed   = array_filter( (array) get_user_meta( get_current_user_id(), self::STEPS_META, true ) );
				$dismissed[] = 'overview';
				update_user_meta( get_current_user_id(), self::STEPS_META, array_values( array_unique( $dismissed ) ) );
				$args['axle_sg_message'] = 'steps_hidden';
				break;

			case 'test_url':
				$url = isset( $_POST['test_url'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['test_url'] ) ) ) : '';
				if ( ! HttpRules::is_url( $url ) ) {
					$args['axle_sg_message'] = 'bad_url';
					$args['tab']             = 'logs';
				} else {
					$decision = $this->http->evaluate( $url );
					// Kept for one page view. The address itself, which may carry a key, never goes into a redirect.
					set_transient(
						$this->url_result_key(),
						array(
							'host'        => $decision['host'],
							'path'        => $decision['path'],
							'explanation' => $this->http->explain( $decision ),
						),
						MINUTE_IN_SECONDS
					);
					$args['axle_sg_url'] = 1;
					$args['tab']         = 'logs';
				}
				break;

			case 'save_http':
				$fixed   = HttpGuard::fixed();
				$mode    = isset( $_POST['http_mode'] ) ? sanitize_key( wp_unslash( $_POST['http_mode'] ) ) : '';
				$changes = array(
					'http_mode'      => in_array( $mode, Settings::HTTP_MODES, true ) ? $mode : (string) $this->settings->get( 'http_mode' ),
					'http_allowlist' => isset( $_POST['http_allowlist'] ) ? Settings::parse_hosts( sanitize_textarea_field( wp_unslash( $_POST['http_allowlist'] ) ) ) : array(),
					'http_blocklist' => isset( $_POST['http_blocklist'] ) ? Settings::parse_hosts( sanitize_textarea_field( wp_unslash( $_POST['http_blocklist'] ) ) ) : array(),
				);
				foreach ( array(
					'mode'      => 'http_mode',
					'allowlist' => 'http_allowlist',
					'blocklist' => 'http_blocklist',
				) as $part => $key ) {
					// Fields fixed in wp-config.php are disabled, so the form does not send them.
					if ( $fixed[ $part ] ) {
						unset( $changes[ $key ] );
					}
				}
				$this->settings->update( $changes );
				$args['axle_sg_message'] = 'http_saved';
				break;

			case 'test_mode_apply':
				$this->test_mode->apply_pending( true );
				$args['axle_sg_message'] = 'tm_applied';
				break;

			case 'restore_live':
				$result = $this->push->restore( true );
				if ( $result['restored'] ) {
					$args['axle_sg_message'] = 'live_values';
					$args['axle_sg_undo']    = 'live_values';
				}
				if ( $result['failed'] ) {
					$args['axle_sg_error'] = 'live_failed';
				}
				break;

			case 'keep_live':
				$this->test_mode->keep_leftovers( true );
				$this->push->keep();
				$args['axle_sg_message'] = 'live_kept';
				break;

			case 'test_email':
				$to                   = isset( $_POST['test_to'] ) ? sanitize_email( wp_unslash( $_POST['test_to'] ) ) : '';
				$args['axle_sg_test'] = is_email( $to ) ? $this->mail->send_test( $to ) : 'failed';
				$args['tab']          = 'logs';
				break;

			case 'save':
				$mode    = isset( $_POST['mail_mode'] ) ? sanitize_key( wp_unslash( $_POST['mail_mode'] ) ) : 'block';
				$changes = array(
					'mail_mode'   => in_array( $mode, Settings::MAIL_MODES, true ) ? $mode : 'block',
					'redirect_to' => isset( $_POST['redirect_to'] ) ? sanitize_email( wp_unslash( $_POST['redirect_to'] ) ) : '',
					'allowlist'   => isset( $_POST['allowlist'] ) ? Settings::parse_allowlist( sanitize_textarea_field( wp_unslash( $_POST['allowlist'] ) ) ) : array(),
					'keep_bodies' => ! empty( $_POST['keep_bodies'] ),
					'noindex'     => ! empty( $_POST['noindex'] ),
				);
				foreach ( array( 'keep_bodies', 'noindex' ) as $key ) {
					if ( $this->settings->is_fixed( $key ) ) {
						unset( $changes[ $key ] );
					}
				}
				// The request settings and the test-mode recipe sit in the same form, so one Save keeps all of it.
				if ( isset( $_POST['http_present'] ) ) {
					$fixed = HttpGuard::fixed();
					$hmode = isset( $_POST['http_mode'] ) ? sanitize_key( wp_unslash( $_POST['http_mode'] ) ) : '';
					$http  = array(
						'http_mode'      => in_array( $hmode, Settings::HTTP_MODES, true ) ? $hmode : (string) $this->settings->get( 'http_mode' ),
						'http_allowlist' => isset( $_POST['http_allowlist'] ) ? Settings::parse_hosts( sanitize_textarea_field( wp_unslash( $_POST['http_allowlist'] ) ) ) : array(),
						'http_blocklist' => isset( $_POST['http_blocklist'] ) ? Settings::parse_hosts( sanitize_textarea_field( wp_unslash( $_POST['http_blocklist'] ) ) ) : array(),
					);
					foreach ( array(
						'mode'      => 'http_mode',
						'allowlist' => 'http_allowlist',
						'blocklist' => 'http_blocklist',
					) as $part => $key ) {
						if ( $fixed[ $part ] ) {
							unset( $http[ $key ] );
						}
					}
					$changes += $http;
				}
				$this->settings->update( $changes );

				if ( isset( $_POST['tm_present'] ) ) {
					$ids = isset( $_POST['test_mode_items'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['test_mode_items'] ) ) : array();
					$this->test_mode->save( $ids );
					// A copy switches newly ticked items right away: the first request is this one.
					$this->test_mode->apply_pending( true );
				}
				$args['axle_sg_message'] = 'saved';
				break;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'tools.php?page=' . self::SLUG ) ) );
		exit;
	}
}
