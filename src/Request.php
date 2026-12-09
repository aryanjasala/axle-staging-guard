<?php
/**
 * Request values that change no data.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Reads query arguments that only choose what a screen shows (the tab, the
 * filters, which notice to print after our own redirect) or that the gate
 * only compares (the REST route, a share link token). They never change a
 * setting, so they carry no nonce. A share link token is itself a signed,
 * expiring credential: it is sent to people outside wp-admin for up to 30
 * days, where a nonce could not work.
 *
 * Every handler that changes data checks its own nonce first, then the
 * capability, and does not use this.
 */
final class Request {

	/**
	 * A query argument as plain text, unslashed and sanitized.
	 *
	 * @param string $key Argument name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * A query argument as a key: lowercase letters, digits, dashes and underscores.
	 *
	 * @param string $key Argument name.
	 * @return string
	 */
	public static function key( string $key ): string {
		return sanitize_key( self::text( $key ) );
	}

	/**
	 * The address of this request, relative to the server root, for the gate
	 * to compare with the open paths and to send a visitor back to.
	 *
	 * @return string A slash when it is unknown.
	 */
	public static function uri(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

		return '' !== $uri ? $uri : '/';
	}
}
