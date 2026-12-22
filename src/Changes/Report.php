<?php
/**
 * What changed on a copy since the record was taken.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Changes;

use AryanX\Axle\StagingGuard\TestMode\Recipe;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the copy as it is now with its starting point: options, plugins,
 * the theme, role capabilities and content edited since. Reads only.
 *
 * Option values are shown only for plain settings. A name that looks like a
 * secret (a key, token, password or salt) is listed without its value, and
 * the hand-off script leaves it out.
 */
final class Report {

	public const KINDS = array( 'options', 'plugins', 'theme', 'roles', 'content' );

	/**
	 * The starting point.
	 *
	 * @var Baseline
	 */
	private Baseline $baseline;

	/**
	 * The test-mode recipe, to tell its switches from a person's changes.
	 *
	 * @var Recipe
	 */
	private Recipe $recipe;

	/**
	 * Sets up the report.
	 *
	 * @param Baseline $baseline The starting point.
	 * @param Recipe   $recipe   The test-mode recipe.
	 */
	public function __construct( Baseline $baseline, Recipe $recipe ) {
		$this->baseline = $baseline;
		$this->recipe   = $recipe;
	}

	/**
	 * The starting point.
	 *
	 * @return Baseline
	 */
	public function baseline(): Baseline {
		return $this->baseline;
	}

	/**
	 * Everything that changed, or an empty array when no record exists for this address.
	 *
	 * Content only lists posts the current user may edit, so a title is never shown to someone who cannot open the post.
	 *
	 * @return array{since: int, cut: bool, options: array[], plugins: array[], theme: array|null, roles: array[], content: array[]}|array{}
	 */
	public function compute(): array {
		if ( ! $this->baseline->exists() ) {
			return array();
		}

		$record = $this->baseline->get();

		if ( ! isset( $record['at'] ) ) {
			return array();
		}

		$scan   = Baseline::scan();
		$report = array(
			'since'   => (int) $record['at'],
			'cut'     => $scan['cut'] || ! empty( $record['cut'] ),
			'options' => $this->options( (array) ( $record['options'] ?? array() ), $scan, ! empty( $record['cut'] ) ),
			'plugins' => $this->plugins( (array) ( $record['plugins'] ?? array() ), (array) ( $record['active'] ?? array() ) ),
			'theme'   => $this->theme( (string) ( $record['theme'] ?? '' ) ),
			'roles'   => $this->roles( (array) ( $record['roles'] ?? array() ) ),
			'content' => $this->content( (int) $record['at'] ),
		);

		/**
		 * Filters the report of what changed on this copy.
		 *
		 * @param array $report Taken time and the changed options, plugins, theme, roles and content.
		 */
		return (array) apply_filters( 'axle_staging_guard_changes_report', $report );
	}

	/**
	 * How many changes a report holds.
	 *
	 * @param array $report From compute().
	 * @return int
	 */
	public static function count( array $report ): int {
		return count( (array) ( $report['options'] ?? array() ) )
			+ count( (array) ( $report['plugins'] ?? array() ) )
			+ ( ! empty( $report['theme'] ) ? 1 : 0 )
			+ count( (array) ( $report['roles'] ?? array() ) )
			+ count( (array) ( $report['content'] ?? array() ) );
	}

	/**
	 * Whether an option name looks like it holds a secret.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public static function looks_secret( string $name ): bool {
		/**
		 * Filters the pattern that marks an option as holding a secret, so its value is never shown or put in the script.
		 *
		 * @param string $pattern A regular expression with delimiters, tested against the option name.
		 */
		$pattern = (string) apply_filters( 'axle_staging_guard_changes_secret_pattern', '/pass(word)?|secret|token|api[_-]?key|private[_-]?key|access[_-]?key|salt|licen[cs]e|credential|auth|_key$|^key_|client_id|webhook/i' );

		// A bad pattern from a filter must not break the screen: fall back to hiding the value.
		if ( ! self::valid_pattern( $pattern ) ) {
			return true;
		}

		return 1 === preg_match( $pattern, $name );
	}

	/**
	 * Whether a filtered pattern compiles. The answer is kept per pattern.
	 *
	 * @param string $pattern A regular expression with delimiters.
	 * @return bool
	 */
	private static function valid_pattern( string $pattern ): bool {
		static $known = array();

		if ( '' === $pattern ) {
			return false;
		}

		if ( ! isset( $known[ $pattern ] ) ) {
			// A bad pattern raises a warning that must not reach the page; the handler swallows it for this one call.
			set_error_handler( static fn(): bool => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallows the warning of one preg_match() on a filtered pattern.
			$known[ $pattern ] = false !== preg_match( $pattern, '' );
			restore_error_handler();
		}

		return $known[ $pattern ];
	}

	/**
	 * Whether a value holds a key that looks like a secret, at any depth.
	 *
	 * A settings array is stored under a plain name such as a gateway's
	 * `_settings` option, so its keys decide whether it may be shown or carried.
	 *
	 * @param mixed $value An option value.
	 * @param int   $depth How deep the walk may still go.
	 * @return bool
	 */
	public static function has_secret_key( $value, int $depth = 8 ): bool {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}

		if ( ! is_array( $value ) ) {
			return false;
		}

		// Too deep to read is too deep to trust.
		if ( $depth < 1 ) {
			return true;
		}

		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && self::looks_secret( $key ) ) {
				return true;
			}

			if ( self::has_secret_key( $item, $depth - 1 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Option rows that were added, changed or removed.
	 *
	 * When the scan was cut at the row limit, the names it never read cannot be called removed. When the
	 * record was cut, names it never read cannot be called added. The report says so with `cut`.
	 *
	 * @param array<string, string>                           $before     Hashes in the record.
	 * @param array{hashes: array<string, string>, cut: bool} $scan       The options now.
	 * @param bool                                            $record_cut The record was cut at the row limit.
	 * @return array<int, array{name: string, change: string, secret: bool, guard: bool, value: string|null}>
	 */
	private function options( array $before, array $scan, bool $record_cut ): array {
		$after    = $scan['hashes'];
		$guard    = $this->guard_options();
		$rows     = array();
		$patterns = Baseline::ignored_patterns();

		// A name ignored now is ignored in the record too, so a filter added later does not make rows look removed.
		$before = array_filter(
			$before,
			static function ( $name ) use ( $patterns ): bool {
				return ! Baseline::is_ignored( (string) $name, $patterns );
			},
			ARRAY_FILTER_USE_KEY
		);

		foreach ( $after as $name => $hash ) {
			if ( ! isset( $before[ $name ] ) ) {
				if ( $record_cut ) {
					continue;
				}
				$change = 'added';
			} elseif ( $before[ $name ] !== $hash ) {
				$change = 'changed';
			} else {
				continue;
			}
			$rows[] = $this->option_row( (string) $name, $change, $guard );
		}

		foreach ( $before as $name => $hash ) {
			if ( ! $scan['cut'] && ! isset( $after[ $name ] ) ) {
				$rows[] = $this->option_row( (string) $name, 'removed', $guard );
			}
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return strcmp( $a['name'], $b['name'] );
			}
		);

		return $rows;
	}

	/**
	 * One changed option.
	 *
	 * @param string             $name   Option name.
	 * @param string             $change added, changed or removed.
	 * @param array<string,true> $guard Options Staging Guard's test mode switched.
	 * @return array{name: string, change: string, secret: bool, guard: bool, value: string|null}
	 */
	private function option_row( string $name, string $change, array $guard ): array {
		$secret = self::looks_secret( $name );
		$value  = null;

		if ( ! $secret && 'removed' !== $change ) {
			$stored = get_option( $name );
			$secret = self::has_secret_key( $stored );
			$value  = $secret ? null : self::describe( $stored );
		}

		return array(
			'name'   => $name,
			'change' => $change,
			'secret' => $secret,
			'guard'  => isset( $guard[ $name ] ),
			'value'  => $value,
		);
	}

	/**
	 * Options the test-mode recipe switched on this copy.
	 *
	 * @return array<string, true>
	 */
	private function guard_options(): array {
		$names = array();

		foreach ( $this->recipe->applied() as $item ) {
			foreach ( (array) ( $item['changes'] ?? array() ) as $change ) {
				if ( isset( $change['option'] ) ) {
					$names[ (string) $change['option'] ] = true;
				}
			}
		}

		return $names;
	}

	/**
	 * A short, plain text form of an option value for the screen.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function describe( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		if ( is_scalar( $value ) ) {
			$text = (string) $value;

			return mb_strlen( $text ) > 120 ? mb_substr( $text, 0, 117 ) . '...' : $text;
		}

		if ( is_array( $value ) ) {
			return sprintf( 'array, %d items', count( $value ) );
		}

		return null === $value ? 'null' : 'object';
	}

	/**
	 * Plugins added, removed, updated, activated or deactivated.
	 *
	 * @param array<string, string> $before        Versions in the record.
	 * @param string[]              $before_active Active plugins in the record.
	 * @return array<int, array{file: string, slug: string, change: string, from: string, to: string}>
	 */
	private function plugins( array $before, array $before_active ): array {
		$after        = Baseline::plugin_versions();
		$after_active = Baseline::active_plugins();
		$rows         = array();

		foreach ( $after as $file => $version ) {
			$file  = (string) $file;
			$known = isset( $before[ $file ] );
			if ( ! $known ) {
				$rows[] = $this->plugin_row( $file, 'added', '', $version );
			} elseif ( $before[ $file ] !== $version ) {
				$rows[] = $this->plugin_row( $file, 'updated', (string) $before[ $file ], $version );
			}
			$was = in_array( $file, $before_active, true );
			$is  = in_array( $file, $after_active, true );
			if ( $is && ! $was ) {
				$rows[] = $this->plugin_row( $file, 'activated', $version, $version );
			} elseif ( $was && ! $is ) {
				$rows[] = $this->plugin_row( $file, 'deactivated', $version, $version );
			}
		}

		foreach ( $before as $file => $version ) {
			if ( ! isset( $after[ $file ] ) ) {
				$rows[] = $this->plugin_row( (string) $file, 'removed', (string) $version, '' );
			}
		}

		return $rows;
	}

	/**
	 * One plugin change.
	 *
	 * @param string $file   Plugin file.
	 * @param string $change added, removed, updated, activated or deactivated.
	 * @param string $from   Version before.
	 * @param string $to     Version now.
	 * @return array{file: string, slug: string, change: string, from: string, to: string}
	 */
	private function plugin_row( string $file, string $change, string $from, string $to ): array {
		$slug = false === strpos( $file, '/' ) ? basename( $file, '.php' ) : strstr( $file, '/', true );

		return array(
			'file'   => $file,
			'slug'   => (string) $slug,
			'change' => $change,
			'from'   => $from,
			'to'     => $to,
		);
	}

	/**
	 * The theme, when it is not the one the copy came with.
	 *
	 * @param string $before Theme folder in the record.
	 * @return array{from: string, to: string}|null
	 */
	private function theme( string $before ): ?array {
		$now = (string) get_option( 'stylesheet', '' );

		return '' !== $before && $now !== $before ? array(
			'from' => $before,
			'to'   => $now,
		) : null;
	}

	/**
	 * Roles added, removed or with other capabilities.
	 *
	 * @param array<string, string> $before Hashes in the record.
	 * @return array<int, array{role: string, change: string}>
	 */
	private function roles( array $before ): array {
		$after = Baseline::role_hashes();
		$rows  = array();

		foreach ( $after as $role => $hash ) {
			if ( ! isset( $before[ $role ] ) ) {
				$rows[] = array(
					'role'   => (string) $role,
					'change' => 'added',
				);
			} elseif ( $before[ $role ] !== $hash ) {
				$rows[] = array(
					'role'   => (string) $role,
					'change' => 'changed',
				);
			}
		}

		foreach ( $before as $role => $hash ) {
			if ( ! isset( $after[ $role ] ) ) {
				$rows[] = array(
					'role'   => (string) $role,
					'change' => 'removed',
				);
			}
		}

		return $rows;
	}

	/**
	 * Posts edited since the record, newest first. Site Editor items are marked.
	 *
	 * @param int $since Time the record was taken.
	 * @return array<int, array{id: int, title: string, type: string, status: string, modified: int, site_editor: bool, edit_url: string}>
	 */
	private function content( int $since ): array {
		$editor = array( 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_block' );
		$types  = array_values( array_unique( array_merge( array_keys( (array) get_post_types( array( 'show_ui' => true ) ) ), $editor ) ) );

		/**
		 * Filters the post types the report looks at for edited content.
		 *
		 * @param string[] $types Post type names. Default every type with an admin screen, and the Site Editor types.
		 */
		$types = array_values( array_filter( (array) apply_filters( 'axle_staging_guard_changes_post_types', $types ), 'is_string' ) );

		/**
		 * Filters the most edited posts the report lists.
		 *
		 * @param int $limit Default 100. Clamped between 1 and 500.
		 */
		$limit = max( 1, min( 500, (int) apply_filters( 'axle_staging_guard_changes_content_limit', 100 ) ) );

		$posts = get_posts(
			array(
				'post_type'     => $types,
				'post_status'   => array( 'publish', 'draft', 'pending', 'private', 'future', 'inherit' ),
				'numberposts'   => $limit * 2,
				'orderby'       => 'modified',
				'order'         => 'DESC',
				'no_found_rows' => true,
				'date_query'    => array(
					array(
						'column' => 'post_modified_gmt',
						'after'  => gmdate( 'Y-m-d H:i:s', $since ),
					),
				),
			)
		);

		$rows = array();
		foreach ( $posts as $post ) {
			// Per object: a title is only listed to someone who can edit that post.
			if ( count( $rows ) >= $limit || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}

			$link = get_edit_post_link( $post->ID, 'raw' );

			$rows[] = array(
				'id'          => (int) $post->ID,
				'title'       => '' !== (string) $post->post_title ? (string) $post->post_title : (string) $post->post_name,
				'type'        => (string) $post->post_type,
				'status'      => (string) $post->post_status,
				'modified'    => (int) strtotime( (string) $post->post_modified_gmt . ' UTC' ),
				'site_editor' => in_array( $post->post_type, $editor, true ),
				'edit_url'    => is_string( $link ) ? $link : '',
			);
		}

		return $rows;
	}
}
