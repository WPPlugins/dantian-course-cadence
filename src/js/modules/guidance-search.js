/**
 * Guidance Search Module
 *
 * Powers the AJAX search form in the student guidance shortcode,
 * allowing keyword search across all weeks of a timeline.
 *
 * @module guidance-search
 */

import { frontendConfig, getAjaxUrl } from 'dhcc-config';
import { createLatestGate, isSessionExpiredReply } from 'dhcc-api';
import { announce, ensureLiveRegions } from 'dhcc-dom';

const SELECTORS = {
	form: '.dcc-search-form',
	input: '.dcc-search-input',
	results: '.dcc-search-results',
	clear: '.dcc-search-clear',
	submit: '.dcc-search-submit',
};

/**
 * Initialise all search forms on the page.
 */
export function initGuidanceSearch() {
	const forms = document.querySelectorAll(SELECTORS.form);
	if (!forms.length) {
		return;
	}

	// The screen-reader channel is a persistent region present before any search runs;
	// the results container itself is plain (non-live) markup.
	ensureLiveRegions();

	forms.forEach((form) => {
		const input = form.querySelector(SELECTORS.input);
		// Support both single-course (.dcc-student-guidance, .dcc-course-section)
		// and multi-course (.dcc-guidance-header, .dcc-all-courses-guidance) containers.
		const resultsContainer = form
			.closest(
				'.dcc-student-guidance, .dcc-course-section, .dcc-guidance-header, .dcc-all-courses-guidance'
			)
			?.querySelector(SELECTORS.results);

		if (!input || !resultsContainer) {
			return;
		}

		const clearBtn = form.querySelector(SELECTORS.clear);

		let debounceTimer = null;
		// Latest-request-wins: a newer search, or clearing the input, aborts the
		// in-flight one so a slow earlier response can never overwrite newer results.
		const gate = createLatestGate();

		input.addEventListener('input', () => {
			clearTimeout(debounceTimer);
			const keyword = input.value.trim();

			if (keyword.length < 2) {
				gate.abort();
				while (resultsContainer.firstChild) {
					resultsContainer.removeChild(resultsContainer.firstChild);
				}
				resultsContainer.hidden = true;
				if (clearBtn) {
					clearBtn.hidden = true;
				}
				return;
			}

			if (clearBtn) {
				clearBtn.hidden = false;
			}

			debounceTimer = setTimeout(() => {
				performSearch(form, keyword, resultsContainer, gate);
			}, 350);
		});

		if (clearBtn) {
			clearBtn.addEventListener('click', () => {
				clearTimeout(debounceTimer);
				gate.abort();
				input.value = '';
				while (resultsContainer.firstChild) {
					resultsContainer.removeChild(resultsContainer.firstChild);
				}
				resultsContainer.hidden = true;
				clearBtn.hidden = true;
				input.focus();
			});
		}

		// The markup is a real GET form (works without JavaScript, results rendered by the
		// server). With JavaScript the submit — Enter or the button — is intercepted and
		// runs the live search instead of reloading the page.
		form.addEventListener('submit', (e) => {
			e.preventDefault();
			clearTimeout(debounceTimer);
			const keyword = input.value.trim();
			if (keyword.length >= 2) {
				performSearch(form, keyword, resultsContainer, gate);
			}
		});

		// Live search replaces the button. The clear control is server-rendered `hidden`
		// (it does nothing without JavaScript); reveal it here when the input already
		// holds a keyword, as after a server-rendered (no-JS) search.
		const submitBtn = form.querySelector(SELECTORS.submit);
		if (submitBtn) {
			submitBtn.hidden = true;
		}
		if (clearBtn) {
			clearBtn.hidden = input.value.trim().length < 2;
		}
	});
}

/**
 * Execute the AJAX search.
 *
 * @param {HTMLFormElement} form
 * @param {string}          keyword
 * @param {HTMLElement}     container
 * @param {Object}          gate      Latest-request gate for this form.
 */
function performSearch(form, keyword, container, gate) {
	const timelineId = form.dataset.timelineId;
	const timelineIds = form.dataset.timelineIds;
	const nonce = form.dataset.nonce;

	if ((!timelineId && !timelineIds) || !nonce) {
		return;
	}

	const body = new URLSearchParams({
		action: 'dhcc_search_guidance',
		nonce,
		keyword,
	});

	// Send either timeline_ids (multi-course) or timeline_id (single).
	if (timelineIds) {
		body.set('timeline_ids', timelineIds);
	} else {
		body.set('timeline_id', timelineId);
	}

	const ajaxUrl = getAjaxUrl(frontendConfig);
	if (!ajaxUrl) {
		// The data island carries no endpoint: fail visibly instead of posting to a guessed URL.
		const message = searchErrorText();
		showMessage(container, 'dcc-search-error', message);
		container.hidden = false;
		announce(message, 'assertive');
		return;
	}

	const loadingP = document.createElement('p');
	loadingP.className = 'dcc-search-loading';
	loadingP.textContent = frontendConfig.get(
		'searchingText',
		'Searching\u2026'
	);
	while (container.firstChild) {
		container.removeChild(container.firstChild);
	}
	container.appendChild(loadingP);
	container.hidden = false;

	const ticket = gate.next();

	fetch(ajaxUrl, {
		method: 'POST',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
		body,
		signal: ticket.signal,
	})
		.then(async (res) => ({ status: res.status, json: await res.json() }))
		.then(({ status, json }) => {
			if (!ticket.isLatest()) {
				return;
			}
			const results = json?.data?.results;
			if (json?.success !== true || !Array.isArray(results)) {
				// success:false or an unexpected shape is a failure, never "no results".
				const serverMessage = json?.data?.message;
				const message =
					typeof serverMessage === 'string' && serverMessage
						? serverMessage
						: searchErrorText(
								'object' !== typeof json && isSessionExpiredReply(json, status)
							);
				showMessage(container, 'dcc-search-error', message);
				announce(message, 'assertive');
				return;
			}
			if (!results.length) {
				const emptyText = frontendConfig.get(
					'noResultsText',
					'No results in this week or earlier weeks.'
				);
				showMessage(container, 'dcc-search-empty', emptyText);
				announce(emptyText);
				return;
			}
			renderResults(results, container);
			// The server builds the summary: it has the locale's plural rules.
			const summary = json.data.summary;
			if (typeof summary === 'string' && summary) {
				announce(summary);
			}
		})
		.catch((err) => {
			if (err?.name === 'AbortError' || !ticket.isLatest()) {
				return;
			}
			const message = searchErrorText();
			showMessage(container, 'dcc-search-error', message);
			announce(message, 'assertive');
		});
}

/**
 * The search-failure string from the data island.
 *
 * @param {boolean} [expired=false] - The server refused the page's nonce or login: only a reload helps.
 * @return {string} Message.
 */
function searchErrorText(expired = false) {
	if (expired) {
		return frontendConfig.get(
			'sessionExpiredMessage',
			'Your session has expired. Reload the page and try again.'
		);
	}
	return frontendConfig.get('searchError', 'Search failed. Please try again.');
}

/**
 * Replace the container contents with a single visible message.
 *
 * @param {HTMLElement} container
 * @param {string}      className
 * @param {string}      text
 */
function showMessage(container, className, text) {
	const p = document.createElement('p');
	p.className = className;
	p.textContent = text;
	while (container.firstChild) {
		container.removeChild(container.firstChild);
	}
	container.appendChild(p);
}

/**
 * Build the link to a result's week from the current page URL.
 *
 * Mirrors the server's remove_query_arg()/add_query_arg() week links: `dhcc_q` (the
 * no-JS search keyword) is dropped so the page does not reopen with server-rendered
 * results, and every other query argument (a plain-permalink `page_id`, a view mode, a tracking arg) is kept,
 * the path is never re-encoded, and the fragment is dropped. `dhcc_from` is removed
 * because the calendar-date anchor and an ordinal week select the same view differently.
 *
 * @param {number} weekNum  Week number within the result's own course.
 * @param {number} courseId Result's course id, or 0 when unknown.
 * @return {string} Absolute URL.
 */
function buildWeekUrl(weekNum, courseId) {
	const url = new URL(window.location.href);
	url.hash = '';
	url.searchParams.delete('dhcc_from');
	url.searchParams.delete('dhcc_q');
	url.searchParams.set('dhcc_week', String(weekNum));
	if (courseId) {
		url.searchParams.set('dhcc_course_id', String(courseId));
	} else {
		url.searchParams.delete('dhcc_course_id');
	}
	return url.toString();
}

/**
 * Render search result items.
 *
 * @param {Array}       results
 * @param {HTMLElement} container
 */
function renderResults(results, container) {
	const weekLabelTemplate = frontendConfig.get('weekLabelTemplate', 'Week %d');

	const ul = document.createElement('ul');
	ul.className = 'dcc-search-results-list';
	ul.setAttribute('role', 'list');

	results.forEach((r) => {
		const weekNum = parseInt(r.week_number, 10) || 0;
		// TL-1: scope the link to the result's own course. A bare ?dhcc_week=N is
		// ambiguous across a multi-course search — the guidance page cannot tell which
		// timeline the ordinal belongs to, and used to apply it to every subject at once.
		const courseId = parseInt(r.course_id, 10) || 0;
		const url = buildWeekUrl(weekNum, courseId);

		const weekSpan = document.createElement('span');
		weekSpan.className = 'dcc-search-result-week';
		weekSpan.textContent = weekLabelTemplate.replace('%d', String(weekNum));

		const anchor = document.createElement('a');
		anchor.href = url;
		anchor.className = 'dcc-search-result-link';
		anchor.appendChild(weekSpan);

		if (r.course_name) {
			const courseSpan = document.createElement('span');
			courseSpan.className = 'dcc-search-result-course';
			courseSpan.textContent = r.course_name;
			anchor.appendChild(courseSpan);
		}

		const subjectSpan = document.createElement('span');
		subjectSpan.className = 'dcc-search-result-subject';
		subjectSpan.textContent = r.subject;
		anchor.appendChild(subjectSpan);

		const snippetP = document.createElement('p');
		snippetP.className = 'dcc-search-result-snippet';
		snippetP.textContent = r.snippet;

		const li = document.createElement('li');
		li.className = 'dcc-search-result-item';
		li.appendChild(anchor);
		li.appendChild(snippetP);

		ul.appendChild(li);
	});

	while (container.firstChild) {
		container.removeChild(container.firstChild);
	}
	container.appendChild(ul);
}
