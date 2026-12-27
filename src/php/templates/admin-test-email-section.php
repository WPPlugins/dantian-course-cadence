<?php
/**
 * Test Email Section Template
 *
 * @package DantianCourseCadence
 * @var array $dhcc_courses List of available courses
 * @var array $all_students List of all enrolled students
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Wrapped in an IIFE so these template locals are function-scope, not file-scope —
// PHPCS's PrefixAllGlobals sniff (Plugin Check's included) can no longer flag them
// as unprefixed globals, since they never are ones. See DECISIONS 2026-06-09.
( static function ( array $data ) {
	// R-10: $dhcc_labels carries the entity noun ("Class" / "Course") from the active provider.
	// R-23c: $dhcc_timelined holds the IDs of classes that have a timeline; any other class can never send.
	$dhcc_courses      = $data['courses'] ?? [];
	$dhcc_timelined    = $data['courses_with_timeline'] ?? [];
	$dhcc_labels       = \DantianCourseCadence\CourseHelper::labels();
	$dhcc_current_date = current_time( 'Y-m-d' );
	?>
	<div class="dcc-test-email-section">
		<h3><?php echo esc_html( $dhcc_labels['test_single'] ); ?></h3>
		<p><?php echo esc_html( $dhcc_labels['test_single_help'] ); ?></p>
	
		<div id="dcc-single-test-form">
			<div class="dcc-form-row">
				<label for="dcc-test-course"><?php echo esc_html( $dhcc_labels['select_label'] ); ?></label>
				<select id="dcc-test-course">
					<option value=""><?php echo esc_html( $dhcc_labels['select_item'] ); ?></option>
					<?php foreach ( $dhcc_courses as $dhcc_course ) : ?>
						<?php $dhcc_has_timeline = in_array( (int) $dhcc_course->ID, $dhcc_timelined, true ); ?>
						<option value="<?php echo esc_attr( $dhcc_course->ID ); ?>"<?php disabled( ! $dhcc_has_timeline ); ?>>
							<?php
							echo esc_html( $dhcc_course->post_title );
							if ( ! $dhcc_has_timeline ) {
								echo esc_html( ' ' . __( '— no timeline', 'dantian-course-cadence' ) );
							}
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="dcc-form-row" id="dcc-audience-row" style="display:none;">
				<label for="dcc-test-audience"><?php esc_html_e( 'Email Type:', 'dantian-course-cadence' ); ?></label>
				<select id="dcc-test-audience" data-admin-id="<?php echo esc_attr( (string) get_current_user_id() ); ?>" data-admin-label="<?php esc_attr_e( 'Send to me (admin)', 'dantian-course-cadence' ); ?>">
					<option value="student"><?php esc_html_e( 'Student Guidance', 'dantian-course-cadence' ); ?></option>
					<option value="trainer"><?php esc_html_e( 'Trainer Guidance', 'dantian-course-cadence' ); ?></option>
				</select>
			</div>

			<div class="dcc-form-row" id="dcc-student-row" style="display:none;">
				<label for="dcc-test-student"><?php esc_html_e( 'Select Recipient:', 'dantian-course-cadence' ); ?></label>
				<select id="dcc-test-student">
					<option value=""><?php esc_html_e( 'Loading…', 'dantian-course-cadence' ); ?></option>
				</select>
			</div>

			<div class="dcc-form-row" id="dcc-date-row" style="display:none;">
				<label for="dcc-test-date"><?php esc_html_e( 'Test Date:', 'dantian-course-cadence' ); ?></label>
				<input type="date" id="dcc-test-date" value="<?php echo esc_attr( $dhcc_current_date ); ?>">
			</div>

		<button type="button" id="dcc-send-single-test" class="button button-primary" disabled aria-describedby="dcc-single-test-message" data-label="<?php esc_attr_e( 'Send Test Email', 'dantian-course-cadence' ); ?>">
				<?php esc_html_e( 'Send Test Email', 'dantian-course-cadence' ); ?>
			</button>
			<div id="dcc-single-test-message" class="dcc-test-message"></div>
		</div>

		<hr class="dcc-test-email-divider">

		<h3><?php esc_html_e( 'Test Combined Email', 'dantian-course-cadence' ); ?></h3>
		<p><?php esc_html_e( 'Send a test email showing prompts from every enrolment a student has, combined into one email (as students would receive it).', 'dantian-course-cadence' ); ?></p>
	
		<div id="dcc-all-courses-test-form">
			<div class="dcc-form-row">
				<label for="dcc-test-all-student"><?php esc_html_e( 'Select Student:', 'dantian-course-cadence' ); ?></label>
				<select id="dcc-test-all-student">
					<option value=""><?php esc_html_e( 'Select a student', 'dantian-course-cadence' ); ?></option>
				</select>
				<span class="spinner" id="dcc-students-spinner" style="float:none;margin:0 10px;display:none;"></span>
			</div>

			<div class="dcc-form-row">
				<label for="dcc-test-all-date"><?php esc_html_e( 'Test Date:', 'dantian-course-cadence' ); ?></label>
				<input type="date" id="dcc-test-all-date" value="<?php echo esc_attr( $dhcc_current_date ); ?>">
			</div>

		<button type="button" id="dcc-send-all-test" class="button button-primary" disabled aria-describedby="dcc-all-test-message" data-label="<?php esc_attr_e( 'Send Combined Test Email', 'dantian-course-cadence' ); ?>">
				<?php esc_html_e( 'Send Combined Test Email', 'dantian-course-cadence' ); ?>
			</button>
			<div id="dcc-all-test-message" class="dcc-test-message"></div>
		</div>
	</div>
	<?php
} )( $data );
