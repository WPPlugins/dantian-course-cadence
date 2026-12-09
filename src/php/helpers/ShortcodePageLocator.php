<?php
/**
 * Shortcode Page Locator
 *
 * Finds the published pages that host one of the plugin's shortcodes, so a page-URL setting
 * left blank (the default on a fresh install) can still resolve to the real page.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ShortcodePageLocator
 */
final class ShortcodePageLocator {

	/**
	 * Published pages for the current request; null until first read.
	 *
	 * @var array<int,\WP_Post>|null
	 */
	private static ?array $pages = null;

	/**
	 * Forget the memoised page list (a new page was published mid-request, or a test needs a clean read).
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$pages = null;
	}

	/**
	 * Find published pages whose content embeds the given shortcode.
	 *
	 * Cross-links the guidance / preferences page-URL settings, and the email footer's
	 * preferences link, to the page that actually hosts the shortcode (F-2, PRIV-M1). The posts
	 * table is read with get_posts() — not a raw query, since posts are available through
	 * WP_Query — bounded to a sane page count, then matched with get_shortcode_regex().
	 *
	 * Detection deliberately does NOT use has_shortcode(): that helper returns false unless the
	 * tag is *registered* in the current request, and the plugin registers its shortcodes
	 * frontend-only (see init.php — `! is_admin() || ajax`), so on an admin Settings render or a
	 * cron email dispatch `dhcc_student` is unregistered and has_shortcode() always returns false.
	 * get_shortcode_regex( [ $tag ] ) builds the pattern from the tag name alone, independent of
	 * registration. The page list is memoised for the request so every caller shares a single
	 * read. Results keep title order.
	 *
	 * @param string $tag Shortcode tag (e.g. 'dhcc_student').
	 * @return array<int,array{id:int,title:string,url:string}>
	 */
	public static function find( string $tag ): array {
		if ( null === self::$pages ) {
			// Bounded to 100: a convenience auto-detect, not a coverage guarantee.
			// On the rare site with more published pages the URL setting stays manually
			// editable, so it degrades gracefully rather than scanning unbounded.
			self::$pages = get_posts(
				[
					'post_type'              => 'page',
					'post_status'            => 'publish',
					'posts_per_page'         => 100,
					'orderby'                => 'title',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					// Only post_content, post_title and the permalink are read: skip the meta and term priming queries.
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'suppress_filters'       => false,
				]
			);
		}

		$found = [];
		foreach ( self::$pages as $page ) {
			if ( ! self::hosts( $page, $tag ) ) {
				continue;
			}
			$permalink = get_permalink( $page );
			if ( $permalink ) {
				$found[] = [
					'id'    => (int) $page->ID,
					'title' => $page->post_title,
					'url'   => $permalink,
				];
			}
		}

		return $found;
	}

	/**
	 * Whether a post's content embeds the given shortcode.
	 *
	 * Registration-independent match for the tag (handles attributes and escaped [[...]]). See
	 * find() for why has_shortcode() is unusable here: the plugin's shortcodes are not
	 * registered on admin screens or in cron.
	 *
	 * @param \WP_Post $post Post to inspect.
	 * @param string   $tag  Shortcode tag (e.g. 'dhcc_student').
	 * @return bool
	 */
	public static function hosts( \WP_Post $post, string $tag ): bool {
		$pattern = '/' . get_shortcode_regex( [ $tag ] ) . '/';
		return 1 === preg_match( $pattern, (string) $post->post_content );
	}
}
