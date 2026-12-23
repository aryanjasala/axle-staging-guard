<?php
/**
 * Reads and writes one copy's profile file in the uploads folder.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Profile;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a copy's own settings outside the database, in `wp_upload_dir()/axle-staging-guard`.
 *
 * A refresh from the live site replaces the database and leaves the files, so a file is what survives.
 * The file starts with a line that ends the script, the folder is closed to the web and holds an empty
 * index.php, and the file name is a keyed hash of the copy's domain. The secrets in it are sealed with a key
 * made from this site's salts: see Profile::seal().
 */
class Store {

	public const FOLDER = 'axle-staging-guard';

	private const GUARD = "<?php exit; // Axle Staging Guard: this copy's own settings. ?>\n";

	/**
	 * File system access.
	 *
	 * @var \WP_Filesystem_Direct|null
	 */
	private ?\WP_Filesystem_Direct $fs = null;

	/**
	 * The folder, without creating it.
	 *
	 * @return string
	 */
	public function folder(): string {
		$uploads = wp_upload_dir( null, false );

		return untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) ) . '/' . self::FOLDER;
	}

	/**
	 * The file for a domain.
	 *
	 * @param string $domain_hash Hash of the copy's domain.
	 * @return string Full path.
	 */
	public function path( string $domain_hash ): string {
		return $this->folder() . '/profile-' . substr( hash_hmac( 'sha256', $domain_hash, wp_salt( 'auth' ) ), 0, 32 ) . '.php';
	}

	/**
	 * Reads a profile.
	 *
	 * @param string $domain_hash Hash of the copy's domain.
	 * @return array|null Null when there is no readable profile.
	 */
	public function read( string $domain_hash ): ?array {
		$path = $this->path( $domain_hash );

		if ( ! is_readable( $path ) ) {
			return null;
		}

		$raw = $this->fs()->get_contents( $path );
		if ( ! is_string( $raw ) || 0 !== strpos( $raw, self::GUARD ) ) {
			return null;
		}

		$data = json_decode( substr( $raw, strlen( self::GUARD ) ), true );

		return is_array( $data ) && isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data : null;
	}

	/**
	 * Writes a profile, creating and closing the folder first.
	 *
	 * @param string $domain_hash Hash of the copy's domain.
	 * @param array  $data        What to keep.
	 * @return bool Whether the file was written.
	 */
	public function write( string $domain_hash, array $data ): bool {
		$folder = $this->folder();

		if ( ! wp_mkdir_p( $folder ) ) {
			return false;
		}

		$this->protect( $folder );

		return (bool) $this->fs()->put_contents( $this->path( $domain_hash ), self::GUARD . wp_json_encode( $data ), 0600 );
	}

	/**
	 * Deletes a profile.
	 *
	 * @param string $domain_hash Hash of the copy's domain.
	 */
	public function delete( string $domain_hash ): void {
		$path = $this->path( $domain_hash );

		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Whether a profile file exists for a domain.
	 *
	 * @param string $domain_hash Hash of the copy's domain.
	 * @return bool
	 */
	public function exists( string $domain_hash ): bool {
		return file_exists( $this->path( $domain_hash ) );
	}

	/**
	 * Whether the folder holds any profile, for any address or keys.
	 *
	 * @return bool
	 */
	public function has_files(): bool {
		return (bool) glob( $this->folder() . '/profile-*.php' );
	}

	/**
	 * Writes the rules that keep the folder closed to the web, and an empty index.php.
	 *
	 * @param string $folder Folder.
	 */
	private function protect( string $folder ): void {
		$files = array(
			'.htaccess'  => "# Axle Staging Guard: this copy's own settings. Never served.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);

		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $folder . '/' . $name ) ) {
				$this->fs()->put_contents( $folder . '/' . $name, $content, 0644 );
			}
		}
	}

	/**
	 * File system access that needs no credentials.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	private function fs(): \WP_Filesystem_Direct {
		if ( null === $this->fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$this->fs = new \WP_Filesystem_Direct( null );
		}

		return $this->fs;
	}
}
