<?php
/**
 * Turns the report into a script to run on the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Changes;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the changes as WP-CLI commands for the live site. Nothing runs from
 * here: the script is text to read, edit and run by hand.
 *
 * Plain settings become `wp option update` lines. Secrets, options the copy's
 * test mode switched, the copy's address, option values too large to carry and
 * everything that has no safe command (plugin installs, role capabilities,
 * content, Site Editor items) are comments, so the script says what was left
 * for a person.
 */
final class Handoff {

	/**
	 * The script.
	 *
	 * @param array $report From Report::compute().
	 * @return string Lines of a shell script, ending in a newline.
	 */
	public static function script( array $report ): string {
		$lines = array(
			'#!/bin/sh',
			'# Changes made on a copy since it came from the live site.',
			'# Read every line, then run it on the live site. Nothing here has been run.',
			'',
		);

		foreach ( (array) ( $report['options'] ?? array() ) as $row ) {
			$lines[] = self::option_line( $row );
		}

		foreach ( (array) ( $report['plugins'] ?? array() ) as $row ) {
			$lines[] = self::plugin_line( $row );
		}

		if ( ! empty( $report['theme'] ) ) {
			$lines[] = 'wp theme activate ' . escapeshellarg( (string) $report['theme']['to'] );
		}

		foreach ( (array) ( $report['roles'] ?? array() ) as $row ) {
			$lines[] = sprintf( '# Role %s was %s. Compare its capabilities by hand.', self::plain( $row['role'] ), self::plain( $row['change'] ) );
		}

		foreach ( (array) ( $report['content'] ?? array() ) as $row ) {
			$lines[] = sprintf(
				'# %s #%d "%s" was edited%s.',
				$row['site_editor'] ? 'Site Editor item' : self::plain( $row['type'] ),
				(int) $row['id'],
				self::plain( $row['title'] ),
				$row['site_editor'] ? ' (export it from the Site Editor)' : ''
			);
		}

		$lines[] = '';

		/**
		 * Filters the lines of the hand-off script.
		 *
		 * @param string[] $lines  The lines, without line breaks.
		 * @param array    $report The report they come from.
		 */
		$lines = (array) apply_filters( 'axle_staging_guard_changes_script_lines', $lines, $report );

		return implode( "\n", array_map( 'strval', $lines ) );
	}

	/**
	 * One option as a line.
	 *
	 * @param array $row A report option row.
	 * @return string
	 */
	private static function option_line( array $row ): string {
		$name = (string) $row['name'];

		if ( ! empty( $row['secret'] ) ) {
			return '# Skipped, the name looks like a secret: ' . self::plain( $name );
		}

		// What the copy's own test mode switched, and the copy's address, are right for the copy and wrong for live.
		if ( ! empty( $row['guard'] ) ) {
			return '# Skipped, switched by test mode on this copy: ' . self::plain( $name );
		}

		if ( in_array( $name, self::copy_only_options(), true ) ) {
			return '# Skipped, this is the address of the copy: ' . self::plain( $name );
		}

		if ( 'removed' === $row['change'] ) {
			return 'wp option delete ' . escapeshellarg( $name );
		}

		$value = get_option( $name );

		// The report may be older than the value, so look inside it again.
		if ( Report::has_secret_key( $value ) ) {
			return '# Skipped, a key inside looks like a secret: ' . self::plain( $name );
		}

		if ( is_scalar( $value ) ) {
			return 'wp option update ' . escapeshellarg( $name ) . ' ' . escapeshellarg( (string) $value );
		}

		$json = (string) wp_json_encode( $value );

		// A value that has no JSON form, or is too long for a command line, is left to a person.
		if ( '' === $json || strlen( $json ) > 2000 || null === $value ) {
			return '# Not carried, too large or not plain data: ' . self::plain( $name );
		}

		return 'wp option update ' . escapeshellarg( $name ) . ' ' . escapeshellarg( $json ) . ' --format=json';
	}

	/**
	 * Options that belong to the copy and never go to the live site.
	 *
	 * @return string[]
	 */
	public static function copy_only_options(): array {
		/**
		 * Filters the options the hand-off script never carries to the live site.
		 *
		 * @param string[] $names Option names. Default the site and home address.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'axle_staging_guard_changes_script_skip', array( 'siteurl', 'home' ) ) ), static fn( string $name ): bool => '' !== $name ) );
	}

	/**
	 * One plugin change as a line.
	 *
	 * @param array $row A report plugin row.
	 * @return string
	 */
	private static function plugin_line( array $row ): string {
		$slug = (string) $row['slug'];

		switch ( $row['change'] ) {
			case 'activated':
				return 'wp plugin activate ' . escapeshellarg( $slug );
			case 'deactivated':
				return 'wp plugin deactivate ' . escapeshellarg( $slug );
			case 'updated':
				return sprintf( '# Plugin %s went from %s to %s. Update it on the live site.', self::plain( $slug ), self::plain( $row['from'] ), self::plain( $row['to'] ) );
			case 'added':
				return sprintf( '# Plugin %s %s was added. Install and activate it on the live site.', self::plain( $slug ), self::plain( $row['to'] ) );
		}

		return '# Plugin ' . self::plain( $slug ) . ' was removed.';
	}

	/**
	 * Text safe to put after a `#`: one line only.
	 *
	 * @param string $text Any text.
	 * @return string
	 */
	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/[\r\n]+/', ' ', $text ) );
	}
}
