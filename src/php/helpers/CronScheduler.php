<?php
/**
 * Cron scheduling helper.
 *
 * Responsible for computing the correct next-run timestamp
 * based on the configured day-of-week and time-of-day settings,
 * and for rescheduling the weekly dispatch event.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cron scheduler.
 */
final class CronScheduler {

	/**
	 * The WP-Cron hook name for the weekly email dispatch.
	 */
	const HOOK = 'dantian_course_cadence_weekly_guidance_dispatch';

	/**
	 * The WP-Cron hook name for the daily session-plan pass (D-12, EmailService::dispatch_session_plans()).
	 */
	public const SESSION_PLAN_HOOK = 'dantian_course_cadence_session_plan_daily';

	/**
	 * Option: Unix timestamp (as time()) the moment the current dispatch schedule
	 * (the day/time pair the weekly event currently runs on) came into force.
	 * The watchdog does not judge `incomplete` for occurrences before it — a
	 * schedule change makes `previous_occurrence()` compute an occurrence that
	 * never existed under the schedule in force at that moment.
	 */
	public const OPTION_SCHEDULE_ANCHORED_AT = 'dhcc_dispatch_schedule_anchored_at';

	/**
	 * Option: Unix timestamp (as time()) of the moment a deactivation began. Run-time lock state,
	 * written autoload-off so a racing request reads it from the DB rather than from the stale
	 * alloptions snapshot it loaded earlier; deleted on activation and by every uninstall
	 * (StoredNames::CACHE_OPTIONS).
	 */
	public const OPTION_DEACTIVATING = 'dhcc_deactivating';

	/**
	 * Seconds a deactivation marker stays fresh. Past it the cron self-heal works again, so a
	 * reactivation that skipped the activation hook (a direct `active_plugins` edit) cannot
	 * disable the heal for good.
	 */
	public const DEACTIVATING_TTL = 300;

	/**
	 * Valid lowercase weekday names accepted as the dispatch day.
	 */
	public const DISPATCH_DAYS = [ 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ];

	/**
	 * Dispatch time-of-day used whenever the stored value is missing or unusable.
	 */
	public const DEFAULT_DISPATCH_TIME = '09:00';

	/**
	 * A schedule listener left its re-anchor to the sibling option's listener (see
	 * sibling_pending()) and no reschedule() has run since. Cleared by reschedule(); while
	 * set, reschedule_deferred() re-anchors once at the end of the request.
	 *
	 * @var bool
	 */
	private static bool $reanchor_deferred = false;

	/**
	 * Normalise any value to a valid lowercase weekday, falling back to 'monday'.
	 *
	 * Used both as the `dhcc_email_day` setting sanitize_callback (so an empty or
	 * invalid value can never persist) and as a defensive guard on read.
	 * get_option()'s default only applies to a missing row, not an empty string,
	 * so an empty stored value would otherwise reach DateTime::modify( 'last ' )
	 * / "next " and break the week math and this scheduler.
	 *
	 * @param mixed $day Raw day value (stored option or POSTed setting).
	 * @return string A guaranteed-valid lowercase weekday name.
	 */
	public static function sanitize_day( $day ): string {
		$day = strtolower( trim( (string) $day ) );
		return in_array( $day, self::DISPATCH_DAYS, true ) ? $day : 'monday';
	}

	/**
	 * The configured dispatch weekday, always a valid lowercase day name.
	 *
	 * @return string
	 */
	public static function get_dispatch_day(): string {
		return self::sanitize_day( get_option( 'dhcc_email_day', 'monday' ) );
	}

	/**
	 * Normalise any value to a zero-padded 24-hour "HH:MM" dispatch time.
	 *
	 * The counterpart of sanitize_day() for `dhcc_email_time`: used both as that
	 * setting's sanitize_callback and as a defensive guard on read. get_option()'s
	 * default only applies to a missing row, so an empty or malformed stored value
	 * (a hand-edited option, an import, a browser that posted a bare hour) would
	 * otherwise reach DateTimeImmutable::setTime(), which coerces silently and
	 * moves the whole dispatch schedule rather than failing.
	 *
	 * @param mixed $time Raw time value (stored option or POSTed setting).
	 * @return string A guaranteed-valid 24-hour "HH:MM" time.
	 */
	public static function sanitize_time( $time ): string {
		$time = is_scalar( $time ) ? trim( (string) $time ) : '';

		if ( 1 !== preg_match( '/^(\d{1,2}):(\d{1,2})$/', $time, $parts ) ) {
			return self::DEFAULT_DISPATCH_TIME;
		}

		$hour   = (int) $parts[1];
		$minute = (int) $parts[2];

		if ( 23 < $hour || 59 < $minute ) {
			return self::DEFAULT_DISPATCH_TIME;
		}

		return sprintf( '%02d:%02d', $hour, $minute );
	}

	/**
	 * The configured dispatch time, always a valid zero-padded "HH:MM".
	 *
	 * @return string
	 */
	public static function get_dispatch_time(): string {
		return self::sanitize_time( get_option( 'dhcc_email_time', self::DEFAULT_DISPATCH_TIME ) );
	}

	/**
	 * Split a dispatch time into its hour and minute, sanitising it first.
	 *
	 * The one parse: get_next_timestamp() and previous_occurrence() must agree on
	 * what "09:15" (or a malformed value) means, or the schedule and the "which
	 * dispatch should already have run" arithmetic drift apart.
	 *
	 * @param string $time Dispatch time "HH:MM" (any value sanitize_time() accepts).
	 * @return array{0:int,1:int} Hour (0-23) and minute (0-59).
	 */
	private static function parse_time( string $time ): array {
		$parts = explode( ':', self::sanitize_time( $time ) );

		return [ (int) $parts[0], (int) $parts[1] ];
	}

	/**
	 * Calculate the next UTC timestamp for the configured day + time.
	 *
	 * Uses the WordPress site timezone so that the admin-facing
	 * "Monday 09:15" setting means Monday 09:15 in the site's
	 * configured timezone, regardless of server UTC offset.
	 *
	 * @param string|null $day  Day name (e.g. 'monday'). Defaults to saved option.
	 * @param string|null $time 24-hour time (e.g. '09:15'). Defaults to saved option.
	 * @return int UTC timestamp for the next matching day+time.
	 */
	public static function get_next_timestamp( ?string $day = null, ?string $time = null ): int {
		$day                   = self::sanitize_day( $day ?? get_option( 'dhcc_email_day', 'monday' ) );
		list( $hour, $minute ) = self::parse_time( $time ?? self::get_dispatch_time() );

		$tz  = wp_timezone();
		$now = new \DateTimeImmutable( 'now', $tz );

		$today_name = strtolower( $now->format( 'l' ) );

		// If today is the configured day and the time hasn't passed yet, use today.
		if ( strtolower( $day ) === $today_name ) {
			$candidate = $now->setTime( $hour, $minute, 0 );
			if ( $candidate > $now ) {
				return $candidate->getTimestamp();
			}
		}

		// Otherwise, advance to the next occurrence of the configured day.
		$next = new \DateTimeImmutable( "next {$day}", $tz );
		$next = $next->setTime( $hour, $minute, 0 );

		return $next->getTimestamp();
	}

	/**
	 * The most recent scheduled dispatch occurrence at or before $now.
	 *
	 * Pure schedule arithmetic — no options, no WP-Cron state — so callers can reason
	 * about "which dispatch should already have run" deterministically.
	 * TimelineService::last_unsuppressed_dispatch() layers break periods on top of this.
	 * Operates in whatever timezone $now carries; site-local naive datetimes
	 * (current_time( 'mysql' )) are the expected input.
	 *
	 * @param \DateTimeImmutable $now  Reference moment.
	 * @param string             $day  Dispatch weekday name (sanitised like the option).
	 * @param string             $time Dispatch time "HH:MM" (sanitised like the option).
	 * @return \DateTimeImmutable The occurrence at or before $now.
	 */
	public static function previous_occurrence( \DateTimeImmutable $now, string $day, string $time ): \DateTimeImmutable {
		$day                   = self::sanitize_day( $day );
		list( $hour, $minute ) = self::parse_time( $time );

		// ISO weekday: monday = 1 … sunday = 7, the order of DISPATCH_DAYS.
		$target_dow = (int) array_search( $day, self::DISPATCH_DAYS, true ) + 1;
		$now_dow    = (int) $now->format( 'N' );
		$delta      = ( $now_dow - $target_dow + 7 ) % 7;

		$occurrence = $now->setTime( $hour, $minute, 0 )->modify( '-' . $delta . ' days' );
		if ( $occurrence > $now ) {
			$occurrence = $occurrence->modify( '-7 days' );
		}

		return $occurrence;
	}

	/**
	 * Mark a deactivation as under way: the first thing Deactivation::run() does.
	 *
	 * Every unschedule is a separate write of the `cron` option and core writes `active_plugins`
	 * last, so a request already in flight still sees the plugin active while its events vanish,
	 * and its `init` self-heal re-arms them. While the marker is fresh, deactivating() lets every
	 * re-arm path stand down.
	 */
	public static function mark_deactivating(): void {
		update_option( self::OPTION_DEACTIVATING, time(), false );
	}

	/**
	 * Clear the deactivation marker (activation).
	 */
	public static function clear_deactivating(): void {
		delete_option( self::OPTION_DEACTIVATING );
	}

	/**
	 * Whether a deactivation began within DEACTIVATING_TTL seconds.
	 *
	 * The ONE check every re-arm path shares. The row is not autoloaded, so this reads the DB.
	 *
	 * @return bool
	 */
	public static function deactivating(): bool {
		return (int) get_option( self::OPTION_DEACTIVATING, 0 ) > time() - self::DEACTIVATING_TTL;
	}

	/**
	 * Schedule the weekly dispatch event if it does not already exist.
	 *
	 * Called on plugin activation.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			// False when a `pre_schedule_event` listener stood the schedule down (Activation::ensure_cron_events()
			// during a deactivation): no event, so no new anchor.
			if ( false !== wp_schedule_event( self::get_next_timestamp(), 'weekly', self::HOOK ) ) {
				update_option( self::OPTION_SCHEDULE_ANCHORED_AT, time(), false );
			}
		}
	}

	/**
	 * Keep the daily session-plan pass (D-12) scheduled exactly while it has work: Training Hub
	 * publishes the allocation and the mode is not `all_weeks`, or a prompt is linked to a session
	 * (the pass runs the drift check, D-02′). Otherwise the event is removed,
	 * so a site without Training Hub carries no extra cron event.
	 *
	 * The init self-heal calls it without `$probe_links`, so it reads only options: whether a prompt
	 * is linked is a table read, so there it neither adds nor removes the event on that account and
	 * leaves it as it is. The places that change the answer (link, unlink, delete) and the cron
	 * passes themselves call it with `$probe_links`; the weekly dispatch's call re-creates a daily
	 * event a truncated cron array lost.
	 *
	 * @param bool $probe_links Also read whether any prompt is linked to a session.
	 */
	public static function sync_session_plan_pass( bool $probe_links = false ): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionDriftService.php';
		require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
		$scheduled = false !== wp_next_scheduled( self::SESSION_PLAN_HOOK );
		$wanted    = SessionAllocation::is_available() && SessionAllocation::MODE_ALL_WEEKS !== SessionAllocation::mode();
		if ( ! $wanted && SessionDriftService::is_available() ) {
			// D-02′: it also runs the session drift check, so it stays scheduled while any prompt
			// is linked, whatever the routing mode.
			if ( ! $probe_links ) {
				return;
			}
			$wanted = ( new PromptRepository() )->has_linked_prompts();
		}
		if ( $wanted && ! $scheduled ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::SESSION_PLAN_HOOK );
		} elseif ( ! $wanted && $scheduled ) {
			wp_unschedule_hook( self::SESSION_PLAN_HOOK );
		}
	}

	/**
	 * Unschedule every instance of the weekly dispatch event.
	 *
	 * Called on plugin deactivation and by reschedule(). It removes all instances, not only the
	 * next one, so a duplicate recurring event cannot survive a reschedule.
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Reschedule the weekly dispatch to match the current day/time settings.
	 *
	 * Clears any existing event and creates a new one at the correct
	 * next occurrence. Called when the admin saves schedule settings.
	 *
	 * The pre-dispatch preview is derived state: it runs a configured number of days
	 * before the next dispatch occurrence, so moving the dispatch moves it too. It is
	 * re-anchored here, in the one seam the dispatch anchor moves, rather than at each
	 * caller — a caller that re-anchored only the dispatch would leave the preview
	 * describing an occurrence a week away. `DispatchAlertService::reschedule_preview()`
	 * recomputes from the persisted day/time options, so a caller passing the overrides
	 * below must already have written them: every current caller is either an
	 * `update_option_*` / `add_option_*` hook, which fire after the write, or the
	 * post-dispatch re-anchor, which passes nothing.
	 *
	 * @param string|null $day  Optional override for the dispatch weekday; defaults to
	 *                          the saved `dhcc_email_day` option.
	 * @param string|null $time Optional override for the dispatch time; defaults to the
	 *                          saved `dhcc_email_time` option.
	 * @param bool        $new_schedule False for the re-anchor after a weekly run: the day and time have not
	 *                          changed, so OPTION_SCHEDULE_ANCHORED_AT stays. Moving it past
	 *                          the slot that just ran would hide that slot from the watchdog (M1).
	 */
	public static function reschedule( ?string $day = null, ?string $time = null, bool $new_schedule = true ): void {
		self::$reanchor_deferred = false;
		self::unschedule();
		if ( self::deactivating() ) {
			// A dispatch still in flight when the plugin was deactivated: do not re-arm its event.
			return;
		}
		$timestamp = self::get_next_timestamp( $day, $time );
		wp_schedule_event( $timestamp, 'weekly', self::HOOK );
		if ( $new_schedule ) {
			update_option( self::OPTION_SCHEDULE_ANCHORED_AT, time(), false );
		}

		require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
		DispatchAlertService::reschedule_preview();
	}

	/**
	 * Register the listeners that re-anchor the weekly dispatch (and the preview) whenever a
	 * schedule option is written.
	 *
	 * The re-anchor follows the OPTION write, not the settings screen: WP-CLI, REST, an import
	 * or admin-ajax all change the schedule without loading the admin page, so these must be
	 * registered on every request. First-ever saves go through add_option() (which fires
	 * `add_option_{$option}`, not `update_option_{$option}`); those handlers are registered with
	 * 0 accepted args because the scheduler reads the stored options itself.
	 */
	public static function register_option_listeners(): void {
		add_action( 'update_option_dhcc_email_day', [ self::class, 'reschedule_on_day_change' ], 10, 2 );
		add_action( 'update_option_dhcc_email_time', [ self::class, 'reschedule_on_time_change' ], 10, 2 );
		add_action( 'add_option_dhcc_email_day', [ self::class, 'reschedule_on_day_add' ], 10, 0 );
		add_action( 'add_option_dhcc_email_time', [ self::class, 'reschedule_on_time_add' ], 10, 0 );
		// Preview lead changes move the preview event (0 removes it).
		add_action( 'update_option_dhcc_alert_preview_lead_days', [ self::class, 'reschedule_preview_on_lead_change' ], 10, 2 );
		add_action( 'add_option_dhcc_alert_preview_lead_days', [ self::class, 'reschedule_preview_on_lead_add' ], 10, 0 );
	}

	/**
	 * Reschedule the weekly cron when the day setting changes.
	 *
	 * @param mixed $old_value Previous day value.
	 * @param mixed $new_value New day value.
	 */
	public static function reschedule_on_day_change( $old_value, $new_value ): void {
		if ( $old_value === $new_value || self::defer_to_sibling( 'dhcc_email_time' ) ) {
			return;
		}
		self::reschedule( $new_value, null );
	}

	/**
	 * Reschedule the weekly cron when the time setting changes.
	 *
	 * @param mixed $old_value Previous time value.
	 * @param mixed $new_value New time value.
	 */
	public static function reschedule_on_time_change( $old_value, $new_value ): void {
		if ( $old_value === $new_value || self::defer_to_sibling( 'dhcc_email_day' ) ) {
			return;
		}
		self::reschedule( null, $new_value );
	}

	/**
	 * Reschedule the weekly cron when the day setting is first created (add_option path).
	 */
	public static function reschedule_on_day_add(): void {
		if ( self::defer_to_sibling( 'dhcc_email_time' ) ) {
			return;
		}
		self::reschedule();
	}

	/**
	 * Reschedule the weekly cron when the time setting is first created (add_option path).
	 */
	public static function reschedule_on_time_add(): void {
		if ( self::defer_to_sibling( 'dhcc_email_day' ) ) {
			return;
		}
		self::reschedule();
	}

	/**
	 * Whether options.php is about to write the OTHER schedule option with a changed value, in
	 * this same Settings → Schedule save.
	 *
	 * options.php writes the group's options one update_option() at a time, so a save that
	 * changes both day and time would otherwise re-anchor twice, the first time at the new day
	 * and the OLD time (PERF-28g). The listener that runs first leaves the re-anchor to the
	 * sibling's listener, which then sees this option already stored and re-anchors once with
	 * both new values, whichever order the writes come in. Outside an options.php save of this
	 * group (WP-CLI, REST, an import, admin-ajax) this is false and every write re-anchors at once.
	 *
	 * The posted value goes through the option's own registered sanitize_callback (the pure
	 * sanitize_day() / sanitize_time() rule), not sanitize_option(), which would re-run every
	 * filter on the option and report a filter's errors twice. It is compared with get_option(),
	 * the same read update_option() compares against when it decides whether to fire the hook.
	 *
	 * @param string $option The sibling option: `dhcc_email_day` or `dhcc_email_time`.
	 * @return bool
	 */
	private static function sibling_pending( string $option ): bool {
		if ( ! isset( $GLOBALS['pagenow'] ) || 'options.php' !== $GLOBALS['pagenow'] ) {
			return false;
		}
		// options.php has already verified this save with check_admin_referer( $option_page . '-options' ).
		if ( ! isset( $_POST['option_page'], $_POST[ $option ] ) || 'dhcc_settings_schedule' !== sanitize_key( wp_unslash( $_POST['option_page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by options.php before it writes the group.
			return false;
		}
		$posted = wp_unslash( $_POST[ $option ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by options.php; sanitized on the next line by the option's own registered sanitize_callback.
		$posted = 'dhcc_email_day' === $option ? self::sanitize_day( $posted ) : self::sanitize_time( $posted );

		return get_option( $option ) !== $posted;
	}

	/**
	 * Leave this write's re-anchor to the sibling option's listener when it is pending.
	 *
	 * Also arms an end-of-request fallback, so the re-anchor still runs once if the sibling's
	 * listener never fires (a third-party `pre_update_option_*` filter could turn its write into
	 * a no-op): a save never ends with the dispatch left at the old slot.
	 *
	 * @param string $sibling The other schedule option.
	 * @return bool True when this listener must not re-anchor now.
	 */
	private static function defer_to_sibling( string $sibling ): bool {
		if ( ! self::sibling_pending( $sibling ) ) {
			return false;
		}
		self::$reanchor_deferred = true;
		if ( false === has_action( 'shutdown', [ self::class, 'reschedule_deferred' ] ) ) {
			add_action( 'shutdown', [ self::class, 'reschedule_deferred' ] );
		}
		return true;
	}

	/**
	 * End-of-request fallback for a deferred re-anchor whose sibling listener never ran.
	 *
	 * A no-op in the normal case, where the sibling's reschedule() already cleared the flag.
	 */
	public static function reschedule_deferred(): void {
		if ( self::$reanchor_deferred ) {
			self::reschedule();
		}
	}

	/**
	 * Move the pre-dispatch preview when its lead setting changes.
	 *
	 * @param mixed $old_value Previous lead (days).
	 * @param mixed $new_value New lead (days).
	 */
	public static function reschedule_preview_on_lead_change( $old_value, $new_value ): void {
		if ( (int) $old_value === (int) $new_value ) {
			return;
		}
		require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
		DispatchAlertService::reschedule_preview();
	}

	/**
	 * Schedule the pre-dispatch preview when its lead setting is first stored (add_option path).
	 */
	public static function reschedule_preview_on_lead_add(): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/services/DispatchAlertService.php';
		DispatchAlertService::reschedule_preview();
	}
}
