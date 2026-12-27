<?php
/**
 * Standalone print view for the plugin's admin reports (S1-14).
 *
 * Printing a report from inside wp-admin prints it inside the admin chrome: core's
 * `#wpcontent` margin and the positioned `#wpbody` offset and clip it, and those core IDs
 * are not ours to restyle. This view prints the SAME report body the screen renders into a
 * complete HTML document of its own — no admin bar, no admin menu, no `admin_head` — so the
 * browser prints the report at full page width.
 *
 * Request: GET admin-post.php?action=dhcc_print_report&report=<key>[&tab=<key>]&_wpnonce=…
 * (logged-in only; there is no `nopriv` handler). The report is looked up in a fixed
 * allowlist; nothing taken from the request is ever called.
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/CourseHelper.php';

/**
 * Admin print view.
 */
final class AdminPrintView {

	/**
	 * The admin-post action.
	 */
	public const ACTION = 'dhcc_print_report';

	/**
	 * The print link's nonce action (nonce actions kept their pre-X-01 names).
	 */
	private const NONCE_ACTION = 'dhcc_print_report';

	/**
	 * Capability every report screen requires.
	 */
	private const CAPABILITY = 'manage_options';

	/**
	 * The plugin admin stylesheet handle the report screens enqueue.
	 */
	private const STYLE_HANDLE = 'dhcc-admin-style';

	/**
	 * Script Module id of the toolbar's Print button.
	 */
	private const MODULE_ID = 'dhcc-print-view';

	/**
	 * Register the logged-in admin-post handler.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
	}

	/**
	 * Admin-post entry point: serve the document, then end the request.
	 */
	public function handle(): void {
		$this->serve();
		exit;
	}

	/**
	 * Authorise the request, resolve the report and print its document.
	 *
	 * Split from handle() so the response can be tested without ending the process.
	 */
	public function serve(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You do not have permission to access this page.', 'dantian-course-cadence' ),
				esc_html__( 'Forbidden', 'dantian-course-cadence' ),
				[ 'response' => 403 ]
			);
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_die(
				esc_html__( 'This print link has expired. Go back to the report and use its Print view link again.', 'dantian-course-cadence' ),
				esc_html__( 'Forbidden', 'dantian-course-cadence' ),
				[ 'response' => 403 ]
			);
		}

		$report  = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : '';
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$reports = self::reports();

		if ( ! isset( $reports[ $report ] ) ) {
			self::bad_request();
		}

		$tabs = $reports[ $report ]['tabs'];
		if ( [] === $tabs ) {
			if ( '' !== $tab ) {
				self::bad_request();
			}
		} elseif ( '' === $tab ) {
			$tab = $tabs[0];
		} elseif ( ! in_array( $tab, $tabs, true ) ) {
			self::bad_request();
		}

		$this->render_document( $report, $tab );
	}

	/**
	 * URL of the print view for a report, carrying the filters the screen is showing.
	 *
	 * Returns a raw URL: escape it with esc_url() at output.
	 *
	 * @param string $report Report key (see reports()).
	 * @param string $tab    Report tab ('' for a report without tabs).
	 * @return string
	 */
	public static function url( string $report, string $tab = '' ): string {
		$args = [
			'action' => self::ACTION,
			'report' => $report,
		];
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}
		$args['_wpnonce'] = wp_create_nonce( self::NONCE_ACTION );

		return add_query_arg( array_merge( self::carried_args( $report ), $args ), admin_url( 'admin-post.php' ) );
	}

	/**
	 * The printable reports: the screen each comes from, its printable tabs (first =
	 * default) and the read-only filter args the screen reads from the query string,
	 * each with the sanitiser its reader uses.
	 *
	 * @return array<string, array{page: string, screen_args: array<string,string>, tabs: string[], carry: array<string,string>}>
	 */
	private static function reports(): array {
		return [
			'overview'    => [
				'page'        => 'dantian-course-cadence',
				'screen_args' => [],
				'tabs'        => [ 'courses', 'week' ],
				'carry'       => [
					'dhcc_year'  => 'text',
					'course_id'  => 'text',
					'courses'    => 'ints',
					'week_start' => 'text',
				],
			],
			'emails'      => [
				'page'        => 'dantian-course-cadence-emails',
				'screen_args' => [],
				// Not `test`: the Test Emails tab is a set of send forms, not a report.
				'tabs'        => [ 'activity', 'analytics' ],
				'carry'       => [ 'week_start' => 'text' ],
			],
			'suggestions' => [
				'page'        => 'dantian-course-cadence-pending',
				'screen_args' => [],
				'tabs'        => [],
				'carry'       => [ 'paged' => 'int' ],
			],
			'audit-log'   => [
				'page'        => 'dantian-course-cadence',
				'screen_args' => [ 'tab' => 'log' ],
				'tabs'        => [],
				'carry'       => [
					'entity_type'   => 'key',
					'filter_action' => 'key',
					'paged'         => 'int',
				],
			],
		];
	}

	/**
	 * The report's read-only filter args present on the current request, sanitised.
	 *
	 * @param string $report Report key.
	 * @return array<string, string|int|int[]>
	 */
	private static function carried_args( string $report ): array {
		$reports = self::reports();
		if ( ! isset( $reports[ $report ] ) ) {
			return [];
		}

		$args = [];
		foreach ( $reports[ $report ]['carry'] as $key => $type ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter echo: the value only rebuilds a link to the same capability-gated report view; it is sanitised below and changes no state.
			if ( ! isset( $_GET[ $key ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only filter echo (see above); every branch of the switch below sanitises the unslashed value for its type.
			$raw = wp_unslash( $_GET[ $key ] );
			switch ( $type ) {
				case 'ints':
					if ( is_array( $raw ) ) {
						$ints = array_values( array_filter( array_map( 'absint', $raw ) ) );
						if ( [] !== $ints ) {
							$args[ $key ] = $ints;
						}
					}
					break;
				case 'int':
					if ( is_scalar( $raw ) && absint( $raw ) > 0 ) {
						$args[ $key ] = absint( $raw );
					}
					break;
				case 'key':
					if ( is_scalar( $raw ) && '' !== sanitize_key( (string) $raw ) ) {
						$args[ $key ] = sanitize_key( (string) $raw );
					}
					break;
				default:
					if ( is_scalar( $raw ) && '' !== sanitize_text_field( (string) $raw ) ) {
						$args[ $key ] = sanitize_text_field( (string) $raw );
					}
			}
		}
		return $args;
	}

	/**
	 * The screen a report came from, with its tab and filters (the view's Back link).
	 *
	 * @param string $report Report key.
	 * @param string $tab    Report tab ('' for none).
	 * @return string Raw URL.
	 */
	private static function screen_url( string $report, string $tab ): string {
		$spec = self::reports()[ $report ];
		$args = array_merge( [ 'page' => $spec['page'] ], $spec['screen_args'] );
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( array_merge( self::carried_args( $report ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Translated report title.
	 *
	 * @param string $report Report key.
	 * @return string
	 */
	private static function title( string $report ): string {
		switch ( $report ) {
			case 'overview':
				return __( 'Overview', 'dantian-course-cadence' );
			case 'emails':
				return __( 'Email Delivery', 'dantian-course-cadence' );
			case 'suggestions':
				return __( 'Pending Suggestions', 'dantian-course-cadence' );
			default:
				return __( 'Activity log', 'dantian-course-cadence' );
		}
	}

	/**
	 * Translated tab label (the label the screen's tab carries), '' for none.
	 *
	 * @param string $tab Report tab.
	 * @return string
	 */
	private static function tab_label( string $tab ): string {
		switch ( $tab ) {
			case 'courses':
				return (string) CourseHelper::labels()['all_items'];
			case 'week':
				return __( 'Next dispatch', 'dantian-course-cadence' );
			case 'activity':
				return __( 'Send & Status', 'dantian-course-cadence' );
			case 'analytics':
				return __( 'Analytics', 'dantian-course-cadence' );
			default:
				return '';
		}
	}

	/**
	 * Refuse a report or tab outside the allowlist.
	 *
	 * @return never
	 */
	private static function bad_request(): void {
		wp_die(
			esc_html__( 'That report cannot be printed. Go back and use the Print button on the screen you want.', 'dantian-course-cadence' ),
			esc_html__( 'Report not found', 'dantian-course-cadence' ),
			[ 'response' => 400 ]
		);
	}

	/**
	 * Register the stylesheets and the Print-button module the document prints.
	 *
	 * Same file the report screens enqueue under the same handle; WP core's own admin
	 * base styles (common, forms, buttons, list tables) are its dependencies so the report
	 * looks as it does on screen.
	 */
	private function register_assets(): void {
		if ( ! wp_style_is( self::STYLE_HANDLE, 'registered' ) ) {
			$debug_path = 'build/admin.css';
			$style_path = ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( DHCC_PLUGIN_DIR . '/' . $debug_path ) )
				? $debug_path
				: 'build/admin.min.css';
			wp_register_style(
				self::STYLE_HANDLE,
				plugins_url( $style_path, DHCC_PLUGIN_FILE ),
				[ 'common', 'forms', 'buttons', 'list-tables' ],
				AssetHelper::version( $style_path )
			);
		}

		$js_path = 'build/print-view.js';
		if ( file_exists( DHCC_PLUGIN_DIR . '/' . $js_path ) ) {
			wp_register_script_module(
				self::MODULE_ID,
				plugins_url( $js_path, DHCC_PLUGIN_FILE ),
				[],
				AssetHelper::version( $js_path )
			);
			wp_enqueue_script_module( self::MODULE_ID );
		}
	}

	/**
	 * Print the report body for an allowlisted report + tab.
	 *
	 * @param string $report Report key.
	 * @param string $tab    Report tab.
	 */
	private function render_report( string $report, string $tab ): void {
		switch ( $report ) {
			case 'overview':
				require_once DHCC_PLUGIN_DIR . '/src/php/services/CrossCourseDashboard.php';
				( new CrossCourseDashboard() )->render_report( $tab, true );
				break;
			case 'emails':
				require_once DHCC_PLUGIN_DIR . '/src/php/services/EmailDashboardPage.php';
				( new EmailDashboardPage() )->render_report( $tab );
				break;
			case 'suggestions':
				require_once DHCC_PLUGIN_DIR . '/src/php/services/PendingSuggestionsPage.php';
				( new PendingSuggestionsPage() )->render_report( true );
				break;
			case 'audit-log':
				require_once DHCC_PLUGIN_DIR . '/src/php/services/AuditLogPage.php';
				( new AuditLogPage() )->render_log_entries( 'dantian-course-cadence', 'log', true );
				break;
		}
	}

	/**
	 * Print the standalone document.
	 *
	 * @param string $report Allowlisted report key.
	 * @param string $tab    Allowlisted tab ('' for none).
	 */
	private function render_document( string $report, string $tab ): void {
		$this->register_assets();

		$title     = self::title( $report );
		$tab_label = self::tab_label( $tab );
		$heading   = '' !== $tab_label
			/* translators: 1: report name, 2: report tab name. */
			? sprintf( __( '%1$s: %2$s', 'dantian-course-cadence' ), $title, $tab_label )
			: $title;
		$doc_title = sprintf(
			/* translators: 1: report name (with its tab), 2: site name. */
			__( '%1$s (print view) – %2$s', 'dantian-course-cadence' ),
			$heading,
			get_bloginfo( 'name' )
		);
		$generated = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );

		if ( ! headers_sent() ) {
			header( 'Content-Type: ' . get_option( 'html_type' ) . '; charset=' . get_option( 'blog_charset' ) );
		}

		echo "<!doctype html>\n";
		echo '<html ';
		language_attributes();
		echo ">\n<head>\n";
		printf( '<meta charset="%s">' . "\n", esc_attr( get_option( 'blog_charset' ) ) );
		echo '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
		echo '<meta name="robots" content="noindex, nofollow">' . "\n";
		printf( "<title>%s</title>\n", esc_html( $doc_title ) );
		wp_print_styles( [ self::STYLE_HANDLE ] );
		echo "</head>\n";
		// wp-core-ui: core's button/form styles are scoped to it, as on every admin screen.
		echo '<body class="wp-core-ui dcc-print-view">' . "\n";

		echo '<header class="dcc-print-view__toolbar">';
		printf(
			'<a class="dcc-print-view__back" href="%s">%s</a>',
			esc_url( self::screen_url( $report, $tab ) ),
			esc_html(
				sprintf(
					/* translators: %s: report name. */
					__( 'Back to %s', 'dantian-course-cadence' ),
					$title
				)
			)
		);
		// Revealed by the dhcc-print-view module; without JS the hint below is the instruction.
		printf(
			'<button type="button" class="button button-primary" data-dcc-print hidden>%s</button>',
			esc_html__( 'Print', 'dantian-course-cadence' )
		);
		printf(
			'<p class="dcc-print-view__hint">%s</p>',
			esc_html__( "Use your browser's Print command (Ctrl+P, or Cmd+P on a Mac) to print this report.", 'dantian-course-cadence' )
		);
		echo '</header>';

		echo '<main class="dcc-settings-page dcc-print-view__report">';
		printf( '<h1>%s</h1>', esc_html( $title ) );
		echo '<p class="dcc-print-view__meta">';
		if ( '' !== $tab_label ) {
			printf( '<span>%s</span> · ', esc_html( $tab_label ) );
		}
		printf(
			'<span>%s</span> · <span>%s</span>',
			esc_html( get_bloginfo( 'name' ) ),
			esc_html(
				sprintf(
					/* translators: %s: date and time the print view was generated (site time). */
					__( 'Generated %s', 'dantian-course-cadence' ),
					(string) $generated
				)
			)
		);
		echo '</p>';
		$this->render_report( $report, $tab );
		echo '</main>';

		wp_script_modules()->print_import_map();
		wp_script_modules()->print_enqueued_script_modules();
		echo "\n</body>\n</html>\n";
	}
}
