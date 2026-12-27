<?php
/**
 * Renders prompt cards (subject, body, edit controls, attachments) for the
 * frontend guidance shortcodes.
 *
 * @package DantianCourseCadence */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DHCC_PLUGIN_DIR . '/src/php/services/PromptService.php';
require_once DHCC_PLUGIN_DIR . '/src/php/repositories/PromptEditRepository.php';

/**
 * Prompt renderer.
 */
final class PromptRenderer {

	/**
	 * Prompt service.
	 *
	 * @var PromptService
	 */
	private PromptService $prompt_service;

	/**
	 * Prompt edit repo.
	 *
	 * @var PromptEditRepository
	 */
	private PromptEditRepository $prompt_edit_repo;

	/**
	 * Constructor.
	 *
	 * @param PromptService        $prompt_service   Prompt service.
	 * @param PromptEditRepository $prompt_edit_repo Prompt edit repository.
	 */
	public function __construct( PromptService $prompt_service, PromptEditRepository $prompt_edit_repo ) {
		$this->prompt_service   = $prompt_service;
		$this->prompt_edit_repo = $prompt_edit_repo;
	}

	/**
	 * Render prompts.
	 *
	 * @param array  $prompts Prompts.
	 * @param array  $context Context.
	 * @param bool   $show_edit_buttons Show edit buttons.
	 * @param string $lock_reason Human-readable reason the edit control is locked, shown next to
	 *                            a disabled button when $show_edit_buttons is false. Leave empty
	 *                            to omit the button entirely (legacy behaviour).
	 * @param int    $subject_level Heading level (2-6) of each prompt subject. The caller passes the level
	 *                              one below the section heading that holds the list, so the outline never
	 *                              skips a level: 4 under an h3 section, 5 under an h4 section.
	 */
	public function render( array $prompts, array $context, bool $show_edit_buttons = false, string $lock_reason = '', int $subject_level = 4 ): string {
		$output        = '';
		$subject_level = max( 2, min( 6, $subject_level ) );

		// Pre-load suggestion statuses for the current trainer. A locked week is still the trainer's
		// view (it carries a lock reason), and a suggestion made before the lock needs its status
		// shown there too (L-7); only the student view passes neither.
		$is_trainer_view = $show_edit_buttons || '' !== $lock_reason;
		$edit_statuses   = [];
		if ( $is_trainer_view ) {
			$user_id = get_current_user_id();
			if ( $user_id && ! empty( $prompts ) ) {
				// The rows carry the live text the badge is judged against: no second read of the prompts.
				$edit_statuses = $this->prompt_edit_repo->get_badge_states_for_prompts( $prompts, $user_id );
			}
		}

		// Read every linked lesson of the list in one query, not one per prompt.
		$this->prompt_service->prime_linked_lessons( $prompts );

		foreach ( $prompts as $prompt ) {
			// The Related Lessons heading sits one level below the subject that heads this prompt.
			$subject     = $this->prompt_service->render_prompt_subject( $prompt, $context );
			$body        = $this->prompt_service->render_prompt_body( $prompt, $context, $subject_level + 1 );
			$attachments = $this->prompt_service->get_attachments( $prompt );

			// The class is not named here: every list sits under its class's own heading (S-11).
			$type_badge = '';

			// DB v2 (D-21, D-36): a trainer Notice says so in words beside its subject.
			if ( PromptRepository::TYPE_NOTICE === PromptRepository::type_of( $prompt ) ) {
				$type_badge = sprintf(
					'<span class="dcc-badge dcc-badge--small dcc-badge--error dcc-prompt__type">%s</span>',
					esc_html__( 'Notice', 'dantian-course-cadence' )
				);
			}

			// Suggestion status badge for trainers, and the reviewer's reason for a rejection (M10).
			$suggestion_badge = '';
			$review_note      = '';
			if ( $is_trainer_view && isset( $edit_statuses[ (int) $prompt['id'] ] ) ) {
				$status      = $edit_statuses[ (int) $prompt['id'] ]['status'];
				$reviewed_at = $edit_statuses[ (int) $prompt['id'] ]['reviewed_at'];
				// An approved suggestion that is still the live text, with a later one not approved.
				$later_not_approved = ! empty( $edit_statuses[ (int) $prompt['id'] ]['later_not_approved'] );
				$badge_class        = 'pending' === $status ? 'dcc-badge--pending' : ( 'approved' === $status ? 'dcc-badge--active' : 'dcc-badge--error' );

				// A reviewed badge says whose suggestion it is (the viewer's own) and when it was
				// reviewed, so a trainer back on the page can tell which edit it refers to.
				// reviewed_at is UTC (D0009); date only, in the site's date format. A row with no
				// valid review time keeps the label without a date.
				$reviewed_on = DateHelper::format_utc_for_display( $reviewed_at, get_option( 'date_format' ) );
				if ( '' !== $reviewed_on ) {
					$badge_label = [
						'approved' => $later_not_approved
							/* translators: %s: date the trainer's edit suggestion was reviewed, in the site's date format. */
							? sprintf( __( 'Your edit approved · %s; a later suggestion was not approved', 'dantian-course-cadence' ), $reviewed_on )
							/* translators: %s: date the trainer's edit suggestion was reviewed, in the site's date format. */
							: sprintf( __( 'Your edit approved · %s', 'dantian-course-cadence' ), $reviewed_on ),
						/* translators: %s: date the trainer's edit suggestion was reviewed, in the site's date format. */
						'rejected' => sprintf( __( 'Your edit rejected · %s', 'dantian-course-cadence' ), $reviewed_on ),
					];
				} else {
					$badge_label = [
						'approved' => $later_not_approved
							? __( 'Your edit approved; a later suggestion was not approved', 'dantian-course-cadence' )
							: __( 'Your edit approved', 'dantian-course-cadence' ),
						'rejected' => __( 'Your edit rejected', 'dantian-course-cadence' ),
					];
				}
				// L-7: a pending edit on a locked week will be refused at review; say so.
				$badge_label['pending'] = $show_edit_buttons
					? __( 'Edit Pending', 'dantian-course-cadence' )
					: __( 'Edit can\'t be applied: week locked', 'dantian-course-cadence' );

				$suggestion_badge = sprintf(
					'<span class="dcc-badge dcc-badge--small %s">%s</span>',
					esc_attr( $badge_class ),
					esc_html( $badge_label[ $status ] ?? ucfirst( $status ) )
				);

				$reject_note = $edit_statuses[ (int) $prompt['id'] ]['reject_note'];
				if ( '' !== $reject_note ) {
					$review_note = sprintf(
						'<p class="dcc-review-note"><strong>%1$s</strong> %2$s</p>',
						esc_html__( 'Why it was not approved:', 'dantian-course-cadence' ),
						nl2br( esc_html( $reject_note ) )
					);
				}
			}

			$edit_button = '';
			if ( $show_edit_buttons ) {
				// The viewer already has a suggestion waiting on this prompt: say so on the control,
				// so a second one reads as an addition, not a duplicate. The button stays enabled, as
				// a trainer cannot withdraw or edit a pending suggestion (R2-09).
				$has_own_pending = 'pending' === ( $edit_statuses[ (int) $prompt['id'] ]['status'] ?? '' );
				$aria_label      = $has_own_pending
					/* translators: %s: prompt subject */
					? __( 'Suggest another edit to guidance: %s', 'dantian-course-cadence' )
					/* translators: %s: prompt subject */
					: __( 'Suggest edit to guidance: %s', 'dantian-course-cadence' );
				$button_label = $has_own_pending
					? __( 'Suggest another edit', 'dantian-course-cadence' )
					: __( 'Suggest Edit', 'dantian-course-cadence' );
				// Rendered hidden: the button only works once edit-suggestions.js has bound its handlers
				// and revealed it, so a page without JS shows no inert control. The .dcc-button[hidden]
				// rule in buttons.css keeps the hidden attribute effective.
				$edit_button = sprintf(
					'<button class="dcc-suggest-edit-btn dcc-button dcc-button--small" type="button" hidden data-prompt-id="%d" data-prompt-subject="%s" data-prompt-body="%s" aria-label="%s">
                        %s
                    </button>',
					$prompt['id'],
					esc_attr( $prompt['subject'] ),
					esc_attr( $prompt['body'] ),
					esc_attr( sprintf( $aria_label, $subject ) ),
					esc_html( $button_label )
				);
			} elseif ( '' !== $lock_reason ) {
				// Locked (not simply hidden) — render a disabled control with the reason
				// exposed as both a title attribute and visible text (WCAG 1.4.1: not
				// colour/attribute-only).
				$edit_button = sprintf(
					'<button class="dcc-suggest-edit-btn dcc-button dcc-button--small" type="button" disabled aria-disabled="true" title="%1$s">
                        %2$s
                    </button>
                    <span class="dcc-edit-locked-reason">%3$s</span>',
					esc_attr( $lock_reason ),
					esc_html__( 'Suggest Edit', 'dantian-course-cadence' ),
					esc_html( $lock_reason )
				);
			}

			// The edit control follows the content it acts on: a footer after the body and the
			// attachments, so a trainer reads the guidance before the action. The status badge
			// stays in the header beside the subject.
			$actions = '' !== $edit_button
				? sprintf( '<footer class="dcc-prompt__actions">%s</footer>', $edit_button )
				: '';

			// render_prompt_body() returns the author body narrowed to the prompt allow-list
			// (PromptContent), then the trusted, pre-escaped linked-lessons markup. wpautop() turns the
			// blank lines and line breaks of plain-text guidance into markup, as the emails do
			// (EmailSectionRenderer::prompt_block()); a body already in block HTML is left as it is.
			$output .= sprintf(
				'<article class="dcc-prompt" data-audience="%1$s" data-prompt-id="%2$d" aria-labelledby="dcc-prompt-%2$d-title">
                    <header>
                        <h%3$d id="dcc-prompt-%2$d-title" class="dcc-prompt__subject">%4$s</h%3$d>
                        %5$s
                        %6$s
                    </header>
                    %10$s
                    <div class="dcc-prompt-body">%7$s</div>
                    %8$s
                    %9$s
                </article>',
				esc_attr( $prompt['audience'] ?? 'student' ),
				$prompt['id'],
				$subject_level,
				esc_html( $subject ),
				$type_badge,
				$suggestion_badge,
				wpautop( $body ),
				$this->render_attachments( $attachments ),
				$actions,
				$review_note
			);
		}

		return sprintf( '<div class="dcc-prompt-list">%s</div>', $output );
	}

	/**
	 * Render attachments.
	 *
	 * @param array $attachments Attachments.
	 */
	private function render_attachments( array $attachments ): string {
		if ( empty( $attachments ) ) {
			return '';
		}

		$items = '';

		foreach ( $attachments as $attachment ) {
			$attachment_url = is_array( $attachment ) ? $attachment['url'] ?? '' : $attachment;

			if ( ! $attachment_url ) {
				continue;
			}

			// A blank label is "no label": the REST layer stores '' when the modal sends only a URL.
			$label = is_array( $attachment ) ? trim( (string) ( $attachment['label'] ?? '' ) ) : '';
			if ( '' === $label ) {
				$label = $this->attachment_label_from_url( (string) $attachment_url );
			}

			$icon_type = $this->get_attachment_icon_type( $attachment_url );

			// The link opens a new tab, so it says so inside its accessible name (WCAG 2.4.4, G201).
			$items .= sprintf(
				'<li><span class="dcc-attachment-icon dcc-attachment-icon--%s" aria-hidden="true"></span> <a href="%s" target="_blank" rel="noreferrer noopener">%s <span class="screen-reader-text">%s</span></a></li>',
				esc_attr( $icon_type ),
				esc_url( $attachment_url ),
				esc_html( $label ),
				esc_html__( '(opens in a new tab)', 'dantian-course-cadence' )
			);
		}

		if ( empty( $items ) ) {
			return '';
		}

		return sprintf( '<ul class="dcc-attachments">%s</ul>', $items );
	}

	/**
	 * Link text for an attachment saved without a label: the file name from the URL path (query
	 * string and fragment dropped) when the last segment is one, otherwise the host it lives on.
	 *
	 * A share link's last segment is a verb, not a name (Google Drive `/file/d/<id>/view`, Docs
	 * `/edit`), so only a segment with a file extension counts as a file name (L-14).
	 *
	 * @param string $url Attachment URL.
	 */
	private function attachment_label_from_url( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$name = rawurldecode( basename( $path ) );

		if ( '' !== $name && '' !== pathinfo( $name, PATHINFO_EXTENSION ) ) {
			return $name;
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host ) {
			return '' !== $name ? $name : $url;
		}

		/* translators: %s: host name of the site an unlabelled attachment links to, e.g. drive.google.com. */
		return sprintf( __( 'Attachment on %s', 'dantian-course-cadence' ), $host );
	}

	/**
	 * Map file extension to one of the plugin's attachment icon types.
	 *
	 * The glyph for each type is drawn by `.dcc-attachment-icon--<type>` in frontend.css, so the
	 * member pages need no icon font.
	 *
	 * @param string $url Attachment URL.
	 * @return string Icon type slug: pdf, document, spreadsheet, interactive, archive, image,
	 *                video, audio, text or default.
	 */
	private function get_attachment_icon_type( string $url ): string {
		$parsed_path = wp_parse_url( $url, PHP_URL_PATH );
		$ext         = strtolower( pathinfo( $parsed_path ? (string) $parsed_path : '', PATHINFO_EXTENSION ) );

		$map = [
			'pdf'  => 'pdf',
			'doc'  => 'document',
			'docx' => 'document',
			'xls'  => 'spreadsheet',
			'xlsx' => 'spreadsheet',
			'csv'  => 'spreadsheet',
			'ppt'  => 'interactive',
			'pptx' => 'interactive',
			'zip'  => 'archive',
			'rar'  => 'archive',
			'7z'   => 'archive',
			'jpg'  => 'image',
			'jpeg' => 'image',
			'png'  => 'image',
			'gif'  => 'image',
			'svg'  => 'image',
			'webp' => 'image',
			'mp4'  => 'video',
			'webm' => 'video',
			'mov'  => 'video',
			'mp3'  => 'audio',
			'wav'  => 'audio',
			'txt'  => 'text',
			'rtf'  => 'text',
		];

		return $map[ $ext ] ?? 'default';
	}
}
