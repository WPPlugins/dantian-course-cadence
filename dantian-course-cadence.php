<?php
/**
 * Plugin Name: Dantian Course Cadence
 * Plugin URI: https://studio.dantianhealth.com.au/plugins/course-cadence/
 * Description: Plan, schedule, and deliver structured weekly guidance for cohort courses. Integrates with Tutor LMS and LifterLMS, or runs standalone.
 * Version: 1.1.0
 * Author: Dantian Health Digital Wellness
 * Author URI: https://studio.dantianhealth.com.au
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: dantian-course-cadence
 * Domain Path: /languages
 * Requires at least: 6.7
 * Requires PHP: 8.0
 *
 * @package DantianCourseCadence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'DHCC_PLUGIN_FILE' ) ) {
	define( 'DHCC_PLUGIN_FILE', __FILE__ );
}

if ( ! defined( 'DHCC_PLUGIN_DIR' ) ) {
	define( 'DHCC_PLUGIN_DIR', __DIR__ );
}

if ( ! defined( 'DHCC_PLUGIN_VERSION' ) ) {
	define( 'DHCC_PLUGIN_VERSION', '1.1.0' );
}

if ( ! defined( 'DHCC_PLUGIN_SLUG' ) ) {
	define( 'DHCC_PLUGIN_SLUG', 'dantian-course-cadence' );
}

/**
 * Plugin database schema version. Stored in the autoloaded `dhcc_db_version`
 * option; a stored version below it (or none) triggers a one-time install/upgrade in
 * Plugin::check_database_tables(). A stored version at or above it is current.
 *
 * v1 (2026-11-11): the schema create_tables() declares, the baseline for WordPress.org.
 * v2 (2026-11-16): `prompt_type` on dhcc_prompts and dhcc_prompt_versions (Session plan /
 *                  Notice, phase B D-21). dbDelta adds it; no data step (D-22).
 *                  Also (2026-11-17, still unreleased v2): `session_id`, `session_type`,
 *                  `session_date`, `session_state` on dhcc_prompts (session-linked prompts,
 *                  D-04′/D-30). All NULL for an unlinked prompt; no data step.
 */
if ( ! defined( 'DHCC_DB_VERSION' ) ) {
	define( 'DHCC_DB_VERSION', 2 );
}

require_once DHCC_PLUGIN_DIR . '/src/php/Autoloader.php';
DantianCourseCadence\Autoloader::register();

register_activation_hook( DHCC_PLUGIN_FILE, [ 'DantianCourseCadence\\Activation', 'activate' ] );
register_deactivation_hook( DHCC_PLUGIN_FILE, [ 'DantianCourseCadence\\Deactivation', 'run' ] );

DantianCourseCadence\Plugin::get_instance();
