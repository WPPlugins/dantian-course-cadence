<?php
/**
 * Email Prefs Link
 *
 * The single rule for the "Manage your email preferences" link in a student email footer: the
 * configured page, else the published page hosting the [dhcc_email_prefs] shortcode. The rule
 * itself lives in PageLink, shared with the other page-URL settings.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/PageLink.php';

/**
 * Class EmailPrefsLink
 */
final class EmailPrefsLink {

	/**
	 * The first published page that hosts the preferences shortcode.
	 *
	 * @return array{id:int,title:string,url:string}|null Null when no such page exists.
	 */
	public static function detected_page(): ?array {
		return PageLink::detected( 'prefs' );
	}

	/**
	 * The preferences-page URL emails should link to.
	 *
	 * A fresh install has the page published but `dhcc_email_prefs_url` unset (the setting is only
	 * ever filled by saving Settings -> Emails), and an unset option must not silently drop the
	 * opt-out link from every email. The stored value always wins; the page is looked up only
	 * when it is blank.
	 *
	 * @return string URL, or empty string when neither a setting nor a hosting page exists.
	 */
	public static function url(): string {
		return PageLink::url( 'prefs' );
	}
}
