<?php
/**
 * The plugins that have a test mode Staging Guard can switch.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\TestMode;

defined( 'ABSPATH' ) || exit;

/**
 * Knows where each supported plugin keeps its test-mode switch.
 *
 * An adapter is plain data: one or more changes, each naming an option, the
 * path to one value inside it, and the value that means test mode. Only that
 * one value is read and written. Keys, secrets and every other setting in the
 * option are never read into the recipe, never copied and never touched.
 *
 * An adapter can also say how to read the mode the plugin itself uses
 * (`mode`), when that is not simply the value written, and how to keep the
 * plugin off a copy when it cannot be switched (`hold`): its payment gateways
 * leave the checkout and calls to its live API are blocked.
 */
final class Adapters {

	/**
	 * Where PayPal Payments keeps its PayPal connection: its settings screen since 3.0, and the only one from 4.0.
	 */
	public const PAYPAL_CONNECTION = 'woocommerce-ppcp-data-common';

	/**
	 * PayPal Payments' settings before 3.0, and under its old settings screen in 3.x. 4.x only reads it to migrate it.
	 */
	public const PAYPAL_LEGACY = 'woocommerce-ppcp-settings';

	/**
	 * The modes an adapter can report: test, live, or missing when the plugin is not set up here.
	 */
	public const MODES = array( 'test', 'live', 'missing' );

	/**
	 * The built-in adapters.
	 *
	 * @return array<string, array{label: string, note: string, capability: string, changes: array<int, array{option: string, path: string[], test: mixed}>, mode?: callable, hold?: array{gateways: string[], hosts: string[], note: string}}>
	 */
	public static function builtin(): array {
		$paypal_legacy = self::paypal_uses_legacy_settings();

		return array(
			'woopayments'            => array(
				'label'      => __( 'WooPayments', 'axle-staging-guard' ),
				'note'       => __( 'Turns on test mode, so the gateway uses its test account.', 'axle-staging-guard' ),
				'capability' => 'manage_woocommerce',
				'changes'    => array(
					array(
						'option' => 'woocommerce_woocommerce_payments_settings',
						'path'   => array( 'test_mode' ),
						'test'   => 'yes',
					),
				),
			),
			'stripe-for-woocommerce' => array(
				'label'      => __( 'Stripe for WooCommerce', 'axle-staging-guard' ),
				'note'       => __( 'Turns on test mode, so the gateway uses its test keys.', 'axle-staging-guard' ),
				'capability' => 'manage_woocommerce',
				'changes'    => array(
					array(
						'option' => 'woocommerce_stripe_settings',
						'path'   => array( 'testmode' ),
						'test'   => 'yes',
					),
				),
			),
			'paypal-payments'        => array(
				'label'      => __( 'PayPal Payments', 'axle-staging-guard' ),
				'note'       => $paypal_legacy
					? __( 'Turns on sandbox mode.', 'axle-staging-guard' )
					: __( 'PayPal Payments 4 uses the sandbox only when a sandbox account is connected. While the live account is connected, a copy takes PayPal off the checkout and blocks calls to PayPal\'s live API instead.', 'axle-staging-guard' ),
				'capability' => 'manage_woocommerce',
				// Since its new settings screen the sandbox is a separate PayPal connection, so there is no one value to switch.
				'changes'    => $paypal_legacy
					? array(
						array(
							'option' => self::PAYPAL_LEGACY,
							'path'   => array( 'sandbox_on' ),
							'test'   => true,
						),
					)
					: array(),
				'mode'       => array( self::class, 'paypal_mode' ),
				'hold'       => array(
					'gateways' => array( 'ppcp-' ),
					'hosts'    => array( 'api-m.paypal.com', 'api.paypal.com' ),
					'note'     => __( 'The live PayPal account is connected, so PayPal is off the checkout and its live API is blocked. To test PayPal here, connect a sandbox account in PayPal Payments on this copy.', 'axle-staging-guard' ),
				),
			),
			'gravityforms-stripe'    => array(
				'label'      => __( 'Gravity Forms Stripe Add-On', 'axle-staging-guard' ),
				'note'       => __( 'Switches the API mode to test.', 'axle-staging-guard' ),
				'capability' => 'gravityforms_edit_settings',
				'changes'    => array(
					array(
						'option' => 'gravityformsaddon_gravityformsstripe_settings',
						'path'   => array( 'api_mode' ),
						'test'   => 'test',
					),
				),
			),
			'wp-mail-smtp'           => array(
				'label'      => __( 'WP Mail SMTP', 'axle-staging-guard' ),
				'note'       => __( 'Turns on "Do Not Send", so the plugin sends no email at all.', 'axle-staging-guard' ),
				'capability' => 'manage_options',
				'changes'    => array(
					array(
						'option' => 'wp_mail_smtp',
						'path'   => array( 'general', 'do_not_send' ),
						'test'   => true,
					),
				),
				'mode'       => array( self::class, 'wp_mail_smtp_mode' ),
				// Test mode here means no email at all, which on the live site reads differently from a payment test mode.
				'kind'       => 'mail',
			),
		);
	}

	/**
	 * Every adapter, after the filter, with bad entries dropped.
	 *
	 * @return array<string, array{label: string, note: string, capability: string, changes: array<int, array{option: string, path: string[], test: mixed}>, mode?: callable, hold?: array{gateways: string[], hosts: string[], note: string}}>
	 */
	public static function all(): array {
		/**
		 * Filters the plugins whose test mode Staging Guard can switch on a copy.
		 *
		 * Add your own: id => array( 'label' => string, 'note' => string, 'capability' => string, 'changes' => array of
		 * array( 'option' => string, 'path' => string[], 'test' => value that means test mode ) ).
		 * The path leads to one value inside the option. Remove an id to take a plugin out.
		 *
		 * Optional: 'mode' => a callable that returns what the plugin itself uses now, test, live or missing
		 * (default: the values in 'changes'), and 'hold' => array( 'gateways' => gateway id prefixes,
		 * 'hosts' => live API hosts, 'note' => string ), used on a copy while the plugin cannot be put in test mode,
		 * and 'kind' => 'mail' for a mail plugin whose test mode sends nothing (default 'payment').
		 *
		 * @param array $adapters Adapter id => definition.
		 */
		$adapters = (array) apply_filters( 'axle_staging_guard_test_mode_adapters', self::builtin() );
		$clean    = array();

		foreach ( $adapters as $id => $adapter ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $adapter ) ) {
				continue;
			}

			$changes = array();
			foreach ( (array) ( $adapter['changes'] ?? array() ) as $change ) {
				if ( ! is_array( $change ) || empty( $change['option'] ) || ! array_key_exists( 'test', $change ) ) {
					continue;
				}
				$changes[] = array(
					'option' => (string) $change['option'],
					'path'   => array_values( array_map( 'strval', (array) ( $change['path'] ?? array() ) ) ),
					'test'   => $change['test'],
				);
			}
			$mode = $adapter['mode'] ?? null;

			// Nothing to write and no way to read the mode: nothing to work with.
			if ( ! $changes && ! is_callable( $mode ) ) {
				continue;
			}

			$clean[ $id ] = array(
				'label'      => (string) ( $adapter['label'] ?? $id ),
				'note'       => (string) ( $adapter['note'] ?? '' ),
				'capability' => (string) ( $adapter['capability'] ?? 'manage_options' ),
				'changes'    => $changes,
				'kind'       => 'mail' === ( $adapter['kind'] ?? '' ) ? 'mail' : 'payment',
			);
			if ( is_callable( $mode ) ) {
				$clean[ $id ]['mode'] = $mode;
			}

			$hold = isset( $adapter['hold'] ) && is_array( $adapter['hold'] ) ? $adapter['hold'] : array();
			$hold = array(
				'gateways' => array_values( array_filter( array_map( 'strval', (array) ( $hold['gateways'] ?? array() ) ) ) ),
				'hosts'    => array_values( array_filter( array_map( 'strtolower', array_map( 'strval', (array) ( $hold['hosts'] ?? array() ) ) ) ) ),
				'note'     => (string) ( $hold['note'] ?? '' ),
			);
			if ( $hold['gateways'] || $hold['hosts'] ) {
				$clean[ $id ]['hold'] = $hold;
			}
		}

		return $clean;
	}

	/**
	 * One adapter.
	 *
	 * @param string $id Adapter id.
	 * @return array|null
	 */
	public static function get( string $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/**
	 * What the plugin itself uses right now: test, live, or missing when it is not set up here.
	 *
	 * This is the read-back after a switch. A value that was written but that
	 * the plugin does not use (a constant in wp-config.php, another option, a
	 * write that did not take) reads as live, never as test.
	 *
	 * @param array $adapter Adapter definition.
	 * @return string
	 */
	public static function mode( array $adapter ): string {
		if ( isset( $adapter['mode'] ) && is_callable( $adapter['mode'] ) ) {
			$mode = call_user_func( $adapter['mode'] );

			// An answer that is not one of the three never counts as test mode.
			return in_array( $mode, self::MODES, true ) ? $mode : 'live';
		}

		if ( empty( $adapter['changes'] ) ) {
			return 'missing';
		}

		foreach ( $adapter['changes'] as $change ) {
			if ( false === get_option( $change['option'] ) ) {
				return 'missing';
			}
		}

		foreach ( $adapter['changes'] as $change ) {
			$found = false;
			$value = self::read( get_option( $change['option'] ), $change['path'], $found );
			if ( ! $found || ! self::same( $value, $change['test'] ) ) {
				return 'live';
			}
		}

		return 'test';
	}

	/**
	 * Whether the plugin is set up on this site.
	 *
	 * Nothing to switch means nothing to tick.
	 *
	 * @param array $adapter Adapter definition.
	 * @return bool
	 */
	public static function is_present( array $adapter ): bool {
		return 'missing' !== self::mode( $adapter );
	}

	/**
	 * Whether the plugin itself is in test mode now.
	 *
	 * @param array $adapter Adapter definition.
	 * @return bool
	 */
	public static function is_test( array $adapter ): bool {
		return 'test' === self::mode( $adapter );
	}

	/**
	 * Whether PayPal Payments reads its mode from its pre-4.0 settings: before 3.0, or 3.x under its old settings screen.
	 *
	 * @return bool
	 */
	public static function paypal_uses_legacy_settings(): bool {
		$module = 'WooCommerce\\PayPalCommerce\\Settings\\SettingsModule';

		if ( class_exists( $module ) ) {
			// 3.x asks this to choose its settings screen. 4.x has only the new one and no such method.
			$old_screen = array( $module, 'should_use_the_old_ui' );

			return is_callable( $old_screen ) && (bool) call_user_func( $old_screen );
		}

		// PayPal Payments is not loaded, or is older than 3.0: go by what it saved.
		return false === get_option( self::PAYPAL_CONNECTION ) && false !== get_option( self::PAYPAL_LEGACY );
	}

	/**
	 * The mode PayPal Payments uses.
	 *
	 * From its new settings screen on, the API host follows the connected
	 * account (`sandbox_merchant`), not a switch. Under the old screen it
	 * followed `sandbox_on`.
	 *
	 * @return string test, live or missing.
	 */
	public static function paypal_mode(): string {
		if ( self::paypal_uses_legacy_settings() ) {
			$legacy = get_option( self::PAYPAL_LEGACY );

			if ( ! is_array( $legacy ) ) {
				return 'missing';
			}

			return ! empty( $legacy['sandbox_on'] ) ? 'test' : 'live';
		}

		$connection = get_option( self::PAYPAL_CONNECTION );

		// No PayPal account connected: PayPal Payments cannot take a payment here.
		if ( ! is_array( $connection ) || empty( $connection['merchant_id'] ) || empty( $connection['client_id'] ) ) {
			return 'missing';
		}

		return ! empty( $connection['sandbox_merchant'] ) ? 'test' : 'live';
	}

	/**
	 * Whether WP Mail SMTP sends nothing.
	 *
	 * Constants in wp-config.php can fix "Do Not Send" (WPMS_ON with WPMS_DO_NOT_SEND),
	 * and then the saved value does nothing, so the plugin is asked.
	 *
	 * @return string test, live or missing.
	 */
	public static function wp_mail_smtp_mode(): string {
		$options = get_option( 'wp_mail_smtp' );

		if ( false === $options ) {
			return 'missing';
		}

		$class = 'WPMailSMTP\\Options';
		if ( class_exists( $class ) && is_callable( array( $class, 'init' ) ) ) {
			$plugin = call_user_func( array( $class, 'init' ) );
			if ( is_object( $plugin ) && method_exists( $plugin, 'is_const_defined' ) && method_exists( $plugin, 'get' ) && $plugin->is_const_defined( 'general', 'do_not_send' ) ) {
				return self::same( $plugin->get( 'general', 'do_not_send' ), true ) ? 'test' : 'live';
			}
		}

		$found = false;
		$value = self::read( $options, array( 'general', 'do_not_send' ), $found );

		return $found && self::same( $value, true ) ? 'test' : 'live';
	}

	/**
	 * Whether the current user may see and change an adapter.
	 *
	 * Per plugin, not only for this one: whoever manages the gateway decides about it.
	 *
	 * @param string $id      Adapter id.
	 * @param array  $adapter Adapter definition.
	 * @return bool
	 */
	public static function user_can( string $id, array $adapter ): bool {
		/**
		 * Filters the capability needed to tick, untick and undo one test-mode item.
		 *
		 * The person also needs the Staging Guard capability.
		 *
		 * @param string $capability Default from the adapter: manage_woocommerce for the WooCommerce gateways.
		 * @param string $id         Adapter id.
		 */
		$capability = (string) apply_filters( 'axle_staging_guard_test_mode_capability', $adapter['capability'], $id );

		return '' === $capability || current_user_can( $capability );
	}

	/**
	 * Reads one value out of an option.
	 *
	 * @param mixed    $option The option value.
	 * @param string[] $path   Keys to follow.
	 * @param bool     $found  Set to whether the value exists.
	 * @return mixed
	 */
	public static function read( $option, array $path, bool &$found ) {
		$found = true;
		$value = $option;

		foreach ( $path as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				$found = false;

				return null;
			}
			$value = $value[ $key ];
		}

		return $value;
	}

	/**
	 * Returns the option with one value set. Everything else in it stays as it was.
	 *
	 * @param mixed    $option The option value.
	 * @param string[] $path   Keys to follow.
	 * @param mixed    $value  The new value.
	 * @return mixed
	 */
	public static function write( $option, array $path, $value ) {
		if ( ! $path ) {
			return $value;
		}

		$key  = array_shift( $path );
		$base = is_array( $option ) ? $option : array();

		$base[ $key ] = self::write( $base[ $key ] ?? null, $path, $value );

		return $base;
	}

	/**
	 * Returns the option with one value removed.
	 *
	 * @param mixed    $option The option value.
	 * @param string[] $path   Keys to follow.
	 * @return mixed
	 */
	public static function remove( $option, array $path ) {
		if ( ! $path || ! is_array( $option ) ) {
			return $option;
		}

		$key = array_shift( $path );
		if ( ! array_key_exists( $key, $option ) ) {
			return $option;
		}

		if ( ! $path ) {
			unset( $option[ $key ] );
		} else {
			$option[ $key ] = self::remove( $option[ $key ], $path );
		}

		return $option;
	}

	/**
	 * Compares two settings values the way plugins do: "yes", true and 1 are the same switch.
	 *
	 * @param mixed $a One value.
	 * @param mixed $b Another.
	 * @return bool
	 */
	public static function same( $a, $b ): bool {
		$truthy = static function ( $v ): ?bool {
			if ( is_bool( $v ) ) {
				return $v;
			}
			if ( in_array( $v, array( 'yes', '1', 1 ), true ) ) {
				return true;
			}
			if ( in_array( $v, array( 'no', '0', 0, '' ), true ) ) {
				return false;
			}

			return null;
		};
		$x      = $truthy( $a );
		$y      = $truthy( $b );

		return null !== $x && null !== $y ? $x === $y : $a === $b;
	}
}
