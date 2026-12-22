<?php
/**
 * The state of a copy at the moment it came from the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Changes;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Takes a cheap record of a copy on its first request: a short hash of every
 * option row, the plugins with their versions and which are active, the theme
 * and a hash of each role's capabilities. No option value is stored, so the
 * record holds no secret and stays small. Content is compared by date: a post
 * edited after the record was taken is a change.
 *
 * The record is tied to the copy's address. A fresh copy of the live site, or
 * a database moved to another address, replaces the settings table rows, so
 * the next request takes a new record. It is never taken on the live site.
 */
final class Baseline implements Service {

	public const OPTION = 'axle_staging_guard_baseline';

	/**
	 * A few bytes that say which address the record is for. It autoloads, so the
	 * check on every request costs nothing, and the large record is read only
	 * when a person asks for the report.
	 */
	public const MARKER = 'axle_staging_guard_baseline_marker';

	/**
	 * Environment detection.
	 *
	 * @var Environment
	 */
	private Environment $environment;

	/**
	 * Sets up the record.
	 *
	 * @param Environment $environment Environment detection.
	 */
	public function __construct( Environment $environment ) {
		$this->environment = $environment;
	}

	/**
	 * Takes the record on the first request on a copy, and drops it on the live site.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_drop' ) );
		// Before the test-mode recipe switches a copy on init 1, so its switches show up as changes the guard made.
		add_action( 'init', array( $this, 'maybe_take' ), 0 );
	}

	/**
	 * The record, or an empty array when none was taken for this address.
	 *
	 * @return array{at?: int, domain?: string, cut?: bool, options?: array<string, string>, plugins?: array<string, string>, active?: string[], theme?: string, roles?: array<string, string>}
	 */
	public function get(): array {
		$record = get_option( self::OPTION, array() );

		if ( ! is_array( $record ) || ! isset( $record['at'], $record['domain'] ) ) {
			return array();
		}

		return $record;
	}

	/**
	 * Whether a record for this address exists.
	 *
	 * @return bool
	 */
	public function exists(): bool {
		$marker = get_option( self::MARKER, array() );
		$domain = Environment::hash( $this->environment->domain() );

		if ( is_array( $marker ) && isset( $marker['domain'] ) ) {
			return $domain === $marker['domain'];
		}

		// A record from before the marker existed: read it once and write the marker for it.
		$record = $this->get();

		if ( isset( $record['domain'] ) ) {
			update_option(
				self::MARKER,
				array(
					'domain' => $record['domain'],
					'at'     => (int) $record['at'],
				),
				true
			);
		}

		return isset( $record['domain'] ) && $domain === $record['domain'];
	}

	/**
	 * Takes the record when this copy has none. Runs on `init`.
	 */
	public function maybe_take(): void {
		if ( wp_installing() || ! $this->environment->is_guarded() ) {
			return;
		}

		if ( ! $this->exists() ) {
			$this->take();
		}
	}

	/**
	 * Drops the record on the live site, where a staging database that was pushed brings one along.
	 *
	 * Reads only the small autoloaded marker, so a normal admin request on live costs no query.
	 */
	public function maybe_drop(): void {
		if ( $this->environment->is_guarded() || false === get_option( self::MARKER, false ) ) {
			return;
		}

		$this->drop();
	}

	/**
	 * Removes the record and its marker.
	 */
	public function drop(): void {
		delete_option( self::OPTION );
		delete_option( self::MARKER );
	}

	/**
	 * Takes the record now, replacing any earlier one.
	 *
	 * @return array The record.
	 */
	public function take(): array {
		$scan   = self::scan();
		$record = array(
			'at'      => time(),
			'domain'  => Environment::hash( $this->environment->domain() ),
			'options' => $scan['hashes'],
			'cut'     => $scan['cut'],
			'plugins' => self::plugin_versions(),
			'active'  => self::active_plugins(),
			'theme'   => (string) get_option( 'stylesheet', '' ),
			'roles'   => self::role_hashes(),
		);

		update_option( self::OPTION, $record, false );
		update_option(
			self::MARKER,
			array(
				'domain' => $record['domain'],
				'at'     => $record['at'],
			),
			true
		);

		/**
		 * Fires after the record of a copy's starting point was taken.
		 *
		 * @param array $record Taken time, option and role hashes, plugin versions, active plugins and theme. No option values.
		 */
		do_action( 'axle_staging_guard_baseline_taken', $record );

		return $record;
	}

	/**
	 * A short hash of every option row, by name.
	 *
	 * @return array<string, string>
	 */
	public static function option_hashes(): array {
		return self::scan()['hashes'];
	}

	/**
	 * Reads the option rows, leaving out the ignored names in the query itself.
	 *
	 * The ignore list is applied in SQL first, so caches that sort before real settings
	 * (transients) cannot use up the row limit. `cut` says the limit was still reached.
	 *
	 * @return array{hashes: array<string, string>, cut: bool}
	 */
	public static function scan(): array {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
			return array(
				'hashes' => array(),
				'cut'    => false,
			);
		}

		/**
		 * Filters the most option rows the record and the comparison read.
		 *
		 * @param int $limit Default 20000. Clamped between 100 and 100000.
		 */
		$limit    = max( 100, min( 100000, (int) apply_filters( 'axle_staging_guard_changes_option_limit', 20000 ) ) );
		$patterns = self::ignored_patterns();
		$likes    = self::sql_likes( $patterns );
		$where    = '';
		$args     = array( $wpdb->options );

		foreach ( $likes as $like ) {
			$where .= ' AND option_name NOT LIKE %s';
			$args[] = $like;
		}
		$args[] = $limit + 1;

		// A hash made by the database, so no option value is loaded into PHP. Read only, once per request on a copy's first request or on the Changes screen.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Needed to hash values without loading them. The placeholders are built from a fixed list.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, MD5(option_value) AS hash FROM %i WHERE 1=1' . $where . ' ORDER BY option_name ASC LIMIT %d', $args ), ARRAY_A );
		$cut  = count( $rows ) > $limit;

		if ( $cut ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		// Patterns SQL cannot express still apply here.
		$hashes = array();
		foreach ( $rows as $row ) {
			$name = (string) ( $row['option_name'] ?? '' );
			if ( '' !== $name && ! self::is_ignored( $name, $patterns ) ) {
				$hashes[ $name ] = substr( (string) ( $row['hash'] ?? '' ), 0, 12 );
			}
		}

		return array(
			'hashes' => $hashes,
			'cut'    => $cut,
		);
	}

	/**
	 * The ignore patterns that plain `NOT LIKE` can express.
	 *
	 * @param string[] $patterns From ignored_patterns(). Only `*` wildcards qualify.
	 * @return string[] LIKE patterns, escaped.
	 */
	public static function sql_likes( array $patterns ): array {
		global $wpdb;

		$likes = array();

		foreach ( $patterns as $pattern ) {
			if ( '' === $pattern || false !== strpbrk( $pattern, '?[\\' ) ) {
				continue;
			}

			$parts   = array_map(
				static function ( string $part ) use ( $wpdb ): string {
					return $wpdb->esc_like( $part );
				},
				explode( '*', $pattern )
			);
			$likes[] = implode( '%', $parts );
		}

		return array_values( array_unique( $likes ) );
	}

	/**
	 * Installed plugins and their versions.
	 *
	 * @return array<string, string> Plugin file => version.
	 */
	public static function plugin_versions(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$versions = array();
		foreach ( (array) get_plugins() as $file => $data ) {
			$versions[ (string) $file ] = (string) ( $data['Version'] ?? '' );
		}
		ksort( $versions );

		return $versions;
	}

	/**
	 * Active plugins, the network ones too.
	 *
	 * @return string[]
	 */
	public static function active_plugins(): array {
		$active = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_map( 'strval', array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
		}
		$active = array_values( array_unique( $active ) );
		sort( $active );

		return $active;
	}

	/**
	 * A hash of each role's capabilities.
	 *
	 * @return array<string, string>
	 */
	public static function role_hashes(): array {
		$hashes = array();

		foreach ( (array) wp_roles()->roles as $slug => $role ) {
			$caps = array_filter( (array) ( $role['capabilities'] ?? array() ) );
			ksort( $caps );
			$hashes[ (string) $slug ] = substr( md5( (string) wp_json_encode( $caps ) ), 0, 12 );
		}

		return $hashes;
	}

	/**
	 * The option names the comparison leaves out: caches, counters, locks and this plugin's own bookkeeping.
	 *
	 * @return string[]
	 */
	public static function ignored_patterns(): array {
		$patterns = array(
			'_transient_*',
			'_site_transient_*',
			'cron',
			'active_plugins',
			'recently_activated',
			'*user_roles',
			'rewrite_rules',
			'recently_edited',
			'db_upgraded',
			'finished_*_updating',
			'*_updater.lock',
			'auto_updater.lock',
			'can_compress_scripts',
			'widget_*_cache',
			'action_scheduler_*',
			'wpmdb_*',
			'fs_*',
			'jetpack_*_cache',
			'axle_staging_guard_*',
			'axle_sg_*',
		);

		/**
		 * Filters the option names the comparison ignores.
		 *
		 * @param string[] $patterns Option names, `*` matches any run of characters.
		 */
		return array_values( array_filter( (array) apply_filters( 'axle_staging_guard_changes_ignored_options', $patterns ), 'is_string' ) );
	}

	/**
	 * Whether an option is left out of the comparison.
	 *
	 * @param string        $name     Option name.
	 * @param string[]|null $patterns Patterns from ignored_patterns(), or null to read them.
	 * @return bool
	 */
	public static function is_ignored( string $name, ?array $patterns = null ): bool {
		foreach ( $patterns ?? self::ignored_patterns() as $pattern ) {
			if ( '' !== $pattern && fnmatch( $pattern, $name ) ) {
				return true;
			}
		}

		return false;
	}
}
