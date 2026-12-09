<?php
/**
 * Admin Settings Page Template
 *
 * @package DantianCourseCadence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Wrapped in an IIFE so these template locals are function-scope, not file-scope —
// PHPCS's PrefixAllGlobals sniff (Plugin Check's included) can no longer flag them
// as unprefixed globals, since they never are ones. See DECISIONS 2026-06-09.
( static function () {
	$dhcc_base_url    = admin_url( 'admin.php?page=dantian-course-cadence-settings' );
	$dhcc_current_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'schedule'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selector.

	$dhcc_tabs = [
		'schedule'   => [
			'label'    => __( 'Schedule', 'dantian-course-cadence' ),
			'page_key' => 'dhcc_settings_schedule',
		],
		'email'      => [
			'label'    => __( 'Emails', 'dantian-course-cadence' ),
			'page_key' => 'dhcc_settings_email',
		],
		'workflow'   => [
			'label'    => __( 'Workflow', 'dantian-course-cadence' ),
			'page_key' => 'dhcc_settings_workflow',
		],
		'appearance' => [
			'label'    => __( 'Appearance', 'dantian-course-cadence' ),
			'page_key' => 'dhcc_settings_appearance',
		],
		'system'     => [
			'label'    => __( 'System', 'dantian-course-cadence' ),
			'page_key' => 'dhcc_settings_system',
		],
	];

	// Legacy tab slugs are remapped to their new home so old bookmarks still resolve. (`testing` is not
	// here: it moved to another screen and is redirected on admin_init by
	// SettingsService::redirect_legacy_testing_tab(), since a template cannot redirect.)
	$dhcc_legacy_tab_map = [
		'digest' => 'email',   // Admin Digest folded into Emails (W5).
	];
	if ( isset( $dhcc_legacy_tab_map[ $dhcc_current_tab ] ) ) {
		$dhcc_current_tab = $dhcc_legacy_tab_map[ $dhcc_current_tab ];
	}

	if ( ! array_key_exists( $dhcc_current_tab, $dhcc_tabs ) ) {
		$dhcc_current_tab = 'schedule';
	}

	$dhcc_active_tab = $dhcc_tabs[ $dhcc_current_tab ];
	?>
	<a href="#dcc-main-content" class="dcc-skip-link dcc-sr-only-focusable">
		<?php esc_html_e( 'Skip to main content', 'dantian-course-cadence' ); ?>
	</a>
	<div class="wrap dcc-settings-page" id="dcc-main-content" tabindex="-1">
		<?php \DantianCourseCadence\AdminPageHelpers::render_breadcrumb( __( 'Settings', 'dantian-course-cadence' ) ); ?>
		<h1><?php esc_html_e( 'Settings', 'dantian-course-cadence' ); ?></h1>

		<?php
		// R2-4: confirm the save. options.php redirects back with
		// settings-updated=true; without this notice the save is silent (and
		// inconsistent with "Class saved." elsewhere in the plugin).
		// 2E-019: the page reloads with focus on the document, so the confirmation is a
		// focusable notice that takes focus through the HTML autofocus attribute (no script
		// is loaded on Settings). Real errors keep going through settings_errors() below.
		if ( isset( $_GET['settings-updated'] ) && empty( get_settings_errors( 'dhcc_settings_messages' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by options.php redirect.
			?>
			<div id="dcc-settings-saved" class="notice notice-success inline" tabindex="-1" autofocus>
				<p><?php esc_html_e( 'Settings saved.', 'dantian-course-cadence' ); ?></p>
			</div>
			<?php
		}
		settings_errors( 'dhcc_settings_messages' );
		?>

		<?php
		// R-09: the go-live checklist is driven by SetupProgress (one source shared with
		// Overview) and disappears once every step is done.
		require_once DHCC_PLUGIN_DIR . '/src/php/services/SetupProgress.php';
		if ( 'schedule' === $dhcc_current_tab && ! \DantianCourseCadence\SetupProgress::is_complete() ) :
			?>
			<div class="notice notice-info dcc-quickstart-notice">
				<p><strong><?php esc_html_e( 'Quick start:', 'dantian-course-cadence' ); ?></strong>
				<?php esc_html_e( "Here's how to go live:", 'dantian-course-cadence' ); ?></p>
				<ol class="dcc-quickstart-list">
					<?php \DantianCourseCadence\SetupProgress::render_items(); ?>
				</ol>
			</div>
		<?php endif; ?>

		<nav class="dcc-settings-tabs" aria-label="<?php esc_attr_e( 'Settings sections', 'dantian-course-cadence' ); ?>">
			<?php foreach ( $dhcc_tabs as $dhcc_slug => $dhcc_tab ) : ?>
				<a
					href="<?php echo esc_url( add_query_arg( 'tab', $dhcc_slug, $dhcc_base_url ) ); ?>"
					class="dcc-settings-tab<?php echo esc_attr( $dhcc_current_tab === $dhcc_slug ? ' dcc-settings-tab--active' : '' ); ?>"
					<?php
					if ( $dhcc_current_tab === $dhcc_slug ) {
						echo 'aria-current="page"';
					}
					?>
				>
					<?php echo esc_html( $dhcc_tab['label'] ); ?>
				</a>
			<?php endforeach; ?>
		</nav>

		<div class="dcc-settings-tab-body">
			<div class="dcc-settings-panel">
				<form method="post" action="options.php">
					<?php
					// R2-1: each tab posts ONLY its own option group. Posting a shared
					// group made options.php reset every option absent from this form.
					settings_fields( $dhcc_active_tab['page_key'] );
					?>

					<?php if ( 'email' === $dhcc_current_tab ) : ?>
						<h2><?php esc_html_e( 'Email Settings', 'dantian-course-cadence' ); ?></h2>
						<?php
						// W5/FR-UX-005: the Emails tab groups its fields into native
						// <details> collapsibles (no JS, keyboard-accessible). Only the
						// first ("Delivery") is open on load.
						//
						// Section ids, titles and description callbacks have ONE source:
						// the registration in SettingsService::register_settings(). This
						// template presents them exactly as core's do_settings_sections()
						// does — title, then description callback, then the fields — and
						// never keeps a second copy of that metadata.
						global $wp_settings_sections;
						$dhcc_email_sections = isset( $wp_settings_sections['dhcc_settings_email'] )
							? (array) $wp_settings_sections['dhcc_settings_email']
							: [];

						// Presentation-only: which collapsibles start expanded. A section
						// absent from this map is closed on load.
						$dhcc_email_open = [
							// UXR-05: the delivery choice leads the tab, so it opens.
							'dhcc_email_delivery_section' => true,
							// R2-5: quick-start step 6 depends on the guidance-URL field
							// in this group — auto-expand while either setup-critical URL
							// is unset so a doc-following user can see the field.
							'dhcc_email_prefs_section'    => '' === (string) get_option( 'dhcc_student_guidance_url', '' )
								|| '' === (string) get_option( 'dhcc_email_prefs_url', '' ),
						];

						foreach ( $dhcc_email_sections as $dhcc_section ) :
							?>
							<details class="dcc-settings-collapsible"
								<?php
								if ( ! empty( $dhcc_email_open[ $dhcc_section['id'] ] ) ) {
									echo ' open';
								}
								?>
							>
								<summary><h3 class="dcc-settings-collapsible__title"><?php echo esc_html( $dhcc_section['title'] ); ?></h3></summary>
								<?php
								// Core's do_settings_sections() runs the registered description
								// callback here; without this the callbacks are dead code. The wrapper
								// insets it to match the table cells and is hidden (:empty) when the
								// callback prints nothing, so it must not hold any whitespace.
								echo '<div class="dcc-settings-collapsible__description">';
								if ( ! empty( $dhcc_section['callback'] ) ) {
									call_user_func( $dhcc_section['callback'], $dhcc_section );
								}
								echo '</div>';
								?>
								<table class="form-table" role="presentation">
									<tbody>
										<?php do_settings_fields( 'dhcc_settings_email', $dhcc_section['id'] ); ?>
									</tbody>
								</table>
							</details>
						<?php endforeach; ?>
					<?php else : ?>
						<?php do_settings_sections( $dhcc_active_tab['page_key'] ); ?>
					<?php endif; ?>

					<?php submit_button( __( 'Save Settings', 'dantian-course-cadence' ) ); ?>
				</form>
			</div>
		</div>
	</div>
	<?php
} )();
