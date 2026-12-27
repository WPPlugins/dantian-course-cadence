<?php
/**
 * The one description of what this plugin stores about people.
 *
 * The suggested privacy-policy text and the notice shown to students on the email preferences
 * page are both built from {@see PrivacyDisclosure::stores()}, so they cannot drift from each
 * other. readme.txt stays hand-written and is held against the same list by
 * tests/php/PrivacyDisclosureParityTest.php, which also checks the listed columns against the
 * CREATE TABLE statements in Activation.php.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Privacy disclosure source.
 */
final class PrivacyDisclosure {

	/**
	 * Every store of personal data: label, the fields it holds, why, how long, and what erasure does.
	 *
	 * `fields` are the human-readable descriptions the policy prints; `columns` are the schema
	 * column names or user-option keys behind them (used by the parity test, not printed).
	 * `student` marks the stores the student notice repeats.
	 *
	 * Call after translations are available (init or later).
	 *
	 * @return array<string, array{label: string, fields: string[], columns: string[], purpose: string, retention: string, erasure: string, student: bool}>
	 */
	public static function stores(): array {
		return [
			'delivery_log'         => [
				'label'     => __( 'Email delivery log', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'user ID', 'dantian-course-cadence' ),
					__( 'course ID', 'dantian-course-cadence' ),
					__( 'timeline ID and prompt ID', 'dantian-course-cadence' ),
					__( 'week number', 'dantian-course-cadence' ),
					__( 'delivery timestamp', 'dantian-course-cadence' ),
					__( 'delivery status (sent, failed, waived by an administrator, or superseded)', 'dantian-course-cadence' ),
					__( 'email kind (weekly email or catch-up)', 'dantian-course-cadence' ),
					__( 'retry count', 'dantian-course-cadence' ),
					__( 'last error message', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'course_id', 'timeline_id', 'week_number', 'user_id', 'prompt_id', 'sent_at', 'status', 'kind', 'retry_count', 'last_error' ],
				'purpose'   => __( 'Prevents duplicate sends, drives the automatic retry of failed sends, and shows delivery status to administrators.', 'dantian-course-cadence' ),
				'retention' => __( 'Removed automatically after the retention period set in the plugin settings (default 365 days), but only once the course timeline has finished; records of running courses, including all rolling cohorts, are kept because they record who has already received which week.', 'dantian-course-cadence' ),
				'erasure'   => __( 'When a personal data erasure request is fulfilled, these records are kept while the person is still enrolled in a course, so that past weeks are not sent again, and are deleted once no enrolment is left. Deleting the user account (or removing the user from the site on a multisite network) deletes them.', 'dantian-course-cadence' ),
				'student'   => true,
			],
			'edit_suggestions'     => [
				'label'     => __( 'Trainer edit suggestions', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'suggested subject and body text', 'dantian-course-cadence' ),
					__( 'the reason given', 'dantian-course-cadence' ),
					__( 'the submitting trainer', 'dantian-course-cadence' ),
					__( 'review status', 'dantian-course-cadence' ),
					__( 'the reviewer and any review note', 'dantian-course-cadence' ),
					__( 'submitted and reviewed timestamps', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'prompt_id', 'suggested_by', 'suggested_subject', 'suggested_body', 'reason', 'status', 'reviewed_by', 'review_note', 'created_at', 'reviewed_at' ],
				'purpose'   => __( 'Lets trainers propose changes to guidance prompts and administrators review them.', 'dantian-course-cadence' ),
				'retention' => __( 'Pending suggestions are kept until they are reviewed. Approved and rejected suggestions are removed automatically once the retention period set in the plugin settings (default 365 days) has passed since they were reviewed.', 'dantian-course-cadence' ),
				'erasure'   => __( 'Suggestions submitted by the person are deleted; where the person was the reviewer, their identity and review note are anonymised.', 'dantian-course-cadence' ),
				'student'   => false,
			],
			'audit_log'            => [
				'label'     => __( 'Activity log', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'the acting user', 'dantian-course-cadence' ),
					__( 'the action and the record it concerned', 'dantian-course-cadence' ),
					__( 'previous and new values', 'dantian-course-cadence' ),
					__( 'metadata, which names the student for a catch-up dismiss or restore', 'dantian-course-cadence' ),
					__( 'timestamp', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'entity_type', 'entity_id', 'action', 'user_id', 'old_value', 'new_value', 'metadata', 'created_at' ],
				'purpose'   => __( 'Records administrative actions (such as prompt edits) for security and integrity auditing.', 'dantian-course-cadence' ),
				'retention' => __( 'Removed automatically after the retention period set in the plugin settings (default 365 days).', 'dantian-course-cadence' ),
				'erasure'   => __( 'The entries are kept for the audit trail and the person is removed from them, whether they were the acting user or the student a catch-up action concerned; free text they wrote (a suggestion reason or a review note) is stripped from the entries they performed.', 'dantian-course-cadence' ),
				'student'   => false,
			],
			'prompt_versions'      => [
				'label'     => __( 'Prompt version history', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'snapshots of a prompt (subject, body, attachment link, linked lessons, placeholders, audience, prompt type, day offset)', 'dantian-course-cadence' ),
					__( 'version number and change source', 'dantian-course-cadence' ),
					__( 'the user who made the change', 'dantian-course-cadence' ),
					__( 'timestamp', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'prompt_id', 'version_number', 'subject', 'body', 'attachments', 'linked_lessons', 'placeholders', 'audience', 'prompt_type', 'day_offset', 'changed_by', 'change_source', 'created_at' ],
				'purpose'   => __( 'Lets administrators roll a prompt back to an earlier version.', 'dantian-course-cadence' ),
				'retention' => __( 'Kept for as long as the prompt exists, and removed automatically once the prompt has been deleted; not removed by age.', 'dantian-course-cadence' ),
				'erasure'   => __( 'The identifier of the editing user is removed; the content is kept as content history, because it is no longer personal data once the link to the person is gone.', 'dantian-course-cadence' ),
				'student'   => false,
			],
			'email_optout'         => [
				'label'     => __( 'Guidance-email opt-out', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'the courses the user has unsubscribed from (a per-site user preference)', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'dhcc_email_prefs_optout' ],
				'purpose'   => __( 'Stops guidance emails for the courses the person has unsubscribed from. Students can opt out per course.', 'dantian-course-cadence' ),
				'retention' => __( 'Kept for as long as the user account exists on the site.', 'dantian-course-cadence' ),
				'erasure'   => __( 'Kept when a personal data erasure request is fulfilled, so that the person is not emailed again; deleted when the user account is deleted or the user is removed from the site.', 'dantian-course-cadence' ),
				'student'   => true,
			],
			'trainer_email_optout' => [
				'label'     => __( 'Trainer-email opt-out', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'the kinds of trainer email (weekly trainer guidance, edit-review emails) the trainer has unsubscribed from (a per-site user preference)', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'dhcc_trainer_email_optout' ],
				'purpose'   => __( 'Trainer emails are operational messages: the weekly trainer guidance, and the emails confirming that a trainer\'s suggested edit was received and whether it was approved or not approved. Trainers can opt out of each kind on the email preferences page, where this is explained before they choose.', 'dantian-course-cadence' ),
				'retention' => __( 'Kept for as long as the user account exists on the site.', 'dantian-course-cadence' ),
				'erasure'   => __( 'Kept when a personal data erasure request is fulfilled, so that the person is not emailed again; deleted when the user account is deleted or the user is removed from the site.', 'dantian-course-cadence' ),
				'student'   => false,
			],
			'trainer_course_mode'  => [
				'label'     => __( 'Trainer guidance-weeks choice', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'the courses on which the trainer chose to receive the weekly trainer guidance only in the weeks they run a scheduled session (a per-site user preference)', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'dhcc_trainer_course_mode' ],
				'purpose'   => __( 'Where sessions are scheduled for a course, a trainer can choose on the email preferences page to receive the weekly trainer guidance only in the weeks they run a session, instead of every week.', 'dantian-course-cadence' ),
				'retention' => __( 'Kept for as long as the user account exists on the site.', 'dantian-course-cadence' ),
				'erasure'   => __( 'Deleted when a personal data erasure request is fulfilled, and when the user account is deleted or the user is removed from the site. The trainer then receives the weekly trainer guidance every week again, unless they opted out of it.', 'dantian-course-cadence' ),
				'student'   => false,
			],
			'view_mode'            => [
				'label'     => __( 'Trainer view-mode preference', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'whether the trainer views one course at a time or several together (a per-site user preference)', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'dhcc_trainer_view_mode' ],
				'purpose'   => __( 'Remembers the view a trainer chose.', 'dantian-course-cadence' ),
				'retention' => __( 'Kept for as long as the user account exists on the site.', 'dantian-course-cadence' ),
				'erasure'   => __( 'Deleted when a personal data erasure request is fulfilled, and when the user account is deleted or the user is removed from the site.', 'dantian-course-cadence' ),
				'student'   => false,
			],
			'class_membership'     => [
				'label'     => __( 'Class / cohort membership', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'the classes a user belongs to', 'dantian-course-cadence' ),
					__( 'their role in each', 'dantian-course-cadence' ),
					__( 'the date they were added', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'class_id', 'student_id', 'role', 'added_at' ],
				'purpose'   => __( 'Standalone mode only: when this plugin manages classes itself, that is, when the Dantian Training Hub companion plugin is not installed, it records which cohort each student and trainer belongs to. When Training Hub is active it owns and discloses this data instead.', 'dantian-course-cadence' ),
				'retention' => __( 'Kept until the person is removed from the class or the class is deleted.', 'dantian-course-cadence' ),
				'erasure'   => __( 'Included in the personal data export and deleted on erasure, while this plugin owns the table.', 'dantian-course-cadence' ),
				'student'   => false,
			],
			'class_notes'          => [
				'label'     => __( 'Class notes', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'free-text notes an administrator writes on a class', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'notes' ],
				'purpose'   => __( 'Administrators\' own working notes about a cohort, kept with the class. The plugin does not link them to a user account.', 'dantian-course-cadence' ),
				'retention' => __( 'Kept until an administrator edits the notes or deletes the class.', 'dantian-course-cadence' ),
				'erasure'   => __( 'Not searched by the personal data exporter or eraser, because the plugin cannot tell whether free text names a person. Administrators should not record personal data about individuals in these notes, and can edit or delete them in the class screen.', 'dantian-course-cadence' ),
				'student'   => false,
			],
			'admin_digest_email'   => [
				'label'     => __( 'Admin digest recipient address', 'dantian-course-cadence' ),
				'fields'    => [
					__( 'the email address an administrator enters to receive the admin digest', 'dantian-course-cadence' ),
				],
				'columns'   => [ 'dhcc_admin_digest_email' ],
				'purpose'   => __( 'Where the optional admin digest is sent after each weekly dispatch.', 'dantian-course-cadence' ),
				'retention' => __( 'Kept as a plugin setting until an administrator changes or clears it.', 'dantian-course-cadence' ),
				'erasure'   => __( 'Not removed by a personal data erasure request, because it is a setting an administrator controls rather than data tied to a user account; change or clear it in the plugin settings.', 'dantian-course-cadence' ),
				'student'   => false,
			],
		];
	}

	/**
	 * The "What data we collect" section of the suggested policy text, one list item per store.
	 *
	 * @return string HTML (escaped).
	 */
	public static function policy_stores_html(): string {
		$html  = '<h3>' . esc_html__( 'What data we collect', 'dantian-course-cadence' ) . '</h3>';
		$html .= '<ul>';
		foreach ( self::stores() as $store ) {
			$html .= '<li><strong>' . esc_html( $store['label'] ) . '</strong> '
				. esc_html(
					sprintf(
						/* translators: 1: list of the data fields held, 2: why it is held (a sentence), 3: how long it is kept (a sentence), 4: what happens on erasure (a sentence). */
						__( '— Data held: %1$s. Purpose: %2$s Retention: %3$s On erasure: %4$s', 'dantian-course-cadence' ),
						wp_sprintf( '%l', $store['fields'] ),
						$store['purpose'],
						$store['retention'],
						$store['erasure']
					)
				)
				. '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * The sentence on how stored records are used and who can opt out of the emails.
	 *
	 * @return string Plain text.
	 */
	public static function use_statement(): string {
		return __( 'Email delivery records are used to prevent duplicate sends and to display delivery status to administrators. Trainer edits are reviewed and applied to guidance content. Students can opt out of guidance emails for each course, and trainers can opt out of the weekly trainer guidance and of the edit-review emails, on the email preferences page. Where sessions are scheduled, trainers can also choose there to receive the weekly trainer guidance only in the weeks they run a session.', 'dantian-course-cadence' );
	}

	/**
	 * The closing sentence of the retention section (what each entry above states, and account deletion).
	 *
	 * @return string Plain text.
	 */
	public static function retention_statement(): string {
		return __( 'Each item above states how long it is kept and what happens when a personal data erasure request is fulfilled. Deleting a user account (or removing the user from the site on a multisite network) removes or anonymises the same records as an erasure request, and also deletes the user\'s email delivery records and email preferences.', 'dantian-course-cadence' );
	}

	/**
	 * What a default uninstall keeps (PRIV-M5). uninstall.php returns before deleting any data unless
	 * "Remove All Data on Uninstall" is on; only the scheduled tasks and temporary caches always go.
	 *
	 * @return string Plain text.
	 */
	public static function uninstall_statement(): string {
		return __( 'If the plugin is uninstalled with Course Cadence → Settings → System → Remove All Data on Uninstall turned off (the default), it keeps every table and user-linked row: the email delivery log, the Activity log, prompt version history, trainer edit suggestions and the user meta preferences, together with the plugin settings. Once the plugin is deleted, its export, erasure and retention clean-up no longer run, so that data stays until it is removed by turning the setting on before uninstalling, or by hand. Scheduled tasks and temporary caches are always removed.', 'dantian-course-cadence' );
	}

	/**
	 * The notice shown to a student on the email preferences page.
	 *
	 * Built from the stores flagged `student`: the delivery log's retention is stated for a finished
	 * schedule only (as PrivacyService::run_cleanup() applies it), and each such store's erasure
	 * behaviour is repeated verbatim from the policy text.
	 *
	 * @return string Plain text (escape on output).
	 */
	public static function student_notice(): string {
		return implode( ' ', self::student_notice_parts() );
	}

	/**
	 * The student notice, one point per entry, for a page that lists them.
	 *
	 * @return string[] Plain text.
	 */
	public static function student_notice_parts(): array {
		$retain_days = PrivacyService::retain_days();
		$parts       = [
			CourseHelper::labels()['delivery_log_notice'],
			sprintf(
				/* translators: %d: number of days after which delivery log entries of a finished schedule are removed */
				_n(
					'Delivery log entries older than %d day are removed automatically once the guidance schedule they belong to has finished. Entries of a schedule that is still running are kept, because they record which weeks have already been sent to you.',
					'Delivery log entries older than %d days are removed automatically once the guidance schedule they belong to has finished. Entries of a schedule that is still running are kept, because they record which weeks have already been sent to you.',
					$retain_days,
					'dantian-course-cadence'
				),
				$retain_days
			),
		];
		foreach ( self::stores() as $store ) {
			if ( $store['student'] ) {
				// Named, because two stores can share an erasure rule and would read as a repeat.
				/* translators: 1: what is stored, e.g. "Guidance-email opt-out", 2: what happens to it on erasure (a sentence). */
				$parts[] = sprintf( __( '%1$s: %2$s', 'dantian-course-cadence' ), $store['label'], $store['erasure'] );
			}
		}
		return $parts;
	}
}
