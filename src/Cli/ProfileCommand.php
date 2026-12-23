<?php
/**
 * WP-CLI: a copy's own settings, kept across a refresh from live.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Cli;

use AryanX\Axle\StagingGuard\Profile\Profile;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps and restores a copy's own settings: the gate, its share links, the allowed hosts and the held tasks.
 */
final class ProfileCommand {

	/**
	 * The profile.
	 *
	 * @var Profile
	 */
	private Profile $profile;

	/**
	 * Sets up the command.
	 *
	 * @param Profile $profile The profile.
	 */
	public function __construct( Profile $profile ) {
		$this->profile = $profile;
	}

	/**
	 * Shows whether a profile is kept and what the last restore changed.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function status( array $args, array $assoc_args ): void {
		$status = $this->profile->status();
		$row    = array(
			'on'       => $status['on'] ? 'yes' : 'no',
			'file'     => $status['file'] ? 'yes' : 'no',
			'saved_at' => $status['at'] ? gmdate( 'Y-m-d H:i:s', $status['at'] ) : '',
			'restored' => implode( ', ', $status['restored'] ),
			'undo'     => $status['undo'] ? 'yes' : 'no',
			'missing'  => $status['missing'],
		);

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $row ) );
			return;
		}

		foreach ( $row as $key => $value ) {
			\WP_CLI::line( $key . ': ' . $value );
		}
	}

	/**
	 * Writes this copy's profile now.
	 */
	public function save(): void {
		$this->require_copy();

		if ( ! $this->profile->save() ) {
			\WP_CLI::error( 'The profile could not be written. Check that the uploads folder is writable.' );
		}

		\WP_CLI::success( 'The profile is saved.' );
	}

	/**
	 * Merges the saved profile into the settings now. Undo brings back what it replaced.
	 */
	public function restore(): void {
		$this->require_copy();

		if ( ! $this->profile->status()['file'] ) {
			\WP_CLI::error( 'There is no saved profile for this copy.' );
		}

		\WP_CLI::success( $this->profile->apply() ? 'The settings are restored. Run "profile undo" to put back what they replaced.' : 'Nothing to restore: the settings already match the profile.' );
	}

	/**
	 * Puts back what the last restore replaced.
	 */
	public function undo(): void {
		$this->require_copy();

		if ( ! $this->profile->undo() ) {
			\WP_CLI::error( 'Nothing to undo.' );
		}

		\WP_CLI::success( 'Put back what the restore replaced.' );
	}

	/**
	 * Deletes the profile. The next request on this copy starts a new one from the settings it has.
	 */
	public function forget(): void {
		$this->require_copy();
		$this->profile->forget();

		\WP_CLI::success( 'The profile is deleted.' );
	}

	/**
	 * Stops on the live site, which keeps no profile.
	 */
	private function require_copy(): void {
		if ( ! $this->profile->is_on() ) {
			\WP_CLI::error( 'This site keeps no profile: it is the live site, or profiles are turned off.' );
		}
	}
}
