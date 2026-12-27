<?php
/**
 * Renders the email-preferences shortcode ([dhcc_email_prefs]) — per-course
 * opt-out toggles, and a trainer's per-kind trainer email toggles — and handles
 * its no-JavaScript POST fallback.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/BaseShortcodeRenderer.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/renderers/AdminPreview.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';

/**
 * Email preferences shortcode renderer.
 */
final class EmailPrefsShortcodeRenderer extends BaseShortcodeRenderer {

	/**
	 * The default notice above the preferences toggles, shared by the page, the settings default and the settings field.
	 *
	 * Informational, not a warning: it informs the choice before the student makes it, and is shown on every visit.
	 *
	 * @since 1.0.0
	 * @return string Translated default notice text.
	 */
	public static function default_notice(): string {
		return __( 'These emails are part of your student support. You can pause or resume them here at any time.', 'dantian-course-cadence' );
	}

	/**
	 * Render the email preferences shortcode.
	 *
	 * Displays per-course toggle switches allowing students to opt out
	 * of guidance emails. Only shows courses the student is enrolled in.
	 *
	 * @since 1.0.0
	 * @param array $atts Shortcode attributes.
	 * @return string Rendered HTML.
	 */
	public function render( array $atts ): string {
		$this->ensure_email_prefs_assets();

		$pairs = [ 'heading' => 'true' ];
		$atts  = shortcode_atts( $pairs, $atts, 'dhcc_email_prefs' );

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return $this->render_login_gate( __( 'Please log in to manage your email preferences.', 'dantian-course-cadence' ) );
		}

		$courses    = $this->get_enrolled_courses_for_user( $user_id );
		$is_trainer = CourseHelper::is_trainer( $user_id );

		if ( empty( $courses ) && ! $is_trainer ) {
			// FR-1 (ruling Q3): an administrator with no enrolments gets the read-only "Preview as"
			// view. The capability is checked here, on every render, before the param is read.
			if ( AdminPreview::may_preview() ) {
				return $this->render_admin_preview( $atts );
			}
			// R-11: this page is about emails, so it does not send someone looking for "guidance here".
			return $this->render_notice( __( 'You have no guidance emails to manage yet. If you expected to receive some, contact your trainer.', 'dantian-course-cadence' ), 'info' );
		}

		// XD-php-002: the auto-save status strings ship only with the rendered form.
		$this->expose_feature_payload( ShortcodeService::FEATURE_EMAIL_PREFS );

		$optout_ids = EmailPrefsAjaxHandler::get_optout_course_ids( $user_id );

		$output  = '<div class="dcc-email-prefs">';
		$output .= $this->render_heading( $atts );
		$output .= $this->render_student_notices( ! empty( $courses ) );

		// Success notice after a no-JS save (POST → Redirect → GET).
		if ( isset( $_GET['dhcc_prefs_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag set by our own post-save redirect; no state change.
			$output .= sprintf(
				'<div class="dcc-notice dcc-notice--success" role="status"><p>%s</p></div>',
				esc_html__( 'Your email preferences have been saved.', 'dantian-course-cadence' )
			);
		}

		// method="post" + a real submit button give the form a no-JavaScript path
		// (WCAG 3.2.2 / H32). With JS, toggles still auto-save via AJAX (the submit
		// button then acts as a redundant explicit save).
		$output .= '<form class="dcc-email-prefs-form" method="post">';
		$output .= wp_nonce_field( 'dhcc_email_prefs', 'dhcc_email_prefs_nonce', true, false );
		// Carry the containing page's permalink so the no-JS POST → redirect lands back here
		// (M-2). wp_get_referer() can't be relied on: the form self-posts, so the referer
		// equals REQUEST_URI and wp_get_referer() returns false → the old code fell through
		// to home_url('/'), dropping the user on the site home with no in-context confirmation.
		$prefs_permalink = (string) get_permalink();
		if ( '' !== $prefs_permalink ) {
			$output .= sprintf(
				'<input type="hidden" name="dhcc_prefs_redirect" value="%s" />',
				esc_url( $prefs_permalink )
			);
		}
		$output .= sprintf(
			'<p class="dcc-email-prefs-hint" hidden>%s</p>',
			esc_html__( 'Changes save automatically.', 'dantian-course-cadence' )
		);

		// S12-02: the rows are one group, and the legend says what a checked box does.
		if ( ! empty( $courses ) ) {
			$output .= sprintf(
				'<fieldset class="dcc-email-prefs-group"><legend>%s</legend>',
				esc_html( CourseHelper::labels()['email_prefs_legend'] )
			);
		}

		foreach ( $courses as $course ) {
			$is_opted_in = ! in_array( $course['id'], $optout_ids, true );
			$checkbox_id = 'dcc-email-pref-' . $course['id'];
			$course_id   = (int) $course['id'];

			// A checked box = opted in. The `name`/`value` carry the state on a
			// no-JS POST; `data-course-id` drives the JS auto-save enhancement.
			$output .= sprintf(
				'<div class="dcc-email-pref-row">
                    <label for="%1$s" class="dcc-email-pref-label">
                        <input type="checkbox" id="%1$s" name="dhcc_email_prefs_courses[]" value="%2$d" class="dcc-email-pref-toggle" data-course-id="%2$d" %3$s />
                        <span>%4$s</span>
                    </label>
                    <span class="dcc-email-pref-status" data-course-id="%2$d" aria-live="polite"></span>
                </div>',
				esc_attr( $checkbox_id ),
				$course_id,
				checked( $is_opted_in, true, false ),
				esc_html( $course['title'] )
			);
		}

		if ( ! empty( $courses ) ) {
			$output .= '</fieldset>';
		}

		if ( $is_trainer ) {
			$output .= $this->render_trainer_section( $user_id );
		}

		$output .= sprintf(
			'<div class="dcc-email-prefs-actions"><button type="submit" name="dhcc_email_prefs_submit" value="1" class="dcc-button dcc-button--primary">%s</button></div>',
			esc_html__( 'Save preferences', 'dantian-course-cadence' )
		);

		$output .= '</form>';
		$output .= '</div>';

		return $output;
	}

	/**
	 * The page heading, unless heading="false".
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Heading HTML, or ''.
	 */
	private function render_heading( array $atts ): string {
		return filter_var( $atts['heading'], FILTER_VALIDATE_BOOLEAN )
			? sprintf( '<h2>%s</h2>', esc_html__( 'Email Preferences', 'dantian-course-cadence' ) )
			: '';
	}

	/**
	 * The intro, the data-use disclosure and the admin-configured notice a student reads above
	 * their choices; shared by the real page and the admin preview, so the preview shows them as
	 * students see them.
	 *
	 * @param bool $has_courses Whether course rows follow (the intro and the notice are about them).
	 * @return string HTML.
	 */
	private function render_student_notices( bool $has_courses ): string {
		$output = '';
		if ( $has_courses ) {
			$output .= sprintf(
				'<p class="dcc-section-description">%s</p>',
				esc_html( CourseHelper::labels()['email_prefs_intro'] )
			);
		}

		// PRIV-M1: in-product transparency notice for the data subject (the student).
		// The admin-side disclosures (readme / Settings → Privacy) never reach the student, who only
		// sees this page. PRIV-M2: built from the same store list as the privacy-policy text
		// (PrivacyDisclosure), so the retention and erasure wording cannot drift from it; the
		// retention window is read from the live option.
		$output .= sprintf(
			'<details class="dcc-email-prefs-disclosure"><summary>%s</summary><ul><li>%s</li></ul></details>',
			esc_html__( 'How we use this data', 'dantian-course-cadence' ),
			implode( '</li><li>', array_map( 'esc_html', PrivacyDisclosure::student_notice_parts() ) )
		);

		$warning_text = get_option( 'dhcc_email_prefs_warning', self::default_notice() );
		if ( $has_courses && '' !== trim( wp_strip_all_tags( $warning_text ) ) ) {
			// S12-06: a persistent, admin-configured advisory is page content, not a live alert.
			// Informational tone, not amber: it is shown before any action.
			$output .= sprintf(
				'<div class="dcc-notice dcc-notice--info"><p>%s</p></div>',
				wp_kses_post( $warning_text )
			);
		}

		return $output;
	}

	/**
	 * The read-only "Preview as" view for an administrator with no enrolments (FR-1, ruling Q3).
	 *
	 * No course picked: the picker. A course picked: the banner and picker, then the page a
	 * student of that course reads, with its row's checkbox disabled and in its default
	 * (subscribed) state. It emits no <form>, no nonce, no named control, no auto-save hooks and
	 * no feature payload, so nothing can be submitted or saved from it; handle_post() and the
	 * AJAX toggle recompute the user's own enrolled set in any case, so a forged request stays a
	 * no-op. The caller has checked AdminPreview::may_preview().
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Rendered HTML.
	 */
	private function render_admin_preview( array $atts ): string {
		$state = AdminPreview::state( new TimelineService() );
		if ( ! $state['courses'] ) {
			return $this->render_notice( AdminPreview::text( AdminPreview::PAGE_PREFS, 'none' ), 'info' );
		}

		$selected = $state['selected'];
		$output   = '<div class="dcc-email-prefs dcc-admin-preview">';
		$output  .= $this->render_heading( $atts );
		$output  .= AdminPreview::chrome( AdminPreview::PAGE_PREFS, $state );
		if ( ! $selected ) {
			return $output . '</div>';
		}

		$output .= $this->render_student_notices( true );
		$output .= sprintf(
			'<fieldset class="dcc-email-prefs-group" disabled><legend>%1$s</legend>
                <div class="dcc-email-pref-row">
                    <label for="%2$s" class="dcc-email-pref-label">
                        <input type="checkbox" id="%2$s" checked disabled />
                        <span>%3$s</span>
                    </label>
                </div>
            </fieldset>',
			esc_html( CourseHelper::labels()['email_prefs_legend'] ),
			esc_attr( 'dcc-email-pref-preview-' . $selected['id'] ),
			esc_html( $selected['title'] )
		);

		return $output . '</div>';
	}

	/**
	 * Render the trainer email choices (PRIV-L4): the disclosure first, then one checkbox per
	 * kind of trainer email, subscribed unless the trainer opted out.
	 *
	 * @param int $user_id Trainer.
	 * @return string HTML.
	 */
	private function render_trainer_section( int $user_id ): string {
		$optout = EmailPrefsAjaxHandler::get_trainer_optout_categories( $user_id );
		$kinds  = [
			EmailPrefsAjaxHandler::TRAINER_WEEKLY_GUIDANCE => __( 'Weekly trainer guidance', 'dantian-course-cadence' ),
			EmailPrefsAjaxHandler::TRAINER_EDIT_REVIEW     => __( 'Edit-review emails (your suggested edit was received, approved or not approved)', 'dantian-course-cadence' ),
		];

		$output  = '<div class="dcc-email-prefs-trainer">';
		$output .= sprintf( '<h3 id="%1$s">%2$s</h3>', esc_attr( EmailPrefsAjaxHandler::TRAINER_SECTION_ID ), esc_html__( 'Trainer emails', 'dantian-course-cadence' ) );
		$output .= sprintf(
			'<p class="dcc-section-description dcc-email-prefs-trainer-disclosure">%s</p>',
			esc_html__( 'These are important operational emails for trainers: the weekly trainer guidance, and the edit-review emails that confirm an edit you suggested was received and tell you whether it was approved or not approved. If you unsubscribe from either, you will no longer receive it on this site, and you may miss the week\'s trainer guidance or the outcome of your suggestions.', 'dantian-course-cadence' )
		);

		// S12-02: the heading stays the deep-link target; the checkboxes are a fieldset whose legend says what checked means.
		$output .= sprintf( '<fieldset class="dcc-email-prefs-group"><legend>%s</legend>', esc_html__( 'Send me each trainer email that is checked', 'dantian-course-cadence' ) );

		foreach ( $kinds as $category => $label ) {
			$is_opted_in = ! in_array( $category, $optout, true );
			$output     .= sprintf(
				'<div class="dcc-email-pref-row">
                    <label for="%1$s" class="dcc-email-pref-label">
                        <input type="checkbox" id="%1$s" name="dhcc_trainer_email_prefs[]" value="%2$s" class="dcc-email-pref-toggle" data-trainer-category="%2$s" %3$s />
                        <span>%4$s</span>
                    </label>
                    <span class="dcc-email-pref-status" data-trainer-category="%2$s" aria-live="polite"></span>
                </div>',
				esc_attr( 'dcc-trainer-email-pref-' . $category ),
				esc_attr( $category ),
				checked( $is_opted_in, true, false ),
				esc_html( $label )
			);
		}

		$output .= '</fieldset>';

		if ( SessionAllocation::offers_trainer_choice() ) {
			$output .= $this->render_trainer_course_modes( $user_id );
		}

		return $output . '</div>';
	}

	/**
	 * Render the trainer's per-course choice (D-09, D-10): one radio group per active cadence,
	 * every week or only the weeks the trainer runs a session. Shown only when Training Hub
	 * publishes the allocation and the site lets trainers choose (D-17).
	 *
	 * @param int $user_id Trainer.
	 * @return string HTML.
	 */
	private function render_trainer_course_modes( int $user_id ): string {
		$courses = SessionAllocation::active_cadences( $user_id );
		$mine    = EmailPrefsAjaxHandler::get_trainer_own_session_courses( $user_id );
		$noun    = CourseHelper::labels()['noun'] ?? '';

		$output  = '<div class="dcc-email-prefs-trainer-sessions">';
		$output .= sprintf( '<h4 id="dcc-trainer-session-weeks">%s</h4>', esc_html__( 'Which weeks of trainer guidance', 'dantian-course-cadence' ) );
		$output .= sprintf(
			'<p class="dcc-section-description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: the entity noun, e.g. "class" or "course" */
					__( 'For each %s you teach that is running now, choose whether you receive the weekly session plan every week, or only in the weeks you run a tutorial or clinic. Notices for the whole class still arrive every week. If you unsubscribe from the weekly trainer guidance above, you receive none, whatever you choose here.', 'dantian-course-cadence' ),
					$noun
				)
			)
		);

		if ( empty( $courses ) ) {
			return $output . sprintf(
				'<p class="dcc-email-prefs-empty">%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: the entity noun, e.g. "class" or "course" */
						__( 'You are not teaching a %s that is running now, so there is nothing to choose yet.', 'dantian-course-cadence' ),
						$noun
					)
				)
			);
		}

		$choices = [
			EmailPrefsAjaxHandler::COURSE_MODE_ALL  => __( 'Every week', 'dantian-course-cadence' ),
			EmailPrefsAjaxHandler::COURSE_MODE_MINE => __( 'Only the weeks I run a tutorial or clinic (notices for the whole class still arrive)', 'dantian-course-cadence' ),
		];

		foreach ( $courses as $course ) {
			$course_id = (int) $course['id'];
			$current   = in_array( $course_id, $mine, true ) ? EmailPrefsAjaxHandler::COURSE_MODE_MINE : EmailPrefsAjaxHandler::COURSE_MODE_ALL;

			$output .= sprintf( '<fieldset class="dcc-email-prefs-group dcc-trainer-course-mode" data-course-id="%1$d"><legend>%2$s</legend>', $course_id, esc_html( $course['title'] ) );
			foreach ( $choices as $value => $label ) {
				$output .= sprintf(
					'<div class="dcc-email-pref-row">
                    <label for="%1$s" class="dcc-email-pref-label">
                        <input type="radio" id="%1$s" name="dhcc_trainer_course_mode[%2$d]" value="%3$s" class="dcc-trainer-course-mode-option" data-course-id="%2$d" %4$s />
                        <span>%5$s</span>
                    </label>
                </div>',
					esc_attr( 'dcc-trainer-course-mode-' . $course_id . '-' . $value ),
					$course_id,
					esc_attr( $value ),
					checked( $current, $value, false ),
					esc_html( $label )
				);
			}
			$output .= sprintf( '<span class="dcc-email-pref-status dcc-trainer-course-mode-status" data-course-id="%d" aria-live="polite"></span></fieldset>', $course_id );
		}

		return $output . '</div>';
	}

	/**
	 * Handle a no-JavaScript submission of the [dhcc_email_prefs] form.
	 *
	 * The form auto-saves each toggle via AJAX when JavaScript is available; this
	 * is the progressive-enhancement fallback so the Save button works without JS
	 * (a11y A-1 / WCAG 3.2.2). Uses POST -> Redirect -> GET to avoid resubmission.
	 */
	public function handle_post(): void {
		if ( ! isset( $_POST['dhcc_email_prefs_submit'] ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			return;
		}
		check_admin_referer( 'dhcc_email_prefs', 'dhcc_email_prefs_nonce' );

		$user_id = get_current_user_id();

		// Recompute the enrolled set server-side so a forged course_id in the POST
		// cannot opt the user in/out of a course they are not enrolled in.
		$enrolled_ids = array_map(
			static fn( array $course ): int => (int) $course['id'],
			$this->get_enrolled_courses_for_user( $user_id )
		);

		$checked = ( isset( $_POST['dhcc_email_prefs_courses'] ) && is_array( $_POST['dhcc_email_prefs_courses'] ) )
			? array_map( 'absint', wp_unslash( $_POST['dhcc_email_prefs_courses'] ) )
			: [];

		// The form only shows the enrolled courses, so it only decides those: checked = opted
		// in, unchecked = opted out. An opt-out for any other course (one the student has left,
		// and may rejoin) is kept, as the AJAX toggle keeps it.
		$opted_in   = array_values( array_intersect( $enrolled_ids, $checked ) );
		$kept       = array_diff( EmailPrefsAjaxHandler::get_optout_course_ids( $user_id ), $enrolled_ids );
		$optout_ids = array_merge( $kept, array_diff( $enrolled_ids, $opted_in ) );

		EmailPrefsAjaxHandler::set_optout_course_ids( $user_id, $optout_ids );

		// The trainer section is shown to trainers only, so only a trainer's choices are read:
		// every kind the form offers and the trainer left unchecked is opted out.
		if ( CourseHelper::is_trainer( $user_id ) ) {
			$trainer_checked = ( isset( $_POST['dhcc_trainer_email_prefs'] ) && is_array( $_POST['dhcc_trainer_email_prefs'] ) )
				? array_map( 'sanitize_key', wp_unslash( $_POST['dhcc_trainer_email_prefs'] ) )
				: [];
			EmailPrefsAjaxHandler::set_trainer_optout_categories(
				$user_id,
				array_diff( EmailPrefsAjaxHandler::TRAINER_CATEGORIES, $trainer_checked )
			);

			// The per-course choice (D-09): the form shows only the trainer's active cadences
			// (recomputed here, so a forged course id decides nothing), so it decides only those.
			// A choice stored for any other course is kept, as the AJAX save keeps it.
			if ( SessionAllocation::offers_trainer_choice() ) {
				$shown  = array_map( static fn( array $c ): int => (int) $c['id'], SessionAllocation::active_cadences( $user_id ) );
				$posted = ( isset( $_POST['dhcc_trainer_course_mode'] ) && is_array( $_POST['dhcc_trainer_course_mode'] ) )
					? array_map( 'sanitize_key', wp_unslash( $_POST['dhcc_trainer_course_mode'] ) )
					: [];
				$chosen = [];
				foreach ( $shown as $course_id ) {
					if ( EmailPrefsAjaxHandler::COURSE_MODE_MINE === ( $posted[ $course_id ] ?? '' ) ) {
						$chosen[] = $course_id;
					}
				}
				EmailPrefsAjaxHandler::set_trainer_own_session_courses(
					$user_id,
					array_merge( array_diff( EmailPrefsAjaxHandler::get_trainer_own_session_courses( $user_id ), $shown ), $chosen )
				);
			}
		}

		// Prefer the containing page's permalink carried in the form (M-2) — deterministic,
		// and validated to a local URL. Fall back to the referer, then the site home.
		$redirect = '';
		if ( isset( $_POST['dhcc_prefs_redirect'] ) && is_string( $_POST['dhcc_prefs_redirect'] ) ) {
			$redirect = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['dhcc_prefs_redirect'] ) ), '' );
		}
		if ( '' === $redirect ) {
			$redirect = wp_get_referer();
		}
		if ( ! $redirect ) {
			$redirect = home_url( '/' );
		}
		wp_safe_redirect( add_query_arg( 'dhcc_prefs_saved', '1', remove_query_arg( 'dhcc_prefs_saved', $redirect ) ) );
		exit;
	}
}
