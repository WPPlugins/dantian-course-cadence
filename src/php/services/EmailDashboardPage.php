<?php
/**
 * Admin submenu page showing email delivery statistics.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailTrackingService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/EmailTrackingRepository.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AdminPageHelpers.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DateHelper.php';
// R-10: entity noun from the active provider's labels.
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';
// R-23c: the Test Emails class picker marks classes that have no timeline.
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingCatchupService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/SessionAllocation.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/ajax/DispatchAjaxHandler.php';
// S1-14: the report tabs link to the standalone print view.
require_once DHCC_PLUGIN_DIR . '/src/php/services/AdminPrintView.php';

/**
 * Email dashboard page.
 */
final class EmailDashboardPage {

	/**
	 * Repository.
	 *
	 * @var EmailTrackingRepository
	 */
	private EmailTrackingRepository $repository;

	/**
	 * Tracking service: the cached delivery-stats reports.
	 *
	 * @var EmailTrackingService
	 */
	private EmailTrackingService $tracking;

	/**
	 * Most failed emails the Send & Status tab lists.
	 */
	private const FAILED_EMAILS_SHOWN = 50;

	/**
	 * Hook suffix for the submenu page.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->repository = new EmailTrackingRepository();
		$this->tracking   = new EmailTrackingService( $this->repository );
	}

	/**
	 * Register admin hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_submenu' ], 24 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	/**
	 * Add submenu page.
	 */
	public function add_submenu(): void {
		$this->hook_suffix = add_submenu_page(
			'dantian-course-cadence',
			__( 'Email Delivery', 'dantian-course-cadence' ),
			__( 'Email Delivery', 'dantian-course-cadence' ),
			'manage_options',
			'dantian-course-cadence-emails',
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Enqueue the page-specific JS bundle on the email dashboard page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( $hook !== $this->hook_suffix ) {
			return;
		}

		$debug_path = 'build/admin.css';
		$style_path = ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( DHCC_PLUGIN_DIR . '/' . $debug_path ) )
			? $debug_path
			: 'build/admin.min.css';
		wp_enqueue_style(
			'dhcc-admin-style',
			plugins_url( $style_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $style_path )
		);

		$js_path = 'build/email-dashboard.js';
		wp_register_script_module(
			'dhcc-email-dashboard',
			plugins_url( $js_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $js_path )
		);
		wp_enqueue_script_module( 'dhcc-email-dashboard' );
	}

	/**
	 * Render the Email Delivery page — three tabs (W4 / FR-UX-005):
	 *   Send & Status — dispatch status + actions (dispatch · catch-up) + a compact
	 *                   health strip (Sent / Delivered / Failed). (UXR-F6: renamed
	 *                   from "Activity" — the tab holds controls, not delivery
	 *                   evidence, so "Activity" misled operators looking for what
	 *                   was actually sent. The `tab=activity` query-param key is
	 *                   unchanged; only the visible label moved.)
	 *   Analytics  — full stat cards + per-course breakdown, week-filterable.
	 *   Test Emails — the test-send forms, separated out so they are not mixed in
	 *                 with the live dispatch actions.
	 * The Analytics tab carries a failed-count badge when failures exist, so a
	 * delivery problem is visible without opening the tab.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$courses = $this->courses();

		$current_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'activity'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selector.
		if ( ! in_array( $current_tab, [ 'activity', 'analytics', 'test' ], true ) ) {
			$current_tab = 'activity';
		}

		// All-time failed count drives both the Activity health strip and the
		// Analytics tab badge, so a failure is visible from either tab.
		$global_all = $this->tracking->get_global_delivery_stats();
		$failed_all = (int) ( $global_all['failed'] ?? 0 );

		$base_url = admin_url( 'admin.php?page=dantian-course-cadence-emails' );

		echo '<div class="wrap dcc-settings-page">';
		echo '<a class="dcc-skip-link dcc-sr-only-focusable" href="#dcc-main-content">' . esc_html__( 'Skip to main content', 'dantian-course-cadence' ) . '</a>';
		AdminPageHelpers::render_breadcrumb( __( 'Email Delivery', 'dantian-course-cadence' ) );
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Email Delivery', 'dantian-course-cadence' ) );
		// The Test Emails tab is a set of send forms, not a report: no print view.
		AdminPageHelpers::render_page_actions( [], 'test' !== $current_tab ? 'emails' : '', $current_tab );

		// ── Tab nav ──.
		echo '<nav class="dcc-settings-tabs" aria-label="' . esc_attr__( 'Email delivery views', 'dantian-course-cadence' ) . '">';
		printf(
			'<a href="%s" class="dcc-settings-tab%s"%s>%s</a>',
			esc_url( add_query_arg( 'tab', 'activity', $base_url ) ),
			'activity' === $current_tab ? ' dcc-settings-tab--active' : '',
			'activity' === $current_tab ? ' aria-current="page"' : '',
			esc_html__( 'Send & Status', 'dantian-course-cadence' )
		);
		$analytics_badge = $failed_all > 0
			? ' ' . AdminPageHelpers::count_badge(
				$failed_all,
				number_format_i18n( $failed_all ),
				sprintf(
					/* translators: %s: number of failed emails, formatted for the site locale */
					_n( '%s failed email', '%s failed emails', $failed_all, 'dantian-course-cadence' ),
					number_format_i18n( $failed_all )
				)
			)
			: '';
		printf(
			'<a href="%s" class="dcc-settings-tab%s"%s>%s%s</a>',
			esc_url( add_query_arg( 'tab', 'analytics', $base_url ) ),
			'analytics' === $current_tab ? ' dcc-settings-tab--active' : '',
			'analytics' === $current_tab ? ' aria-current="page"' : '',
			esc_html__( 'Analytics', 'dantian-course-cadence' ),
			wp_kses(
				$analytics_badge,
				[
					'span' => [
						'class'       => [],
						'aria-hidden' => [],
					],
				]
			)
		);
		printf(
			'<a href="%s" class="dcc-settings-tab%s"%s>%s</a>',
			esc_url( add_query_arg( 'tab', 'test', $base_url ) ),
			'test' === $current_tab ? ' dcc-settings-tab--active' : '',
			'test' === $current_tab ? ' aria-current="page"' : '',
			esc_html__( 'Test Emails', 'dantian-course-cadence' )
		);
		echo '</nav>';

		echo '<div id="dcc-main-content" class="dcc-settings-tab-body" tabindex="-1">';
		$this->render_tab( $current_tab, $courses, $global_all );
		echo '</div>';

		echo '</div>'; // .wrap
	}

	/**
	 * Render one report tab's body — no wrap, heading or tab nav.
	 *
	 * Shared by the standalone print view (AdminPrintView), so the printed report is the
	 * screen's own markup. Only the two report tabs print; anything else renders
	 * Send & Status.
	 *
	 * The print view loads none of the screen's scripts, so the report is read-only: the figures
	 * without the filter, send and catch-up controls (R-05).
	 *
	 * @param string $tab `activity` or `analytics`.
	 */
	public function render_report( string $tab ): void {
		// Defense-in-depth: public now that the print view calls it too.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->render_tab(
			'analytics' === $tab ? 'analytics' : 'activity',
			$this->courses(),
			$this->tracking->get_global_delivery_stats(),
			true
		);
	}

	/**
	 * Lightweight course objects ( id + title ) for the tab renderers.
	 *
	 * PERF-2026-03: instead of re-hydrating a full WP_Post per course; only
	 * ->ID/->post_title are used.
	 *
	 * @return \stdClass[]
	 */
	private function courses(): array {
		$provider = Providers\LmsProviderRegistry::active();
		$courses  = [];
		foreach ( $provider?->get_courses() ?? [] as $c ) {
			$obj             = new \stdClass();
			$obj->ID         = (int) $c['id'];
			$obj->post_title = $c['title'] ?? '';
			$courses[]       = $obj;
		}
		return $courses;
	}

	/**
	 * Dispatch a validated tab to its renderer.
	 *
	 * @param string $tab        `activity`, `analytics` or `test`.
	 * @param array  $courses    Lightweight course objects.
	 * @param array  $global_all All-time global delivery stats.
	 * @param bool   $read_only  True for the print view: no controls.
	 */
	private function render_tab( string $tab, array $courses, array $global_all, bool $read_only = false ): void {
		if ( 'analytics' === $tab ) {
			$this->render_analytics_tab( $courses, $global_all, $read_only );
		} elseif ( 'test' === $tab ) {
			$this->render_test_email_section( $courses );
		} else {
			$this->render_activity_tab( $courses, $global_all, $read_only );
		}
	}

	/**
	 * Activity tab: a compact health strip + the email-action surfaces.
	 *
	 * @param array $courses    Lightweight course objects.
	 * @param array $global_all All-time global delivery stats.
	 * @param bool  $read_only  True for the print view: the figures and schedule, no send controls.
	 * @return void
	 */
	private function render_activity_tab( array $courses, array $global_all, bool $read_only = false ): void {
		$failed = (int) ( $global_all['failed'] ?? 0 );

		echo '<div class="dcc-settings-panel">';
		echo '<h2>' . esc_html__( 'Since the plugin was installed', 'dantian-course-cadence' ) . '</h2>';
		// UXR-F3: these three cards carry stable ids so the dispatch-trigger JS
		// can refresh their values from the AJAX response instead of leaving the
		// pre-trigger totals on screen after a successful dispatch.
		echo '<div class="dcc-dashboard-cards dcc-card-grid">';
		$this->render_card( __( 'Delivery records', 'dantian-course-cadence' ), (int) ( $global_all['total'] ?? 0 ), 'neutral', '', 'dcc-kpi-total' );
		$this->render_card( __( 'Guidance items delivered', 'dantian-course-cadence' ), (int) ( $global_all['sent'] ?? 0 ), 'success', '', 'dcc-kpi-delivered' );
		$this->render_card( __( 'Guidance items failed', 'dantian-course-cadence' ), $failed, $failed > 0 ? 'error' : 'neutral', '', 'dcc-kpi-failed' );
		echo '</div>';
		echo '</div>'; // .dcc-settings-panel

		if ( $failed > 0 ) {
			$this->render_failed_emails_section( $courses );
		}

		// L-10: with nothing to send, say why and leave both actions visible but disabled.
		$notice_id = $this->render_nothing_to_send_notice( $courses );
		$this->render_dispatch_section( $notice_id, $read_only );
		if ( ! $read_only ) {
			$this->render_session_plan_section( $courses );
			$this->render_manual_catchup_section( $courses, $notice_id );
		}
	}

	/**
	 * Who did not get an email, for which week, why, and whether it will be tried again (M6).
	 *
	 * @param array $courses Lightweight course objects.
	 */
	private function render_failed_emails_section( array $courses ): void {
		$rows = $this->repository->get_failed_emails( self::FAILED_EMAILS_SHOWN + 1 );
		if ( [] === $rows ) {
			return;
		}
		$more   = count( $rows ) > self::FAILED_EMAILS_SHOWN;
		$rows   = array_slice( $rows, 0, self::FAILED_EMAILS_SHOWN );
		$users  = UserBatchLoader::load_users_minimal( array_map( static fn( array $row ): int => (int) $row['user_id'], $rows ) );
		$titles = array_column( $courses, 'post_title', 'ID' );
		$max    = EmailTrackingRepository::MAX_RETRIES;

		echo '<div class="dcc-settings-panel" id="dcc-failed-emails">';
		echo '<h2>' . esc_html__( 'Emails that failed', 'dantian-course-cadence' ) . '</h2>';
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: number of automatic retries */
					_n( 'A failed email is tried again every hour, up to %s time. When no retries are left, fix the cause, then send the week to a student with Manual Catch-up, which does not send to trainers.', 'A failed email is tried again every hour, up to %s times. When no retries are left, fix the cause, then send the week to a student with Manual Catch-up, which does not send to trainers.', $max, 'dantian-course-cadence' ),
					number_format_i18n( $max )
				)
			)
		);
		if ( $more ) {
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: number of emails listed */
						__( 'Showing the %s most recent.', 'dantian-course-cadence' ),
						number_format_i18n( self::FAILED_EMAILS_SHOWN )
					)
				)
			);
		}
		echo '<div class="dcc-table-scroll" role="region" aria-label="' . esc_attr__( 'Failed emails table, scrollable', 'dantian-course-cadence' ) . '" tabindex="0">';
		echo '<table class="widefat striped"><thead><tr>';
		foreach (
			[
				__( 'Person', 'dantian-course-cadence' ),
				CourseHelper::labels()['singular'],
				__( 'Week', 'dantian-course-cadence' ),
				__( 'Reason', 'dantian-course-cadence' ),
				__( 'Automatic retries', 'dantian-course-cadence' ),
				__( 'First tried', 'dantian-course-cadence' ),
			] as $heading
		) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$course_id = (int) $row['course_id'];
			$tried     = min( $max, (int) $row['retry_count'] );
			$when      = DateHelper::format_utc_for_display( $row['first_tried'] );
			printf(
				'<tr><th scope="row">%s</th><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $users[ (int) $row['user_id'] ]->display_name ?? __( 'Deleted user', 'dantian-course-cadence' ) ),
				esc_html( $titles[ $course_id ] ?? CourseHelper::unlisted_name( $course_id ) ),
				esc_html( number_format_i18n( (int) $row['week_number'] ) ),
				esc_html( self::failure_text( (string) $row['last_error'] ) ),
				esc_html(
					$tried >= $max
						? __( 'None left', 'dantian-course-cadence' )
						/* translators: 1: retries used, 2: retries allowed */
						: sprintf( __( 'Waiting for the next try (%1$s of %2$s used)', 'dantian-course-cadence' ), number_format_i18n( $tried ), number_format_i18n( $max ) )
				),
				esc_html( '' !== $when ? $when : '—' )
			);
		}
		echo '</tbody></table></div></div>';
	}

	/**
	 * The stored reason as an administrator reads it: the plugin's own notes as sentences, the mail
	 * system's message as it came.
	 *
	 * @param string $stored The row's `last_error`.
	 * @return string Plain text.
	 */
	private static function failure_text( string $stored ): string {
		$stored = trim( $stored );
		$notes  = [
			'No prompts for week'       => __( 'The week no longer has guidance to send.', 'dantian-course-cadence' ),
			'Skipped: dispatch paused'  => __( 'Emails are paused for the timeline.', 'dantian-course-cadence' ),
			'Skipped: no course source' => __( 'The plugin that manages the courses was not active.', 'dantian-course-cadence' ),
		];
		if ( isset( $notes[ $stored ] ) ) {
			return $notes[ $stored ];
		}
		return '' === $stored || preg_match( '/^(Retry )?wp_mail returned false/', $stored )
			? __( 'The mail system gave no reason.', 'dantian-course-cadence' )
			: $stored;
	}

	/**
	 * "Send this week's trainer guidance now" (D-13): one trainer of one running course, for a
	 * same-day session swap the daily pass would reach only tomorrow. Shown only with Training
	 * Hub's allocation and a mode that narrows trainers (D-17). The picker lists each course with
	 * an active timeline and its trainers; the handler re-checks the pair.
	 *
	 * @param array $courses Lightweight course objects.
	 */
	private function render_session_plan_section( array $courses ): void {
		if ( ! SessionAllocation::is_available() || SessionAllocation::MODE_ALL_WEEKS === SessionAllocation::mode() ) {
			return;
		}
		$labels  = CourseHelper::labels();
		$active  = ( new TimelineService() )->get_active_timelines_for_courses( array_map( static fn( $course ) => (int) $course->ID, $courses ) );
		$service = new EmailService();
		$groups  = '';
		foreach ( $courses as $course ) {
			if ( ! isset( $active[ (int) $course->ID ] ) ) {
				continue;
			}
			$options = '';
			foreach ( $service->get_users_for_course( (int) $course->ID, 'trainer' ) as $trainer_id ) {
				$user = get_userdata( (int) $trainer_id );
				if ( ! $user ) {
					continue;
				}
				// A closed select shows only the option's own text, not its optgroup label, so the
				// course is named here too: a trainer of two courses must not read the same in both.
				$options .= sprintf(
					'<option value="%1$d:%2$d">%3$s</option>',
					(int) $course->ID,
					(int) $trainer_id,
					esc_html(
						sprintf(
							/* translators: 1: trainer display name, 2: course or class title */
							__( '%1$s — %2$s', 'dantian-course-cadence' ),
							$user->display_name,
							$course->post_title
						)
					)
				);
			}
			if ( '' !== $options ) {
				$groups .= sprintf( '<optgroup label="%1$s">%2$s</optgroup>', esc_attr( $course->post_title ), $options );
			}
		}
		?>
		<div class="dcc-settings-panel">
			<h2 id="dcc-session-plan-heading"><?php esc_html_e( 'Send one trainer this week\'s guidance', 'dantian-course-cadence' ); ?></h2>
			<p class="description" id="dcc-session-plan-help">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: the entity noun, e.g. "class" or "course" */
						__( 'For a same-day change to who runs a tutorial or clinic: sends the chosen trainer this week\'s trainer guidance for the %s now, whether or not they are allocated to a session. A trainer who has unsubscribed from the weekly trainer guidance is not sent it, and a trainer who already has it is not sent it again. A trainer allocated later in the week also receives it automatically on the next daily check.', 'dantian-course-cadence' ),
						$labels['noun'] ?? ''
					)
				);
				?>
			</p>
			<?php if ( '' === $groups ) : ?>
				<p><?php echo esc_html( sprintf( /* translators: %s: the entity noun, e.g. "class" or "course" */ __( 'No running %s has a trainer.', 'dantian-course-cadence' ), $labels['noun'] ?? '' ) ); ?></p>
			<?php else : ?>
				<p>
					<label for="dcc-session-plan-pick" style="display:block;font-weight:600;margin-bottom:5px;"><?php esc_html_e( 'Trainer', 'dantian-course-cadence' ); ?></label>
					<select id="dcc-session-plan-pick" aria-describedby="dcc-session-plan-help">
						<?php echo $groups; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped where it is built above. ?>
					</select>
				</p>
				<p>
					<button type="button" id="dcc-send-session-plan" class="button dcc-inline-icon-btn"
						data-nonce="<?php echo esc_attr( wp_create_nonce( DispatchAjaxHandler::SESSION_PLAN_ACTION ) ); ?>"
						data-ajaxurl="<?php echo esc_attr( admin_url( 'admin-ajax.php' ) ); ?>">
						<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
						<?php esc_html_e( 'Send now', 'dantian-course-cadence' ); ?>
					</button>
				</p>
				<div id="dcc-session-plan-result" style="display:none;margin-block-start:10px;"></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Explains why a dispatch or catch-up would send nothing, when that is so.
	 *
	 * Mirrors the Test Emails tab, which already marks a course with no timeline. No courses at all
	 * gets the provider's own whole phrases (D0030); courses without a running timeline get a pointer
	 * to Timelines & Prompts. The send loop is untouched: this is presentation only.
	 *
	 * @param array $courses Lightweight course objects.
	 * @return string The notice's element id, or '' when nothing blocks a send (no notice rendered).
	 */
	private function render_nothing_to_send_notice( array $courses ): string {
		$id = 'dcc-delivery-empty-notice';

		if ( empty( $courses ) ) {
			$labels      = CourseHelper::labels();
			$courses_url = ( Providers\LmsProviderRegistry::active() ?? new Providers\NativeProvider() )->get_courses_admin_url();
			$help        = str_replace(
				[ '<a>', '<a2>', '</a2>' ],
				[ '<a href="' . esc_url( $courses_url ) . '">', '<a href="' . esc_url( admin_url( 'admin.php?page=dantian-course-cadence-workspace' ) ) . '">', '</a>' ],
				$labels['no_items_help_delivery']
			);
			printf(
				'<div id="%1$s" class="notice notice-info inline"><p>%2$s</p><p>%3$s</p></div>',
				esc_attr( $id ),
				esc_html( $labels['not_found'] ),
				wp_kses( $help, [ 'a' => [ 'href' => [] ] ] )
			);
			return $id;
		}

		$course_ids = array_map( static fn( $course ) => (int) $course->ID, $courses );
		if ( ! empty( ( new TimelineService() )->get_active_timelines_for_courses( $course_ids ) ) ) {
			return '';
		}

		printf(
			'<div id="%1$s" class="notice notice-info inline"><p>%2$s</p></div>',
			esc_attr( $id ),
			wp_kses(
				sprintf(
					/* translators: %s: link to Timelines & Prompts, with the link text "Timelines & Prompts" */
					__( 'No timeline is running, so a dispatch would send nothing. Start one in %s.', 'dantian-course-cadence' ),
					sprintf(
						'<a href="%s">%s</a>',
						esc_url( admin_url( 'admin.php?page=dantian-course-cadence-workspace' ) ),
						esc_html__( 'Timelines & Prompts', 'dantian-course-cadence' )
					)
				),
				[ 'a' => [ 'href' => [] ] ]
			)
		);
		return $id;
	}

	/**
	 * Analytics tab: full stat cards + week-filterable per-course breakdown.
	 *
	 * @param array $courses    Lightweight course objects.
	 * @param array $global_all All-time global delivery stats, already read by the caller.
	 * @param bool  $read_only  True for the print view: the chosen week as text, no filter form.
	 * @return void
	 */
	private function render_analytics_tab( array $courses, array $global_all, bool $read_only = false ): void {
		$available_weeks = $this->tracking->get_available_weeks();

		// Determine selected week (date range).
		$selected_week_start = isset( $_GET['week_start'] ) ? sanitize_text_field( wp_unslash( $_GET['week_start'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
		$date_from           = null;
		$date_to             = null;

		if ( '' === $selected_week_start && ! empty( $available_weeks ) ) {
			$selected_week_start = $available_weeks[0]['week_start'];
		}

		if ( $selected_week_start && 'all' !== $selected_week_start ) {
			$valid = false;
			foreach ( $available_weeks as $wk ) {
				if ( $wk['week_start'] === $selected_week_start ) {
					$bounds    = DateHelper::local_week_utc_bounds( $wk['week_start'] );
					$date_from = $bounds['from'];
					$date_to   = $bounds['to'];
					$valid     = true;
					break;
				}
			}
			if ( ! $valid ) {
				$selected_week_start = 'all';
			}
		}

		// "All weeks" is the all-time row the caller already read for the tab badge.
		$global = ( null === $date_from ) ? $global_all : $this->tracking->get_global_delivery_stats( $date_from, $date_to );

		// Filter + global KPI panel.
		echo '<div class="dcc-settings-panel">';

		// Week filter: a form on the screen, the chosen week as text on the print view.
		$week_options = [ 'all' => __( 'All Weeks', 'dantian-course-cadence' ) ];
		foreach ( $available_weeks as $wk ) {
			// Calendar dates, not instants: the end label is the previous calendar day (exclusive end).
			$end_day = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( (string) $wk['week_end'], 0, 10 ), new \DateTimeZone( 'UTC' ) );

			$week_options[ (string) $wk['week_start'] ] = sprintf(
				'%s – %s',
				DateHelper::format_calendar_date( (string) $wk['week_start'] ),
				$end_day ? DateHelper::format_calendar_date( $end_day->modify( '-1 day' )->format( 'Y-m-d' ) ) : ''
			);
		}
		if ( $read_only ) {
			printf(
				'<p class="dcc-report-scope"><strong>%s</strong> %s</p>',
				esc_html__( 'Calendar week (Monday–Sunday):', 'dantian-course-cadence' ),
				esc_html( $week_options[ $selected_week_start ] ?? $week_options['all'] )
			);
		} else {
			$page_url = admin_url( 'admin.php?page=dantian-course-cadence-emails' );
			echo '<form method="get" action="' . esc_url( $page_url ) . '" class="dcc-year-filter">';
			echo '<input type="hidden" name="page" value="dantian-course-cadence-emails" />';
			echo '<input type="hidden" name="tab" value="analytics" />';
			printf( '<label for="dcc-week-filter"><strong>%s</strong> </label>', esc_html__( 'Calendar week (Monday–Sunday):', 'dantian-course-cadence' ) );
			echo '<select id="dcc-week-filter" name="week_start">';
			foreach ( $week_options as $week_value => $week_text ) {
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $week_value ),
					selected( $selected_week_start, $week_value, false ),
					esc_html( $week_text )
				);
			}
			echo '</select>';
			printf( ' <button type="submit" class="button">%s</button>', esc_html__( 'Filter', 'dantian-course-cadence' ) );
			echo '</form>';
		}

		// Global summary cards.
		echo '<div class="dcc-dashboard-cards dcc-card-grid">';
		// R2-14: name the metrics by what they actually count, with a
		// plain-language definition under the label — "Distinct Emails" was opaque.
		$this->render_card( __( 'Recipients', 'dantian-course-cadence' ), (int) $global['unique_recipients'], 'info', __( 'Unique people who received at least one email in this period.', 'dantian-course-cadence' ) );
		$labels = CourseHelper::labels();
		$this->render_card( $labels['item_weeks_sent'], (int) $global['distinct_emails'], 'neutral', $labels['item_weeks_sent_help'] );
		$this->render_card( __( 'Delivery records', 'dantian-course-cadence' ), (int) $global['total'], 'neutral', __( 'One record per guidance item delivered to a student or trainer, including catch-ups and failed attempts.', 'dantian-course-cadence' ) );
		$this->render_card( __( 'Guidance items delivered', 'dantian-course-cadence' ), (int) $global['sent'], 'success' );
		$failed_count = (int) $global['failed'];
		$this->render_card( __( 'Guidance items failed', 'dantian-course-cadence' ), $failed_count, $failed_count > 0 ? 'error' : 'success' );
		echo '</div>';
		if ( ! $read_only && (int) ( $global_all['failed'] ?? 0 ) > 0 ) {
			printf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'admin.php?page=dantian-course-cadence-emails#dcc-failed-emails' ) ),
				esc_html__( 'See which emails failed', 'dantian-course-cadence' )
			);
		}
		echo '</div>'; // .dcc-settings-panel (filter + KPI)

		if ( empty( $courses ) ) {
			return;
		}

		echo '<div class="dcc-settings-panel">';
		echo '<h2>' . esc_html( $labels['per_item_stats'] ) . '</h2>';
		echo '<div class="dcc-table-scroll" role="region" aria-label="' . esc_attr__( 'Delivery statistics table, scrollable', 'dantian-course-cadence' ) . '" tabindex="0">';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . esc_html( $labels['singular'] ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Recipients', 'dantian-course-cadence' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Weeks Sent', 'dantian-course-cadence' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Delivery records', 'dantian-course-cadence' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'First Sent', 'dantian-course-cadence' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Last Sent', 'dantian-course-cadence' ) . '</th>';
		echo '</tr></thead><tbody>';

		$course_ids = array_map(
			static function ( $c ) {
				return (int) $c->ID;
			},
			$courses
		);
		$stats_map  = $this->repository->get_delivery_stats_for_courses( $course_ids, $date_from, $date_to );

		foreach ( $courses as $course ) {
			$stats = $stats_map[ (int) $course->ID ] ?? null;
			if ( null === $stats || 0 === (int) $stats['total_emails'] ) {
				continue;
			}

			// D-20: sent_at MIN/MAX are UTC — show them in the site timezone ('—' when none).
			$first_sent = DateHelper::format_utc_for_display( $stats['first_sent'] ?? '' );
			$last_sent  = DateHelper::format_utc_for_display( $stats['last_sent'] ?? '' );

			printf(
				'<tr><th scope="row">%s</th><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				esc_html( $course->post_title ),
				(int) $stats['unique_recipients'],
				(int) $stats['distinct_emails'],
				(int) $stats['total_emails'],
				esc_html( '' !== $first_sent ? $first_sent : '—' ),
				esc_html( '' !== $last_sent ? $last_sent : '—' )
			);
		}

		echo '</tbody></table>';
		echo '</div>'; // .dcc-table-scroll
		echo '</div>'; // .dcc-settings-panel (per-course table)
	}

	/**
	 * Render the "Test Emails" tab — the test-send forms on their own surface.
	 *
	 * Separated from the Activity tab so the test-send tools are not mixed in
	 * with the live dispatch/catch-up actions. The form markup + its JS (the
	 * dhcc-settings Script Module, enqueued page-wide in AdminService) are
	 * unchanged; only the host tab moved.
	 *
	 * @param array $courses Lightweight course objects ( ID + post_title ).
	 * @return void
	 */
	private function render_test_email_section( array $courses ): void {
		require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DateHelper.php';
		// R-23c: a class with no timeline at all can never send, so the picker marks it (one batched query).
		$course_ids = array_map( static fn( $course ) => (int) $course->ID, $courses );
		$data       = [
			'courses'               => $courses,
			'courses_with_timeline' => array_map( 'intval', ( new TimelineService() )->get_courses_with_timelines( $course_ids ) ),
		];
		echo '<div class="dcc-settings-panel">';
		echo '<h2>' . esc_html__( 'Test Email Delivery', 'dantian-course-cadence' ) . '</h2>';
		echo '<p class="description" style="margin-bottom:16px;">' . esc_html__( 'Send a test email to a student, or to yourself, to confirm delivery before the weekly dispatch.', 'dantian-course-cadence' ) . '</p>';
		require DHCC_PLUGIN_DIR . '/src/php/templates/admin-test-email-section.php';
		echo '</div>';
	}

	/**
	 * Renders the weekly dispatch status and manual trigger section.
	 *
	 * Shows the current cron schedule, the dispatch cooldown, and a
	 * "Trigger weekly dispatch now" button that bypasses the cooldown.
	 *
	 * @since 1.0.0
	 * @param string $blocked_by Id of the notice saying why nothing can be sent, or '' when a send can go ahead.
	 * @param bool   $read_only  True for the print view: the schedule and cooldown, no trigger or dialog.
	 * @return void
	 */
	private function render_dispatch_section( string $blocked_by = '', bool $read_only = false ): void {
		$nonce          = wp_create_nonce( 'dhcc_trigger_dispatch' );
		$next_scheduled = wp_next_scheduled( 'dantian_course_cadence_weekly_guidance_dispatch' );
		$served_at      = EmailService::slot_served_at();
		// 2E-003: the confirmation names what a run now would send. With a notice saying nothing can
		// be sent the trigger is disabled and the dialog never opens, so the plan is not computed.
		$confirm_html = '' === $blocked_by && ! $read_only ? $this->dispatch_confirm_html() : '';

		// Next cron run.
		if ( $next_scheduled ) {
			$next_label = sprintf(
				/* translators: 1: date in the site's date format, 2: time in the site's time format, 3: the site timezone name */
				__( '%1$s at %2$s (%3$s)', 'dantian-course-cadence' ),
				wp_date( get_option( 'date_format' ), $next_scheduled ),
				wp_date( get_option( 'time_format' ), $next_scheduled ),
				wp_timezone()->getName()
			);
			// An overdue event keeps its past time until WP-Cron starts it: never "next".
			if ( $next_scheduled <= time() ) {
				$next_label = sprintf(
					/* translators: %s: date, time and timezone the run was due */
					__( 'Due since %s. It starts the next time WordPress runs its scheduled tasks.', 'dantian-course-cadence' ),
					$next_label
				);
			}
		} else {
			$next_label = __( 'Not scheduled — reactivate the plugin to re-register the cron event.', 'dantian-course-cadence' );
		}

		// The cooldown, by the rule the scheduled run itself uses.
		if ( $served_at > 0 ) {
			$transient_label = sprintf(
				/* translators: 1: date in the site's date format, 2: time in the site's time format, 3: how long ago the run started */
				__( 'Active: this week\'s dispatch ran on %1$s at %2$s (%3$s ago), so a repeat of the same scheduled run sends nothing. The next scheduled run is not affected, and "Trigger weekly dispatch now" ignores this.', 'dantian-course-cadence' ),
				wp_date( get_option( 'date_format' ), $served_at ),
				wp_date( get_option( 'time_format' ), $served_at ),
				human_time_diff( $served_at )
			);
			// An active cooldown is neutral status, not an error: inherit the text colour.
			$transient_style = '';
		} else {
			$transient_label = __( 'Clear — next cron dispatch will proceed', 'dantian-course-cadence' );
			// A11Y-3: #00a32a as text is 3.35:1 on white (< 4.5:1). Use the accessible
			// green (mirrors the --dcc-success-text token #0f7032, ~6.2:1).
			$transient_style = 'color:#0f7032;';
		}
		?>
		<div class="dcc-settings-panel">
			<h2 id="dcc-dispatch-heading" tabindex="-1"><?php esc_html_e( 'Weekly Dispatch Status', 'dantian-course-cadence' ); ?></h2>
			<table style="width:100%;max-width:560px;">
				<tr>
					<th scope="row" style="text-align:start;padding:4px 12px 4px 0;font-weight:600;white-space:nowrap;width:1%;">
						<?php esc_html_e( 'Next scheduled run', 'dantian-course-cadence' ); ?>
					</th>
					<td style="padding:4px 0;"><?php echo esc_html( $next_label ); ?></td>
				</tr>
				<tr>
					<th scope="row" style="text-align:start;padding:4px 12px 4px 0;font-weight:600;white-space:nowrap;">
						<?php esc_html_e( 'Dispatch cooldown', 'dantian-course-cadence' ); ?>
					</th>
					<td style="padding:4px 0;<?php echo esc_attr( $transient_style ); ?>">
						<?php echo esc_html( $transient_label ); ?>
					</td>
				</tr>
			</table>
			<?php
			if ( $read_only ) {
				echo '</div>';
				return;
			}
			?>

			<div style="margin-block-start:14px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
				<button type="button" id="dcc-trigger-dispatch" class="button dcc-inline-icon-btn"
					<?php echo '' !== $blocked_by ? 'disabled aria-describedby="' . esc_attr( $blocked_by ) . '"' : ''; ?>
					data-nonce="<?php echo esc_attr( $nonce ); ?>"
					data-ajaxurl="<?php echo esc_attr( admin_url( 'admin-ajax.php' ) ); ?>">
					<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
					<?php esc_html_e( 'Trigger weekly dispatch now', 'dantian-course-cadence' ); ?>
				</button>
				<span id="dcc-dispatch-spinner" class="spinner" style="float:none;margin:0;visibility:hidden;"></span>
			</div>

			<!--
				Blast-radius confirmation, opened as a real modal (native <dialog> via
				showModal(), wired by openDialog() in email-dashboard.js) rather than
				fired immediately. NR1/2E-309: an accidental click on the trigger
				button above used to send the weekly guidance email to the whole
				enrolled cohort with no confirmation step. role="alertdialog" gives
				screen readers an immediate, labelled interruption. 2E-003: the body
				is rendered here, on the server, from DispatchAlertService::dispatch_plan()
				(the rule the preview email uses), so it names the classes and weeks a
				run now would send; email-dashboard.js only opens the dialog.
			-->
			<dialog id="dcc-dispatch-confirm" class="dcc-dialog"
				role="alertdialog"
				aria-labelledby="dcc-dispatch-confirm-title"
				aria-describedby="dcc-dispatch-confirm-text">
				<div class="dcc-modal-dialog">
					<div class="dcc-modal-header">
						<h2 id="dcc-dispatch-confirm-title"><?php esc_html_e( 'Trigger weekly dispatch now', 'dantian-course-cadence' ); ?></h2>
					</div>
					<div class="dcc-modal-body">
						<div id="dcc-dispatch-confirm-text"><?php echo wp_kses_post( $confirm_html ); ?></div>
					</div>
					<div class="dcc-modal-footer">
						<button type="button" id="dcc-dispatch-confirm-cancel" class="button">
							<?php esc_html_e( 'Cancel', 'dantian-course-cadence' ); ?>
						</button>
						<button type="button" id="dcc-dispatch-confirm-yes" class="button button-primary">
							<?php esc_html_e( 'Yes, send now', 'dantian-course-cadence' ); ?>
						</button>
					</div>
				</div>
			</dialog>

			<div id="dcc-dispatch-result" style="display:none;margin-block-start:10px;"></div>
		</div>
		<?php
	}

	/**
	 * The body of the "Trigger weekly dispatch now" confirmation: what a run now would send.
	 *
	 * Built from DispatchAlertService::dispatch_plan() at the current site time, the same rule the
	 * preview email applies at the next dispatch, so the two cannot drift. It names each class and
	 * its week (a rolling class has no shared week), lists the classes held for a break or paused,
	 * and says that students already emailed this week are skipped. The plan is read with delivery
	 * (R-09), so a class whose recipients all have the week, or that has nobody to receive it, is
	 * named as such and not as sending.
	 * The entity word comes only from the class names, so the copy holds for every provider (D0030).
	 *
	 * @return string HTML, already escaped.
	 */
	private function dispatch_confirm_html(): string {
		$plan = ( new DispatchAlertService() )->dispatch_plan( current_time( 'mysql' ), true );

		$items = '';
		foreach ( $plan['sends'] as $row ) {
			$items .= '<li>' . esc_html(
				sprintf(
					/* translators: 1: class or course name, 2: week number */
					__( '%1$s: week %2$d', 'dantian-course-cadence' ),
					$row['title'],
					$row['week']
				)
			) . '</li>';
		}
		foreach ( $plan['rolling'] as $row ) {
			$trainers = DispatchAlertService::rolling_trainers_label( $row );
			$items   .= '<li>' . esc_html(
				'' === $trainers
					/* translators: %s: class or course name */
					? sprintf( __( '%s: each student gets their own week', 'dantian-course-cadence' ), $row['title'] )
					/* translators: 1: class or course name, 2: e.g. "week 2 goes to 3 trainers" */
					: sprintf( __( '%1$s: each student gets their own week; %2$s', 'dantian-course-cadence' ), $row['title'], $trainers )
			) . '</li>';
		}

		if ( '' === $items ) {
			$html = '<p class="dcc-dispatch-confirm-note">' . esc_html__( 'Nothing is due now, so this run is not expected to email anyone. It runs the weekly dispatch immediately, ahead of the schedule.', 'dantian-course-cadence' ) . '</p>';
		} else {
			$html  = '<p class="dcc-dispatch-confirm-note">' . esc_html__( 'Send the guidance emails listed below now? This runs the weekly dispatch immediately, ahead of the schedule.', 'dantian-course-cadence' ) . '</p>';
			$html .= '<ul class="dcc-dispatch-confirm-list">' . $items . '</ul>';
		}

		$held = [
			/* translators: %s: list of class or course names */
			'break'         => __( 'Held for a scheduled break: %s', 'dantian-course-cadence' ),
			/* translators: %s: list of class or course names */
			'paused'        => __( 'Email dispatch paused: %s', 'dantian-course-cadence' ),
			/* translators: %s: list of class or course names */
			'up_to_date'    => __( 'Already sent: %s', 'dantian-course-cadence' ),
			/* translators: %s: list of class or course names */
			'no_recipients' => __( 'Nobody to receive it: %s', 'dantian-course-cadence' ),
		];
		foreach ( $held as $status => $format ) {
			if ( empty( $plan[ $status ] ) ) {
				continue;
			}
			$names = array_map( static fn( array $row ): string => $row['title'], $plan[ $status ] );
			$html .= '<p class="dcc-dispatch-confirm-note">' . esc_html( sprintf( $format, wp_sprintf( '%l', $names ) ) ) . '</p>';
		}

		return $html . '<p class="dcc-dispatch-confirm-note">' . esc_html__( "Students and trainers who already received this week's prompts are skipped.", 'dantian-course-cadence' ) . '</p>';
	}

	/**
	 * Renders the manual catch-up email section with trigger button and modal dialog.
	 *
	 * The form is revealed in an accessible modal so it does not clutter the
	 * dashboard page. Focus is managed on open and restored on close.
	 *
	 * @since 1.0.0
	 * @param array  $courses    Lightweight course objects; only those a catch-up can go out for are offered.
	 * @param string $blocked_by Id of the notice saying why nothing can be sent, or '' when a send can go ahead.
	 * @return void
	 */
	private function render_manual_catchup_section( array $courses, string $blocked_by = '' ): void {
		$labels = CourseHelper::labels();

		// R38: the picker offers only the classes a catch-up can go out for today (the one rule,
		// PendingCatchupService::catchup_allowed(), ruling M2), from one batched timeline read. A
		// class whose timeline has not started is not offered; the send's refusal stays the
		// backstop. The other tabs keep the full list.
		$active_timelines = ( new TimelineService() )->get_active_timelines_for_courses( array_map( static fn( $course ) => (int) $course->ID, $courses ) );
		$courses          = array_values(
			array_filter(
				$courses,
				static fn( $course ): bool => PendingCatchupService::catchup_allowed( $active_timelines[ (int) $course->ID ] ?? null )
			)
		);

		$module_payload = [
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'studentNonce' => wp_create_nonce( 'dhcc_admin' ),
			'catchupNonce' => wp_create_nonce( 'dhcc_manual_catchup' ),
			'i18n'         => [
				'selectStudent'     => __( 'Select a student', 'dantian-course-cadence' ),
				// R-04: the list holds every enrolled student, so an empty one means nobody is enrolled.
				'noStudents'        => $labels['no_students'],
				// Where to enrol them: the LMS, or the Classes screen when this plugin manages the classes.
				'enrolHelp'         => $labels['enrol_help'] ?? '',
				/* translators: %s: student name, in a list of students */
				'optedOutStudent'   => __( '%s (opted out of emails)', 'dantian-course-cadence' ),
				'loadError'         => __( 'Failed to load students. Please try again.', 'dantian-course-cadence' ),
				'sending'           => __( 'Sending…', 'dantian-course-cadence' ),
				'sendLabel'         => __( 'Send catch-up', 'dantian-course-cadence' ),
				'networkError'      => __( 'A network error occurred. Please try again.', 'dantian-course-cadence' ),
				'unknownResponse'   => __( 'Unknown response.', 'dantian-course-cadence' ),
				'sessionExpired'    => __( 'Your session has expired. Reload the page and try again.', 'dantian-course-cadence' ),
				'unreachable'       => __( 'Could not reach the server. Check your connection and try again.', 'dantian-course-cadence' ),
				'closeLabel'        => __( 'Close dialog', 'dantian-course-cadence' ),
				'scopeLoading'      => __( 'Checking which weeks will be sent…', 'dantian-course-cadence' ),
				'scopeError'        => __( 'Could not check which weeks will be sent. Please try again.', 'dantian-course-cadence' ),
				// The JS picks one of these by how many weeks it lists.
				/* translators: 1: a single week number, 2: due week number */
				'scopeWillSendOne'  => __( 'Will send week %1$s (due week %2$s).', 'dantian-course-cadence' ),
				/* translators: 1: list of week numbers (e.g. "2 and 3"), 2: due week number */
				'scopeWillSendMany' => __( 'Will send weeks %1$s (due week %2$s).', 'dantian-course-cadence' ),
			],
		];
		// Deliver catch-up data via the dhcc-email-dashboard Script Module data
		// island (replaces wp_localize_script DCCEmailDashboard).
		add_filter(
			'script_module_data_dhcc-email-dashboard',
			static function ( array $data ) use ( $module_payload ): array {
				return array_merge( $data, $module_payload );
			}
		);
		?>

		<div class="dcc-settings-panel">
			<h2><?php esc_html_e( 'Manual Catch-up', 'dantian-course-cadence' ); ?></h2>
			<p class="description">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the Overview page, with the link text "Overview" */
						__( 'Students the plugin detects as behind are listed on the %s, where you can send or dismiss their catch-up. Use this tool for a student or week it did not flag, for example someone who enrolled late or was skipped by the automatic weekly dispatch.', 'dantian-course-cadence' ),
						sprintf(
							'<a href="%s">%s</a>',
							esc_url( admin_url( 'admin.php?page=dantian-course-cadence&tab=courses#dcc-pending-catchups' ) ),
							esc_html__( 'Overview', 'dantian-course-cadence' )
						)
					),
					[ 'a' => [ 'href' => [] ] ]
				);
				?>
			</p>
			<p class="description">
				<?php esc_html_e( 'To email everyone for the current week, use Trigger weekly dispatch now above instead.', 'dantian-course-cadence' ); ?>
			</p>
			<p>
				<button type="button" id="dcc-open-catchup-modal" class="button dcc-inline-icon-btn"<?php echo '' !== $blocked_by ? ' disabled aria-describedby="' . esc_attr( $blocked_by ) . '"' : ''; ?>>
					<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
					<?php esc_html_e( 'Send catch-up…', 'dantian-course-cadence' ); ?>
				</button>
			</p>
		</div>

		<!-- Catch-up modal: native <dialog> opened with showModal() by openDialog() in email-dashboard.js -->
		<dialog id="dcc-catchup-modal" class="dcc-dialog" aria-labelledby="dcc-catchup-modal-title">
			<div class="dcc-modal-dialog">

				<!-- Header -->
				<div class="dcc-modal-header">
					<h2 id="dcc-catchup-modal-title">
						<?php esc_html_e( 'Send catch-up', 'dantian-course-cadence' ); ?>
					</h2>
					<button type="button" id="dcc-catchup-modal-close" class="dcc-modal-close"
						aria-label="<?php esc_attr_e( 'Close dialog', 'dantian-course-cadence' ); ?>">
						<span aria-hidden="true">&times;</span>
					</button>
				</div>

				<div class="dcc-modal-body">
					<p style="margin-top:0;color:#646970;">
						<?php esc_html_e( 'Send a catch-up email to a specific enrolled student who missed automatic delivery.', 'dantian-course-cadence' ); ?>
					</p>

					<!-- Course selector -->
					<div style="margin-bottom:14px;">
						<label for="dcc-catchup-course" style="display:block;font-weight:600;margin-bottom:5px;">
							<?php echo esc_html( $labels['singular'] ); ?>
						</label>
						<select id="dcc-catchup-course" style="width:100%;">
							<option value=""><?php echo esc_html( $labels['select_item'] ); ?></option>
							<?php foreach ( $courses as $course ) : ?>
								<option value="<?php echo esc_attr( $course->ID ); ?>">
									<?php echo esc_html( $course->post_title ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<!-- Student selector (hidden until course chosen) -->
					<div id="dcc-catchup-student-row" style="margin-bottom:14px;display:none;">
						<label for="dcc-catchup-student" style="display:block;font-weight:600;margin-bottom:5px;">
							<?php esc_html_e( 'Student', 'dantian-course-cadence' ); ?>
						</label>
						<div style="display:flex;align-items:center;gap:8px;">
							<select id="dcc-catchup-student" style="flex:1;">
								<option value=""><?php esc_html_e( 'Loading…', 'dantian-course-cadence' ); ?></option>
							</select>
							<span id="dcc-catchup-spinner" class="spinner" style="float:none;margin:0;visibility:hidden;"></span>
						</div>
					</div>

					<!-- Scope preview: which weeks the send will deliver (read-only) -->
					<p id="dcc-catchup-scope" style="display:none;margin:0 0 14px;font-weight:600;"></p>

					<!-- Status message (visible only; screen-reader announcements go through announce() in the shared persistent live regions) -->
					<div id="dcc-catchup-message" style="display:none;margin-bottom:14px;"></div>
				</div>

				<!-- Actions -->
				<div class="dcc-modal-footer">
					<button type="button" id="dcc-catchup-cancel" class="button">
						<?php esc_html_e( 'Cancel', 'dantian-course-cadence' ); ?>
					</button>
					<button type="button" id="dcc-send-manual-catchup" class="button button-primary" disabled>
						<?php esc_html_e( 'Send catch-up', 'dantian-course-cadence' ); ?>
					</button>
				</div>

			</div>
		</dialog><!-- /#dcc-catchup-modal -->
		<?php
	}

	/**
	 * Renders a dashboard metric card.
	 *
	 * @since 1.0.0
	 * @param string $label     Card heading text.
	 * @param int    $value     Metric value to display.
	 * @param string $state     Visual state: neutral|info|success|warning|error (unknown falls back to neutral).
	 * @param string $help      Optional plain-language definition, printed as visible text under the label — R2-14.
	 * @param string $value_id  Optional element id on the value node, so JS can refresh
	 *                          it in place (UXR-F3) instead of leaving a stale number.
	 * @return void
	 */
	private function render_card( string $label, int $value, string $state = 'neutral', string $help = '', string $value_id = '' ): void {
		// Allowlisted state word: the CSS modifier maps it to paired stripe/text tokens.
		$state = in_array( $state, array( 'neutral', 'info', 'success', 'warning', 'error' ), true ) ? $state : 'neutral';

		printf(
			'<div class="dcc-kpi-card dcc-kpi-card--%s">
				<div%s class="dcc-kpi-card__value">%s</div>
				<div class="dcc-kpi-card__label">%s</div>%s
			</div>',
			esc_attr( $state ),
			'' !== $value_id ? ' id="' . esc_attr( $value_id ) . '"' : '',
			esc_html( number_format_i18n( $value ) ),
			esc_html( $label ),
			'' !== $help ? '<p class="dcc-kpi-card__help">' . esc_html( $help ) . '</p>' : ''
		);
	}
}
