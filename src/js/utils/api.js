/**
 * Request Layer Utility
 *
 * One normalising layer for the two transports the plugin uses: the WP REST
 * API (`createRestClient`) and admin-ajax.php (`AjaxClient`). Both turn a
 * response into `data` on success or throw a `RequestError` carrying a message
 * that is safe to show a user (a server-supplied message or the caller's
 * generic fallback, never raw response text or parser output).
 *
 * This module is shared with frontend code, so it has no `wp.i18n`: callers
 * pass already-translated messages. `genericMessage` is the fallback;
 * `sessionExpiredMessage` is shown when the server refused the request's nonce
 * or login (a page left open past its session) and `networkMessage` when no
 * response arrived at all. Each falls back to `genericMessage` when omitted.
 *
 * @module utils/api
 */

const DEFAULT_GENERIC_MESSAGE = 'The request failed. Please try again.';

/**
 * Code a `RequestError` carries when the server refused the request because
 * its nonce or login had expired.
 */
export const SESSION_EXPIRED_CODE = 'nonce_expired';

/**
 * Whether an admin-ajax.php reply that is not a JSON envelope means the
 * session or nonce has lapsed.
 *
 * `check_ajax_referer()` fails with `wp_die( '-1', 403 )`; an action that needs
 * a login, reached while logged out, ends `wp_die( '0' )`. Neither is an
 * envelope, so the body parses as the number -1 or 0.
 *
 * @param {*}      body   - Parsed body (null when it was not JSON)
 * @param {number} status - HTTP status
 * @return {boolean} True when the reply is a session-expired refusal
 */
const isSessionExpiredReply = (body, status) =>
	-1 === body || 0 === body || 403 === status;

/**
 * Error thrown by the request layer.
 *
 * `message` is always user-presentable. `code` is the server's error code, or
 * `http_<status>`, `invalid_json`, `network`. `data` is the server's error
 * `data` (REST) when present. `fieldErrors` maps a rejected request parameter
 * to the server's reason for refusing it, or is null when the response named
 * none.
 */
export class RequestError extends Error {
	/**
	 * @param {string}      message             - User-presentable message
	 * @param {Object}      details             - Error details
	 * @param {string}      details.code        - Machine-readable error code
	 * @param {number}      details.status      - HTTP status (0 when no response)
	 * @param {*}           details.data        - Server-supplied error data
	 * @param {Object|null} details.fieldErrors - Per-parameter reasons, `{ param: message }`
	 */
	constructor(
		message,
		{ code = 'request_failed', status = 0, data = null, fieldErrors = null } = {}
	) {
		super(message);
		this.name = 'RequestError';
		this.code = code;
		this.status = status;
		this.data = data;
		this.fieldErrors = fieldErrors;
	}
}

/**
 * Whether a thrown value is a fetch abort.
 *
 * @param {*} error - Thrown value
 * @return {boolean} True for an AbortError
 */
const isAbortError = (error) => !!error && 'AbortError' === error.name;

/**
 * Read a non-empty string property from a value, or ''.
 *
 * @param {*}      value - Possibly an object
 * @param {string} key   - Property name
 * @return {string} The string value, else ''
 */
const stringField = (value, key) =>
	value && 'string' === typeof value[key] ? value[key] : '';

/**
 * Error codes WordPress core uses for a request whose parameters failed
 * validation. The top-level message is generic ("Invalid parameter(s): x");
 * the real reasons are in `data.params`.
 */
const PARAM_ERROR_CODES = ['rest_invalid_param', 'rest_missing_callback_param'];

/**
 * Per-parameter reasons from a REST parameter-validation failure.
 *
 * Keeps only non-empty string values, so a malformed `data.params` yields null
 * rather than something unsafe to display. The strings are server-side
 * translated, which keeps this module free of `wp.i18n`.
 *
 * @param {string} code - Error code from the response
 * @param {*}      data - The response's error `data`
 * @return {Object|null} `{ param: message }`, or null when there are none
 */
const readFieldErrors = (code, data) => {
	if (
		!PARAM_ERROR_CODES.includes(code) ||
		!data ||
		!data.params ||
		'object' !== typeof data.params ||
		Array.isArray(data.params)
	) {
		return null;
	}
	const fieldErrors = {};
	Object.keys(data.params).forEach((param) => {
		const reason = data.params[param];
		if ('string' === typeof reason && '' !== reason.trim()) {
			fieldErrors[param] = reason;
		}
	});
	return Object.keys(fieldErrors).length > 0 ? fieldErrors : null;
};

/**
 * Run fetch(), mapping transport failures to RequestError('network').
 * AbortError propagates unchanged.
 *
 * @param {string} url            - Request URL
 * @param {Object} init           - fetch options
 * @param {string} networkMessage - Message for a request that got no response
 * @return {Promise<Response>} Response
 */
const safeFetch = async (url, init, networkMessage) => {
	try {
		return await fetch(url, init);
	} catch (error) {
		if (isAbortError(error)) {
			throw error;
		}
		throw new RequestError(networkMessage, { code: 'network' });
	}
};

/**
 * Parse a response body as JSON. Returns `{ ok: false }` when it is not JSON.
 * AbortError (body read cancelled) propagates unchanged.
 *
 * @param {Response} response - Fetch response
 * @return {Promise<{ok: boolean, body: *}>} Parse result
 */
const readJSON = async (response) => {
	try {
		return { ok: true, body: await response.json() };
	} catch (error) {
		if (isAbortError(error)) {
			throw error;
		}
		return { ok: false, body: null };
	}
};

/**
 * Create a REST client.
 *
 * `root` and `nonce` may be strings or functions returning strings (resolved
 * at call time).
 *
 * @param {Object}          config                         - Client configuration
 * @param {string|Function} config.root                    - REST root (namespace included)
 * @param {string|Function} config.nonce                   - X-WP-Nonce value
 * @param {string}          config.genericMessage          - Fallback user message
 * @param {string}          [config.sessionExpiredMessage] - Message for an expired nonce
 * @param {string}          [config.networkMessage]        - Message for an unreachable server
 * @return {{get: Function, send: Function}} Client
 */
export const createRestClient = ({
	root,
	nonce,
	genericMessage = DEFAULT_GENERIC_MESSAGE,
	sessionExpiredMessage = '',
	networkMessage = '',
}) => {
	const resolve = (value) => ('function' === typeof value ? value() : value);

	const buildUrl = (endpoint) => {
		const rootValue = resolve(root) || '';
		const base = rootValue.endsWith('/') ? rootValue : `${rootValue}/`;
		// Endpoints are passed bare (e.g. 'edits/pending'); the root already
		// includes the namespace. Trim only a leading slash defensively.
		return `${base}${endpoint.replace(/^\//, '')}`;
	};

	const request = async (endpoint, init) => {
		const response = await safeFetch(
			buildUrl(endpoint),
			{
				...init,
				headers: {
					'X-WP-Nonce': resolve(nonce) || '',
					'Content-Type': 'application/json',
				},
				credentials: 'same-origin',
			},
			networkMessage || genericMessage
		);

		const parsed = await readJSON(response);

		if (!response.ok) {
			const body = parsed.ok ? parsed.body : null;
			const code = stringField(body, 'code') || `http_${response.status}`;
			const data = body && undefined !== body.data ? body.data : null;
			const fieldErrors = readFieldErrors(code, data);
			// WordPress words a parameter failure generically; the reasons in
			// `data.params` are what the user can act on. A stale REST nonce
			// is worded "Cookie check failed", which says nothing to a user.
			let message;
			if (fieldErrors) {
				message = Object.values(fieldErrors).join(' ');
			} else if (
				'rest_cookie_invalid_nonce' === code &&
				sessionExpiredMessage
			) {
				message = sessionExpiredMessage;
			} else {
				message = stringField(body, 'message') || genericMessage;
			}
			throw new RequestError(message, {
				code,
				status: response.status,
				data,
				fieldErrors,
			});
		}

		if (!parsed.ok) {
			throw new RequestError(genericMessage, {
				code: 'invalid_json',
				status: response.status,
			});
		}

		return parsed.body;
	};

	return {
		/**
		 * GET an endpoint.
		 *
		 * @param {string}      endpoint         - Bare endpoint path
		 * @param {Object}      options          - Options
		 * @param {AbortSignal} [options.signal] - Abort signal
		 * @return {Promise<*>} Parsed JSON body
		 */
		get: (endpoint, { signal } = {}) => request(endpoint, { signal }),

		/**
		 * Send a request with an optional JSON payload.
		 *
		 * @param {string}      endpoint         - Bare endpoint path
		 * @param {string}      method           - HTTP method
		 * @param {Object|null} payload          - JSON payload (omitted when null)
		 * @param {Object}      options          - Options
		 * @param {AbortSignal} [options.signal] - Abort signal
		 * @return {Promise<*>} Parsed JSON body
		 */
		send: (endpoint, method = 'POST', payload = null, { signal } = {}) => {
			const init = { method, signal };
			if (null !== payload && undefined !== payload) {
				init.body = JSON.stringify(payload);
			}
			return request(endpoint, init);
		},
	};
};

/**
 * Create a gate for imperative "latest request wins" loaders.
 *
 * `next()` aborts the previous request and returns a token whose `isLatest()`
 * is true only while no newer `next()` has been issued.
 *
 * @return {{next: Function, abort: Function}} Gate
 */
export const createLatestGate = () => {
	let controller = null;
	let counter = 0;

	return {
		next() {
			if (controller) {
				controller.abort();
			}
			controller = new AbortController();
			counter += 1;
			const mine = counter;
			return {
				signal: controller.signal,
				isLatest: () => mine === counter,
			};
		},
		abort() {
			if (controller) {
				controller.abort();
				controller = null;
			}
			counter += 1;
		},
	};
};

/**
 * Create URLSearchParams for admin-ajax.php requests
 *
 * @param {string} action - WordPress AJAX action name
 * @param {Object} data   - Additional data to send
 * @return {URLSearchParams} Formatted data for admin-ajax.php
 */
const createAjaxParams = (action, data = {}) => {
	return new URLSearchParams({
		action,
		...data,
	});
};

/**
 * AJAX Client for admin-ajax.php
 *
 * Provides methods for making AJAX requests to WordPress admin-ajax.php
 * with consistent error handling and authentication. Failures throw
 * `RequestError` with a user-presentable message.
 */
export class AjaxClient {
	/**
	 * Create a new AJAX client
	 *
	 * @param {Object} config                         - Configuration object
	 * @param {string} config.ajaxUrl                 - admin-ajax.php URL
	 * @param {string} config.nonce                   - AJAX nonce
	 * @param {string} [config.genericMessage]        - Fallback user message
	 * @param {string} [config.sessionExpiredMessage] - Message for an expired nonce or login
	 * @param {string} [config.networkMessage]        - Message for an unreachable server
	 */
	constructor(config) {
		if (!config.ajaxUrl) {
			throw new Error('AJAX client requires ajaxUrl');
		}

		this.ajaxUrl = config.ajaxUrl;
		this.nonce = config.nonce;
		this.genericMessage = config.genericMessage || 'AJAX request failed';
		this.sessionExpiredMessage =
			config.sessionExpiredMessage || this.genericMessage;
		this.networkMessage = config.networkMessage || this.genericMessage;
	}

	/**
	 * Make an AJAX POST request
	 *
	 * @param {string} action  - WordPress AJAX action name
	 * @param {Object} data    - Additional data to send
	 * @param {Object} options - Additional fetch options (e.g. `signal`)
	 * @return {Promise<any>} Response data
	 */
	async post(action, data = {}, options = {}) {
		const params = createAjaxParams(action, {
			...data,
			...(this.nonce && { nonce: this.nonce }),
		});

		const response = await safeFetch(
			this.ajaxUrl,
			{
				method: 'POST',
				headers: {
					'Content-Type':
						'application/x-www-form-urlencoded; charset=UTF-8',
				},
				body: params,
				credentials: 'same-origin',
				...options,
			},
			this.networkMessage
		);

		const parsed = await readJSON(response);
		const result = parsed.ok ? parsed.body : null;
		const isEnvelope =
			!!result && 'object' === typeof result && 'success' in result;

		// WordPress AJAX returns { success: true/false, data: ... }. An error
		// may arrive with a non-2xx status and still carry the JSON envelope
		// (wp_send_json_error with a custom status code).
		if (isEnvelope && result.success && response.ok) {
			return result.data;
		}

		if (!isEnvelope && isSessionExpiredReply(result, response.status)) {
			throw new RequestError(this.sessionExpiredMessage, {
				code: SESSION_EXPIRED_CODE,
				status: response.status,
			});
		}

		if (!isEnvelope) {
			throw new RequestError(this.genericMessage, {
				code: response.ok ? 'invalid_json' : `http_${response.status}`,
				status: response.status,
			});
		}

		const errorData = result.data;
		const serverMessage =
			'string' === typeof errorData
				? errorData
				: stringField(errorData, 'message');
		const fallbackCode = response.ok
			? 'ajax_error'
			: `http_${response.status}`;

		throw new RequestError(serverMessage || this.genericMessage, {
			code: stringField(errorData, 'code') || fallbackCode,
			status: response.status,
			data: errorData && 'object' === typeof errorData ? errorData : null,
		});
	}
}

/**
 * Create an AJAX client instance from Script Module data-island values
 *
 * @param {Object} config                         - Configuration object (read from a Script Module data island)
 * @param {string} config.ajaxUrl                 - admin-ajax.php URL
 * @param {string} config.nonce                   - AJAX nonce
 * @param {string} [config.genericMessage]        - Fallback user message
 * @param {string} [config.sessionExpiredMessage] - Message for an expired nonce or login
 * @param {string} [config.networkMessage]        - Message for an unreachable server
 * @return {AjaxClient} Configured AJAX client
 */
export const createAjaxClient = (config) => {
	return new AjaxClient({
		ajaxUrl: config.ajaxUrl,
		nonce: config.nonce,
		genericMessage: config.genericMessage,
		sessionExpiredMessage: config.sessionExpiredMessage,
		networkMessage: config.networkMessage,
	});
};
