<?php
/**
 * The password gate on the staging front end.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Gate;

use AryanX\Axle\StagingGuard\Admin\AxleUi;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Request;
use AryanX\Axle\StagingGuard\Service;
use AryanX\Axle\StagingGuard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Asks visitors who are not logged in for a password, or a share link.
 *
 * It only ever runs on a copy that is not production, and only when an
 * administrator turned it on and set a password. The front end, feeds, comment
 * posting and the REST API are covered. wp-login.php, WP-Cron and robots.txt always stay
 * reachable, and so do the IP addresses and paths the administrator allows.
 * admin-ajax.php and admin-post.php are gated for anyone who is not signed in or let through (anonymous
 * wp_ajax_nopriv_* and admin_post_nopriv_* actions, WooCommerce ?wc-ajax=). xmlrpc.php is not a page and is left alone.
 * Files in wp-content/uploads are served by the web server and never reach WordPress, so the gate cannot cover them.
 */
final class Gate implements Service {

	public const LINK_PARAM  = 'axle-gate-link';
	public const NONCE       = 'axle_staging_guard_gate_visitor';
	public const NONCE_FIELD = 'axle_gate_nonce';
	public const FIELD       = 'axle_gate_password';

	private const FAILS = 'axle_sg_gate_fail_';

	private const LOCK = 'axle_sg_gate_lock_';

	/**
	 * Hook priority that runs before WooCommerce's wc-ajax handler (template_redirect, 0).
	 */
	private const EARLY = -1000;

	/**
	 * Paths that are never gated.
	 */
	public const DEFAULT_PATHS = array( '/robots.txt', '/favicon.ico', '/wp-login.php', '/wp-cron.php' );

	/**
	 * WordPress's own public query vars, for when the request has not been parsed yet.
	 */
	private const CORE_QUERY_VARS = array( 'm', 'p', 'posts', 'w', 'cat', 'withcomments', 'withoutcomments', 's', 'search', 'exact', 'sentence', 'calendar', 'page', 'paged', 'more', 'tb', 'pb', 'author', 'order', 'orderby', 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'name', 'category_name', 'tag', 'feed', 'author_name', 'pagename', 'page_id', 'error', 'attachment', 'attachment_id', 'subpost', 'subpost_id', 'preview', 'robots', 'favicon', 'taxonomy', 'term', 'cpage', 'post_type', 'embed' );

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
	 * Share links.
	 *
	 * @var Links
	 */
	private Links $links;

	/**
	 * Sets up the gate.
	 *
	 * @param Settings    $settings    Saved settings.
	 * @param Environment $environment Environment detection.
	 * @param Links       $links       Share links.
	 */
	public function __construct( Settings $settings, Environment $environment, Links $links ) {
		$this->settings    = $settings;
		$this->environment = $environment;
		$this->links       = $links;
	}

	/**
	 * Hooks the gate into the front end and the REST API.
	 */
	public function register(): void {
		// Ahead of priority 0, where WooCommerce answers ?wc-ajax= requests, so those cannot pass the gate.
		add_action( 'template_redirect', array( $this, 'guard_front_end' ), self::EARLY );
		// admin-ajax.php answers anonymous visitors through wp_ajax_nopriv_* actions. admin_init runs before they do.
		add_action( 'admin_init', array( $this, 'guard_ajax' ), 0 );
		// wp-comments-post.php never reaches template_redirect, so a comment cannot be posted past the gate.
		add_action( 'pre_comment_on_post', array( $this, 'guard_front_end' ), 0 );
		add_filter( 'rest_authentication_errors', array( $this, 'guard_rest' ), PHP_INT_MAX );
	}

	/**
	 * Share links.
	 *
	 * @return Links
	 */
	public function links(): Links {
		return $this->links;
	}

	/**
	 * Whether the gate is switched on and has what it needs.
	 *
	 * The live site is never gated, whatever a filter says.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		if ( ! $this->environment->is_guarded() ) {
			return false;
		}

		$on = (bool) $this->settings->get( 'gate_enabled' ) && $this->has_password();

		/**
		 * Filters whether the password gate is on.
		 *
		 * It cannot turn the gate on for the live site.
		 *
		 * @param bool $on Whether an administrator turned it on and a password is set.
		 */
		$on = (bool) apply_filters( 'axle_staging_guard_gate_enabled', $on );

		return $on;
	}

	/**
	 * Whether a password is set.
	 *
	 * @return bool
	 */
	public function has_password(): bool {
		return '' !== (string) $this->settings->get( 'gate_hash' );
	}

	/**
	 * The shortest password the gate accepts.
	 *
	 * @return int
	 */
	public function min_password_length(): int {
		/**
		 * Filters the shortest password the gate accepts.
		 *
		 * @param int $length Default 8. Never below 4.
		 */
		return max( 4, (int) apply_filters( 'axle_staging_guard_gate_min_password_length', 8 ) );
	}

	/**
	 * Whether a password is the gate's password.
	 *
	 * The password is compared as typed, as core compares login passwords.
	 * One saved before 2.3 was sanitized like a text field first (tags and
	 * %xx removed, spaces collapsed), so it is still compared that way until
	 * it is changed.
	 *
	 * @param string $password Password as typed, unslashed.
	 * @return bool
	 */
	public function check_password( string $password ): bool {
		$hash = (string) $this->settings->get( 'gate_hash' );
		if ( '' === $hash ) {
			return false;
		}

		$candidate = $this->settings->get( 'gate_raw' ) ? $password : sanitize_text_field( $password );

		return '' !== $candidate && wp_check_password( $candidate, $hash );
	}

	/**
	 * Sets the shared password.
	 *
	 * @param string $password The new password, as typed and unslashed. Stored hashed.
	 * @return true|\WP_Error
	 */
	public function set_password( string $password ) {
		if ( mb_strlen( $password ) < $this->min_password_length() || '' === trim( $password ) ) {
			return new \WP_Error(
				'axle_staging_guard_gate_password',
				sprintf(
					/* translators: %d: smallest number of characters. */
					_n( 'Use a password with at least %d character.', 'Use a password with at least %d characters.', $this->min_password_length(), 'axle-staging-guard' ),
					$this->min_password_length()
				),
				array( 'status' => 400 )
			);
		}

		$this->settings->update(
			array(
				'gate_hash'   => wp_hash_password( $password ),
				'gate_raw'    => true,
				'gate_secret' => $this->links->secret(),
			),
			false
		);

		/**
		 * Fires after the gate password changes. Everyone who entered the old one is signed out of the gate.
		 */
		do_action( 'axle_staging_guard_gate_password_changed' );

		return true;
	}

	/**
	 * Turns the gate on.
	 *
	 * @return true|\WP_Error An error when no password is set.
	 */
	public function enable() {
		if ( ! $this->has_password() ) {
			return new \WP_Error( 'axle_staging_guard_gate_no_password', __( 'Set a password first. The gate cannot open without one.', 'axle-staging-guard' ), array( 'status' => 400 ) );
		}

		if ( ! (bool) $this->settings->get( 'gate_enabled' ) ) {
			$this->settings->update( array( 'gate_enabled' => true ) );

			/**
			 * Fires after the password gate is turned on.
			 */
			do_action( 'axle_staging_guard_gate_turned_on' );
		}

		return true;
	}

	/**
	 * Turns the gate off.
	 */
	public function disable(): void {
		if ( (bool) $this->settings->get( 'gate_enabled' ) ) {
			$this->settings->update( array( 'gate_enabled' => false ) );

			/**
			 * Fires after the password gate is turned off.
			 */
			do_action( 'axle_staging_guard_gate_turned_off' );
		}
	}

	/**
	 * Paths that stay open: the built-in ones and the administrator's.
	 *
	 * @return string[]
	 */
	public function open_paths(): array {
		$paths = array_merge( self::DEFAULT_PATHS, (array) $this->settings->get( 'gate_paths' ) );

		/**
		 * Filters the request paths the gate lets through, for example health checks and webhooks.
		 *
		 * A `*` matches any characters. A REST route is matched as /wp-json/<route>.
		 *
		 * @param string[] $paths Built-in paths plus the ones saved on the Gate tab.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'axle_staging_guard_gate_bypass_paths', $paths ) ) ) );
	}

	/**
	 * IP addresses and ranges that skip the gate.
	 *
	 * @return string[]
	 */
	public function open_ips(): array {
		/**
		 * Filters the IP addresses and CIDR ranges that skip the gate, such as the office.
		 *
		 * @param string[] $ips Saved on the Gate tab.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'axle_staging_guard_gate_allowed_ips', (array) $this->settings->get( 'gate_ips' ) ) ) ) );
	}

	/**
	 * Proxies whose forwarded header is believed: a CDN or load balancer in front of this copy.
	 *
	 * @return string[] Addresses and CIDR ranges.
	 */
	public function trusted_proxies(): array {
		$proxies = defined( 'AXLE_STAGING_GUARD_TRUSTED_PROXIES' ) ? preg_split( '/[\s,]+/', (string) AXLE_STAGING_GUARD_TRUSTED_PROXIES ) : array();

		/**
		 * Filters the proxies whose X-Forwarded-For header is believed, such as a
		 * CDN or a load balancer in front of the site. Without them every visitor
		 * behind the proxy has the proxy's address, so one person's wrong
		 * passwords lock everyone out.
		 *
		 * @param string[] $proxies IP addresses or CIDR ranges, such as 10.0.0.0/8. Default from AXLE_STAGING_GUARD_TRUSTED_PROXIES, or none.
		 */
		return array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) apply_filters( 'axle_staging_guard_trusted_proxies', array_filter( (array) $proxies ) ) ) ) ) );
	}

	/**
	 * The visitor's IP address.
	 *
	 * It is the address that connected, unless that is a trusted proxy: then
	 * it is the first address from the right of X-Forwarded-For that is not a
	 * trusted proxy. A visitor who sends the header straight to the site
	 * cannot choose an address this way.
	 *
	 * @return string Empty when it is unknown.
	 */
	public function client_ip(): string {
		// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- The gate is for staging copies, never cached. The address is validated with filter_var() before use and only decides who is locked out.
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$remote = false === filter_var( $remote, FILTER_VALIDATE_IP ) ? '' : $remote;
		$ip     = $remote;
		$trust  = '' !== $ip ? $this->trusted_proxies() : array();

		if ( $trust && Access::ip_matches( $ip, $trust ) ) {
			/**
			 * Filters the header a trusted proxy puts the visitor's address in.
			 *
			 * @param string $header Default X-Forwarded-For. A comma-separated list is read from the right.
			 */
			$header = 'HTTP_' . strtoupper( str_replace( '-', '_', (string) apply_filters( 'axle_staging_guard_gate_forwarded_header', 'X-Forwarded-For' ) ) );
			// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders -- Read only when the connection comes from a trusted proxy, and each address is validated.
			$forwarded = isset( $_SERVER[ $header ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) : '';

			foreach ( array_reverse( array_map( 'trim', explode( ',', $forwarded ) ) ) as $hop ) {
				if ( false === filter_var( $hop, FILTER_VALIDATE_IP ) ) {
					break;
				}
				$ip = $hop;
				if ( ! Access::ip_matches( $hop, $trust ) ) {
					break;
				}
			}
		}

		/**
		 * Filters the visitor's IP address, used for the allowed addresses and the lockout.
		 *
		 * @param string $ip     The address worked out from the connection and the trusted proxies.
		 * @param string $remote The address that connected (REMOTE_ADDR).
		 */
		$filtered = (string) apply_filters( 'axle_staging_guard_gate_client_ip', $ip, $remote );

		return false === filter_var( $filtered, FILTER_VALIDATE_IP ) ? '' : $filtered;
	}

	/**
	 * Why a request may pass, or an empty string when it may not.
	 *
	 * An open path lets a front-end request through only when its query does not
	 * ask WordPress for other content: /pricing?page_id=7 or /?s=x would show a
	 * different page, a search or a feed under an open path. The built-in paths
	 * (the login screen, WP-Cron, robots.txt) stay open whatever the query.
	 *
	 * @param string   $path  Request path from Access::request_path().
	 * @param string[] $query Names of the request's GET and POST fields, for a front-end request. Empty elsewhere.
	 * @return string user, ip, path, loopback, session, link, filter or an empty string.
	 */
	public function allowed_by( string $path, array $query = array() ): string {
		$reason = '';
		$ip     = $this->client_ip();

		if ( is_user_logged_in() && $this->user_allowed( wp_get_current_user() ) ) {
			$reason = 'user';
		} elseif ( '' !== $ip && Access::ip_matches( $ip, $this->open_ips() ) ) {
			$reason = 'ip';
		} elseif ( Access::path_matches( $path, self::DEFAULT_PATHS ) || ( Access::path_matches( $path, $this->open_paths() ) && ! array_intersect( array_map( 'strval', $query ), $this->content_query_vars() ) ) ) {
			$reason = 'path';
		} elseif ( $this->is_loopback() ) {
			// Only passes the gate. It never signs anyone in and never skips another guard.
			$reason = 'loopback';
		} else {
			$reason = $this->cookie_reason();
		}

		/**
		 * Filters whether a request passes the gate.
		 *
		 * @param bool   $allowed Whether the built-in rules let it through.
		 * @param string $reason  Why: user, ip, path, loopback, session or link. Empty when it is not allowed.
		 * @param string $path    The request path, relative to the site address.
		 */
		$allowed = (bool) apply_filters( 'axle_staging_guard_gate_allow_request', '' !== $reason, $reason, $path );

		if ( $allowed ) {
			return '' === $reason ? 'filter' : $reason;
		}

		return '';
	}

	/**
	 * Query fields that make WordPress show other content than the path says.
	 *
	 * @return string[]
	 */
	public function content_query_vars(): array {
		$vars = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof \WP ? (array) $GLOBALS['wp']->public_query_vars : self::CORE_QUERY_VARS;

		/**
		 * Filters the query fields that stop an open path from opening the page.
		 *
		 * @param string[] $vars WordPress's public query vars, including the ones plugins add, without paged, page and cpage.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'axle_staging_guard_gate_content_query_vars', array_values( array_diff( $vars, array( 'paged', 'page', 'cpage' ) ) ) ) ) );
	}

	/**
	 * Whether this request is a signed request from this same site (Smoke Test, Runtime Doctor, Site Health).
	 *
	 * @return bool
	 */
	private function is_loopback(): bool {
		return AxleUi::is_loopback();
	}

	/**
	 * Whether a logged-in user skips the gate.
	 *
	 * @param \WP_User $user The user.
	 * @return bool
	 */
	private function user_allowed( \WP_User $user ): bool {
		$allowed = true;

		if ( 'editors' === $this->settings->get( 'gate_users' ) ) {
			/**
			 * Filters the capability a logged-in user needs to skip the gate, when the gate is set to let in only people who can edit.
			 *
			 * @param string $capability Default edit_posts.
			 */
			$capability = (string) apply_filters( 'axle_staging_guard_gate_user_capability', 'edit_posts' );
			$allowed    = '' !== $capability && user_can( $user, $capability );
		}

		/**
		 * Filters whether a logged-in user skips the gate.
		 *
		 * @param bool     $allowed True for every logged-in user, or with the "only people who can edit" setting, for users with the capability.
		 * @param \WP_User $user    The user.
		 */
		return (bool) apply_filters( 'axle_staging_guard_gate_user_allowed', $allowed, $user );
	}

	/**
	 * Checks the gate cookie.
	 *
	 * @return string session, link or an empty string.
	 */
	private function cookie_reason(): string {
		$name = $this->cookie_name();
		if ( ! isset( $_COOKIE[ $name ] ) ) {
			return '';
		}

		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Staging copies only, and the gate screen is never cached. The token is signed and checked before it is trusted.
		$token  = sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
		$parsed = Access::parse_token( $token );
		if ( null === $parsed ) {
			return '';
		}

		if ( 'session' === $parsed['kind'] ) {
			$expected = Access::session_token( $parsed['expires'], (string) $this->settings->get( 'gate_hash' ), (string) $this->settings->get( 'gate_secret' ) );

			return $parsed['expires'] > time() && '' !== (string) $this->settings->get( 'gate_secret' ) && hash_equals( $expected, $token ) ? 'session' : '';
		}

		$link = $this->links->from_token( $token );
		if ( null === $link ) {
			return '';
		}

		$this->links->touch( $link['id'], false );

		return 'link';
	}

	/**
	 * The gate cookie's name.
	 *
	 * @return string
	 */
	public function cookie_name(): string {
		$name = 'axle_staging_guard_gate_' . substr( md5( home_url() ), 0, 8 );

		/**
		 * Filters the name of the cookie that remembers a visitor at the gate.
		 *
		 * @param string $name Default axle_staging_guard_gate_ and eight characters from the site address.
		 */
		$name = (string) apply_filters( 'axle_staging_guard_gate_cookie_name', $name );

		return (string) preg_replace( '/[^A-Za-z0-9_]/', '', $name );
	}

	/**
	 * Hours a correct password keeps a visitor in.
	 *
	 * @return int
	 */
	public function session_hours(): int {
		/**
		 * Filters how many hours a correct password keeps a visitor in.
		 *
		 * @param int $hours Default 12. Between 1 and 720.
		 */
		return max( 1, min( 720, (int) apply_filters( 'axle_staging_guard_gate_session_hours', 12 ) ) );
	}

	/**
	 * Wrong passwords allowed before a lockout.
	 *
	 * @return int
	 */
	public function max_attempts(): int {
		/**
		 * Filters how many wrong passwords one IP address can try before it is locked out.
		 *
		 * @param int $attempts Default 5.
		 */
		return max( 1, (int) apply_filters( 'axle_staging_guard_gate_max_attempts', 5 ) );
	}

	/**
	 * Minutes a lockout lasts.
	 *
	 * @return int
	 */
	public function lockout_minutes(): int {
		/**
		 * Filters how many minutes an IP address stays locked out after too many wrong passwords.
		 *
		 * @param int $minutes Default 15.
		 */
		return max( 1, (int) apply_filters( 'axle_staging_guard_gate_lockout_minutes', 15 ) );
	}

	/**
	 * Seconds left on a lockout.
	 *
	 * @param string $ip The visitor's IP address.
	 * @return int Zero when the address is not locked out.
	 */
	public function locked_for( string $ip ): int {
		$state = get_transient( $this->fail_key( $ip ) );
		if ( ! is_array( $state ) || (int) ( $state['count'] ?? 0 ) < $this->max_attempts() ) {
			return 0;
		}

		return max( 0, (int) ( $state['until'] ?? 0 ) - time() );
	}

	/**
	 * Counts a wrong password.
	 *
	 * @param string $ip The visitor's IP address.
	 * @return int Wrong passwords counted so far.
	 */
	public function record_failure( string $ip ): int {
		$key   = $this->fail_key( $ip );
		$state = get_transient( $key );
		$count = is_array( $state ) ? (int) ( $state['count'] ?? 0 ) + 1 : 1;
		$ttl   = $this->lockout_minutes() * MINUTE_IN_SECONDS;

		set_transient(
			$key,
			array(
				'count' => $count,
				'until' => time() + $ttl,
			),
			$ttl
		);

		if ( $count === $this->max_attempts() ) {
			/**
			 * Fires when an IP address is locked out of the gate for too many wrong passwords.
			 *
			 * @param string $ip      The visitor's IP address.
			 * @param int    $minutes How long the lockout lasts.
			 */
			do_action( 'axle_staging_guard_gate_locked_out', $ip, $this->lockout_minutes() );
		}

		return $count;
	}

	/**
	 * Transient name for an address. The address itself is never stored.
	 *
	 * @param string $ip IP address.
	 * @return string
	 */
	private function fail_key( string $ip ): string {
		return self::FAILS . substr( hash_hmac( 'sha256', Access::lockout_block( $ip, $this->ipv6_block() ), (string) $this->settings->get( 'gate_secret' ) . wp_salt() ), 0, 32 );
	}

	/**
	 * How many leading bits of an IPv6 address count as one visitor for the lockout.
	 *
	 * @return int
	 */
	public function ipv6_block(): int {
		/**
		 * Filters how many leading bits of an IPv6 address count as one visitor
		 * for the lockout. A home or office connection gets a whole /64, so one
		 * person could otherwise try from a new address every time.
		 *
		 * @param int $bits Default 64. Between 32 and 128.
		 */
		return max( 32, min( 128, (int) apply_filters( 'axle_staging_guard_gate_ipv6_block', 64 ) ) );
	}

	/**
	 * Gates the front end. Runs first on `template_redirect`.
	 */
	public function guard_front_end(): void {
		if ( ! $this->is_active() ) {
			return;
		}

		$path = Access::request_path( Request::uri(), (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		// The field names of a page request: WordPress reads public query vars from both, and the gate compares nothing else.
		// A comment post (pre_comment_on_post) shows no page, so its fields do not count.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Names only, compared and never stored.
		$query = doing_action( 'template_redirect' ) ? array_merge( array_keys( (array) $_GET ), array_keys( (array) $_POST ) ) : array();
		$by    = $this->allowed_by( $path, $query );

		if ( '' !== $by ) {
			return;
		}

		$error = '';
		$ip    = $this->client_ip();
		$token = Request::text( self::LINK_PARAM );

		// The password form carries a nonce, checked in attempt(). A share link is a signed token: see Request.
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			$error = $this->attempt( $ip );
		}

		if ( '' === $error && '' !== $token ) {
			$link = $this->links->from_token( $token );
			if ( null !== $link ) {
				$this->links->touch( $link['id'], true );
				$this->set_cookie( $this->links->token( $link ), (int) $link['expires'] );

				/**
				 * Fires when someone gets in with a share link.
				 *
				 * @param array $link The link that was used.
				 */
				do_action( 'axle_staging_guard_gate_link_used', $link );

				$this->redirect_clean();
			}

			$error = 'link';
		}

		$locked = '' !== $ip ? $this->locked_for( $ip ) : 0;
		if ( $locked > 0 ) {
			$error = 'locked';
		}

		$context = array(
			'path'   => $path,
			'method' => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET',
			'error'  => $error,
		);

		/**
		 * Fires when the gate stops a front-end request.
		 *
		 * @param array $context path (relative to the site address, no query string), method and error (empty, password, expired, link or locked).
		 */
		do_action( 'axle_staging_guard_gate_denied', $context );

		$this->deny( $error, $locked );
	}

	/**
	 * Gates admin-ajax.php and admin-post.php for anyone the gate would stop. Runs first on `admin_init`.
	 *
	 * Signed-in people, share-link and password visitors, allowed IP addresses and
	 * allowed paths (add /wp-admin/admin-ajax.php or /wp-admin/admin-post.php to open one) pass.
	 */
	public function guard_ajax(): void {
		$ajax = wp_doing_ajax();

		if ( ! ( $ajax || $this->is_admin_post() ) || ! $this->is_active() ) {
			return;
		}

		$path = Access::request_path( Request::uri(), (string) wp_parse_url( home_url(), PHP_URL_PATH ) );

		if ( '' !== $this->allowed_by( $path ) ) {
			return;
		}

		do_action(
			'axle_staging_guard_gate_denied',
			array(
				'path'   => $path,
				'method' => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET',
				'error'  => $ajax ? 'ajax' : 'admin-post',
			)
		);

		wp_die( esc_html__( 'This is a staging site. Log in, or use a share link, to see it.', 'axle-staging-guard' ), '', array( 'response' => absint( $this->status() ) ) );
	}

	/**
	 * Whether this request runs through admin-post.php, which answers anonymous forms through admin_post_nopriv_*.
	 *
	 * @return bool
	 */
	private function is_admin_post(): bool {
		global $pagenow;

		return 'admin-post.php' === $pagenow;
	}

	/**
	 * Checks a submitted password: the nonce first, then the lockout, then the password.
	 *
	 * A POST without the gate form's nonce field is not a password attempt.
	 *
	 * @param string $ip The visitor's IP address.
	 * @return string An error code, or an empty string when nothing was tried (a successful try redirects).
	 */
	private function attempt( string $ip ): string {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return '';
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE ) ) {
			return 'expired';
		}

		// One try at a time per visitor, so parallel guesses cannot all read the same count.
		if ( '' !== $ip && ! $this->lock_attempts( $ip ) ) {
			return 'locked';
		}

		if ( '' !== $ip && $this->locked_for( $ip ) > 0 ) {
			$this->unlock_attempts( $ip );
			return 'locked';
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A password is compared as typed, as core does at login. It is only hashed and compared, never stored or shown.
		$password = isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : '';

		if ( $this->check_password( $password ) ) {
			if ( '' !== $ip ) {
				delete_transient( $this->fail_key( $ip ) );
			}

			$this->unlock_attempts( $ip );

			$expires = time() + $this->session_hours() * HOUR_IN_SECONDS;
			$this->set_cookie( Access::session_token( $expires, (string) $this->settings->get( 'gate_hash' ), $this->links->secret() ), $expires );

			/**
			 * Fires when a visitor gets in with the gate password.
			 *
			 * @param string $ip The visitor's IP address.
			 */
			do_action( 'axle_staging_guard_gate_unlocked', $ip );

			$this->redirect_clean();
		}

		if ( '' !== $ip ) {
			$this->record_failure( $ip );
			$this->unlock_attempts( $ip );
		}

		return 'password';
	}

	/**
	 * Takes the short lock that keeps one visitor's password tries in line.
	 *
	 * The row is inserted with INSERT IGNORE, so only one request can hold it. A lock older than a few seconds is a request that died, and is taken over.
	 *
	 * @param string $ip The visitor's IP address.
	 * @return bool False when the lock stayed busy, which counts as a lockout for that try.
	 */
	private function lock_attempts( string $ip ): bool {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
			return true;
		}

		$name = self::LOCK . substr( $this->fail_key( $ip ), strlen( self::FAILS ) );

		for ( $try = 0; $try < 20; $try++ ) {
			// A one-row insert on a name that is free, and a read of the one row. No cache can answer for them.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock must be taken by the database itself.
			$taken = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $name, (string) time() ) );

			if ( $taken > 0 ) {
				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same lock row, read without the cache.
			$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

			if ( $since > 0 && time() - $since > 10 ) {
				$this->unlock_attempts( $ip );
				continue;
			}

			usleep( 50000 );
		}

		return false;
	}

	/**
	 * Lets the next try for this visitor go.
	 *
	 * @param string $ip The visitor's IP address.
	 */
	private function unlock_attempts( string $ip ): void {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same lock row.
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK . substr( $this->fail_key( $ip ), strlen( self::FAILS ) ) ) );
	}

	/**
	 * Gates the REST API: a request needs a logged-in user (cookie with nonce, or an application password).
	 *
	 * @param mixed $result Earlier result of the filter.
	 * @return mixed
	 */
	public function guard_rest( $result ) {
		if ( ! $this->is_active() || is_wp_error( $result ) ) {
			return $result;
		}

		$route = Request::text( 'rest_route' );
		$route = '' !== $route ? '/' . rest_get_url_prefix() . '/' . ltrim( $route, '/' ) : '';
		$uri   = '' !== $route ? $route : Request::uri();
		$path  = Access::request_path( $uri, '' !== $route ? '' : (string) wp_parse_url( home_url(), PHP_URL_PATH ) );

		if ( '' !== $this->allowed_by( $path ) ) {
			return $result;
		}

		do_action(
			'axle_staging_guard_gate_denied',
			array(
				'path'   => $path,
				'method' => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET',
				'error'  => 'rest',
			)
		);

		return new \WP_Error(
			'axle_staging_guard_gate',
			__( 'This is a staging site. Log in, or use a share link, to see it.', 'axle-staging-guard' ),
			array( 'status' => $this->status() )
		);
	}

	/**
	 * The status code of the gate screen.
	 *
	 * @return int
	 */
	public function status(): int {
		/**
		 * Filters the HTTP status code of the gate screen.
		 *
		 * @param int $status Default 401. Between 400 and 599.
		 */
		return max( 400, min( 599, (int) apply_filters( 'axle_staging_guard_gate_status', 401 ) ) );
	}

	/**
	 * Sends the gate screen and stops.
	 *
	 * @param string $error   Error code for the message, or an empty string.
	 * @param int    $seconds Seconds left on a lockout.
	 */
	private function deny( string $error, int $seconds ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant caching plugins read.
		}

		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		if ( 'locked' === $error ) {
			header( 'Retry-After: ' . max( 1, $seconds ) );
		}
		$status = 'locked' === $error ? 429 : $this->status();

		// The shared guest page sends core's no-cache headers. Older WordPress versions leave out no-store, so add it here.
		add_filter(
			'nocache_headers',
			static function ( array $headers ): array {
				$headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0, private';

				return $headers;
			}
		);

		Screen::render( $error, $seconds, wp_create_nonce( self::NONCE ), $status );
		exit;
	}

	/**
	 * Sets the gate cookie.
	 *
	 * @param string $value   Token.
	 * @param int    $expires Unix time it expires.
	 */
	private function set_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}

		setcookie( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie -- Not available on VIP: the gate is for staging copies.
			$this->cookie_name(),
			$value,
			array(
				'expires'  => $expires,
				'path'     => defined( 'COOKIEPATH' ) ? COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Sends the visitor to the page they asked for, without the link token, and stops.
	 */
	private function redirect_clean(): void {
		$uri   = Request::uri();
		$path  = Access::request_path( $uri, (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );

		// Keep a trailing slash, which request_path() drops, so pretty permalinks do not take a second redirect.
		if ( '/' !== $path && '/' === substr( (string) strtok( $uri, '?#' ), -1 ) ) {
			$path .= '/';
		}
		parse_str( $query, $args );
		unset( $args[ self::LINK_PARAM ] );

		$target = add_query_arg( array_map( 'strval', array_filter( $args, 'is_scalar' ) ), home_url( $path ) );

		nocache_headers();
		wp_safe_redirect( $target, 303 );
		exit;
	}
}
