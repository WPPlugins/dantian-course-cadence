<?php
/**
 * Session-linked prompts (1.1.0): link a prompt to one Training Hub session.
 *
 * Linking files the prompt in the week its session falls in, once (D-23). After that the prompt
 * never moves on its own: a cadence is structured for pedagogy, so a moved, cancelled or replaced
 * session only flags the prompt for the admin (D-24, D-27, SessionDriftService). Sessions are read only
 * through Training Hub's `dthub_session_allocation` contract (D0063), via SessionAllocation.
 *
 * Linking is an administrator action (D-17): the meta capability `dhcc_link_sessions` maps to
 * `manage_options`, so a later role setting can widen it without touching the callers.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

defined( 'ABSPATH' ) || exit;

require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';

/**
 * Links prompts to Training Hub sessions and lists a timeline's linkable sessions.
 */
final class SessionLinkService {

	/**
	 * Meta capability for linking and unlinking (D-17). Mapped to manage_options.
	 */
	public const CAP = 'dhcc_link_sessions';

	/**
	 * Timeline service.
	 *
	 * @var TimelineService
	 */
	private TimelineService $timelines;

	/**
	 * Prompt service.
	 *
	 * @var PromptService
	 */
	private PromptService $prompts;

	/**
	 * Constructor.
	 *
	 * @param TimelineService|null $timelines Timeline service.
	 * @param PromptService|null   $prompts   Prompt service.
	 */
	public function __construct( ?TimelineService $timelines = null, ?PromptService $prompts = null ) {
		$this->timelines = $timelines ?? new TimelineService();
		$this->prompts   = $prompts ?? new PromptService();
	}

	/**
	 * Register the capability mapping. Runs on every request type, so REST and admin agree.
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', [ self::class, 'map_capability' ], 10, 2 );
	}

	/**
	 * Map the link capability to manage_options (D-17: administrators only for now).
	 *
	 * @param string[] $caps Primitive capabilities required.
	 * @param string   $cap  Capability being checked.
	 * @return string[]
	 */
	public static function map_capability( $caps, $cap ): array {
		return self::CAP === $cap ? [ 'manage_options' ] : (array) $caps;
	}

	/**
	 * Whether a timeline can carry session links: Training Hub answers, and the timeline is
	 * fixed (D-07; a rolling timeline's weeks count from each student's enrolment).
	 *
	 * @param array $timeline Timeline row.
	 */
	public static function is_linkable( array $timeline ): bool {
		return SessionAllocation::is_available() && ! TimelineService::is_rolling( $timeline );
	}

	/**
	 * A timeline's linkable sessions, in date order, each with its week and a display label.
	 *
	 * The ordinal ("Tutorial 6") counts sessions of the same type within the timeline's span; it
	 * is for display only and never stored (D-13).
	 *
	 * @param array $timeline Timeline row.
	 * @return list<array{session_id:int, type:string, date_local:string, start_local:string, end_local:string, location:string, ordinal:int, week:int, label:string}>|null
	 *         Null when Training Hub cannot answer (absent, provider mismatch, malformed answer),
	 *         or the timeline is rolling or has no dated span.
	 */
	public function sessions_for_timeline( array $timeline ): ?array {
		if ( ! self::is_linkable( $timeline ) ) {
			return null;
		}
		$provider = Providers\LmsProviderRegistry::active();
		$range    = $this->span( $timeline );
		if ( null === $provider || null === $range ) {
			return null;
		}
		$sessions = SessionAllocation::sessions( (string) $provider->get_id(), (int) $timeline['course_id'], $range['from'], $range['to'] );
		if ( null === $sessions ) {
			return null;
		}

		$total  = TimelineService::get_total_weeks( $timeline );
		$counts = [];
		$out    = [];
		foreach ( $sessions as $session ) {
			$type            = (string) $session['type'];
			$counts[ $type ] = ( $counts[ $type ] ?? 0 ) + 1;
			$week            = $this->timelines->calculate_week_number( $timeline, $session['date_local'] . ' 00:00:00' );
			$label_type      = 'clinic' === $type ? __( 'Clinic', 'dantian-course-cadence' ) : __( 'Tutorial', 'dantian-course-cadence' );
			$out[]           = [
				'session_id'  => (int) $session['session_id'],
				'type'        => $type,
				'date_local'  => (string) $session['date_local'],
				'start_local' => (string) $session['start_local'],
				'end_local'   => (string) $session['end_local'],
				'location'    => (string) $session['location'],
				'ordinal'     => $counts[ $type ],
				'week'        => ( $week >= 1 && $week <= $total ) ? $week : 0,
				/* translators: 1: session type (Tutorial or Clinic), 2: its number in this timeline, 3: the session's date, time and place. */
				'label'       => sprintf( __( '%1$s %2$d — %3$s', 'dantian-course-cadence' ), $label_type, $counts[ $type ], self::details( $session ) ),
			];
		}
		return $out;
	}

	/**
	 * Link a prompt to a session: move it to the session's week (through the sanctioned move,
	 * D-03′), then record the link.
	 *
	 * A link that moves the prompt writes the link inside move_prompt()'s transaction, so the move,
	 * the link and any re-send commit or roll back together; a failure leaves the prompt as it was
	 * (`link_failed`).
	 *
	 * @param int           $prompt_id     Prompt ID.
	 * @param int           $session_id    Training Hub session id.
	 * @param int           $expected_week Week the caller believes the prompt is at (concurrency check).
	 * @param callable|null $weeks_open    Optional lock check, fn( array $timeline, int $to_week ): bool;
	 *                                     false refuses with `week_locked` before anything is written.
	 * @param bool          $resend        D-31: the link moves the prompt to a later week whose emails
	 *                                     have not gone out, and it goes again there to the people who
	 *                                     had it (PromptService::resend_refusal()).
	 * @return array{linked:bool, from_week:int, to_week:int, session:array, resent_count:int, target_dispatched:bool}|string
	 *         The result, or an error code: prompt_not_found | rolling_timeline |
	 *         session_lookup_unavailable | week_changed | invalid_session |
	 *         session_outside_timeline | week_locked | link_failed, a resend_refusal() code,
	 *         or a move_prompt() refusal code.
	 */
	public function link( int $prompt_id, int $session_id, int $expected_week, ?callable $weeks_open = null, bool $resend = false ) {
		$prompt   = $this->prompts->get_prompt_by_id( $prompt_id );
		$timeline = $prompt ? $this->timelines->get_timeline_by_id( (int) $prompt['timeline_id'] ) : null;
		if ( ! $prompt || ! $timeline ) {
			return 'prompt_not_found';
		}
		if ( TimelineService::is_rolling( $timeline ) ) {
			return 'rolling_timeline';
		}
		$from_week = (int) $prompt['week_number'];
		if ( $from_week !== $expected_week ) {
			return 'week_changed';
		}
		$sessions = $this->sessions_for_timeline( $timeline );
		if ( null === $sessions ) {
			return 'session_lookup_unavailable';
		}
		$session = null;
		foreach ( $sessions as $candidate ) {
			if ( $candidate['session_id'] === $session_id ) {
				$session = $candidate;
				break;
			}
		}
		if ( null === $session ) {
			return 'invalid_session';
		}
		if ( $session['week'] < 1 ) {
			return 'session_outside_timeline';
		}

		$to_week = $session['week'];
		if ( null !== $weeks_open && ! $weeks_open( $timeline, $to_week ) ) {
			return 'week_locked';
		}
		if ( $resend ) {
			$preflight = $this->prompts->get_move_preflight( $prompt_id );
			$refusal   = null === $preflight ? 'prompt_not_found' : $this->prompts->resend_refusal( $preflight, $from_week, $to_week );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		$link       = [
			'session_id'    => $session['session_id'],
			'session_type'  => $session['type'],
			'session_date'  => $session['date_local'],
			'session_state' => 'linked',
		];
		$audit      = [
			'week_number'  => $to_week,
			'from_week'    => $from_week,
			'session_id'   => $session['session_id'],
			'session_type' => $session['type'],
			'session_date' => $session['date_local'],
		];
		$resent     = 0;
		$dispatched = false;
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
		SessionDriftService::forget( $prompt_id ); // A new link starts with a clean check.
		if ( $to_week === $from_week ) {
			$written = $this->prompts->update_prompt( $prompt_id, [ 'timeline_id' => (int) $timeline['id'] ] + $link, 'dhcc_prompt_session_linked', $audit );
			if ( ! $written ) {
				return 'link_failed';
			}
		} else {
			$moved = $this->prompts->move_prompt( $prompt_id, $to_week, $from_week, $resend, $link );
			if ( ! is_array( $moved ) ) {
				return 'move_failed' === $moved ? 'link_failed' : (string) $moved;
			}
			$resent     = (int) $moved['resent_count'];
			$dispatched = ! empty( $moved['target_dispatched'] );
			require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
			( new AuditService() )->log( 'dhcc_prompt_session_linked', 'prompt', $prompt_id, [ 'timeline_id' => (int) $timeline['id'] ] + $audit, get_current_user_id() );
		}

		SessionDriftService::links_changed();
		return [
			'linked'            => true,
			'from_week'         => $from_week,
			'to_week'           => $to_week,
			'session'           => $session,
			'resent_count'      => $resent,
			'target_dispatched' => $dispatched,
		];
	}

	/**
	 * Remove a prompt's session link. The prompt stays in its week.
	 *
	 * @param int $prompt_id Prompt ID.
	 * @return true|string True, or prompt_not_found | not_linked | unlink_failed.
	 */
	public function unlink( int $prompt_id ) {
		$prompt = $this->prompts->get_prompt_by_id( $prompt_id );
		if ( ! $prompt ) {
			return 'prompt_not_found';
		}
		if ( empty( $prompt['session_id'] ) ) {
			return 'not_linked';
		}
		$written = $this->prompts->update_prompt(
			$prompt_id,
			[
				'timeline_id'   => (int) $prompt['timeline_id'],
				'session_id'    => null,
				'session_type'  => null,
				'session_date'  => null,
				'session_state' => null,
			],
			'dhcc_prompt_session_unlinked',
			[
				'week_number' => (int) $prompt['week_number'],
				'session_id'  => (int) $prompt['session_id'],
			]
		);
		if ( ! $written ) {
			return 'unlink_failed';
		}
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
		SessionDriftService::forget( $prompt_id );
		SessionDriftService::links_changed();
		return true;
	}

	/**
	 * A prompt row's link for output, or null when it is not linked.
	 *
	 * @param array $prompt Prompt row.
	 * @return array{session_id:int, session_type:string, session_date:string, session_state:string}|null
	 */
	public static function link_of( array $prompt ): ?array {
		$id = (int) ( $prompt['session_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		return [
			'session_id'    => $id,
			'session_type'  => (string) ( $prompt['session_type'] ?? '' ),
			'session_date'  => (string) ( $prompt['session_date'] ?? '' ),
			'session_state' => (string) ( $prompt['session_state'] ?? 'linked' ),
		];
	}

	/**
	 * A stored link's short label for badges: "Tutorial · 22 Jan 2030" (the site's date format).
	 *
	 * @param array $link A link_of() result.
	 */
	public static function link_label( array $link ): string {
		$type = 'clinic' === $link['session_type'] ? __( 'Clinic', 'dantian-course-cadence' ) : __( 'Tutorial', 'dantian-course-cadence' );
		$day  = '' !== $link['session_date'] ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $link['session_date'], wp_timezone() ) : false;
		if ( false === $day ) {
			return $type;
		}
		/* translators: 1: session type (Tutorial or Clinic), 2: session date */
		return sprintf( __( '%1$s · %2$s', 'dantian-course-cadence' ), $type, wp_date( (string) get_option( 'date_format' ), $day->getTimestamp() ) );
	}

	/**
	 * What a link's state means for the admin, '' while it is simply linked.
	 *
	 * @param array $link A link_of() result.
	 */
	public static function link_warning( array $link ): string {
		switch ( $link['session_state'] ) {
			case 'moved':
				return __( 'Session moved', 'dantian-course-cadence' );
			case 'gone':
				return __( 'Session cancelled or removed', 'dantian-course-cadence' );
			case 'outside':
				return __( 'Session outside timeline', 'dantian-course-cadence' );
			default:
				return '';
		}
	}

	/**
	 * The session's date, time and place, without its type (the label adds "Tutorial 6").
	 *
	 * @param array $session Validated session.
	 */
	private static function details( array $session ): string {
		$parts = explode( ', ', SessionAllocation::describe( $session ) );
		array_shift( $parts );
		return implode( ', ', $parts );
	}

	/**
	 * A fixed timeline's dated span: the first day of week 1 through the last day of its last week.
	 *
	 * @param array $timeline Timeline row.
	 * @return array{from:string, to:string}|null
	 */
	private function span( array $timeline ): ?array {
		$total = TimelineService::get_total_weeks( $timeline );
		if ( $total < 1 ) {
			return null;
		}
		$first = SessionAllocation::week_window( $this->timelines, $timeline, 1 );
		$last  = SessionAllocation::week_window( $this->timelines, $timeline, $total );
		if ( null === $first || null === $last ) {
			return null;
		}
		return [
			'from' => $first['from'],
			'to'   => $last['to'],
		];
	}
}
