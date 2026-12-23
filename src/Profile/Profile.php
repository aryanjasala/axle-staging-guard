<?php
/**
 * Keeps a copy's own settings across a refresh from the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Profile;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Service;
use AryanX\Axle\StagingGuard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Every Monday a copy is refreshed from live: the database is replaced and the
 * gate, its share links, the allowed hosts and the held tasks are gone with it.
 *
 * On a copy, each save also writes the copy's own settings to a file in the
 * uploads folder (see Store), which a database refresh does not touch. A copy
 * whose settings carry no marker for this domain has just come from live, so the
 * file is merged back on the first request, before the gate decides anything.
 * What it replaced is kept for Undo. When there is no file to merge, because the uploads folder was replaced
 * too or the file does not open on this site, the screen says so. Live-only values such as the production lock
 * are never in the file and never restored.
 *
 * The gate's password hash and signing secret are sealed in the file with a key
 * from this site's salts, so a server that shows the file as text gives nothing away.
 */
final class Profile implements Service {

	/**
	 * Settings a copy keeps: the gate, the allowed hosts and addresses, and the held tasks.
	 */
	public const KEYS = array(
		'mail_mode',
		'redirect_to',
		'allowlist',
		'keep_bodies',
		'noindex',
		'http_mode',
		'http_allowlist',
		'http_blocklist',
		'gate_enabled',
		'gate_hash',
		'gate_secret',
		'gate_raw',
		'gate_ips',
		'gate_paths',
		'gate_links',
		'gate_users',
		'cron_held',
		'cron_decided',
	);

	/**
	 * Kept settings that are sealed in the file.
	 */
	private const SEALED = array( 'gate_hash', 'gate_secret' );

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
	 * The profile file.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Whether this class is writing the settings itself, so its own save is not written back.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Sets up the profile.
	 *
	 * @param Settings    $settings    Saved settings.
	 * @param Environment $environment Environment detection.
	 * @param Store|null  $store       The profile file.
	 */
	public function __construct( Settings $settings, Environment $environment, ?Store $store = null ) {
		$this->settings    = $settings;
		$this->environment = $environment;
		$this->store       = $store ?? new Store();
	}

	/**
	 * Writes the profile after every save on a copy.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'privacy_policy' ) );

		if ( ! $this->is_on() ) {
			return;
		}

		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_saved' ) );
		add_action( 'add_option_' . Settings::OPTION, array( $this, 'on_saved' ) );
	}

	/**
	 * Suggested text for Settings > Privacy.
	 */
	public function privacy_policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content(
			__( 'Axle Staging Guard (copy settings)', 'axle-staging-guard' ),
			'<p>' . esc_html__( 'On staging and development copies of this site, the plugin also keeps a copy of its own settings in a file in the uploads folder, so they survive a refresh from the live site. That includes the names typed for share links and the ID of the user who made each one. The password and the key that signs share links are encrypted in the file. The file is closed to the web and is removed when the plugin is deleted. The live site keeps none of this.', 'axle-staging-guard' ) . '</p>'
		);
	}

	/**
	 * Whether profiles are kept on this site: a copy that is not the live site.
	 *
	 * @return bool
	 */
	public function is_on(): bool {
		/**
		 * Filters whether a copy keeps its own settings across a refresh from the live site.
		 *
		 * @param bool $on Default true on a copy. It never runs on the live site, whatever this returns.
		 */
		return $this->environment->is_guarded() && (bool) apply_filters( 'axle_staging_guard_profile_enabled', true );
	}

	/**
	 * The settings a copy keeps.
	 *
	 * @return string[]
	 */
	public function keys(): array {
		/**
		 * Filters which settings a copy keeps across a refresh.
		 *
		 * Only the built-in names can stay: the live-only settings (the production lock, the copy stamp, the live values)
		 * can never be added.
		 *
		 * @param string[] $keys Setting names.
		 */
		$keys = (array) apply_filters( 'axle_staging_guard_profile_keys', self::KEYS );

		return array_values( array_intersect( array_map( 'strval', $keys ), self::KEYS ) );
	}

	/**
	 * Merges the profile back when this database has just come from the live site. Runs once per request, early.
	 *
	 * @return bool Whether settings were restored.
	 */
	public function restore_if_needed(): bool {
		if ( wp_installing() || ! $this->is_on() || $this->is_marked() ) {
			return false;
		}

		$stored = $this->store->read( $this->domain_hash() );

		if ( null === $stored ) {
			// A new copy, or one whose saved settings are gone: start the profile from what is here, and say so.
			// Nothing outlives both the database and the uploads folder, so only a plugin first set up here is known to miss nothing.
			$marker  = (array) $this->settings->get( 'copy_profile' );
			$fresh   = isset( $marker['fresh'] ) && hash_equals( (string) $marker['fresh'], $this->domain_hash() );
			$missing = $fresh || ! empty( $marker['forgotten'] ) ? '' : ( $this->store->has_files() ? 'other' : 'none' );

			$this->busy = true;
			$this->mark( array(), $missing );
			$this->save();
			$this->busy = false;

			return false;
		}

		return $this->apply( $stored );
	}

	/**
	 * Merges a stored profile into the settings now, keeping what it replaces for Undo.
	 *
	 * @param array|null $stored A profile, or null to read this copy's file.
	 * @return bool Whether anything changed.
	 */
	public function apply( ?array $stored = null ): bool {
		$stored = $stored ?? $this->store->read( $this->domain_hash() );
		if ( null === $stored ) {
			return false;
		}

		$wanted  = $this->open( $stored );
		$current = $this->settings->all();
		$changes = array();
		$undo    = array();

		foreach ( $this->keys() as $key ) {
			if ( array_key_exists( $key, $wanted ) && array_key_exists( $key, $current ) && $wanted[ $key ] !== $current[ $key ] ) {
				$changes[ $key ] = $wanted[ $key ];
				$undo[ $key ]    = $current[ $key ];
			}
		}

		$this->busy = true;
		$this->mark( $undo );
		$this->settings->update( $changes, false );
		$this->busy = false;

		if ( ! $changes ) {
			return false;
		}

		/**
		 * Fires after a copy got its own settings back following a refresh from the live site.
		 *
		 * @param string[] $keys Names of the settings that were restored. No values.
		 */
		do_action( 'axle_staging_guard_profile_restored', array_keys( $changes ) );

		return true;
	}

	/**
	 * Brings back what the last restore replaced.
	 *
	 * @return bool False when there is nothing to undo.
	 */
	public function undo(): bool {
		$undo = (array) $this->settings->get( 'profile_undo' );
		if ( empty( $undo['values'] ) || ! is_array( $undo['values'] ) ) {
			return false;
		}

		$this->settings->update( array_merge( $undo['values'], array( 'profile_undo' => array() ) ), false );
		$this->save();

		/**
		 * Fires after a person undoes the restore of a copy's own settings.
		 *
		 * @param string[] $keys Names of the settings that went back.
		 */
		do_action( 'axle_staging_guard_profile_undone', array_keys( $undo['values'] ) );

		return true;
	}

	/**
	 * Hides the restore notice and its Undo, keeping the restored settings.
	 */
	public function keep(): void {
		$this->settings->update( array( 'profile_undo' => array() ), false );
	}

	/**
	 * Hides the message that there was nothing to restore.
	 */
	public function dismiss_missing(): void {
		$marker = (array) $this->settings->get( 'copy_profile' );
		unset( $marker['missing'] );

		$this->busy = true;
		$this->settings->update( array( 'copy_profile' => $marker ), false );
		$this->busy = false;
	}

	/**
	 * Writes the profile now, when the kept settings changed.
	 *
	 * @return bool Whether the file is up to date.
	 */
	public function save(): bool {
		if ( ! $this->is_on() ) {
			return false;
		}

		$data   = $this->collect();
		$hash   = $this->domain_hash();
		$stored = $this->store->read( $hash );

		if ( null !== $stored && $this->stable( $this->open( $stored ) ) === $this->stable( $this->open( $data ) ) ) {
			return true;
		}

		return $this->store->write( $hash, $data );
	}

	/**
	 * Writes the profile after the settings were saved.
	 */
	public function on_saved(): void {
		if ( $this->busy || ! $this->is_marked() ) {
			return;
		}

		$this->busy = true;
		$this->save();
		$this->busy = false;
	}

	/**
	 * Deletes the profile and the marker, so the next request starts a new profile from what is here.
	 */
	public function forget(): void {
		$this->store->delete( $this->domain_hash() );
		$this->busy = true;
		$this->settings->update(
			array(
				'copy_profile' => array( 'forgotten' => true ),
				'profile_undo' => array(),
			),
			false
		);
		$this->busy = false;
	}

	/**
	 * What the profile holds, for the screen and WP-CLI.
	 *
	 * @return array{on: bool, file: bool, at: int, restored: string[], undo: bool, missing: string}
	 */
	public function status(): array {
		$marker = (array) $this->settings->get( 'copy_profile' );
		$undo   = (array) $this->settings->get( 'profile_undo' );
		$stored = $this->is_on() ? $this->store->read( $this->domain_hash() ) : null;

		return array(
			'on'       => $this->is_on(),
			'file'     => null !== $stored,
			'at'       => (int) ( $stored['at'] ?? 0 ),
			'restored' => isset( $undo['values'] ) && is_array( $undo['values'] ) ? array_map( 'strval', array_keys( $undo['values'] ) ) : array(),
			'undo'     => ! empty( $undo['values'] ) && ! empty( $marker ),
			'missing'  => $this->is_on() && $this->is_marked() ? (string) ( $marker['missing'] ?? '' ) : '',
		);
	}

	/**
	 * Names, in plain words, for the settings a profile holds.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'mail_mode'      => __( 'email handling', 'axle-staging-guard' ),
			'redirect_to'    => __( 'test email address', 'axle-staging-guard' ),
			'allowlist'      => __( 'allowed email addresses', 'axle-staging-guard' ),
			'keep_bodies'    => __( 'email body logging', 'axle-staging-guard' ),
			'noindex'        => __( 'search engine hiding', 'axle-staging-guard' ),
			'http_mode'      => __( 'outgoing calls mode', 'axle-staging-guard' ),
			'http_allowlist' => __( 'allowed hosts', 'axle-staging-guard' ),
			'http_blocklist' => __( 'blocked hosts', 'axle-staging-guard' ),
			'gate_enabled'   => __( 'password gate switch', 'axle-staging-guard' ),
			'gate_hash'      => __( 'gate password', 'axle-staging-guard' ),
			'gate_secret'    => __( 'share link signing key', 'axle-staging-guard' ),
			'gate_raw'       => __( 'gate password format', 'axle-staging-guard' ),
			'gate_ips'       => __( 'gate IP addresses', 'axle-staging-guard' ),
			'gate_paths'     => __( 'gate open paths', 'axle-staging-guard' ),
			'gate_links'     => __( 'share links', 'axle-staging-guard' ),
			'gate_users'     => __( 'logged-in accounts that skip the gate', 'axle-staging-guard' ),
			'cron_held'      => __( 'held tasks', 'axle-staging-guard' ),
			'cron_decided'   => __( 'held task choices', 'axle-staging-guard' ),
		);
	}

	/**
	 * Hash of this copy's domain, as the marker and the file name use it.
	 *
	 * @return string
	 */
	private function domain_hash(): string {
		return Environment::hash( $this->environment->domain() );
	}

	/**
	 * Whether this database already belongs to this copy's profile.
	 *
	 * @return bool
	 */
	private function is_marked(): bool {
		$marker = (array) $this->settings->get( 'copy_profile' );

		return isset( $marker['domain'] ) && hash_equals( (string) $marker['domain'], $this->domain_hash() );
	}

	/**
	 * Records that this database holds this copy's profile, and what a restore replaced.
	 *
	 * @param array  $undo    What the restored settings were before.
	 * @param string $missing Why there was nothing to restore: none, other or empty.
	 */
	private function mark( array $undo = array(), string $missing = '' ): void {
		$changes = array(
			'copy_profile' => array(
				'domain' => $this->domain_hash(),
				'at'     => time(),
			),
		);

		if ( '' !== $missing ) {
			$changes['copy_profile']['missing'] = $missing;
		}

		if ( $undo ) {
			$changes['profile_undo'] = array(
				'at'     => time(),
				'values' => $undo,
			);
		}

		$this->settings->update( $changes, false );
	}

	/**
	 * What goes in the file: the kept settings, with the secrets sealed.
	 *
	 * @return array{v: int, at: int, settings: array, sealed: string}
	 */
	private function collect(): array {
		$all    = $this->settings->all();
		$plain  = array();
		$sealed = array();

		foreach ( $this->keys() as $key ) {
			if ( ! array_key_exists( $key, $all ) ) {
				continue;
			}

			if ( in_array( $key, self::SEALED, true ) ) {
				$sealed[ $key ] = $all[ $key ];
			} else {
				$plain[ $key ] = $all[ $key ];
			}
		}

		return array(
			'v'        => 1,
			'at'       => time(),
			'settings' => $plain,
			'sealed'   => self::seal( (string) wp_json_encode( $sealed ) ),
		);
	}

	/**
	 * The settings in a stored profile, secrets opened. A secret that cannot be opened is left out.
	 *
	 * @param array $data A profile.
	 * @return array
	 */
	private function open( array $data ): array {
		$settings = array_intersect_key( (array) $data['settings'], array_flip( $this->keys() ) );
		$opened   = self::unseal( (string) ( $data['sealed'] ?? '' ) );
		$sealed   = null === $opened ? array() : json_decode( $opened, true );

		return $settings + array_intersect_key( is_array( $sealed ) ? $sealed : array(), array_flip( $this->keys() ) );
	}

	/**
	 * The settings with the share links' use counters set aside, so a visit through a link does not rewrite the file.
	 *
	 * @param array $settings Kept settings.
	 * @return array
	 */
	private function stable( array $settings ): array {
		if ( isset( $settings['gate_links'] ) && is_array( $settings['gate_links'] ) ) {
			foreach ( $settings['gate_links'] as $index => $link ) {
				if ( is_array( $link ) ) {
					unset( $settings['gate_links'][ $index ]['last_used'], $settings['gate_links'][ $index ]['uses'] );
				}
			}
		}

		ksort( $settings );

		return $settings;
	}

	/**
	 * Seals a string with a key from this site's salts.
	 *
	 * @param string $plain The text.
	 * @return string Base64 text, or an empty string when sealing is not possible.
	 */
	public static function seal( string $plain ): string {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return '';
		}

		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary to text for a file, not obfuscation.
	}

	/**
	 * Opens a sealed string.
	 *
	 * @param string $sealed Output of seal().
	 * @return string|null Null when it cannot be opened: other salts, or damage.
	 */
	public static function unseal( string $sealed ): ?string {
		if ( '' === $sealed || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return null;
		}

		$raw = base64_decode( $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Text back to binary.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );

		return false === $plain ? null : $plain;
	}

	/**
	 * The sealing key.
	 *
	 * @return string 32 bytes.
	 */
	private static function key(): string {
		return hash( 'sha256', wp_salt( 'secure_auth' ) . 'axle-staging-guard-profile', true );
	}
}
