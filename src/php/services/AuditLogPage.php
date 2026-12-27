<?php
/**
 * Admin submenu page displaying the audit log with WP_List_Table.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/AdminPageHelpers.php';
// S1-14: the log links to the standalone print view.
require_once DHCC_PLUGIN_DIR . '/src/php/services/AdminPrintView.php';

/**
 * Audit log page.
 */
final class AuditLogPage {

	/**
	 * Audit service.
	 *
	 * @var AuditService
	 */
	private AuditService $audit_service;

	/**
	 * Initialize the class.
	 */
	public function __construct() {
		$this->audit_service = new AuditService();
	}

	/**
	 * Canonical action-slug → { label, badge } map for every action this
	 * plugin actually writes to the audit log (UXR-F5 — grepped from every
	 * `AuditService::log()` / `log_audit()` call site, not guessed). Both
	 * audit surfaces — this page's table and the Overview "Recent Activity"
	 * feed — route through {@see self::action_label()} / {@see
	 * self::action_badge_class()} so a raw slug never leaks into either one.
	 *
	 * This map is also the single source for the Action filter dropdown
	 * ({@see self::filter_actions()}): every entry NOT flagged `legacy` is
	 * offered there, keyed on the value the writers actually store, so the
	 * filter cannot drift from the writers (the repository matches the stored
	 * value exactly). Entries flagged `legacy` only keep an old row's label
	 * renderable and are never offered as a filter option.
	 *
	 * @return array<string, array{label: string, badge: string, legacy?: bool}>
	 */
	private static function action_map(): array {
		return [
			// Legacy/alternate CRUD spellings kept for backward compatibility
			// with any pre-existing rows; current writers use the past-tense
			// forms below. Label-only — never offered as a filter option.
			'create'                         => [
				'label'  => __( 'Created', 'dantian-course-cadence' ),
				'badge'  => 'active',
				'legacy' => true,
			],
			'update'                         => [
				'label'  => __( 'Updated', 'dantian-course-cadence' ),
				'badge'  => 'pending',
				'legacy' => true,
			],
			'delete'                         => [
				'label'  => __( 'Deleted', 'dantian-course-cadence' ),
				'badge'  => 'error',
				'legacy' => true,
			],
			'approve'                        => [
				'label'  => __( 'Approved', 'dantian-course-cadence' ),
				'badge'  => 'active',
				'legacy' => true,
			],
			'reject'                         => [
				'label'  => __( 'Rejected', 'dantian-course-cadence' ),
				'badge'  => 'error',
				'legacy' => true,
			],
			// Live writers (TimelineService, PromptService, NativeClassService).
			'created'                        => [
				'label' => __( 'Created', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			'updated'                        => [
				'label' => __( 'Updated', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			'deleted'                        => [
				'label' => __( 'Deleted', 'dantian-course-cadence' ),
				'badge' => 'error',
			],
			// NativeClassService: class lifecycle and membership.
			'archived'                       => [
				'label' => __( 'Archived', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			'restored'                       => [
				'label' => __( 'Restored', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			'member_added'                   => [
				'label' => __( 'Member Added', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			'member_removed'                 => [
				'label' => __( 'Member Removed', 'dantian-course-cadence' ),
				'badge' => 'error',
			],
			// PromptEditService: a suggested edit awaiting review, then its outcome.
			'suggested'                      => [
				'label' => __( 'Suggested', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			'approved'                       => [
				'label' => __( 'Approved', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			'rejected'                       => [
				'label' => __( 'Rejected', 'dantian-course-cadence' ),
				'badge' => 'error',
			],
			// TimelineCopyService: an entire timeline copied to another course.
			'copied'                         => [
				'label' => __( 'Copied', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			// PromptService — an empty week inserted, shifting later weeks up.
			'dhcc_week_inserted'             => [
				'label' => __( 'Week Inserted', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			// PromptService: a single prompt moved to a different week.
			'dhcc_prompt_moved'              => [
				'label' => __( 'Prompt Moved', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			// SessionLinkService: a prompt linked to, or unlinked from, a Training Hub session.
			'dhcc_prompt_session_linked'     => [
				'label' => __( 'Linked to Session', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			'dhcc_prompt_session_unlinked'   => [
				'label' => __( 'Unlinked from Session', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			// SessionDriftService (S2): a linked prompt's session moved or went; the flag cleared; the admin kept the week.
			'dhcc_prompt_session_flagged'    => [
				'label' => __( 'Session Flagged', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			'dhcc_prompt_session_cleared'    => [
				'label' => __( 'Session Flag Cleared', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			'dhcc_prompt_session_rechecked'  => [
				'label' => __( 'Session Date Updated', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			'dhcc_prompt_session_kept'       => [
				'label' => __( 'Week Kept', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			// SendNowService: a prompt moved into a week already sent, sent by hand or left unsent (D-35s).
			'dhcc_prompt_send_now'           => [
				'label' => __( 'Prompt Sent Now', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
			'dhcc_prompt_send_now_dismissed' => [
				'label' => __( 'Send Now Dismissed', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			// PromptVersionService: an earlier version of a prompt restored (not the class un-archive 'restored').
			'version_restored'               => [
				'label' => __( 'Version Restored', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			// PendingCatchupService.
			'dhcc_catchup_dismissed'         => [
				'label' => __( 'Catch-up Dismissed', 'dantian-course-cadence' ),
				'badge' => 'pending',
			],
			'dhcc_catchup_restored'          => [
				'label' => __( 'Catch-up Restored', 'dantian-course-cadence' ),
				'badge' => 'active',
			],
		];
	}

	/**
	 * Action filter options: `'' => All Actions` plus every non-legacy action
	 * in {@see self::action_map()}, keyed on the stored slug. Derived from the
	 * same map that labels the rows so the dropdown can never offer a value no
	 * writer stores (the repository matches `action = %s` exactly).
	 *
	 * @return array<string, string> Stored action slug (or '') => unescaped, translated label.
	 */
	public static function filter_actions(): array {
		$options = [ '' => __( 'All Actions', 'dantian-course-cadence' ) ];
		foreach ( self::action_map() as $slug => $entry ) {
			if ( ! empty( $entry['legacy'] ) ) {
				continue;
			}
			$options[ $slug ] = $entry['label'];
		}
		return $options;
	}

	/**
	 * Canonical entity-type → { label, filter_label } map for every
	 * `entity_type` the plugin writes to the audit log. `label` is the singular
	 * table-column text ({@see self::entity_label()}); `filter_label` is the
	 * plural Entity dropdown text ({@see self::filter_entities()}). One map
	 * feeds both so they cannot drift from each other or from the writers.
	 *
	 * @return array<string, array{label: string, filter_label: string}>
	 */
	private static function entity_map(): array {
		return [
			'timeline'    => [
				'label'        => __( 'Timeline', 'dantian-course-cadence' ),
				'filter_label' => __( 'Timelines', 'dantian-course-cadence' ),
			],
			'prompt'      => [
				'label'        => __( 'Prompt', 'dantian-course-cadence' ),
				'filter_label' => __( 'Prompts', 'dantian-course-cadence' ),
			],
			// OOS-1: PromptEditService writes edit rows as entity_type 'prompt_edit';
			// key the filter on the stored value so "Edit Suggestions" actually matches.
			'prompt_edit' => [
				'label'        => __( 'Edit Suggestion', 'dantian-course-cadence' ),
				'filter_label' => __( 'Edit Suggestions', 'dantian-course-cadence' ),
			],
			// NativeClassesAdminPage writes class create/update/delete rows.
			'class'       => [
				'label'        => CourseHelper::labels()['singular'],
				'filter_label' => CourseHelper::labels()['plural'],
			],
			// PendingCatchupService writes catch-up dismiss/restore rows against the course.
			'course'      => [
				'label'        => CourseHelper::labels()['singular'],
				'filter_label' => __( 'Catch-ups', 'dantian-course-cadence' ),
			],
		];
	}

	/**
	 * Entity filter options: `'' => All Entities` plus every entity type in
	 * {@see self::entity_map()}, keyed on the stored `entity_type` value.
	 *
	 * @return array<string, string> Stored entity type (or '') => unescaped, translated label.
	 */
	public static function filter_entities(): array {
		$options = [ '' => __( 'All Entities', 'dantian-course-cadence' ) ];
		foreach ( self::entity_map() as $type => $entry ) {
			$options[ $type ] = $entry['filter_label'];
		}
		return $options;
	}

	/**
	 * Human-readable (singular) label for a raw audit-log entity type. Falls
	 * back to a sentence-cased rendering of the stored value for a type not in
	 * {@see self::entity_map()}.
	 *
	 * @param string $type Raw stored entity_type value.
	 * @return string Unescaped, translated label — escape at output.
	 */
	public static function entity_label( string $type ): string {
		$entry = self::entity_map()[ $type ] ?? null;
		if ( null !== $entry ) {
			return $entry['label'];
		}
		return ucfirst( str_replace( '_', ' ', $type ) );
	}

	/**
	 * Human-readable label for a raw audit-log action slug (UXR-F5). Falls
	 * back to a sentence-cased rendering of the slug — with any `dhcc_`
	 * prefix stripped — for actions not (yet) in {@see self::action_map()},
	 * so a future unmapped action degrades gracefully instead of leaking a
	 * raw slug like "Dhcc_prompt_moved".
	 *
	 * @param string $action Raw stored action value.
	 * @return string Unescaped, translated label — escape at output.
	 */
	public static function action_label( string $action ): string {
		$entry = self::action_map()[ $action ] ?? null;
		if ( null !== $entry ) {
			return $entry['label'];
		}

		$slug = str_starts_with( $action, 'dhcc_' ) ? substr( $action, strlen( 'dhcc_' ) ) : $action;
		return ucfirst( str_replace( '_', ' ', $slug ) );
	}

	/**
	 * Whole-sentence patterns for the (action, entity type) pairs the plugin
	 * writes, keyed action → entity type. Each is a `sprintf` pattern whose only
	 * placeholder is the actor, so a translator reorders the full sentence instead
	 * of an action word and a noun being spliced side by side (RJ-22 / UXR2-005).
	 * Entity `class` is written only by the Native provider (NativeClassService),
	 * so its noun is fixed and whole sentences carry no D-39 provider-noun risk.
	 * LMS `course` rows are deliberately absent: they carry the provider noun
	 * (D-39), so they use {@see self::activity_sentence()}'s noun-free fallback.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function activity_sentences(): array {
		return [
			'suggested'                      => [
				/* translators: %s: name of the user who suggested the edit. */
				'prompt_edit' => __( '%s suggested an edit', 'dantian-course-cadence' ),
			],
			'approved'                       => [
				/* translators: %s: name of the user who approved the edit. */
				'prompt_edit' => __( '%s approved an edit', 'dantian-course-cadence' ),
			],
			'rejected'                       => [
				/* translators: %s: name of the user who rejected the edit. */
				'prompt_edit' => __( '%s rejected an edit', 'dantian-course-cadence' ),
			],
			'created'                        => [
				/* translators: %s: name of the user who created the timeline. */
				'timeline' => __( '%s created a timeline', 'dantian-course-cadence' ),
				/* translators: %s: name of the user who created the prompt. */
				'prompt'   => __( '%s created a prompt', 'dantian-course-cadence' ),
				/* translators: %s: name of the user who created the class. */
				'class'    => __( '%s created a class', 'dantian-course-cadence' ),
			],
			'updated'                        => [
				/* translators: %s: name of the user who updated the timeline. */
				'timeline' => __( '%s updated a timeline', 'dantian-course-cadence' ),
				/* translators: %s: name of the user who updated the prompt. */
				'prompt'   => __( '%s updated a prompt', 'dantian-course-cadence' ),
				/* translators: %s: name of the user who updated the class. */
				'class'    => __( '%s updated a class', 'dantian-course-cadence' ),
			],
			'deleted'                        => [
				/* translators: %s: name of the user who deleted the timeline. */
				'timeline' => __( '%s deleted a timeline', 'dantian-course-cadence' ),
				/* translators: %s: name of the user who deleted the prompt. */
				'prompt'   => __( '%s deleted a prompt', 'dantian-course-cadence' ),
				/* translators: %s: name of the user who deleted the class. */
				'class'    => __( '%s deleted a class', 'dantian-course-cadence' ),
			],
			'archived'                       => [
				/* translators: %s: name of the user who archived the class. */
				'class' => __( '%s archived a class', 'dantian-course-cadence' ),
			],
			'restored'                       => [
				/* translators: %s: name of the user who restored the class. */
				'class' => __( '%s restored a class', 'dantian-course-cadence' ),
			],
			'member_added'                   => [
				/* translators: %s: name of the user who added a member to the class. */
				'class' => __( '%s added a member to a class', 'dantian-course-cadence' ),
			],
			'member_removed'                 => [
				/* translators: %s: name of the user who removed a member from the class. */
				'class' => __( '%s removed a member from a class', 'dantian-course-cadence' ),
			],
			'copied'                         => [
				/* translators: %s: name of the user who copied the timeline. */
				'timeline' => __( '%s copied a timeline', 'dantian-course-cadence' ),
			],
			// PromptService: an empty week inserted, and a prompt moved to another week.
			'dhcc_week_inserted'             => [
				/* translators: %s: name of the user who inserted a week into the timeline. */
				'timeline' => __( '%s inserted a week into a timeline', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_moved'              => [
				/* translators: %s: name of the user who moved the prompt to another week. */
				'prompt' => __( '%s moved a prompt', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_session_linked'     => [
				/* translators: %s: name of the user who linked the prompt to a session. */
				'prompt' => __( '%s linked a prompt to a session', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_session_unlinked'   => [
				/* translators: %s: name of the user who unlinked the prompt from its session. */
				'prompt' => __( '%s unlinked a prompt from its session', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_session_flagged'    => [
				/* translators: %s: name of the user whose request ran the check (System for a scheduled check). */
				'prompt' => __( 'A session check (%s) flagged a linked prompt', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_session_cleared'    => [
				/* translators: %s: name of the user whose request ran the check (System for a scheduled check). */
				'prompt' => __( 'A session check (%s) cleared a linked prompt’s flag', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_session_rechecked'  => [
				/* translators: %s: name of the user whose request ran the check (System for a scheduled check). */
				'prompt' => __( 'A session check (%s) updated a linked prompt’s session date', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_session_kept'       => [
				/* translators: %s: name of the user who kept the prompt's week. */
				'prompt' => __( '%s kept a linked prompt’s week after its session changed', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_send_now'           => [
				/* translators: %s: name of the user who sent the prompt. */
				'prompt' => __( '%s sent a prompt that had moved into a week already sent', 'dantian-course-cadence' ),
			],
			'dhcc_prompt_send_now_dismissed' => [
				/* translators: %s: name of the user who dismissed it. */
				'prompt' => __( '%s left a prompt that had moved into a week already sent unsent', 'dantian-course-cadence' ),
			],
			'version_restored'               => [
				/* translators: %s: name of the user who restored an earlier version of the prompt. */
				'prompt' => __( '%s restored an earlier version of a prompt', 'dantian-course-cadence' ),
			],
			// PendingCatchupService logs these against the course; the sentence stays noun-free (D0030).
			'dhcc_catchup_dismissed'         => [
				/* translators: %s: name of the user who dismissed a student's pending catch-up. */
				'course' => __( '%s dismissed a catch-up', 'dantian-course-cadence' ),
			],
			'dhcc_catchup_restored'          => [
				/* translators: %s: name of the user who restored a student's dismissed catch-up. */
				'course' => __( '%s restored a catch-up', 'dantian-course-cadence' ),
			],
		];
	}

	/**
	 * One whole, translated sentence for an audit row, led by the actor — the
	 * Overview "Recent Activity" line (RJ-22 / UXR2-005). A pair with no mapped
	 * sentence (LMS course rows, or a future action) degrades to a noun-free
	 * "Actor — Entity: Action" line built from the humanised labels, so it is
	 * never spliced fragments and never a raw slug. Legacy present-tense action
	 * spellings read as their past-tense equivalents.
	 *
	 * @param string $actor       Actor display name (or "System").
	 * @param string $action      Raw stored action value.
	 * @param string $entity_type Raw stored entity_type value.
	 * @return string Unescaped, translated sentence — escape at output.
	 */
	public static function activity_sentence( string $actor, string $action, string $entity_type ): string {
		$legacy = [
			'create'  => 'created',
			'update'  => 'updated',
			'delete'  => 'deleted',
			'approve' => 'approved',
			'reject'  => 'rejected',
		];
		$action = $legacy[ $action ] ?? $action;

		$pattern = self::activity_sentences()[ $action ][ $entity_type ] ?? null;
		if ( null !== $pattern ) {
			return sprintf( $pattern, $actor );
		}

		return sprintf(
			/* translators: 1: name of the user, 2: kind of record (e.g. Class), 3: what happened (e.g. Created). */
			__( '%1$s — %2$s: %3$s', 'dantian-course-cadence' ),
			$actor,
			self::entity_label( $entity_type ),
			self::action_label( $action )
		);
	}

	/**
	 * "Course — Week N" context for an audit row — the one formatter shared by
	 * the full Activity log and the Overview's Recent Activity list (R-12).
	 *
	 * @param array<string, mixed> $row Audit log row (metadata already decoded).
	 * @return string Unescaped context ('' when nothing resolves) — escape at output.
	 */
	public static function context_label( array $row ): string {
		return AuditLogListTable::context_label( $row );
	}

	/**
	 * Context labels for a whole feed (the Overview's Recent Activity), resolved from one
	 * lookup instead of a prompt, timeline and course query per row.
	 *
	 * @param array<int, array<string, mixed>> $items Audit log rows (metadata already decoded).
	 * @return array<int, string> Unescaped context per row, keyed like $items ('' when nothing resolves).
	 */
	public static function context_labels( array $items ): array {
		return AuditLogListTable::context_labels( $items );
	}

	/**
	 * Badge modifier class for a raw audit-log action slug; defaults to the
	 * neutral "pending" styling for anything not in the map.
	 *
	 * @param string $action Raw stored action value.
	 * @return string
	 */
	public static function action_badge_class( string $action ): string {
		return self::action_map()[ $action ]['badge'] ?? 'pending';
	}

	/**
	 * URL of the Activity log tab narrowed to edit suggestions (entity `prompt_edit`).
	 *
	 * The one place the reviewed-suggestion record is addressed: the Overview summary counts and the
	 * Pending Suggestions page both link here (2E-007).
	 *
	 * @param string $action Stored action to narrow to ('approved' or 'rejected'), '' for every action.
	 * @return string Admin URL (unescaped; escape with esc_url() on output).
	 */
	public static function edit_suggestions_url( string $action = '' ): string {
		$args = array(
			'page'        => 'dantian-course-cadence',
			'tab'         => 'log',
			'entity_type' => 'prompt_edit',
		);
		if ( '' !== $action ) {
			$args['filter_action'] = $action;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Render the audit-log table inside a host page (the Overview "Activity log" tab, M3).
	 *
	 * The Activity log is not its own submenu — it is the Overview · Activity log tab
	 * (it sat in Settings · System under W4 until M3, 2026-11-10).
	 * It renders its own GET filter form plus the WP_List_Table. The host slug + tab are
	 * threaded into the filter form's hidden fields so filtering stays on the host
	 * page; the list table's own pagination preserves the current query args.
	 *
	 * @param string $page_slug Host admin page slug (for the filter form).
	 * @param string $tab       Host tab to preserve across filter submits.
	 * @return void
	 */
	public function render_log_table( string $page_slug, string $tab = '' ): void {
		// PRIV-5: defense-in-depth. This is the most sensitive (who-did-what) admin view;
		// don't rely solely on the host Settings page's gate — verify capability here too.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Activity log', 'dantian-course-cadence' ) . '</h2>';
		echo '<p class="description">' . esc_html( CourseHelper::labels()['activity_log_intro'] ) . '</p>';

		$this->render_log_entries( $page_slug, $tab );
	}

	/**
	 * Render the filter form and the log table — no heading.
	 *
	 * Shared by render_log_table() and the standalone print view (AdminPrintView), so the
	 * printed log is the screen's own table. The filter form submits to admin.php with the
	 * host page + tab as hidden fields.
	 *
	 * @param string $page_slug Host admin page slug (for the filter form).
	 * @param string $tab       Host tab to preserve across filter submits.
	 * @param bool   $read_only True for the print view (C14): the filters in use as text, every row up to
	 *                          AuditLogListTable::PRINT_LIMIT, and no controls or page links.
	 * @return void
	 */
	public function render_log_entries( string $page_slug, string $tab = '', bool $read_only = false ): void {
		// PRIV-5: capability checked here too — the print view calls this directly.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}

		$table = new AuditLogListTable( $this->audit_service, $read_only );
		$table->prepare_items();

		if ( $read_only ) {
			$this->render_filters_in_use();
			$table->render_print_note();
			$table->display();
			return;
		}

		printf( '<form method="get" action="%s">', esc_url( admin_url( 'admin.php' ) ) );
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( $page_slug ) );
		if ( '' !== $tab ) {
			printf( '<input type="hidden" name="tab" value="%s" />', esc_attr( $tab ) );
		}
		$this->render_filters();
		$table->display();
		echo '</form>';
	}

	/**
	 * The filters in use, as text, for the print view. Nothing when the log is not filtered.
	 */
	private function render_filters_in_use(): void {
		$entity = isset( $_GET['entity_type'] ) ? sanitize_key( wp_unslash( $_GET['entity_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
		$action = isset( $_GET['filter_action'] ) ? sanitize_key( wp_unslash( $_GET['filter_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
		$in_use = array_filter(
			[
				'' !== $entity ? ( self::filter_entities()[ $entity ] ?? self::entity_label( $entity ) ) : '',
				'' !== $action ? self::action_label( $action ) : '',
			]
		);
		if ( $in_use ) {
			/* translators: %s: comma-separated list of the filters in use. */
			printf( '<p>%s</p>', esc_html( sprintf( __( 'Filtered by: %s', 'dantian-course-cadence' ), implode( ', ', $in_use ) ) ) );
		}
	}

	/**
	 * Render filter dropdowns above the table.
	 */
	private function render_filters(): void {
		$current_entity = isset( $_GET['entity_type'] ) ? sanitize_key( wp_unslash( $_GET['entity_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
		$current_action = isset( $_GET['filter_action'] ) ? sanitize_key( wp_unslash( $_GET['filter_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.

		$entities = self::filter_entities();
		$actions  = self::filter_actions();

		echo '<div class="tablenav top"><div class="alignleft actions">';

		printf(
			'<label class="screen-reader-text" for="dcc-audit-filter-entity">%s</label>',
			esc_html__( 'Filter by entity', 'dantian-course-cadence' )
		);
		echo '<select id="dcc-audit-filter-entity" name="entity_type">';
		foreach ( $entities as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_entity, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		printf(
			'<label class="screen-reader-text" for="dcc-audit-filter-action">%s</label>',
			esc_html__( 'Filter by action', 'dantian-course-cadence' )
		);
		echo '<select id="dcc-audit-filter-action" name="filter_action">';
		foreach ( $actions as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_action, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		submit_button( __( 'Filter', 'dantian-course-cadence' ), 'secondary', 'filter_submit', false );

		echo '</div></div>';
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- WP_List_Table subclass intentionally in same file.
/**
 * WP_List_Table subclass for audit log entries.
 *
 * @since 1.0.0
 */
class AuditLogListTable extends \WP_List_Table {

	/** The most rows a print view lists; it says so when there are more. */
	public const PRINT_LIMIT = 1000;

	/**
	 * Whether this is the print view: one page, no sorting and no page links.
	 *
	 * @var bool
	 */
	private bool $read_only;

	/**
	 * Audit service.
	 *
	 * @var AuditService
	 */
	private AuditService $audit_service;

	/**
	 * Context lookup tables for the current page, built once in prepare_items().
	 *
	 * Shape: `prompts` and `timelines` (rows keyed by id), `courses` (course ref => name).
	 * Null until prepare_items() has run, in which case every row resolves on its own.
	 *
	 * @var array{prompts: array<int, array<string, mixed>>, timelines: array<int, array<string, mixed>>, courses: array<int, string>}|null
	 */
	private ?array $lookup = null;

	/**
	 * Initialize the class.
	 *
	 * @param AuditService $audit_service Audit log data service.
	 * @param bool         $read_only     True for the print view.
	 */
	public function __construct( AuditService $audit_service, bool $read_only = false ) {
		$this->read_only     = $read_only;
		$this->audit_service = $audit_service;

		parent::__construct(
			[
				'singular' => 'audit-log',
				'plural'   => 'audit-logs',
				'ajax'     => false,
			]
		);
	}

	/**
	 * Get columns.
	 */
	public function get_columns(): array {
		return [
			'created_at'  => __( 'Date', 'dantian-course-cadence' ),
			'user'        => __( 'User', 'dantian-course-cadence' ),
			'action'      => __( 'Action', 'dantian-course-cadence' ),
			'entity_type' => __( 'Entity', 'dantian-course-cadence' ),
			'context'     => CourseHelper::labels()['context_column'],
			'details'     => __( 'Details', 'dantian-course-cadence' ),
		];
	}

	/**
	 * Get sortable columns.
	 *
	 * The fifth tuple element (WP 6.3+) marks Date as the active, newest-first sort when no
	 * orderby is requested, so the header carries aria-sort and its first click reverses the order.
	 */
	public function get_sortable_columns(): array {
		return $this->read_only ? [] : [
			'created_at' => [ 'created_at', true, '', '', 'desc' ],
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
		$columns  = $this->get_columns();
		$hidden   = [];
		$sortable = $this->get_sortable_columns();

		$this->_column_headers = [ $columns, $hidden, $sortable ];

		$per_page = $this->read_only ? self::PRINT_LIMIT : 30;
		$current  = $this->read_only ? 1 : $this->get_pagenum();

		$args = [
			'limit'  => $per_page,
			'offset' => ( $current - 1 ) * $per_page,
			'order'  => $this->requested_order(),
		];

		if ( ! empty( $_GET['entity_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
			$args['entity_type'] = sanitize_key( wp_unslash( $_GET['entity_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
		}
		if ( ! empty( $_GET['filter_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
			$args['action'] = sanitize_key( wp_unslash( $_GET['filter_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
		}

		$this->items = $this->audit_service->get_logs( $args );
		$total       = $this->audit_service->get_logs_count( $args );

		// PERF-E: prime the user cache for this page in one batch query so the per-row
		// column callbacks resolve get_user_by() from cache instead of issuing one query each.
		$user_ids = [];
		foreach ( $this->items as $row ) {
			if ( ! empty( $row['user_id'] ) ) {
				$user_ids[] = (int) $row['user_id'];
			}
			// A membership row names the person added or removed (column_details()).
			if ( is_array( $row['metadata'] ?? null ) && ! empty( $row['metadata']['student_id'] ) ) {
				$user_ids[] = (int) $row['metadata']['student_id'];
			}
		}
		$user_ids = array_values( array_unique( array_filter( $user_ids ) ) );
		if ( ! empty( $user_ids ) ) {
			cache_users( $user_ids );
		}

		// PHP-73: resolve the prompt / timeline / course context for the whole page in a
		// fixed number of queries instead of per row.
		$this->lookup = self::build_context_lookup( $this->items );

		$this->set_pagination_args(
			[
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			]
		);
	}

	/**
	 * Nothing to list: say whether a filter is the reason, and offer the way out.
	 */
	public function no_items(): void {
		$filtered = array_filter(
			[
				isset( $_GET['entity_type'] ) ? sanitize_key( wp_unslash( $_GET['entity_type'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
				isset( $_GET['filter_action'] ) ? sanitize_key( wp_unslash( $_GET['filter_action'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filter, no state change.
			]
		);
		if ( ! $filtered ) {
			esc_html_e( 'No activity recorded yet.', 'dantian-course-cadence' );
			return;
		}
		esc_html_e( 'No activity matches this filter.', 'dantian-course-cadence' );
		if ( ! $this->read_only ) {
			printf(
				' <a href="%s">%s</a>',
				esc_url( remove_query_arg( [ 'entity_type', 'filter_action', 'filter_submit', 'paged', '_wpnonce', '_wp_http_referer', 'action', 'action2' ] ) ),
				esc_html__( 'Clear filters', 'dantian-course-cadence' )
			);
		}
	}

	/**
	 * The "Show more details" button the core table adds to each row's first cell is a screen control.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Current column.
	 * @param string $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		return $this->read_only ? '' : parent::handle_row_actions( $item, $column_name, $primary );
	}

	/**
	 * The bars above and below the table hold only page links: none in the print view.
	 *
	 * @param string $which 'top' or 'bottom'.
	 */
	protected function display_tablenav( $which ): void {
		if ( ! $this->read_only ) {
			parent::display_tablenav( $which );
		}
	}

	/**
	 * Say what a print view leaves out, when there are more rows than it lists.
	 */
	public function render_print_note(): void {
		$total = (int) $this->get_pagination_arg( 'total_items' );
		if ( $total > count( $this->items ) ) {
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: number of entries printed, 2: number of entries in the log. */
						__( 'Showing %1$s of %2$s entries. Filter the Activity log before printing to list fewer.', 'dantian-course-cadence' ),
						number_format_i18n( count( $this->items ) ),
						number_format_i18n( $total )
					)
				)
			);
		}
	}

	/**
	 * Batch-load everything format_course_week_context() would otherwise fetch per row.
	 *
	 * @param array<int, array<string, mixed>> $items          Audit log rows of the page.
	 * @param bool                             $preload_courses Whether to load the provider's whole course list up front. A short feed
	 *                                                          passes false: course_name() then resolves each distinct course on demand.
	 * @return array{prompts: array<int, array<string, mixed>>, timelines: array<int, array<string, mixed>>, courses: array<int, string>}
	 */
	private static function build_context_lookup( array $items, bool $preload_courses = true ): array {
		$prompt_ids   = [];
		$timeline_ids = [];
		foreach ( $items as $row ) {
			$metadata  = is_array( $row['metadata'] ?? null ) ? $row['metadata'] : [];
			$entity_id = (int) ( $row['entity_id'] ?? 0 );
			if ( ! empty( $metadata['timeline_id'] ) ) {
				$timeline_ids[] = (int) $metadata['timeline_id'];
			}
			if ( $entity_id > 0 && 'timeline' === ( $row['entity_type'] ?? '' ) ) {
				$timeline_ids[] = $entity_id;
			}
			if ( $entity_id > 0 && 'prompt' === ( $row['entity_type'] ?? '' ) ) {
				$prompt_ids[] = $entity_id;
			}
		}

		$prompts = [];
		if ( ! empty( $prompt_ids ) ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
			foreach ( ( new PromptRepository() )->get_prompts_by_ids( $prompt_ids ) as $prompt ) {
				$prompts[ (int) $prompt['id'] ] = $prompt;
				if ( ! empty( $prompt['timeline_id'] ) ) {
					$timeline_ids[] = (int) $prompt['timeline_id'];
				}
			}
		}

		$timelines = [];
		if ( ! empty( $timeline_ids ) ) {
			require_once DHCC_PLUGIN_DIR . '/src/php/repositories/TimelineRepository.php';
			$timelines = ( new TimelineRepository() )->get_by_ids( $timeline_ids );
		}

		$courses = [];
		if ( $preload_courses && ! empty( $items ) ) {
			foreach ( Providers\LmsProviderRegistry::active()?->get_courses() ?? [] as $course ) {
				$courses[ (int) $course['id'] ] = (string) ( $course['title'] ?? '' );
			}
		}

		return [
			'prompts'   => $prompts,
			'timelines' => $timelines,
			'courses'   => $courses,
		];
	}

	/**
	 * Column created at.
	 *
	 * @param mixed $item Item.
	 */
	public function column_created_at( $item ): string {
		// D-20: created_at is UTC — show it in the site timezone.
		$item      = is_array( $item ) ? $item : [];
		$formatted = DateHelper::format_utc_for_display( $item['created_at'] ?? '' );
		$date      = esc_html( '' !== $formatted ? $formatted : '—' );
		if ( $this->read_only ) {
			return $date;
		}

		// UX-08: a phone shows this cell alone, so it says what happened too (hidden by CSS elsewhere).
		$summary = array_filter(
			[
				AuditLogPage::action_label( $item['action'] ?? '' ),
				AuditLogPage::entity_label( $item['entity_type'] ?? '' ),
				self::format_course_week_context( $item, $this->lookup ),
			]
		);
		return $date . '<span class="dcc-row-summary">' . esc_html( implode( ' · ', $summary ) ) . '</span>';
	}

	/**
	 * Column user.
	 *
	 * @param mixed $item Item.
	 */
	public function column_user( $item ): string {
		$user = get_user_by( 'ID', $item['user_id'] ?? 0 );
		return $user ? esc_html( $user->display_name ) : esc_html__( 'System', 'dantian-course-cadence' );
	}

	/**
	 * Column action.
	 *
	 * @param mixed $item Item.
	 */
	public function column_action( $item ): string {
		$action = $item['action'] ?? '';

		return sprintf(
			'<span class="dcc-badge--%s">%s</span>',
			esc_attr( AuditLogPage::action_badge_class( $action ) ),
			esc_html( AuditLogPage::action_label( $action ) )
		);
	}

	/**
	 * Column entity type.
	 *
	 * @param mixed $item Item.
	 */
	public function column_entity_type( $item ): string {
		$type = $item['entity_type'] ?? '';
		return esc_html( AuditLogPage::entity_label( $type ) );
	}

	/**
	 * Column context.
	 *
	 * @param mixed $item Item.
	 */
	public function column_context( $item ): string {
		$context = self::format_course_week_context( is_array( $item ) ? $item : [], $this->lookup );
		return '' !== $context ? esc_html( $context ) : '—';
	}

	/**
	 * Shared course/week context formatter (UXR-F7). Every write site
	 * (TimelineService, PromptService, PendingCatchupService,
	 * PromptEditService, TimelineCopyService) stores context in a different
	 * shape — a direct `course_id`, a `timeline_id` to resolve, an
	 * `entity_id` that IS the course or timeline, a `to_week` from a move,
	 * or a `weeks` list from a multi-week dismissal — so this is the single
	 * place that knows how to read all of them, and every row renders the
	 * same "Course — Week N" shape regardless of which write site produced
	 * it. Never invents data: a row that genuinely carries no resolvable
	 * course/week renders only what it has.
	 *
	 * With a page lookup (built once by prepare_items()) every prompt, timeline and
	 * course name resolves from memory; without one each row resolves on its own,
	 * which is what the static context_label() callers get.
	 *
	 * @param array<string, mixed>      $item   Audit log row.
	 * @param array<string, mixed>|null $lookup Page lookup from build_context_lookup(), or null.
	 * @return string Unescaped context string ('' when nothing resolves) — escape at output.
	 */
	private static function format_course_week_context( array $item, ?array &$lookup = null ): string {
		$metadata    = is_array( $item['metadata'] ?? null ) ? $item['metadata'] : [];
		$entity_type = $item['entity_type'] ?? '';
		$entity_id   = (int) ( $item['entity_id'] ?? 0 );

		$course_ref = 0;
		if ( ! empty( $metadata['course_id'] ) ) {
			$course_ref = (int) $metadata['course_id'];
		} elseif ( ! empty( $metadata['timeline_id'] ) ) {
			$course_ref = self::course_ref_for_timeline( (int) $metadata['timeline_id'], $lookup );
		} elseif ( in_array( $entity_type, [ 'course', 'class' ], true ) && $entity_id > 0 ) {
			// A `class` row (Native only) carries the class reference as its entity_id, like a `course` row.
			$course_ref = $entity_id;
		} elseif ( 'timeline' === $entity_type && $entity_id > 0 ) {
			$course_ref = self::course_ref_for_timeline( $entity_id, $lookup );
		}

		$week  = ! empty( $metadata['week_number'] ) ? (int) $metadata['week_number'] : 0;
		$week  = ( 0 === $week && ! empty( $metadata['to_week'] ) ) ? (int) $metadata['to_week'] : $week;
		$weeks = [];
		if ( 0 === $week && ! empty( $metadata['weeks'] ) && is_array( $metadata['weeks'] ) ) {
			$weeks = array_values( array_unique( array_map( 'intval', $metadata['weeks'] ) ) );
			sort( $weeks );
		}

		// Legacy prompt rows that carry neither course_id/timeline_id nor
		// week_number in metadata: resolve both from the live prompt + its
		// timeline in a single lookup. Resolves to nothing (not invented
		// data) once the prompt itself no longer exists.
		if ( 'prompt' === $entity_type && $entity_id > 0 && ( 0 === $course_ref || ( 0 === $week && empty( $weeks ) ) ) ) {
			if ( null !== $lookup ) {
				$prompt = $lookup['prompts'][ $entity_id ] ?? null;
			} else {
				require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptRepository.php';
				$prompt = ( new PromptRepository() )->get_prompt_by_id( $entity_id );
			}
			if ( $prompt ) {
				if ( 0 === $course_ref && ! empty( $prompt['timeline_id'] ) ) {
					$course_ref = self::course_ref_for_timeline( (int) $prompt['timeline_id'], $lookup );
				}
				if ( 0 === $week && empty( $weeks ) && ! empty( $prompt['week_number'] ) ) {
					$week = (int) $prompt['week_number'];
				}
			}
		}

		$course_name = $course_ref > 0 ? self::course_name( $course_ref, $lookup ) : '';
		// A class that has since been deleted no longer resolves: name it from the label the row logged.
		if ( '' === $course_name && 'class' === $entity_type && ! empty( $metadata['label'] ) && is_string( $metadata['label'] ) ) {
			$course_name = $metadata['label'];
		}

		$week_label = '';
		if ( ! empty( $weeks ) ) {
			$week_label = 1 === count( $weeks )
				? sprintf(
					/* translators: %d: week number */
					__( 'Week %d', 'dantian-course-cadence' ),
					$weeks[0]
				)
				: sprintf(
					/* translators: %s: comma-separated list of week numbers */
					__( 'Weeks %s', 'dantian-course-cadence' ),
					implode( ', ', $weeks )
				);
		} elseif ( $week > 0 ) {
			/* translators: %d: week number */
			$week_label = sprintf( __( 'Week %d', 'dantian-course-cadence' ), $week );
		}

		return implode( ' — ', array_filter( [ $course_name, $week_label ] ) );
	}

	/**
	 * Public entry point to the shared course/week formatter.
	 *
	 * @param array<string, mixed> $item Audit log row.
	 * @return string Unescaped context string ('' when nothing resolves).
	 */
	public static function context_label( array $item ): string {
		$no_lookup = null;
		return self::format_course_week_context( $item, $no_lookup );
	}

	/**
	 * Context labels for a whole feed, resolved from one lookup instead of one query set per row.
	 *
	 * The Overview's Recent Activity lists a handful of rows, so the provider's full course list is
	 * not preloaded: each distinct course is resolved once, on demand.
	 *
	 * @param array<int, array<string, mixed>> $items Audit log rows.
	 * @return array<int, string> Unescaped context string per row, keyed like $items.
	 */
	public static function context_labels( array $items ): array {
		$lookup = self::build_context_lookup( $items, false );
		$labels = [];
		foreach ( $items as $index => $item ) {
			$labels[ $index ] = self::format_course_week_context( $item, $lookup );
		}
		return $labels;
	}

	/**
	 * Resolve a timeline id to its owning course reference, or 0.
	 *
	 * @param int                       $timeline_id Timeline id.
	 * @param array<string, mixed>|null $lookup      Page lookup, or null to query this one timeline.
	 * @return int
	 */
	private static function course_ref_for_timeline( int $timeline_id, ?array $lookup = null ): int {
		if ( $timeline_id <= 0 ) {
			return 0;
		}
		if ( null !== $lookup ) {
			$timeline = $lookup['timelines'][ $timeline_id ] ?? null;
		} else {
			require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
			$timeline = ( new TimelineService() )->get_timeline_by_id( $timeline_id );
		}
		return $timeline && ! empty( $timeline['course_id'] ) ? (int) $timeline['course_id'] : 0;
	}

	/**
	 * Resolve a course reference to its name, or '' when it does not resolve.
	 *
	 * The page lookup holds the provider's course list; a reference missing from it (an
	 * archived or deleted class the list leaves out) falls back to the provider and is
	 * remembered, so each such reference costs at most one lookup per page.
	 *
	 * @param int                       $course_ref Course reference.
	 * @param array<string, mixed>|null $lookup     Page lookup, or null to ask the provider directly.
	 * @return string
	 */
	private static function course_name( int $course_ref, ?array &$lookup = null ): string {
		if ( isset( $lookup['courses'][ $course_ref ] ) ) {
			return $lookup['courses'][ $course_ref ];
		}
		$name = CourseHelper::name( $course_ref );
		if ( '' === $name ) {
			$name = self::deleted_class_name( $course_ref );
		}
		if ( null !== $lookup ) {
			$lookup['courses'][ $course_ref ] = $name;
		}
		return $name;
	}

	/**
	 * The last name the log holds for a deleted class, or '' (S-17).
	 *
	 * A class is archived before it can be deleted, and both rows store its label, so every row
	 * about the class (its members, timeline and prompts) can still say which class it was.
	 *
	 * @param int $course_ref Course reference.
	 * @return string
	 */
	private static function deleted_class_name( int $course_ref ): string {
		if ( 'native' !== Providers\LmsProviderRegistry::active()?->get_id() ) {
			return '';
		}
		require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditService.php';
		$rows = ( new AuditService() )->get_logs(
			[
				'entity_type' => 'class',
				'entity_id'   => $course_ref,
				'limit'       => 10,
			]
		);
		foreach ( $rows as $row ) {
			$label = is_array( $row['metadata'] ?? null ) ? ( $row['metadata']['label'] ?? '' ) : '';
			if ( is_string( $label ) && '' !== $label ) {
				return $label;
			}
		}
		return '';
	}

	/**
	 * Column details.
	 *
	 * Real per-row detail only: the fields changed, the subject, a week-insert's position and
	 * shift count, or an auto-approval. A row that records nothing beyond its course reference
	 * shows "—": the Class / Week column beside it already names that course (R30).
	 *
	 * @param mixed $item Item.
	 */
	public function column_details( $item ): string {
		$metadata = is_array( $item ) ? ( $item['metadata'] ?? [] ) : [];
		if ( empty( $metadata ) || ! is_array( $metadata ) ) {
			return '—';
		}

		$action = is_array( $item ) ? (string) ( $item['action'] ?? '' ) : '';
		$parts  = [];

		if ( 'dhcc_week_inserted' === $action && isset( $metadata['position'], $metadata['prompts_shifted'] ) ) {
			$shifted = (int) $metadata['prompts_shifted'];
			$parts[] = esc_html(
				sprintf(
					/* translators: 1: the week number that was inserted, 2: how many existing prompts moved a week later */
					_n( 'Week %1$d inserted; %2$d prompt shifted', 'Week %1$d inserted; %2$d prompts shifted', $shifted, 'dantian-course-cadence' ),
					(int) $metadata['position'],
					$shifted
				)
			);
		}

		// A prompt move records where it went (PromptService::move_prompt()).
		if ( 'dhcc_prompt_moved' === $action && isset( $metadata['from_week'], $metadata['to_week'] ) ) {
			$parts[] = esc_html(
				sprintf(
					/* translators: 1: the week the prompt was in, 2: the week it moved to */
					__( 'Moved from week %1$d to week %2$d', 'dantian-course-cadence' ),
					(int) $metadata['from_week'],
					(int) $metadata['to_week']
				)
			);
		}

		// D-31: how many earlier deliveries the move (or a link that moved it) marked to go again.
		if ( 'dhcc_prompt_moved' === $action && ! empty( $metadata['resent_count'] ) ) {
			$parts[] = esc_html(
				sprintf(
					/* translators: %d: number of people who will receive the prompt again */
					_n( 'Marked to be sent again to %d person', 'Marked to be sent again to %d people', (int) $metadata['resent_count'], 'dantian-course-cadence' ),
					(int) $metadata['resent_count']
				)
			);
		}

		// D-35s: who a Send now reached.
		if ( 'dhcc_prompt_send_now' === $action ) {
			$parts[] = esc_html(
				sprintf(
					/* translators: 1: number of students queued, 2: number of trainers sent it */
					__( 'Students queued: %1$d · trainers sent: %2$d', 'dantian-course-cadence' ),
					(int) ( $metadata['students_queued'] ?? 0 ),
					(int) ( $metadata['trainers_sent'] ?? 0 )
				)
			);
		}

		// S2: what a session check saw.
		if ( in_array( $action, [ 'dhcc_prompt_session_flagged', 'dhcc_prompt_session_cleared', 'dhcc_prompt_session_rechecked', 'dhcc_prompt_session_kept' ], true ) ) {
			$states = [
				'linked'  => __( 'in step with its session', 'dantian-course-cadence' ),
				'moved'   => __( 'session moved', 'dantian-course-cadence' ),
				'gone'    => __( 'session cancelled or removed', 'dantian-course-cadence' ),
				'outside' => __( 'session outside the timeline', 'dantian-course-cadence' ),
				'kept'    => __( 'week kept', 'dantian-course-cadence' ),
			];
			$state  = 'dhcc_prompt_session_kept' === $action ? 'kept' : (string) ( $metadata['state'] ?? '' );
			$line   = $states[ $state ] ?? '';
			if ( ! empty( $metadata['session_date'] ) ) {
				$line .= ( '' !== $line ? ' · ' : '' ) . sprintf(
					/* translators: %s: the session's date, Y-m-d */
					__( 'session on %s', 'dantian-course-cadence' ),
					(string) $metadata['session_date']
				);
			}
			if ( ! empty( $metadata['session_week'] ) ) {
				/* translators: %d: the week the session falls in */
				$line .= ' ' . sprintf( __( '(week %d)', 'dantian-course-cadence' ), (int) $metadata['session_week'] );
			}
			if ( '' !== $line ) {
				$parts[] = esc_html( ucfirst( $line ) );
			}
		}

		// A restore records which version came back (PromptVersionService::rollback()).
		if ( 'version_restored' === $action && ! empty( $metadata['restored_version'] ) ) {
			$parts[] = esc_html(
				sprintf(
					/* translators: %d: the version number that was restored */
					__( 'Restored version %d', 'dantian-course-cadence' ),
					(int) $metadata['restored_version']
				)
			);
		}

		// A native class membership change records who and in which role (NativeClassService).
		if ( in_array( $action, [ 'member_added', 'member_removed' ], true ) && isset( $metadata['student_id'] ) ) {
			$parts[] = esc_html( self::describe_membership( $action, (int) $metadata['student_id'], (string) ( $metadata['role'] ?? '' ) ) );
		}

		// A class delete records what went with it (NativeClassService::delete()).
		if ( 'deleted' === $action && isset( $metadata['members_removed'] ) ) {
			$members   = (int) $metadata['members_removed'];
			$timelines = (int) ( $metadata['timelines_removed'] ?? 0 );
			$prompts   = (int) ( $metadata['prompts_removed'] ?? 0 );
			$fragments = [];
			if ( $members > 0 ) {
				/* translators: %d: how many class memberships a class delete removed */
				$fragments[] = sprintf( _n( '%d member', '%d members', $members, 'dantian-course-cadence' ), $members );
			}
			if ( $timelines > 0 ) {
				/* translators: %d: how many week timelines a class delete removed */
				$fragments[] = sprintf( _n( '%d timeline', '%d timelines', $timelines, 'dantian-course-cadence' ), $timelines );
			}
			if ( $prompts > 0 ) {
				/* translators: %d: how many prompts a class delete removed */
				$fragments[] = sprintf( _n( '%d prompt', '%d prompts', $prompts, 'dantian-course-cadence' ), $prompts );
			}
			if ( [] !== $fragments ) {
				$parts[] = esc_html(
					sprintf(
						/* translators: %s: comma-separated counts of what a class delete removed, e.g. "3 members, 1 timeline, 5 prompts" */
						__( 'Removed %s', 'dantian-course-cadence' ),
						implode( ', ', $fragments )
					)
				);
			}
		}

		// Fields changed: a suggested edit stores `changes`, an applied one `new_values`.
		foreach ( [ 'changes', 'new_values' ] as $key ) {
			if ( isset( $metadata[ $key ] ) && is_array( $metadata[ $key ] ) && [] !== $metadata[ $key ] ) {
				$parts[] = esc_html(
					sprintf(
						/* translators: %s: comma-separated names of the prompt fields that changed, e.g. "Subject, Content" */
						__( 'Changed: %s', 'dantian-course-cadence' ),
						implode( ', ', array_map( [ self::class, 'field_label' ], array_keys( $metadata[ $key ] ) ) )
					)
				);
				break;
			}
		}

		if ( isset( $metadata['subject'] ) && is_string( $metadata['subject'] ) && '' !== $metadata['subject'] ) {
			$parts[] = esc_html( mb_substr( $metadata['subject'], 0, 60 ) );
		}

		if ( ! empty( $metadata['auto_approve'] ) ) {
			$parts[] = esc_html__( 'Auto-approved', 'dantian-course-cadence' );
		}

		return [] === $parts ? '—' : implode( '; ', $parts );
	}

	/**
	 * One sentence for a class membership change, whole per role so a translator can reorder it.
	 *
	 * @param string $action     'member_added' or 'member_removed'.
	 * @param int    $student_id WP user ID recorded on the row.
	 * @param string $role       Stored role: 'student', 'instructor' or (removals only) 'all'.
	 */
	private static function describe_membership( string $action, int $student_id, string $role ): string {
		$user = $student_id > 0 ? get_userdata( $student_id ) : false;
		$name = $user ? $user->display_name : __( 'a deleted user', 'dantian-course-cadence' );

		if ( 'member_added' === $action ) {
			return 'instructor' === $role
				/* translators: %s: the person's name */
				? sprintf( __( 'Added %s as a trainer', 'dantian-course-cadence' ), $name )
				/* translators: %s: the person's name */
				: sprintf( __( 'Added %s as a student', 'dantian-course-cadence' ), $name );
		}

		if ( 'instructor' === $role ) {
			/* translators: %s: the person's name */
			return sprintf( __( 'Removed %s as a trainer', 'dantian-course-cadence' ), $name );
		}
		if ( 'student' === $role ) {
			/* translators: %s: the person's name */
			return sprintf( __( 'Removed %s as a student', 'dantian-course-cadence' ), $name );
		}
		/* translators: %s: the person's name */
		return sprintf( __( 'Removed %s', 'dantian-course-cadence' ), $name );
	}

	/**
	 * The label an editor sees for a stored prompt field key; an unknown key reads as itself.
	 *
	 * @param int|string $key Stored field key.
	 */
	private static function field_label( $key ): string {
		$labels = [
			'subject'        => __( 'Subject', 'dantian-course-cadence' ),
			'body'           => __( 'Content', 'dantian-course-cadence' ),
			'day_offset'     => __( 'Day offset', 'dantian-course-cadence' ),
			'audience'       => __( 'Audience', 'dantian-course-cadence' ),
			'prompt_type'    => __( 'Prompt type', 'dantian-course-cadence' ),
			'attachments'    => __( 'Attachments', 'dantian-course-cadence' ),
			'linked_lessons' => __( 'Linked lessons', 'dantian-course-cadence' ),
		];
		return $labels[ (string) $key ] ?? (string) $key;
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
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound -- end of the
// intentional second class; the disable above is scoped to it rather than running to EOF.
