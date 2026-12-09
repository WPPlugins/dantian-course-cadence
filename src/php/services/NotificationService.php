<?php
/**
 * Sends notification emails when edit suggestions are created, approved, or rejected.
 *
 * Relies on wp_mail() and the site SMTP plugin for delivery and logging.
 * Rate-limited per action via transients — max 1 notification per edit event.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/ajax/EmailPrefsAjaxHandler.php';

/**
 * Notification service.
 */
final class NotificationService {

	/** Buffered item kinds (see begin_batch()). */
	private const KIND_APPROVED     = 'approved';
	private const KIND_REJECTED     = 'rejected';
	private const KIND_AUTO_APPLIED = 'auto_applied';

	/**
	 * How many nested begin_batch() scopes are open. While above zero, review notices are
	 * buffered instead of sent.
	 *
	 * @var int
	 */
	private static int $batch_depth = 0;

	/**
	 * Notices buffered in a batch, keyed by "<audience>|<address>" in first-seen order.
	 *
	 * @var array<string,array{to:string,trainer:bool,items:array<int,array{kind:string,course_name:string,subject:string,trainer_name?:string}>}>
	 */
	private static array $batch_buffer = [];

	/**
	 * Register WordPress hooks that fire notifications.
	 */
	public function register_hooks(): void {
		add_action( 'dantian_course_cadence_edit_suggested', [ $this, 'on_edit_suggested' ], 10, 2 );
		add_action( 'dantian_course_cadence_edit_approved', [ $this, 'on_edit_approved' ], 10, 2 );
		add_action( 'dantian_course_cadence_edit_rejected', [ $this, 'on_edit_rejected' ], 10, 2 );
	}

	/**
	 * Fired when a trainer submits a new edit suggestion.
	 *
	 * @param int   $edit_id  Edit suggestion ID.
	 * @param array $context  { prompt_id, user_id, course_id, course_name, subject, week_number }.
	 */
	public function on_edit_suggested( int $edit_id, array $context ): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		if ( $this->is_rate_limited( 'suggested', $edit_id ) ) {
			return;
		}

		$recipients = $this->get_recipients_setting();
		$trainer    = get_user_by( 'ID', $context['user_id'] );

		// Notify admin.
		if ( in_array( $recipients, [ 'admin', 'both' ], true ) ) {
			$admin_email = get_option( 'admin_email' );
			$subject     = sprintf(
				/* translators: %s: course name */
				__( '[%s] New edit suggestion submitted', 'dantian-course-cadence' ),
				$context['course_name']
			);
			$body = sprintf(
				/* translators: 1: trainer name, 2: course name, 3: prompt subject, 4: review URL */
				__(
					"A new edit suggestion has been submitted.\n\nTrainer: %1\$s\nCourse: %2\$s\nPrompt subject: %3\$s\n\nReview pending suggestions: %4\$s",
					'dantian-course-cadence'
				),
				$trainer ? $trainer->display_name : __( 'Unknown', 'dantian-course-cadence' ),
				$context['course_name'],
				self::display_subject( $context ),
				admin_url( 'admin.php?page=dantian-course-cadence-pending' )
			);

			$this->send( $admin_email, $subject, $body );
		}

		// Confirm to trainer. PRIV-L4 (H8): the "received" confirmation is an edit-review email
		// too, so a trainer who opted out of edit-review mail does not get it.
		if ( in_array( $recipients, [ 'trainer', 'both' ], true ) && $trainer && ! EmailPrefsAjaxHandler::is_trainer_opted_out( (int) $trainer->ID, EmailPrefsAjaxHandler::TRAINER_EDIT_REVIEW ) ) {
			$subject = sprintf(
				/* translators: %s: course name */
				__( '[%s] Your edit suggestion was received', 'dantian-course-cadence' ),
				$context['course_name']
			);
			$body = sprintf(
				/* translators: 1: course name, 2: prompt subject */
				__(
					"Your edit suggestion for the course \"%1\$s\" (prompt: %2\$s) has been submitted and is awaiting review.\n\nYou will be notified when it is approved or rejected.",
					'dantian-course-cadence'
				),
				$context['course_name'],
				self::display_subject( $context )
			);

			// An edit-review email the trainer can opt out of carries the link to do so, as the
			// approved / not-approved notices do.
			$this->send( $trainer->user_email, $subject, $this->with_trainer_prefs_line( $body ) );
		}

		$this->set_rate_limit( 'suggested', $edit_id );
	}

	/**
	 * Fired when an edit suggestion is approved — by an admin, or automatically when
	 * Auto-Approve is on (then `auto_approved` is true and the admin gets a notice too).
	 *
	 * @param int   $edit_id  Edit suggestion ID.
	 * @param array $context  { user_id (trainer), reviewer_id, course_id, course_name, subject, week_number, auto_approved? }.
	 */
	public function on_edit_approved( int $edit_id, array $context ): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		if ( $this->is_rate_limited( 'approved', $edit_id ) ) {
			return;
		}

		$recipients = $this->get_recipients_setting();
		$trainer    = get_user_by( 'ID', $context['user_id'] );

		// PRIV-L4: a trainer who opted out of edit-review mail gets no outcome notice.
		if ( in_array( $recipients, [ 'trainer', 'both' ], true ) && $trainer && ! EmailPrefsAjaxHandler::is_trainer_opted_out( (int) $trainer->ID, EmailPrefsAjaxHandler::TRAINER_EDIT_REVIEW ) ) {
			$this->deliver_outcome( $trainer->user_email, self::KIND_APPROVED, $context );
		}

		// Auto-approve: no admin reviewed this, so tell the admin it went live without
		// them. (A manual approval was the admin's own action — nothing to announce.)
		if ( ! empty( $context['auto_approved'] ) && in_array( $recipients, [ 'admin', 'both' ], true ) ) {
			$item = [
				'kind'         => self::KIND_AUTO_APPLIED,
				'course_name'  => (string) $context['course_name'],
				'subject'      => self::display_subject( $context ),
				'trainer_name' => $trainer ? $trainer->display_name : __( 'Unknown', 'dantian-course-cadence' ),
			];
			$this->deliver_or_buffer( (string) get_option( 'admin_email' ), false, $item );
		}

		$this->set_rate_limit( 'approved', $edit_id );
	}

	/**
	 * Fired when an admin rejects an edit suggestion.
	 *
	 * @param int   $edit_id  Edit suggestion ID.
	 * @param array $context  { user_id (trainer), reviewer_id, course_id, course_name, subject, week_number }.
	 */
	public function on_edit_rejected( int $edit_id, array $context ): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		if ( $this->is_rate_limited( 'rejected', $edit_id ) ) {
			return;
		}

		$recipients = $this->get_recipients_setting();
		$trainer    = get_user_by( 'ID', $context['user_id'] );

		// PRIV-L4: a trainer who opted out of edit-review mail gets no outcome notice.
		if ( in_array( $recipients, [ 'trainer', 'both' ], true ) && $trainer && ! EmailPrefsAjaxHandler::is_trainer_opted_out( (int) $trainer->ID, EmailPrefsAjaxHandler::TRAINER_EDIT_REVIEW ) ) {
			$this->deliver_outcome( $trainer->user_email, self::KIND_REJECTED, $context );
		}

		$this->set_rate_limit( 'rejected', $edit_id );
	}

	/**
	 * Open a batch scope: review notices raised until the matching end_batch() are buffered, and
	 * sent as at most one email per recipient. Used by a bulk approve / reject so a trainer gets one
	 * digest, not one email per suggestion, and the admin request makes one wp_mail() per recipient.
	 *
	 * Every gate (settings, rate limit, trainer opt-out) still runs per edit when the notice is
	 * raised; only the sending is deferred. Scopes nest; the buffer is flushed when the outermost
	 * one closes.
	 */
	public static function begin_batch(): void {
		++self::$batch_depth;
	}

	/**
	 * Close a batch scope; at the outermost one, send what was buffered.
	 */
	public static function end_batch(): void {
		if ( self::$batch_depth > 0 ) {
			--self::$batch_depth;
		}
		if ( 0 === self::$batch_depth ) {
			( new self() )->flush_batch();
		}
	}

	/**
	 * Send the outcome notice of one edit to a trainer — now, or into the open batch.
	 *
	 * @param string $to      Trainer address.
	 * @param string $kind    KIND_APPROVED or KIND_REJECTED.
	 * @param array  $context Notification context ({ course_id, course_name, subject, week_number }).
	 */
	private function deliver_outcome( string $to, string $kind, array $context ): void {
		$item = [
			'kind'        => $kind,
			'course_name' => (string) $context['course_name'],
			'subject'     => self::display_subject( $context ),
		];
		$this->deliver_or_buffer( $to, true, $item );
	}

	/**
	 * The prompt subject as a person reads it in a notification line.
	 *
	 * The stored subject is a template ("Week {week_number}: ..."). An email names a prompt, it is
	 * not a preview of the one sent to a student, so it follows the same rule as every other list:
	 * the real week and course, and "[student]" in place of a name. The context itself is the
	 * payload of the public dantian_course_cadence_edit_* actions and keeps the stored value.
	 *
	 * @param array $context Notification context ({ course_id, subject, week_number }).
	 * @return string Plain-text subject.
	 */
	private static function display_subject( array $context ): string {
		return PlaceholderHelper::render_for_listing(
			(string) ( $context['subject'] ?? '' ),
			(int) ( $context['course_id'] ?? 0 ),
			(int) ( $context['week_number'] ?? 0 )
		);
	}

	/**
	 * Send a notice now, or buffer it while a batch is open.
	 *
	 * @param string $to      Recipient address.
	 * @param bool   $trainer Whether the recipient is the trainer (true) or the admin (false).
	 * @param array  $item    { kind, course_name, subject, trainer_name? }.
	 */
	private function deliver_or_buffer( string $to, bool $trainer, array $item ): void {
		if ( self::$batch_depth > 0 ) {
			$key = ( $trainer ? 'trainer|' : 'admin|' ) . $to;
			if ( ! isset( self::$batch_buffer[ $key ] ) ) {
				self::$batch_buffer[ $key ] = [
					'to'      => $to,
					'trainer' => $trainer,
					'items'   => [],
				];
			}
			self::$batch_buffer[ $key ]['items'][] = $item;
			return;
		}

		[ $subject, $body ] = $this->single_message( $item );
		$this->send( $to, $subject, $trainer ? $this->with_trainer_prefs_line( $body ) : $body );
	}

	/**
	 * Send the buffered notices: the single-edit email for a recipient with one, one digest for
	 * a recipient with several.
	 */
	private function flush_batch(): void {
		$buffer             = self::$batch_buffer;
		self::$batch_buffer = [];

		foreach ( $buffer as $entry ) {
			$items = $entry['items'];
			if ( 1 === count( $items ) ) {
				[ $subject, $body ] = $this->single_message( $items[0] );
			} else {
				[ $subject, $body ] = $this->digest_message( $items, $entry['trainer'] );
			}
			$this->send( $entry['to'], $subject, $entry['trainer'] ? $this->with_trainer_prefs_line( $body ) : $body );
		}
	}

	/**
	 * The email for one edit event (subject, plain-text body without the prefs line).
	 *
	 * @param array $item { kind, course_name, subject, trainer_name? }.
	 * @return array{0:string,1:string}
	 */
	private function single_message( array $item ): array {
		$course = $item['course_name'];
		$prompt = $item['subject'];

		if ( self::KIND_REJECTED === $item['kind'] ) {
			return [
				sprintf(
					/* translators: %s: course name */
					__( '[%s] Your edit suggestion was not approved', 'dantian-course-cadence' ),
					$course
				),
				sprintf(
					/* translators: 1: course name, 2: prompt subject */
					__(
						"Your edit suggestion for the course \"%1\$s\" (prompt: %2\$s) was reviewed and not approved.\n\nIf you have questions, please contact the site administrator.",
						'dantian-course-cadence'
					),
					$course,
					$prompt
				),
			];
		}

		if ( self::KIND_AUTO_APPLIED === $item['kind'] ) {
			return [
				sprintf(
					/* translators: %s: course name */
					__( '[%s] Administrator suggestion applied automatically', 'dantian-course-cadence' ),
					$course
				),
				sprintf(
					/* translators: 1: administrator name, 2: course name, 3: prompt subject, 4: activity log URL */
					__(
						"An administrator's suggestion was applied automatically (auto-approve is on).\n\nSubmitted by: %1\$s\nCourse: %2\$s\nPrompt subject: %3\$s\n\nReview the change in the activity log: %4\$s",
						'dantian-course-cadence'
					),
					$item['trainer_name'] ?? '',
					$course,
					$prompt,
					admin_url( 'admin.php?page=dantian-course-cadence&tab=log' )
				),
			];
		}

		return [
			sprintf(
				/* translators: %s: course name */
				__( '[%s] Your edit suggestion was approved', 'dantian-course-cadence' ),
				$course
			),
			sprintf(
				/* translators: 1: course name, 2: prompt subject */
				__(
					'Your edit suggestion for the course "%1$s" (prompt: %2$s) has been approved and applied.',
					'dantian-course-cadence'
				),
				$course,
				$prompt
			),
		];
	}

	/**
	 * One digest email for several edit events to the same recipient.
	 *
	 * @param array $items   Buffered items ({ kind, course_name, subject, trainer_name? }), 2 or more.
	 * @param bool  $trainer True for a trainer's digest, false for the admin's auto-applied notice.
	 * @return array{0:string,1:string} Subject and plain-text body (without the prefs line).
	 */
	private function digest_message( array $items, bool $trainer ): array {
		$count = count( $items );
		$lines = [];

		if ( ! $trainer ) {
			foreach ( $items as $item ) {
				$lines[] = sprintf(
					/* translators: Admin digest of auto-applied edits, one line per edit. 1: trainer name (an administrator submitting from the trainer editor), 2: course name, 3: prompt subject */
					_x( '- %1$s: %2$s (prompt: %3$s)', 'auto-applied edits digest line', 'dantian-course-cadence' ),
					$item['trainer_name'] ?? '',
					$item['course_name'],
					$item['subject']
				);
			}
			$subject = sprintf(
				/* translators: %d: number of edits */
				_n( '%d administrator suggestion was applied automatically', '%d administrator suggestions were applied automatically', $count, 'dantian-course-cadence' ),
				$count
			);
			$body = __( "Administrators' suggestions were applied automatically (auto-approve is on).\n\n", 'dantian-course-cadence' )
				. implode( "\n", $lines )
				. "\n\n"
				. sprintf(
					/* translators: %s: activity log URL */
					__( 'Review the changes in the activity log: %s', 'dantian-course-cadence' ),
					admin_url( 'admin.php?page=dantian-course-cadence&tab=log' )
				);
			return [ $subject, $body ];
		}

		$any_rejected = false;
		foreach ( $items as $item ) {
			$rejected = self::KIND_REJECTED === $item['kind'];
			if ( $rejected ) {
				$any_rejected = true;
			}
			$lines[] = sprintf(
				/* translators: Trainer digest of reviewed edit suggestions, one line per suggestion. 1: "Approved" or "Not approved", 2: course name, 3: prompt subject */
				_x( '- %1$s: %2$s (prompt: %3$s)', 'reviewed suggestions digest line', 'dantian-course-cadence' ),
				$rejected ? __( 'Not approved', 'dantian-course-cadence' ) : __( 'Approved', 'dantian-course-cadence' ),
				$item['course_name'],
				$item['subject']
			);
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: number of edit suggestions */
			_n( '[%1$s] %2$d of your edit suggestions was reviewed', '[%1$s] %2$d of your edit suggestions were reviewed', $count, 'dantian-course-cadence' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$count
		);
		$body = __( "Your edit suggestions were reviewed:\n\n", 'dantian-course-cadence' ) . implode( "\n", $lines );
		if ( $any_rejected ) {
			$body .= "\n\n" . __( 'If you have questions, please contact the site administrator.', 'dantian-course-cadence' );
		}

		return [ $subject, $body ];
	}

	/**
	 * Check whether notifications are enabled in plugin settings.
	 */
	private function is_enabled(): bool {
		return get_option( 'dhcc_notification_enabled', 'yes' ) === 'yes';
	}

	/**
	 * Get notification recipients setting.
	 *
	 * @return string 'admin', 'trainer', or 'both'.
	 */
	private function get_recipients_setting(): string {
		return get_option( 'dhcc_notification_recipients', 'both' );
	}

	/**
	 * Rate-limit: only one notification per action per edit.
	 *
	 * @param string $action Action.
	 * @param int    $edit_id Edit ID.
	 */
	private function is_rate_limited( string $action, int $edit_id ): bool {
		return (bool) get_transient( "dhcc_notify_{$action}_{$edit_id}" );
	}

	/**
	 * Set rate-limit transient (1 hour).
	 *
	 * @param string $action Action.
	 * @param int    $edit_id Edit ID.
	 */
	private function set_rate_limit( string $action, int $edit_id ): void {
		set_transient( "dhcc_notify_{$action}_{$edit_id}", 1, HOUR_IN_SECONDS );
	}

	/**
	 * Add the line saying where a trainer manages edit-review mail (PRIV-L4), when there is a
	 * preferences page. The notices are plain text, so the URL is escaped for a non-HTML
	 * context (esc_url_raw(); esc_url() would turn `&` into an HTML entity).
	 *
	 * @param string $body Plain-text body.
	 * @return string Body with the line appended.
	 */
	private function with_trainer_prefs_line( string $body ): string {
		$prefs_url = EmailPrefsAjaxHandler::trainer_prefs_url();
		if ( '' === $prefs_url ) {
			return $body;
		}
		return $body . "\n\n" . sprintf(
			/* translators: %s: URL of the trainer section of the email preferences page */
			__( 'Manage your trainer email preferences: %s', 'dantian-course-cadence' ),
			esc_url_raw( $prefs_url )
		);
	}

	/**
	 * Send an email via wp_mail().
	 *
	 * @param string $to      Recipient email.
	 * @param string $subject Email subject.
	 * @param string $body    Plain-text body.
	 */
	private function send( string $to, string $subject, string $body ): void {
		$headers = [ 'Content-Type: text/plain; charset=UTF-8' ];

		wp_mail( $to, $subject, $body, $headers );
	}
}
