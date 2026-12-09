<?php
/**
 * Saved options shaped like PayPal Payments' own, for the test-mode tests.
 *
 * 4.x keeps its PayPal connection in `woocommerce-ppcp-data-common`, with the
 * keys of GeneralSettings::get_defaults() (modules/ppcp-settings/src/Data/GeneralSettings.php, 4.2.3).
 * `sandbox_merchant` comes from the connected account. `use_sandbox` is only
 * the state of a toggle on its settings screen.
 * Sites that came from 3.x still have `woocommerce-ppcp-settings`, which 4.x
 * only reads to migrate it. 3.x under its old settings screen chose the API
 * host from `sandbox_on` in that option.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit\Fixtures;

final class PayPalPayments {

	public const CONNECTION = 'woocommerce-ppcp-data-common';

	public const LEGACY = 'woocommerce-ppcp-settings';

	/**
	 * `woocommerce-ppcp-data-common` with an account connected.
	 *
	 * @param bool $sandbox Whether the connected account is a sandbox account.
	 * @return array
	 */
	public static function connection( bool $sandbox = false ): array {
		return array(
			'use_sandbox'           => $sandbox,
			'use_manual_connection' => false,
			'is_send_only_country'  => false,
			'merchant_connected'    => true,
			'sandbox_merchant'      => $sandbox,
			'merchant_id'           => $sandbox ? 'SANDBOXMERCHANT1' : 'LIVEMERCHANT123',
			'merchant_email'        => 'shop@example.com',
			'merchant_country'      => 'US',
			'client_id'             => $sandbox ? 'sandbox-client-id' : 'live-client-id-keep-me',
			'client_secret'         => $sandbox ? 'sandbox-secret' : 'live-secret-keep-me',
			'seller_type'           => 'business',
			'wc_installation_path'  => 'direct',
		);
	}

	/**
	 * `woocommerce-ppcp-data-common` on a site where PayPal Payments is installed and nobody connected an account.
	 *
	 * @return array
	 */
	public static function not_connected(): array {
		return array(
			'use_sandbox'           => false,
			'use_manual_connection' => false,
			'is_send_only_country'  => false,
			'merchant_connected'    => false,
			'sandbox_merchant'      => false,
			'merchant_id'           => '',
			'merchant_email'        => '',
			'merchant_country'      => '',
			'client_id'             => '',
			'client_secret'         => '',
			'seller_type'           => 'unknown',
			'wc_installation_path'  => '',
		);
	}

	/**
	 * `woocommerce-ppcp-settings` as 3.x saved it for a live account.
	 *
	 * @return array
	 */
	public static function legacy(): array {
		return array(
			'enabled'                  => true,
			'sandbox_on'               => false,
			'client_id'                => 'live-client-id-keep-me',
			'client_secret'            => 'live-secret-keep-me',
			'merchant_id'              => 'LIVEMERCHANT123',
			'merchant_email'           => 'shop@example.com',
			'client_id_production'     => 'live-client-id-keep-me',
			'client_secret_production' => 'live-secret-keep-me',
			'merchant_id_production'   => 'LIVEMERCHANT123',
			'client_id_sandbox'        => '',
			'client_secret_sandbox'    => '',
			'merchant_id_sandbox'      => '',
			'intent'                   => 'capture',
		);
	}

	/**
	 * A 4.x site upgraded from 3.x: the migrated connection plus the 3.x option left behind.
	 *
	 * @param bool $sandbox Whether the connected account is a sandbox account.
	 * @return array<string, mixed> Option name => value.
	 */
	public static function upgraded_site( bool $sandbox = false ): array {
		return array(
			self::CONNECTION                                => self::connection( $sandbox ),
			self::LEGACY                                    => self::legacy(),
			'woocommerce_ppcp-settings-migration-is-done'   => true,
			'woocommerce_ppcp-settings-should-use-old-ui'   => 'no',
		);
	}
}
