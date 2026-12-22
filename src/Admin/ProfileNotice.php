<?php
/**
 * Tells a person that a copy got its own settings back after a refresh, with Undo.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Admin;

use AryanX\Axle\StagingGuard\Profile\Profile;
use AryanX\Axle\StagingGuard\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Shows a notice on Tools > Staging Guard, and only there, while a restore can still be undone.
 *
 * Keep hides it. Undo puts back what the restore replaced.
 */
final class ProfileNotice implements Service {

	public const ACTION = 'axle_staging_guard_profile';

	/**
	 * The profile.
	 *
	 * @var Profile
	 */
	private Profile $profile;

	/**
	 * Sets up the notice.
	 *
	 * @param Profile $profile The profile.
	 */
	public function __construct( Profile $profile ) {
		$this->profile = $profile;
	}

	/**
	 * Hooks the notice and its two links.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Prints the notice.
	 */
	public function render(): void {
		if ( ! current_user_can( SettingsPage::capability() ) ) {
			return;
		}

		// Only on this plugin's own screen, never across wp-admin.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'tools_page_' . SettingsPage::SLUG !== $screen->id ) {
			return;
		}

		$status = $this->profile->status();
		if ( ! $status['undo'] ) {
			return;
		}

		$labels = Profile::labels();
		$names  = array();
		foreach ( $status['restored'] as $key ) {
			$names[] = $labels[ $key ] ?? $key;
		}

		printf(
			'<div class="notice notice-info axle-sg-notice axle-sg-profile-notice" role="status"><p><strong>%1$s</strong> %2$s</p><p><a class="button" href="%3$s">%4$s</a> <a class="button button-link" href="%5$s">%6$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of settings. */
					_n( 'Restored %d setting from this copy\'s own profile.', 'Restored %d settings from this copy\'s own profile.', count( $names ), 'axle-staging-guard' ),
					count( $names )
				)
			),
			esc_html(
				sprintf(
					/* translators: %s: list of setting names. */
					__( 'The database came from the live site again, so these were reset: %s. They are back as this copy had them.', 'axle-staging-guard' ),
					implode( ', ', $names )
				)
			),
			esc_url( $this->link( 'undo' ) ),
			esc_html__( 'Undo', 'axle-staging-guard' ),
			esc_url( $this->link( 'keep' ) ),
			esc_html__( 'Keep and hide this', 'axle-staging-guard' )
		);
	}

	/**
	 * Undoes the restore or keeps it.
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( SettingsPage::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'axle-staging-guard' ), 403 );
		}

		$args = array();
		$what = isset( $_GET['what'] ) ? sanitize_key( wp_unslash( $_GET['what'] ) ) : '';

		if ( 'undo' === $what ) {
			if ( $this->profile->undo() ) {
				$args['axle_sg_message'] = 'undone';
			} else {
				$args['axle_sg_error'] = 'nothing_to_undo';
			}
		} else {
			$this->profile->keep();
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'tools.php?page=' . SettingsPage::SLUG ) ) );
		exit;
	}

	/**
	 * A link with its nonce.
	 *
	 * @param string $what undo or keep.
	 * @return string
	 */
	private function link( string $what ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'what'   => $what,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}
}
