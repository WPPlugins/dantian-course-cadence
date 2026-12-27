<?php
/**
 * Shared base for the frontend shortcode renderers.
 *
 * Holds the HTML/notice helpers, course-id resolution, enrolment lookup, and
 * the lazy frontend-asset enqueuers used across the student, trainer, and
 * email-preferences renderers. Asset *registration* lives on ShortcodeService
 * (the orchestrator); this base only enqueues already-registered handles at
 * render time.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base shortcode renderer.
 */
abstract class BaseShortcodeRenderer {

	/**
	 * Ensure the guidance-display frontend assets are enqueued.
	 *
	 * PERFORMANCE: Only enqueue when a shortcode is actually rendered.
	 */
	protected function ensure_frontend_assets(): void {
		if ( ! wp_style_is( ShortcodeService::FRONTEND_STYLE, 'enqueued' ) ) {
			wp_enqueue_style( ShortcodeService::FRONTEND_STYLE );
		}

		// Enqueue the guidance-display entry module. wp_enqueue_script_module is
		// idempotent, so repeated shortcodes on one page enqueue it once.
		wp_enqueue_script_module( 'dhcc-frontend' );
	}

	/**
	 * Ensure the frontend stylesheet, and nothing else, is enqueued.
	 *
	 * For a block that is plain server-rendered markup (no script, no config island), so a page
	 * carrying only it loads no JavaScript.
	 */
	protected function ensure_frontend_style(): void {
		if ( ! wp_style_is( ShortcodeService::FRONTEND_STYLE, 'enqueued' ) ) {
			wp_enqueue_style( ShortcodeService::FRONTEND_STYLE );
		}
	}

	/**
	 * Ensure the email-preferences frontend assets are enqueued.
	 *
	 * PERF-2026-04: loads only the email-prefs script instead of the full
	 * guidance-display module set.
	 */
	protected function ensure_email_prefs_assets(): void {
		if ( ! wp_style_is( ShortcodeService::FRONTEND_STYLE, 'enqueued' ) ) {
			wp_enqueue_style( ShortcodeService::FRONTEND_STYLE );
		}

		// Lighter, separate entry for the email-preferences page (PERF-2026-04).
		wp_enqueue_script_module( 'dhcc-frontend-email-prefs' );
	}

	/**
	 * Mark a feature as rendered so the dhcc-config island carries its payload.
	 *
	 * @param string $feature A ShortcodeService::FEATURE_* constant.
	 */
	protected function expose_feature_payload( string $feature ): void {
		ShortcodeService::mark_feature_rendered( $feature );
	}

	/**
	 * Render notice.
	 *
	 * @param string $message Message.
	 * @param string $type Type.
	 */
	protected function render_notice( string $message, string $type = 'info' ): string {
		$class = 'dcc-shortcode-notice dcc-notice dcc-notice--' . sanitize_html_class( $type );
		return sprintf( '<div class="%s" role="status">%s</div>', esc_attr( $class ), wp_kses_post( $message ) );
	}

	/**
	 * Render a logged-out gate with a login link that returns to the current view.
	 *
	 * An email deep-link (e.g. ?dhcc_week=3) can drop a logged-out visitor onto any
	 * guidance shortcode; without a login CTA that is a dead end. Build a wp_login_url()
	 * whose redirect target is the current request (query string — and therefore dhcc_week —
	 * intact) so they land back on the same view post-login. render_notice() passes $message
	 * through wp_kses_post() (permits <a href>); the href is esc_url()'d and the label
	 * esc_html()'d, so no unescaped data reaches output.
	 *
	 * @param string $message   Lead sentence (already translated), e.g. "Please log in to view your guidance.".
	 * @param string $link_text Login link label (already translated). Empty → a generic "Log in".
	 * @return string Notice HTML including a login link.
	 */
	protected function render_login_gate( string $message, string $link_text = '' ): string {
		$login_url = wp_login_url( $this->current_request_url() );

		if ( '' === $link_text ) {
			$link_text = __( 'Log in', 'dantian-course-cadence' );
		}

		$body = sprintf(
			'%s <a class="dcc-button dcc-button--small" href="%s">%s</a>',
			esc_html( $message ),
			esc_url( $login_url ),
			esc_html( $link_text )
		);

		return $this->render_notice( $body, 'warning' );
	}

	/**
	 * The current request as an absolute URL on this site, for a post-login return target.
	 *
	 * REQUEST_URI already carries the home path, so appending it to home_url() would repeat the
	 * subdirectory of a subdirectory install. The URL is rebuilt from home's own origin (scheme,
	 * host, port) plus the raw request path and query; HTTP_HOST is client-controlled and is never
	 * used. wp_validate_redirect() is the final gate, falling back to the home page.
	 *
	 * @return string Absolute same-site URL, or the home URL when the request cannot be resolved.
	 */
	private function current_request_url(): string {
		$fallback    = home_url( '/' );
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$home        = wp_parse_url( home_url() );

		if ( '' === $request_uri || '/' !== $request_uri[0] || empty( $home['scheme'] ) || empty( $home['host'] ) ) {
			return $fallback;
		}

		$origin = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );

		return wp_validate_redirect( $origin . $request_uri, $fallback );
	}

	/**
	 * Resolve course id.
	 *
	 * @param array $atts Atts.
	 */
	protected function resolve_course_id( array $atts ): int {
		$course_id = absint( $atts['course_id'] ?? 0 );

		if ( $course_id > 0 ) {
			return $course_id;
		}

		return (int) apply_filters( 'dantian_course_cadence_student_shortcode_default_course_id', 0, $atts );
	}

	/**
	 * Returns courses the given user is enrolled in as plain arrays, using the
	 * active LMS provider. Works with Tutor LMS, LifterLMS, and Native.
	 *
	 * @param int $user_id WP user ID.
	 * @return array<int, array{id:int, title:string}>
	 */
	protected function get_enrolled_courses_for_user( int $user_id ): array {
		$provider = Providers\LmsProviderRegistry::active();
		if ( ! $provider ) {
			return [];
		}
		// PERF-A: one provider query instead of get_courses() + per-course
		// is_user_enrolled() (the N+1 over all published courses).
		return $provider->get_enrolled_courses( $user_id );
	}
}
