/**
 * Cross-course overview dashboard — year/course cascading filter, plus the
 * per-student catch-up actions in the Overview's cross-course review panel.
 *
 * UXR-F1: the panel lists WHO is behind across every course; these handlers let
 * an operator send or dismiss from there instead of navigating into each course's
 * workspace one at a time. Both actions post to the EXISTING
 * PendingCatchupRestController routes — no new endpoint was introduced, so no new
 * authorization surface exists to audit. A send is a queued job (PERF-16): the
 * row follows the controller's own jobs/{job_id} status route until it is done. That controller's own manage_options
 * permission_callback stays the enforcement point; nothing here is a security check.
 */
import { readModuleData } from '../core/config.js';
import { isExpiredRestNonce } from '../utils/api.js';
import { announce, ensureLiveRegions, isVisible } from '../utils/dom.js';

/**
 * What to say when a page was left open past its session.
 *
 * @param {*}      body Parsed REST answer.
 * @param {Object} d    Module data.
 * @return {string} The session-expired sentence, or '' for any other answer.
 */
const expiredMessage = (body, d) =>
	isExpiredRestNonce(body) ? d.sessionExpired || '' : '';

/**
 * Whether a class option belongs under a year (R-01). One rule with the server's
 * CourseYearResolver::matches_year(): every class under "all", and a class that
 * carries no year under every year.
 *
 * @param {HTMLOptionElement} option Class option carrying `data-years`.
 * @param {string}            year   The selected year, or 'all'.
 * @return {boolean} True when the option is listed under the year.
 */
function optionMatchesYear(option, year) {
	const years = (option.dataset.years || '').split(' ').filter(Boolean);

	return 'all' === year || 0 === years.length || years.includes(year);
}

/**
 * Cascading year/class filter. Every class is already in the select (the server
 * renders them all, hiding the ones outside the chosen year), so a year change
 * re-shows or hides options in place, without a reload. The form keeps its
 * Filter button; nothing submits on change.
 */
function initFilter() {
	const yearSelect = document.getElementById('dcc-year-select');
	const courseSelect = document.getElementById('dcc-course-filter');

	if (!yearSelect || !courseSelect) {
		return;
	}

	yearSelect.addEventListener('change', function () {
		Array.from(courseSelect.options).forEach(function (option) {
			// The "All" (0) and "Active only" (-1) scopes belong to every year.
			if (Number(option.value) <= 0) {
				return;
			}

			const matches = optionMatchesYear(option, yearSelect.value);
			option.hidden = !matches;
			option.disabled = !matches;
		});

		const chosen = courseSelect.selectedOptions[0];

		if (!chosen || chosen.hidden) {
			courseSelect.value = '0';
		}
	});
}

/**
 * Mark a row's action buttons busy (or idle again) without ever disabling them.
 *
 * A native `disabled` button drops out of the tab order, so a keyboard user who
 * pressed Send loses focus to <body> while the request runs. `aria-disabled`
 * keeps the control focusable and exposed as unavailable; the click handler
 * ignores activations while it is set. The `disabled` class is core's own
 * visual state for `.button`.
 *
 * @param {Iterable<HTMLButtonElement>} buttons Row action buttons.
 * @param {boolean}                     busy    True while a request is in flight.
 */
function setBusy(buttons, busy) {
	buttons.forEach(function (b) {
		if (busy) {
			b.setAttribute('aria-disabled', 'true');
		} else {
			b.removeAttribute('aria-disabled');
		}
		b.classList.toggle('disabled', busy);
	});
}

/**
 * Choose where focus goes when a row's action buttons are removed: the next
 * row's first action control, else the previous row's, else the panel heading
 * (made a programmatic focus target). Only visible controls qualify, so rows
 * inside a collapsed course <details> are skipped.
 *
 * @param {HTMLElement} panel The cross-course panel.
 * @param {HTMLElement} row   The row whose buttons are about to be removed.
 * @return {HTMLElement|null} The element to focus.
 */
function findFocusSuccessor(panel, row) {
	const rows = Array.from(panel.querySelectorAll('tr'));
	const index = rows.indexOf(row);
	const firstControl = function (candidate) {
		return Array.from(candidate.querySelectorAll('.dcc-pending-actions button'))
			.find(isVisible) || null;
	};
	const after = rows.slice(index + 1);
	const before = rows.slice(0, index).reverse();
	const successor = after.concat(before).map(firstControl).find(Boolean);

	if (successor) {
		return successor;
	}

	const heading = panel.querySelector('#dcc-pending-catchups-title') || panel;

	if (!heading.hasAttribute('tabindex')) {
		heading.setAttribute('tabindex', '-1');
	}

	return heading;
}

// Queued send (PERF-16): poll the job every 2 s, backing off to 5 s after 30 s
// (the same cadence as the workspace PendingCatchupBanner).
const POLL_FAST_MS = 2000;
const POLL_SLOW_MS = 5000;
const POLL_BACKOFF_AFTER_MS = 30000;
// Consecutive poll failures after which the send is reported as failed.
const MAX_POLL_ERRORS = 3;
// Watching ends after 15 minutes: a job still queued or running then is
// reported as running in the background, not polled forever.
const POLL_CEILING_MS = 15 * 60 * 1000;

const isRecord = (value) =>
	null !== value && 'object' === typeof value && !Array.isArray(value);

const isJobId = (value) =>
	'string' === typeof value && /^[a-f0-9-]{36}$/.test(value);

/**
 * Coerce a value to a non-negative whole number (0 when it is not one).
 *
 * @param {*} value Raw value.
 * @return {number} Non-negative integer.
 */
const toCount = (value) => {
	const number = Math.floor(Number(value));
	return Number.isFinite(number) && number > 0 ? number : 0;
};

/**
 * Fill a localised template's numbered integer placeholders (%1$d, %2$d…).
 *
 * @param {string}    template Localised string from the module data.
 * @param {...number} values   Values, in placeholder order.
 * @return {string} The filled string.
 */
const fillCounts = (template, ...values) =>
	values.reduce(
		(out, value, index) => out.split(`%${index + 1}$d`).join(String(value)),
		template
	);

/** UXR-F1: per-student Send / Dismiss (and Undo of a dismissal) inside the cross-course panel. */
function initCatchupActions() {
	const panel = document.getElementById('dcc-pending-catchups');

	if (!panel) {
		return;
	}

	const d = readModuleData('dhcc-cross-course-dashboard');
	const i18n = d.i18n || {};

	// Without the REST credentials the buttons cannot work. Remove them rather
	// than leave controls that look actionable and silently do nothing — an
	// inert button is a worse failure than an absent one.
	if (!d.restRoot || !d.restNonce) {
		panel.querySelectorAll('.dcc-pending-actions').forEach(function (cell) {
			cell.textContent = '';
		});
		return;
	}

	// Outcomes are spoken through the persistent announcer; the per-row status
	// span is only the visible message.
	ensureLiveRegions();

	// The Overview's class filter rides along so the server can count the KPI card the same way the
	// page did: `null` is unfiltered (no argument), an empty list is a filter that selects no class.
	const scopeQuery = Array.isArray(d.scopeIds)
		? '?scope=' + d.scopeIds.map(function (id) { return parseInt(id, 10) || 0; }).join(',')
		: '';

	// A menu badge taken out at zero leaves this marker where it stood, so an Undo can put it back.
	const badgeMarkers = new Map();

	/**
	 * Set a menu badge's visible text, hover text, spoken text and `count-N` class.
	 *
	 * @param {Element} badge    The badge span.
	 * @param {number}  students Students behind.
	 * @param {string}  visible  Visible text.
	 * @param {string}  spoken   Spoken text, also the hover text.
	 */
	const setBadgeText = function (badge, students, visible, spoken) {
		const shown = badge.querySelector('[aria-hidden="true"]');
		const hidden = badge.querySelector('.screen-reader-text');
		if (visible && shown) {
			shown.textContent = visible;
			shown.setAttribute('title', spoken);
		}
		if (spoken && hidden) {
			hidden.textContent = spoken;
		}
		Array.from(badge.classList).forEach(function (name) {
			if (/^count-\d+$/.test(name)) {
				badge.classList.remove(name);
			}
		});
		badge.classList.add('count-' + students);
	};

	/**
	 * Refresh the heading, KPI card and menu badge from the server's `counts` (R2-06). Every string
	 * arrives already translated and pluralised; this only swaps text in. Targets are found by the
	 * plugin's own markers, never by selecting into core's #adminmenu.
	 *
	 * @param {*} counts The `counts` member of a REST response; anything but a record is ignored.
	 */
	const applyCounts = function (counts) {
		if (!isRecord(counts)) {
			return;
		}

		const heading = panel.querySelector('[data-dcc-count="heading"]');
		if (heading && 'string' === typeof counts.heading) {
			heading.textContent = counts.heading;
		}

		// S-19: each class line follows too. A class missing from the answer has nobody behind now.
		if (counts.courses && 'object' === typeof counts.courses) {
			panel.querySelectorAll('.dcc-pending-course').forEach(function (block) {
				const texts = counts.courses[block.dataset.dccCourseId];
				const title = block.querySelector('.dcc-pending-course__title');
				const summary = block.querySelector('.dcc-pending-course__detail summary');
				const review = block.querySelector('.dcc-pending-course__summary a');
				if (title) {
					title.textContent = texts ? texts.line : (block.dataset.dccClear || '');
				}
				if (summary) {
					summary.textContent = texts ? texts.listed : (i18n.listedPlain || summary.textContent);
				}
				if (review) {
					review.hidden = !texts;
				}
			});
		}

		const kpi = document.querySelector('[data-dcc-kpi="catchup"]');
		if (kpi) {
			const value = kpi.querySelector('.dcc-kpi-card__value');
			const label = kpi.querySelector('.dcc-kpi-card__label');
			if (value && 'string' === typeof counts.kpi_value) {
				value.textContent = counts.kpi_value;
			}
			if (label && 'string' === typeof counts.kpi_label) {
				label.textContent = counts.kpi_label;
			}
			if ('string' === typeof counts.kpi_state && /^[a-z]+$/.test(counts.kpi_state)) {
				Array.from(kpi.classList).forEach(function (name) {
					if (name.startsWith('dcc-kpi-card--')) {
						kpi.classList.remove(name);
					}
				});
				kpi.classList.add('dcc-kpi-card--' + counts.kpi_state);
			}
			const link = kpi.closest('a');
			if (link) {
				if ('string' === typeof counts.kpi_url && counts.kpi_url) {
					link.setAttribute('href', counts.kpi_url);
				}
				if ('string' === typeof counts.kpi_aria && counts.kpi_aria) {
					link.setAttribute('aria-label', counts.kpi_aria);
				}
			}
		}

		const visible = 'string' === typeof counts.badge_visible ? counts.badge_visible : '';
		const spoken = 'string' === typeof counts.badge_spoken ? counts.badge_spoken : '';
		const students = toCount(counts.students);
		document.querySelectorAll('.dcc-catchup-badge').forEach(function (badge) {
			if (students < 1) {
				const marker = document.createComment('');
				badge.replaceWith(marker);
				badgeMarkers.set(marker, badge);
			}
			setBadgeText(badge, students, visible, spoken);
		});
		badgeMarkers.forEach(function (badge, marker) {
			if (students > 0 && marker.isConnected) {
				setBadgeText(badge, students, visible, spoken);
				marker.replaceWith(badge);
				badgeMarkers.delete(marker);
			}
		});
	};

	/**
	 * Call a pending-catchups route; resolves with the status and the parsed body
	 * (null when it is not JSON), rejects only on a network failure.
	 *
	 * @param {string} url     Full route URL.
	 * @param {Object} options fetch() options (method, body).
	 * @return {Promise<{ok: boolean, status: number, body: *}>} Response summary.
	 */
	const requestJSON = function (url, options) {
		return fetch(url, {
			...options,
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': d.restNonce,
			},
		}).then(function (response) {
			return response
				.json()
				.catch(function () {
					return null;
				})
				.then(function (body) {
					return { ok: response.ok, status: response.status, body };
				});
		});
	};

	// R-33: a dismissal is reversible, so it is answered with an inline Undo, not a
	// confirm. The row's Send / Dismiss buttons are set aside here (keyed by row)
	// while the Undo stands in their place, and put back when it is used.
	const dismissedActions = new WeakMap();

	/**
	 * Build the Undo button that replaces a dismissed row's actions. Its visible
	 * text is "Undo"; the screen-reader suffix names the student so the accessible
	 * name still starts with the visible label.
	 *
	 * @param {HTMLElement} row The dismissed row.
	 * @return {HTMLButtonElement} The Undo button.
	 */
	const buildUndoButton = function (row) {
		const undoButton = document.createElement('button');
		undoButton.type = 'button';
		undoButton.className = 'button-link dcc-pending-undo';
		undoButton.append(document.createTextNode(i18n.undo || ''));

		if (i18n.undoFor) {
			const name = row.querySelector('.dcc-pending-name')?.textContent.trim() || '';
			const suffix = document.createElement('span');
			suffix.className = 'screen-reader-text';
			suffix.textContent = ' ' + i18n.undoFor.split('%s').join(name);
			undoButton.append(suffix);
		}

		return undoButton;
	};

	// Delegated: rows are re-rendered on success, so per-button listeners would go stale.
	panel.addEventListener('click', function (event) {
		const button = event.target.closest(
			'.dcc-pending-send, .dcc-pending-dismiss, .dcc-pending-undo'
		);

		// aria-disabled keeps the button focusable while busy; ignore activations.
		if (!button || button.getAttribute('aria-disabled') === 'true') {
			return;
		}

		const row = button.closest('tr');
		const courseId = parseInt(row?.dataset.dccCourse || '0', 10);
		const userId = parseInt(row?.dataset.dccUser || '0', 10);
		const weeks = (row?.dataset.dccWeeks || '')
			.split(',')
			.map(function (w) { return parseInt(w, 10); })
			.filter(function (w) { return Number.isInteger(w) && w > 0; });

		if (!courseId || !userId || weeks.length === 0) {
			return;
		}

		const undo = button.classList.contains('dcc-pending-undo');
		const dismiss = button.classList.contains('dcc-pending-dismiss');
		const status = row.querySelector('.dcc-pending-status');
		const buttons = row.querySelectorAll('button');

		// Controls sit before the status message, in the actions cell.
		const place = function (...nodes) {
			if (status) {
				status.before(...nodes);
			} else {
				row.querySelector('.dcc-pending-actions')?.append(...nodes);
			}
		};

		setBusy(buttons, true);

		/**
		 * Show a message in the row and speak it through the announcer.
		 *
		 * @param {string} message    Visible and spoken text.
		 * @param {string} politeness 'polite' or 'assertive'.
		 */
		const report = function (message, politeness) {
			if (status) {
				status.textContent = message;
			}
			announce(message, politeness);
		};

		report(i18n.working || '', 'polite');

		/**
		 * Settle the row once the outcome is known.
		 *
		 * @param {{sent: number, failed: number}|null} totals Send totals, or null for a dismissal.
		 * @param {*}                                   counts The response's live counts, applied once the row is settled.
		 */
		const settle = function (totals, counts) {
			// The server's count is true whatever this row's outcome, so show it first.
			applyCounts(counts);

			// A send that delivered nothing (already received, ineligible, or the
			// mail failed) must not read as success: say so and keep the buttons.
			if (totals && !(totals.sent > 0)) {
				if (totals.failed > 0) {
					report(i18n.sendFailed || '', 'assertive');
				} else {
					report(i18n.nothingSent || '', 'polite');
				}
				setBusy(buttons, false);
				return;
			}

			// Report the outcome in place; the row no longer needs action.
			report(totals ? (i18n.sent || '') : (i18n.dismissed || ''), 'polite');

			// The pressed button is about to be removed. If it holds focus, hand
			// focus on first so it never falls to <body>.
			const hadFocus = row.contains(row.ownerDocument.activeElement);
			const actions = Array.from(row.querySelectorAll('.dcc-pending-actions button'));

			actions.forEach(function (b) {
				b.remove();
			});

			if (!totals) {
				// R-33: offer the way back, and focus it: it is where the operator's
				// attention just was, and the likeliest next action.
				const undoButton = buildUndoButton(row);
				dismissedActions.set(row, actions);
				place(undoButton, ' ');

				if (hadFocus) {
					undoButton.focus();
				}
				return;
			}

			const successor = hadFocus ? findFocusSuccessor(panel, row) : null;

			if (successor) {
				successor.focus();
			}
		};

		// R-33: the Undo succeeded; the row is pending again with its own buttons.
		const restored = function (counts) {
			applyCounts(counts);
			const hadFocus = row.contains(row.ownerDocument.activeElement);
			const actions = dismissedActions.get(row) || [];

			dismissedActions.delete(row);
			button.remove();
			actions.forEach(function (b) {
				place(b, ' ');
			});
			setBusy(actions, false);
			report(i18n.restored || '', 'polite');

			if (hadFocus && actions[0]) {
				actions[0].focus();
			}
		};

		// Surface the failure rather than leaving a silently dead control.
		const fail = function (message) {
			report(message || i18n.networkError || '', 'assertive');
			setBusy(buttons, false);
		};

		// A queued send that failed may have mailed part of the selection: say it
		// stopped and, from the job's totals, how many were sent, never "try again".
		const jobFailed = function (job) {
			applyCounts(job.counts);
			const total = toCount(job.total);
			fail(
				total > 0 && i18n.sendStopped
					? fillCounts(i18n.sendStopped, toCount(job.students_sent), total)
					: i18n.sendStoppedUnknown
			);
		};

		// PERF-16: the send is a queued job (202 + job_id). Watch it with a
		// setTimeout chain — every 2 s, every 5 s after 30 s — as the workspace
		// banner does, until it is done or failed. Three failed polls in a row,
		// or a lost job (404), stop watching it: its outcome is then unknown, so
		// the row says to check before resending. Nothing is announced per poll:
		// the row already says it is working.
		const watchJob = function (jobId) {
			const startedAt = Date.now();
			let errors = 0;
			const next = function () {
				const elapsed = Date.now() - startedAt;
				// Not an error and no resend prompt: the job carries on server-side.
				if (elapsed >= POLL_CEILING_MS) {
					report(i18n.stillRunning || '', 'polite');
					setBusy(buttons, false);
					return;
				}
				const delay = elapsed >= POLL_BACKOFF_AFTER_MS ? POLL_SLOW_MS : POLL_FAST_MS;
				setTimeout(poll, delay);
			};
			const failedPoll = function (httpStatus) {
				errors += 1;
				if (404 === httpStatus || errors >= MAX_POLL_ERRORS) {
					fail(i18n.sendLost);
				} else {
					next();
				}
			};
			function poll() {
				requestJSON(`${d.restRoot}pending-catchups/${courseId}/jobs/${jobId}${scopeQuery}`, { method: 'GET' })
					.then(function (res) {
						const job = res.body;
						// Every later poll would be refused too, and the send goes on without this page.
						if (isExpiredRestNonce(job)) {
							fail(i18n.sendExpired);
							return;
						}
						if (!res.ok || !isRecord(job) || job.job_id !== jobId || 'string' !== typeof job.status) {
							failedPoll(res.status);
							return;
						}
						errors = 0;
						if ('done' === job.status) {
							settle({ sent: toCount(job.students_sent), failed: toCount(job.students_failed) }, job.counts);
						} else if ('failed' === job.status) {
							jobFailed(job);
						} else {
							next();
						}
					})
					.catch(function () {
						failedPoll(0);
					});
			}
			next();
		};

		// Body shape is PendingCatchupRestController::parse_selection() —
		// { students: [ { user_id, weeks[] } ] }. Read from the controller, not guessed.
		let route = 'send';
		if (undo) {
			route = 'restore';
		} else if (dismiss) {
			route = 'dismiss';
		}
		// Only dismiss and restore answer with live counts; the send's counts arrive with its job.
		const query = 'send' === route ? '' : scopeQuery;
		requestJSON(`${d.restRoot}pending-catchups/${courseId}/${route}${query}`, {
			method: 'POST',
			body: JSON.stringify({ students: [{ user_id: userId, weeks }] }),
		})
			.then(function (res) {
				const expired = expiredMessage(res.body, d);
				if (expired) {
					fail(expired);
					return;
				}
				if (undo) {
					if (res.ok && isRecord(res.body) && dismissedActions.has(row)) {
						restored(res.body.counts);
					} else {
						fail();
					}
					return;
				}
				if (dismiss) {
					if (res.ok && isRecord(res.body)) {
						settle(null, res.body.counts);
					} else {
						fail();
					}
					return;
				}
				// 409: another request is setting up this course's send right now —
				// not an error. Say so (nothing is being watched, so never
				// "Working…") and let the operator retry.
				if (409 === res.status) {
					report(i18n.alreadyStarting || '', 'polite');
					setBusy(buttons, false);
					return;
				}
				if (!res.ok || !isRecord(res.body) || !isJobId(res.body.job_id)) {
					fail();
					return;
				}
				watchJob(res.body.job_id);
			})
			.catch(function () {
				fail();
			});
	});
}

/**
 * The session flags panel (1.1.0, S2): Move to the session's week, Keep the prompt's week, or
 * Unlink. Each posts to the administrator-only session-link routes; the result is announced and
 * the row's buttons are removed once the prompt has left the list.
 */
function initSessionFlagActions() {
	const panel = document.getElementById('dcc-session-flags');
	if (!panel) {
		return;
	}
	const d = readModuleData('dhcc-cross-course-dashboard');
	const i18n = d.sessionFlags || {};
	if (!d.restRoot || !d.restNonce) {
		return;
	}
	ensureLiveRegions();
	panel.querySelectorAll('.dcc-session-flags__actions').forEach(function (p) {
		p.hidden = false;
	});

	panel.addEventListener('click', function (event) {
		const button = event.target.closest('[data-dcc-session-flag]');
		if (!button || button.getAttribute('aria-disabled') === 'true') {
			return;
		}
		const item = button.closest('[data-dcc-prompt-id]');
		const promptId = parseInt(item?.dataset.dccPromptId || '', 10);
		const choice = button.dataset.dccSessionFlag;
		if (
			!item ||
			!Number.isInteger(promptId) ||
			promptId < 1 ||
			!['follow', 'keep', 'unlink'].includes(choice)
		) {
			return;
		}
		const buttons = Array.from(
			item.querySelectorAll('[data-dcc-session-flag]')
		);
		const status = item.querySelector('.dcc-session-flags__status');
		const report = function (message, politeness) {
			if (status) {
				status.textContent = message;
			}
			announce(message, politeness);
		};
		const base = d.restRoot + 'prompts/' + promptId + '/session-link';
		// D-26/D-31: Move can also send it again in the session's later week.
		const resendBox = item.querySelector('[data-dcc-session-resend]');
		const resend = choice === 'follow' && !!resendBox && resendBox.checked;

		setBusy(buttons, true);
		if (resendBox) {
			resendBox.disabled = true;
		}
		report(i18n.working || '', 'polite');
		fetch(choice === 'unlink' ? base : base + '/' + choice, {
			method: choice === 'unlink' ? 'DELETE' : 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': d.restNonce,
			},
			body: choice === 'follow' ? JSON.stringify({ resend }) : undefined,
		})
			.then(function (response) {
				return response
					.json()
					.catch(function () {
						return null;
					})
					.then(function (body) {
						return { ok: response.ok, body };
					});
			})
			.then(function (res) {
				const message =
					expiredMessage(res.body, d) ||
					(res.body && typeof res.body.message === 'string'
						? res.body.message
						: '');
				if (!res.ok) {
					setBusy(buttons, false);
					if (resendBox) {
						resendBox.disabled = false;
					}
					report(message || i18n.error || '', 'assertive');
					return;
				}
				buttons.forEach(function (b) {
					b.remove();
				});
				resendBox?.closest('.dcc-resend-choice')?.remove();
				report(
					choice === 'unlink' ? i18n.unlinked || '' : message,
					'polite'
				);
				panel.focus();
			})
			.catch(function () {
				setBusy(buttons, false);
				if (resendBox) {
					resendBox.disabled = false;
				}
				report(i18n.networkError || '', 'assertive');
			});
	});
}

/**
 * Send now / Dismiss for prompts moved into a week already sent (1.1.0, D-35s). The routes are
 * SendNowRestController's, administrator-only; their permission_callback is the enforcement point.
 * The buttons are rendered hidden and shown here, so without the script (or the REST credentials)
 * no inert control is left on the page.
 */
function initSendNowActions() {
	const panel = document.getElementById('dcc-send-now');
	if (!panel) {
		return;
	}
	const d = readModuleData('dhcc-cross-course-dashboard');
	const i18n = d.sendNow || {};
	if (!d.restRoot || !d.restNonce) {
		return;
	}
	ensureLiveRegions();
	panel.querySelectorAll('.dcc-send-now__actions').forEach(function (p) {
		p.hidden = false;
	});

	panel.addEventListener('click', function (event) {
		const button = event.target.closest('[data-dcc-send-now]');
		if (!button || button.getAttribute('aria-disabled') === 'true') {
			return;
		}
		const item = button.closest('[data-dcc-prompt-id]');
		const promptId = parseInt(item?.dataset.dccPromptId || '', 10);
		if (!item || !Number.isInteger(promptId) || promptId < 1) {
			return;
		}
		const action = button.dataset.dccSendNow;
		const buttons = Array.from(item.querySelectorAll('[data-dcc-send-now]'));
		const status = item.querySelector('.dcc-send-now__status');
		const report = function (message, politeness) {
			if (status) {
				status.textContent = message;
			}
			announce(message, politeness);
		};

		setBusy(buttons, true);
		report(i18n.working || '', 'polite');
		fetch(d.restRoot + 'send-now/' + promptId, {
			method: action === 'send' ? 'POST' : 'DELETE',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': d.restNonce,
			},
		})
			.then(function (response) {
				return response
					.json()
					.catch(function () {
						return null;
					})
					.then(function (body) {
						return { ok: response.ok, body };
					});
			})
			.then(function (res) {
				const message =
					expiredMessage(res.body, d) ||
					(res.body && typeof res.body.message === 'string'
						? res.body.message
						: '');
				if (!res.ok) {
					setBusy(buttons, false);
					report(message || i18n.error || '', 'assertive');
					return;
				}
				// Done: the item has left the list. Keep the outcome on screen, drop the
				// buttons, and move focus to the panel so it is not lost with them.
				buttons.forEach(function (b) {
					b.remove();
				});
				report(
					action === 'send' ? message : i18n.dismissed || '',
					'polite'
				);
				panel.focus();
			})
			.catch(function () {
				setBusy(buttons, false);
				report(i18n.networkError || '', 'assertive');
			});
	});
}

/** Wire up the dashboard controls. */
function init() {
	initFilter();
	initCatchupActions();
	initSendNowActions();
	initSessionFlagActions();
}

// Deferred modules normally run before DOMContentLoaded, but a late or dynamic
// load would miss that event entirely — so check the state rather than assume.
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
