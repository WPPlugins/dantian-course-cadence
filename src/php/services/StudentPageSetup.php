<?php
/**
 * Student guidance page setup (R-03).
 *
 * Weekly emails carry a "View online" link only when `dhcc_student_guidance_url` is saved
 * (GuidanceLink reads nothing else), and that link only helps a student when it opens a page
 * that renders the guidance. This class owns that proof for the go-live checklist, and the
 * checklist's "Create student page" action (RULINGS J4).
 *
 * Request: POST admin-post.php?action=dhcc_create_student_page with `_wpnonce` (logged-in only;
 * there is no `nopriv` handler). Needs `manage_options` AND `publish_pages`. The action reuses a
 * published page that already holds the shortcode, else creates ONE draft page holding it, saves
 * the page's URL to the guidance setting and returns to the Overview with a notice. It is a plain
 * form post, so it works without JavaScript.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/helpers/ShortcodePageLocator.php';

/**
 * Student page setup.
 */
final class StudentPageSetup {

	/**
	 * The admin-post action, also the nonce action.
	 */
	public const ACTION = 'dhcc_create_student_page';

	/**
	 * Option holding the student guidance page URL (registered in SettingsService).
	 */
	public const OPTION = 'dhcc_student_guidance_url';

	/**
	 * Canonical student shortcode.
	 */
	public const SHORTCODE = 'dhcc_student';

	/**
	 * Query arg carrying the action's outcome back to the Overview.
	 */
	private const RESULT_ARG = 'dhcc_student_page';

	/**
	 * Query arg carrying the page the outcome is about.
	 */
	private const PAGE_ARG = 'dhcc_page_id';

	/**
	 * Register the logged-in admin-post handler (admin requests only).
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
	}

	/**
	 * Register the publish listener. Call it on every request: the block editor publishes over
	 * REST, where is_admin() is false, so an admin-gated listener would never hear it.
	 *
	 * @return void
	 */
	public function register_publish_listener(): void {
		add_action( 'transition_post_status', [ $this, 'save_permalink_on_publish' ], 10, 3 );
	}

	/**
	 * Replace a draft's `?page_id=N` URL with the real permalink once that page is published.
	 *
	 * A draft has no pretty permalink, so a saved draft URL is the query form. process() now
	 * publishes the page it creates, so this serves a legacy draft or one unpublished by hand. It
	 * rewrites the saved URL once, on the publish transition, and only when it points at the page just published:
	 * an external or builder URL, or another page, is never touched. Nothing is written on read.
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Previous post status.
	 * @param \WP_Post $post       The post changing status.
	 * @return void
	 */
	public function save_permalink_on_publish( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || 'page' !== $post->post_type ) {
			return;
		}

		$saved = trim( (string) get_option( self::OPTION, '' ) );
		if ( '' === $saved || url_to_postid( $saved ) !== $post->ID ) {
			return;
		}

		$permalink = get_permalink( $post );
		if ( false === $permalink || $permalink === $saved ) {
			return;
		}
		self::save_url( $permalink );
	}

	/**
	 * Admin-post entry point: run the action, then return to the Overview.
	 *
	 * @return void
	 */
	public function handle(): void {
		wp_safe_redirect( $this->process() );
		exit;
	}

	/**
	 * Authorise the request, find or create the page, save its URL.
	 *
	 * Split from handle() so the outcome can be tested without ending the process.
	 *
	 * @return string The Overview URL to return to, carrying the outcome.
	 */
	public function process(): string {
		check_admin_referer( self::ACTION );

		if ( ! self::current_user_can_run() ) {
			wp_die(
				esc_html__( 'You do not have permission to create the student guidance page.', 'dantian-course-cadence' ),
				esc_html__( 'Forbidden', 'dantian-course-cadence' ),
				[ 'response' => 403 ]
			);
		}

		$published = self::published_page();
		if ( null !== $published ) {
			self::save_url( $published['url'] );
			return self::result_url( 'existing', $published['id'] );
		}

		// A saved page that holds the shortcode but is not published (a legacy draft from before
		// owner ruling 3, or one unpublished by hand): point at it, never create a second page.
		$draft = self::saved_unpublished_page();
		if ( null !== $draft ) {
			return self::result_url( 'draft', $draft->ID );
		}

		$page_id = wp_insert_post(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_author'  => get_current_user_id(),
				// heading="false": the page title is the one heading (the shortcode's own title would repeat it).
				'post_title'   => __( 'Weekly Guidance', 'dantian-course-cadence' ),
				'post_content' => "<!-- wp:shortcode -->\n[" . self::SHORTCODE . ' heading="false"]' . "\n<!-- /wp:shortcode -->",
			],
			true
		);
		if ( is_wp_error( $page_id ) || 0 === $page_id ) {
			return self::result_url( 'error', 0 );
		}

		$url = get_permalink( $page_id );
		if ( false === $url ) {
			return self::result_url( 'error', 0 );
		}
		self::save_url( $url );

		return self::result_url( 'created', $page_id );
	}

	/**
	 * What the unfinished checklist row offers: use the published page that already holds the
	 * shortcode, else finish (publish) the saved draft, else create a page.
	 *
	 * Computed with the memoised checklist steps, so rendering the row runs no query.
	 *
	 * @return array{kind:string, page_id:int, title:string, edit_url:string}
	 */
	public static function offer(): array {
		// Same precedence as process(): a published page wins over the saved draft.
		$published = self::published_page();
		if ( null !== $published ) {
			return [
				'kind'     => 'use',
				'page_id'  => $published['id'],
				'title'    => $published['title'],
				'edit_url' => '',
			];
		}

		$draft = self::saved_unpublished_page();
		if ( null !== $draft ) {
			return [
				'kind'     => 'publish',
				'page_id'  => $draft->ID,
				'title'    => $draft->post_title,
				'edit_url' => (string) get_edit_post_link( $draft->ID, 'raw' ),
			];
		}

		return [
			'kind'     => 'create',
			'page_id'  => 0,
			'title'    => '',
			'edit_url' => '',
		];
	}

	/**
	 * Render the checklist row's action for an offer() result.
	 *
	 * Nothing renders for a user who may not run the action. The nonce is printed without
	 * wp_nonce_field()'s `id="_wpnonce"`, which would duplicate the Settings form's own.
	 *
	 * @param array{kind:string, page_id:int, title:string, edit_url:string} $offer What to offer.
	 * @return void
	 */
	public static function render_action( array $offer ): void {
		if ( 'publish' === $offer['kind'] ) {
			if ( '' !== $offer['edit_url'] ) {
				printf(
					' <a href="%s">%s</a>',
					esc_url( $offer['edit_url'] ),
					esc_html(
						sprintf(
							/* translators: %s: title of the draft student guidance page */
							__( 'Publish the draft page “%s”', 'dantian-course-cadence' ),
							$offer['title']
						)
					)
				);
			}
			return;
		}

		if ( ! self::current_user_can_run() ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcc-setup-step-action">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		if ( 'use' === $offer['kind'] ) {
			echo '<span>' . esc_html(
				sprintf(
					/* translators: %s: title of a published page that holds the [dhcc_student] shortcode */
					__( 'Found the published page “%s”.', 'dantian-course-cadence' ),
					$offer['title']
				)
			) . '</span> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Use this page', 'dantian-course-cadence' ) . '</button>';
		} else {
			echo '<button type="submit" class="button">' . esc_html__( 'Create student page', 'dantian-course-cadence' ) . '</button>';
		}
		echo '</form>';
	}

	/**
	 * Render the Overview notice reporting the action's outcome.
	 *
	 * @return void
	 */
	public static function render_notice(): void {
		// Read-only outcome flags set by process()'s redirect: they select a message and change nothing.
		$result  = isset( $_GET[ self::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT_ARG ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only outcome flag.
		$page_id = isset( $_GET[ self::PAGE_ARG ] ) ? absint( wp_unslash( $_GET[ self::PAGE_ARG ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only outcome flag.

		if ( '' === $result || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$page = 0 !== $page_id ? get_post( $page_id ) : null;
		if ( $page instanceof \WP_Post && 'page' !== $page->post_type ) {
			$page = null;
		}
		$title = $page instanceof \WP_Post ? $page->post_title : '';
		$edit  = $page instanceof \WP_Post ? (string) get_edit_post_link( $page->ID, 'raw' ) : '';

		switch ( $result ) {
			case 'created':
				$type    = 'success';
				$message = sprintf(
					/* translators: %s: title of the new student guidance page */
					esc_html__( 'Published “%s” and saved it as your Student Guidance Page URL.', 'dantian-course-cadence' ),
					esc_html( $title )
				);
				if ( '' !== $edit ) {
					$message .= ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit it', 'dantian-course-cadence' ) . '</a>';
				}
				break;
			case 'draft':
				$type    = 'info';
				$message = sprintf(
					/* translators: %s: title of the draft page */
					esc_html__( 'Your Student Guidance Page “%s” is still a draft.', 'dantian-course-cadence' ),
					esc_html( $title )
				) . ' ' . ( '' !== $edit
					? '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Publish it to finish this step.', 'dantian-course-cadence' ) . '</a>'
					: esc_html__( 'Publish it to finish this step.', 'dantian-course-cadence' ) );
				break;
			case 'existing':
				$type    = 'success';
				$message = sprintf(
					/* translators: %s: title of the published page */
					esc_html__( 'The published page “%s” is now your Student Guidance Page URL.', 'dantian-course-cadence' ),
					esc_html( $title )
				);
				break;
			case 'error':
				$type    = 'error';
				$message = sprintf(
					/* translators: %s: link to the Emails settings, labelled "Settings → Emails" */
					esc_html__( 'The student page could not be created. Create a page holding the [dhcc_student] shortcode in Pages, then save its address under %s.', 'dantian-course-cadence' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=dantian-course-cadence-settings&tab=email' ) ) . '">' . esc_html__( 'Settings → Emails', 'dantian-course-cadence' ) . '</a>'
				);
				break;
			default:
				return;
		}

		printf(
			'<div class="notice notice-%1$s"><p>%2$s</p></div>',
			esc_attr( $type ),
			wp_kses( $message, [ 'a' => [ 'href' => [] ] ] )
		);
	}

	/**
	 * Whether the saved guidance URL leads students to the guidance.
	 *
	 * Done only when the URL is saved AND it either resolves to a publicly viewable post whose
	 * content holds the student shortcode, or resolves to no post at all: an external or
	 * page-builder URL the plugin cannot inspect, where the saved option is trusted.
	 *
	 * @return bool
	 */
	public static function is_ready(): bool {
		$url = trim( (string) get_option( self::OPTION, '' ) );
		if ( '' === $url ) {
			return false;
		}

		$post_id = url_to_postid( $url );
		if ( 0 === $post_id ) {
			return true;
		}

		$post = get_post( $post_id );
		return $post instanceof \WP_Post
			&& is_post_publicly_viewable( $post )
			&& self::hosts_shortcode( $post );
	}

	/**
	 * Whether a post holds the student shortcode.
	 *
	 * @param \WP_Post $post Post to inspect.
	 * @return bool
	 */
	public static function hosts_shortcode( \WP_Post $post ): bool {
		return ShortcodePageLocator::hosts( $post, self::SHORTCODE );
	}

	/**
	 * Whether the current user may run the action: it saves a setting and creates a page.
	 *
	 * @return bool
	 */
	private static function current_user_can_run(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'publish_pages' );
	}

	/**
	 * The first published page holding the student shortcode.
	 *
	 * @return array{id:int,title:string,url:string}|null
	 */
	private static function published_page(): ?array {
		return ShortcodePageLocator::find( self::SHORTCODE )[0] ?? null;
	}

	/**
	 * The post the saved URL resolves to when it holds the shortcode but students cannot see it yet.
	 *
	 * @return \WP_Post|null
	 */
	private static function saved_unpublished_page(): ?\WP_Post {
		$url = trim( (string) get_option( self::OPTION, '' ) );
		if ( '' === $url ) {
			return null;
		}
		$post_id = url_to_postid( $url );
		$post    = 0 !== $post_id ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status || is_post_publicly_viewable( $post ) || ! self::hosts_shortcode( $post ) ) {
			return null;
		}
		return $post;
	}

	/**
	 * Save the guidance URL through the registered setting's sanitiser (esc_url_raw).
	 *
	 * @param string $url Page URL.
	 * @return void
	 */
	private static function save_url( string $url ): void {
		update_option( self::OPTION, esc_url_raw( $url ) );
	}

	/**
	 * The Overview URL carrying the action's outcome.
	 *
	 * @param string $result  Outcome key: created, existing, draft or error.
	 * @param int    $page_id Page the outcome is about (0 for none).
	 * @return string
	 */
	private static function result_url( string $result, int $page_id ): string {
		return add_query_arg(
			[
				'page'           => 'dantian-course-cadence',
				self::RESULT_ARG => $result,
				self::PAGE_ARG   => $page_id,
			],
			admin_url( 'admin.php' )
		);
	}
}
