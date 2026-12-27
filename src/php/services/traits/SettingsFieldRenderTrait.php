<?php
/**
 * Settings field render methods for SettingsService.
 *
 * Holds the per-field renderers wired into the WordPress Settings API via
 * add_settings_field(). Composed into SettingsService; the field callbacks
 * resolve against the live instance at hook-fire time.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CronScheduler.php';

/**
 * Settings field render trait.
 */
trait SettingsFieldRenderTrait {

	/**
	 * The id of a field's help text, so its control can name it in aria-describedby.
	 *
	 * @param string $field_id Control id (or option name) the help text belongs to.
	 * @param string $part     Optional part, when one control has several descriptions or one
	 *                         description per radio option.
	 */
	private function description_id( string $field_id, string $part = '' ): string {
		return $field_id . ( '' === $part ? '' : '_' . $part ) . '_description';
	}

	/**
	 * Print a field's help text with an id its control can reference (S13-06).
	 *
	 * @param string $field_id Control id (or option name) the help text belongs to.
	 * @param string $html     Help text, already escaped by the caller; only <strong> survives the final kses pass.
	 * @param string $part     Optional part, see description_id().
	 */
	private function render_description( string $field_id, string $html, string $part = '' ): void {
		printf(
			'<p class="description" id="%1$s">%2$s</p>',
			esc_attr( $this->description_id( $field_id, $part ) ),
			wp_kses( $html, [ 'strong' => [] ] )
		);
	}

	/**
	 * Render consolidation field.
	 */
	public function render_consolidation_field(): void {
		$value = get_option( 'dhcc_email_consolidate', 'consolidated' );
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Email consolidation', 'dantian-course-cadence' ); ?></legend>
			<label>
				<input type="radio" name="dhcc_email_consolidate" value="consolidated" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_consolidate', 'consolidated' ) ); ?>" <?php checked( $value, 'consolidated' ); ?> />
				<?php esc_html_e( 'Consolidated (recommended)', 'dantian-course-cadence' ); ?>
			</label>
			<?php $this->render_description( 'dhcc_email_consolidate', esc_html__( 'Students with more than one enrolment receive one combined email per week. Reduces inbox clutter and cognitive overload.', 'dantian-course-cadence' ), 'consolidated' ); ?>
			<br><br>
			<label>
				<input type="radio" name="dhcc_email_consolidate" value="individual" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_consolidate', 'individual' ) ); ?>" <?php checked( $value, 'individual' ); ?> />
				<?php esc_html_e( 'Individual per enrolment', 'dantian-course-cadence' ); ?>
			</label>
			<?php $this->render_description( 'dhcc_email_consolidate', esc_html__( 'Students receive a separate email for each enrolment they have. Useful if the enrolments have very different audiences.', 'dantian-course-cadence' ), 'individual' ); ?>
		</fieldset>
		<?php
	}

	/**
	 * Render day field.
	 */
	public function render_day_field(): void {
		$value = CronScheduler::get_dispatch_day();
		$days  = [
			'monday'    => __( 'Monday', 'dantian-course-cadence' ),
			'tuesday'   => __( 'Tuesday', 'dantian-course-cadence' ),
			'wednesday' => __( 'Wednesday', 'dantian-course-cadence' ),
			'thursday'  => __( 'Thursday', 'dantian-course-cadence' ),
			'friday'    => __( 'Friday', 'dantian-course-cadence' ),
			'saturday'  => __( 'Saturday', 'dantian-course-cadence' ),
			'sunday'    => __( 'Sunday', 'dantian-course-cadence' ),
		];
		?>
		<select name="dhcc_email_day" id="dhcc_email_day" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_day' ) ); ?>">
			<?php foreach ( $days as $day_value => $day_label ) : ?>
				<option value="<?php echo esc_attr( $day_value ); ?>" <?php selected( $value, $day_value ); ?>>
					<?php echo esc_html( $day_label ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php $this->render_description( 'dhcc_email_day', esc_html__( 'Select which day of the week emails should be sent.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render time field.
	 */
	public function render_time_field(): void {
		$value = CronScheduler::get_dispatch_time();
		?>
		<input type="time" name="dhcc_email_time" id="dhcc_email_time" value="<?php echo esc_attr( $value ); ?>" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_time' ) ); ?>" />
		<?php $this->render_description( 'dhcc_email_time', esc_html__( 'Select what time of day emails should be sent, using your site timezone (Settings → General).', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render approval field.
	 */
	public function render_approval_field(): void {
		$value = get_option( 'dhcc_edit_approval', 'require_approval' );
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Trainer edit suggestion approval', 'dantian-course-cadence' ); ?></legend>
			<label>
				<input type="radio" name="dhcc_edit_approval" value="require_approval" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_edit_approval', 'require_approval' ) ); ?>" <?php checked( $value, 'require_approval' ); ?> />
				<?php esc_html_e( 'Require Admin Approval', 'dantian-course-cadence' ); ?>
			</label>
			<?php $this->render_description( 'dhcc_edit_approval', esc_html__( 'Trainer edit suggestions must be reviewed and approved by an administrator before taking effect.', 'dantian-course-cadence' ), 'require_approval' ); ?>
			<br><br>
			<label>
				<input type="radio" name="dhcc_edit_approval" value="auto_approve" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_edit_approval', 'auto_approve' ) ); ?>" <?php checked( $value, 'auto_approve' ); ?> />
				<?php esc_html_e( 'Auto-Approve administrators\' suggestions', 'dantian-course-cadence' ); ?>
			</label>
			<?php $this->render_description( 'dhcc_edit_approval', esc_html__( 'When an administrator submits a suggestion from the trainer editor page, it is applied at once instead of waiting in Pending Suggestions. Suggestions from other trainers always wait for an administrator\'s review. Every change is logged.', 'dantian-course-cadence' ), 'auto_approve' ); ?>
		</fieldset>
		<?php
	}

	/**
	 * Render notification enabled field.
	 */
	public function render_notification_enabled_field(): void {
		$value = get_option( 'dhcc_notification_enabled', 'yes' );
		?>
		<input type="hidden" name="dhcc_notification_enabled" value="no" />
		<label>
			<input type="checkbox" name="dhcc_notification_enabled" id="dhcc_notification_enabled" value="yes" <?php checked( $value, 'yes' ); ?> />
			<?php esc_html_e( 'Send email notifications when edit suggestions are submitted, approved, or rejected.', 'dantian-course-cadence' ); ?>
		</label>
		<?php
	}

	/**
	 * Render notification recipients field.
	 */
	public function render_notification_recipients_field(): void {
		$value = get_option( 'dhcc_notification_recipients', 'both' );
		?>
		<select name="dhcc_notification_recipients" id="dhcc_notification_recipients" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_notification_recipients' ) ); ?>">
			<option value="both" <?php selected( $value, 'both' ); ?>>
				<?php esc_html_e( 'Admin & Trainer', 'dantian-course-cadence' ); ?>
			</option>
			<option value="admin" <?php selected( $value, 'admin' ); ?>>
				<?php esc_html_e( 'Admin Only', 'dantian-course-cadence' ); ?>
			</option>
			<option value="trainer" <?php selected( $value, 'trainer' ); ?>>
				<?php esc_html_e( 'Trainer Only', 'dantian-course-cadence' ); ?>
			</option>
		</select>
		<?php $this->render_description( 'dhcc_notification_recipients', esc_html__( 'Choose who receives email notifications for edit suggestion events.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render subject field.
	 */
	public function render_subject_field(): void {
		// Mirror EmailService::build_subject(): an absent or blank saved subject means the default.
		$subject = (string) get_option( 'dhcc_email_subject', '' );
		if ( '' === trim( $subject ) ) {
			$subject = self::default_email_subject();
		}
		?>
		<input type="text" name="dhcc_email_subject" id="dhcc_email_subject" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_subject' ) ); ?>"
				value="<?php echo esc_attr( $subject ); ?>" class="regular-text">
		<?php $this->render_description( 'dhcc_email_subject', esc_html__( 'Email subject line. Use {course_name} to insert the title of what the email covers.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render intro field.
	 */
	public function render_intro_field(): void {
		$intro = get_option( 'dhcc_email_intro', __( 'Here is your guidance for this week.', 'dantian-course-cadence' ) );
		?>
		<textarea name="dhcc_email_intro" id="dhcc_email_intro" class="large-text" rows="3" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_intro' ) ); ?>"><?php echo esc_textarea( $intro ); ?></textarea>
		<?php $this->render_description( 'dhcc_email_intro', esc_html__( 'Short intro for emails covering one enrolment. Leave blank to use the default.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render intro multi field.
	 */
	public function render_intro_multi_field(): void {
		$intro = get_option( 'dhcc_email_intro_multi', CourseHelper::labels()['digest_intro'] );
		?>
		<textarea name="dhcc_email_intro_multi" id="dhcc_email_intro_multi" class="large-text" rows="3" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_intro_multi' ) ); ?>"><?php echo esc_textarea( $intro ); ?></textarea>
		<?php $this->render_description( 'dhcc_email_intro_multi', esc_html__( 'Short intro for emails covering several enrolments. Leave blank to use the default.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render footer field.
	 */
	public function render_footer_field(): void {
		$footer = get_option( 'dhcc_email_footer', '' );
		?>
		<textarea name="dhcc_email_footer" id="dhcc_email_footer" class="large-text" rows="3" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_footer' ) ); ?>"><?php echo esc_textarea( $footer ); ?></textarea>
		<?php $this->render_description( 'dhcc_email_footer', esc_html__( 'Optional footer text shown at the bottom of guidance emails and admin digests. Leave blank to use the default footer: "This email was sent automatically from [your site name]."', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render template field.
	 */
	public function render_template_field(): void {
		// The form follows the send path: an absent/empty template means emails use the built-in
		// layout, so the editor starts empty. The example is shown read-only below.
		$template = (string) get_option( 'dhcc_email_template', '' );

		wp_editor(
			$template,
			'dhcc_email_template',
			[
				'textarea_name' => 'dhcc_email_template',
				'textarea_rows' => 15,
				'media_buttons' => false,
				'teeny'         => true,
				'quicktags'     => true,
			]
		);
		$dhcc_js_path = 'build/email-template-example.js';
		wp_enqueue_script_module( 'dhcc-email-template-example', plugins_url( $dhcc_js_path, DHCC_PLUGIN_FILE ), [], AssetHelper::version( $dhcc_js_path ) );
		?>
		<p class="description">
			<?php
			// R-4: the advertised placeholder list is derived from the same single source as
			// the "Placeholder reference" below (PlaceholderHelper::get_advertised_placeholders()),
			// so the two can never disagree and never promise a token the send path can't fill.
			$dhcc_tokens = implode( ', ', array_keys( \DantianCourseCadence\PlaceholderHelper::get_advertised_placeholders() ) );
			printf(
				/* translators: 1: the {prompts} token, 2: comma-separated list of available placeholder tokens */
				esc_html__( 'Optional. While this is empty, emails use the built-in layout: a "Hi" greeting with the student\'s first name, a week heading and the intro line. Once you save a template it replaces all three, so include your own greeting. The %1$s placeholder is replaced with the week\'s guidance; also available: %2$s. The footer is added automatically.', 'dantian-course-cadence' ),
				'{prompts}',
				esc_html( $dhcc_tokens )
			);
			?>
		</p>
		<details>
			<summary><?php esc_html_e( 'Example template (read-only)', 'dantian-course-cadence' ); ?></summary>
			<p class="description"><?php esc_html_e( 'A starting point for the editor above. To paste it yourself, switch the editor from Visual to Code first, or the tags show as text.', 'dantian-course-cadence' ); ?></p>
			<p><button type="button" class="button dcc-insert-example" id="dcc-insert-email-example" hidden><?php esc_html_e( 'Insert example', 'dantian-course-cadence' ); ?></button></p>
			<pre id="dcc-email-example" style="white-space: pre-wrap; max-width: 600px;"><?php echo esc_html( $this->get_default_email_template() ); ?></pre>
		</details>
		<details>
			<summary><?php esc_html_e( 'Placeholder reference', 'dantian-course-cadence' ); ?></summary>
			<ul>
				<?php foreach ( \DantianCourseCadence\PlaceholderHelper::get_advertised_placeholders() as $dhcc_placeholder => $dhcc_description ) : ?>
					<li><code><?php echo esc_html( $dhcc_placeholder ); ?></code> — <?php echo esc_html( $dhcc_description ); ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
		<?php
	}

	/**
	 * Render allowed domains field.
	 */
	public function render_allowed_domains_field(): void {
		$domains = get_option( 'dhcc_allowed_attachment_domains', [] );
		if ( is_string( $domains ) ) {
			$domains = preg_split( "/[\r\n]+/", str_replace( [ "\r\n", "\r", ',' ], "\n", $domains ) );
		}

		if ( ! is_array( $domains ) ) {
			$domains = [];
		}

		$display_value = implode( "\n", array_filter( $domains ) );
		?>
		<textarea
			name="dhcc_allowed_attachment_domains"
			id="dhcc_allowed_attachment_domains"
			aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_allowed_attachment_domains' ) ); ?>"
			class="regular-text"
			rows="3"
		><?php echo esc_textarea( $display_value ); ?></textarea>
		<?php $this->render_description( 'dhcc_allowed_attachment_domains', esc_html__( 'List extra domains attachment links may point to, one per line. Links to this site, drive.google.com, dropbox.com and onedrive.live.com are always allowed.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render a page-URL setting: the input, pre-filled with the detected page while the setting is blank.
	 *
	 * One renderer for the three page URLs (student guidance, trainer editor, email preferences), so
	 * they share PageLink's rule. F-2: the page is created in Pages, but its URL is configured here,
	 * two screens with no cross-link, an easy step to miss. When the URL is unset, the page hosting
	 * the shortcode is detected and pre-filled so a new user does not have to copy the address
	 * across by hand. PHP-105: the page query runs only when there is something to pre-fill.
	 *
	 * @param string $field_id      Option name, which is also the input id.
	 * @param string $page_key      PageLink key: 'student', 'trainer' or 'prefs'.
	 * @param string $placeholder   Example URL for the empty input.
	 * @param string $detected_html sprintf() format, already escaped, with one %s for the detected page title.
	 * @param string $help_html     Standing help text, already escaped.
	 * @param string $missing_html  Note shown while the URL is unset and no page hosts the shortcode, already escaped; '' for none.
	 */
	private function render_page_url_field( string $field_id, string $page_key, string $placeholder, string $detected_html, string $help_html, string $missing_html = '' ): void {
		$url      = (string) get_option( $field_id, '' );
		$detected = '' === $url ? PageLink::detected( $page_key ) : null;
		$value    = '' !== $url ? $url : ( null === $detected ? '' : $detected['url'] );

		// Every description that renders is named by the input, in reading order (S13-06).
		$described_by = [];
		if ( null !== $detected ) {
			$described_by[] = $this->description_id( $field_id, 'detected' );
		} elseif ( '' === $url && '' !== $missing_html ) {
			$described_by[] = $this->description_id( $field_id, 'missing' );
		}
		$described_by[] = $this->description_id( $field_id );
		?>
		<input type="url" name="<?php echo esc_attr( $field_id ); ?>" id="<?php echo esc_attr( $field_id ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $placeholder ); ?>" aria-describedby="<?php echo esc_attr( implode( ' ', $described_by ) ); ?>" />
		<?php if ( null !== $detected ) : ?>
			<?php $this->render_description( $field_id, sprintf( $detected_html, esc_html( $detected['title'] ) ), 'detected' ); ?>
		<?php elseif ( '' === $url && '' !== $missing_html ) : ?>
			<?php $this->render_description( $field_id, $missing_html, 'missing' ); ?>
		<?php endif; ?>
		<?php $this->render_description( $field_id, $help_html ); ?>
		<?php
	}

	/**
	 * Render guidance url field.
	 */
	public function render_guidance_url_field(): void {
		$this->render_page_url_field(
			'dhcc_student_guidance_url',
			'student',
			'https://example.com/my-guidance-page/',
			/* translators: %s: detected page title */
			esc_html__( 'Auto-detected from the page “%s”, which contains the [dhcc_student] shortcode. Click Save Settings to confirm.', 'dantian-course-cadence' ),
			esc_html__( 'URL of the page containing the [dhcc_student] shortcode. When set, emails include a "View online" link to the specific week.', 'dantian-course-cadence' ),
			esc_html__( 'No published page contains the [dhcc_student] shortcode yet. Add the shortcode to a page, then return here.', 'dantian-course-cadence' )
		);
	}

	/**
	 * Render unsubscribe enabled field.
	 */
	public function render_unsubscribe_enabled_field(): void {
		$enabled = get_option( 'dhcc_unsubscribe_enabled', 'yes' );
		?>
		<label>
			<input type="hidden" name="dhcc_unsubscribe_enabled" value="no" />
			<input type="checkbox" name="dhcc_unsubscribe_enabled" id="dhcc_unsubscribe_enabled" value="yes" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_unsubscribe_enabled' ) ); ?>" <?php checked( $enabled, 'yes' ); ?> />
			<?php esc_html_e( 'Include a "Manage email preferences" link in the footer of guidance emails', 'dantian-course-cadence' ); ?>
		</label>
		<?php $this->render_description( 'dhcc_unsubscribe_enabled', esc_html__( 'When enabled, students can opt out of emails for individual enrolments. The link goes to the Email Preferences Page URL below, or to the page found with the [dhcc_email_prefs] shortcode while that field is empty; with neither, no link is shown.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render the front-end dark mode opt-in (T0019, D0038).
	 */
	public function render_dark_mode_field(): void {
		$enabled = get_option( 'dhcc_dark_mode', 'no' );
		?>
		<label>
			<input type="hidden" name="dhcc_dark_mode" value="no" />
			<input type="checkbox" name="dhcc_dark_mode" id="dhcc_dark_mode" value="yes" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_dark_mode' ) ); ?>" <?php checked( $enabled, 'yes' ); ?> />
			<?php esc_html_e( 'Show member pages in dark colours when the visitor\'s device is set to dark mode', 'dantian-course-cadence' ); ?>
		</label>
		<?php $this->render_description( 'dhcc_dark_mode', esc_html__( 'Off by default. If your theme has its own light/dark switch, the theme\'s choice always wins. Some themes do not follow the device setting: with this on, the plugin\'s pages can then appear dark inside a light page, so preview your member pages after enabling it.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render email prefs url field.
	 */
	public function render_email_prefs_url_field(): void {
		$this->render_page_url_field(
			'dhcc_email_prefs_url',
			'prefs',
			'https://example.com/email-preferences/',
			/* translators: %s: detected page title */
			esc_html__( 'Auto-detected from the page “%s”, which contains the [dhcc_email_prefs] shortcode. Click Save Settings to confirm.', 'dantian-course-cadence' ),
			esc_html__( 'URL of the page containing the [dhcc_email_prefs] shortcode. This is where the unsubscribe link in emails will point to.', 'dantian-course-cadence' )
		);
	}

	/**
	 * Render email prefs warning field.
	 */
	public function render_email_prefs_warning_field(): void {
		$default = EmailPrefsShortcodeRenderer::default_notice();
		$value   = get_option( 'dhcc_email_prefs_warning', $default );
		?>
		<textarea name="dhcc_email_prefs_warning" id="dhcc_email_prefs_warning" class="large-text" rows="3" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_email_prefs_warning' ) ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
		<?php $this->render_description( 'dhcc_email_prefs_warning', esc_html__( 'Notice shown on the email preferences page above the toggles. Leave empty to hide the notice.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render admin digest enabled field.
	 */
	public function render_admin_digest_enabled_field(): void {
		$value = get_option( 'dhcc_admin_digest_enabled', 'no' );
		?>
		<input type="hidden" name="dhcc_admin_digest_enabled" value="no" />
		<label>
			<input type="checkbox" name="dhcc_admin_digest_enabled" id="dhcc_admin_digest_enabled" value="yes" aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_admin_digest_enabled' ) ); ?>" <?php checked( $value, 'yes' ); ?> />
			<?php esc_html_e( 'Send the weekly admin digest and alerts to the admin email.', 'dantian-course-cadence' ); ?>
		</label>
		<?php $this->render_description( 'dhcc_admin_digest_enabled', esc_html__( 'When enabled, the address below receives: a digest after every weekly dispatch (what was sent, what was held back and why, and who is behind — including weeks where nothing was sent), a preview before each dispatch listing timelines with no content for their week or held for a break, and a warning if the dispatch runs more than a day late. Trainer-only guidance is summarised in the digest.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render admin digest email field.
	 */
	public function render_admin_digest_email_field(): void {
		$value       = get_option( 'dhcc_admin_digest_email', '' );
		$placeholder = sanitize_email( get_option( 'admin_email', '' ) );
		?>
		<input
			type="email"
			name="dhcc_admin_digest_email"
			id="dhcc_admin_digest_email"
			aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_admin_digest_email' ) ); ?>"
			value="<?php echo esc_attr( $value ); ?>"
			class="regular-text"
			placeholder="<?php echo esc_attr( $placeholder ); ?>"
		/>
		<?php
		$this->render_description(
			'dhcc_admin_digest_email',
			sprintf(
				/* translators: %s: current admin email address */
				esc_html__( 'Email address to receive the digest and alerts. Leave blank to use the site admin email (%s).', 'dantian-course-cadence' ),
				'<strong>' . esc_html( get_option( 'admin_email', '' ) ) . '</strong>'
			)
		);
		?>
		<?php
	}

	/**
	 * Render the preview lead-days field (cadence alerts).
	 */
	public function render_alert_preview_lead_days_field(): void {
		$value = DispatchAlertService::sanitize_lead_days( get_option( DispatchAlertService::OPTION_PREVIEW_LEAD_DAYS, DispatchAlertService::DEFAULT_PREVIEW_LEAD_DAYS ) );
		?>
		<input
			type="number"
			name="dhcc_alert_preview_lead_days"
			id="dhcc_alert_preview_lead_days"
			aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_alert_preview_lead_days' ) ); ?>"
			value="<?php echo esc_attr( (string) $value ); ?>"
			min="0"
			max="<?php echo esc_attr( (string) DispatchAlertService::MAX_PREVIEW_LEAD_DAYS ); ?>"
			step="1"
			class="small-text"
		/>
		<?php $this->render_description( 'dhcc_alert_preview_lead_days', esc_html__( 'How many days before each weekly dispatch the preview email is sent, at the dispatch time. 0 turns the preview off; the digest and the late-dispatch warning are unaffected.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render log retain days field.
	 */
	public function render_log_retain_days_field(): void {
		$value = (int) get_option( 'dhcc_log_retain_days', 365 );
		?>
		<input
			type="number"
			name="dhcc_log_retain_days"
			id="dhcc_log_retain_days"
			aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_log_retain_days', 'unit' ) . ' ' . $this->description_id( 'dhcc_log_retain_days' ) ); ?>"
			value="<?php echo esc_attr( (string) $value ); ?>"
			min="30"
			max="3650"
			class="small-text"
		/>
		<span id="<?php echo esc_attr( $this->description_id( 'dhcc_log_retain_days', 'unit' ) ); ?>"><?php esc_html_e( 'days', 'dantian-course-cadence' ); ?></span>
		<?php $this->render_description( 'dhcc_log_retain_days', esc_html__( 'Activity log records older than this number of days are purged automatically. Email delivery records are purged after this many days once their timeline has finished; records of running timelines (including all rolling cohorts) are kept because they record who has already received which week. Minimum 30 days. Default is 365.', 'dantian-course-cadence' ) ); ?>
		<?php
	}

	/**
	 * Render remove data on uninstall field.
	 */
	public function render_remove_data_on_uninstall_field(): void {
		$checked = '1' === (string) get_option( 'dhcc_remove_data_on_uninstall', '0' );
		?>
		<label>
			<input
				type="checkbox"
				name="dhcc_remove_data_on_uninstall"
				id="dhcc_remove_data_on_uninstall"
				aria-describedby="<?php echo esc_attr( $this->description_id( 'dhcc_remove_data_on_uninstall' ) . ' ' . $this->description_id( 'dhcc_remove_data_on_uninstall', 'statement' ) ); ?>"
				value="1"
				<?php checked( $checked ); ?>
			/>
			<?php esc_html_e( 'Delete all plugin data when the plugin is uninstalled', 'dantian-course-cadence' ); ?>
		</label>
		<?php $this->render_description( 'dhcc_remove_data_on_uninstall', esc_html__( 'Your data is kept unless you turn this on. When on, uninstalling the plugin permanently deletes its timelines, prompts, logs and settings.', 'dantian-course-cadence' ) ); ?>
		<details>
			<summary><?php esc_html_e( 'What a default uninstall keeps', 'dantian-course-cadence' ); ?></summary>
			<?php $this->render_description( 'dhcc_remove_data_on_uninstall', esc_html( PrivacyDisclosure::uninstall_statement() ), 'statement' ); ?>
		</details>
		<?php
	}
}
