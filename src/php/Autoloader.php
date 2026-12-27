<?php
/**
 * Loads canonical namespaced plugin classes.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Autoloader.
 */
final class Autoloader {
	/**
	 * Register namespace autoloader.
	 */
	public static function register(): void {
		spl_autoload_register( [ __CLASS__, 'autoload' ] );
	}

	/**
	 * Autoload namespaced plugin classes.
	 *
	 * @param string $class_name Requested class name.
	 */
	private static function autoload( string $class_name ): void {
		$namespaced_prefix = 'DantianCourseCadence\\';
		if ( strncmp( $class_name, $namespaced_prefix, strlen( $namespaced_prefix ) ) !== 0 ) {
			return;
		}

		$class_map   = self::class_map();
		$short_class = substr( $class_name, strlen( $namespaced_prefix ) );
		if ( ! isset( $class_map[ $short_class ] ) ) {
			return;
		}

		self::load_class( $namespaced_prefix . $short_class, DHCC_PLUGIN_DIR . $class_map[ $short_class ] );
	}

	/**
	 * Load class declaration file for a namespaced class.
	 *
	 * @param string $namespaced_class Canonical namespaced class name.
	 * @param string $file_path Absolute file path for class declaration.
	 */
	private static function load_class( string $namespaced_class, string $file_path ): void {
		if ( ! class_exists( $namespaced_class, false ) ) {
			require_once $file_path;
		}
	}

	/**
	 * Return namespaced class map to file.
	 *
	 * @return array<string, string>
	 */
	private static function class_map(): array {
		return [
			'Activation'                          => '/src/php/Activation.php',
			'AdminPreview'                        => '/src/php/services/renderers/AdminPreview.php',
			'AdminPrintView'                      => '/src/php/services/AdminPrintView.php',
			'AdminService'                        => '/src/php/services/AdminService.php',
			'AjaxSecurity'                        => '/src/php/helpers/AjaxSecurity.php',
			'AssetHelper'                         => '/src/php/helpers/AssetHelper.php',
			'AuditRepository'                     => '/src/php/repositories/AuditRepository.php',
			'AuditService'                        => '/src/php/services/AuditService.php',
			'BaseShortcodeRenderer'               => '/src/php/services/renderers/BaseShortcodeRenderer.php',
			'CacheService'                        => '/src/php/services/CacheService.php',
			'Contracts\\LmsProviderInterface'     => '/src/php/contracts/LmsProviderInterface.php',
			'CourseHelper'                        => '/src/php/helpers/CourseHelper.php',
			'CourseRef'                           => '/src/php/helpers/CourseRef.php',
			'CourseYearResolver'                  => '/src/php/services/CourseYearResolver.php',
			'CourseStudentsAjaxHandler'           => '/src/php/ajax/CourseStudentsAjaxHandler.php',
			'CronScheduler'                       => '/src/php/helpers/CronScheduler.php',
			'CronService'                         => '/src/php/services/CronService.php',
			'DatabaseHelper'                      => '/src/php/helpers/DatabaseHelper.php',
			'DateHelper'                          => '/src/php/helpers/DateHelper.php',
			'Deactivation'                        => '/src/php/Deactivation.php',
			'DispatchAlertService'                => '/src/php/services/DispatchAlertService.php',
			'EmailPrefsLink'                      => '/src/php/helpers/EmailPrefsLink.php',
			'EmailPrefsShortcodeRenderer'         => '/src/php/services/renderers/EmailPrefsShortcodeRenderer.php',
			'EmailSectionRenderer'                => '/src/php/services/renderers/EmailSectionRenderer.php',
			'EmailService'                        => '/src/php/services/EmailService.php',
			'EmailTrackingRepository'             => '/src/php/repositories/EmailTrackingRepository.php',
			'EmailTrackingService'                => '/src/php/services/EmailTrackingService.php',
			'EnrollmentService'                   => '/src/php/services/EnrollmentService.php',
			'HeadingLevel'                        => '/src/php/helpers/HeadingLevel.php',
			'LessonDurationService'               => '/src/php/services/LessonDurationService.php',
			'Logger'                              => '/src/php/helpers/Logger.php',
			'OptionLock'                          => '/src/php/helpers/OptionLock.php',
			'OutputKses'                          => '/src/php/helpers/OutputKses.php',
			'PageLink'                            => '/src/php/helpers/PageLink.php',
			'PendingCatchupPanel'                 => '/src/php/services/PendingCatchupPanel.php',
			'PendingCatchupJobService'            => '/src/php/services/PendingCatchupJobService.php',
			'PlaceholderHelper'                   => '/src/php/helpers/PlaceholderHelper.php',
			'PrivacyDisclosure'                   => '/src/php/services/PrivacyDisclosure.php',
			'Plugin'                              => '/src/php/init.php',
			'PromptContent'                       => '/src/php/helpers/PromptContent.php',
			'PromptEditRepository'                => '/src/php/repositories/PromptEditRepository.php',
			'PromptEditService'                   => '/src/php/services/PromptEditService.php',
			'PromptRepository'                    => '/src/php/repositories/PromptRepository.php',
			'PromptService'                       => '/src/php/services/PromptService.php',
			'Native\\NativeClassesAdminPage'      => '/src/php/native/NativeClassesAdminPage.php',
			'Native\\NativeClassesRestController' => '/src/php/native/NativeClassesRestController.php',
			'Native\\NativeClassRepository'       => '/src/php/native/NativeClassRepository.php',
			'Native\\NativeClassService'          => '/src/php/native/NativeClassService.php',
			'Native\\SharedClassSchema'           => '/src/php/native/SharedClassSchema.php',
			'Providers\\LifterLmsProvider'        => '/src/php/providers/LifterLmsProvider.php',
			'Providers\\LmsCourseVocabulary'      => '/src/php/providers/LmsCourseVocabulary.php',
			'Providers\\LmsProviderRegistry'      => '/src/php/providers/LmsProviderRegistry.php',
			'Providers\\NativeProvider'           => '/src/php/providers/NativeProvider.php',
			'Providers\\TutorLmsProvider'         => '/src/php/providers/TutorLmsProvider.php',
			'RequestInput'                        => '/src/php/helpers/RequestInput.php',
			'RestController'                      => '/src/php/rest/RestController.php',
			'RestNamespace'                       => '/src/php/rest/RestNamespace.php',
			'SendNowPanel'                        => '/src/php/services/SendNowPanel.php',
			'SendNowRestController'               => '/src/php/rest/SendNowRestController.php',
			'SendNowService'                      => '/src/php/services/SendNowService.php',
			'SessionAllocation'                   => '/src/php/services/SessionAllocation.php',
			'SessionDriftService'                 => '/src/php/services/SessionDriftService.php',
			'SessionFlagPanel'                    => '/src/php/services/SessionFlagPanel.php',
			'SessionLinkRestController'           => '/src/php/rest/SessionLinkRestController.php',
			'SessionLinkService'                  => '/src/php/services/SessionLinkService.php',
			'SettingsService'                     => '/src/php/services/SettingsService.php',
			'SetupProgress'                       => '/src/php/services/SetupProgress.php',
			'ShortcodePageLocator'                => '/src/php/helpers/ShortcodePageLocator.php',
			'ShortcodeService'                    => '/src/php/services/ShortcodeService.php',
			'StoredNames'                         => '/src/php/helpers/StoredNames.php',
			'StudentPageSetup'                    => '/src/php/services/StudentPageSetup.php',
			'TestEmailSender'                     => '/src/php/helpers/TestEmailSender.php',
			'ThisWeekShortcodeRenderer'           => '/src/php/services/renderers/ThisWeekShortcodeRenderer.php',
			'TimelineCopyService'                 => '/src/php/services/TimelineCopyService.php',
			'TimelineRepository'                  => '/src/php/repositories/TimelineRepository.php',
			'TimelineService'                     => '/src/php/services/TimelineService.php',
			'TrainerEditAjaxHandler'              => '/src/php/ajax/TrainerEditAjaxHandler.php',

			'UserBatchLoader'                     => '/src/php/helpers/UserBatchLoader.php',
			'ViewModeAjaxHandler'                 => '/src/php/ajax/ViewModeAjaxHandler.php',
			'WeekLabel'                           => '/src/php/services/renderers/WeekLabel.php',
			'WeeklyDigestProvider'                => '/src/php/services/WeeklyDigestProvider.php',
		];
	}
}
