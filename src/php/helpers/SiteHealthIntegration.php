<?php
/**
 * WordPress Site Health integration for Course Cadence.
 *
 * Registers diagnostic tests in Tools → Site Health to surface
 * configuration issues (missing tables, disabled cron, missing dependency).
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site health integration.
 */
final class SiteHealthIntegration {

	/**
	 * Register Site Health hooks.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', [ $this, 'register_tests' ] );
	}

	/**
	 * Add plugin-specific tests to the Site Health page.
	 *
	 * @param array $tests Existing tests.
	 * @return array Modified tests.
	 */
	public function register_tests( array $tests ): array {
		$tests['direct']['dhcc_tutor_active'] = [
			'label' => __( 'LMS dependency', 'dantian-course-cadence' ),
			'test'  => [ $this, 'test_tutor_active' ],
		];

		$tests['direct']['dhcc_database_tables'] = [
			'label' => __( 'Course Cadence database tables', 'dantian-course-cadence' ),
			'test'  => [ $this, 'test_database_tables' ],
		];

		$tests['direct']['dhcc_cron_scheduled'] = [
			'label' => __( 'Course Cadence cron event scheduled', 'dantian-course-cadence' ),
			'test'  => [ $this, 'test_cron_scheduled' ],
		];

		return $tests;
	}

	/**
	 * Test: Tutor LMS is active.
	 *
	 * @return array Test result.
	 */
	public function test_tutor_active(): array {
		$provider = Providers\LmsProviderRegistry::active();
		$label    = $provider ? $provider->get_label() : __( 'LMS', 'dantian-course-cadence' );

		$result = [
			'label'       => sprintf(
				/* translators: %s: LMS provider name, e.g. 'Tutor LMS' */
				__( '%s is active', 'dantian-course-cadence' ),
				$label
			),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Course Cadence', 'dantian-course-cadence' ),
				'color' => 'blue',
			],
			'description' => sprintf(
				'<p>%s</p>',
				sprintf(
					/* translators: %s: LMS provider name */
					esc_html__( '%s is installed and active. Course Cadence can function normally.', 'dantian-course-cadence' ),
					esc_html( $label )
				)
			),
			'test'        => 'dhcc_tutor_active',
		];

		if ( null === $provider || ! $provider->is_available() ) {
			$result['status']      = 'critical';
			$result['label']       = __( 'No supported LMS active', 'dantian-course-cadence' );
			$result['description'] = sprintf(
				'<p>%s</p>',
				esc_html__( 'No course source is available. Course Cadence needs Tutor LMS, LifterLMS or its built-in Classes.', 'dantian-course-cadence' )
			);
			$result['actions']     = sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'plugins.php' ) ),
				esc_html__( 'Manage Plugins', 'dantian-course-cadence' )
			);
		}

		return $result;
	}

	/**
	 * Test: All required database tables exist.
	 *
	 * @return array Test result.
	 */
	public function test_database_tables(): array {
		global $wpdb;

		$tables = DatabaseHelper::get_all_tables();

		// Every plugin table is `{prefix}dhcc_…`, so one escaped prefix probe lists them all.
		$found = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'dhcc_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SHOW TABLES is a one-time schema check; caching and query caching are not applicable.
		$found = array_flip( $found );

		$missing = [];
		foreach ( $tables as $key => $table_name ) {
			if ( ! isset( $found[ $table_name ] ) ) {
				$missing[] = $key;
			}
		}

		$result = [
			'label'       => __( 'All Course Cadence database tables exist', 'dantian-course-cadence' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Course Cadence', 'dantian-course-cadence' ),
				'color' => 'blue',
			],
			'description' => sprintf(
				'<p>%s</p>',
				sprintf(
					/* translators: %d: number of tables */
					esc_html__( 'All %d required database tables are present.', 'dantian-course-cadence' ),
					count( $tables )
				)
			),
			'test'        => 'dhcc_database_tables',
		];

		if ( ! empty( $missing ) ) {
			$result['status']      = 'critical';
			$result['label']       = __( 'Course Cadence database tables are missing', 'dantian-course-cadence' );
			$result['description'] = sprintf(
				'<p>%s</p><p><code>%s</code></p>',
				esc_html__( 'The following required tables are missing. Try deactivating and reactivating the plugin:', 'dantian-course-cadence' ),
				esc_html( implode( ', ', $missing ) )
			);
			$result['actions']     = sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'plugins.php' ) ),
				esc_html__( 'Manage Plugins', 'dantian-course-cadence' )
			);
		}

		return $result;
	}

	/**
	 * Test: Weekly email cron event is scheduled.
	 *
	 * @return array Test result.
	 */
	public function test_cron_scheduled(): array {
		$next_run = wp_next_scheduled( 'dantian_course_cadence_weekly_guidance_dispatch' );

		$result = [
			'label'       => __( 'Course Cadence weekly email cron is scheduled', 'dantian-course-cadence' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Course Cadence', 'dantian-course-cadence' ),
				'color' => 'blue',
			],
			'description' => sprintf(
				'<p>%s</p>',
				$next_run
					? sprintf(
						// An overdue event keeps its past time until WP-Cron starts it: never "next".
						$next_run <= time()
							/* translators: %s: date and time the run was due */
							? esc_html__( 'The weekly email dispatch is scheduled. Due since %s: it starts the next time WordPress runs its scheduled tasks.', 'dantian-course-cadence' )
							/* translators: %s: next run date */
							: esc_html__( 'The weekly email dispatch is scheduled. Next run: %s.', 'dantian-course-cadence' ),
						esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_run ) )
					)
					: esc_html__( 'The weekly email dispatch cron event is scheduled.', 'dantian-course-cadence' )
			),
			'test'        => 'dhcc_cron_scheduled',
		];

		if ( ! $next_run ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Course Cadence weekly email cron is not scheduled', 'dantian-course-cadence' );
			$result['description'] = sprintf(
				'<p>%s</p>',
				esc_html__( 'No upcoming email dispatch cron event was found. This may be normal if no active timelines exist. Try deactivating and reactivating the plugin to reschedule.', 'dantian-course-cadence' )
			);
			$result['actions']     = sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'plugins.php' ) ),
				esc_html__( 'Manage Plugins', 'dantian-course-cadence' )
			);
		}

		return $result;
	}
}
