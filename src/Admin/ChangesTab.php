<?php
/**
 * The Changes tab: what changed on this copy since it came from the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Admin;

use AryanX\Axle\StagingGuard\Changes\Baseline;
use AryanX\Axle\StagingGuard\Changes\Handoff;
use AryanX\Axle\StagingGuard\Changes\Report;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Request;
use AryanX\Axle\StagingGuard\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the settings, plugins, roles and content that changed on this copy
 * since its first request, and offers the changes as a script for the live
 * site. Nothing is applied from here.
 */
final class ChangesTab implements Service {

	public const ACTION = 'axle_staging_guard_changes';

	/**
	 * Environment detection.
	 *
	 * @var Environment
	 */
	private Environment $environment;

	/**
	 * The report.
	 *
	 * @var Report
	 */
	private Report $report;

	/**
	 * Sets up the tab.
	 *
	 * @param Environment $environment Environment detection.
	 * @param Report      $report      The report.
	 */
	public function __construct( Environment $environment, Report $report ) {
		$this->environment = $environment;
		$this->report      = $report;
	}

	/**
	 * Hooks the "start over" handler.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_form' ) );
	}

	/**
	 * Help tabs.
	 *
	 * @return array<int, array{id: string, title: string, content: string}>
	 */
	public static function help(): array {
		return array(
			array(
				'id'      => 'changes',
				'title'   => __( 'Changes', 'axle-staging-guard' ),
				'content' => '<p>' . esc_html__( 'On its first request, a copy notes its settings, plugins, theme and roles. This tab lists what is different now, plus the posts and Site Editor items edited since. Setting values are shown only for plain settings. Anything that looks like a key, token or password is listed by name only.', 'axle-staging-guard' ) . '</p><p>' . esc_html__( 'The script is a list of WP-CLI commands for the live site. Read it before you run it. Nothing is applied from here.', 'axle-staging-guard' ) . '</p>',
			),
		);
	}

	/**
	 * Starts over: takes a new record from the copy as it is now.
	 */
	public function handle_form(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( SettingsPage::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'axle-staging-guard' ), 403 );
		}

		if ( $this->environment->is_guarded() ) {
			$this->report->baseline()->take();
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'tab'             => 'changes',
					'axle_sg_message' => 'changes_reset',
				),
				admin_url( 'tools.php?page=' . SettingsPage::SLUG ) 
			) 
		);
		exit;
	}

	/**
	 * Prints the tab.
	 */
	public function render(): void {
		if ( 'changes_reset' === Request::key( 'axle_sg_message' ) ) {
			printf( '<div class="notice notice-success is-dismissible axle-sg-notice" role="status"><p>%s</p></div>', esc_html__( 'Started over. Changes are counted from now.', 'axle-staging-guard' ) );
		}
		?>
		<p class="axle-intro"><?php esc_html_e( 'What changed on this copy since it came from the live site: settings, plugins, the theme, roles and edited content. Use it before you go live, so nothing done here is forgotten.', 'axle-staging-guard' ); ?></p>
		<?php

		if ( ! $this->environment->is_guarded() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'This is the live site, so there is nothing to compare. Changes are tracked on staging, development and local copies, from their first request.', 'axle-staging-guard' ) . '</p></div>';
			return;
		}

		$report = $this->report->compute();

		if ( ! $report ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'No starting point yet. The next page load on this copy takes one.', 'axle-staging-guard' ) . '</p></div>';
			return;
		}

		$total = Report::count( $report );

		if ( ! empty( $report['cut'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site has more settings than the scan reads, so the list of settings may be incomplete. Raise the limit with the axle_staging_guard_changes_option_limit filter.', 'axle-staging-guard' ) . '</p></div>';
		}
		?>
		<div class="axle-stats">
			<div class="axle-stat axle-stat--<?php echo esc_attr( $total ? 'warning' : 'good' ); ?>">
				<span class="axle-stat__value"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
				<span class="axle-stat__label"><?php esc_html_e( 'changes on this copy', 'axle-staging-guard' ); ?></span>
			</div>
			<div class="axle-stat">
				<span class="axle-stat__value"><?php echo wp_kses( AxleUi::relative_time( (int) $report['since'] ), Html::allowed() ); ?></span>
				<span class="axle-stat__label"><?php esc_html_e( 'copy started', 'axle-staging-guard' ); ?></span>
			</div>
		</div>

		<?php
		$this->render_options( $report['options'] );
		$this->render_plugins( $report );
		$this->render_roles( $report['roles'] );
		$this->render_content( $report['content'] );

		if ( $total ) {
			$this->render_script( $report );
		}

		$this->render_reset();
	}

	/**
	 * Settings table.
	 *
	 * @param array $rows Option rows.
	 */
	private function render_options( array $rows ): void {
		$labels = array(
			'added'   => __( 'Added', 'axle-staging-guard' ),
			'changed' => __( 'Changed', 'axle-staging-guard' ),
			'removed' => __( 'Removed', 'axle-staging-guard' ),
		);
		?>
		<section class="axle-card axle-sg-changes" id="axle-sg-changes-options">
			<h2 class="axle-card__title"><?php esc_html_e( 'Settings', 'axle-staging-guard' ); ?></h2>
			<?php if ( ! $rows ) : ?>
				<p class="axle-muted"><?php esc_html_e( 'No setting changed.', 'axle-staging-guard' ); ?></p>
			<?php else : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Settings that changed', 'axle-staging-guard' ); ?>">
					<table class="widefat striped">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Setting', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What happened', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Value now', 'axle-staging-guard' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td><code><?php echo esc_html( $row['name'] ); ?></code></td>
								<td>
									<?php echo esc_html( $labels[ $row['change'] ] ?? $row['change'] ); ?>
									<?php if ( $row['guard'] ) : ?>
										<span class="axle-muted"><?php esc_html_e( '(switched by test mode)', 'axle-staging-guard' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<?php
									if ( $row['secret'] ) {
										echo '<span class="axle-muted">' . esc_html__( 'Hidden, looks like a secret', 'axle-staging-guard' ) . '</span>';
									} elseif ( null === $row['value'] ) {
										echo '<span class="axle-muted">' . esc_html__( 'None', 'axle-staging-guard' ) . '</span>';
									} else {
										echo '<code>' . esc_html( $row['value'] ) . '</code>';
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Plugins and theme.
	 *
	 * @param array $report The report.
	 */
	private function render_plugins( array $report ): void {
		$labels = array(
			'added'       => __( 'Added', 'axle-staging-guard' ),
			'removed'     => __( 'Removed', 'axle-staging-guard' ),
			'updated'     => __( 'Updated', 'axle-staging-guard' ),
			'activated'   => __( 'Activated', 'axle-staging-guard' ),
			'deactivated' => __( 'Deactivated', 'axle-staging-guard' ),
		);
		?>
		<section class="axle-card axle-sg-changes" id="axle-sg-changes-plugins">
			<h2 class="axle-card__title"><?php esc_html_e( 'Plugins and theme', 'axle-staging-guard' ); ?></h2>
			<?php if ( ! $report['plugins'] && ! $report['theme'] ) : ?>
				<p class="axle-muted"><?php esc_html_e( 'No plugin or theme changed.', 'axle-staging-guard' ); ?></p>
			<?php else : ?>
				<ul class="axle-sg-changes__list">
					<?php if ( $report['theme'] ) : ?>
						<li>
							<?php
							printf(
								/* translators: 1: theme folder before, 2: theme folder now. */
								esc_html__( 'Theme changed from %1$s to %2$s', 'axle-staging-guard' ),
								'<code>' . esc_html( $report['theme']['from'] ) . '</code>',
								'<code>' . esc_html( $report['theme']['to'] ) . '</code>'
							);
							?>
						</li>
					<?php endif; ?>
					<?php foreach ( $report['plugins'] as $row ) : ?>
						<li>
							<?php
							echo esc_html( $labels[ $row['change'] ] ?? $row['change'] ) . ': ';
							echo '<code>' . esc_html( $row['slug'] ) . '</code>';
							if ( 'updated' === $row['change'] ) {
								echo ' ' . esc_html(
									sprintf(
										/* translators: 1: version before, 2: version now. */
										__( '(%1$s to %2$s)', 'axle-staging-guard' ),
										$row['from'],
										$row['to']
									)
								);
							}
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Roles.
	 *
	 * @param array $rows Role rows.
	 */
	private function render_roles( array $rows ): void {
		$labels = array(
			'added'   => __( 'Added', 'axle-staging-guard' ),
			'changed' => __( 'Capabilities changed', 'axle-staging-guard' ),
			'removed' => __( 'Removed', 'axle-staging-guard' ),
		);
		?>
		<section class="axle-card axle-sg-changes" id="axle-sg-changes-roles">
			<h2 class="axle-card__title"><?php esc_html_e( 'Roles', 'axle-staging-guard' ); ?></h2>
			<?php if ( ! $rows ) : ?>
				<p class="axle-muted"><?php esc_html_e( 'No role changed.', 'axle-staging-guard' ); ?></p>
			<?php else : ?>
				<ul class="axle-sg-changes__list">
					<?php foreach ( $rows as $row ) : ?>
						<li><code><?php echo esc_html( $row['role'] ); ?></code>: <?php echo esc_html( $labels[ $row['change'] ] ?? $row['change'] ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Edited content, with Site Editor items marked.
	 *
	 * @param array $rows Content rows.
	 */
	private function render_content( array $rows ): void {
		?>
		<section class="axle-card axle-sg-changes" id="axle-sg-changes-content">
			<h2 class="axle-card__title"><?php esc_html_e( 'Content and Site Editor', 'axle-staging-guard' ); ?></h2>
			<?php if ( ! $rows ) : ?>
				<p class="axle-muted"><?php esc_html_e( 'Nothing you can edit was edited.', 'axle-staging-guard' ); ?></p>
			<?php else : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Edited content', 'axle-staging-guard' ); ?>">
					<table class="widefat striped">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Title', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Edited', 'axle-staging-guard' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td>
									<?php if ( '' !== $row['edit_url'] ) : ?>
										<a href="<?php echo esc_url( $row['edit_url'] ); ?>"><?php echo esc_html( $row['title'] ); ?></a>
									<?php else : ?>
										<?php echo esc_html( $row['title'] ); ?>
									<?php endif; ?>
								</td>
								<td><?php echo $row['site_editor'] ? esc_html__( 'Site Editor', 'axle-staging-guard' ) : esc_html( $row['type'] ); ?></td>
								<td><?php echo wp_kses( AxleUi::relative_time( (int) $row['modified'] ), Html::allowed() ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The script for the live site.
	 *
	 * @param array $report The report.
	 */
	private function render_script( array $report ): void {
		?>
		<section class="axle-card axle-sg-changes" id="axle-sg-changes-script">
			<h2 class="axle-card__title"><?php esc_html_e( 'Take them to the live site', 'axle-staging-guard' ); ?></h2>
			<p class="description"><?php esc_html_e( 'WP-CLI commands for the settings and plugin switches. Secrets, content and Site Editor items are listed as comments for you to carry by hand. Read every line before you run it on the live site.', 'axle-staging-guard' ); ?></p>
			<p>
				<label for="axle-sg-changes-text" class="screen-reader-text"><?php esc_html_e( 'Script for the live site', 'axle-staging-guard' ); ?></label>
				<textarea id="axle-sg-changes-text" class="large-text code" rows="10" readonly><?php echo esc_textarea( Handoff::script( $report ) ); ?></textarea>
			</p>
			<p><button type="button" class="button axle-sg-copy" data-axle-sg-copy="#axle-sg-changes-text" data-axle-sg-copied="<?php esc_attr_e( 'Script copied.', 'axle-staging-guard' ); ?>"><?php esc_html_e( 'Copy script', 'axle-staging-guard' ); ?></button></p>
		</section>
		<?php
	}

	/**
	 * The "start over" step.
	 */
	private function render_reset(): void {
		?>
		<section class="axle-card axle-sg-changes">
			<h2 class="axle-card__title"><?php esc_html_e( 'Start over', 'axle-staging-guard' ); ?></h2>
			<p class="description"><?php esc_html_e( 'A fresh copy of the live site starts over by itself. Start over here only if you have already carried everything to the live site.', 'axle-staging-guard' ); ?></p>
			<?php
			Confirm::render(
				array(
					'id'      => 'axle-sg-changes-reset',
					'action'  => self::ACTION,
					'open'    => __( 'Start over from now', 'axle-staging-guard' ),
					'class'   => 'button',
					'message' => __( 'This list is cleared and changes are counted from now. It cannot be undone, but nothing on the site changes.', 'axle-staging-guard' ),
					'submit'  => __( 'Start over', 'axle-staging-guard' ),
					'cancel'  => __( 'Keep the list', 'axle-staging-guard' ),
					'style'   => 'danger',
				)
			);
			?>
		</section>
		<?php
	}
}
