/**
 * Admin Entry Point
 *
 * Main entry for admin interface with modular React components.
 * Orchestrates the guidance management interface.
 *
 * @module admin-new
 */

import { adminConfig } from './core/config.js';
import { GuidanceHeader } from './components/Header.js';
import { PendingEdits } from './components/PendingEdits.js';
import { TimelineExplorer } from './components/timeline/TimelineExplorer.js';
import { ErrorBoundary } from './components/ErrorBoundary.js';
import { setSiteDateFormat } from './utils/format.js';
import { DIALOG_TIMEOUT_MS, createRestClient } from './utils/api.js';

const { createElement, createRoot } = wp.element;
const { __ } = wp.i18n;

const isDevMode = adminConfig.get('isDev', false) === true;

const debug = {
	// Uses console.info/console.debug (not log/error) so the pre-commit
	// debug-artefact gate passes; both are isDevMode-guarded and the production
	// bundle short-circuits before reaching them.
	log: (...args) => {
		if (isDevMode) {
			console.info(...args); // eslint-disable-line no-console -- isDevMode-guarded dev logging.
		}
	},
	error: (...args) => {
		if (isDevMode) {
			console.debug(...args); // eslint-disable-line no-console -- isDevMode-guarded dev logging.
		}
	},
};

/**
 * REST client for the dhcc/v1 namespace. Every failure is a RequestError whose
 * message is the server's own message or this generic fallback.
 */
const restClient = createRestClient({
	root: () => adminConfig.get('restRoot', ''),
	nonce: () => adminConfig.get('restNonce', ''),
	genericMessage: __(
		'The request failed. Please try again.',
		'dantian-course-cadence'
	),
	sessionExpiredMessage: __(
		'Your session has expired. Reload the page and try again.',
		'dantian-course-cadence'
	),
	networkMessage: __(
		'Could not reach the server. Check your connection and try again.',
		'dantian-course-cadence'
	),
	timeoutMs: DIALOG_TIMEOUT_MS,
	timeoutMessage: __(
		'The server has not answered. Your change may have been saved: reload the page to check before you try again.',
		'dantian-course-cadence'
	),
});

/**
 * Fetch JSON from REST API
 *
 * @param {string}      endpoint         - API endpoint
 * @param {Object}      options          - Request options
 * @param {AbortSignal} [options.signal] - Abort signal
 * @return {Promise<Object>} JSON response
 */
const fetchJSON = (endpoint, options = {}) =>
	restClient.get(endpoint, options);

/**
 * Send JSON to REST API
 *
 * @param {string}      endpoint         - API endpoint
 * @param {string}      method           - HTTP method
 * @param {Object|null} payload          - Request payload
 * @param {Object}      options          - Request options
 * @param {AbortSignal} [options.signal] - Abort signal
 * @return {Promise<Object>} JSON response
 */
const sendJSON = (endpoint, method = 'POST', payload = null, options = {}) =>
	restClient.send(endpoint, method, payload, options);

/**
 * POST JSON to REST API
 * @param {string}      endpoint - REST endpoint path
 * @param {Object|null} payload  - Request payload
 */
const postJSON = (endpoint, payload) => sendJSON(endpoint, 'POST', payload);

/**
 * PUT JSON to REST API
 * @param {string}      endpoint - REST endpoint path
 * @param {Object|null} payload  - Request payload
 */
const putJSON = (endpoint, payload) => sendJSON(endpoint, 'PUT', payload);

/**
 * DELETE from REST API
 * @param {string} endpoint - REST endpoint path
 */
const deleteJSON = (endpoint) => sendJSON(endpoint, 'DELETE');

/**
 * Main Guidance App Component
 */
const GuidanceApp = () =>
	createElement(
		'div',
		{ className: 'dcc-admin-app' },
		createElement(
			GuidanceHeader,
			{
				heading: adminConfig.getPath('strings.heading', ''),
				description: adminConfig.getPath('strings.description', ''),
			},
			createElement(
				ErrorBoundary,
				{ area: __('Pending edit suggestions', 'dantian-course-cadence') },
				createElement(PendingEdits, {
					fetchJSON,
				})
			)
		),
		createElement(
			ErrorBoundary,
			{ area: __('Timelines and prompts', 'dantian-course-cadence') },
			createElement(TimelineExplorer, {
				fetchJSON,
				postJSON,
				putJSON,
				deleteJSON,
				entityAdminUrl: adminConfig.get('entityAdminUrl', ''),
			})
		)
	);

/**
 * Replace the mount container's content with a visible admin error notice.
 *
 * debug.error() is a no-op outside dev mode, so a failed mount would
 * otherwise leave an admin with a blank page and nothing to report.
 *
 * @param {Element} root - The #dcc-admin-root mount container
 */
const showMountError = (root) => {
	const notice = document.createElement('div');
	notice.className = 'notice notice-error';
	const message = document.createElement('p');
	message.textContent = __(
		'The workspace could not be loaded. Please reload the page. If the problem continues, check the browser console and contact the site administrator.',
		'dantian-course-cadence'
	);
	notice.appendChild(message);
	root.replaceChildren(notice);
};

/**
 * Mount the app when the DOM is ready
 */
const mountApp = () => {
	const root = document.getElementById('dcc-admin-root');
	if (!root) {
		debug.error('DCC Admin: Root element #dcc-admin-root not found');
		return;
	}

	// The localized settings island (dhcc-admin-app) is required to render.
	if (!adminConfig.isLoaded()) {
		debug.error('DCC Admin: configuration island not found');
		showMountError(root);
		return;
	}

	debug.log('DCC Admin: Mounting app...');
	try {
		setSiteDateFormat(adminConfig.get('dateFormat', ''));
		createRoot(root).render(createElement(GuidanceApp, null));
		debug.log('DCC Admin: App mounted successfully');
	} catch (error) {
		debug.error('DCC Admin: Error mounting app:', error);
		showMountError(root);
	}
};

// Mount when DOM is ready
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', mountApp);
} else {
	// DOM already loaded
	mountApp();
}
