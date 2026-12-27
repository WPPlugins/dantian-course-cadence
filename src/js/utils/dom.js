/**
 * DOM Utilities
 *
 * Safe and efficient DOM manipulation utilities to replace jQuery.
 * All functions perform defensive checks to avoid errors.
 *
 * @module utils/dom
 */

/**
 * Safely query a single element
 *
 * @param {string}           selector - CSS selector
 * @param {Element|Document} context  - Context to search within (default: document)
 * @return {Element|null} Found element or null
 */
export const query = (selector, context = document) => {
	try {
		return context.querySelector(selector);
	} catch {
		return null;
	}
};

/**
 * Safely query multiple elements
 *
 * @param {string}           selector - CSS selector
 * @param {Element|Document} context  - Context to search within (default: document)
 * @return {Element[]} Array of found elements
 */
export const queryAll = (selector, context = document) => {
	try {
		return Array.from(context.querySelectorAll(selector));
	} catch {
		return [];
	}
};

/**
 * Get element by ID (shorthand)
 *
 * @param {string} id - Element ID
 * @return {Element|null} Found element or null
 */
export const byId = (id) => {
	return document.getElementById(id);
};

/**
 * Whether an element is rendered and interactive
 *
 * False for an element that is null, inside a `[hidden]` or `[inert]` subtree,
 * display:none, or visibility:hidden. Uses Element.checkVisibility() where it
 * exists and falls back to the layout box test for browsers without it (Safari
 * before 17.4), so callers never throw.
 *
 * @param {Element} element - Element to test
 * @return {boolean} True when the element is visible and not inert
 */
export const isVisible = (element) => {
	if (!element) {
		return false;
	}
	if (element.closest('[hidden], [inert]')) {
		return false;
	}
	if (typeof element.checkVisibility === 'function') {
		return element.checkVisibility({
			visibilityProperty: true,
			checkVisibilityCSS: true,
		});
	}
	return element.getClientRects().length > 0;
};

/**
 * Add event listener with automatic cleanup tracking
 *
 * @param {Element|Window|Document} element - Element to attach listener to
 * @param {string}                  event   - Event name
 * @param {Function}                handler - Event handler function
 * @param {boolean|Object}          options - Event listener options
 * @return {Function} Cleanup function to remove the listener
 */
export const on = (element, event, handler, options = false) => {
	if (!element || !element.addEventListener) {
		return () => {};
	}

	element.addEventListener(event, handler, options);

	// Return cleanup function
	return () => {
		element.removeEventListener(event, handler, options);
	};
};

/**
 * Add delegated event listener (like jQuery's .on() with selector)
 *
 * @param {Element}  element  - Parent element to attach listener to
 * @param {string}   event    - Event name
 * @param {string}   selector - Selector to match target elements
 * @param {Function} handler  - Event handler function
 * @return {Function} Cleanup function to remove the listener
 */
export const delegate = (element, event, selector, handler) => {
	const delegatedHandler = (e) => {
		const target = e.target.closest(selector);
		if (target && element.contains(target)) {
			handler.call(target, e);
		}
	};

	return on(element, event, delegatedHandler);
};

/**
 * Add class to element
 *
 * @param {Element}         element   - Target element
 * @param {string|string[]} className - Class name(s) to add
 */
const addClass = (element, className) => {
	if (!element || !element.classList) {
		return;
	}

	if (Array.isArray(className)) {
		element.classList.add(...className);
	} else {
		element.classList.add(...className.split(' '));
	}
};

/**
 * Remove class from element
 *
 * @param {Element}         element   - Target element
 * @param {string|string[]} className - Class name(s) to remove
 */
const removeClass = (element, className) => {
	if (!element || !element.classList) {
		return;
	}

	if (Array.isArray(className)) {
		element.classList.remove(...className);
	} else {
		element.classList.remove(...className.split(' '));
	}
};

/**
 * Set multiple attributes on element
 *
 * @param {Element} element    - Target element
 * @param {Object}  attributes - Object of attribute key-value pairs
 */
const setAttrs = (element, attributes) => {
	if (!element) {
		return;
	}

	Object.entries(attributes).forEach(([key, value]) => {
		if (value === null || value === undefined) {
			element.removeAttribute(key);
		} else if (value === true) {
			element.setAttribute(key, '');
		} else if (value === false) {
			element.removeAttribute(key);
		} else {
			element.setAttribute(key, value);
		}
	});
};

/**
 * Show element (remove 'hidden' attribute and set display)
 *
 * @param {Element} element - Target element
 * @param {string}  display - Display value (default: '')
 */
export const show = (element, display = '') => {
	if (!element) {
		return;
	}
	element.hidden = false;
	element.style.display = display;
	removeClass(element, 'dcc-is-hidden');
};

/**
 * Hide element (add 'hidden' attribute)
 *
 * @param {Element} element - Target element
 */
export const hide = (element) => {
	if (!element) {
		return;
	}
	element.hidden = true;
	addClass(element, 'dcc-is-hidden');
};

/**
 * Create element with attributes and children
 *
 * @param {string}                   tag      - HTML tag name
 * @param {Object}                   attrs    - Attributes to set
 * @param {Element|Element[]|string} children - Child elements or text content
 * @return {Element} Created element
 */
export const create = (tag, attrs = {}, children = null) => {
	const element = document.createElement(tag);

	// Set attributes
	if (attrs) {
		setAttrs(element, attrs);
	}

	// Add children
	if (children) {
		if (Array.isArray(children)) {
			children.forEach((child) => {
				if (typeof child === 'string') {
					element.appendChild(document.createTextNode(child));
				} else if (child instanceof Element) {
					element.appendChild(child);
				}
			});
		} else if (typeof children === 'string') {
			element.textContent = children;
		} else if (children instanceof Element) {
			element.appendChild(children);
		}
	}

	return element;
};

/**
 * Empty element (remove all children)
 *
 * @param {Element} element - Element to empty
 */
export const empty = (element) => {
	if (!element) {
		return;
	}
	while (element.firstChild) {
		element.removeChild(element.firstChild);
	}
};

/**
 * Set text content
 *
 * @param {Element} element - Target element
 * @param {string}  text    - Text content
 */
export const setText = (element, text) => {
	if (!element) {
		return;
	}
	element.textContent = text;
};

/**
 * Disable/enable form element
 *
 * @param {Element} element  - Target form element
 * @param {boolean} disabled - True to disable, false to enable
 */
export const setDisabled = (element, disabled) => {
	if (!element) {
		return;
	}
	element.disabled = disabled;
};

/*
 * Screen-reader announcements.
 *
 * Visible status text stays in the component; screen-reader announcements go
 * through announce(). Never mount a live region together with its message, and
 * never flip its role: assistive technology only reports changes made to a
 * region that was already in the accessibility tree, so the two regions below
 * are created once and stay for the life of the page.
 */
const LIVE_REGION_IDS = {
	polite: 'dcc-live-polite',
	assertive: 'dcc-live-assertive',
};

/* Same clip technique as .dcc-sr-only, applied inline so the regions stay
 * visually hidden on any page that has not loaded that class. Never display:none
 * or [hidden]: those remove a live region from the accessibility tree. */
const LIVE_REGION_STYLES = {
	position: 'absolute',
	width: '1px',
	height: '1px',
	margin: '-1px',
	padding: '0',
	overflow: 'hidden',
	clip: 'rect(0, 0, 0, 0)',
	whiteSpace: 'nowrap',
	border: '0',
};

const LIVE_REGION_FRESH_DELAY = 100;
const LIVE_REGION_DELAY = 50;

// One pending write per region, so a later announce() supersedes an earlier one.
const liveRegionTimers = { polite: null, assertive: null };

/** The last message each region was given, so a finished one can be taken back. */
const liveRegionMessages = { polite: '', assertive: '' };

/**
 * Whether an open dialog is modal (everything outside it is inert).
 *
 * Falls back to treating any open dialog as modal where :modal is unsupported.
 *
 * @param {HTMLDialogElement} dialog - An open dialog element
 * @return {boolean} True if the dialog is modal
 */
const isModalDialog = (dialog) => {
	try {
		return dialog.matches(':modal');
	} catch (error) {
		return true;
	}
};

/**
 * Resolve the element that should host the live regions right now.
 *
 * Content outside an open modal dialog is inert and removed from the
 * accessibility tree, so the regions must live inside the topmost modal
 * dialog while one is open, and on document.body otherwise.
 *
 * @return {Element} The topmost open modal dialog, else document.body
 */
const getLiveRegionHost = () => {
	const dialogs = document.querySelectorAll('dialog[open]');
	for (let i = dialogs.length - 1; i >= 0; i--) {
		if (isModalDialog(dialogs[i])) {
			return dialogs[i];
		}
	}
	return document.body;
};

/**
 * Find or create one persistent live region.
 *
 * A region that was removed from the DOM (for example because the dialog that
 * hosted it was unmounted) is not found by id and is created again.
 *
 * @param {string}  politeness - 'polite' or 'assertive'
 * @param {boolean} withRole   - Whether to give the region role="status"
 * @return {{region: Element, created: boolean}} The region and whether it was just created
 */
const getLiveRegion = (politeness, withRole) => {
	const existing = byId(LIVE_REGION_IDS[politeness]);
	if (existing && existing.isConnected) {
		return { region: existing, created: false };
	}

	const region = document.createElement('div');
	region.id = LIVE_REGION_IDS[politeness];
	region.className = 'dcc-sr-only';
	if (withRole) {
		region.setAttribute('role', 'status');
	}
	region.setAttribute('aria-live', politeness);
	region.setAttribute('aria-atomic', 'true');
	Object.assign(region.style, LIVE_REGION_STYLES);
	getLiveRegionHost().appendChild(region);

	return { region, created: true };
};

/**
 * Find or create both persistent live regions.
 *
 * @return {{polite: {region: Element, created: boolean}, assertive: {region: Element, created: boolean}}} The regions
 */
const getLiveRegions = () => ({
	polite: getLiveRegion('polite', true),
	assertive: getLiveRegion('assertive', false),
});

/**
 * Create the two persistent live regions (idempotent).
 *
 * Appends #dcc-live-polite (role="status") and #dcc-live-assertive (no role,
 * so a message is not announced twice) to the topmost open modal dialog, or to
 * the end of document.body when none is open, visually hidden but present in
 * the accessibility tree. A region that was removed from the DOM is created
 * again. Call it early (on page load) so the regions exist before the first
 * announcement; announce() also calls it.
 *
 * @return {boolean} True if the regions are available, false if there is no document body yet
 */
export const ensureLiveRegions = () => {
	if (!document.body) {
		return false;
	}
	getLiveRegions();
	return true;
};

/**
 * Hand the live regions back before the element that hosts them is removed.
 *
 * announce() moves #dcc-live-polite / #dcc-live-assertive into the open modal
 * dialog, and removing that dialog from the DOM destroys them. Call this when a
 * dialog closes: any region found under `container` moves to the host that is
 * right now (document.body, or the next modal dialog down), keeping its text,
 * so a write that is still pending lands in a region that exists and is not
 * created fresh with its message. It works on a detached subtree.
 *
 * @param {Element} container - The element about to be removed, usually the closing dialog
 */
export const releaseLiveRegions = (container) => {
	if (!container || !document.body) {
		return;
	}

	const host = getLiveRegionHost();
	if (host === container || container.contains(host)) {
		return;
	}

	Object.values(LIVE_REGION_IDS).forEach((id) => {
		const region = container.querySelector(`#${id}`);
		if (region) {
			host.appendChild(region);
		}
	});
};

/**
 * Write a pending message into a region, moving the region to the current host first.
 *
 * The host is resolved here, at write time, so a modal that opened (or closed)
 * since announce() was called is honoured. A region that was just moved or
 * recreated is not announced if written at once, so the move happens now and
 * the text is written after a longer settle delay.
 *
 * @param {string} level   - 'polite' or 'assertive'
 * @param {string} message - Text to announce
 */
const writeLiveRegion = (level, message) => {
	liveRegionTimers[level] = null;

	const host = getLiveRegionHost();
	const { region, created } = getLiveRegion(level, level === 'polite');
	let settle = created;

	if (region.parentNode !== host) {
		region.textContent = '';
		host.appendChild(region);
		settle = true;
	}

	if (!settle) {
		region.textContent = message;
		return;
	}

	liveRegionTimers[level] = setTimeout(() => {
		liveRegionTimers[level] = null;
		// The host can change again during the settle delay: move and settle once more.
		if (!region.isConnected || region.parentNode !== getLiveRegionHost()) {
			writeLiveRegion(level, message);
			return;
		}
		region.textContent = message;
	}, LIVE_REGION_FRESH_DELAY);
};

/**
 * Announce a message to screen readers through a persistent live region.
 *
 * The region is cleared first and written on a short deferred tick, so an
 * identical repeated message is announced again. The regions follow the top
 * modal dialog: while one is open they live inside it (content outside a modal
 * is inert and silent), otherwise on document.body. Callers need do nothing
 * different. A later call cancels a pending write to the same region. Call it
 * from an effect or event handler after state has settled, and keep the visible
 * status text in the component.
 *
 * @param {string} message    - Text to announce; empty or non-string is ignored
 * @param {string} politeness - 'polite' (default) or 'assertive'
 */
export const announce = (message, politeness = 'polite') => {
	if (typeof message !== 'string' || message === '' || !document.body) {
		return;
	}

	const level = politeness === 'assertive' ? 'assertive' : 'polite';
	const regions = getLiveRegions();
	const { region } = regions[level];
	// A region inserted just now needs a beat before its first write is announced.
	const fresh = regions.polite.created || regions.assertive.created;

	region.textContent = '';
	liveRegionMessages[level] = message;
	clearTimeout(liveRegionTimers[level]);
	liveRegionTimers[level] = setTimeout(
		() => writeLiveRegion(level, message),
		fresh ? LIVE_REGION_FRESH_DELAY : LIVE_REGION_DELAY
	);
};

/**
 * Take a finished "Loading…" note back out of a live region, or stop it before it is spoken.
 *
 * Only that message is cleared: a later one in the same region stays.
 *
 * @param {string} message    - The message that was announced
 * @param {string} politeness - 'polite' (default) or 'assertive'
 */
export const retractAnnouncement = (message, politeness = 'polite') => {
	const level = politeness === 'assertive' ? 'assertive' : 'polite';
	if (liveRegionMessages[level] !== message || !document.body) {
		return;
	}
	liveRegionMessages[level] = '';
	clearTimeout(liveRegionTimers[level]);
	liveRegionTimers[level] = null;
	getLiveRegions()[level].region.textContent = '';
};
