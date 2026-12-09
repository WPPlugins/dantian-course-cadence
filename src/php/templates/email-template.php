<?php
/**
 * LMS-aware email renderer for Course Cadence emails.
 *
 * The email chrome (styles, header, footer) follows the ACTIVE LMS provider so
 * guidance emails match the branding students already receive from their LMS:
 *  - Tutor LMS active   → Tutor's own email templates, loaded through Tutor's
 *    public `tutor_load_template()` API (theme-overridable; no direct file
 *    paths). Falls back to the native fragments if a template prints nothing.
 *  - LifterLMS active   → LifterLMS's own email chrome via its public
 *    `llms_email_header()` / `llms_email_footer()` API (theme-overridable),
 *    which renders the full HTML document around our content block. Falls
 *    back to the native shell if both print nothing.
 *  - Native / no LMS    → the plugin's self-contained template below.
 *
 * Flow:
 *  - Build content payload
 *  - Render provider-styled HTML
 *  - Apply placeholder replacement via strtr on the final HTML
 *
 * @since 1.0.0
 * @package DantianCourseCadence
 * @subpackage Templates
 * @param array $payload Payload.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render a provider-styled email and apply placeholder replacement.
 *
 * @param array $payload {.
 *     @type string $greeting_name Recipient's name for greeting.
 *     @type string $heading       Email heading/title.
 *     @type string $body_html     Main body content (HTML), sanitized upstream; wpautop applied here.
 *     @type string $footer_html   Footer content (HTML), sanitized upstream.
 *     @type array  $replacements  Placeholder map for strtr (e.g., {site_url}, {footer_text}, {course}, {student}, {week}).
 * }
 * @return string Rendered HTML email with placeholders replaced.
 */
function dantian_course_cadence_render_email( array $payload ): string {
	$greeting_name = $payload['greeting_name'] ?? __( 'there', 'dantian-course-cadence' );
	$heading       = $payload['heading'] ?? '';
	$body_html     = $payload['body_html'] ?? '';
	$footer_html   = $payload['footer_html'] ?? '';
	$replacements  = $payload['replacements'] ?? [];

	$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

	// Default replacements: the template is their single definition. Each is computed only
	// when the caller did not supply its key, so the footer is sanitised once per email (PERF-31).
	if ( ! array_key_exists( '{site_url}', $replacements ) ) {
		$replacements['{site_url}'] = esc_url( home_url( '/' ) );
	}
	if ( ! array_key_exists( '{site_name}', $replacements ) ) {
		$replacements['{site_name}'] = esc_html( $site_name );
	}
	if ( ! array_key_exists( '{footer_text}', $replacements ) ) {
		$replacements['{footer_text}'] = wp_kses_post( $footer_html );
	}

	// Chrome follows the active LMS adapter (Tutor > LifterLMS > Native — the
	// same precedence the provider registry applies everywhere else).
	$provider_id = 'native';
	if ( class_exists( \DantianCourseCadence\Providers\LmsProviderRegistry::class ) ) {
		$active_provider = \DantianCourseCadence\Providers\LmsProviderRegistry::active();
		if ( null !== $active_provider ) {
			$provider_id = $active_provider->get_id();
		}
	}

	// Greeting text is shared by every chrome. A blank greeting_name means the
	// caller (a custom Email Template) supplies its own greeting inside the body,
	// so the shell omits the "Hi {name}," line entirely.
	$greeting_block = '';
	$chrome         = dantian_course_cadence_email_chrome( (string) $provider_id, (string) $heading );
	if ( '' !== $greeting_name ) {
		/* translators: %s: recipient display name */
		$greeting_text  = sprintf( __( 'Hi %s,', 'dantian-course-cadence' ), $greeting_name );
		$greeting_block = '<p style="' . $chrome['greeting_style'] . '">' . esc_html( $greeting_text ) . '</p>';
	}

	// Only the greeting and the body are per recipient; the chrome around them is built once
	// per run (PERF-31). The placeholder pass still runs on the whole document, so tokens in
	// the body and in the chrome resolve exactly as before.
	$html = $chrome['before']
		. $greeting_block
		. $chrome['body_open']
		. wp_kses_post( wpautop( $body_html ) )
		. $chrome['after'];

	return strtr( $html, $replacements );
}

/**
 * The per-run memo of built email chromes, shared by the builder and its reset.
 *
 * @return array<string, array{before: string, greeting_style: string, body_open: string, after: string}> The memo, by reference.
 */
function &dantian_course_cadence_email_chrome_memo(): array {
	static $memo = [];
	return $memo;
}

/**
 * Clear the memoised email chromes, so the next email rebuilds its chrome.
 *
 * For tests and for any code that changes the chrome's inputs mid-run (provider templates,
 * site icon) and needs the change in the next email.
 *
 * @return void
 */
function dantian_course_cadence_reset_email_chrome(): void {
	$memo = &dantian_course_cadence_email_chrome_memo();
	$memo = [];
}

/**
 * Build, once per run, the provider chrome that wraps an email's greeting and body.
 *
 * The chrome depends only on the provider, the heading and the site's name, home URL, locale
 * and text direction, never on the recipient, so one course cohort's emails in a dispatch,
 * catch-up or retry run share it. The memo is per process and holds the 32 most recent chromes.
 * The `{site_url}`, `{site_name}` and `{footer_text}` placeholders stay in the chrome; the
 * renderer replaces them on the whole document.
 *
 * @param string $provider_id Active LMS provider id ('tutorlms', 'lifterlms' or 'native').
 * @param string $heading     Email heading/title ('' omits the heading block).
 * @return array{before: string, greeting_style: string, body_open: string, after: string} The
 *         markup before the greeting, the greeting paragraph's inline style, the markup between
 *         the greeting and the body, and the markup after the body.
 */
function dantian_course_cadence_email_chrome( string $provider_id, string $heading ): array {
	$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$locale    = determine_locale();
	$is_rtl    = is_rtl();
	$key       = md5( (string) wp_json_encode( [ $provider_id, $heading, $site_name, home_url( '/' ), $locale, $is_rtl ] ) );

	$memo = &dantian_course_cadence_email_chrome_memo();
	if ( isset( $memo[ $key ] ) ) {
		return $memo[ $key ];
	}

	// The one muted text colour for footer and de-emphasised text (EmailService owns it).
	$muted_colour = \DantianCourseCadence\EmailService::MUTED_TEXT_COLOUR;

	// ── LifterLMS chrome ────────────────────────────────────────────────────
	// llms_email_header()/llms_email_footer() emit LifterLMS's complete email
	// document (doctype → </html>) around our content, styled from the site's
	// LifterLMS email settings. The heading renders in Lifter's banner area, so
	// no separate heading block is emitted here. When LifterLMS prints nothing
	// for both (a theme override that empties them, or templates missing from a
	// future LifterLMS), the native shell below is used instead, so the email
	// still ships as a complete document (OOS-P02-1). The memo key is the same,
	// so the run reuses that native fallback.
	if (
		'lifterlms' === $provider_id
		&& function_exists( 'llms' )
		&& function_exists( 'llms_email_header' )
		&& function_exists( 'llms_email_footer' )
	) {
		ob_start();
		llms_email_header( esc_html( $heading ) );
		$lifter_header = (string) ob_get_clean();

		ob_start();
		llms_email_footer();
		$lifter_footer = (string) ob_get_clean();

		if ( '' !== trim( $lifter_header ) || '' !== trim( $lifter_footer ) ) {
			$chrome = [
				'before'         => $lifter_header,
				'greeting_style' => 'margin:0 0 10px;font-size:16px;line-height:26px;',
				'body_open'      => '<div class="dcc-email-user-content" style="font-size:16px;line-height:26px;">',
				'after'          => '</div>'
					. '<div class="dcc-email-footer-text" style="font-size:13px;line-height:22px;color:' . esc_attr( $muted_colour ) . ';margin-top:24px;" data-source="email-footer-text">{footer_text}</div>'
					. $lifter_footer,
			];

			return dantian_course_cadence_remember_email_chrome( $memo, $key, $chrome );
		}
	}

	$use_tutor = ( 'tutorlms' === $provider_id && function_exists( 'tutor_load_template' ) );

	/**
	 * Capture one of Tutor's email template fragments via Tutor's public,
	 * theme-overridable loader. Returns '' when Tutor is not the active
	 * provider or the template prints nothing (e.g. removed in a future
	 * Tutor version) so the native fragment is used instead.
	 *
	 * @param string $fragment Dot-notation template name under Tutor's templates dir.
	 * @return string Captured HTML or ''.
	 */
	$capture_tutor_fragment = static function ( string $fragment ) use ( $use_tutor ): string {
		if ( ! $use_tutor || ! function_exists( 'tutor_load_template' ) ) {
			return '';
		}
		ob_start();
		tutor_load_template( $fragment );
		return trim( (string) ob_get_clean() );
	};

	// Styles. Tutor's fragment targets its own `.tutor-email-*` classes, which this body does
	// not use, so the plugin's `.dcc-email-*` rules are always emitted after it. Tutor keeps
	// the bare `body{}` rule on its own path, and the plugin only adds one when it styles
	// the whole document itself.
	$tutor_styles = $capture_tutor_fragment( 'email.email_styles' );
	ob_start();
	?>
<style>
	<?php if ( '' === $tutor_styles ) : ?>
body{direction:<?php echo esc_attr( is_rtl() ? 'rtl' : 'ltr' ); ?>;padding:0;margin:0;color:#5B616F;}
	<?php endif; ?>
.dcc-email-body{font-weight:400;padding:50px 20px;color:#5B616F;background-color:#EFF1F6;line-height:26px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Oxygen,Ubuntu,Cantarell,'Open Sans','Helvetica Neue',sans-serif;}
.dcc-email-body a,.dcc-email-body strong{color:#212327;font-weight:500!important;}
.dcc-email-body b{font-weight:700;color:#333;}
.dcc-email-body a{color:royalblue;text-decoration:underline;}
.dcc-email-body table{width:100%;font-size:16px;border-spacing:0;}
.dcc-email-body table td{padding:0;margin:0;}
.dcc-email-header{background-color:#FFF;border-bottom:1px solid #E0E2EA;padding:20px 50px;}
.dcc-email-header table{padding:0;margin:0;}
.dcc-email-content{background-color:#FFF;color:#5B616F;padding:50px 50px 40px;}
.dcc-email-logo{display:block;text-align:left;}
.dcc-email-logo img{display:inline-block;vertical-align:middle;}
.dcc-email-wrapper{background:#fff;box-shadow:0 2px 2px rgba(0,0,0,.05);border-radius:10px;max-width:600px;margin:0 auto;font-style:normal;font-weight:400;font-size:16px;overflow:hidden;}
.dcc-email-wrapper p{margin-top:0;padding:0;text-decoration:none;font-size:16px;margin-bottom:16px;color:inherit;}
.dcc-email-greetings{color:#212327;font-weight:400;font-size:16px;line-height:26px;margin-bottom:10px!important;}
.dcc-email-heading{margin:0;overflow-wrap:break-word;font-weight:500;font-size:22px;line-height:140%;color:#212327;}
.dcc-email-footer{background-color:#FFF;position:relative;}
.dcc-email-footer-text{color:<?php echo esc_attr( $muted_colour ); ?>;font-weight:400;font-size:16px;line-height:26px;text-align:left;padding:20px 50px;}
.email-user-content{font-weight:400!important;word-break:break-word;}
@media only screen and (max-width:480px){
	.dcc-email-body{padding:15px}
	.dcc-email-wrapper{margin:0;max-width:100%;}
	.dcc-email-header{padding:20px 24px;}
	.dcc-email-content{padding:30px 20px;margin-bottom:-30px;}
	.dcc-email-heading{font-size:18px;}
	.dcc-email-footer-text{padding:20px 15px;}
}
</style>
	<?php
	$styles_html = $tutor_styles . (string) ob_get_clean();

	// Header.
	$header_html = $capture_tutor_fragment( 'email.email_header' );
	if ( '' === $header_html ) {
		// Tutor's own header fragment already failed to render above (or Tutor
		// is not the active provider), so this is the plugin's native fallback
		// header. Resolve the logo through the plugin's own provider-agnostic
		// path rather than re-firing Tutor's internal, unprefixed
		// `tutor_email_logo_src` filter against a hardcoded path into Tutor's
		// asset folder — this plugin does not own that hook.
		$logo_url = get_site_icon_url( 60 );
		ob_start();
		?>
		<div class="dcc-email-header">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-spacing:0;">
				<tr>
					<td>
						<a class="dcc-email-logo" target="_blank" href="{site_url}" style="display:block;text-decoration:none;">
							<?php if ( $logo_url ) : ?>
								<img src="<?php echo esc_url( $logo_url ); ?>" alt="<?php echo esc_attr( $site_name ); ?>" width="30" height="30" style="display:inline-block;vertical-align:middle;" />
							<?php else : ?>
								<strong style="font-size:18px;color:#212327;">{site_name}</strong>
							<?php endif; ?>
						</a>
					</td>
				</tr>
			</table>
		</div>
		<?php
		$header_html = (string) ob_get_clean();
	}

	// Footer.
	$footer_block = $capture_tutor_fragment( 'email.email_footer' );
	if ( '' === $footer_block ) {
		ob_start();
		?>
		<div class="dcc-email-footer" style="background-color:#fff;border-top:1px solid #E0E2EA;padding:20px 50px;">
			<div class="dcc-email-footer-text" style="font-size:14px;line-height:24px;color:<?php echo esc_attr( $muted_colour ); ?>;">
				<div data-source="email-footer-text">{footer_text}</div>
			</div>
		</div>
		<?php
		$footer_block = (string) ob_get_clean();
	}

	// Heading.
	$heading_block = $heading
		? '<h1 style="margin:0 0 20px;font-weight:500;font-size:22px;line-height:140%;color:#212327;">' . esc_html( $heading ) . '</h1>'
		: '';

	$chrome = [
		'before'         => '<!DOCTYPE html>'
			. '<html lang="' . esc_attr( str_replace( '_', '-', $locale ) ) . '" dir="' . ( $is_rtl ? 'rtl' : 'ltr' ) . '">'
			. '<head>'
			. '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />'
			. '<meta name="viewport" content="width=device-width, initial-scale=1.0" />'
			. '<title>' . esc_html( '' !== $heading ? $heading : $site_name ) . '</title>'
			. $styles_html
			. '</head>'
			. '<body class="dcc-email-body">'
			. '<div class="dcc-email-body" style="padding:50px 20px;background-color:#EFF1F6;line-height:26px;color:#5B616F;">'
			. '<div class="dcc-email-wrapper" style="background:#fff;box-shadow:0 2px 2px rgba(0,0,0,.05);border-radius:10px;max-width:600px;margin:0 auto;overflow:hidden;">'
			. $header_html
			. '<div class="dcc-email-content" style="background-color:#fff;color:#5B616F;padding:50px 50px 40px;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-spacing:0;"><tr><td>',
		'greeting_style' => 'margin:0 0 10px;font-size:16px;line-height:26px;color:#212327;',
		'body_open'      => $heading_block . '<div style="font-size:16px;line-height:26px;color:#5B616F;">',
		'after'          => '</div>'
			. '</td></tr></table>'
			. '</div>'
			. $footer_block
			. '</div>'
			. '</div>'
			. '</body>'
			. '</html>',
	];

	return dantian_course_cadence_remember_email_chrome( $memo, $key, $chrome );
}

/**
 * Store a built chrome in the memo, evicting the oldest entry beyond 32, and return it.
 *
 * @param array<string, array{before: string, greeting_style: string, body_open: string, after: string}> $memo   The memo, by reference.
 * @param string                                                                                         $key    Chrome key.
 * @param array{before: string, greeting_style: string, body_open: string, after: string}                $chrome Built chrome.
 * @return array{before: string, greeting_style: string, body_open: string, after: string} The chrome.
 */
function dantian_course_cadence_remember_email_chrome( array &$memo, string $key, array $chrome ): array {
	if ( count( $memo ) >= 32 ) {
		array_shift( $memo );
	}
	$memo[ $key ] = $chrome;
	return $chrome;
}
