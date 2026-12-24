<?php
/**
 * Works out whether this copy of the site is production.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Environment detection and the production lock.
 *
 * WordPress calls every site "production" unless WP_ENVIRONMENT_TYPE is set,
 * and most staging copies never set it. The production lock covers that case:
 * it stores a hash of the live domain, which survives a database copy to
 * staging, because search-replace tools rewrite plain domain names but not
 * their hashes.
 *
 * A site nothing is known about may still be known by its address: see
 * AddressRules and decide_address_rules().
 */
final class Environment {

	public const COLOURS = array(
		'local'       => '#1b5e20',
		'development' => '#0d47a1',
		'staging'     => '#b34700',
		'production'  => '#1d2327',
	);

	/**
	 * Whether a sure address match guards this site by itself: on or ask.
	 */
	public const ADDRESS_OPTION = 'axle_staging_guard_address_rules';

	/**
	 * Hash of the address a person confirmed as a copy.
	 */
	public const COPY_OPTION = 'axle_staging_guard_copy_hash';

	/**
	 * Hash of the last address the guards were announced for.
	 */
	public const SEEN_OPTION = 'axle_staging_guard_address_seen';

	private const HASH_CONTEXT = 'axle-staging-guard|';

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Detected environment, cached for the request.
	 *
	 * @var array{type: string, source: string}|null
	 */
	private ?array $detected = null;

	/**
	 * Sets up detection.
	 *
	 * @param Settings $settings Saved settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Environment type and how it was found.
	 *
	 * @return array{type: string, source: string} Source is constant, hosts, lock, address, default or filter.
	 */
	public function detect(): array {
		if ( null !== $this->detected ) {
			return $this->detected;
		}

		$saved = $this->from_settings();

		if ( $this->has_constant() ) {
			$environment = array(
				'type'   => wp_get_environment_type(),
				'source' => 'constant',
			);

			// A host's "clone site" or a full backup restored elsewhere copies wp-config.php too, so its
			// "production" proves nothing. The production hosts and the lock name the live domain itself.
			if ( 'production' === $environment['type'] && null !== $saved && 'staging' === $saved['type'] && ! $this->production_constant_wins() ) {
				$environment = $saved;
			}
		} elseif ( null !== $saved ) {
			$environment = $saved;
		} else {
			$environment = $this->from_address() ?? array(
				'type'   => 'production',
				'source' => 'default',
			);
		}

		/**
		 * Filters the detected environment.
		 *
		 * @param array $environment {
		 *     Detected environment.
		 *
		 *     @type string $type   One of production, staging, development or local.
		 *     @type string $source How it was detected: constant, hosts, lock, address, default or filter.
		 * }
		 */
		$this->detected = apply_filters( 'axle_staging_guard_environment', $environment );

		return $this->detected;
	}

	/**
	 * Whether WP_ENVIRONMENT_TYPE is set, as a constant or in the server environment.
	 *
	 * @return bool
	 */
	private function has_constant(): bool {
		$from_env = getenv( 'WP_ENVIRONMENT_TYPE' );

		return defined( 'WP_ENVIRONMENT_TYPE' ) || ( false !== $from_env && '' !== $from_env );
	}

	/**
	 * Whether WP_ENVIRONMENT_TYPE is set and says production.
	 *
	 * @return bool
	 */
	public function production_constant(): bool {
		return $this->has_constant() && 'production' === wp_get_environment_type();
	}

	/**
	 * What the production hosts or the lock say about this domain.
	 *
	 * @return array{type: string, source: string}|null Null when neither is set.
	 */
	private function from_settings(): ?array {
		if ( $this->production_hosts() ) {
			return array(
				'type'   => array_intersect( $this->domain_variants( $this->domain() ), $this->production_hosts() ) ? 'production' : 'staging',
				'source' => 'hosts',
			);
		}

		if ( $this->is_locked() ) {
			return array(
				'type'   => $this->is_production_domain() ? 'production' : 'staging',
				'source' => 'lock',
			);
		}

		return null;
	}

	/**
	 * What the address says, when nothing else says anything.
	 *
	 * @return array{type: string, source: string}|null Null when the address alone does not guard this site.
	 */
	private function from_address(): ?array {
		$confirmed = $this->is_confirmed_copy();
		$on        = 'on' === get_option( self::ADDRESS_OPTION, '' );

		if ( ! $confirmed && ! $on ) {
			return null;
		}

		$match = $this->address_match();
		if ( ! $confirmed && ( null === $match || 'sure' !== $match['strength'] ) ) {
			return null;
		}

		return array(
			'type'   => $match['type'] ?? 'staging',
			'source' => 'address',
		);
	}

	/**
	 * What the site's address looks like. It says nothing about the lock or the other sources.
	 *
	 * @return array{type: string, rule: string, strength: string}|null
	 */
	public function address_match(): ?array {
		return AddressRules::match( home_url() );
	}

	/**
	 * The site's address without its scheme: domain, port and folder.
	 *
	 * The folder is part of it, because a copy in example.com/staging shares its domain with the live site.
	 *
	 * @return string
	 */
	public function address(): string {
		$parts = wp_parse_url( home_url() );

		return $this->domain() . rtrim( (string) ( $parts['path'] ?? '' ), '/' );
	}

	/**
	 * Decides once whether a sure address match guards this site by itself.
	 *
	 * A new install is on. A site that was here before the address rules is on
	 * only when its address matches no sure rule, so nothing changes today and
	 * later copies are covered. Otherwise it may be a live site on such an
	 * address, and an update must not stop its email: it is asked instead.
	 *
	 * @param bool $fresh Whether the plugin is being installed for the first time.
	 */
	public function decide_address_rules( bool $fresh = false ): void {
		if ( false !== get_option( self::ADDRESS_OPTION, false ) ) {
			return;
		}

		// An address with no host, as some command line setups give, says nothing yet.
		if ( '' === $this->domain() ) {
			return;
		}

		$match = $fresh ? null : $this->address_match();
		add_option( self::ADDRESS_OPTION, null !== $match && 'sure' === $match['strength'] ? 'ask' : 'on', '', true );
		$this->detected = null;
	}

	/**
	 * Whether a person confirmed this address as a copy.
	 *
	 * @return bool
	 */
	public function is_confirmed_copy(): bool {
		$hash = (string) get_option( self::COPY_OPTION, '' );
		if ( '' === $hash ) {
			return false;
		}

		foreach ( $this->domain_variants( $this->address() ) as $address ) {
			if ( hash_equals( $hash, self::hash( $address ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Saves that this address is a copy's. Only the hash is stored, so the answer does not follow the database to another address.
	 */
	public function confirm_copy(): void {
		update_option( self::COPY_OPTION, self::hash( $this->address() ), true );
		$this->detected = null;

		$this->address_answered( 'copy' );
	}

	/**
	 * Takes back that this address is a copy's.
	 */
	public function forget_copy(): void {
		delete_option( self::COPY_OPTION );
		$this->detected = null;
	}

	/**
	 * Says that a person answered what this address is.
	 *
	 * @param string $answer copy or live.
	 */
	public function address_answered( string $answer ): void {
		/**
		 * Fires after a person said whether this address is a copy or the live site.
		 *
		 * @param string $answer copy or live.
		 * @param string $domain Domain of the site.
		 */
		do_action( 'axle_staging_guard_address_confirmed', $answer, $this->domain() );
	}

	/**
	 * Announces, once for each address, that the guards are on because of it. Runs on `init`.
	 */
	public function announce_address_guard(): void {
		if ( wp_installing() || 'address' !== $this->source() ) {
			return;
		}

		$hash = self::hash( $this->address() );
		if ( get_option( self::SEEN_OPTION, '' ) === $hash ) {
			return;
		}

		update_option( self::SEEN_OPTION, $hash, true );

		/**
		 * Fires the first time the guards are on for an address because of the address.
		 *
		 * @param string $domain Domain of the site.
		 * @param string $type   Environment type.
		 */
		do_action( 'axle_staging_guard_guarded_by_address', $this->domain(), $this->type() );
	}

	/**
	 * Whether WP_ENVIRONMENT_TYPE set to production wins over the production hosts and the lock.
	 *
	 * @return bool
	 */
	private function production_constant_wins(): bool {
		/**
		 * Filters whether WP_ENVIRONMENT_TYPE set to production wins over
		 * AXLE_STAGING_GUARD_PRODUCTION_HOSTS and the production lock.
		 *
		 * By default it does not: a copy made with the live site's
		 * wp-config.php says production too, while the hosts and the lock name
		 * the live domain. Return true only when every copy sets its own
		 * WP_ENVIRONMENT_TYPE.
		 *
		 * @param bool $wins Default false.
		 */
		return (bool) apply_filters( 'axle_staging_guard_production_constant_wins', false );
	}

	/**
	 * Answers the family question "is this live?" for other Axle plugins.
	 *
	 * Hooked to `axle_environment_type`. Core says production for any site
	 * that sets no WP_ENVIRONMENT_TYPE, so a copy found by the production lock
	 * or the production hosts would still look live to Smoke Test, Block Theme
	 * Ops and the rest. This returns what Staging Guard found instead. It never
	 * turns an answer other than production into something else.
	 *
	 * @param mixed $type The type so far, from core or an earlier callback.
	 * @return string
	 */
	public function publish_type( $type ): string {
		$type = is_string( $type ) ? $type : 'production';

		return 'production' === $type ? $this->type() : $type;
	}

	/**
	 * Environment type: production, staging, development or local.
	 *
	 * @return string
	 */
	public function type(): string {
		return (string) $this->detect()['type'];
	}

	/**
	 * How the type was found: constant, hosts, lock, address, default or filter.
	 *
	 * @return string
	 */
	public function source(): string {
		return (string) $this->detect()['source'];
	}

	/**
	 * Whether the guards should run.
	 *
	 * @return bool
	 */
	public function is_guarded(): bool {
		return 'production' !== $this->type();
	}

	/**
	 * Human name of the environment.
	 *
	 * @param string|null $type Environment type, or null for the current one.
	 * @return string
	 */
	public function label( ?string $type = null ): string {
		$labels = array(
			'production'  => __( 'Production', 'axle-staging-guard' ),
			'staging'     => __( 'Staging', 'axle-staging-guard' ),
			'development' => __( 'Development', 'axle-staging-guard' ),
			'local'       => __( 'Local', 'axle-staging-guard' ),
		);
		$type   = $type ?? $this->type();

		/**
		 * Filters the name of an environment, shown in the admin bar and on the screens.
		 *
		 * @param string $label Default Production, Staging, Development or Local.
		 * @param string $type  Environment type.
		 */
		return (string) apply_filters( 'axle_staging_guard_environment_label', $labels[ $type ] ?? ucfirst( $type ), $type );
	}

	/**
	 * Name of the environment, saying so when it was found from the address.
	 *
	 * @return string
	 */
	public function found_label(): string {
		if ( 'address' !== $this->source() ) {
			return $this->label();
		}

		/* translators: %s: environment name, e.g. "Staging". */
		return sprintf( __( '%s, from the address', 'axle-staging-guard' ), $this->label() );
	}

	/**
	 * Admin bar colour for the environment.
	 *
	 * @return string Hex colour.
	 */
	public function colour(): string {
		/**
		 * Filters the admin bar colour of each environment.
		 *
		 * @param array<string, string> $colours Environment type => hex colour.
		 */
		$colours = (array) apply_filters( 'axle_staging_guard_colours', self::COLOURS );
		$colour  = (string) ( $colours[ $this->type() ] ?? self::COLOURS['staging'] );

		return (string) ( sanitize_hex_color( $colour ) ?? self::COLOURS['staging'] );
	}

	/**
	 * Domain of this copy of the site, from the Site Address setting.
	 *
	 * @return string
	 */
	public function domain(): string {
		$parts = wp_parse_url( home_url() );
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';

		return isset( $parts['port'] ) ? $host . ':' . $parts['port'] : $host;
	}

	/**
	 * Domains of the live site, from AXLE_STAGING_GUARD_PRODUCTION_HOSTS or the filter.
	 *
	 * When set, they decide production or staging instead of the production
	 * lock. Useful when the live site answers on several domains, and on
	 * multisite networks with mapped domains.
	 *
	 * @return string[] Lowercase host names, with a port if they need one.
	 */
	public function production_hosts(): array {
		$hosts = defined( 'AXLE_STAGING_GUARD_PRODUCTION_HOSTS' ) ? preg_split( '/[\s,]+/', (string) AXLE_STAGING_GUARD_PRODUCTION_HOSTS ) : array();

		/**
		 * Filters the domains of the live site.
		 *
		 * @param string[] $hosts Host names, with a port if they need one. Default from AXLE_STAGING_GUARD_PRODUCTION_HOSTS.
		 */
		$hosts = (array) apply_filters( 'axle_staging_guard_production_hosts', array_filter( (array) $hosts ) );

		return array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'trim', array_map( 'strval', $hosts ) ) ) ) ) );
	}

	/**
	 * Whether an address is the live site's: a host from the production hosts, or one whose hash is the production lock's.
	 *
	 * The lock keeps only a hash, so the address is hashed to compare, with and without "www.",
	 * and with the port when the address has one. Nothing is known when neither is set.
	 *
	 * @param string $host Lowercase host of an address, without a port.
	 * @param string $port Port of the address, or an empty string.
	 * @return bool
	 */
	public function is_live_host( string $host, string $port = '' ): bool {
		$host = strtolower( $host );
		if ( '' === $host ) {
			return false;
		}

		$candidates = $this->domain_variants( $host );
		if ( '' !== $port ) {
			$candidates = array_merge( $candidates, $this->domain_variants( $host . ':' . $port ) );
		}

		$known = array_flip( $this->production_hosts() );
		$hash  = (string) $this->settings->get( 'production_hash' );

		foreach ( $candidates as $candidate ) {
			if ( isset( $known[ $candidate ] ) || ( '' !== $hash && hash_equals( $hash, self::hash( $candidate ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A domain with and without "www.", which are almost always the same site.
	 *
	 * @param string $domain Domain name, with port if any.
	 * @return string[]
	 */
	public function domain_variants( string $domain ): array {
		$domain = strtolower( $domain );

		return 0 === strpos( $domain, 'www.' ) ? array( $domain, substr( $domain, 4 ) ) : array( $domain, 'www.' . $domain );
	}

	/**
	 * Hash the production lock stores for a domain.
	 *
	 * @param string $domain Domain name, with port if any.
	 * @return string
	 */
	public static function hash( string $domain ): string {
		return hash( 'sha256', self::HASH_CONTEXT . strtolower( $domain ) );
	}

	/**
	 * Whether a production lock is set.
	 *
	 * @return bool
	 */
	public function is_locked(): bool {
		return '' !== (string) $this->settings->get( 'production_hash' );
	}

	/**
	 * Whether this copy runs on the domain the production lock was set on.
	 *
	 * @return bool
	 */
	public function is_production_domain(): bool {
		$hash = (string) $this->settings->get( 'production_hash' );
		if ( '' === $hash ) {
			return false;
		}

		foreach ( $this->domain_variants( $this->domain() ) as $domain ) {
			if ( hash_equals( $hash, self::hash( $domain ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether this copy counts as staging only because the lock was set on another domain.
	 *
	 * That is right for a database copy, and wrong when the live site's own
	 * address changed, so the screens warn about it.
	 *
	 * @return bool
	 */
	public function is_staging_by_lock(): bool {
		return 'lock' === $this->source() && 'staging' === $this->type();
	}

	/**
	 * Marks the current domain as the live site.
	 */
	public function lock(): void {
		$this->settings->update( array( 'production_hash' => self::hash( $this->domain() ) ) );
		// Saying this is the live site is the newer answer, also for after the lock is removed.
		delete_option( self::COPY_OPTION );
		$this->detected = null;

		/**
		 * Fires after the production lock is set on this domain.
		 *
		 * @param string $domain The domain now counted as the live site.
		 */
		do_action( 'axle_staging_guard_production_locked', $this->domain() );
	}

	/**
	 * Removes the production lock.
	 */
	public function unlock(): void {
		$this->settings->update( array( 'production_hash' => '' ) );
		$this->detected = null;

		/**
		 * Fires after the production lock is removed.
		 */
		do_action( 'axle_staging_guard_production_unlocked' );
	}

	/**
	 * One or two sentences explaining how the environment was detected.
	 *
	 * @return string
	 */
	public function explain(): string {
		$why = $this->explain_source();

		if ( 'staging' === $this->type() && in_array( $this->source(), array( 'hosts', 'lock' ), true ) && $this->production_constant() ) {
			return __( 'WP_ENVIRONMENT_TYPE says production, but that setting comes along when wp-config.php is copied.', 'axle-staging-guard' ) . ' ' . $why;
		}

		return $why;
	}

	/**
	 * One sentence on the source of the answer.
	 *
	 * @return string
	 */
	private function explain_source(): string {
		switch ( $this->source() ) {
			case 'constant':
				return __( 'Set by WP_ENVIRONMENT_TYPE in wp-config.php or the server environment.', 'axle-staging-guard' );

			case 'hosts':
				return 'production' === $this->type()
					/* translators: %s: domain name. */
					? sprintf( __( 'This domain (%s) is in AXLE_STAGING_GUARD_PRODUCTION_HOSTS.', 'axle-staging-guard' ), $this->domain() )
					/* translators: %s: domain name. */
					: sprintf( __( 'This domain (%s) is not in AXLE_STAGING_GUARD_PRODUCTION_HOSTS, so it is treated as staging.', 'axle-staging-guard' ), $this->domain() );

			case 'lock':
				return $this->is_production_domain()
					/* translators: %s: domain name. */
					? sprintf( __( 'The production lock matches this domain (%s).', 'axle-staging-guard' ), $this->domain() )
					/* translators: %s: domain name. */
					: sprintf( __( 'The production lock was set on a different domain, so this copy on %s is treated as staging.', 'axle-staging-guard' ), $this->domain() );

			case 'address':
				if ( $this->is_confirmed_copy() ) {
					/* translators: %s: site address. */
					return sprintf( __( 'This address (%s) was confirmed as a copy.', 'axle-staging-guard' ), $this->address() );
				}

				return 'local' === $this->type()
					/* translators: %s: site address. */
					? sprintf( __( 'This address (%s) only works on a computer or a private network, so it is treated as a local copy.', 'axle-staging-guard' ), $this->address() )
					/* translators: %s: site address. */
					: sprintf( __( 'This address (%s) belongs to a host\'s staging domain, so it is treated as a copy.', 'axle-staging-guard' ), $this->address() );

			case 'default':
				return __( 'Nothing tells WordPress which environment this is, so it assumes production and the guards are off.', 'axle-staging-guard' );

			default:
				return __( 'Set by the axle_staging_guard_environment filter.', 'axle-staging-guard' );
		}
	}
}
