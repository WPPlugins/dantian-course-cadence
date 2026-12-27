<?php
/**
 * Pending Suggestions admin submenu page with WP_List_Table.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptEditService.php';
// PERF-16: a bulk review batches its notifications.
require_once DHCC_PLUGIN_DIR . '/src/php/services/NotificationService.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AdminPageHelpers.php';
// S1-14: the page header links to the standalone print view.
require_once DHCC_PLUGIN_DIR . '/src/php/services/AdminPrintView.php';
// 2E-007: the page points to the Activity log's edit-suggestion view (AuditLogPage::edit_suggestions_url()).
require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditLogPage.php';

/**
 * Pending suggestions page.
 */
final class PendingSuggestionsPage {

	/**
	 * Edit service.
	 *
	 * @var PromptEditService
	 */
	private PromptEditService $edit_service;

	/**
	 * Hook suffix returned by add_submenu_page().
	 *
	 * @var string|null
	 */
	private ?string $hook_suffix = null;

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->edit_service = new PromptEditService();
	}

	/**
	 * Register admin hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_submenu' ], 23 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
	}

	/**
	 * Add submenu page with pending-count badge.
	 */
	public function add_submenu(): void {
		// R-7: the pending-count badge is only meaningful to users who can action edits
		// (the same manage_options capability the submenu itself requires below). Gate the
		// count read behind it so it does not run on every admin page for users who cannot
		// see the submenu anyway — the read is transient-cached, but skipping it entirely
		// for non-admins removes the leakage onto pages the plugin does not own.
		$badge = '';
		if ( current_user_can( 'manage_options' ) ) {
			$count = $this->edit_service->get_pending_count();
			$badge = $count > 0
				? ' ' . AdminPageHelpers::count_badge(
					$count,
					number_format_i18n( $count ),
					sprintf(
						/* translators: %s: number of pending suggestions, formatted for the site locale */
						_n( '%s pending suggestion', '%s pending suggestions', $count, 'dantian-course-cadence' ),
						number_format_i18n( $count )
					)
				)
				: '';
		}

		$this->hook_suffix = add_submenu_page(
			'dantian-course-cadence',
			__( 'Pending Suggestions', 'dantian-course-cadence' ),
			__( 'Pending Suggestions', 'dantian-course-cadence' ) . $badge,
			'manage_options',
			'dantian-course-cadence-pending',
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Enqueue admin CSS on this page.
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

		// Confirm bulk Approve selected / Reject selected before the form submits.
		$js_path = 'build/pending-suggestions.js';
		wp_register_script_module(
			'dhcc-pending-suggestions',
			plugins_url( $js_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $js_path )
		);
		add_filter( 'script_module_data_dhcc-pending-suggestions', [ $this, 'confirm_module_data' ] );
		wp_enqueue_script_module( 'dhcc-pending-suggestions' );

		// The per-row Approve / Reject links carry their question in data-dcc-confirm; one
		// delegated module asks it through the native dialog (no inline handlers).
		$confirm_path = 'build/admin-confirm.js';
		wp_register_script_module(
			'dhcc-admin-confirm',
			plugins_url( $confirm_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $confirm_path )
		);
		add_filter( 'script_module_data_dhcc-admin-confirm', [ $this, 'admin_confirm_module_data' ] );
		wp_enqueue_script_module( 'dhcc-admin-confirm' );
	}

	/**
	 * Data island for the dhcc-admin-confirm Script Module: the dialog's own labels.
	 *
	 * @param array $data Existing module data.
	 * @return array
	 */
	public function admin_confirm_module_data( array $data ): array {
		$data['strings'] = [
			'title'   => __( 'Please confirm', 'dantian-course-cadence' ),
			'confirm' => __( 'Confirm', 'dantian-course-cadence' ),
			'cancel'  => __( 'Cancel', 'dantian-course-cadence' ),
		];
		return $data;
	}

	/**
	 * Data island for the dhcc-pending-suggestions Script Module.
	 *
	 * The script cannot call _n() (the page ships no wp.i18n), and a one/other pair is wrong for
	 * locales with more than two plural forms. The page lists at most PER_PAGE rows, so a bulk
	 * action never covers more suggestions than that: each possible count gets its own string,
	 * chosen by _n() with the locale's real plural rules and the number already substituted.
	 * The script looks the string up by the count of checked rows.
	 *
	 * @param array $data Existing module data.
	 * @return array
	 */
	public function confirm_module_data( array $data ): array {
		$approve = [];
		$reject  = [];
		for ( $count = 1; $count <= PendingSuggestionsListTable::PER_PAGE; $count++ ) {
			$approve[ $count ] = sprintf(
				/* translators: %d: number of selected suggestions. */
				_n( 'Apply %d suggestion to the live guidance students receive?', 'Apply %d suggestions to the live guidance students receive?', $count, 'dantian-course-cadence' ),
				$count
			);
			$reject[ $count ] = sprintf(
				/* translators: %d: number of selected suggestions. */
				_n( 'Reject %d suggestion?', 'Reject %d suggestions?', $count, 'dantian-course-cadence' ),
				$count
			);
		}

		$data['strings'] = [
			'title'   => __( 'Confirm bulk action', 'dantian-course-cadence' ),
			'confirm' => __( 'Confirm', 'dantian-course-cadence' ),
			'cancel'  => __( 'Cancel', 'dantian-course-cadence' ),
			'approve' => $approve,
			'reject'  => $reject,
			'note'    => self::note_label(),
			'verb'    => __( 'Reject', 'dantian-course-cadence' ),
		];
		return $data;
	}

	/**
	 * Label of the optional reason field in the Reject dialogs (M10).
	 *
	 * @return string
	 */
	public static function note_label(): string {
		return __( 'Reason, shown to the trainer (optional)', 'dantian-course-cadence' );
	}

	/**
	 * Process single-row and bulk actions before output.
	 */
	public function handle_actions(): void {
		// Only handle on our page. A read-only routing check: nothing is processed before the nonce.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only; each action below verifies its own nonce before it reads anything else.
		if ( 'dantian-course-cadence-pending' !== $page ) {
			return;
		}

		// Single actions: approve / reject. The nonce is bound to the action and the row, so
		// both are read (sanitised) to name it, then verified before anything is processed.
		if ( isset( $_GET['action'], $_GET['edit_id'], $_GET['_wpnonce'] ) ) {
			$action  = sanitize_key( wp_unslash( $_GET['action'] ) );
			$edit_id = absint( wp_unslash( $_GET['edit_id'] ) );
			$nonce   = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) );

			if ( ! in_array( $action, array( 'approve', 'reject' ), true ) || 0 === $edit_id || ! wp_verify_nonce( $nonce, 'dhcc_pending_' . $action . '_' . $edit_id ) ) {
				wp_die( esc_html__( 'Security check failed.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to do this.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
			}

			$user_id = get_current_user_id();

			$msg = '';

			switch ( $action ) {
				case 'approve':
					// M-11: the live content the reviewer's diff was drawn against (absent on an old link).
					$expected_live = isset( $_GET['live'] ) ? sanitize_key( wp_unslash( $_GET['live'] ) ) : null;
					$result        = $this->edit_service->approve_edit( $edit_id, $user_id, '', $expected_live );
					if ( true === $result ) {
						$msg = 'approve';
					} elseif ( is_wp_error( $result ) && 'dhcc_week_locked' === $result->get_error_code() ) {
						// D-4: a refused approval (week sent / past) changes nothing — say so.
						$msg = 'locked';
					} elseif ( is_wp_error( $result ) && 'dhcc_edit_stale' === $result->get_error_code() ) {
						// M-11: the live guidance changed after the page loaded; nothing was applied.
						$msg = 'stale';
					} else {
						// Any other WP_Error, or false: nothing was applied — never report success.
						$msg = 'failed';
					}
					break;
				case 'reject':
					// M10: the optional reason is posted, so it stays out of the address and the server logs.
					$note   = isset( $_POST['review_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review_note'] ) ) : '';
					$result = $this->edit_service->reject_edit( $edit_id, $user_id, $note );
					if ( true === $result ) {
						$msg = 'reject';
					} elseif ( self::is_already_reviewed( $result ) ) {
						$msg = 'reviewed';
					} else {
						$msg = 'failed';
					}
					break;
			}

			wp_safe_redirect(
				add_query_arg(
					array( 'msg' => $msg ),
					admin_url( 'admin.php?page=dantian-course-cadence-pending' )
				)
			);
			exit;
		}

		// Bulk actions.
		if ( isset( $_POST['_wpnonce'], $_POST['edit_ids'] ) && is_array( $_POST['edit_ids'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'bulk-pending-suggestions' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to do this.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
			}

			// The list table's two bulk-action selects (top and bottom); '-1' is "Bulk actions".
			$top         = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
			$bottom      = isset( $_POST['action2'] ) ? sanitize_key( wp_unslash( $_POST['action2'] ) ) : '';
			$bulk_action = in_array( $top, array( 'bulk-approve', 'bulk-reject' ), true ) ? $top : '';
			if ( '' === $bulk_action && in_array( $bottom, array( 'bulk-approve', 'bulk-reject' ), true ) ) {
				$bulk_action = $bottom;
			}

			if ( '' !== $bulk_action ) {
				$user_id  = get_current_user_id();
				$edit_ids = array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['edit_ids'] ) ) ) );
				// M-11: per row, the live content the reviewer's diff was drawn against.
				$seen_live = isset( $_POST['live'] ) && is_array( $_POST['live'] )
					? array_map( 'sanitize_key', wp_unslash( $_POST['live'] ) )
					: [];
				// M10: one optional reason for every row rejected together.
				$note     = isset( $_POST['review_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review_note'] ) ) : '';
				$done     = 0;
				$locked   = 0;
				$stale    = 0;
				$reviewed = 0;
				$failed   = 0;

				// PERF-16 (R3): send one notification per recipient for the whole action, not one per suggestion.
				NotificationService::begin_batch();
				try {
					foreach ( $edit_ids as $edit_id ) {
						if ( 'bulk-approve' === $bulk_action ) {
							$result = $this->edit_service->approve_edit( $edit_id, $user_id, '', $seen_live[ $edit_id ] ?? null );
							if ( true === $result ) {
								++$done;
							} elseif ( is_wp_error( $result ) && 'dhcc_week_locked' === $result->get_error_code() ) {
								// D-4: count suggestions refused because their week is sent / past.
								++$locked;
							} elseif ( is_wp_error( $result ) && 'dhcc_edit_stale' === $result->get_error_code() ) {
								// M-11: count suggestions refused because their live guidance changed.
								++$stale;
							} elseif ( self::is_already_reviewed( $result ) ) {
								++$reviewed;
							} else {
								++$failed;
							}
						} elseif ( 'bulk-reject' === $bulk_action ) {
							$result = $this->edit_service->reject_edit( $edit_id, $user_id, $note );
							if ( true === $result ) {
								++$done;
							} elseif ( self::is_already_reviewed( $result ) ) {
								++$reviewed;
							} else {
								++$failed;
							}
						}
					}
				} finally {
					NotificationService::end_batch();
				}

				// The success notice is only earned when at least one suggestion was actioned;
				// otherwise 'bulk-none' prints just the locked / failed warnings.
				wp_safe_redirect(
					add_query_arg(
						array(
							'msg'      => $done > 0 ? $bulk_action : 'bulk-none',
							'locked'   => $locked,
							'stale'    => $stale,
							'reviewed' => $reviewed,
							'failed'   => $failed,
						),
						admin_url( 'admin.php?page=dantian-course-cadence-pending' )
					)
				);
				exit;
			}
		}
	}

	/**
	 * Whether a review result means the suggestion was already reviewed or no longer exists.
	 *
	 * Neither can succeed on a retry, so the page must not tell the admin to try again.
	 *
	 * @param mixed $result Result of approve_edit() / reject_edit().
	 * @return bool
	 */
	private static function is_already_reviewed( $result ): bool {
		return is_wp_error( $result ) && in_array( $result->get_error_code(), [ 'dhcc_edit_not_pending', 'dhcc_edit_not_found' ], true );
	}

	/**
	 * Render the submenu page.
	 */
	public function render_page(): void {
		echo '<div class="wrap dcc-settings-page">';
		echo '<a class="dcc-skip-link dcc-sr-only-focusable" href="#dcc-main-content">' . esc_html__( 'Skip to main content', 'dantian-course-cadence' ) . '</a>';
		AdminPageHelpers::render_breadcrumb( __( 'Pending Suggestions', 'dantian-course-cadence' ) );
		printf( '<h1 id="dcc-main-content" tabindex="-1" class="wp-heading-inline">%s</h1>', esc_html__( 'Pending Suggestions', 'dantian-course-cadence' ) );
		// L-20j: an empty queue has nothing to print, so offer Print view only when something is pending.
		AdminPageHelpers::render_page_actions( [], $this->edit_service->get_pending_count() > 0 ? 'suggestions' : '' );

		if ( isset( $_GET['msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin read-only status message display; no state change occurs.
			$msg      = sanitize_text_field( wp_unslash( $_GET['msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin read-only status message display; no state change occurs.
			$messages = [
				'approve'      => __( 'Suggestion approved and applied.', 'dantian-course-cadence' ),
				'reject'       => __( 'Suggestion rejected.', 'dantian-course-cadence' ),
				'bulk-approve' => __( 'Selected suggestions approved.', 'dantian-course-cadence' ),
				'bulk-reject'  => __( 'Selected suggestions rejected.', 'dantian-course-cadence' ),
			];

			if ( 'failed' === $msg ) {
				printf(
					'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
					esc_html__( 'This suggestion could not be approved or rejected. Please try again.', 'dantian-course-cadence' )
				);
			}

			if ( 'reviewed' === $msg ) {
				// Another admin already reviewed it (or it no longer exists) — a retry cannot succeed.
				printf(
					'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
					esc_html__( 'This suggestion has already been reviewed.', 'dantian-course-cadence' )
				);
			}

			if ( 'locked' === $msg ) {
				// D-4: the approval was refused server-side because the suggestion's week is sent or past.
				printf(
					'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
					esc_html__( 'This suggestion was not approved: its week has already been sent or is in the past. Edit the prompt directly in Timelines & Prompts if the change is still needed.', 'dantian-course-cadence' )
				);
			} elseif ( 'stale' === $msg ) {
				// M-11: the live guidance changed after the page loaded, so approving would have reverted it.
				printf(
					'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
					esc_html__( 'This guidance changed after the page loaded. Review the updated changes and approve again.', 'dantian-course-cadence' )
				);
			} elseif ( isset( $messages[ $msg ] ) ) {
				printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $messages[ $msg ] ) );
			}

			// D-4: a bulk approve skips suggestions whose week is sent or past — surface the count.
			$locked_count = isset( $_GET['locked'] ) ? absint( wp_unslash( $_GET['locked'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin read-only status message display; no state change occurs.
			$is_bulk      = in_array( $msg, array( 'bulk-approve', 'bulk-reject', 'bulk-none' ), true );
			if ( $is_bulk && $locked_count > 0 ) {
				printf(
					'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %s: number of suggestions skipped (formatted) */
							_n(
								'%s suggestion was skipped because its week has already been sent or is in the past.',
								'%s suggestions were skipped because their week has already been sent or is in the past.',
								$locked_count,
								'dantian-course-cadence'
							),
							number_format_i18n( $locked_count )
						)
					)
				);
			}

			// M-11: suggestions whose live guidance changed after the page loaded.
			$stale_count = isset( $_GET['stale'] ) ? absint( wp_unslash( $_GET['stale'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin read-only status message display; no state change occurs.
			if ( $is_bulk && $stale_count > 0 ) {
				printf(
					'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %s: number of suggestions skipped (formatted) */
							_n(
								'%s suggestion was skipped because its guidance changed after the page loaded. Review the updated changes and approve again.',
								'%s suggestions were skipped because their guidance changed after the page loaded. Review the updated changes and approve again.',
								$stale_count,
								'dantian-course-cadence'
							),
							number_format_i18n( $stale_count )
						)
					)
				);
			}

			// Suggestions another reviewer had already actioned (or that no longer exist) — nothing to retry.
			$reviewed_count = isset( $_GET['reviewed'] ) ? absint( wp_unslash( $_GET['reviewed'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin read-only status message display; no state change occurs.
			if ( $is_bulk && $reviewed_count > 0 ) {
				printf(
					'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %s: number of suggestions already reviewed (formatted) */
							_n(
								'%s suggestion had already been reviewed.',
								'%s suggestions had already been reviewed.',
								$reviewed_count,
								'dantian-course-cadence'
							),
							number_format_i18n( $reviewed_count )
						)
					)
				);
			}

			// Suggestions the service could not action (neither applied nor week-locked).
			$failed_count = isset( $_GET['failed'] ) ? absint( wp_unslash( $_GET['failed'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin read-only status message display; no state change occurs.
			if ( $is_bulk && $failed_count > 0 ) {
				printf(
					'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %s: number of suggestions that failed (formatted) */
							_n(
								'%s suggestion could not be processed. Please try again.',
								'%s suggestions could not be processed. Please try again.',
								$failed_count,
								'dantian-course-cadence'
							),
							number_format_i18n( $failed_count )
						)
					)
				);
			}
		}

		// 2E-007: this page is the queue; suggestions already reviewed are recorded in the Activity log.
		printf(
			'<p class="description dcc-suggestions-log-link"><a href="%s">%s</a></p>',
			esc_url( AuditLogPage::edit_suggestions_url() ),
			esc_html__( 'Reviewed suggestions are recorded in the Activity log →', 'dantian-course-cadence' )
		);

		$this->render_report();
		echo '</div>';
	}

	/**
	 * Render the suggestions table panel — no wrap, heading or notices.
	 *
	 * Shared by render_page() and the standalone print view (AdminPrintView), so the
	 * printed report is the screen's own markup.
	 *
	 * @param bool $read_only The print view: the suggestions and their notes, with no checkbox, bulk
	 *                        action, Approve or Reject. That page loads no script, so the links
	 *                        would act on one click without asking.
	 */
	public function render_report( bool $read_only = false ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}

		$table = new PendingSuggestionsListTable( $this->edit_service, $read_only );
		$table->prepare_items();

		echo '<div class="dcc-settings-panel">';
		if ( $read_only ) {
			$table->display();
		} else {
			echo '<form method="post">';
			$table->display();
			echo '</form>';
		}
		echo '</div>';
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- WP_List_Table subclass intentionally in same file.
/**
 * WP_List_Table subclass for pending edit suggestions.
 */
class PendingSuggestionsListTable extends \WP_List_Table {

	/**
	 * Rows per page; also the most suggestions a bulk action can cover.
	 *
	 * @var int
	 */
	public const PER_PAGE = 20;

	/**
	 * Edit service.
	 *
	 * @var PromptEditService
	 */
	private PromptEditService $edit_service;

	/**
	 * Print view: the rows and their notes, with no controls.
	 *
	 * @var bool
	 */
	private bool $read_only;

	/**
	 * Initialize the class.
	 *
	 * @param PromptEditService $edit_service Edit service for pending suggestions.
	 * @param bool              $read_only    True on the print view.
	 */
	public function __construct( PromptEditService $edit_service, bool $read_only = false ) {
		$this->edit_service = $edit_service;
		$this->read_only    = $read_only;

		parent::__construct(
			[
				'singular' => 'pending-suggestion',
				'plural'   => 'pending-suggestions',
				'ajax'     => false,
			]
		);
	}

	/**
	 * No items.
	 */
	public function no_items(): void {
		echo '<p><strong>' . esc_html__( 'No pending suggestions.', 'dantian-course-cadence' ) . '</strong> '
			. esc_html__( 'When trainers submit edit suggestions for approval, they will appear here for review.', 'dantian-course-cadence' ) . '</p>';
		if ( 'auto_approve' === get_option( 'dhcc_edit_approval', 'require_approval' ) ) {
			echo '<p class="description">' . esc_html__( 'Note: your workflow is set to Auto-Approve administrators\' suggestions. An administrator\'s suggestion is applied at once; suggestions from other trainers still queue here for review.', 'dantian-course-cadence' ) . '</p>';
		}
	}

	/**
	 * Get columns.
	 */
	public function get_columns(): array {
		$columns = [
			'cb'      => '<input type="checkbox" />',
			'course'  => CourseHelper::labels()['singular'],
			'week'    => __( 'Week', 'dantian-course-cadence' ),
			'trainer' => __( 'Trainer', 'dantian-course-cadence' ),
			'changes' => __( 'Changes', 'dantian-course-cadence' ),
			'date'    => __( 'Date', 'dantian-course-cadence' ),
			'actions' => __( 'Actions', 'dantian-course-cadence' ),
		];
		if ( $this->read_only ) {
			unset( $columns['cb'] );
			$columns['actions'] = __( 'Notes', 'dantian-course-cadence' );
		}
		return $columns;
	}

	/**
	 * The strip above and below the table. The print view keeps only the page links, when there
	 * is more than one page: core's strip also prints a nonce field and the bulk actions.
	 *
	 * @param string $which 'top' or 'bottom'.
	 */
	protected function display_tablenav( $which ): void {
		if ( ! $this->read_only ) {
			parent::display_tablenav( $which );
			return;
		}
		if ( 'bottom' === $which && $this->get_pagination_arg( 'total_pages' ) > 1 ) {
			echo '<div class="tablenav bottom">';
			$this->pagination( $which );
			echo '</div>';
		}
	}

	/**
	 * Core adds a "Show more details" toggle button to each row's first column; the print view has no script for it.
	 *
	 * @param mixed  $item        Item.
	 * @param string $column_name Current column.
	 * @param string $primary     Primary column.
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		return $this->read_only ? '' : parent::handle_row_actions( $item, $column_name, $primary );
	}

	/**
	 * Without core's `fixed` class: equal columns gave the comparison a sixth of the table (M11).
	 *
	 * @return string[] Table classes.
	 */
	protected function get_table_classes(): array {
		return array_values( array_diff( parent::get_table_classes(), [ 'fixed' ] ) );
	}

	/**
	 * Get sortable columns.
	 *
	 * The fifth tuple element (WP 6.3+) marks Date as the active, newest-first sort when no
	 * orderby is requested, so the header carries aria-sort and its first click reverses the order.
	 */
	public function get_sortable_columns(): array {
		return [
			'date' => [ 'created_at', true, '', '', 'desc' ],
		];
	}

	/**
	 * Get bulk actions.
	 */
	protected function get_bulk_actions(): array {
		return [
			// D3-05 vi (D-42): they act on the ticked rows, so they say so.
			'bulk-approve' => __( 'Approve selected', 'dantian-course-cadence' ),
			'bulk-reject'  => __( 'Reject selected', 'dantian-course-cadence' ),
		];
	}

	/**
	 * Sort direction requested through the sortable Date header.
	 *
	 * Allow-listed: only an explicit `orderby=created_at&order=asc` is ascending; anything
	 * else keeps the newest-first default.
	 *
	 * @return string 'ASC' or 'DESC'.
	 */
	private function requested_order(): string {
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display sort, no state change.
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display sort, no state change.

		return ( 'created_at' === $orderby && 'asc' === $order ) ? 'ASC' : 'DESC';
	}

	/**
	 * Prepare items.
	 */
	public function prepare_items(): void {
		$per_page = self::PER_PAGE;
		$current  = $this->get_pagenum();
		$total    = $this->edit_service->get_pending_count_live();

		$edits = $this->edit_service->get_pending_edits_page( $this->requested_order(), $per_page, ( $current - 1 ) * $per_page );

		// Resolve course titles via the active LMS provider so names are correct in every
		// mode — native course refs are class IDs, not WP post IDs, so get_post() is wrong.
		$course_titles = [];
		foreach ( Providers\LmsProviderRegistry::active()?->get_courses() ?? [] as $c ) {
			$course_titles[ (int) $c['id'] ] = (string) ( $c['title'] ?? '' );
		}

		// PERF-M1: prime the user cache in one query so the per-edit get_user_by()
		// below resolves from cache instead of issuing one query per pending edit
		// (mirrors the AuditLogPage PERF-E pre-warm).
		$suggester_ids = array_values(
			array_unique(
				array_filter(
					array_map( static fn( $edit ) => (int) ( $edit['suggested_by'] ?? 0 ), $edits )
				)
			)
		);
		if ( ! empty( $suggester_ids ) ) {
			cache_users( $suggester_ids );
		}

		// UXR-F10 / PHP-85: one grouped count over the whole queue for the page's prompts, so a
		// sibling suggestion on another page still counts and no row queries on render.
		$by_prompt = $this->edit_service->competing_pending_counts(
			array_map( static fn( $edit ) => (int) ( $edit['prompt_id'] ?? 0 ), $edits )
		);

		// L-7: a suggestion can wait while its week is delivered or passes. Resolve the lock once
		// per prompt here, so the row says so up front and offers no Approve that would be refused.
		$lock_reasons = $this->edit_service->get_week_lock_reasons_for_prompts(
			array_map( static fn( $edit ) => (int) ( $edit['prompt_id'] ?? 0 ), $edits )
		);

		// Enrich with display data.
		foreach ( $edits as &$edit ) {
			$user                 = get_user_by( 'ID', $edit['suggested_by'] );
			$edit['trainer_name'] = $user ? $user->display_name : __( 'Unknown', 'dantian-course-cadence' );

			$edit['course_name'] = $course_titles[ (int) $edit['course_id'] ] ?? CourseHelper::unlisted_name( (int) $edit['course_id'] );

			// UXR-F10: the OTHER pending suggestions on this row's prompt (this row excluded).
			$edit['competing'] = max( 0, ( $by_prompt[ (int) $edit['prompt_id'] ] ?? 1 ) - 1 );

			$edit['lock_reason'] = $lock_reasons[ (int) $edit['prompt_id'] ] ?? '';
		}
		unset( $edit );

		$this->items = $edits;

		// With nothing to review there is nothing to select or sort: drop the select-all checkbox
		// and the sortable Date header so the empty state is not dressed as a working table.
		$columns  = $this->get_columns();
		$sortable = $this->get_sortable_columns();
		if ( 0 === $total && [] === $edits ) {
			unset( $columns['cb'] );
			$sortable = [];
		}
		$this->_column_headers = [ $columns, [], $sortable ];

		$this->set_pagination_args(
			[
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			]
		);
	}

	/**
	 * Column cb.
	 *
	 * @param mixed $item Item.
	 */
	public function column_cb( $item ): string {
		$id    = absint( $item['id'] );
		$label = isset( $item['course_name'] ) && '' !== (string) $item['course_name']
			? sprintf(
				/* translators: %s: course name. */
				__( 'Select the pending suggestion for %s', 'dantian-course-cadence' ),
				(string) $item['course_name']
			)
			: sprintf(
				/* translators: %d: pending suggestion ID. */
				__( 'Select pending suggestion #%d', 'dantian-course-cadence' ),
				$id
			);

		// WP-core list-table pattern: a screen-reader label associated (for/id) with
		// the bulk-select checkbox so it is named to assistive technology (A11Y-1,
		// WCAG 4.1.2 / 1.3.1 / 3.3.2).
		// M-11: a bulk approve carries the live content this row's diff was drawn against.
		return sprintf(
			'<label class="screen-reader-text" for="cb-select-%1$d">%2$s</label>' .
			'<input id="cb-select-%1$d" type="checkbox" name="edit_ids[]" value="%1$d" />' .
			'<input type="hidden" name="live[%1$d]" value="%3$s" />',
			$id,
			esc_html( $label ),
			esc_attr( self::live_hash_of( $item ) )
		);
	}

	/**
	 * Column course.
	 *
	 * @param mixed $item Item.
	 */
	public function column_course( $item ): string {
		$course = esc_html( $item['course_name'] );
		if ( $this->read_only ) {
			return $course;
		}

		// UX-08: a phone shows this cell alone, so it says which suggestion it is (hidden by CSS elsewhere).
		return $course . '<span class="dcc-row-summary">' . esc_html(
			sprintf(
				/* translators: 1: week number, 2: name of the trainer who made the suggestion. */
				__( 'Week %1$s · %2$s', 'dantian-course-cadence' ),
				(string) ( $item['week_number'] ?? '—' ),
				(string) ( $item['trainer_name'] ?? '' )
			)
		) . '</span>';
	}

	/**
	 * Column week.
	 *
	 * @param mixed $item Item.
	 */
	public function column_week( $item ): string {
		return esc_html( $item['week_number'] ?? '—' );
	}

	/**
	 * Column trainer.
	 *
	 * @param mixed $item Item.
	 */
	public function column_trainer( $item ): string {
		return esc_html( $item['trainer_name'] );
	}

	/**
	 * Column changes.
	 *
	 * @param mixed $item Item.
	 */
	public function column_changes( $item ): string {
		$current_subject   = $item['current_subject'] ?? '';
		$suggested_subject = $item['suggested_subject'] ?? '';
		$current_body      = $item['current_body'] ?? '';
		$suggested_body    = $item['suggested_body'] ?? '';

		// RF-07: show which prompt is being changed, as a student reads it. The course and the week
		// are their own columns, so the line is the prompt alone: a subject that begins "Week 5" no
		// longer follows a "Week 5" the row already states. RF-05: the stored template is rendered for
		// a list ("[student]" for the person); the diff below keeps the raw text.
		$prompt_label = sprintf(
			'<div class="dcc-diff-context">%s</div>',
			esc_html(
				sprintf(
					/* translators: %s: the prompt's subject as a student reads it, e.g. "Week 5: draping" */
					__( 'Prompt: %s', 'dantian-course-cadence' ),
					PlaceholderHelper::render_for_listing( (string) $current_subject, (int) ( $item['course_id'] ?? 0 ), (int) ( $item['week_number'] ?? 0 ) )
				)
			)
		);

		// D3-05 v (D-42): a suggestion that leaves the subject alone (the same text, or none sent)
		// says so, rather than showing a diff against an empty subject.
		$subject_unchanged = '' === (string) $suggested_subject || (string) $current_subject === (string) $suggested_subject;
		$subject_diff      = $subject_unchanged
			? '<em class="dcc-diff-unchanged">' . esc_html__( 'Subject unchanged', 'dantian-course-cadence' ) . '</em>'
			: self::compute_word_diff( $current_subject, $suggested_subject );

		$output = $prompt_label;

		// R3-09: the trainer is required to say WHY; the reviewer decides with that in front of
		// them. Trainer-authored, so escaped; absent → no empty block.
		$reason = trim( (string) ( $item['reason'] ?? '' ) );
		if ( '' !== $reason ) {
			$output .= sprintf(
				'<div class="dcc-diff-reason"><strong>%s</strong><p>%s</p></div>',
				esc_html__( 'Reason for change', 'dantian-course-cadence' ),
				nl2br( esc_html( $reason ) )
			);
		}

		$output .= sprintf(
			'<div class="dcc-diff-section"><strong>%s</strong><div class="dcc-diff-inline">%s</div></div>',
			esc_html__( 'Subject', 'dantian-course-cadence' ),
			$subject_diff
		);

		if ( $suggested_body && $current_body !== $suggested_body ) {
			$body_diff = self::compute_word_diff(
				wp_strip_all_tags( $current_body ),
				wp_strip_all_tags( $suggested_body )
			);
			$output   .= sprintf(
				'<details class="dcc-diff-details"%s><summary>%s</summary><div class="dcc-diff-inline">%s</div></details>',
				$this->read_only ? ' open' : '',
				esc_html__( 'Body changes', 'dantian-course-cadence' ),
				$body_diff
			);
		}

		// Fragments are escaped where built; this is the outermost pass at the boundary that prints the cell.
		return wp_kses( $output, OutputKses::diff() );
	}

	/**
	 * Upper bound on the word count (per side) the LCS diff will compute.
	 *
	 * W-4: the diff runs on the admin's Pending Suggestions screen but its input is
	 * trainer-authored — authenticated, not trusted. Building the LCS table is O(n x m);
	 * an unbounded pair of long submissions can exhaust memory before the admin ever
	 * views the page. Beyond this cap, fall back to a plain "content changed" notice
	 * instead of a word-level diff.
	 *
	 * @var int
	 */
	private const MAX_DIFF_WORDS = 2000;

	/**
	 * Minimum word similarity (0-1) for an inline word-level diff.
	 *
	 * Below this, most of the text changed, and an inline diff degenerates into dozens of
	 * interleaved <del>/<ins> fragments around a few shared words. A rewrite reads far better
	 * as one removed block and one added block. 0.5 = fewer than half the words survive.
	 *
	 * @var float
	 */
	private const REWRITE_SIMILARITY = 0.5;

	/**
	 * Produce an inline word-level diff as safe HTML.
	 *
	 * @param string $old    Old text.
	 * @param string $new_text New text.
	 */
	private static function compute_word_diff( string $old, string $new_text ): string {
		$old_words = preg_split( '/\b/', $old, -1, PREG_SPLIT_NO_EMPTY );
		$new_words = preg_split( '/\b/', $new_text, -1, PREG_SPLIT_NO_EMPTY );

		// preg_split() returns false on failure (e.g. a PCRE backtrack/recursion limit);
		// count( false ) is a TypeError on PHP 8, which would fatal the admin's screen.
		if ( false === $old_words || false === $new_words ) {
			return esc_html__( 'Content changed — unable to compute an inline diff.', 'dantian-course-cadence' );
		}

		$old_len = count( $old_words );
		$new_len = count( $new_words );

		// Bail before allocating the O(n x m) LCS table (see MAX_DIFF_WORDS above).
		if ( $old_len > self::MAX_DIFF_WORDS || $new_len > self::MAX_DIFF_WORDS ) {
			return esc_html__( 'Content changed — view the full text below (too long for an inline diff).', 'dantian-course-cadence' );
		}

		// Build LCS table.
		$lcs = array_fill( 0, $old_len + 1, array_fill( 0, $new_len + 1, 0 ) );
		for ( $i = 1; $i <= $old_len; $i++ ) {
			for ( $j = 1; $j <= $new_len; $j++ ) {
				if ( $old_words[ $i - 1 ] === $new_words[ $j - 1 ] ) {
					$lcs[ $i ][ $j ] = $lcs[ $i - 1 ][ $j - 1 ] + 1;
				} else {
					$lcs[ $i ][ $j ] = max( $lcs[ $i - 1 ][ $j ], $lcs[ $i ][ $j - 1 ] );
				}
			}
		}

		// Back-trace to produce diff tokens: [ type, raw text ] where type is eq | ins | del.
		$parts  = [];
		$shared = 0;
		$i      = $old_len;
		$j      = $new_len;

		while ( $i > 0 || $j > 0 ) {
			if ( $i > 0 && $j > 0 && $old_words[ $i - 1 ] === $new_words[ $j - 1 ] ) {
				array_unshift( $parts, [ 'eq', $old_words[ $i - 1 ] ] );
				if ( '' !== trim( $old_words[ $i - 1 ] ) ) {
					++$shared;
				}
				--$i;
				--$j;
			} elseif ( $j > 0 && ( 0 === $i || $lcs[ $i ][ $j - 1 ] >= $lcs[ $i - 1 ][ $j ] ) ) {
				array_unshift( $parts, [ 'ins', $new_words[ $j - 1 ] ] );
				--$j;
			} else {
				array_unshift( $parts, [ 'del', $old_words[ $i - 1 ] ] );
				--$i;
			}
		}

		// Similarity = shared non-whitespace tokens / the larger side's non-whitespace tokens.
		$old_count = count( array_filter( $old_words, static fn( string $w ): bool => '' !== trim( $w ) ) );
		$new_count = count( array_filter( $new_words, static fn( string $w ): bool => '' !== trim( $w ) ) );
		$max_count = max( $old_count, $new_count );

		if ( $max_count > 0 && ( $shared / $max_count ) < self::REWRITE_SIMILARITY ) {
			// M11: the two blocks are named in words, not by colour and line style alone.
			// A side with no text gets no label.
			return ( '' !== $old ? '<strong>' . esc_html__( 'Before', 'dantian-course-cadence' ) . '</strong>' . self::render_change( 'del', $old, true ) : '' )
				. ( '' !== $new_text ? '<strong>' . esc_html__( 'After', 'dantian-course-cadence' ) . '</strong>' . self::render_change( 'ins', $new_text, true ) : '' );
		}

		// S11-02: one marker per changed RUN, not per word. A run is the consecutive tokens of the
		// same type, so "Removed: first chapter slowly (end removed)" is announced once instead of
		// six times with whitespace tokens between.
		$runs = [];
		foreach ( $parts as [ $type, $text ] ) {
			$last = count( $runs ) - 1;
			if ( $last >= 0 && $runs[ $last ][0] === $type ) {
				$runs[ $last ][1] .= $text;
			} else {
				$runs[] = [ $type, $text ];
			}
		}

		// RF-07: show each changed stretch once, as an edit reads, not as the minimal LCS script.
		$html = '';
		foreach ( self::tidy_runs( $runs ) as [ $type, $text ] ) {
			$html .= 'eq' === $type ? esc_html( $text ) : self::render_change( $type, $text, false );
		}
		return $html;
	}

	/**
	 * Semantic cleanup of a word diff's runs, so it reads as an edit (RF-07).
	 *
	 * The LCS script is minimal but keeps every lone shared word between two changes:
	 * "draping and positioning" -> "draping, positioning and bolsters" prints
	 * "draping, positioning and ~~positioning~~ bolsters", which reads as a contradiction. The same
	 * cleanup diff-match-patch's diff_cleanupSemantic and `git diff --word-diff` apply:
	 *
	 *  1. each change region (consecutive non-equal runs) becomes one removed run then one added run;
	 *  2. an unchanged run between two regions is folded into both sides of the change when it is
	 *     only whitespace or punctuation, or no longer than the shorter neighbouring change;
	 *  3. repeat until no gap folds (a fold grows its region, which can make the next gap trivial).
	 *
	 * Equal runs at the ends are never folded. The text is untouched: removed + equal text still
	 * rebuilds the old string, and added + equal text the new one.
	 *
	 * @param array<int, array{0: string, 1: string}> $runs [ type (eq|ins|del), raw text ] runs, same-type neighbours already merged.
	 * @return array<int, array{0: string, 1: string}> Runs in the same shape: eq, then per change a del and an ins.
	 */
	private static function tidy_runs( array $runs ): array {
		// Step 1: group the runs into unchanged text and change regions (removed text, added text).
		$regions = [];
		foreach ( $runs as [ $type, $text ] ) {
			if ( 'eq' === $type ) {
				$regions[] = [ 'eq', $text, '' ];
				continue;
			}
			$last = count( $regions ) - 1;
			if ( $last < 0 || 'chg' !== $regions[ $last ][0] ) {
				$regions[] = [ 'chg', '', '' ];
				++$last;
			}
			$regions[ $last ][ 'del' === $type ? 1 : 2 ] .= $text;
		}

		// Steps 2 and 3. Regions alternate eq / chg, so an interior eq always has a chg on each side.
		$folded = true;
		while ( $folded ) {
			$folded = false;
			for ( $k = 1, $n = count( $regions ) - 1; $k < $n; $k++ ) {
				if ( 'eq' !== $regions[ $k ][0] ) {
					continue;
				}
				$gap       = $regions[ $k ][1];
				$before    = $regions[ $k - 1 ];
				$after     = $regions[ $k + 1 ];
				$weight    = static fn( string $text ): int => mb_strlen( (string) preg_replace( '/\s+/u', '', $text ) );
				$neighbour = min( max( $weight( $before[1] ), $weight( $before[2] ) ), max( $weight( $after[1] ), $weight( $after[2] ) ) );
				$trivial   = '' === preg_replace( '/[\s\p{P}]+/u', '', $gap );
				if ( ! $trivial && $weight( $gap ) > $neighbour ) {
					continue;
				}
				array_splice(
					$regions,
					$k - 1,
					3,
					[ [ 'chg', $before[1] . $gap . $after[1], $before[2] . $gap . $after[2] ] ]
				);
				$folded = true;
				break;
			}
		}

		$tidy = [];
		foreach ( $regions as $region ) {
			if ( 'eq' === $region[0] ) {
				$tidy[] = [ 'eq', $region[1] ];
				continue;
			}
			if ( '' !== $region[1] ) {
				$tidy[] = [ 'del', $region[1] ];
			}
			if ( '' !== $region[2] ) {
				$tidy[] = [ 'ins', $region[2] ];
			}
		}
		return $tidy;
	}

	/**
	 * Render one changed run as a <del> / <ins> a screen reader announces.
	 *
	 * The <ins>/<del> elements and their colour/strikethrough only mark a change visually, and
	 * assistive technology usually reads old and new text together as one sentence. Screen-reader-
	 * only text opens and closes each run. An empty run renders nothing: there is nothing to
	 * announce.
	 *
	 * @param string $type  'del' (removed) or 'ins' (added).
	 * @param string $text  Raw run text (escaped here).
	 * @param bool   $block True for a whole-text rewrite block.
	 */
	private static function render_change( string $type, string $text, bool $block ): string {
		if ( '' === $text ) {
			return '';
		}

		if ( 'del' === $type ) {
			$class = 'dcc-diff-removed';
			$open  = __( 'Removed:', 'dantian-course-cadence' );
			$close = __( '(end removed)', 'dantian-course-cadence' );
		} else {
			$class = 'dcc-diff-added';
			$open  = __( 'Added:', 'dantian-course-cadence' );
			$close = __( '(end added)', 'dantian-course-cadence' );
		}

		return sprintf(
			'<%1$s class="%2$s"><span class="screen-reader-text">%3$s </span>%4$s<span class="screen-reader-text"> %5$s</span></%1$s>',
			$type,
			$block ? $class . ' dcc-diff-block' : $class,
			esc_html( $open ),
			esc_html( $text ),
			esc_html( $close )
		);
	}

	/**
	 * Column date.
	 *
	 * @param mixed $item Item.
	 */
	public function column_date( $item ): string {
		// D-20: created_at is UTC — show it in the site timezone.
		$formatted = DateHelper::format_utc_for_display( $item['created_at'] ?? '' );
		return esc_html( '' !== $formatted ? $formatted : '—' );
	}

	/**
	 * Column actions.
	 *
	 * @param mixed $item Item.
	 */
	public function column_actions( $item ): string {
		if ( $this->read_only && '' !== (string) ( $item['lock_reason'] ?? '' ) ) {
			return sprintf( '<p class="dcc-edit-locked-reason">%s</p>', esc_html( (string) $item['lock_reason'] ) );
		}

		// M-11: the approve link names the live content its diff was drawn against, so an approval
		// is refused rather than reverting a change made after this page loaded.
		$approve_url = wp_nonce_url(
			add_query_arg(
				'live',
				self::live_hash_of( $item ),
				admin_url( 'admin.php?page=dantian-course-cadence-pending&action=approve&edit_id=' . $item['id'] )
			),
			'dhcc_pending_approve_' . $item['id']
		);
		$reject_url  = wp_nonce_url(
			admin_url( 'admin.php?page=dantian-course-cadence-pending&action=reject&edit_id=' . $item['id'] ),
			'dhcc_pending_reject_' . $item['id']
		);

		// UXR-F10: when another pending suggestion also targets this prompt, approving
		// this one changes the live text the others were written against. Warn here, beside
		// Approve, so the operator sees it BEFORE the click, not after. Approving touches only
		// this row (owner, 2026-09-03: warn, never auto-close): the others stay pending and are
		// then shown against the new text, so the copy says exactly that (R2-09).
		$competing = (int) ( $item['competing'] ?? 0 );
		$warning   = '';
		if ( $competing > 0 ) {
			$warning = sprintf(
				'<p class="dcc-competing-warning">%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: number of other pending suggestions targeting the same prompt. */
						_n(
							'%d other pending suggestion targets this prompt. It stays pending after you approve this one, and is then shown against the new text.',
							'%d other pending suggestions target this prompt. They stay pending after you approve this one, and are then shown against the new text.',
							$competing,
							'dantian-course-cadence'
						),
						$competing
					)
				)
			);
		}

		if ( $this->read_only ) {
			return '' !== $warning ? $warning : '—';
		}

		/*
		 * Row `Approve` is `button-small`, NOT `button-primary` (UX-3, 2026-08-26).
		 * Every other admin screen in this plugin carries at most ONE filled action
		 * — Workspace 1, Email Delivery 1, Settings 1, Overview 1, Classes 0 — and a
		 * 20-row queue rendered 20 filled buttons, so the page-level bulk action sat
		 * visually subordinate to approving one row at a time. Approve stays first
		 * and keeps `button-small` weight, which is still the stronger affordance in
		 * the pair; it simply no longer competes with itself 20 times over.
		 */
		// S11-03: every row ends in the same two verbs, so a screen-reader link list is twenty
		// identical "Approve"/"Reject" pairs. Keep the visible verb first (WCAG 2.5.3) and append
		// which suggestion it acts on as screen-reader-only text, the way core names row actions.
		$course = (string) ( $item['course_name'] ?? '' );
		if ( '' === $course ) {
			$course = CourseHelper::labels()['unknown_item'];
		}
		$row_context = esc_html(
			sprintf(
				/* translators: 1: course name, 2: week label such as "Week 4". Follows the action verb ("Approve" / "Reject") in a screen-reader-only phrase. */
				__( 'suggestion for %1$s, %2$s', 'dantian-course-cadence' ),
				$course,
				sprintf(
					/* translators: %d: week number */
					__( 'Week %d', 'dantian-course-cadence' ),
					(int) ( $item['week_number'] ?? 0 )
				)
			)
		);

		$reject_link = sprintf(
			'<a href="%1$s" class="button button-small" data-dcc-confirm="%2$s" data-dcc-confirm-button="%6$s" data-dcc-confirm-note="%5$s">%3$s<span class="screen-reader-text"> %4$s</span></a>',
			esc_url( $reject_url ),
			esc_attr__( 'Reject this suggestion?', 'dantian-course-cadence' ),
			esc_html__( 'Reject', 'dantian-course-cadence' ),
			$row_context,
			esc_attr( PendingSuggestionsPage::note_label() ),
			esc_attr__( 'Reject', 'dantian-course-cadence' )
		);

		// L-7: the week was delivered (or passed) while this waited for review, so it can no longer
		// be applied. Say so instead of offering an Approve the server would refuse.
		$lock_reason = (string) ( $item['lock_reason'] ?? '' );
		if ( '' !== $lock_reason ) {
			return sprintf(
				'<p class="dcc-edit-locked-reason">%1$s %2$s</p>%3$s',
				esc_html( $lock_reason ),
				esc_html__( 'Reject it (the trainer is notified) or edit the prompt directly.', 'dantian-course-cadence' ),
				$reject_link
			);
		}

		return $warning . sprintf(
			'<a href="%1$s" class="button button-small" data-dcc-confirm="%2$s">%3$s<span class="screen-reader-text"> %4$s</span></a> %5$s',
			esc_url( $approve_url ),
			esc_attr__( 'Apply this suggestion to the live guidance students receive?', 'dantian-course-cadence' ),
			esc_html__( 'Approve', 'dantian-course-cadence' ),
			$row_context,
			$reject_link
		);
	}

	/**
	 * The live-content hash of a row, as its diff shows it (M-11).
	 *
	 * @param mixed $item Item.
	 * @return string
	 */
	private static function live_hash_of( $item ): string {
		return PromptEditService::live_content_hash( (string) ( $item['current_subject'] ?? '' ), (string) ( $item['current_body'] ?? '' ) );
	}

	/**
	 * Column default.
	 *
	 * @param mixed $item Item.
	 * @param mixed $column_name Column name.
	 */
	protected function column_default( $item, $column_name ): string {
		return '';
	}
}

// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound -- closes the file-scoped disable opened above; the two structures it covers both end here.
