<?php
/**
 * A stand-in for WP Mail SMTP's Options class: the parts Staging Guard reads.
 *
 * WP Mail SMTP lets wp-config.php fix a setting (WPMS_ON plus a WPMS_* constant).
 * Its get() then returns the constant, whatever is saved.
 *
 * @package AryanX\Axle\StagingGuard
 */

// phpcs:ignoreFile

namespace WPMailSMTP;

class Options {

	/**
	 * Settings fixed in wp-config.php: "group.key" => value.
	 *
	 * @var array<string, mixed>
	 */
	public static $constants = array();

	public static function init(): self {
		return new self();
	}

	public function is_const_defined( $group, $key ): bool {
		return array_key_exists( $group . '.' . $key, self::$constants );
	}

	public function get( $group, $key ) {
		return self::$constants[ $group . '.' . $key ] ?? null;
	}
}
