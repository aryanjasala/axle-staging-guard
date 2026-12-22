<?php
/**
 * Saved settings.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's single settings option.
 *
 * The option is autoloaded because the guards read it on every request.
 * AXLE_STAGING_GUARD_KEEP_BODIES and AXLE_STAGING_GUARD_NOINDEX in wp-config.php win
 * over the saved values, the same way the mail constants do.
 */
final class Settings {

	public const OPTION     = 'axle_staging_guard_settings';
	public const MAIL_MODES = array( 'block', 'redirect', 'allow' );
	public const HTTP_MODES = array( 'allow', 'log', 'block' );

	private const DEFAULTS = array(
		'mail_mode'       => 'block',
		'redirect_to'     => '',
		'allowlist'       => array(),
		'keep_bodies'     => false,
		'noindex'         => true,
		// Existing installs keep "allow" so an update never breaks a staging site. New installs start on "log": see Plugin::activate().
		'http_mode'       => 'allow',
		'http_allowlist'  => array(),
		'http_blocklist'  => array(),
		'production_hash' => '',
		'log_version'     => 0,
		// The password gate on the staging front end. Off by default. The hash is never the password.
		'gate_enabled'    => false,
		'gate_hash'       => '',
		'gate_secret'     => '',
		// Whether the hash was made from the password as typed (2.3 and later). Older ones were sanitized first.
		'gate_raw'        => false,
		'gate_ips'        => array(),
		'gate_paths'      => array(),
		'gate_links'      => array(),
		// Which logged-in accounts skip the gate: all of them, or only people who can edit posts.
		'gate_users'      => 'all',
		// Scheduled tasks to hold on staging, and the tasks the person has already decided about.
		'cron_held'       => array(),
		'cron_decided'    => array(),
		// The test-mode recipe: ticked items and what the first request on this copy changed. See TestMode\Recipe.
		'test_mode'       => array(),
		// A staging database pushed to live (see Live\PushCheck): the copy's stamp, the live site's own values, what was found and Undo.
		'copy_stamp'      => array(),
		'live_values'     => array(),
		'push'            => array(),
		'push_undo'       => array(),
		// A copy's own settings kept across a refresh from live (see Profile\Profile): the marker for this domain, and what the last restore replaced.
		'copy_profile'    => array(),
		'profile_undo'    => array(),
	);

	/**
	 * Settings that are never passed to hooks.
	 */
	private const SECRET_KEYS = array(
		'gate_hash'   => true,
		'gate_secret' => true,
	);

	/**
	 * Settings a wp-config.php constant can fix: setting => constant.
	 */
	private const CONSTANTS = array(
		'keep_bodies' => 'AXLE_STAGING_GUARD_KEEP_BODIES',
		'noindex'     => 'AXLE_STAGING_GUARD_NOINDEX',
	);

	/**
	 * All settings in effect: saved values, defaults, then wp-config.php constants.
	 *
	 * @return array{mail_mode: string, redirect_to: string, allowlist: string[], keep_bodies: bool, noindex: bool, http_mode: string, http_allowlist: string[], http_blocklist: string[], production_hash: string, log_version: int, gate_enabled: bool, gate_hash: string, gate_secret: string, gate_raw: bool, gate_ips: string[], gate_paths: string[], gate_links: array[], gate_users: string, cron_held: string[], cron_decided: string[], test_mode: array, copy_stamp: array, live_values: array, push: array, push_undo: array, copy_profile: array, profile_undo: array}
	 */
	public function all(): array {
		$all = $this->saved();
		foreach ( self::CONSTANTS as $key => $constant ) {
			if ( defined( $constant ) ) {
				$all[ $key ] = (bool) constant( $constant );
			}
		}

		/**
		 * Filters whether staging copies are hidden from search engines.
		 *
		 * @param bool $noindex From the setting or AXLE_STAGING_GUARD_NOINDEX. Default true.
		 */
		$all['noindex'] = (bool) apply_filters( 'axle_staging_guard_noindex', $all['noindex'] );

		return $all;
	}

	/**
	 * Whether a setting is fixed by a constant in wp-config.php.
	 *
	 * @param string $key Setting name.
	 * @return bool
	 */
	public function is_fixed( string $key ): bool {
		return isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] );
	}

	/**
	 * Saved settings merged with defaults, without constants.
	 *
	 * @return array
	 */
	private function saved(): array {
		$saved = get_option( self::OPTION, array() );

		return array_merge( self::DEFAULTS, is_array( $saved ) ? array_intersect_key( $saved, self::DEFAULTS ) : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Changes some settings and keeps the rest.
	 *
	 * @param array $changes Setting name => value.
	 * @param bool  $notify  Whether to fire the saved action. Bookkeeping such as "last used" skips it.
	 */
	public function update( array $changes, bool $notify = true ): void {
		$old = $this->saved();
		$new = array_merge( $old, array_intersect_key( $changes, self::DEFAULTS ) );

		update_option( self::OPTION, $new, true );

		if ( ! $notify ) {
			return;
		}

		/**
		 * Fires after settings are saved.
		 *
		 * The gate's password hash and signing secret are left out of both arrays.
		 *
		 * @param array $new The settings now saved.
		 * @param array $old The settings before.
		 */
		do_action( 'axle_staging_guard_settings_saved', array_diff_key( $new, self::SECRET_KEYS ), array_diff_key( $old, self::SECRET_KEYS ) );
	}

	/**
	 * Cleans a submitted allowlist: one address or @domain per line or comma.
	 *
	 * @param string $raw Submitted text.
	 * @return string[]
	 */
	public static function parse_allowlist( string $raw ): array {
		$entries = array();

		foreach ( preg_split( '/[\s,]+/', strtolower( $raw ) ) as $entry ) {
			$entry = trim( $entry );
			if ( '' === $entry ) {
				continue;
			}

			if ( '@' === $entry[0] ) {
				$domain = preg_replace( '/[^a-z0-9.\-]/', '', substr( $entry, 1 ) );
				if ( '' !== $domain && false !== strpos( $domain, '.' ) ) {
					$entries[] = '@' . $domain;
				}
			} elseif ( is_email( $entry ) ) {
				$entries[] = $entry;
			}
		}

		return array_values( array_unique( $entries ) );
	}

	/**
	 * Cleans submitted host patterns: one host or `*.domain` per line or comma.
	 *
	 * @param string $raw Submitted text.
	 * @return string[]
	 */
	public static function parse_hosts( string $raw ): array {
		return Http\Rules::parse_patterns( $raw );
	}
}
