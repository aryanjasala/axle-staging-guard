<?php
/**
 * Tests that a stopped email keeps its subject when nobody is signed in.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Mail\Log;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Functions;

final class Round8MailSubjectTest extends TestCase {

	public function test_the_subject_survives_the_filter_core_puts_on_titles(): void {
		$saved = array();
		Functions\when( 'wp_slash' )->alias( 'addslashes' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		// As core does under cron: the title is filtered as HTML, meta is only unslashed.
		Functions\when( 'wp_insert_post' )->alias(
			static function ( array $post ) use ( &$saved ) {
				$saved = array(
					'title' => str_replace( '&', '&amp;', strip_tags( stripslashes( $post['post_title'] ) ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
					'meta'  => array_map( 'stripslashes', $post['meta_input'] ),
				);
				return 1;
			}
		);
		Functions\when( 'get_posts' )->alias(
			static function () use ( &$saved ) {
				$post                = new \WP_Post( (object) array() );
				$post->ID            = 1;
				$post->post_title    = $saved['title'];
				$post->post_date_gmt = '2026-12-23 10:00:00';
				return array( $post );
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( &$saved ) {
				return $saved['meta'][ $key ] ?? '';
			}
		);

		$subject = '[Tom & Jerry] New comment from <jo>';
		$log     = new Log( new Settings() );
		$log->add(
			array(
				'to'      => 'a@example.com',
				'subject' => $subject,
			)
		);

		$this->assertSame( $subject, $log->all()[0]['subject'] );
	}
}
