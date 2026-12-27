<?php
/**
 * Native Classes Admin Page
 *
 * Renders a CRUD interface for dthub_classes / dthub_class_members.
 * Registered ONLY when:
 *   1. The active LMS provider is Native (no Tutor/Lifter installed).
 *   2. Dantian Training Hub is NOT active (TH owns the UI when present).
 *
 * When Training Hub is co-installed, its own Classes admin page takes
 * precedence and this page is hidden. A notice on the TLG Settings page
 * points admins to TH's interface.
 *
 * Progressive enhancement: core CRUD is PHP-rendered. Future iteration
 * can layer a React inline-edit UX over the same REST endpoints.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Native;

use DantianCourseCadence\AdminPageHelpers;
use DantianCourseCadence\AssetHelper;
use DantianCourseCadence\EnrollmentService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AdminPageHelpers.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/EnrollmentService.php';

/**
 * Admin CRUD page for Native provider classes and members.
 */
final class NativeClassesAdminPage {

	/**
	 * Admin page hook suffix, captured at registration for scoped asset enqueue.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * FR-2: set by handle_save_class() when a create submission matches an
	 * existing active class's label and the admin has not yet confirmed they
	 * want to create it anyway. render_form() reads this — within the same
	 * request, before any redirect — to re-show the Add Class form with the
	 * submitted values preserved, a warning notice, and a confirm checkbox.
	 *
	 * @var array{label:string,data:array<string,mixed>}|null
	 */
	private ?array $duplicate_warning = null;

	/**
	 * S-04: a refused save, kept for render_form() in the same request so nothing typed is lost.
	 *
	 * @var array{message:string,data:array<string,mixed>}|null
	 */
	private ?array $form_error = null;

	/**
	 * Check whether this page should be shown.
	 *
	 * Conditions (per plan § 4.3):
	 *  - Active provider is 'native'
	 *  - Training Hub plugin is NOT active
	 */
	public static function should_register(): bool {
		return NativeClassRepository::is_managed_here();
	}

	/**
	 * Query args WordPress removes from the address bar after the page loads.
	 *
	 * @param string[] $args Removable args.
	 * @return string[]
	 */
	public static function removable_query_args( $args ): array {
		return array_merge(
			is_array( $args ) ? $args : [],
			[
				'dhcc_member_added',
				'dhcc_member_existing',
				'dhcc_member_removed',
				'dhcc_member_error',
				'dhcc_saved',
				'dhcc_created_archived',
				'dhcc_deleted',
				'dhcc_status_changed',
				'dhcc_class_id',
				'dhcc_same_name',
				'dhcc_class_error',
			]
		);
	}

	/**
	 * Register admin menu hook when conditions are met.
	 */
	public function register(): void {
		if ( ! self::should_register() ) {
			return;
		}
		add_action( 'admin_menu', [ $this, 'add_submenu' ] );
		// D3-03 (D-43): the "N members added" notice shows once; WordPress drops the arg from the
		// address bar after load, so a reload does not show it again.
		add_filter( 'removable_query_args', [ self::class, 'removable_query_args' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	/**
	 * Add the Classes submenu and attach the POST handler.
	 */
	public function add_submenu(): void {
		$hook = add_submenu_page(
			'dantian-course-cadence',
			__( 'Classes', 'dantian-course-cadence' ),
			__( 'Classes', 'dantian-course-cadence' ),
			'manage_options',
			'dantian-course-cadence-classes',
			[ $this, 'render_page' ]
		);

		// Process POST actions on load-{hook}, which fires BEFORE admin-header.php.
		// sends any HTML output — allowing wp_safe_redirect() to send the Location.
		// header. render_page() is only ever reached on GET requests.
		if ( $hook ) {
			$this->hook_suffix = $hook;
			add_action( "load-{$hook}", [ $this, 'handle_post_actions' ] );
		}
	}

	/**
	 * Enqueue the plugin stylesheet and the confirm-dialog module on every Classes
	 * view, and the typeahead member-picker on the Manage Members view only.
	 *
	 * Scoped to this page hook; the picker script is further limited to the
	 * `members` sub-action. Delivered as native Script Modules (defer
	 * automatically); the picker reads its config from data-attributes on its
	 * container, the confirm module takes its dialog labels from a data island.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( $hook !== $this->hook_suffix ) {
			return;
		}
		$style_debug = 'build/admin.css';
		$style_path  = ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( DHCC_PLUGIN_DIR . '/' . $style_debug ) )
			? $style_debug
			: 'build/admin.min.css';
		wp_enqueue_style(
			'dhcc-admin-style',
			plugins_url( $style_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $style_path )
		);

		// Every view can ask before a destructive action (list: Delete permanently; members:
		// Remove), so the confirm module is not scoped to a view like the member picker is.
		$confirm_path = 'build/admin-confirm.js';
		wp_register_script_module(
			'dhcc-admin-confirm',
			plugins_url( $confirm_path, DHCC_PLUGIN_FILE ),
			[],
			AssetHelper::version( $confirm_path )
		);
		add_filter( 'script_module_data_dhcc-admin-confirm', [ $this, 'admin_confirm_module_data' ] );
		wp_enqueue_script_module( 'dhcc-admin-confirm' );

		$action = isset( $_GET['dhcc_action'] ) ? sanitize_key( wp_unslash( $_GET['dhcc_action'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch; no state change.
		if ( 'members' !== $action ) {
			return;
		}

		$js_path = 'build/class-member-picker.js';
		if ( file_exists( DHCC_PLUGIN_DIR . '/' . $js_path ) ) {
			wp_register_script_module(
				'dhcc-class-member-picker',
				plugins_url( $js_path, DHCC_PLUGIN_FILE ),
				[],
				AssetHelper::version( $js_path )
			);
			wp_enqueue_script_module( 'dhcc-class-member-picker' );
		}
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
	 * Route GET requests to the correct sub-view.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$action   = isset( $_GET['dhcc_action'] ) ? sanitize_key( wp_unslash( $_GET['dhcc_action'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route switch.
		$class_id = isset( $_GET['class_id'] ) ? absint( wp_unslash( $_GET['class_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route parameter.

		if ( 'add' === $action || ( 'edit' === $action && $class_id ) ) {
			$this->render_form( 'edit' === $action ? $class_id : 0 );
			return;
		}

		if ( 'members' === $action && $class_id ) {
			$this->render_members( $class_id );
			return;
		}

		$this->render_list();
	}

	/**
	 * Dispatch POST actions after nonce and capability verification.
	 */
	public function handle_post_actions(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $method ) {
			return;
		}

		if ( ! isset( $_POST['dhcc_classes_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dhcc_classes_nonce'] ) ), 'dhcc_classes_action' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$post_action = isset( $_POST['dhcc_post_action'] ) ? sanitize_key( wp_unslash( $_POST['dhcc_post_action'] ) ) : '';

		if ( 'save_class' === $post_action ) {
			$this->handle_save_class();
		} elseif ( 'delete_class' === $post_action ) {
			$this->handle_delete_class();
		} elseif ( 'archive_class' === $post_action ) {
			$this->handle_set_class_status( NativeClassRepository::STATUS_ARCHIVED );
		} elseif ( 'restore_class' === $post_action ) {
			$this->handle_set_class_status( NativeClassRepository::STATUS_ACTIVE );
		} elseif ( 'add_member' === $post_action ) {
			$this->handle_add_member();
		} elseif ( 'remove_member' === $post_action ) {
			$this->handle_remove_member();
		}
	}

	/**
	 * Create or update a class from POST data.
	 */
	private function handle_save_class(): void {
		// Re-verify in-function (the dispatcher already checked; wp_verify_nonce is pure, so the repeat is free).
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dhcc_classes_nonce'] ?? '' ) ), 'dhcc_classes_action' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$class_id            = isset( $_POST['class_id'] ) ? absint( wp_unslash( $_POST['class_id'] ) ) : 0;
		$confirmed_duplicate = isset( $_POST['dhcc_confirm_duplicate'] );
		$data                = [
			'label'      => isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '',
			'short_code' => isset( $_POST['short_code'] ) ? sanitize_text_field( wp_unslash( $_POST['short_code'] ) ) : '',
			'year_label' => isset( $_POST['year_label'] ) ? sanitize_text_field( wp_unslash( $_POST['year_label'] ) ) : '',
			'status'     => isset( $_POST['status'] ) ? NativeClassRepository::normalise_status( sanitize_key( wp_unslash( $_POST['status'] ) ) ) : NativeClassRepository::STATUS_ACTIVE,
			'notes'      => isset( $_POST['notes'] ) && is_string( $_POST['notes'] ) ? wp_kses_post( wp_unslash( $_POST['notes'] ) ) : '',
		];

		$existing = $class_id > 0 ? NativeClassRepository::find( $class_id ) : null;
		if ( $class_id > 0 && null === $existing ) {
			wp_safe_redirect( self::class_error_url( 'dhcc_class_not_found' ) );
			exit;
		}

		// FR-2 / DS-03: warn — don't block — when this save would give two active
		// classes one label: a new class, a rename, or an archived class made active.
		// A class that already shares its label is not asked about again on every save.
		// Re-render the form (below, via render_form()) with the submission preserved
		// instead of redirecting, so the admin can review and either change the label
		// or tick the confirm checkbox to go ahead.
		$would_collide = null === $existing || NativeClassRepository::would_share_label( $existing, $data );
		if ( $would_collide && ! $confirmed_duplicate && '' !== $data['label']
			&& null !== NativeClassRepository::find_by_label( $data['label'], $class_id )
		) {
			$this->duplicate_warning = [
				'label' => $data['label'],
				'data'  => $data,
			];
			return;
		}

		$service = new NativeClassService();
		if ( $class_id > 0 ) {
			$result = $service->update( $class_id, $data );
		} else {
			$result = $service->create( $data );
		}

		if ( is_wp_error( $result ) ) {
			$message = self::class_error_message( (string) $result->get_error_code() );
			if ( 'dhcc_class_not_found' === $result->get_error_code() || '' === $message ) {
				wp_safe_redirect( self::class_error_url( $result->get_error_code() ) );
				exit;
			}
			$this->form_error = [
				'message' => $message,
				'data'    => $data,
			];
			return;
		}

		if ( $class_id > 0 ) {
			// Edit — return to the class list so the admin can keep managing classes.
			wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_saved=1' ) );
		} elseif ( is_int( $result ) && $result > 0 && NativeClassRepository::STATUS_ARCHIVED === $data['status'] ) {
			// S-07: the workspace lists active classes only, so sending the admin there would put
			// them on a different class. The Archived view shows the one just created.
			wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-classes&status=archived&dhcc_created_archived=1' ) );
		} elseif ( is_int( $result ) && $result > 0 ) {
			// New class — redirect to the Timeline workspace so the admin's next step
			// (create a timeline) is immediately in front of them. Must target the
			// -workspace submenu slug: that is the page AdminService::render_admin_page()
			// is bound to and where the dhcc_class_created success notice is rendered;
			// the top-level slug now renders the Overview landing (W4 landing swap)
			// and never shows this notice.
			// Carry the new class id so the success notice can deep-link straight to its
			// Manage Members screen (M2 polish). Also carry it as dhcc_course_id so the
			// Timeline workspace (TimelineExplorer.js) preselects the new course — under
			// the Native provider a class *is* a course (dthub_classes.id is the course
			// ref; see NativeProvider::get_courses()/course_exists()), so the same id is
			// correct under both param names. Two params, two different consumers (F-1).
			wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-workspace&dhcc_class_created=1&dhcc_new_class_id=' . (int) $result . '&dhcc_course_id=' . (int) $result ) );
		} else {
			wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_saved=1' ) );
		}
		exit;
	}

	/**
	 * Permanently delete a class and everything that belongs to it, without logging.
	 *
	 * Kept for callers of the admin page; the cascade lives in
	 * NativeClassService::delete_class_and_content().
	 *
	 * @param int $class_id Class row ID.
	 * @return array{members:int,timelines:int,prompts:int,failed:bool} Counts of what was removed.
	 */
	public static function delete_class_and_content( int $class_id ): array {
		return NativeClassService::delete_class_and_content( $class_id );
	}

	/**
	 * Permanently delete a class (and its members, timelines and prompts) from POST data.
	 */
	private function handle_delete_class(): void {
		// Re-verify in-function (the dispatcher already checked; wp_verify_nonce is pure, so the repeat is free).
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dhcc_classes_nonce'] ?? '' ) ), 'dhcc_classes_action' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$class_id = isset( $_POST['class_id'] ) ? absint( wp_unslash( $_POST['class_id'] ) ) : 0;
		if ( ! $class_id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-classes' ) );
			exit;
		}

		// Archive first, like Trash: an active class cannot be permanently deleted.
		$class = NativeClassRepository::find( $class_id );
		if ( null === $class ) {
			wp_safe_redirect( self::class_error_url( 'dhcc_class_not_found', 'archived' ) );
			exit;
		}
		if ( NativeClassRepository::STATUS_ARCHIVED !== NativeClassRepository::normalise_status( (string) $class['status'] ) ) {
			wp_safe_redirect( self::class_error_url( 'archive_first' ) );
			exit;
		}

		$removed = ( new NativeClassService() )->delete( $class_id );
		if ( is_wp_error( $removed ) ) {
			wp_safe_redirect( self::class_error_url( $removed->get_error_code(), 'archived' ) );
			exit;
		}
		if ( $removed['failed'] ) {
			wp_safe_redirect( self::class_error_url( 'timeline_delete_failed', 'archived' ) );
			exit;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-classes&status=archived&dhcc_deleted=1' ) );
		exit;
	}

	/**
	 * Archive or restore a class from POST data (reversible lifecycle change).
	 *
	 * @param string $status NativeClassRepository::STATUS_ARCHIVED or STATUS_ACTIVE.
	 */
	private function handle_set_class_status( string $status ): void {
		// Re-verify in-function (the dispatcher already checked; wp_verify_nonce is pure, so the repeat is free).
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dhcc_classes_nonce'] ?? '' ) ), 'dhcc_classes_action' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$class_id = isset( $_POST['class_id'] ) ? absint( wp_unslash( $_POST['class_id'] ) ) : 0;
		$archive  = NativeClassRepository::STATUS_ARCHIVED === $status;
		if ( $class_id && ( new NativeClassService() )->set_status( $class_id, $status ) ) {
			// An archive carries the class id so the notice can name the class and offer Undo. A restore
			// carries it only when another active class already has the name (DS-03).
			$class = NativeClassRepository::find( $class_id );
			$taken = ! $archive && null !== $class && null !== NativeClassRepository::find_by_label( (string) $class['label'], $class_id );
			wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_status_changed=' . ( $archive ? 'archived&dhcc_class_id=' . $class_id : 'restored' . ( $taken ? '&dhcc_same_name=' . $class_id : '' ) ) ) );
			exit;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-classes' ) );
		exit;
	}

	/**
	 * Add one or more members to a class from POST data.
	 *
	 * Accepts a bulk `student_ids[]` array (the typeahead picker) or a single
	 * `student_id` (the no-JS numeric fallback). Each valid user is added with
	 * the chosen role; add_member() is idempotent so re-adding is a no-op.
	 */
	private function handle_add_member(): void {
		// Re-verify in-function (the dispatcher already checked; wp_verify_nonce is pure, so the repeat is free).
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dhcc_classes_nonce'] ?? '' ) ), 'dhcc_classes_action' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$class_id = isset( $_POST['class_id'] ) ? absint( wp_unslash( $_POST['class_id'] ) ) : 0;
		$role     = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : 'student';

		$ids = [];
		if ( isset( $_POST['student_ids'] ) && is_array( $_POST['student_ids'] ) ) {
			$ids = array_map( 'absint', wp_unslash( $_POST['student_ids'] ) );
		} elseif ( isset( $_POST['student_id'] ) ) {
			$ids = [ absint( wp_unslash( $_POST['student_id'] ) ) ];
		}

		$ids      = array_values( array_unique( array_filter( $ids ) ) );
		$base_url = admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=members&class_id=' . $class_id );

		if ( ! $class_id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=dantian-course-cadence-classes' ) );
			exit;
		}

		if ( ! in_array( $role, [ 'student', 'instructor' ], true ) ) {
			wp_safe_redirect( add_query_arg( 'dhcc_member_error', 'invalid_role', $base_url ) );
			exit;
		}

		if ( empty( $ids ) ) {
			wp_safe_redirect( add_query_arg( 'dhcc_member_error', 'invalid_id', $base_url ) );
			exit;
		}

		// PERF-16: prime every picked user (rows and meta, two queries) so add_member()'s
		// per-student existence and site-membership checks read the cache.
		cache_users( $ids );

		$service  = new NativeClassService();
		$added    = 0;
		$existing = 0;
		foreach ( $ids as $student_id ) {
			$result = $service->add_member( $class_id, $student_id, $role );
			if ( is_wp_error( $result ) && 'dhcc_class_not_found' === $result->get_error_code() ) {
				wp_safe_redirect( self::class_error_url( $result->get_error_code() ) );
				exit;
			}
			if ( is_wp_error( $result ) ) {
				continue;
			}
			// 0 is a success that changed nothing: the person already has this role here (S-01).
			if ( 0 === $result ) {
				++$existing;
			} else {
				++$added;
			}
		}

		// Write the students' catch-up queue once for the whole add, now rather than at shutdown.
		EnrollmentService::flush_enrolment_buffer();

		if ( 0 === $added && 0 === $existing ) {
			wp_safe_redirect( add_query_arg( 'dhcc_member_error', 'user_not_found', $base_url ) );
			exit;
		}

		wp_safe_redirect(
			add_query_arg(
				array_filter(
					[
						'dhcc_member_added'    => $added,
						'dhcc_member_existing' => $existing,
					]
				),
				$base_url
			)
		);
		exit;
	}

	/**
	 * Remove a member from a class using POST data.
	 */
	private function handle_remove_member(): void {
		// Re-verify in-function (the dispatcher already checked; wp_verify_nonce is pure, so the repeat is free).
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dhcc_classes_nonce'] ?? '' ) ), 'dhcc_classes_action' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'dantian-course-cadence' ), '', [ 'response' => 403 ] );
		}

		$class_id   = isset( $_POST['class_id'] ) ? absint( wp_unslash( $_POST['class_id'] ) ) : 0;
		$student_id = isset( $_POST['student_id'] ) ? absint( wp_unslash( $_POST['student_id'] ) ) : 0;
		$role       = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : null;
		$url        = admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=members&class_id=' . $class_id );
		if ( null !== $role && ! in_array( $role, [ 'student', 'instructor' ], true ) ) {
			$url = add_query_arg( 'dhcc_member_error', 'invalid_role', $url );
		} elseif ( $class_id && $student_id ) {
			$removed = ( new NativeClassService() )->remove_member( $class_id, $student_id, $role );
			if ( $removed ) {
				$url = add_query_arg( 'dhcc_member_removed', '1', $url );
			} else {
				$url = add_query_arg( 'dhcc_member_error', 0 === $removed ? 'not_a_member' : 'remove_failed', $url );
			}
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * The nonce field for a form that repeats once per row.
	 *
	 * wp_nonce_field() always prints id="dhcc_classes_nonce", so one per row would repeat the id on
	 * the page (an invalid document that confuses assistive technology). The handlers read the
	 * field by name, so a row form carries it without the id; the single forms keep wp_nonce_field().
	 *
	 * @return string Hidden input markup, escaped.
	 */
	public static function row_nonce_input(): string {
		return '<input type="hidden" name="dhcc_classes_nonce" value="' . esc_attr( wp_create_nonce( 'dhcc_classes_action' ) ) . '">';
	}

	/**
	 * The workspace deep link for a class: its timeline and prompts.
	 *
	 * A native class is its own course, so the workspace's course deep link takes the class id.
	 * This is the one owner of that URL, shared by the list row action and the members screen.
	 *
	 * @param int $class_id Class row ID.
	 * @return string Admin URL, unescaped (escape at output).
	 */
	public static function timeline_url( int $class_id ): string {
		return admin_url( 'admin.php?page=dantian-course-cadence-workspace&dhcc_course_id=' . $class_id );
	}

	/**
	 * The Classes list URL that reports a failed action by its error code.
	 *
	 * Only a short code travels in the URL (never message text), so a crafted link cannot put
	 * its own sentence in an admin notice: render_list() maps the code to the plugin's own text.
	 *
	 * @param string $code   Error code (a WP_Error code or one of the codes in class_error_message()).
	 * @param string $status Optional list view to return to (e.g. 'archived').
	 * @return string
	 */
	private static function class_error_url( string $code, string $status = '' ): string {
		$url = admin_url( 'admin.php?page=dantian-course-cadence-classes' );
		if ( '' !== $status ) {
			$url = add_query_arg( 'status', $status, $url );
		}
		return add_query_arg( 'dhcc_class_error', sanitize_key( $code ), $url );
	}

	/**
	 * The translated sentence for a Classes error code.
	 *
	 * @param string $code Error code from the dhcc_class_error query argument.
	 * @return string The message, or '' for a code this screen does not know.
	 */
	private static function class_error_message( string $code ): string {
		switch ( $code ) {
			case 'dhcc_class_label_required':
				return __( 'Class label is required.', 'dantian-course-cadence' );
			case 'dhcc_class_label_too_long':
				return sprintf(
					/* translators: %d: the longest class label, in characters. */
					__( 'The class label can be at most %d characters.', 'dantian-course-cadence' ),
					NativeClassRepository::LABEL_MAX_LENGTH
				);
			case 'dhcc_schema_incompatible':
				return __( 'The shared class schema appears incompatible. Class writes are paused to prevent data corruption.', 'dantian-course-cadence' );
			case 'dhcc_class_insert_failed':
				return __( 'Could not create class.', 'dantian-course-cadence' );
			case 'dhcc_class_update_failed':
				return __( 'Could not save class.', 'dantian-course-cadence' );
			case 'dhcc_class_not_found':
				return __( 'Class not found.', 'dantian-course-cadence' );
			case 'archive_first':
				return __( 'Archive this class before deleting it permanently.', 'dantian-course-cadence' );
			case 'timeline_delete_failed':
				return __( 'The class timeline could not be fully deleted, so the class was kept. Please try again.', 'dantian-course-cadence' );
			default:
				return '';
		}
	}

	/**
	 * Where each listed class stands on its timeline: running, upcoming, ended or none.
	 *
	 * Batched: the active and upcoming lookups are one query each for the whole list, never one
	 * per row. Running wins over upcoming, and upcoming over ended.
	 *
	 * @param \DantianCourseCadence\TimelineService $timeline_service Timeline service.
	 * @param int[]                                 $class_ids        Listed class IDs.
	 * @param array<int,int>                        $timeline_counts  Timeline count per class ID (absent: none).
	 * @return array<int,string> Map of class ID => 'running' | 'upcoming' | 'ended' | 'none'.
	 */
	private static function timeline_states( \DantianCourseCadence\TimelineService $timeline_service, array $class_ids, array $timeline_counts ): array {
		$with_timelines = array_keys( array_filter( $timeline_counts ) );
		$active         = $timeline_service->get_active_timelines_for_courses( $with_timelines );
		$upcoming       = $timeline_service->get_upcoming_timelines_for_courses( array_values( array_diff( $with_timelines, array_keys( $active ) ) ) );

		$states = [];
		foreach ( $class_ids as $class_id ) {
			if ( isset( $active[ $class_id ] ) ) {
				$states[ $class_id ] = 'running';
			} elseif ( isset( $upcoming[ $class_id ] ) ) {
				$states[ $class_id ] = 'upcoming';
			} elseif ( ! empty( $timeline_counts[ $class_id ] ) ) {
				$states[ $class_id ] = 'ended';
			} else {
				$states[ $class_id ] = 'none';
			}
		}
		return $states;
	}

	/**
	 * A class label in curly quotes, the form screen readers hear after an action verb.
	 *
	 * @param string $label Class label.
	 * @return string
	 */
	private static function quoted_class_label( string $label ): string {
		return sprintf(
			/* translators: %s: class label, quoted */
			__( '“%s”', 'dantian-course-cadence' ),
			$label
		);
	}

	/**
	 * The class the "Class archived" notice can offer Undo for, or null for the plain notice.
	 *
	 * The id arrives in the query string, so it is only a pointer: the class must exist and be
	 * archived now (a stale or hand-edited link never offers an Undo that does nothing).
	 *
	 * @return array<string,mixed>|null Class row, or null when the id is absent, unknown or not archived.
	 */
	private function archived_class_for_undo(): ?array {
		$class_id = isset( $_GET['dhcc_class_id'] ) ? absint( wp_unslash( $_GET['dhcc_class_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST; the Undo itself is a nonce'd POST.
		$class    = NativeClassRepository::find( $class_id );
		if ( null === $class || NativeClassRepository::STATUS_ARCHIVED !== NativeClassRepository::normalise_status( (string) $class['status'] ) ) {
			return null;
		}
		return $class;
	}

	/**
	 * The name another active class shares with the class just restored, or '' (DS-03).
	 *
	 * @return string
	 */
	private function restored_label_taken(): string {
		$class_id = isset( $_GET['dhcc_same_name'] ) ? absint( wp_unslash( $_GET['dhcc_same_name'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST.
		$class    = NativeClassRepository::find( $class_id );
		return null !== $class && null !== NativeClassRepository::find_by_label( (string) $class['label'], $class_id ) ? (string) $class['label'] : '';
	}

	/**
	 * Render the page for a link to a class that no longer exists (S-14).
	 *
	 * The admin header is already out, so this is a notice with the way back, not wp_die().
	 */
	private function render_class_not_found(): void {
		$back_url = admin_url( 'admin.php?page=dantian-course-cadence-classes' );
		?>
		<div class="wrap dcc-settings-page">
			<a class="dcc-skip-link dcc-sr-only-focusable" href="#dcc-main-content"><?php esc_html_e( 'Skip to main content', 'dantian-course-cadence' ); ?></a>
			<?php AdminPageHelpers::render_breadcrumb( __( 'Classes', 'dantian-course-cadence' ) ); ?>
			<h1 id="dcc-main-content" tabindex="-1"><?php esc_html_e( 'Classes', 'dantian-course-cadence' ); ?></h1>
			<div class="notice notice-error"><p><?php esc_html_e( 'Class not found. It may have been deleted.', 'dantian-course-cadence' ); ?></p></div>
			<p><a href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Back to Classes', 'dantian-course-cadence' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Render the classes list table.
	 */
	private function render_list(): void {
		global $wpdb;
		$view = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'active'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$view = in_array( $view, [ 'active', 'archived', 'all' ], true ) ? $view : 'active';

		$classes     = NativeClassRepository::find_all( $view );
		$view_counts = NativeClassRepository::count_by_status();
		$base_url    = admin_url( 'admin.php?page=dantian-course-cadence-classes' );
		$views       = [
			'active'   => __( 'Active', 'dantian-course-cadence' ),
			'archived' => __( 'Archived', 'dantian-course-cadence' ),
			'all'      => __( 'All', 'dantian-course-cadence' ),
		];

		// Count members per class.
		$class_ids = array_column( $classes, 'id' );
		$counts    = [];
		if ( ! empty( $class_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $class_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table bound via %i; IN list via %d placeholders from absint-sanitised integer class_ids; caching irrelevant for list-display count.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT class_id, COUNT(*) AS cnt FROM %i WHERE class_id IN ({$placeholders}) GROUP BY class_id",
					SharedClassSchema::members_table(),
					...$class_ids
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			foreach ( $rows as $row ) {
				$counts[ (int) $row['class_id'] ] = (int) $row['cnt'];
			}
		}

		// One grouped count over every listed class feeds the archived rows' delete confirm and
		// the Timeline column (a class with no timeline is absent from the map).
		$timeline_service = new \DantianCourseCadence\TimelineService();
		$timeline_counts  = $timeline_service->count_by_courses( array_map( 'intval', $class_ids ) );
		$timeline_states  = self::timeline_states( $timeline_service, array_map( 'intval', $class_ids ), $timeline_counts );

		$add_url        = admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=add' );
		$saved          = isset( $_GET['dhcc_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST
		$created_arch   = isset( $_GET['dhcc_created_archived'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST
		$deleted        = isset( $_GET['dhcc_deleted'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST
		$status_changed = isset( $_GET['dhcc_status_changed'] ) ? sanitize_key( wp_unslash( $_GET['dhcc_status_changed'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST
		$class_error    = self::class_error_message( isset( $_GET['dhcc_class_error'] ) ? sanitize_key( wp_unslash( $_GET['dhcc_class_error'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only error code set by this plugin after POST; mapped to the plugin's own sentence, an unknown code renders nothing.
		?>
		<div class="wrap dcc-settings-page">
			<a class="dcc-skip-link dcc-sr-only-focusable" href="#dcc-main-content"><?php esc_html_e( 'Skip to main content', 'dantian-course-cadence' ); ?></a>
			<?php AdminPageHelpers::render_breadcrumb( __( 'Classes', 'dantian-course-cadence' ) ); ?>
			<h1 id="dcc-main-content" tabindex="-1" class="wp-heading-inline"><?php esc_html_e( 'Classes', 'dantian-course-cadence' ); ?></h1>
			<?php
			AdminPageHelpers::render_page_actions(
				[
					'url'   => $add_url,
					'label' => __( 'Add New Class', 'dantian-course-cadence' ),
				]
			);
			?>
			<ul class="subsubsub">
				<?php
				$view_last = array_key_last( $views );
				foreach ( $views as $view_key => $view_label ) :
					?>
					<li class="<?php echo esc_attr( $view_key ); ?>">
						<a href="<?php echo esc_url( add_query_arg( 'status', $view_key, $base_url ) ); ?>"<?php echo $view === $view_key ? ' class="current" aria-current="page"' : ''; ?>>
							<?php echo esc_html( $view_label ); ?>
							<span class="count">(<?php echo esc_html( number_format_i18n( $view_counts[ $view_key ] ) ); ?>)</span>
						</a><?php echo $view_key === $view_last ? '' : ' |'; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Class saved.', 'dantian-course-cadence' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $created_arch ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Class created and archived. Restore it to set up its timeline.', 'dantian-course-cadence' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $deleted ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Class deleted.', 'dantian-course-cadence' ); ?></p></div>
			<?php endif; ?>
				<?php if ( 'archived' === $status_changed ) : ?>
					<?php $undo_class = $this->archived_class_for_undo(); ?>
					<?php if ( null !== $undo_class ) : ?>
						<?php $undo_subject = self::quoted_class_label( (string) $undo_class['label'] ); ?>
						<div class="notice notice-success is-dismissible">
							<form method="post">
								<p>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: class label, quoted */
											__( '%s archived. You can restore it from the Archived view.', 'dantian-course-cadence' ),
											$undo_subject
										)
									);
									?>
									<?php echo self::row_nonce_input(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where built (esc_attr on the nonce). ?>
									<input type="hidden" name="dhcc_post_action" value="restore_class">
									<input type="hidden" name="class_id" value="<?php echo esc_attr( (string) (int) $undo_class['id'] ); ?>">
									<button type="submit" class="button-link"><?php esc_html_e( 'Undo', 'dantian-course-cadence' ); ?><span class="screen-reader-text"> <?php echo esc_html( $undo_subject ); ?></span></button>
								</p>
							</form>
						</div>
					<?php else : ?>
						<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Class archived. You can restore it from the Archived view.', 'dantian-course-cadence' ); ?></p></div>
					<?php endif; ?>
				<?php elseif ( 'restored' === $status_changed ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Class restored.', 'dantian-course-cadence' ); ?></p></div>
					<?php $taken_label = $this->restored_label_taken(); ?>
					<?php if ( '' !== $taken_label ) : ?>
						<div class="notice notice-warning is-dismissible"><p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: class label, quoted */
								__( 'Another active class is also named %s. Rename one of them so you can tell them apart.', 'dantian-course-cadence' ),
								self::quoted_class_label( $taken_label )
							)
						);
						?>
						</p></div>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( $class_error ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $class_error ); ?></p></div>
			<?php endif; ?>
			<div class="dcc-settings-panel">
			<?php
			require_once DHCC_PLUGIN_DIR . '/src/php/native/NativeClassesListTable.php';
			$list_table = new NativeClassesListTable( $classes, $counts, $view, $add_url, $timeline_counts, $timeline_states, $view_counts['archived'] > 0 );
			$list_table->prepare_items();
			$list_table->display();
			?>
			</div><!-- .dcc-settings-panel -->
		</div><!-- .wrap -->
		<?php
	}

	/**
	 * Render the add/edit class form.
	 *
	 * @param int $class_id Existing class ID for edit, or 0 for add.
	 */
	private function render_form( int $class_id ): void {
		$class   = $class_id > 0 ? NativeClassRepository::find( $class_id ) : null;
		$is_edit = null !== $class;
		if ( $class_id > 0 && ! $is_edit ) {
			$this->render_class_not_found();
			return;
		}
		$is_archived = $is_edit && NativeClassRepository::STATUS_ARCHIVED === NativeClassRepository::normalise_status( (string) $class['status'] );

		// FR-2: a submission just matched another active class's label (see
		// handle_save_class()), or was refused — re-show the submitted values with
		// the reason instead of the stored ones.
		$duplicate_label = null;
		if ( null !== $this->form_error ) {
			$class = $this->form_error['data'];
		}
		if ( null !== $this->duplicate_warning ) {
			$class           = $this->duplicate_warning['data'];
			$duplicate_label = $this->duplicate_warning['label'];
		}

		// The warning is tied to the field it is about and to the control that answers it.
		$warning_ref = null !== $duplicate_label ? ' aria-describedby="dcc-duplicate-label-warning"' : '';
		$back_url    = admin_url( 'admin.php?page=dantian-course-cadence-classes' );
		$title       = $is_edit ? __( 'Edit Class', 'dantian-course-cadence' ) : __( 'Add New Class', 'dantian-course-cadence' );
		?>
		<div class="wrap dcc-settings-page">
			<a class="dcc-skip-link dcc-sr-only-focusable" href="#dcc-main-content"><?php esc_html_e( 'Skip to main content', 'dantian-course-cadence' ); ?></a>
			<?php AdminPageHelpers::render_breadcrumb( $title, '', '', $back_url, __( 'Classes', 'dantian-course-cadence' ) ); ?>
			<h1 id="dcc-main-content" tabindex="-1"><?php echo esc_html( $title ); ?></h1>
			<p>
				<a href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Back to Classes', 'dantian-course-cadence' ); ?></a>
				<?php if ( $is_edit && ! $is_archived ) : // D3-03 (D-43): the way on to the class's setup; the workspace does not list an archived class. ?>
					<span aria-hidden="true">|</span>
					<a href="<?php echo esc_url( self::timeline_url( $class_id ) ); ?>"><?php esc_html_e( 'Timelines & Prompts for this class', 'dantian-course-cadence' ); ?> &rarr;</a>
				<?php endif; ?>
			</p>
			<?php if ( null !== $this->form_error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $this->form_error['message'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( null !== $duplicate_label ) : ?>
				<div class="notice notice-warning" id="dcc-duplicate-label-warning">
					<p>
					<?php
					printf(
						/* translators: %s: existing class label */
						esc_html__( 'A class named "%s" already exists. Check the box below and submit again to use this name anyway, or change the label.', 'dantian-course-cadence' ),
						esc_html( $duplicate_label )
					);
					?>
					</p>
				</div>
			<?php endif; ?>
			<div class="dcc-settings-panel">
			<form method="post">
				<?php wp_nonce_field( 'dhcc_classes_action', 'dhcc_classes_nonce' ); ?>
				<input type="hidden" name="dhcc_post_action" value="save_class">
				<input type="hidden" name="class_id" value="<?php echo esc_attr( (string) $class_id ); ?>">
				<table class="form-table">
					<tr>
						<th scope="row"><label for="label"><?php esc_html_e( 'Label', 'dantian-course-cadence' ); ?> <span aria-hidden="true">*</span></label></th>
						<td><input type="text" id="label" name="label" class="regular-text" required maxlength="<?php echo (int) NativeClassRepository::LABEL_MAX_LENGTH; ?>"<?php echo $warning_ref; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal attribute, built above. ?> value="<?php echo esc_attr( $class['label'] ?? '' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="short_code"><?php esc_html_e( 'Class Code', 'dantian-course-cadence' ); ?></label></th>
						<td><input type="text" id="short_code" name="short_code" class="regular-text" maxlength="30" value="<?php echo esc_attr( $class['short_code'] ?? '' ); ?>">
						<p class="description"><?php esc_html_e( 'Optional short code to identify this class (max 30 characters).', 'dantian-course-cadence' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="year_label"><?php esc_html_e( 'Year', 'dantian-course-cadence' ); ?></label></th>
						<td><input type="text" id="year_label" name="year_label" class="regular-text" maxlength="30" value="<?php echo esc_attr( $class['year_label'] ?? '' ); ?>">
						<p class="description"><?php esc_html_e( 'e.g. 2026 — used for year-based filtering.', 'dantian-course-cadence' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="status"><?php esc_html_e( 'Status', 'dantian-course-cadence' ); ?></label></th>
						<td>
							<select id="status" name="status">
								<?php $current_status = NativeClassRepository::normalise_status( (string) ( $class['status'] ?? 'active' ) ); ?>
								<option value="active" <?php selected( $current_status, 'active' ); ?>><?php esc_html_e( 'Active', 'dantian-course-cadence' ); ?></option>
								<option value="archived" <?php selected( $current_status, 'archived' ); ?>><?php esc_html_e( 'Archived', 'dantian-course-cadence' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="notes"><?php esc_html_e( 'Notes', 'dantian-course-cadence' ); ?></label></th>
						<td><textarea id="notes" name="notes" rows="4" class="large-text"><?php echo esc_textarea( $class['notes'] ?? '' ); ?></textarea></td>
					</tr>
				</table>
				<?php if ( null !== $duplicate_label ) : ?>
					<p>
						<label>
							<input type="checkbox" name="dhcc_confirm_duplicate" value="1"<?php echo $warning_ref; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal attribute, built above. ?>>
							<?php $is_edit ? esc_html_e( 'Yes, use this name anyway.', 'dantian-course-cadence' ) : esc_html_e( 'Yes, create this class anyway.', 'dantian-course-cadence' ); ?>
						</label>
					</p>
				<?php endif; ?>
				<?php submit_button( $is_edit ? __( 'Update Class', 'dantian-course-cadence' ) : __( 'Add Class', 'dantian-course-cadence' ) ); ?>
			</form>
			</div><!-- .dcc-settings-panel -->
		</div><!-- .wrap -->
		<?php
	}

	/**
	 * Render the manage members view for a class.
	 *
	 * @param int $class_id Class row ID.
	 */
	private function render_members( int $class_id ): void {
		$class = NativeClassRepository::find( $class_id );
		if ( ! $class ) {
			$this->render_class_not_found();
			return;
		}
		$is_archived = NativeClassRepository::STATUS_ARCHIVED === NativeClassRepository::normalise_status( (string) $class['status'] );

		$students              = NativeClassRepository::get_member_ids( $class_id, 'student' );
		$instructors           = NativeClassRepository::get_member_ids( $class_id, 'instructor' );
		$back_url              = admin_url( 'admin.php?page=dantian-course-cadence-classes' );
		$member_error          = isset( $_GET['dhcc_member_error'] ) ? sanitize_key( wp_unslash( $_GET['dhcc_member_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only error code set by this plugin after POST
		$member_added          = isset( $_GET['dhcc_member_added'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST
		$member_existing       = isset( $_GET['dhcc_member_existing'] ) ? absint( wp_unslash( $_GET['dhcc_member_existing'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count set by this plugin after POST
		$member_removed        = isset( $_GET['dhcc_member_removed'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect parameter set by this plugin after POST
		$member_error_messages = [
			'not_a_member'   => __( 'That person is not in this class any more. Nothing was changed.', 'dantian-course-cadence' ),
			'invalid_role'   => __( 'That role is not available. Nothing was changed.', 'dantian-course-cadence' ),
			'remove_failed'  => __( 'Could not remove the member from the class.', 'dantian-course-cadence' ),
			'invalid_id'     => __( 'Please enter a valid numeric user ID.', 'dantian-course-cadence' ),
			'user_not_found' => __( 'No WordPress user found with that ID. Check the user ID in Users &rsaquo; All Users.', 'dantian-course-cadence' ),
		];

		// Prime user cache.
		$all_member_ids = array_unique( array_merge( $students, $instructors ) );
		if ( ! empty( $all_member_ids ) ) {
			cache_users( $all_member_ids );
		}
		$students    = self::by_display_name( $students );
		$instructors = self::by_display_name( $instructors );

		// One title for the breadcrumb's current item and the heading, so the two always name the same page.
		$members_title = sprintf(
			/* translators: %s: class label */
			__( 'Members — %s', 'dantian-course-cadence' ),
			$class['label']
		);
		?>
		<div class="wrap dcc-settings-page">
			<a class="dcc-skip-link dcc-sr-only-focusable" href="#dcc-main-content"><?php esc_html_e( 'Skip to main content', 'dantian-course-cadence' ); ?></a>
			<?php AdminPageHelpers::render_breadcrumb( $members_title, '', '', $back_url, __( 'Classes', 'dantian-course-cadence' ) ); ?>
			<h1 id="dcc-main-content" tabindex="-1"><?php echo esc_html( $members_title ); ?></h1>
			<p>
				<a href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Back to Classes', 'dantian-course-cadence' ); ?></a>
				<?php if ( ! $is_archived ) : ?>
					<span aria-hidden="true">|</span>
					<a href="<?php echo esc_url( self::timeline_url( $class_id ) ); ?>"><?php esc_html_e( 'Timelines & Prompts for this class', 'dantian-course-cadence' ); ?> &rarr;</a>
				<?php endif; ?>
			</p>

			<?php if ( $is_archived ) : ?>
				<div class="notice notice-warning">
					<form method="post">
						<p>
							<?php esc_html_e( 'This class is archived. Its members see no guidance and get no emails until you restore it.', 'dantian-course-cadence' ); ?>
							<?php echo self::row_nonce_input(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where built (esc_attr on the nonce). ?>
							<input type="hidden" name="dhcc_post_action" value="restore_class">
							<input type="hidden" name="class_id" value="<?php echo esc_attr( (string) $class_id ); ?>">
							<button type="submit" class="button-link"><?php esc_html_e( 'Restore class', 'dantian-course-cadence' ); ?></button>
						</p>
					</form>
				</div>
			<?php endif; ?>
			<?php if ( $member_removed ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Member removed.', 'dantian-course-cadence' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $member_existing > 0 ) : ?>
				<div class="notice notice-info is-dismissible">
					<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of people who already had the chosen role in the class */
							_n( '%d person is already in this class with that role, so nothing changed for them.', '%d people are already in this class with that role, so nothing changed for them.', $member_existing, 'dantian-course-cadence' ),
							$member_existing
						)
					);
					?>
					</p>
				</div>
			<?php endif; ?>
			<?php if ( $member_added ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>
					<?php
					$added_count = isset( $_GET['dhcc_member_added'] ) ? absint( wp_unslash( $_GET['dhcc_member_added'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count set by this plugin after its own nonce-verified POST.
					printf(
						/* translators: %d: number of members added */
						esc_html( _n( '%d member added.', '%d members added.', $added_count, 'dantian-course-cadence' ) ),
						absint( $added_count )
					);
					?>
					</p>
				</div>
			<?php endif; ?>
			<?php if ( $member_error && isset( $member_error_messages[ $member_error ] ) ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo wp_kses_post( $member_error_messages[ $member_error ] ); ?></p></div>
			<?php endif; ?>

			<div class="dcc-settings-panel">
			<h2><?php esc_html_e( 'Add Members', 'dantian-course-cadence' ); ?></h2>
			<form method="post" class="dcc-member-add">
				<?php wp_nonce_field( 'dhcc_classes_action', 'dhcc_classes_nonce' ); ?>
				<input type="hidden" name="dhcc_post_action" value="add_member">
				<input type="hidden" name="class_id" value="<?php echo esc_attr( (string) $class_id ); ?>">

				<?php // Typeahead picker (progressive enhancement). Hidden until the script reveals it; data-* carries its config. ?>
				<div
					class="dcc-member-picker"
					data-rest-root="<?php echo esc_url( rest_url( 'dhcc/v1/' ) ); ?>"
					data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
					data-class-id="<?php echo esc_attr( (string) $class_id ); ?>"
					data-i18n-remove="<?php /* translators: %s: person's name */ esc_attr_e( 'Remove %s', 'dantian-course-cadence' ); ?>"
					data-i18n-chosen="<?php esc_attr_e( 'Already chosen', 'dantian-course-cadence' ); ?>"
					data-i18n-added="<?php /* translators: %s: person's name */ esc_attr_e( '%s added.', 'dantian-course-cadence' ); ?>"
					data-i18n-removed="<?php /* translators: %s: person's name */ esc_attr_e( '%s removed.', 'dantian-course-cadence' ); ?>"
					data-i18n-student="<?php esc_attr_e( 'Already a student', 'dantian-course-cadence' ); ?>"
					data-i18n-trainer="<?php esc_attr_e( 'Already a trainer', 'dantian-course-cadence' ); ?>"
					data-i18n-noresults="<?php esc_attr_e( 'No matching people found. People need a WordPress user account before they can be added.', 'dantian-course-cadence' ); ?>"
					data-i18n-adduser="<?php esc_attr_e( 'Add New User', 'dantian-course-cadence' ); ?>"
					data-i18n-searcherror="<?php esc_attr_e( 'Search failed. Reload the page and try again.', 'dantian-course-cadence' ); ?>"
					data-i18n-sessionexpired="<?php esc_attr_e( 'Your session has expired. Reload the page and try again.', 'dantian-course-cadence' ); ?>"
					data-i18n-noselection="<?php esc_attr_e( 'Choose at least one person to add.', 'dantian-course-cadence' ); ?>"
					data-add-user-url="<?php echo esc_url( admin_url( 'user-new.php' ) ); ?>"
					hidden
				>
					<label for="dcc-member-search" id="dcc-member-search-label"><?php esc_html_e( 'Find people', 'dantian-course-cadence' ); ?></label>
					<input type="search" id="dcc-member-search" class="regular-text" autocomplete="off" role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="dcc-member-results" placeholder="<?php esc_attr_e( 'Search by name or email…', 'dantian-course-cadence' ); ?>">
					<ul id="dcc-member-results" class="dcc-member-results" role="listbox" aria-labelledby="dcc-member-search-label" hidden></ul>
					<p id="dcc-member-status" class="dcc-member-status" hidden></p>
					<ul class="dcc-member-chosen" aria-label="<?php esc_attr_e( 'Selected people', 'dantian-course-cadence' ); ?>"></ul>
					<p class="description dcc-member-picker__hint"><?php esc_html_e( 'Search and select one or more people, choose a role, then add them all at once.', 'dantian-course-cadence' ); ?></p>
				</div>

				<?php // No-JS fallback: manual numeric user ID. The picker script hides this when active. ?>
				<table class="form-table dcc-member-manual">
					<tr>
						<th scope="row"><label for="student_id"><?php esc_html_e( 'User ID', 'dantian-course-cadence' ); ?></label></th>
						<td><input type="number" id="student_id" name="student_id" class="small-text" min="1" step="1">
						<p class="description"><?php esc_html_e( 'Enter the numeric WordPress user ID. Find it in Users &rsaquo; All Users.', 'dantian-course-cadence' ); ?></p></td>
					</tr>
				</table>

				<table class="form-table">
					<tr>
						<th scope="row"><label for="role"><?php esc_html_e( 'Role', 'dantian-course-cadence' ); ?></label></th>
						<td>
							<?php /* The 'instructor' value is the shared dthub_classes vocabulary (Training Hub compatibility); TLG's UI/audience model labels it "Trainer". NativeProvider translates trainer↔instructor at the boundary — do NOT change the stored value or it desyncs the shared tables. (R-14) */ ?>
							<select id="role" name="role">
								<option value="student"><?php esc_html_e( 'Student', 'dantian-course-cadence' ); ?></option>
								<option value="instructor"><?php esc_html_e( 'Trainer', 'dantian-course-cadence' ); ?></option>
							</select>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Add Members', 'dantian-course-cadence' ) ); ?>
			</form>

			</div><!-- .dcc-settings-panel (add members) -->

			<div class="dcc-settings-panel">
			<?php $this->render_member_table( __( 'Students', 'dantian-course-cadence' ), $students, $class_id, 'student' ); ?>
			<?php $this->render_member_table( __( 'Trainers', 'dantian-course-cadence' ), $instructors, $class_id, 'instructor' ); ?>
			</div><!-- .dcc-settings-panel (member tables) -->
		</div><!-- .wrap -->
		<?php
	}

	/**
	 * Members in name order, ignoring case and accents, so a person can be found in a long list.
	 *
	 * @param int[] $user_ids WP user IDs (already in the user cache).
	 * @return int[] The same IDs, sorted by display name.
	 */
	private static function by_display_name( array $user_ids ): array {
		$names = [];
		foreach ( $user_ids as $user_id ) {
			$user                    = get_userdata( absint( $user_id ) );
			$names[ (int) $user_id ] = $user ? remove_accents( $user->display_name ) : '';
		}
		uasort( $names, 'strnatcasecmp' );

		return array_keys( $names );
	}

	/**
	 * Render a member table with a remove action for each user.
	 *
	 * @param string $heading  Section heading (e.g. "Students").
	 * @param array  $user_ids WP user IDs to render.
	 * @param int    $class_id Class row ID (used in remove forms).
	 * @param string $role     Member role — reserved for future role-specific rendering.
	 */
	private function render_member_table( string $heading, array $user_ids, int $class_id, string $role ): void {
		?>
		<h2><?php echo esc_html( $heading ); ?></h2>
		<?php if ( empty( $user_ids ) ) : ?>
			<p class="description"><?php esc_html_e( 'No members in this group yet. Use the form above to add one.', 'dantian-course-cadence' ); ?></p>
		<?php else : ?>
			<?php // Not .wp-list-table: core's phone layout for it needs a primary column and a toggle, and parts the headings from their cells (S-08). ?>
			<table class="widefat striped dcc-member-table">
				<thead><tr><th scope="col"><?php esc_html_e( 'Name', 'dantian-course-cadence' ); ?></th><th scope="col"><?php esc_html_e( 'Email', 'dantian-course-cadence' ); ?></th><th scope="col"><?php esc_html_e( 'Actions', 'dantian-course-cadence' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $user_ids as $uid ) : ?>
						<?php $user = get_userdata( absint( $uid ) ); ?>
						<?php
						if ( ! $user ) :
							continue;
endif;
						// Names the person after the visible verb, so the Remove buttons differ from one another.
						$remove_object = sprintf(
							/* translators: %s: member's display name */
							__( '%s from this class', 'dantian-course-cadence' ),
							$user->display_name
						);
						$remove_question = sprintf(
							/* translators: %s: member's display name */
							__( 'Remove %s from this class?', 'dantian-course-cadence' ),
							$user->display_name
						);
						?>
						<tr>
							<td><?php echo esc_html( $user->display_name ); ?></td>
							<td><?php echo esc_html( $user->user_email ); ?></td>
							<td>
								<form method="post" class="dcc-inline" data-dcc-confirm="<?php echo esc_attr( $remove_question ); ?>" data-dcc-confirm-title="<?php esc_attr_e( 'Remove member', 'dantian-course-cadence' ); ?>" data-dcc-confirm-button="<?php esc_attr_e( 'Remove', 'dantian-course-cadence' ); ?>">
									<?php echo self::row_nonce_input(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in row_nonce_input(). ?>
									<input type="hidden" name="dhcc_post_action" value="remove_member">
									<input type="hidden" name="class_id" value="<?php echo esc_attr( (string) $class_id ); ?>">
									<input type="hidden" name="student_id" value="<?php echo esc_attr( (string) $uid ); ?>">
									<input type="hidden" name="role" value="<?php echo esc_attr( $role ); ?>">
									<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Remove', 'dantian-course-cadence' ); ?><span class="screen-reader-text"> <?php echo esc_html( $remove_object ); ?></span></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}
}
