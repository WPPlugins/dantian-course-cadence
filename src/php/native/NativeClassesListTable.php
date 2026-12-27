<?php
/**
 * Native Classes list table
 *
 * Renders the Classes admin list through WP_List_Table so it inherits core's
 * responsive contract (column-primary, data-colname, toggle-row, keyboard-
 * reachable row actions) instead of borrowing its CSS classes by hand.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence\Native;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
require_once DHCC_PLUGIN_DIR . '/src/php/services/TimelineService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/helpers/DateHelper.php';

/**
 * List table for Native classes.
 */
final class NativeClassesListTable extends \WP_List_Table {

	/**
	 * Rows to display (already filtered by status by the page).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $rows;

	/**
	 * Member counts keyed by class ID (computed once by the page — no N+1).
	 *
	 * @var array<int,int>
	 */
	private array $member_counts;

	/**
	 * Timeline counts keyed by class ID (computed once by the page — no N+1).
	 *
	 * @var array<int,int>
	 */
	private array $timeline_counts;

	/**
	 * Timeline state keyed by class ID: running | upcoming | ended | none (computed once by the page — no N+1).
	 *
	 * @var array<int,string>
	 */
	private array $timeline_states;

	/**
	 * Current status view (active | archived | all) — selects the empty-state copy.
	 *
	 * @var string
	 */
	private string $view;

	/**
	 * URL of the Add Class form (empty-state call to action).
	 *
	 * @var string
	 */
	private string $add_url;

	/**
	 * Whether any class is archived.
	 *
	 * @var bool
	 */
	private bool $has_archived;

	/**
	 * Constructor.
	 *
	 * @param array<int,array<string,mixed>> $rows          Class rows.
	 * @param array<int,int>                 $member_counts Member counts keyed by class ID.
	 * @param string                         $view          Current status view.
	 * @param string                         $add_url       Add Class URL.
	 * @param array<int,int>                 $timeline_counts Timeline counts keyed by class ID.
	 * @param array<int,string>              $timeline_states Timeline state keyed by class ID.
	 * @param bool                           $has_archived  Whether any class is archived (for the empty Active view).
	 */
	public function __construct( array $rows, array $member_counts, string $view, string $add_url, array $timeline_counts = [], array $timeline_states = [], bool $has_archived = false ) {
		parent::__construct(
			[
				'singular' => 'class',
				'plural'   => 'classes',
				'ajax'     => false,
			]
		);
		$this->rows            = $rows;
		$this->member_counts   = $member_counts;
		$this->timeline_counts = $timeline_counts;
		$this->timeline_states = $timeline_states;
		$this->view            = $view;
		$this->add_url         = $add_url;
		$this->has_archived    = $has_archived;
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return [
			'label'      => __( 'Label', 'dantian-course-cadence' ),
			'short_code' => __( 'Code', 'dantian-course-cadence' ),
			'year_label' => __( 'Year', 'dantian-course-cadence' ),
			'status'     => __( 'Status', 'dantian-course-cadence' ),
			'members'    => __( 'Members', 'dantian-course-cadence' ),
			'timeline'   => __( 'Timeline', 'dantian-course-cadence' ),
			'created_at' => __( 'Created', 'dantian-course-cadence' ),
		];
	}

	/**
	 * The label column carries the row actions and the mobile toggle.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name(): string {
		return 'label';
	}

	/**
	 * Load the rows (no paging — the page lists every class in the view).
	 *
	 * The pagination args still carry the count, so core's table navigation prints its
	 * "N items" summary there instead of an empty bar.
	 */
	public function prepare_items(): void {
		$this->_column_headers = [ $this->get_columns(), [], [], $this->get_default_primary_column_name() ];
		$this->items           = $this->rows;

		$total = count( $this->rows );
		$this->set_pagination_args(
			[
				'total_items' => $total,
				'per_page'    => max( 1, $total ),
			]
		);
	}

	/**
	 * Primary column: label link.
	 *
	 * @param array<string,mixed> $item Class row.
	 * @return string
	 */
	protected function column_label( $item ): string {
		$edit_url = admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=edit&class_id=' . (int) $item['id'] );
		return '<strong><a href="' . esc_url( $edit_url ) . '">' . esc_html( (string) $item['label'] ) . '</a></strong>';
	}

	/**
	 * Row actions (Edit / Manage Members / Timelines & Prompts / Archive, or Restore / Delete permanently when archived), rendered under the primary column.
	 *
	 * @param array<string,mixed> $item        Class row.
	 * @param string              $column_name Column being rendered.
	 * @param string              $primary     Primary column name.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( $column_name !== $primary ) {
			return '';
		}

		$class_id    = (int) $item['id'];
		$edit_url    = admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=edit&class_id=' . $class_id );
		$members_url = admin_url( 'admin.php?page=dantian-course-cadence-classes&dhcc_action=members&class_id=' . $class_id );

		$timeline_url = NativeClassesAdminPage::timeline_url( $class_id );

		$archived = NativeClassRepository::STATUS_ARCHIVED === NativeClassRepository::normalise_status( (string) ( $item['status'] ?? '' ) );
		$actions  = [
			'edit'     => '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'dantian-course-cadence' ) . '</a>',
			'members'  => '<a href="' . esc_url( $members_url ) . '">' . esc_html__( 'Manage Members', 'dantian-course-cadence' ) . '</a>',
			'timeline' => '<a href="' . esc_url( $timeline_url ) . '">' . esc_html__( 'Timelines & Prompts', 'dantian-course-cadence' ) . '</a>',
		];

		if ( ! $archived ) {
			// Archive first (reversible, like Trash): an active class is never one click from deletion.
			// Say what it does before it is done, in the words the archived class's own page uses (M9).
			$confirm = sprintf(
				/* translators: %s: class label */
				__( 'Archive “%s”? Its members see no guidance and get no emails until you restore it.', 'dantian-course-cadence' ),
				(string) $item['label']
			);
			$actions['archive'] = $this->row_action_form( 'archive_class', $class_id, __( 'Archive', 'dantian-course-cadence' ), (string) $item['label'], $confirm );
			return $this->row_actions( $actions );
		}

		// The workspace lists active classes only, so an archived row has no way into it.
		unset( $actions['timeline'] );

		$members   = (int) ( $this->member_counts[ $class_id ] ?? 0 );
		$timelines = (int) ( $this->timeline_counts[ $class_id ] ?? 0 );
		$label     = sprintf(
			/* translators: %s: class label, quoted */
			__( '“%s”', 'dantian-course-cadence' ),
			(string) $item['label']
		);
		$member_text = sprintf(
			/* translators: %d: number of class members */
			_n( 'its %d member', 'its %d members', $members, 'dantian-course-cadence' ),
			$members
		);
		$timeline_text = sprintf(
			/* translators: %d: number of timelines */
			_n( '%d timeline', '%d timelines', $timelines, 'dantian-course-cadence' ),
			$timelines
		);
		// Only what the class has is named: "its 0 members" reads as a fault (S-13).
		if ( $members > 0 && $timelines > 0 ) {
			/* translators: 1: class label, quoted, 2: phrase with the number of members, 3: phrase with the number of timelines */
			$confirm = sprintf( __( 'Permanently delete %1$s, %2$s and %3$s with all their prompts? This cannot be undone.', 'dantian-course-cadence' ), $label, $member_text, $timeline_text );
		} elseif ( $timelines > 0 ) {
			/* translators: 1: class label, quoted, 2: phrase with the number of timelines */
			$confirm = sprintf( __( 'Permanently delete %1$s and %2$s with all their prompts? This cannot be undone.', 'dantian-course-cadence' ), $label, $timeline_text );
		} elseif ( $members > 0 ) {
			/* translators: 1: class label, quoted, 2: phrase with the number of members */
			$confirm = sprintf( __( 'Permanently delete %1$s and remove %2$s from it? This cannot be undone.', 'dantian-course-cadence' ), $label, $member_text );
		} else {
			/* translators: %s: class label, quoted */
			$confirm = sprintf( __( 'Permanently delete %s? This cannot be undone.', 'dantian-course-cadence' ), $label );
		}

		$actions['restore'] = $this->row_action_form( 'restore_class', $class_id, __( 'Restore', 'dantian-course-cadence' ), (string) $item['label'] );
		$actions['delete']  = $this->row_action_form( 'delete_class', $class_id, __( 'Delete permanently', 'dantian-course-cadence' ), (string) $item['label'], $confirm );

		return $this->row_actions( $actions );
	}

	/**
	 * Build a nonce'd one-button POST form for a lifecycle row action.
	 *
	 * @param string $post_action Value for dhcc_post_action.
	 * @param int    $class_id    Class row ID.
	 * @param string $verb        Visible button text (the action).
	 * @param string $subject     Label of the class the action applies to, read after the verb by screen readers.
	 * @param string $confirm     Optional confirmation question (asked by the admin-confirm module); empty for none.
	 * @return string
	 */
	private function row_action_form( string $post_action, int $class_id, string $verb, string $subject, string $confirm = '' ): string {
		$title        = 'delete_class' === $post_action ? __( 'Delete class', 'dantian-course-cadence' ) : __( 'Archive class', 'dantian-course-cadence' );
		$confirm_attr = '' !== $confirm ? ' data-dcc-confirm="' . esc_attr( $confirm ) . '" data-dcc-confirm-title="' . esc_attr( $title ) . '" data-dcc-confirm-button="' . esc_attr( $verb ) . '"' : '';
		// Core's red destructive link-button; the stylesheet, not a style attribute, carries the colour.
		$button_class = 'delete_class' === $post_action ? 'button-link button-link-delete' : 'button-link';
		// The visible verb stays the button's text; the class it acts on is screen-reader text, so
		// the row buttons are told apart in a list of buttons.
		$object_text = sprintf(
			/* translators: %s: class label, quoted */
			__( '“%s”', 'dantian-course-cadence' ),
			$subject
		);
		$button_text = esc_html( $verb ) . '<span class="screen-reader-text"> ' . esc_html( $object_text ) . '</span>';
		return '<form method="post" class="dcc-inline"' . $confirm_attr . '>'
			. NativeClassesAdminPage::row_nonce_input()
			. '<input type="hidden" name="dhcc_post_action" value="' . esc_attr( $post_action ) . '">'
			. '<input type="hidden" name="class_id" value="' . esc_attr( (string) $class_id ) . '">'
			. '<button type="submit" class="' . esc_attr( $button_class ) . '">' . $button_text . '</button>'
			. '</form>';
	}

	/**
	 * Status cell.
	 *
	 * @param array<string,mixed> $item Class row.
	 * @return string
	 */
	protected function column_status( $item ): string {
		return esc_html(
			NativeClassRepository::STATUS_ARCHIVED === NativeClassRepository::normalise_status( (string) $item['status'] )
				? __( 'Archived', 'dantian-course-cadence' )
				: __( 'Active', 'dantian-course-cadence' )
		);
	}

	/**
	 * Members cell.
	 *
	 * @param array<string,mixed> $item Class row.
	 * @return string
	 */
	protected function column_members( $item ): string {
		return esc_html( (string) ( $this->member_counts[ (int) $item['id'] ] ?? 0 ) );
	}

	/**
	 * Timeline cell: where the class's timelines stand today.
	 *
	 * @param array<string,mixed> $item Class row.
	 * @return string
	 */
	protected function column_timeline( $item ): string {
		switch ( $this->timeline_states[ (int) $item['id'] ] ?? 'none' ) {
			case 'running':
				$text = __( 'Running', 'dantian-course-cadence' );
				break;
			case 'upcoming':
				$text = __( 'Not started', 'dantian-course-cadence' );
				break;
			case 'ended':
				$text = __( 'Ended', 'dantian-course-cadence' );
				break;
			default:
				$text = __( 'None — set one up', 'dantian-course-cadence' );
		}
		// The workspace lists active classes only: an archived class's state is plain text.
		if ( NativeClassRepository::STATUS_ARCHIVED === NativeClassRepository::normalise_status( (string) ( $item['status'] ?? '' ) ) ) {
			return esc_html( empty( $this->timeline_counts[ (int) $item['id'] ] ) ? __( 'None', 'dantian-course-cadence' ) : $text );
		}
		// D3-03 (D-43): the state links to the class's timelines; the hidden text names the class,
		// so each link reads on its own.
		return sprintf(
			'<a href="%1$s">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( NativeClassesAdminPage::timeline_url( (int) $item['id'] ) ),
			esc_html( $text ),
			/* translators: %s: class label */
			esc_html( sprintf( __( '(timelines for %s)', 'dantian-course-cadence' ), (string) $item['label'] ) )
		);
	}

	/**
	 * Year cell: a class with no year is listed under every year on the workspace filter, so say so.
	 *
	 * @param array<string,mixed> $item Class row.
	 * @return string
	 */
	protected function column_year_label( $item ): string {
		$year = (string) ( $item['year_label'] ?? '' );
		return '' === $year ? esc_html__( 'Any year', 'dantian-course-cadence' ) : esc_html( $year );
	}

	/**
	 * Created cell (date part only), in the site's date format and timezone.
	 *
	 * `created_at` is a UTC column (native class stamps are written with
	 * `DateHelper::get_current_mysql()`, the clock Training Hub stores in the shared table: D0059),
	 * so it is converted to site time first, as the other UTC columns are.
	 *
	 * @param array<string,mixed> $item Class row.
	 * @return string
	 */
	protected function column_created_at( $item ): string {
		return esc_html( \DantianCourseCadence\DateHelper::format_utc_for_display( (string) $item['created_at'], get_option( 'date_format' ) ) );
	}

	/**
	 * Plain text columns (code).
	 *
	 * @param array<string,mixed> $item        Class row.
	 * @param string              $column_name Column name.
	 * @return string
	 */
	protected function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * Empty state (archived view vs. no classes at all).
	 */
	public function no_items(): void {
		if ( 'archived' === $this->view ) {
			echo '<strong>' . esc_html__( 'No archived classes.', 'dantian-course-cadence' ) . '</strong>';
			return;
		}
		if ( $this->has_archived ) {
			echo '<strong>' . esc_html__( 'No active classes.', 'dantian-course-cadence' ) . '</strong> ' . esc_html__( 'Your classes are in the Archived view. Restore one, or add a new class.', 'dantian-course-cadence' );
			return;
		}
		?>
		<div class="dcc-list-empty">
			<p><strong><?php esc_html_e( 'No classes yet.', 'dantian-course-cadence' ); ?></strong></p>
			<p class="description"><?php esc_html_e( 'Classes group students and trainers when you are running without an LMS. Create your first class to start building a cohort.', 'dantian-course-cadence' ); ?></p>
			<a href="<?php echo esc_url( $this->add_url ); ?>" class="button button-primary"><?php esc_html_e( 'Add New Class', 'dantian-course-cadence' ); ?></a>
		</div>
		<?php
	}
}
