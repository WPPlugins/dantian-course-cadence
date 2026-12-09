<?php
/**
 * Page Link
 *
 * The single rule for every page-URL setting: the stored value wins, else the first published
 * page that hosts the matching shortcode.
 *
 * Three settings point at plugin pages (student guidance, trainer editor, email preferences).
 * Each is only ever filled by saving Settings -> Emails, so on a fresh install each is blank
 * while the page already exists. This class holds the one place that decides which URL a reader
 * (an email link, a notice, a settings field) uses, so no setting is left with its own rule.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/ShortcodePageLocator.php';

/**
 * Class PageLink
 */
final class PageLink {

	/**
	 * Page key => the option holding its URL and its shortcode tag.
	 *
	 * @var array<string,array{option:string,tag:string}>
	 */
	private const PAGES = [
		'student' => [
			'option' => 'dhcc_student_guidance_url',
			'tag'    => 'dhcc_student',
		],
		'trainer' => [
			'option' => 'dhcc_trainer_edit_url',
			'tag'    => 'dhcc_trainer_edit',
		],
		'prefs'   => [
			'option' => 'dhcc_email_prefs_url',
			'tag'    => 'dhcc_email_prefs',
		],
	];

	/**
	 * Request memo: URL => the post ID it resolves to (0 when it resolves to no post).
	 *
	 * Only the rewrite-rule lookup is memoised; the post's status is read live (from the object
	 * cache) so a page published or unpublished mid-request is never judged stale.
	 *
	 * @var array<string,int>
	 */
	private static array $resolved = [];

	/**
	 * Forget the request memo (tests, and a caller that has just changed permalinks).
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$resolved = [];
	}

	/**
	 * The first published page that hosts the page's shortcode.
	 *
	 * The page list is memoised per request by ShortcodePageLocator, so a caller that runs per
	 * recipient (an email link) shares one read of the posts table.
	 *
	 * @param string $key 'student', 'trainer' or 'prefs'.
	 * @return array{id:int,title:string,url:string}|null Null when no such page exists.
	 */
	public static function detected( string $key ): ?array {
		if ( ! isset( self::PAGES[ $key ] ) ) {
			return null;
		}

		$pages = ShortcodePageLocator::find( self::PAGES[ $key ]['tag'] );
		return $pages[0] ?? null;
	}

	/**
	 * The URL a reader should use for a page: the stored setting, else the detected page.
	 *
	 * The stored value always wins; the page is looked up only when the setting is blank.
	 *
	 * @param string $key 'student', 'trainer' or 'prefs'.
	 * @return string URL, or empty string when neither a setting nor a hosting page exists.
	 */
	public static function url( string $key ): string {
		if ( ! isset( self::PAGES[ $key ] ) ) {
			return '';
		}

		$stored = (string) get_option( self::PAGES[ $key ]['option'], '' );
		if ( '' !== $stored ) {
			return $stored;
		}

		$page = self::detected( $key );
		return null === $page ? '' : $page['url'];
	}

	/**
	 * Whether a page URL leads a reader to something they can open.
	 *
	 * A URL that resolves to a post is viewable only when that post is publicly viewable (a draft,
	 * private, pending or trashed page is not). A URL that resolves to no post is an external or
	 * page-builder address the plugin cannot inspect, so it is trusted. An empty URL is not viewable.
	 *
	 * @param string $url Page URL.
	 * @return bool
	 */
	public static function is_publicly_viewable_url( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}

		if ( ! isset( self::$resolved[ $url ] ) ) {
			self::$resolved[ $url ] = url_to_postid( $url );
		}
		if ( 0 === self::$resolved[ $url ] ) {
			return true;
		}

		$post = get_post( self::$resolved[ $url ] );
		return $post instanceof \WP_Post && is_post_publicly_viewable( $post );
	}
}
