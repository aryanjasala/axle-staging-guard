<?php
/**
 * `wp axle-staging-guard changes` commands.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Cli;

use AryanX\Axle\StagingGuard\Changes\Handoff;
use AryanX\Axle\StagingGuard\Changes\Report;
use AryanX\Axle\StagingGuard\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what changed on this copy since it came from the live site, writes the script for the live site and starts over.
 */
final class ChangesCommand {

	/**
	 * Environment detection.
	 *
	 * @var Environment
	 */
	private Environment $environment;

	/**
	 * The report.
	 *
	 * @var Report
	 */
	private Report $report;

	/**
	 * Sets up the command.
	 *
	 * @param Environment $environment Environment detection.
	 * @param Report      $report      The report.
	 */
	public function __construct( Environment $environment, Report $report ) {
		$this->environment = $environment;
		$this->report      = $report;
	}

	/**
	 * Lists what changed on this copy.
	 *
	 * Settings, plugins, the theme, roles and edited posts. Option values are
	 * not printed. A name that looks like a secret says so.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Only one kind.
	 * ---
	 * options:
	 *   - option
	 *   - plugin
	 *   - theme
	 *   - role
	 *   - content
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list_changes( array $args, array $assoc_args ): void {
		$report = $this->load();
		$rows   = array();

		foreach ( $report['options'] as $row ) {
			$rows[] = $this->row( 'option', $row['name'], $row['change'], $row['secret'] ? 'secret, value hidden' : '' );
		}
		foreach ( $report['plugins'] as $row ) {
			$rows[] = $this->row( 'plugin', $row['slug'], $row['change'], 'updated' === $row['change'] ? $row['from'] . ' to ' . $row['to'] : '' );
		}
		if ( $report['theme'] ) {
			$rows[] = $this->row( 'theme', $report['theme']['to'], 'changed', 'was ' . $report['theme']['from'] );
		}
		foreach ( $report['roles'] as $row ) {
			$rows[] = $this->row( 'role', $row['role'], $row['change'], '' );
		}
		foreach ( $report['content'] as $row ) {
			$rows[] = $this->row( $row['site_editor'] ? 'site-editor' : 'content', $row['title'], 'edited', '#' . $row['id'] . ' ' . $row['type'] );
		}

		$type = isset( $assoc_args['type'] ) ? (string) $assoc_args['type'] : '';
		if ( '' !== $type ) {
			$rows = array_values(
				array_filter(
					$rows,
					static function ( array $row ) use ( $type ): bool {
						return $row['kind'] === $type || ( 'content' === $type && 'site-editor' === $row['kind'] );
					}
				)
			);
		}

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'kind', 'name', 'change', 'note' ) );
	}

	/**
	 * Prints the changes as a script of WP-CLI commands for the live site.
	 *
	 * Nothing is run. Secrets and content are comments. Read the script, then
	 * run it on the live site.
	 *
	 * @subcommand script
	 */
	public function script(): void {
		\WP_CLI::line( rtrim( Handoff::script( $this->load() ) ) );
	}

	/**
	 * Starts over: counts changes from now.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask first.
	 *
	 * @subcommand start-over
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function start_over( array $args, array $assoc_args ): void {
		if ( ! $this->environment->is_guarded() ) {
			\WP_CLI::error( 'This is the live site. Changes are only tracked on copies.' );
		}

		\WP_CLI::confirm( 'Clear the list of changes and count from now?', $assoc_args );
		$this->report->baseline()->take();
		\WP_CLI::success( 'Started over. Changes are counted from now.' );
	}

	/**
	 * The report, or an error on the live site or before the first request.
	 *
	 * @return array
	 */
	private function load(): array {
		if ( ! $this->environment->is_guarded() ) {
			\WP_CLI::error( 'This is the live site. Changes are only tracked on copies.' );
		}

		$this->use_an_administrator();

		$report = $this->report->compute();
		if ( ! $report ) {
			// A WP-CLI request does not run the first-request record on a site nobody has opened yet.
			$this->report->baseline()->take();
			\WP_CLI::warning( 'No starting point existed, so one was taken now. Nothing is listed yet.' );
			$report = $this->report->compute();
		}

		if ( ! empty( $report['cut'] ) ) {
			\WP_CLI::warning( 'This site has more settings than the scan reads, so the list of settings may be incomplete. Raise the limit with the axle_staging_guard_changes_option_limit filter.' );
		}

		return $report;
	}

	/**
	 * Gives the report a user when WP-CLI has none.
	 *
	 * Edited posts are listed only when the current user may edit them, and WP-CLI
	 * runs as nobody unless --user is passed. Without a user the content list would
	 * be empty and the total would differ from the screen.
	 */
	private function use_an_administrator(): void {
		if ( get_current_user_id() > 0 ) {
			return;
		}

		$admins = get_users(
			array(
				'role'    => 'administrator',
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => 1,
				'fields'  => 'ID',
			)
		);

		if ( ! $admins ) {
			\WP_CLI::warning( 'No user is set and this site has no administrator, so edited content is not listed. Pass --user=<id>.' );
			return;
		}

		wp_set_current_user( (int) $admins[0] );
		\WP_CLI::warning( sprintf( 'No --user was given, so edited content is listed as administrator #%d.', (int) $admins[0] ) );
	}

	/**
	 * One list row.
	 *
	 * @param string $kind   Kind of change.
	 * @param string $name   What changed.
	 * @param string $change What happened.
	 * @param string $note   Detail.
	 * @return array{kind: string, name: string, change: string, note: string}
	 */
	private function row( string $kind, string $name, string $change, string $note ): array {
		return array(
			'kind'   => $kind,
			'name'   => $name,
			'change' => $change,
			'note'   => $note,
		);
	}
}
