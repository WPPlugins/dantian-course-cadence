<?php
/**
 * Registers the front-facing shortcodes and their frontend assets, delegating
 * all rendering to dedicated renderer classes (student, trainer, email-prefs).
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptEditRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/BaseShortcodeRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/NavigationRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/PromptRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/StudentShortcodeRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/TrainerShortcodeRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/ThisWeekShortcodeRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/EmailPrefsShortcodeRenderer.php';

/**
 * Shortcode service.
 */
final class ShortcodeService {
	/**
	 * Timeline service.
	 *
	 * @var TimelineService
	 */
	private TimelineService $timeline_service;
	/**
	 * Prompt service.
	 *
	 * @var PromptService
	 */
	private PromptService $prompt_service;
	/**
	 * Email tracking service.
	 *
	 * @var EmailTrackingService
	 */
	private EmailTrackingService $email_tracking_service;
	/**
	 * Prompt edit repo.
	 *
	 * @var PromptEditRepository
	 */
	private PromptEditRepository $prompt_edit_repo;
	/**
	 * Navigation renderer.
	 *
	 * @var NavigationRenderer
	 */
	private NavigationRenderer $nav_renderer;
	/**
	 * Prompt renderer.
	 *
	 * @var PromptRenderer
	 */
	private PromptRenderer $prompt_renderer;
	/**
	 * Student shortcode renderer.
	 *
	 * @var StudentShortcodeRenderer
	 */
	private StudentShortcodeRenderer $student_renderer;
	/**
	 * Trainer shortcode renderer.
	 *
	 * @var TrainerShortcodeRenderer
	 */
	private TrainerShortcodeRenderer $trainer_renderer;
	/**
	 * Email preferences shortcode renderer.
	 *
	 * @var EmailPrefsShortcodeRenderer
	 */
	private EmailPrefsShortcodeRenderer $email_prefs_renderer;
	/**
	 * This-week block renderer.
	 *
	 * @var ThisWeekShortcodeRenderer
	 */
	private ThisWeekShortcodeRenderer $this_week_renderer;
	public const FRONTEND_STYLE = 'dhcc-guidance-frontend-style';

	/**
	 * The shortcode tags this service registers.
	 *
	 * @var string[]
	 */
	public const TAGS = [ 'dhcc_student', 'dhcc_trainer_edit', 'dhcc_email_prefs', 'dhcc_this_week' ];

	/**
	 * Features whose payload rides in the dhcc-config island (XD-php-002): the trainer
	 * interface (edit nonce + edit-suggestion strings) and the email-preferences form
	 * (auto-save status strings).
	 */
	public const FEATURE_TRAINER     = 'trainer';
	public const FEATURE_EMAIL_PREFS = 'email_prefs';

	/**
	 * Features rendered on the current request, keyed by feature id. The island prints
	 * in the footer, after every shortcode has rendered.
	 *
	 * @var array<string,true>
	 */
	private static array $rendered_features = [];

	/**
	 * Record that a feature rendered, so frontend_module_data() includes its payload.
	 *
	 * @param string $feature A self::FEATURE_* id.
	 */
	public static function mark_feature_rendered( string $feature ): void {
		self::$rendered_features[ $feature ] = true;
	}

	/**
	 * Frontend Script Module graph: id => [ source path (relative to plugin dir),
	 * dependency module ids ]. Registered as native WordPress Script Modules
	 * (WP 6.7+) with bare-specifier imports resolved at runtime via the emitted
	 * import map. The build (build-js.sh → build-modules.sh) minifies each file
	 * in place to a `.min.js` sibling — per-file, never bundled, so a version
	 * bump cache-busts every module and shared modules stay single-instance.
	 *
	 * @var array<string, array{0:string,1:string[]}>
	 */
	private const FRONTEND_MODULES = [
		'dhcc-config'               => [ 'src/js/core/config.js', [] ],
		'dhcc-api'                  => [ 'src/js/utils/api.js', [] ],
		'dhcc-dom'                  => [ 'src/js/utils/dom.js', [] ],
		'dhcc-modal-manager'        => [ 'src/js/utils/modal-manager.js', [ 'dhcc-dom' ] ],
		'dhcc-view-mode'            => [ 'src/js/modules/view-mode.js', [ 'dhcc-dom', 'dhcc-api', 'dhcc-config' ] ],
		'dhcc-guidance-search'      => [ 'src/js/modules/guidance-search.js', [ 'dhcc-config', 'dhcc-api', 'dhcc-dom' ] ],
		'dhcc-edit-suggestions'     => [ 'src/js/modules/edit-suggestions.js', [ 'dhcc-dom', 'dhcc-api', 'dhcc-config', 'dhcc-modal-manager' ] ],
		'dhcc-email-prefs'          => [ 'src/js/modules/email-prefs.js', [ 'dhcc-config', 'dhcc-api' ] ],
		'dhcc-frontend'             => [ 'src/js/frontend-new.js', [ 'dhcc-view-mode', 'dhcc-edit-suggestions', 'dhcc-guidance-search' ] ],
		'dhcc-frontend-email-prefs' => [ 'src/js/frontend-email-prefs.js', [ 'dhcc-email-prefs' ] ],
	];

	/**
	 * The shared timeline/prompt services and the prompt + navigation renderers behind the
	 * student and trainer renderers, built once on the first guidance render of the request.
	 *
	 * PERF-28(b): this service is constructed on every front-end and AJAX request to register
	 * its shortcodes, and most of those requests render none, so nothing is built up front.
	 * An uninitialized typed property is not isset(), which is the "not built yet" test.
	 *
	 * @return void
	 */
	private function boot_guidance_graph(): void {
		if ( isset( $this->nav_renderer ) ) {
			return;
		}
		$this->timeline_service = new TimelineService();
		$this->prompt_service   = new PromptService();
		$this->prompt_edit_repo = new PromptEditRepository();
		$this->prompt_renderer  = new PromptRenderer( $this->prompt_service, $this->prompt_edit_repo );
		$this->nav_renderer     = new NavigationRenderer( $this->timeline_service, $this->prompt_service );
	}

	/**
	 * The [dhcc_student] renderer, built on first use.
	 *
	 * @return StudentShortcodeRenderer
	 */
	private function student_renderer(): StudentShortcodeRenderer {
		if ( ! isset( $this->student_renderer ) ) {
			$this->boot_guidance_graph();
			$this->student_renderer = new StudentShortcodeRenderer( $this->timeline_service, $this->prompt_service, $this->prompt_renderer, $this->nav_renderer );
		}
		return $this->student_renderer;
	}

	/**
	 * The [dhcc_trainer_edit] renderer, built on first use.
	 *
	 * @return TrainerShortcodeRenderer
	 */
	private function trainer_renderer(): TrainerShortcodeRenderer {
		if ( ! isset( $this->trainer_renderer ) ) {
			$this->boot_guidance_graph();
			$this->email_tracking_service = new EmailTrackingService();
			$this->trainer_renderer       = new TrainerShortcodeRenderer( $this->timeline_service, $this->prompt_service, $this->email_tracking_service, $this->prompt_renderer, $this->nav_renderer );
		}
		return $this->trainer_renderer;
	}

	/**
	 * The [dhcc_this_week] renderer, built on first use.
	 *
	 * @return ThisWeekShortcodeRenderer
	 */
	private function this_week_renderer(): ThisWeekShortcodeRenderer {
		if ( ! isset( $this->this_week_renderer ) ) {
			$this->boot_guidance_graph();
			$this->this_week_renderer = new ThisWeekShortcodeRenderer( $this->timeline_service, $this->prompt_service );
		}
		return $this->this_week_renderer;
	}

	/**
	 * The [dhcc_email_prefs] renderer (and its no-JS POST handler), built on first use.
	 *
	 * @return EmailPrefsShortcodeRenderer
	 */
	private function email_prefs_renderer(): EmailPrefsShortcodeRenderer {
		if ( ! isset( $this->email_prefs_renderer ) ) {
			$this->email_prefs_renderer = new EmailPrefsShortcodeRenderer();
		}
		return $this->email_prefs_renderer;
	}

	/**
	 * Register frontend shortcodes.
	 */
	public function register_shortcodes(): void {
		$shortcodes = [
			'dhcc_student'      => fn( $atts ) => wp_kses( $this->student_renderer()->render( $atts ), OutputKses::frontend() ),
			'dhcc_trainer_edit' => fn( $atts ) => wp_kses( $this->trainer_renderer()->render( $atts ), OutputKses::frontend() ),
			'dhcc_email_prefs'  => fn( $atts ) => wp_kses( $this->email_prefs_renderer()->render( $atts ), OutputKses::frontend() ),
			'dhcc_this_week'    => fn( $atts ) => wp_kses( $this->this_week_renderer()->render( is_array( $atts ) ? $atts : [] ), OutputKses::frontend() ),
		];
		foreach ( $shortcodes as $tag => $callback ) {
			add_shortcode( $tag, $callback );
		}

		// No-JavaScript fallback handler for the [dhcc_email_prefs] form
		// (a11y A-1 / WCAG 3.2.2 — the form must be usable without JS).
		add_action( 'template_redirect', fn() => $this->email_prefs_renderer()->handle_post() );

		// Front-end dark mode opt-in (T0019, D0038): the stylesheet's OS-preference
		// branch is gated on this body class, so dark mode never follows the device
		// until an administrator turns the setting on.
		add_filter( 'body_class', [ $this, 'dark_mode_body_class' ] );
	}

	/**
	 * Add `dcc-dark-mode-enabled` to the front-end body classes when the
	 * Appearance → Dark Mode setting is on (default off).
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public function dark_mode_body_class( array $classes ): array {
		if ( 'yes' === get_option( 'dhcc_dark_mode', 'no' ) ) {
			$classes[] = 'dcc-dark-mode-enabled';
		}

		return $classes;
	}

	/**
	 * Register frontend assets for shortcode rendering.
	 */
	public function register_assets(): void {
		// PERFORMANCE: Register everything, but enqueue only the stylesheet and only on a page
		// that carries one of the shortcodes. The Script Modules and the config island are
		// enqueued when a shortcode actually renders (ensure_*_assets).
		if ( ! wp_style_is( self::FRONTEND_STYLE, 'registered' ) ) {
			$this->register_frontend_assets();
		}

		// Runs whether or not this request registered the style: it may already be registered.
		if ( $this->page_has_shortcode() ) {
			wp_enqueue_style( self::FRONTEND_STYLE );
		}
	}

	/**
	 * Whether the queried singular post's content carries one of the plugin's shortcodes.
	 *
	 * Lets the stylesheet print in the head on classic themes; widgets, page builders and
	 * template parts still enqueue it at render time (ensure_*_assets, idempotent). The
	 * shortcodes are registered on plugins_loaded, so has_shortcode() sees them here (it
	 * would not in cron, where nothing registers them).
	 */
	private function page_has_shortcode(): bool {
		if ( ! is_singular() ) {
			return false;
		}

		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		foreach ( self::TAGS as $tag ) {
			if ( has_shortcode( $post->post_content, $tag ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Register the frontend stylesheet and the Script Module graph (no enqueue).
	 */
	private function register_frontend_assets(): void {
		if ( AssetHelper::per_file_versions() ) {
			$debug_style_path = 'src/css/frontend.css';
			$prod_style_path  = file_exists( DHCC_PLUGIN_DIR . '/build/frontend.min.css' ) ? 'build/frontend.min.css' : 'build/frontend.css';
			$style_path       = ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( DHCC_PLUGIN_DIR . '/' . $debug_style_path ) )
				? $debug_style_path
				: $prod_style_path;
		} else {
			// Build-stamp mode: trust the shipped minified stylesheet, no existence probes.
			$style_path = 'build/frontend.min.css';
		}
		$style_version = AssetHelper::version( $style_path );

		wp_register_style(
			self::FRONTEND_STYLE,
			plugins_url( $style_path, DHCC_PLUGIN_FILE ),
			[],
			$style_version
		);

		// Frontend JS ships as native WordPress Script Modules (WP 6.7+). Register
		// the whole graph here; sites enqueue an entry by id at shortcode-render
		// time (ensure_*_assets). WordPress emits the import map that resolves the
		// bare-specifier imports, so per-file modules cache-bust on version change
		// and shared modules load once. Localized data + i18n strings reach the
		// modules via the native `script_module_data_dhcc-config` filter — no
		// classic localize handle, no wp_set_script_translations, no window global.
		foreach ( self::FRONTEND_MODULES as $module_id => $definition ) {
			list( $src_rel, $deps )          = $definition;
			list( $module_url, $module_ver ) = $this->module_asset( $src_rel );
			wp_register_script_module( $module_id, $module_url, $deps, $module_ver );
		}

		add_filter( 'script_module_data_dhcc-config', [ $this, 'frontend_module_data' ] );
	}

	/**
	 * Resolve a Script Module source path to its asset URL and version.
	 *
	 * Serves the per-file minified `.min.js` sibling in production, or the raw
	 * source module under WP_DEBUG. Both carry identical bare-specifier imports,
	 * so the import map resolves either form. Version comes from AssetHelper (the
	 * file mtime in per-file mode, the build-stamp otherwise) so a rebuild or a new
	 * zip busts the per-module import-map URL.
	 *
	 * @param string $src_rel Source path relative to the plugin dir (the `.js`).
	 * @return array{0:string,1:string} [ asset URL, version ].
	 */
	private function module_asset( string $src_rel ): array {
		$min_rel = (string) preg_replace( '/\.js$/', '.min.js', $src_rel );

		// Build-stamp mode: the dist ships every `.min.js` (.distignore re-includes them), so use it
		// without probing the filesystem. Per-file mode keeps the existence fallback below.
		if ( ! AssetHelper::per_file_versions() ) {
			return [ plugins_url( $min_rel, DHCC_PLUGIN_FILE ), AssetHelper::version( $min_rel ) ];
		}

		$prefer_min = ! ( defined( 'WP_DEBUG' ) && WP_DEBUG );
		$min_exists = file_exists( DHCC_PLUGIN_DIR . '/' . $min_rel );
		$src_exists = file_exists( DHCC_PLUGIN_DIR . '/' . $src_rel );

		// Serve the preferred form, but ALWAYS fall back to whichever form was
		// actually shipped. The dist zip ships only the minified modules
		// (.distignore re-includes src/js/**/*.min.js, excludes raw source), so on
		// a WP_DEBUG install — where readable source is preferred — the raw .js is
		// absent. Without this existence fallback the import map would point at a
		// 404 and the ENTIRE frontend module graph fails to load on every WP_DEBUG
		// site (JS-BLOCK-01 follow-up: the .min.js shipping fix alone was not enough
		// because this resolver assumed raw source is always present).
		if ( $prefer_min ) {
			$rel = $min_exists ? $min_rel : $src_rel;
		} else {
			$rel = $src_exists ? $src_rel : $min_rel;
		}

		$version = AssetHelper::version( $rel );
		return [ plugins_url( $rel, DHCC_PLUGIN_FILE ), $version ];
	}

	/**
	 * Provide localized data + translated strings to the frontend module graph.
	 *
	 * Hooked on `script_module_data_dhcc-config`; WordPress serializes the return
	 * value into a `<script type="application/json" id="wp-script-module-data-dhcc-config">`
	 * island that `dhcc-config` reads at runtime. All user-facing strings are
	 * translated here in PHP (the frontend has no wp.i18n), replacing the JS-side
	 * `window.wp.i18n.__()` calls formerly in edit-suggestions. (History is now a
	 * native <details> disclosure — its labels are server-rendered, not islanded.)
	 *
	 * @param array<string,mixed> $data Existing module data (from earlier filters).
	 * @return array<string,mixed> Frontend configuration and strings.
	 */
	public function frontend_module_data( array $data ): array {
		// Base keys every page that loads the module graph needs (search + week label).
		$payload = [
			'ajaxUrl'               => admin_url( 'admin-ajax.php' ),
			// Week label template; the module substitutes the number for %d (same msgid as the server-rendered results).
			/* translators: %d: week number */
			'weekLabelTemplate'     => __( 'Week %d', 'dantian-course-cadence' ),
			'searchingText'         => __( 'Searching…', 'dantian-course-cadence' ),
			'noResultsText'         => __( 'No results in this week or earlier weeks.', 'dantian-course-cadence' ),
			'searchError'           => __( 'Search failed. Please try again.', 'dantian-course-cadence' ),
			// R-32: what every request on the page shows for a lapsed session.
			'sessionExpiredMessage' => __( 'Your session has expired. Reload the page and try again.', 'dantian-course-cadence' ),
		];

		// XD-php-002: the rest ships only for the features that rendered on this page.
		if ( isset( self::$rendered_features[ self::FEATURE_TRAINER ] ) ) {
			$payload += [
				'nonce'               => wp_create_nonce( 'dhcc_trainer_edit' ),
				// Strings moved out of JS (formerly window.wp.i18n.__).
				'submitLabel'         => __( 'Submit Suggestion', 'dantian-course-cadence' ),
				'submittingLabel'     => __( 'Submitting…', 'dantian-course-cadence' ),
				'submittedLabel'      => __( 'Submitted ✓', 'dantian-course-cadence' ),
				'submitSuccess'       => __( 'Your edit suggestion has been submitted for review.', 'dantian-course-cadence' ),
				'submitError'         => __( 'Failed to submit suggestion.', 'dantian-course-cadence' ),
				'subjectRequired'     => __( 'Subject is required.', 'dantian-course-cadence' ),
				'bodyRequired'        => __( 'Body is required.', 'dantian-course-cadence' ),
				'reasonRequired'      => __( 'Please provide a reason for this change.', 'dantian-course-cadence' ),
				// M3: optimistic on-page feedback after an edit-suggestion submit.
				'pendingBadge'        => __( 'Edit Pending', 'dantian-course-cadence' ),
				'pendingNotice'       => __( 'Suggestion pending review', 'dantian-course-cadence' ),
				// R2-09: the button relabel once the trainer has a suggestion pending on the prompt.
				'suggestAnotherLabel' => __( 'Suggest another edit', 'dantian-course-cadence' ),
				/* translators: %s: prompt subject */
				'suggestAnotherAria'  => __( 'Suggest another edit to guidance: %s', 'dantian-course-cadence' ),
				// R-32: what the request layer shows for an unreachable server.
				'networkMessage'      => __( 'Could not reach the server. Check your connection and try again.', 'dantian-course-cadence' ),
				'timeoutMessage'      => __( 'The server has not answered. Your suggestion may have been sent: reload the page to check before you try again.', 'dantian-course-cadence' ),
			];
		}

		if ( isset( self::$rendered_features[ self::FEATURE_EMAIL_PREFS ] ) ) {
			// Email Preferences auto-save status strings (read via i18n.* paths).
			$payload['i18n'] = [
				'subscribing'   => __( 'Subscribing…', 'dantian-course-cadence' ),
				'unsubscribing' => __( 'Unsubscribing…', 'dantian-course-cadence' ),
				'saved'         => __( 'Saved', 'dantian-course-cadence' ),
				'saveFailed'    => __( 'Could not save. Please try again.', 'dantian-course-cadence' ),
				'saving'        => __( 'Saving…', 'dantian-course-cadence' ),
			];
		}

		return array_merge( $data, $payload );
	}
}
