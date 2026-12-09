<?php
/**
 * The one owner of the `ver=` value on the plugin's own assets.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asset versioning for the plugin's build files.
 *
 * Two modes, chosen per request by per_file_versions():
 *
 * - Per-file: the file's own mtime (plugin version when the file is missing). On when WP_DEBUG is on or
 *   the environment type is `local` or `development`, so a developer rebuilding in place still busts the
 *   browser cache per file (2dece8e3).
 * - Build-stamp: everything else. One value for every asset, `DHCC_PLUGIN_VERSION-<mtime of the main plugin
 *   file>`, read with a single stat and memoised, instead of about 40 stats per front-end request. The
 *   plugin version alone cannot version assets because D0002 freezes that string until WP.org
 *   acceptance, so a rebuilt zip would stop busting caches. Every supported install path (WP.org,
 *   FluentCart, the self-hosted updater, a manual zip upload) unzips the package fresh, so the main file's
 *   mtime is the install time of the whole package and any new zip busts every asset at once.
 *
 * Accepted limitation: a production-type site deployed by rsync or git that keeps old mtimes on the main
 * file would not bust. That is not a supported distribution; such a site can force per-file mode with the
 * `dhcc_asset_versions_per_file` filter.
 */
final class AssetHelper {

	/**
	 * Memoised build-stamp (build-stamp mode).
	 *
	 * @var string|null
	 */
	private static ?string $stamp = null;

	/**
	 * Whether assets are versioned per file (true) or by the build-stamp (false).
	 *
	 * @return bool True when WP_DEBUG is on or the environment type is `local`/`development`.
	 */
	public static function per_file_versions(): bool {
		$per_file = ( defined( 'WP_DEBUG' ) && WP_DEBUG )
			|| in_array( wp_get_environment_type(), [ 'local', 'development' ], true );

		/**
		 * Filters whether the plugin versions its assets per file (mtime of each) or by one build-stamp.
		 *
		 * @param bool $per_file Default: true on WP_DEBUG sites and `local`/`development` environments.
		 */
		return (bool) apply_filters( 'dhcc_asset_versions_per_file', $per_file );
	}

	/**
	 * Cache-busting version for a plugin-relative asset path.
	 *
	 * Build-stamp mode returns the shared stamp. Per-file mode returns the file's modification time
	 * when it exists (so a rebuild busts the browser cache) and the plugin version when it does not;
	 * a bare filemtime() on a missing file raises a warning and leaves `ver=` empty.
	 *
	 * @param string $relative_path Path relative to the plugin root, e.g. `build/admin.min.css`.
	 */
	public static function version( string $relative_path ): string {
		if ( ! self::per_file_versions() ) {
			return self::build_stamp();
		}

		$full_path = DHCC_PLUGIN_DIR . '/' . $relative_path;

		if ( is_file( $full_path ) ) {
			$mtime = filemtime( $full_path );
			if ( false !== $mtime ) {
				return (string) $mtime;
			}
		}

		return DHCC_PLUGIN_VERSION;
	}

	/**
	 * The per-request build-stamp: plugin version plus the main plugin file's mtime (one stat).
	 */
	private static function build_stamp(): string {
		if ( null === self::$stamp ) {
			$mtime       = filemtime( DHCC_PLUGIN_FILE );
			self::$stamp = false === $mtime ? DHCC_PLUGIN_VERSION : DHCC_PLUGIN_VERSION . '-' . $mtime;
		}

		return self::$stamp;
	}
}
