<?php
/**
 * Stands in for WP-CLI: records warnings and messages, and error() stops the command.
 *
 * @package AryanX\Axle\StagingGuard
 */

// phpcs:ignoreFile -- Stands in for WP-CLI's own class.

if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		public static array $warnings = array();
		public static array $lines    = array();

		public static function warning( $message ) {
			self::$warnings[] = $message;
		}

		public static function log( $message ) {
			self::$lines[] = $message;
		}

		public static function success( $message ) {
			self::$lines[] = 'Success: ' . $message;
		}

		public static function error( $message ) {
			throw new \RuntimeException( (string) $message );
		}
	}
}
