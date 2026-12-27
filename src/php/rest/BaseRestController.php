<?php
/**
 * Shared base for the plugin's REST controllers.
 *
 * Holds the six domain services, the admin/course/timeline/prompt permission
 * callbacks, and the shared argument validators and sanitizers. The concrete
 * controllers (course, timeline, prompt, workflow) extend this; route
 * registration and the security-headers filter live on the RestController
 * facade, not here.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

use WP_Error;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptEditService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineCopyService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/TestEmailSender.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AjaxSecurity.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptVersionService.php';

/**
 * Base REST controller.
 */
abstract class BaseRestController {

	/**
	 * The rows the last permission callback resolved and allowed, keyed by row id (PERF-29).
	 *
	 * Request-scoped hand-off to the handler: every permission callback empties it first, fills
	 * it only on the path that returns true, and permitted_prompt() / permitted_timeline() hand
	 * each row out once. A row is therefore never seen by a handler of another request, and never
	 * read again after the handler's own write.
	 *
	 * @var array{prompt: array<int, array<string, mixed>>, timeline: array<int, array<string, mixed>>}
	 */
	private array $permitted = [
		'prompt'   => [],
		'timeline' => [],
	];

	/**
	 * Constructor.
	 *
	 * @param TimelineService      $timeline_service  Timeline service.
	 * @param PromptService        $prompt_service    Prompt service.
	 * @param TestEmailSender      $test_email_sender Test email sender.
	 * @param PromptEditService    $edit_service      Edit service.
	 * @param TimelineCopyService  $copy_service      Copy service.
	 * @param PromptVersionService $version_service   Version service.
	 */
	public function __construct(
		protected TimelineService $timeline_service,
		protected PromptService $prompt_service,
		protected TestEmailSender $test_email_sender,
		protected PromptEditService $edit_service,
		protected TimelineCopyService $copy_service,
		protected PromptVersionService $version_service
	) {}

	/**
	 * Check if user has admin permissions
	 */
	public function check_admin_permission(): bool {
		$this->forget_permitted_rows();

		return current_user_can( 'manage_options' );
	}

	/**
	 * Validate positive integer
	 *
	 * @param mixed $param Param.
	 */
	public function validate_positive_int( $param ): bool {
		return absint( $param ) > 0;
	}

	/**
	 * Validate non-empty string
	 *
	 * @param mixed $param Param.
	 */
	public function validate_non_empty( $param ): bool {
		return ! empty( $param );
	}

	/**
	 * Validate audience type
	 * Security fix: HIGH-002 - Validate audience parameter values
	 *
	 * @param mixed $param Param.
	 */
	public function validate_audience( $param ): bool {
		// Handle null/empty values.
		if ( empty( $param ) ) {
			return false;
		}

		// Ensure it's a string and trim whitespace.
		$param = is_string( $param ) ? trim( $param ) : (string) $param;

		return in_array( $param, [ 'student', 'trainer', 'both' ], true );
	}

	/**
	 * Sanitize JSON field - returns array for internal use
	 * The repository will JSON-encode it when saving to database
	 *
	 * @param mixed $value Value.
	 */
	public function sanitize_json_field( $value ) {
		// If it's already an array, return it.
		if ( is_array( $value ) ) {
			return $value;
		}

		// If it's a JSON string, decode it.
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			return is_array( $decoded ) ? $decoded : [];
		}

		// Default to empty array.
		return [];
	}

	/**
	 * Reject a change to an immutable foreign key on an update (object-level authz / BOLA guard).
	 *
	 * A permission callback authorizes the caller against an object's CURRENT parent (its
	 * stored foreign key) — it never re-authorizes a different destination. If the update
	 * is then allowed to write an attacker-supplied parent id, the caller can re-parent the
	 * object into a container they were never authorized for (the foreign-key / mass-assignment
	 * shape of IDOR). Under the position-keyed delivery model (DECISIONS 2026-06-11) such
	 * reassignment also has no product use case. This is the single shared boundary every
	 * controller uses so the guard cannot be forgotten on a new update handler.
	 *
	 * @param array<string,mixed>|null $existing Stored record (null when there is no existing row — the create path).
	 * @param int                      $incoming Incoming foreign-key id from the request.
	 * @param string                   $key      Column name of the foreign key in $existing (e.g. 'course_id').
	 * @param string                   $code     WP_Error code to return on a mismatch (e.g. 'course_id_immutable').
	 * @param string                   $message  Human-readable error message (already translated).
	 * @return WP_Error|null WP_Error (HTTP 422) when the FK differs; null when it matches or there is no existing row.
	 */
	protected function reject_immutable_fk( $existing, int $incoming, string $key, string $code, string $message ): ?WP_Error {
		if ( ! is_array( $existing ) ) {
			return null;
		}
		if ( (int) ( $existing[ $key ] ?? 0 ) !== $incoming ) {
			return new WP_Error( $code, $message, [ 'status' => 422 ] );
		}
		return null;
	}

	/**
	 * Sanitize linked lessons to the positive integer ids of lessons that belong to the course.
	 *
	 * Only digit scalars survive (a nested array or float never coerces to a post id), and each
	 * id must be a lesson of $course_id as the active LMS provider reports it, so a prompt
	 * cannot link an unrelated public post. Under Native the provider has no lessons, so
	 * only lessons the prompt already links can come back.
	 *
	 * @param mixed $value     Raw linked_lessons value.
	 * @param int   $course_id Course the prompt belongs to (resolved from its timeline).
	 * @param int[] $stored    Lessons the prompt already links. They stay even when the provider does not list
	 *                         them, so an edit does not drop a lesson that is unpublished for now (D1).
	 * @return int[] Lesson IDs of the course, in request order, without duplicates.
	 */
	protected function sanitize_linked_lessons( $value, int $course_id, array $stored = [] ): array {
		$requested = [];
		foreach ( $this->sanitize_json_field( $value ) as $candidate ) {
			if ( ( is_int( $candidate ) || is_string( $candidate ) ) && ctype_digit( (string) $candidate ) && absint( $candidate ) > 0 ) {
				$requested[] = absint( $candidate );
			}
		}
		if ( [] === $requested || $course_id < 1 ) {
			return [];
		}

		$course_lesson_ids = array_map( 'intval', $stored );
		foreach ( Providers\LmsProviderRegistry::active()?->get_course_lessons( $course_id ) ?? [] as $topic ) {
			foreach ( $topic['lessons'] ?? [] as $lesson ) {
				$course_lesson_ids[] = (int) ( $lesson['id'] ?? 0 );
			}
		}

		return array_values( array_unique( array_intersect( $requested, $course_lesson_ids ) ) );
	}

	/**
	 * Sanitize and validate attachments array
	 * Security fix: HIGH-003 - Validate URLs to prevent malicious links
	 *
	 * Each item may be either the canonical object shape `{ url, label? }` or a bare
	 * URL string, which is normalised to `{ url, label: '' }`. Both shapes go through
	 * the identical URL safety checks, so accepting the lenient form never weakens
	 * validation — it only stops a client from silently losing an attachment by
	 * sending the "wrong" shape.
	 *
	 * @param mixed $value Attachments value.
	 * @return array Sanitized attachments (each `[ 'url' => string, 'label' => string ]`).
	 */
	public function sanitize_attachments( $value ): array {
		if ( empty( $value ) ) {
			return [];
		}

		// Decode if JSON string.
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : [];
		}

		if ( ! is_array( $value ) ) {
			return [];
		}

		$sanitized = [];
		foreach ( $value as $attachment ) {
			// Normalise a bare URL string to the canonical object shape.
			if ( is_string( $attachment ) && '' !== trim( $attachment ) ) {
				$attachment = [ 'url' => trim( $attachment ) ];
			}

			if ( ! is_array( $attachment ) ) {
				continue;
			}

			// Validate required fields — the URL must be a non-empty string.
			if ( empty( $attachment['url'] ) || ! is_string( $attachment['url'] ) ) {
				continue;
			}

			$url = esc_url_raw( $attachment['url'] );

			// Reject javascript: and data: URLs.
			if ( strpos( $url, 'javascript:' ) === 0 || strpos( $url, 'data:' ) === 0 ) {
				continue;
			}

			// Validate URL is from allowed domains or is internal.
			if ( ! $this->is_valid_attachment_url( $url ) ) {
				continue;
			}

			$sanitized[] = [
				'url'   => $url,
				'label' => sanitize_text_field( $attachment['label'] ?? '' ),
			];
		}

		return $sanitized;
	}

	/**
	 * Validate attachments: refuse the request when any attachment URL is not acceptable.
	 *
	 * sanitize_attachments() can only drop a rejected URL, which would let a save report
	 * success while silently losing the attachment. A validate_callback can fail the
	 * request, so the author is told which host to allow-list. Reuses is_valid_attachment_url()
	 * so the allow-list logic lives in one place.
	 *
	 * @param mixed            $value   Raw attachments value.
	 * @param \WP_REST_Request $request Request (unused).
	 * @param string           $param   Parameter name (unused).
	 * @return true|\WP_Error True when every attachment URL passes, WP_Error (400) otherwise.
	 */
	public function validate_attachments( $value, $request = null, $param = '' ) {
		unset( $request, $param );

		if ( empty( $value ) ) {
			return true;
		}

		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : [];
		}

		if ( ! is_array( $value ) ) {
			return true;
		}

		$rejected = [];
		foreach ( $value as $attachment ) {
			if ( is_string( $attachment ) && '' !== trim( $attachment ) ) {
				$attachment = [ 'url' => trim( $attachment ) ];
			}

			if ( ! is_array( $attachment ) || empty( $attachment['url'] ) || ! is_string( $attachment['url'] ) ) {
				continue;
			}

			$url = esc_url_raw( $attachment['url'] );

			if ( '' !== $url && 0 !== strpos( $url, 'javascript:' ) && 0 !== strpos( $url, 'data:' ) && $this->is_valid_attachment_url( $url ) ) {
				continue;
			}

			$host       = wp_parse_url( '' !== $url ? $url : $attachment['url'], PHP_URL_HOST );
			$rejected[] = is_string( $host ) && '' !== $host ? $host : sanitize_text_field( $attachment['url'] );
		}

		if ( empty( $rejected ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_invalid_param',
			sprintf(
				/* translators: %s: comma-separated list of rejected attachment hosts. */
				__( 'The attachment link could not be saved because this host is not allowed: %s. Add it under Settings → Workflow → Guidance-page attachment links → Allowed Attachment Domains, or use a link on this site.', 'dantian-course-cadence' ),
				implode( ', ', array_unique( $rejected ) )
			),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Check if attachment URL is valid
	 * Security fix: HIGH-003 - URL validation for attachments
	 *
	 * @param string $url URL to check.
	 * @return bool True if valid, false otherwise
	 */
	private function is_valid_attachment_url( string $url ): bool {
		// Validate URL has valid scheme.
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || ! in_array( strtolower( $parsed['scheme'] ), [ 'http', 'https' ], true ) ) {
			return false;
		}

		if ( empty( $parsed['host'] ) ) {
			return false;
		}

		// PHP-3: reject userinfo outright ("https://trusted.example@evil.tld/" renders as
		// a trusted-looking link but navigates to evil.tld).
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}

		$host = strtolower( $parsed['host'] );

		// Internal URLs: the PARSED host must equal the site (or home) host. A raw string
		// prefix match let "https://site.example.evil.tld/" and the userinfo form through.
		foreach ( [ get_site_url(), home_url() ] as $internal_url ) {
			$internal_host = wp_parse_url( $internal_url, PHP_URL_HOST );
			if ( is_string( $internal_host ) && '' !== $internal_host && strtolower( $internal_host ) === $host ) {
				return true;
			}
		}

		// LOW-1: enforce the allow-list (deny-by-default). Attachment URLs are
		// rendered as links on the student-facing guidance pages (they are not
		// attached to emails), so a list that does not actually restrict is a
		// phishing-injection vector from a compromised or careless author account. The Allowed Attachment Domains setting
		// (Settings -> Workflow) is only meaningful if unlisted hosts are rejected.
		// LOW-2: match on host equality or a dot-anchored suffix — never substring,
		// which let "notdropbox.com" and "dropbox.com.attacker.example" pass.
		foreach ( $this->get_allowed_attachment_domains() as $domain ) {
			$domain = strtolower( ltrim( (string) $domain, '.' ) );
			if ( '' === $domain ) {
				continue;
			}
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}

		// Not an internal URL and host is not on the allow-list: reject.
		return false;
	}

	/**
	 * Get allowed attachment domains.
	 */
	private function get_allowed_attachment_domains(): array {
		$defaults = [
			'drive.google.com',
			'dropbox.com',
			'onedrive.live.com',
		];

		$option_domains = get_option( 'dhcc_allowed_attachment_domains', [] );
		if ( is_string( $option_domains ) ) {
			$option_domains = preg_split( "/[\r\n]+/", str_replace( [ "\r\n", "\r", ',' ], "\n", $option_domains ) );
		}

		if ( ! is_array( $option_domains ) ) {
			$option_domains = [];
		}

		$normalized = array_filter( array_map( 'trim', $option_domains ) );
		$normalized = array_map( static fn( $domain ) => strtolower( preg_replace( '/^https?:\/\//', '', $domain ) ), $normalized );
		$allowed    = array_values( array_unique( array_merge( $defaults, $normalized ) ) );

		return (array) apply_filters( 'dantian_course_cadence_allowed_attachment_domains', $allowed );
	}

	/**
	 * Check if user can manage specific course
	 * Security fix: CRIT-006 - Granular permission checking
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise
	 */
	public function check_course_permission( WP_REST_Request $request ) {
		$this->forget_permitted_rows();

		// Must be admin or assigned trainer.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$course_id = $request->get_param( 'course_id' );
		if ( ! $course_id ) {
			return new WP_Error( 'missing_course', CourseHelper::labels()['id_required'], [ 'status' => 400 ] );
		}

		// Check if user is trainer for this course.
		if ( $this->is_trainer_for_course( get_current_user_id(), (int) $course_id ) ) {
			return true;
		}

		return new WP_Error( 'forbidden', CourseHelper::labels()['manage_forbidden'], [ 'status' => rest_authorization_required_code() ] );
	}

	/**
	 * Check if user can manage specific timeline
	 * Security fix: CRIT-006 - Granular permission checking
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise
	 */
	public function check_timeline_permission( WP_REST_Request $request ) {
		$this->forget_permitted_rows();

		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$timeline_id = $request->get_param( 'timeline_id' );
		if ( ! $timeline_id ) {
			return new WP_Error( 'missing_timeline', __( 'Timeline ID required.', 'dantian-course-cadence' ), [ 'status' => 400 ] );
		}

		// Resolve the course server-side. A missing timeline gets the same answer as a
		// foreign one: a distinct 404 here would let any caller probe which ids exist.
		// Administrators returned above and are unaffected.
		$timeline = $this->timeline_service->get_timeline_by_id( (int) $timeline_id );
		if ( $timeline && $this->is_trainer_for_course( get_current_user_id(), (int) $timeline['course_id'] ) ) {
			$this->permitted['timeline'][ (int) $timeline['id'] ] = $timeline;
			return true;
		}

		return new WP_Error( 'forbidden', __( 'You do not have permission to manage this timeline.', 'dantian-course-cadence' ), [ 'status' => rest_authorization_required_code() ] );
	}

	/**
	 * Check if user can manage specific prompt
	 * Security fix: CRIT-006 - Granular permission checking
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|WP_Error True if allowed, WP_Error otherwise
	 */
	public function check_prompt_permission( WP_REST_Request $request ) {
		$this->forget_permitted_rows();

		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$prompt_id = $request->get_param( 'prompt_id' );
		if ( ! $prompt_id ) {
			return new WP_Error( 'missing_prompt', __( 'Prompt ID required.', 'dantian-course-cadence' ), [ 'status' => 400 ] );
		}

		// Resolve prompt -> timeline -> course server-side. A missing prompt (or orphaned
		// timeline) gets the same answer as a foreign one: a distinct 404 here would let
		// any caller probe which ids exist. Administrators returned above and are unaffected.
		$prompt   = $this->prompt_service->get_prompt_by_id( (int) $prompt_id );
		$timeline = $prompt ? $this->timeline_service->get_timeline_by_id( (int) $prompt['timeline_id'] ) : null;
		if ( $timeline && $this->is_trainer_for_course( get_current_user_id(), (int) $timeline['course_id'] ) ) {
			$this->permitted['prompt'][ (int) $prompt['id'] ]     = $prompt;
			$this->permitted['timeline'][ (int) $timeline['id'] ] = $timeline;
			return true;
		}

		return new WP_Error( 'forbidden', __( 'You do not have permission to manage this prompt.', 'dantian-course-cadence' ), [ 'status' => rest_authorization_required_code() ] );
	}

	/**
	 * The prompt row this request's permission check resolved, or a fresh read.
	 *
	 * For a handler's first, pre-write read of the prompt the route authorized: the row
	 * check_prompt_permission() loaded is handed out once, then forgotten, so a later read in the
	 * same handler (after a write) goes to the service. An administrator's check loads nothing,
	 * and any other id falls back to the service too.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return array<string, mixed>|null Prompt row, or null when it does not exist.
	 */
	protected function permitted_prompt( int $prompt_id ): ?array {
		if ( isset( $this->permitted['prompt'][ $prompt_id ] ) ) {
			$prompt = $this->permitted['prompt'][ $prompt_id ];
			unset( $this->permitted['prompt'][ $prompt_id ] );
			return $prompt;
		}

		return $this->prompt_service->get_prompt_by_id( $prompt_id );
	}

	/**
	 * The timeline row this request's permission check resolved, or a fresh read.
	 *
	 * The timeline form of permitted_prompt(): the row check_timeline_permission() (or
	 * check_prompt_permission(), for the prompt's own timeline) loaded is handed out once.
	 *
	 * @param int $timeline_id Timeline ID.
	 * @return array<string, mixed>|null Timeline row, or null when it does not exist.
	 */
	protected function permitted_timeline( int $timeline_id ): ?array {
		if ( isset( $this->permitted['timeline'][ $timeline_id ] ) ) {
			$timeline = $this->permitted['timeline'][ $timeline_id ];
			unset( $this->permitted['timeline'][ $timeline_id ] );
			return $timeline;
		}

		return $this->timeline_service->get_timeline_by_id( $timeline_id );
	}

	/**
	 * Drop every row an earlier permission check handed off.
	 *
	 * Called first by every permission callback of this controller, so a row can only reach the
	 * handler of the request whose check loaded it (a /batch/v1 sub-request or a second
	 * dispatch on the same controller never sees an earlier request's row).
	 */
	private function forget_permitted_rows(): void {
		$this->permitted = [
			'prompt'   => [],
			'timeline' => [],
		];
	}

	/**
	 * Refuse a non-administrator's write to a prompt whose week is locked (D-4).
	 *
	 * The same server-side lock suggest_edit() and approve_edit() enforce, applied to the
	 * direct REST writes an instructor can reach (update, delete, rollback, move). Call it
	 * only after check_prompt_permission() has passed, so a missing or foreign id has already
	 * had the one not-found answer and the lock is never an existence oracle (D0032).
	 * Administrators are exempt; a Rolling timeline is never locked.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return WP_Error|null 409 `dhcc_week_locked`, or null when the write may proceed.
	 */
	protected function reject_trainer_locked_week( int $prompt_id ): ?WP_Error {
		if ( current_user_can( 'manage_options' ) ) {
			return null;
		}

		return $this->week_locked_error( $this->edit_service->get_week_lock_reason( $prompt_id ) );
	}

	/**
	 * Refuse a non-administrator's write that lands on, or shifts, a locked week of a timeline.
	 *
	 * The week-position form of reject_trainer_locked_week(): a move INTO a week checks that
	 * one week, as does a create; an insert_week checks every week it would shift. The first locked week in the
	 * inclusive range refuses the write. Administrators are exempt; a Rolling timeline is never
	 * locked. Call it only after the route's permission callback has passed.
	 *
	 * @param array $timeline   Timeline row.
	 * @param int   $first_week First week of the range.
	 * @param int   $last_week  Last week of the range (a value below $first_week checks $first_week only).
	 * @return WP_Error|null 409 `dhcc_week_locked`, or null when the write may proceed.
	 */
	protected function reject_trainer_locked_weeks( array $timeline, int $first_week, int $last_week ): ?WP_Error {
		if ( current_user_can( 'manage_options' ) || TimelineService::is_rolling( $timeline ) ) {
			return null;
		}

		$last_week = max( $first_week, $last_week );
		for ( $week = $first_week; $week <= $last_week; $week++ ) {
			$error = $this->week_locked_error( $this->edit_service->get_timeline_week_lock_reason( $timeline, $week ) );
			if ( $error ) {
				return $error;
			}
		}

		return null;
	}

	/**
	 * The 409 for a locked week, or null when there is no lock reason.
	 *
	 * @param string $reason Translated lock reason, '' when the week is editable.
	 * @return WP_Error|null Error.
	 */
	private function week_locked_error( string $reason ): ?WP_Error {
		if ( '' === $reason ) {
			return null;
		}

		return new WP_Error( 'dhcc_week_locked', $reason, [ 'status' => 409 ] );
	}

	/**
	 * Helper: Check if user is trainer for course
	 * Security fix: CRIT-006 - Ownership validation
	 *
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @return bool True if trainer, false otherwise
	 */
	private function is_trainer_for_course( int $user_id, int $course_id ): bool {
		if ( ! $user_id || ! $course_id ) {
			return false;
		}

		// Single source of truth for trainer identity (course/class membership, no WP
		// capability floor by design; see AjaxSecurity::user_is_trainer_for_course()).
		// Callers handle the manage_options exemption first, so the admin short-circuit
		// inside the helper never changes the outcome here.
		return AjaxSecurity::user_is_trainer_for_course( $user_id, $course_id );
	}
}
