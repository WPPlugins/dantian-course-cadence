<?php
/**
 * Manages admin menu, assets, and the React-root placeholder for Tutor Guidance.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use DantianCourseCadence\Providers\LmsProviderRegistry;
use DantianCourseCadence\Providers\NativeProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin service.
 */
final class AdminService {
	/**
	 * Hook suffix of the workspace submenu (for asset enqueue).
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Overview renderer used as the top-level landing page (W4 landing swap).
	 *
	 * @var CrossCourseDashboard|null
	 */
	private ?CrossCourseDashboard $overview;

	/**
	 * Pending catch-up badge markup, built once in add_admin_menu() and reused
	 * on the Overview submenu entry (where "Review N students" lives).
	 *
	 * @var string
	 */
	private string $catchup_badge = '';

	/**
	 * Constructor.
	 *
	 * @param CrossCourseDashboard|null $overview Renderer for the top-level landing page.
	 */
	public function __construct( ?CrossCourseDashboard $overview = null ) {
		$this->overview = $overview;
	}

	/**
	 * Register admin hooks for menu, assets, and security headers.
	 */
	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );
		// Late pass: relabel the auto first submenu item and reorder the group
		// into Monitor / Build / Configure (W4 / FR-UX-002). Priority 999 so it
		// runs after every page has registered its submenu.
		add_action( 'admin_menu', [ $this, 'polish_submenu' ], 999 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_menu_dividers' ] );
		// W-6: admin_init fires BEFORE WordPress calls set_current_screen() in
		// wp-admin/admin.php, so get_current_screen() is always null there and the
		// screen-scoping check below returned early on every request — the headers
		// were never sent. current_screen fires immediately after the screen object
		// is constructed (WP_Screen::set_current_screen()), the earliest point the
		// scoping check can work, and still precedes any admin output.
		add_action( 'current_screen', [ $this, 'add_security_headers' ] );
		// R-3: surface an incomplete database upgrade. upgrade() still stamps the new
		// db_version on failure (not stamping would re-run migrations every request), so
		// without this notice the only trace of a half-applied upgrade is a log line.
		add_action( 'admin_notices', [ $this, 'migration_incomplete_notice' ] );
		// The admin JS strings live in one JSON per src/js file (the layout the POT and
		// translate.wordpress.org use), never in a file named for the dhcc-i18n shim.
		add_filter( 'pre_load_script_translations', [ $this, 'merge_script_translations' ], 10, 4 );
	}

	/**
	 * Warn an administrator that a database upgrade did not fully apply (R-3).
	 *
	 * Shown to users who could actually act on it.
	 */
	public function migration_incomplete_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$version = get_option( 'dhcc_migration_incomplete', '' );
		if ( '' === $version ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'Course Cadence:', 'dantian-course-cadence' ),
			esc_html(
				sprintf(
					/* translators: %s: database schema version number */
					__( 'a database update to version %s did not fully complete. Some features may use older data until it is resolved. See the plugin log for the failing step.', 'dantian-course-cadence' ),
					(string) $version
				)
			)
		);
	}

	/**
	 * Relabel the landing submenu item to "Overview" and reorder the submenu into
	 * intent groups that follow the new-user setup flow (create → operate):
	 * Build (Overview · Classes · Timelines & Prompts) / Operate (Email Delivery ·
	 * Pending Suggestions) / Configure (Settings). This orders the cohort/content
	 * pages a first-time admin must use first ABOVE the operational pages, matching
	 * the documented quick-start sequence (UX-1, ux-review 2026-06-14).
	 *
	 * WordPress orders submenu items by registration priority, which can't express
	 * this grouping cleanly (the workspace registers with the top-level menu), so
	 * we reorder the $submenu array directly in a late pass. Items not in the
	 * explicit order (e.g. a future addition) are appended, never dropped.
	 *
	 * @return void
	 */
	public function polish_submenu(): void {
		global $submenu;
		$slug = 'dantian-course-cadence';
		if ( empty( $submenu[ $slug ] ) || ! is_array( $submenu[ $slug ] ) ) {
			return;
		}

		// Relabel the auto-created first item (its slug equals the parent slug).
		foreach ( $submenu[ $slug ] as &$item ) {
			if ( isset( $item[2] ) && $slug === $item[2] ) {
				$item[0] = __( 'Overview', 'dantian-course-cadence' ) . $this->catchup_badge;
				break;
			}
		}
		unset( $item );

		$order = [
			'dantian-course-cadence',           // Overview (landing)  — Build.
			'dantian-course-cadence-classes',   // Classes (Native only).
			'dantian-course-cadence-workspace', // Timelines & Prompts.
			'dantian-course-cadence-emails',    // Email Delivery      — Operate.
			'dantian-course-cadence-pending',   // Pending Suggestions.
			'dantian-course-cadence-settings',  // Settings            — Configure.
		];

		$by_slug = [];
		foreach ( $submenu[ $slug ] as $item ) {
			if ( isset( $item[2] ) ) {
				$by_slug[ $item[2] ] = $item;
			}
		}

		$reordered = [];
		foreach ( $order as $ordered_slug ) {
			if ( isset( $by_slug[ $ordered_slug ] ) ) {
				$reordered[] = $by_slug[ $ordered_slug ];
				unset( $by_slug[ $ordered_slug ] );
			}
		}
		foreach ( $by_slug as $item ) {
			$reordered[] = $item;
		}

		// Reordering $submenu in place is the standard WP technique for grouping
		// admin submenu items; we only permute existing rows, never inject any.
		$submenu[ $slug ] = $reordered; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional admin-submenu reorder; rows are permuted, not replaced.
	}

	/**
	 * Inline the tiny stylesheet that draws accessible group dividers in the
	 * plugin submenu (sidebar + hover flyout). Needed on every admin screen
	 * because the flyout can appear from any page, so it is attached to core's
	 * always-loaded `admin-menu` style handle (a dependency of the `wp-admin`
	 * bundle on every admin page) instead of enqueuing a separate site-wide
	 * stylesheet request. The dividers are pure CSS borders on the
	 * Build/Configure group-leader links — no injected rows, so nothing extra
	 * is focusable or announced (FR-UX-002 a11y acceptance).
	 *
	 * @return void
	 */
	public function enqueue_menu_dividers(): void {
		$path = self::menu_divider_css_path( DHCC_PLUGIN_DIR . '/build' );
		if ( '' === $path ) {
			return;
		}
		// A fixed, plugin-local build asset read on every admin page: WP_Filesystem() would
		// resolve the filesystem method each time (a probe-file write in wp-content) for a
		// read-only local file, which is not what that API is for (PERF-12).
		$css = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a bundled plugin asset, not a remote URL.
		if ( ! is_string( $css ) || '' === $css ) {
			return;
		}
		wp_add_inline_style( 'admin-menu', $css );
	}

	/**
	 * Resolve the divider stylesheet inside a build directory: the minified file when it is
	 * on disk, otherwise the tracked source build. `*.min.css` is gitignored, so a checkout
	 * without a build step has only `admin-menu.css`.
	 *
	 * @param string $build_dir Directory holding the built admin-menu stylesheets (no trailing slash).
	 * @return string Absolute path, or '' when neither file exists.
	 */
	private static function menu_divider_css_path( string $build_dir ): string {
		foreach ( array( 'admin-menu.min.css', 'admin-menu.css' ) as $file ) {
			if ( file_exists( $build_dir . '/' . $file ) ) {
				return $build_dir . '/' . $file;
			}
		}
		return '';
	}

	/**
	 * Add security headers to admin pages
	 * Security enhancement: LOW-003 - Add security hardening headers
	 */
	public function add_security_headers(): void {
		// Only add headers on our admin pages.
		$screen = get_current_screen();
		if ( ! $screen || strpos( $screen->id, 'dantian-course-cadence' ) === false ) {
			return;
		}

		// Prevent clickjacking attacks.
		header( 'X-Frame-Options: SAMEORIGIN' );

		// Prevent MIME type sniffing.
		header( 'X-Content-Type-Options: nosniff' );

		// PHP-5: the legacy XSS auditor is deprecated and can introduce vulnerabilities;
		// OWASP recommends disabling it (0) rather than `1; mode=block`.
		header( 'X-XSS-Protection: 0' );

		// Referrer policy for privacy.
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
	}

	/**
	 * Register the plugin top-level admin menu.
	 */
	public function add_admin_menu(): void {
		// Pending catch-up badge (2026-07-23): students behind on guidance must
		// be visible from anywhere in wp-admin, not only inside the workspace.
		// Same pattern as the Pending Suggestions badge (R-7): gate the read
		// behind the capability the menu itself requires, and the count is
		// cached (the totals transient, mirrored into one small autoloaded
		// option: R42) so this never recomputes or queries per admin page load.
		$badge = '';
		if ( current_user_can( 'manage_options' ) ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
			$catchup_count = ( new PendingCatchupService() )->get_menu_late_count();
			if ( $catchup_count > 0 ) {
				// UXR-F9: this badge is visually identical to the unrelated
				// "Pending Suggestions" count badge elsewhere in wp-admin, but
				// counts a different unit (catch-up students, not suggestions).
				// The visible text stays short ("5 behind") so the menu label does
				// not wrap in core's narrow admin menu column (R-23g, RULINGS J9);
				// screen-reader users hear the full, already-correct wording, and
				// pointer users get the same wording as hover text (RF-15).
				require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AdminPageHelpers.php';
				// The texts come from PendingCatchupPanel::badge_labels(), the one source the REST
				// responses reuse to refresh this badge in place (R2-06). The class is the script's hook.
				require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupPanel.php';
				$labels = PendingCatchupPanel::badge_labels( $catchup_count );
				$badge  = ' ' . AdminPageHelpers::count_badge(
					$catchup_count,
					$labels['visible'],
					$labels['spoken'],
					$labels['spoken'],
					'dcc-catchup-badge'
				);
			}
		}
		$this->catchup_badge = $badge;

		// W4 landing swap: the top-level slug renders the Overview landing page.
		// The React workspace (timelines + prompts) moves to its own submenu.
		add_menu_page(
			__( 'Course Cadence', 'dantian-course-cadence' ),
			__( 'Course Cadence', 'dantian-course-cadence' ) . $badge,
			'manage_options',
			'dantian-course-cadence',
			$this->overview ? [ $this->overview, 'render_page' ] : [ $this, 'render_admin_page' ],
			'dashicons-schedule',
			58
		);

		$this->hook_suffix = (string) add_submenu_page(
			'dantian-course-cadence',
			__( 'Timelines & Prompts', 'dantian-course-cadence' ),
			__( 'Timelines & Prompts', 'dantian-course-cadence' ),
			'manage_options',
			'dantian-course-cadence-workspace',
			[ $this, 'render_admin_page' ]
		);
	}

	/**
	 * Enqueue admin assets for plugin pages.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( string $hook ): void {
		// Main admin page.
		if ( $hook === $this->hook_suffix ) {
			$this->enqueue_main_assets();
		}

		// Settings page now needs only the stylesheet (its fields are PHP-rendered
		// and the Emails collapsibles are native <details> — no JS).
		if ( strpos( $hook, 'dantian-course-cadence-settings' ) !== false ) {
			$this->enqueue_settings_style();
		}

		// Test-email actions moved to the Email dashboard (W5) — load their module
		// there now, not on Settings.
		if ( strpos( $hook, 'dantian-course-cadence-emails' ) !== false ) {
			$this->enqueue_test_email_assets();
		}
	}

	/**
	 * Enqueue main assets.
	 */
	private function enqueue_main_assets(): void {

		$script_handle = 'dhcc-admin-app';
		$style_handle  = 'dhcc-admin-style';

		$script_path = $this->get_admin_script_path();
		// PERF-2026-01: the main React workspace loads the fuller admin-app bundle
		// (base + app-only components); other admin screens load the lighter base.
		$style_path     = $this->get_admin_app_style_path();
		$script_version = AssetHelper::version( $script_path );
		$style_version  = AssetHelper::version( $style_path );

		// The React workspace is delivered as a native WordPress Script Module.
		// wp-element / wp-i18n stay classic so the module can read the window.wp.*
		// globals at render time; the dhcc-i18n shim carries the JS translations
		// (Script Modules cannot receive wp_set_script_translations()).
		wp_enqueue_script( 'wp-element' );
		wp_enqueue_script( 'wp-i18n' );
		// formatDate() renders calendar dates with wp.date.dateI18n() in the site's date format.
		wp_enqueue_script( 'wp-date' );
		$this->enqueue_i18n_bootstrap();

		wp_register_script_module(
			$script_handle,
			plugins_url( $script_path, DHCC_PLUGIN_FILE ),
			[],
			$script_version
		);
		add_filter( 'script_module_data_' . $script_handle, [ $this, 'admin_module_data' ] );

		wp_register_style(
			$style_handle,
			plugins_url( $style_path, DHCC_PLUGIN_FILE ),
			[],
			$style_version
		);

		wp_enqueue_script_module( $script_handle );
		wp_enqueue_style( $style_handle );
	}

	/**
	 * Data island for the dhcc-admin-app Script Module.
	 *
	 * Hooked on `script_module_data_dhcc-admin-app`; WordPress serialises the
	 * return value into a <script type="application/json"> island the module
	 * reads at runtime (replaces the former wp_localize_script DCCAdminSettings).
	 *
	 * @param array $data Existing module data.
	 * @return array
	 */
	public function admin_module_data( array $data ): array {
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';

		return array_merge(
			$data,
			[
				'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
				'restNonce'            => wp_create_nonce( 'wp_rest' ),
				'restRoot'             => rest_url( 'dhcc/v1/' ),
				// Where the workspace empty state sends the admin to create an entity:
				// the provider's own course list, or the Classes page under Native
				// (whose get_course_post_type() is '' — classes are not posts).
				'entityAdminUrl'       => ( LmsProviderRegistry::active() ?? new NativeProvider() )->get_courses_admin_url(),
				// R6: the members screen of a Native class, without the id. The workspace's
				// "no enrolled students" warning appends the selected class id to make its
				// "Enrol students" link. Empty under an LMS (or Training Hub), where
				// enrolment lives in the LMS and there is no members screen to link to.
				'membersUrlBase'       => Native\NativeClassesAdminPage::should_register()
					? admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=members&class_id=' )
					: '',
				// UX-29: the prompt form links to the attachment allow-list; only an administrator can open it.
				'attachmentDomainsUrl' => current_user_can( 'manage_options' )
					? admin_url( 'admin.php?page=dantian-course-cadence-settings&tab=workflow#dhcc_allowed_attachment_domains' )
					: '',
				'isDev'                => defined( 'WP_DEBUG' ) && WP_DEBUG,
				// Lets the workspace skip reads that are manage_options-only (the student head-count)
				// instead of firing a request an instructor can only get a 403 from.
				'canManageOptions'     => current_user_can( 'manage_options' ),
				// Settings → General → Date Format, so the workspace formats dates like every other screen.
				'dateFormat'           => get_option( 'date_format' ),
				// R-10: the active provider's entity labels ("Class" under Native,
				// "Course" under an LMS) — the workspace components read their
				// noun from here rather than hard-coding "course".
				'entityLabels'         => CourseHelper::labels(),
				// R-22: lessons exist only under an LMS provider (Tutor / LifterLMS);
				// the Native provider has no lesson concept, so the prompt dialogs
				// hide the "Linked lessons" section rather than show an empty one.
				'supportsLessons'      => 'native' !== ( LmsProviderRegistry::active() ?? new NativeProvider() )->get_id(),
				// D-29: the LMS a lesson's read-only length comes from ("Set in Tutor LMS").
				'lmsLabel'             => ( LmsProviderRegistry::active() ?? new NativeProvider() )->get_label(),
				// 1.1.0: the prompt dialogs offer a Training Hub session picker only when Training Hub
				// answers and the user holds the link capability (D-17: administrators for now).
				'sessionLinking'       => SessionAllocation::is_available() && current_user_can( SessionLinkService::CAP ),
				// R25: the placeholders the prompt dialogs can mention — the one list Settings
				// shows too (PlaceholderHelper::get_advertised_placeholders()), never hard-coded in JS.
				'placeholders'         => PlaceholderHelper::get_advertised_placeholders(),
				'strings'              => [
					// R2-12: title the workspace by its menu label, not the
					// plugin name — the only screen that didn't.
					'heading' => __( 'Timelines & Prompts', 'dantian-course-cadence' ),
				],
			]
		);
	}

	/**
	 * Enqueue the classic i18n bootstrap handle.
	 *
	 * Script Modules cannot receive wp_set_script_translations(), but the admin
	 * React components call wp.i18n.__() at render time. This tiny classic handle
	 * carries the JED locale data; it is intentionally NOT deferred so its
	 * setLocaleData() runs before the deferred admin module renders, populating
	 * the shared window.wp.i18n global. merge_script_translations() supplies its
	 * strings, so the in-component strings stay translatable.
	 */
	private function enqueue_i18n_bootstrap(): void {
		if ( ! wp_script_is( 'dhcc-i18n', 'registered' ) ) {
			wp_register_script(
				'dhcc-i18n',
				plugins_url( 'build/i18n-boot.js', DHCC_PLUGIN_FILE ),
				[ 'wp-i18n' ],
				AssetHelper::version( 'build/i18n-boot.js' ),
				[ 'in_footer' => true ]
			);
			wp_set_script_translations( 'dhcc-i18n', 'dantian-course-cadence', DHCC_PLUGIN_DIR . '/languages' );
		}
		wp_enqueue_script( 'dhcc-i18n' );
	}

	/**
	 * Supply the dhcc-i18n shim with every per-source JED file for the active locale.
	 *
	 * wp_set_script_translations() makes core look for one file named for the shim's
	 * own path (build/i18n-boot.js), but the POT references src/js/** and
	 * translate.wordpress.org emits one JSON per referenced file, so that lookup can
	 * never match. This merges the `locale_data.messages` of every
	 * `{domain}-{locale}-*.json` in the directory the script was registered with and in
	 * WP_LANG_DIR/plugins (the latter wins), and returns null when none exist so core
	 * carries on as before. Hooked to pre_load_script_translations (since 5.0.2).
	 *
	 * @param string|false|null $translations JSON-encoded translation data, null by default.
	 * @param string|false      $file         Path core would load, false if there is none.
	 * @param string            $handle       Script handle.
	 * @param string            $domain       Text domain.
	 * @return string|false|null Merged JED JSON, or the incoming value untouched.
	 */
	public function merge_script_translations( $translations, $file, $handle, $domain ) {
		if ( null !== $translations || 'dhcc-i18n' !== $handle || 'dantian-course-cadence' !== $domain ) {
			return $translations;
		}

		$locale = preg_replace( '/[^A-Za-z0-9_\-]/', '', determine_locale() );
		if ( '' === $locale ) {
			return $translations;
		}

		$dirs = [
			is_string( $file ) && '' !== $file ? dirname( $file ) : DHCC_PLUGIN_DIR . '/languages',
			untrailingslashit( WP_LANG_DIR ) . '/plugins',
		];

		$header   = null;
		$messages = [];
		foreach ( $dirs as $dir ) {
			$files = glob( trailingslashit( $dir ) . $domain . '-' . $locale . '-*.json' );
			if ( ! is_array( $files ) ) {
				continue;
			}
			sort( $files );
			foreach ( $files as $json_file ) {
				// wp_json_file_decode() (since WP 5.9) returns null on a missing or malformed file.
				$decoded = wp_json_file_decode( $json_file, [ 'associative' => true ] );
				$data    = is_array( $decoded ) ? ( $decoded['locale_data']['messages'] ?? null ) : null;
				if ( ! is_array( $data ) ) {
					continue;
				}
				if ( null === $header ) {
					$header = $decoded;
				}
				$messages = array_replace( $messages, $data );
			}
		}

		if ( null === $header ) {
			return $translations;
		}

		$header['locale_data'] = [ 'messages' => $messages ];
		$header['domain']      = 'messages';
		return wp_json_encode( $header );
	}

	/**
	 * Enqueue the shared admin stylesheet for the Settings page.
	 */
	private function enqueue_settings_style(): void {
		$style_path = $this->get_admin_style_path();
		wp_register_style(
			'dhcc-admin-style',
			plugins_url( $style_path, DHCC_PLUGIN_FILE ),
			[],
			// filemtime busts the cache on every rebuild (the Email Delivery page
			// does the same); a static version left rebuilt CSS stale here.
			AssetHelper::version( $style_path )
		);
		wp_enqueue_style( 'dhcc-admin-style' );
	}

	/**
	 * Enqueue the test-email Script Module + its data island.
	 *
	 * Loaded on the Email dashboard (where the test-send form now lives, W5).
	 * wp-i18n stays classic (the test modules call window.wp.i18n.__()); the
	 * dhcc-i18n shim carries the JS translations. The dashboard page enqueues its
	 * own stylesheet, so no style is registered here.
	 */
	private function enqueue_test_email_assets(): void {
		wp_enqueue_script( 'wp-i18n' );
		$this->enqueue_i18n_bootstrap();

		wp_register_script_module(
			'dhcc-settings',
			plugins_url( 'build/settings.js', DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( 'build/settings.js' )
		);
		add_filter( 'script_module_data_dhcc-settings', [ $this, 'settings_module_data' ] );
		wp_enqueue_script_module( 'dhcc-settings' );
	}

	/**
	 * Data island for the dhcc-settings Script Module.
	 *
	 * Hooked on `script_module_data_dhcc-settings`; replaces the former
	 * wp_localize_script DCCSettings object.
	 *
	 * @param array $data Existing module data.
	 * @return array
	 */
	public function settings_module_data( array $data ): array {
		return array_merge(
			$data,
			[
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'dhcc_admin' ),
				'testEmailNonce' => wp_create_nonce( 'dhcc_send_test_email' ),
				'restNonce'      => wp_create_nonce( 'wp_rest' ),
				'restRoot'       => rest_url( 'dhcc/v1/' ),
				'isDev'          => defined( 'WP_DEBUG' ) && WP_DEBUG,
			]
		);
	}

	/**
	 * Is debug mode.
	 */
	private function is_debug_mode(): bool {
		return defined( 'WP_DEBUG' ) && WP_DEBUG;
	}

	/**
	 * Get admin script path.
	 */
	private function get_admin_script_path(): string {
		return 'build/admin-app.js';
	}

	/**
	 * Get admin style path.
	 *
	 * Returns the unminified path in debug mode only when the file is present
	 * (it is excluded from the production dist), so staging sites with WP_DEBUG
	 * still load the minified version rather than getting a 404.
	 */
	private function get_admin_style_path(): string {
		$debug_path = 'build/admin.css';
		if ( $this->is_debug_mode() && file_exists( DHCC_PLUGIN_DIR . '/' . $debug_path ) ) {
			return $debug_path;
		}
		return 'build/admin.min.css';
	}

	/**
	 * Get the main-workspace style path (shared base + React-app-only components).
	 *
	 * PERF-2026-01: only the main React workspace loads this heavier bundle; every
	 * other admin screen uses get_admin_style_path() (the lighter shared base).
	 */
	private function get_admin_app_style_path(): string {
		$debug_path = 'build/admin-app.css';
		if ( $this->is_debug_mode() && file_exists( DHCC_PLUGIN_DIR . '/' . $debug_path ) ) {
			return $debug_path;
		}
		return 'build/admin-app.min.css';
	}

	/**
	 * Render the main admin application mount point.
	 */
	public function render_admin_page(): void {
		// Show a contextual nudge when the admin just created their first class and
		// was redirected here to complete the next onboarding step.
		$class_created = isset( $_GET['dhcc_class_created'] ) && '1' === sanitize_key( wp_unslash( $_GET['dhcc_class_created'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST
		if ( $class_created ) {
			// M2 first-run P-1: surface the enrol-students step alongside the create-timeline
			// guidance so it is never hidden. Deep-link straight to the just-created class's
			// Manage Members screen when its id came through on the redirect; otherwise fall
			// back to the Classes list (every row there has a "Manage Members" action).
			$new_class_id = isset( $_GET['dhcc_new_class_id'] ) ? absint( wp_unslash( $_GET['dhcc_new_class_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST
			$classes_url  = $new_class_id > 0
				? admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=members&class_id=' . $new_class_id )
				: admin_url( 'admin.php?page=dantian-course-cadence-classes' );
			printf(
				'<div id="dcc-class-created-notice" class="notice notice-success"><p><strong>%1$s</strong> %2$s %3$s</p></div>',
				esc_html__( 'Class created.', 'dantian-course-cadence' ),
				esc_html__( 'Now create a timeline below to start scheduling prompts for your students.', 'dantian-course-cadence' ),
				wp_kses_post(
					sprintf(
						/* translators: %s: URL to the Classes admin screen. */
						__( 'Don\'t forget to <a href="%s">enrol your students and trainers</a> via Manage Members.', 'dantian-course-cadence' ),
						esc_url( $classes_url )
					)
				)
			);
		}

		printf(
			'<a href="#dcc-admin-root" class="dcc-skip-link dcc-sr-only-focusable">%s</a><div class="wrap dcc-admin-screen">',
			esc_html__( 'Skip to main content', 'dantian-course-cadence' )
		);
		// R2-12: same breadcrumb every PHP admin page renders — the workspace
		// was the one screen without it.
		AdminPageHelpers::render_breadcrumb( __( 'Timelines & Prompts', 'dantian-course-cadence' ) );
		echo '<div id="dcc-admin-root" tabindex="-1"></div></div>';
	}
}
