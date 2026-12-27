<?php
/**
 * The one allow-list owner for HTML the plugin composes and then returns or prints.
 *
 * Fragments are escaped where they are built (esc_html, esc_attr, esc_url). This class is the
 * second, outermost pass: the point where composed markup leaves the plugin (a shortcode
 * callback's return value, a WP_List_Table column cell) is passed through wp_kses() with an
 * allow-list that is a superset of everything the renderers emit. It must stay LOSSLESS for that
 * markup (ShortcodeOutputSurvivesKsesTest renders each surface and asserts it survives
 * unchanged): an element or attribute missing here is silently stripped from the page, which
 * breaks form controls, `data-*` hooks and the accessibility attributes the audits added.
 *
 * @package DantianCourseCadence
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Allow-lists for wp_kses() at the plugin's output boundaries.
 */
final class OutputKses {

	/**
	 * Attributes every allowed element may carry, beyond the `class`, `id`, `role`, `data-*` and
	 * common `aria-*` ones WordPress's own 'post' context already allows. kses has no `aria-*`
	 * wildcard (only `data-*`), so the ARIA states the renderers emit are named.
	 *
	 * @var string[]
	 */
	private const EXTRA_GLOBAL_ATTRIBUTES = [
		'hidden',
		'inert',
		'aria-atomic',
		'aria-busy',
		'aria-checked',
		'aria-controls',
		'aria-current',
		'aria-describedby',
		'aria-details',
		'aria-disabled',
		'aria-errormessage',
		'aria-expanded',
		'aria-haspopup',
		'aria-hidden',
		'aria-invalid',
		'aria-label',
		'aria-labelledby',
		'aria-level',
		'aria-live',
		'aria-modal',
		'aria-orientation',
		'aria-owns',
		'aria-pressed',
		'aria-relevant',
		'aria-required',
		'aria-roledescription',
		'aria-selected',
		'aria-valuemax',
		'aria-valuemin',
		'aria-valuenow',
		'aria-valuetext',
	];

	/**
	 * Elements (and the attributes specific to each) that WordPress's 'post' context omits or
	 * only partly allows, but the front-end renderers emit: forms and their controls, the modal
	 * dialog, disclosure widgets and the sectioning elements.
	 *
	 * @var array<string, string[]>
	 */
	private const FRONTEND_ELEMENTS = [
		'form'     => [ 'action', 'method', 'accept-charset', 'enctype', 'novalidate', 'target', 'name', 'autocomplete' ],
		'input'    => [ 'type', 'name', 'value', 'checked', 'disabled', 'required', 'readonly', 'placeholder', 'maxlength', 'minlength', 'min', 'max', 'step', 'size', 'pattern', 'inputmode', 'autocomplete', 'autofocus', 'form', 'list' ],
		'button'   => [ 'type', 'name', 'value', 'disabled', 'form', 'autofocus' ],
		'select'   => [ 'name', 'multiple', 'disabled', 'required', 'size', 'autocomplete', 'autofocus', 'form' ],
		'option'   => [ 'value', 'selected', 'disabled', 'label' ],
		'optgroup' => [ 'label', 'disabled' ],
		'textarea' => [ 'name', 'rows', 'cols', 'placeholder', 'required', 'disabled', 'readonly', 'maxlength', 'minlength', 'wrap', 'autocomplete', 'autofocus', 'form' ],
		'label'    => [ 'for', 'form' ],
		'fieldset' => [ 'disabled', 'form', 'name' ],
		'legend'   => [],
		'details'  => [ 'open', 'name' ],
		'summary'  => [],
		'dialog'   => [ 'open' ],
		'article'  => [],
		'aside'    => [],
		'header'   => [],
		'footer'   => [],
		'section'  => [],
		'nav'      => [],
		'main'     => [],
		'h1'       => [],
		'h2'       => [],
		'h3'       => [],
		'h4'       => [],
		'h5'       => [],
		'h6'       => [],
		'a'        => [ 'href', 'rel', 'target', 'download', 'hreflang', 'type' ],
		'ul'       => [],
		'ol'       => [ 'start', 'reversed', 'type' ],
		'li'       => [ 'value' ],
		'div'      => [],
		'span'     => [],
		'p'        => [],
		'strong'   => [],
		'em'       => [],
		'ins'      => [ 'datetime', 'cite' ],
		'del'      => [ 'datetime', 'cite' ],
	];

	/**
	 * Allow-list for the front-end shortcode output (student, trainer, email preferences).
	 *
	 * WordPress's 'post' context, plus the form controls, dialog, disclosure and sectioning
	 * elements above, plus the `data-*`, `aria-*`, `hidden` and `inert` attributes the renderers
	 * emit.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function frontend(): array {
		$allowed = wp_kses_allowed_html( 'post' );

		foreach ( self::FRONTEND_ELEMENTS as $tag => $attributes ) {
			$current = isset( $allowed[ $tag ] ) && is_array( $allowed[ $tag ] ) ? $allowed[ $tag ] : [];
			foreach ( $attributes as $attribute ) {
				$current[ $attribute ] = true;
			}
			$allowed[ $tag ] = $current;
		}

		$globals = array_fill_keys( [ 'class', 'id', 'role', 'title', 'lang', 'dir', 'style', 'tabindex', 'data-*' ], true )
			+ array_fill_keys( self::EXTRA_GLOBAL_ATTRIBUTES, true );

		foreach ( $allowed as $tag => $attributes ) {
			if ( is_array( $attributes ) ) {
				$allowed[ $tag ] = $attributes + $globals;
			}
		}

		return $allowed;
	}

	/**
	 * Allow-list for the Pending Suggestions diff cell: the word diff's `ins`/`del` runs, the
	 * screen-reader-only spans, the labelled blocks and the disclosure around the body diff.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function diff(): array {
		$class = [ 'class' => true ];

		return [
			'ins'     => $class,
			'del'     => $class,
			'span'    => $class,
			'div'     => $class,
			'p'       => $class,
			'strong'  => $class,
			// `open`: the print view shows the body changes without a click.
			'details' => $class + [ 'open' => true ],
			'summary' => $class,
			'br'      => [],
		];
	}
}
