<?php
/**
 * Tests for reading an address.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\AddressRules;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class AddressRulesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	/**
	 * @return array<string, array{0: string, 1: string|null}> Address and "strength type", or null for no match.
	 */
	public function addresses(): array {
		$cases = array(
			// Sure, local.
			'http://localhost'                       => 'sure local',
			'http://localhost:8080/shop'             => 'sure local',
			'http://LOCALHOST.'                      => 'sure local',
			'http://shop.localhost'                  => 'sure local',
			'https://shop.test'                      => 'sure local',
			'https://SHOP.Test.'                     => 'sure local',
			'http://shop.local:10004'                => 'sure local',
			'https://shop.example'                   => 'sure local',
			'https://shop.invalid'                   => 'sure local',
			'https://shop.ddev.site'                 => 'sure local',
			'https://shop.lndo.site'                 => 'sure local',
			'http://127.0.0.1:8881'                  => 'sure local',
			'http://[::1]/'                          => 'sure local',
			'http://10.0.20.14'                      => 'sure local',
			'http://172.20.1.2'                      => 'sure local',
			'http://192.168.1.10/wp'                 => 'sure local',
			'http://[fd12:3456::1]'                  => 'sure local',
			// Sure, a host's domain for sites that are not live.
			'https://shop.kinsta.cloud'              => 'sure staging',
			'https://stg-shop-staging.kinsta.cloud'  => 'sure staging',
			'https://shop.wpengine.com'              => 'sure staging',
			'https://shop.wpenginepowered.com'       => 'sure staging',
			'https://wordpress-1-2.cloudwaysapps.com' => 'sure staging',
			'https://shop.sg-host.com'               => 'sure staging',
			'https://shop.instawp.xyz'               => 'maybe staging',
			'https://dev-shop.pantheonsite.io'       => 'sure staging',
			'https://test-shop.pantheonsite.io'      => 'sure staging',
			// Maybe.
			'https://staging.shop.com'               => 'maybe staging',
			'https://stage.shop.com'                 => 'maybe staging',
			'https://stg.shop.com'                   => 'maybe staging',
			'https://dev.shop.com'                   => 'maybe staging',
			'https://test.shop.com'                  => 'maybe staging',
			'https://uat.shop.com'                   => 'maybe staging',
			'https://preprod.shop.com'               => 'maybe staging',
			'https://shop-staging.agency.com'        => 'maybe staging',
			'https://shop-dev.agency.com'            => 'maybe staging',
			'https://www.shop.com/staging'           => 'maybe staging',
			'https://www.shop.com/dev/'              => 'maybe staging',
			// Near misses and live sites.
			'https://shop.com'                       => null,
			'https://www.testkitchen.com'            => null,
			'https://devon.co.uk'                    => null,
			'https://stagecoach.com'                 => null,
			'https://protest.org'                    => null,
			'https://shop.dev'                       => null,
			'https://shop.stage'                     => null,
			'https://localhost.com'                  => null,
			'https://my-local.com'                   => null,
			'https://shop.example.com'               => null,
			'https://shop.com/development'           => null,
			'https://shop.com/stagingarea'           => null,
			'https://shop.com/blog/staging'          => null,
			'https://kinsta.cloud.shop.com'          => null,
			'https://notkinsta.cloud'                => null,
			'https://shop.flywheelstaging.com'       => null,
			'https://shop.wordpress.com'             => null,
			'https://shop.wpcomstaging.com'          => null,
			'https://live-shop.pantheonsite.io'      => null,
			'http://8.8.8.8'                         => null,
			'http://172.32.0.1'                      => null,
			'https://xn--bcher-kva.de'               => null,
			''                                       => null,
			'http://'                                => null,
		);

		$set = array();
		foreach ( $cases as $address => $expected ) {
			$set[ '' === $address ? '(empty)' : $address ] = array( $address, $expected );
		}

		return $set;
	}

	/**
	 * @dataProvider addresses
	 */
	public function test_reads_an_address( string $address, ?string $expected ): void {
		$match = AddressRules::match( $address );

		$this->assertSame( $expected, $match ? $match['strength'] . ' ' . $match['type'] : null );
	}

	public function test_the_match_names_its_rule(): void {
		$this->assertSame( '*.kinsta.cloud', AddressRules::match( 'https://shop.kinsta.cloud' )['rule'] );
		$this->assertSame( 'label:staging', AddressRules::match( 'https://staging.shop.com' )['rule'] );
	}

	public function test_patterns_can_be_added(): void {
		Filters\expectApplied( 'axle_staging_guard_address_patterns' )->andReturnUsing(
			static function ( array $patterns ): array {
				$patterns[] = array(
					'type'     => 'development',
					'strength' => 'sure',
					'match'    => '*.agency.work',
				);
				$patterns[] = 'nonsense';
				return $patterns;
			}
		);

		$this->assertSame( 'development', AddressRules::match( 'https://shop.agency.work' )['type'] );
	}

	public function test_a_filtered_match_can_never_say_production_or_be_sure_by_accident(): void {
		Filters\expectApplied( 'axle_staging_guard_address_match' )->andReturn(
			array(
				'type'     => 'production',
				'rule'     => 'mine',
				'strength' => 'certainly',
			)
		);

		$this->assertSame(
			array(
				'type'     => 'staging',
				'rule'     => 'mine',
				'strength' => 'maybe',
			),
			AddressRules::match( 'https://shop.com' )
		);
	}
}
