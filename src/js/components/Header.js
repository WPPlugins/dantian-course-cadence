/**
 * Guidance Header Component
 *
 * Displays the main heading and description for the admin guidance page.
 *
 * Renders a plain <div>, NOT a <header>. A bare <header> element maps to the
 * ARIA `banner` landmark, and this block sits inside WP admin's own content
 * landmark — so axe flagged `landmark-banner-is-top-level` ("Banner landmark
 * should not be contained in another landmark", moderate) on the Timelines &
 * Prompts workspace. This is a page-title block, not a site banner: it should
 * carry no landmark role at all. The <h1> inside is what conveys the structure
 * to assistive tech, and it is unchanged.
 *
 * Found 2026-08-26 by the a11y tier (pa11y + axe), which had never been run
 * against the 1.2.x line.
 *
 * @module components/Header
 */

const { createElement } = wp.element;

/**
 * GuidanceHeader component
 *
 * @param {Object} props             - Component props
 * @param {string} props.heading     - Main heading text
 * @param {string} props.description - Description text
 * @param {*}      [props.children]  - Lines shown under the description
 * @return {Element} React element
 */
export const GuidanceHeader = ({ heading, description, children = null }) =>
	createElement(
		'div',
		{ className: 'dcc-admin-header' },
		createElement('h1', null, heading),
		// Render the paragraph only when there is copy: an empty <p> is a
		// blank element in the page and a stray gap under the heading.
		description ? createElement('p', null, description) : null,
		children
	);
