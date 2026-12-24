<?php
/**
 * Network Admin > Settings > Staging Guard: the sites guarded by their address.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Admin;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Request;
use AryanX\Axle\StagingGuard\Service;
use AryanX\Axle\StagingGuard\Settings;
use const AryanX\Axle\StagingGuard\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the sites of a network whose guards are on because of their address,
 * a hundred sites at a time. Each site decides for itself.
 */
final class NetworkSites implements Service {

	public const SLUG = 'axle-staging-guard-sites';

	private const PER_PAGE = 100;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the screen.
	 *
	 * @param Settings $settings Saved settings, read again on each site.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Adds the network menu entry.
	 */
	public function register(): void {
		add_action( 'network_admin_menu', array( $this, 'add_page' ) );
	}

	/**
	 * Registers the screen under Settings in Network Admin.
	 */
	public function add_page(): void {
		$hook = add_submenu_page(
			'settings.php',
			__( 'Axle Staging Guard', 'axle-staging-guard' ),
			__( 'Staging Guard', 'axle-staging-guard' ),
			SettingsPage::capability(),
			self::SLUG,
			array( $this, 'render' )
		);

		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( AxleUi::class, 'enqueue' ) );
		}
	}

	/**
	 * Sites guarded by their address, among one page of the network's sites.
	 *
	 * @param int $page Page, from 1.
	 * @return array<int, array{id: int, address: string, label: string, why: string}>
	 */
	public function guarded( int $page ): array {
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => self::PER_PAGE,
				'offset' => ( max( 1, $page ) - 1 ) * self::PER_PAGE,
			)
		);
		$found = array();

		$plugin  = plugin_basename( PLUGIN_FILE );
		$network = array_key_exists( $plugin, (array) get_site_option( 'active_sitewide_plugins', array() ) );

		foreach ( $sites as $site ) {
			switch_to_blog( (int) $site );
			$environment = new Environment( $this->settings );
			if ( ( $network || in_array( $plugin, (array) get_option( 'active_plugins', array() ), true ) ) && 'address' === $environment->source() ) {
				$found[] = array(
					'id'      => (int) $site,
					'address' => $environment->address(),
					'label'   => $environment->label(),
					'why'     => $environment->explain(),
				);
			}
			restore_current_blog();
		}

		return $found;
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		$page  = max( 1, (int) Request::text( 'paged' ) );
		$pages = (int) ceil( get_sites( array( 'count' => true ) ) / self::PER_PAGE );
		$sites = $this->guarded( $page );
		?>
		<div class="wrap axle-ui">
			<h1><?php esc_html_e( 'Staging Guard', 'axle-staging-guard' ); ?></h1>
			<p class="axle-intro"><?php esc_html_e( 'Sites of this network that are guarded because of their address. A site is listed once it has had a visit since the plugin was installed or updated.', 'axle-staging-guard' ); ?></p>
			<?php if ( ! $sites ) : ?>
				<div class="axle-empty"><p><?php esc_html_e( 'No site here is guarded because of its address.', 'axle-staging-guard' ); ?></p></div>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Site', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Treated as', 'axle-staging-guard' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Why', 'axle-staging-guard' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $sites as $site ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( get_admin_url( $site['id'], 'tools.php?page=' . SettingsPage::SLUG ) ); ?>"><?php echo esc_html( $site['address'] ); ?></a></td>
								<td><?php echo esc_html( $site['label'] ); ?></td>
								<td><?php echo esc_html( $site['why'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php if ( $pages > 1 ) : ?>
				<p>
					<?php
					echo wp_kses_post(
						(string) paginate_links(
							array(
								'base'    => add_query_arg( 'paged', '%#%' ),
								'format'  => '',
								'current' => $page,
								'total'   => $pages,
							)
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php AxleUi::footer(); ?>
		</div>
		<?php
	}
}
