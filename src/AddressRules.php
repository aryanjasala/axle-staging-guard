<?php
/**
 * Reads a site address and says whether it looks like a copy's.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Address patterns of copies.
 *
 * A "sure" match is an address that only a copy or a development site has: a
 * name reserved for local use, a private IP address, or a domain a host gives
 * to sites before they go live. A "maybe" match is a word such as "staging" in
 * the address, which a live site may carry too, so it only ever leads to a
 * question.
 *
 * A pattern's `match` is one of:
 *
 * - a host name, where a leading `*.` covers any subdomain and any other `*`
 *   covers part of one label, such as `dev-*.pantheonsite.io`;
 * - `label:staging` or `label:*-staging` for one whole label of the host, the
 *   last label (the ending) left out;
 * - `path:/staging` for the first folder of the address;
 * - `ip:loopback` or `ip:private`.
 */
final class AddressRules {

	public const TYPES = array( 'local', 'staging', 'development' );

	private const PATTERNS = array(
		// Names reserved for local use: RFC 6761 (.localhost, .test, .example, .invalid) and RFC 6762 (.local).
		array( 'local', 'sure', 'localhost' ),
		array( 'local', 'sure', '*.localhost' ),
		array( 'local', 'sure', '*.test' ),
		array( 'local', 'sure', '*.local' ),
		array( 'local', 'sure', '*.example' ),
		array( 'local', 'sure', '*.invalid' ),
		/* https://docs.ddev.com/en/stable/users/usage/networking/ */
		array( 'local', 'sure', '*.ddev.site' ),
		/* https://docs.lando.dev/landofile/proxy.html */
		array( 'local', 'sure', '*.lndo.site' ),
		array( 'local', 'sure', 'ip:loopback' ),
		array( 'local', 'sure', 'ip:private' ),
		/* https://kinsta.com/docs/wordpress-hosting/wordpress-domains/wordpress-temporary-url/ */
		array( 'staging', 'sure', '*.kinsta.cloud' ),
		/* https://wpengine.com/support/going-live/ */
		array( 'staging', 'sure', '*.wpengine.com' ),
		/* https://wpengine.com/support/environments/ */
		array( 'staging', 'sure', '*.wpenginepowered.com' ),
		/* https://support.cloudways.com/en/articles/5380509-how-to-recover-or-restore-a-deleted-application-or-server-on-cloudways */
		array( 'staging', 'sure', '*.cloudwaysapps.com' ),
		/* https://www.siteground.com/tutorials/wordpress/wordpress-automatic-migrator */
		array( 'staging', 'sure', '*.sg-host.com' ),
		/* https://docs.pantheon.io/guides/domains/platform-domains (live- is left out on purpose) */
		array( 'staging', 'sure', 'dev-*.pantheonsite.io' ),
		array( 'staging', 'sure', 'test-*.pantheonsite.io' ),
		/* InstaWP also hosts live sites there. https://docs.instawp.com/faqs/blocked-by-firewall-or-antivirus */
		array( 'staging', 'maybe', '*.instawp.xyz' ),
		array( 'staging', 'maybe', 'label:staging' ),
		array( 'staging', 'maybe', 'label:stage' ),
		array( 'staging', 'maybe', 'label:stg' ),
		array( 'staging', 'maybe', 'label:dev' ),
		array( 'staging', 'maybe', 'label:test' ),
		array( 'staging', 'maybe', 'label:uat' ),
		array( 'staging', 'maybe', 'label:preprod' ),
		array( 'staging', 'maybe', 'label:*-staging' ),
		array( 'staging', 'maybe', 'label:*-dev' ),
		array( 'staging', 'maybe', 'path:/staging' ),
		array( 'staging', 'maybe', 'path:/dev' ),
	);

	/**
	 * The patterns in use.
	 *
	 * @return array<int, array{type: string, strength: string, match: string}>
	 */
	public static function patterns(): array {
		$patterns = array();
		foreach ( self::PATTERNS as $pattern ) {
			$patterns[] = array(
				'type'     => $pattern[0],
				'strength' => $pattern[1],
				'match'    => $pattern[2],
			);
		}

		/**
		 * Filters the address patterns of copies.
		 *
		 * @param array $patterns Each with `type` (local, staging or development), `strength` (sure or maybe) and `match`.
		 */
		$patterns = (array) apply_filters( 'axle_staging_guard_address_patterns', $patterns );
		$clean    = array();

		foreach ( $patterns as $pattern ) {
			$entry = self::clean( $pattern, 'match' );
			if ( null !== $entry ) {
				$clean[] = array(
					'type'     => $entry['type'],
					'strength' => $entry['strength'],
					'match'    => $entry['rule'],
				);
			}
		}

		return $clean;
	}

	/**
	 * What an address looks like. Sure patterns are tried first.
	 *
	 * @param string $home_url Site address, from home_url(). Never the request's host, which a visitor controls.
	 * @return array{type: string, rule: string, strength: string}|null Null when it looks like any live site.
	 */
	public static function match( string $home_url ): ?array {
		$parts = wp_parse_url( $home_url );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? trim( strtolower( (string) $parts['host'] ), '.[]' ) : '';
		$path  = is_array( $parts ) && isset( $parts['path'] ) ? strtolower( (string) $parts['path'] ) : '';
		$found = null;

		if ( '' !== $host ) {
			$patterns = self::patterns();
			foreach ( array( 'sure', 'maybe' ) as $strength ) {
				foreach ( $patterns as $pattern ) {
					if ( $strength === $pattern['strength'] && self::matches( $pattern['match'], $host, $path ) ) {
						$found = array(
							'type'     => $pattern['type'],
							'rule'     => $pattern['match'],
							'strength' => $strength,
						);
						break 2;
					}
				}
			}
		}

		/**
		 * Filters what a site address looks like.
		 *
		 * @param array|null $found    `type`, `rule` and `strength`, or null when nothing matched.
		 * @param string     $home_url The address that was read.
		 */
		$found = apply_filters( 'axle_staging_guard_address_match', $found, $home_url );

		return self::clean( $found, 'rule' );
	}

	/**
	 * Keeps a filtered pattern or match within what the plugin understands.
	 *
	 * An unknown type counts as staging, so a filter can never call a match
	 * "production", and an unknown strength only asks.
	 *
	 * @param mixed  $entry Pattern or match.
	 * @param string $key   Name of its text: match or rule.
	 * @return array{type: string, rule: string, strength: string}|null
	 */
	private static function clean( $entry, string $key ): ?array {
		if ( ! is_array( $entry ) || ! isset( $entry[ $key ] ) || ! is_string( $entry[ $key ] ) || '' === $entry[ $key ] ) {
			return null;
		}

		return array(
			'type'     => in_array( $entry['type'] ?? '', self::TYPES, true ) ? (string) $entry['type'] : 'staging',
			'rule'     => strtolower( $entry[ $key ] ),
			'strength' => 'sure' === ( $entry['strength'] ?? '' ) ? 'sure' : 'maybe',
		);
	}

	/**
	 * Whether one pattern covers an address.
	 *
	 * @param string $rule Pattern.
	 * @param string $host Lowercase host, without port, brackets or a trailing dot.
	 * @param string $path Lowercase path.
	 * @return bool
	 */
	private static function matches( string $rule, string $host, string $path ): bool {
		$is_ip = false !== filter_var( $host, FILTER_VALIDATE_IP );

		if ( 'ip:loopback' === $rule ) {
			return $is_ip && ( '::1' === $host || 0 === strpos( $host, '127.' ) );
		}
		if ( 'ip:private' === $rule ) {
			return $is_ip && false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE );
		}
		if ( 0 === strpos( $rule, 'path:' ) ) {
			$folder = substr( $rule, 5 );

			return $path === $folder || 0 === strpos( $path, $folder . '/' );
		}
		if ( $is_ip ) {
			return false;
		}
		if ( 0 === strpos( $rule, 'label:' ) ) {
			$labels = explode( '.', $host );
			// The ending is a public suffix such as .dev, not a name the owner chose for a copy.
			array_pop( $labels );
			$regex = '/^' . str_replace( '\*', '.+', preg_quote( substr( $rule, 6 ), '/' ) ) . '$/';

			return (bool) preg_grep( $regex, $labels );
		}

		$prefix = 0 === strpos( $rule, '*.' ) ? '(?:[^.]+\.)+' : '';
		$rest   = '' === $prefix ? $rule : substr( $rule, 2 );

		return 1 === preg_match( '/^' . $prefix . str_replace( '\*', '[^.]+', preg_quote( $rest, '/' ) ) . '$/', $host );
	}
}
