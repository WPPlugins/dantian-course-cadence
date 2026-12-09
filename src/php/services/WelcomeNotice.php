<?php
/**
 * First-activation cue: points a new admin at Course Cadence → Overview.
 *
 * No wizard, no redirect, no nag. After a FIRST activation the plugin row on Plugins carries a
 * "Get started" link and one dismissible notice links to Overview. The cue is retired for good as
 * soon as the admin reaches Overview or dismisses the notice, and a later deactivate → activate
 * never brings it back.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Welcome notice.
 */
final class WelcomeNotice {
	/**
	 * Lifecycle option: 'pending' (armed, not yet seen) or 'seen' (retired).
	 *
	 * The option is never deleted by the cue itself — its mere existence is the "this install has
	 * already had its first activation" marker, so add_option() on re-activation is a no-op.
	 */
	public const OPTION = 'dhcc_welcome_state';

	private const STATE_PENDING = 'pending';
	private const STATE_SEEN    = 'seen';
	private const AJAX_ACTION   = 'dhcc_dismiss_welcome';
	private const NONCE_ACTION  = 'dhcc_dismiss_welcome';
	private const OVERVIEW_PAGE = 'dantian-course-cadence';
	private const OVERVIEW_HOOK = 'toplevel_page_dantian-course-cadence';

	/**
	 * Arm the cue. Called from Activation::run().
	 *
	 * Armed only on a genuine first activation; add_option() leaves an existing value (pending or
	 * seen) untouched, so a re-activation can never re-arm a retired cue.
	 *
	 * @param bool $is_first_install True when no schema version had been recorded before this run.
	 */
	public static function arm( bool $is_first_install ): void {
		if ( ! $is_first_install ) {
			return;
		}
		add_option( self::OPTION, self::STATE_PENDING, '', true );
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_filter( 'plugin_action_links_' . plugin_basename( DHCC_PLUGIN_FILE ), [ $this, 'add_action_link' ] );
		add_action( 'admin_notices', [ $this, 'render_notice' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'load-' . self::OVERVIEW_HOOK, [ $this, 'retire' ] );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ $this, 'handle_dismiss' ] );
	}

	/**
	 * Overview URL.
	 */
	private function overview_url(): string {
		return admin_url( 'admin.php?page=' . self::OVERVIEW_PAGE );
	}

	/**
	 * Prepend a "Get started" link to the plugin row on Plugins.
	 *
	 * @param mixed $links Existing action links.
	 * @return mixed
	 */
	public function add_action_link( $links ) {
		if ( ! is_array( $links ) || ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		$get_started = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $this->overview_url() ),
			esc_html__( 'Get started', 'dantian-course-cadence' )
		);
		return array_merge( [ 'dhcc_get_started' => $get_started ], $links );
	}

	/**
	 * Whether the one-time cue applies to this request.
	 *
	 * The single predicate behind both the markup and its script: the cue is pending, the viewer
	 * can act on it, and this is one of the screens in self::is_cue_screen() (Overview excluded:
	 * reaching Overview is what retires it).
	 */
	private function should_show(): bool {
		// Capability first, so the state is read only for the viewers it can matter to
		// (PERF-28d). The option is autoloaded (R-26): the read is served from alloptions.
		if ( ! current_user_can( 'manage_options' ) || self::STATE_PENDING !== get_option( self::OPTION ) ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen instanceof \WP_Screen && self::is_cue_screen( $screen->id );
	}

	/**
	 * Whether a screen may carry the cue (WordPress.org Guideline 11).
	 *
	 * Only the Dashboard, the Plugins screen and the plugin's own screens other than Overview:
	 * the cue never follows the admin across the rest of wp-admin.
	 *
	 * @param string $screen_id WP_Screen id.
	 */
	public static function is_cue_screen( string $screen_id ): bool {
		if ( self::OVERVIEW_HOOK === $screen_id ) {
			return false;
		}
		if ( in_array( $screen_id, [ 'dashboard', 'plugins' ], true ) ) {
			return true;
		}
		return false !== strpos( $screen_id, 'dantian-course-cadence' );
	}

	/**
	 * Print the one-time cue.
	 */
	public function render_notice(): void {
		if ( ! $this->should_show() ) {
			return;
		}

		printf(
			'<div class="notice notice-info is-dismissible dcc-welcome-notice"><p><strong>%s</strong> <a href="%s">%s</a></p></div>',
			esc_html__( 'Course Cadence is active.', 'dantian-course-cadence' ),
			esc_url( $this->overview_url() ),
			esc_html__( 'Get started with Course Cadence →', 'dantian-course-cadence' )
		);
	}

	/**
	 * Enqueue the dismissal script module while the cue is showing.
	 *
	 * Core's is-dismissible only hides the notice for this page view; the module persists the
	 * dismissal over AJAX. The action, nonce and AJAX URL arrive in the module's data island.
	 */
	public function enqueue_assets(): void {
		if ( ! $this->should_show() ) {
			return;
		}

		$js_path = 'build/welcome-notice.js';
		wp_register_script_module(
			'dhcc-welcome-notice',
			plugins_url( $js_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $js_path )
		);
		add_filter( 'script_module_data_dhcc-welcome-notice', [ $this, 'module_data' ] );
		wp_enqueue_script_module( 'dhcc-welcome-notice' );
	}

	/**
	 * Data island for the dhcc-welcome-notice Script Module.
	 *
	 * @param array $data Existing module data.
	 * @return array
	 */
	public function module_data( array $data ): array {
		$data['action']  = self::AJAX_ACTION;
		$data['nonce']   = wp_create_nonce( self::NONCE_ACTION );
		$data['ajaxUrl'] = admin_url( 'admin-ajax.php' );
		return $data;
	}

	/**
	 * Retire the cue (admin reached Overview).
	 */
	public function retire(): void {
		if ( current_user_can( 'manage_options' ) && self::STATE_PENDING === get_option( self::OPTION ) ) {
			update_option( self::OPTION, self::STATE_SEEN, true );
		}
	}

	/**
	 * AJAX: persist dismissal.
	 */
	public function handle_dismiss(): void {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		update_option( self::OPTION, self::STATE_SEEN, true );
		wp_send_json_success();
	}
}
