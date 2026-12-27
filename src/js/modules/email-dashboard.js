/**
 * Email Dashboard admin page — dispatch trigger + manual catch-up modal.
 * Dispatch data comes from button data attributes; catch-up data comes from
 * the `dhcc-email-dashboard` Script Module data island.
 */
import { readModuleData } from '../core/config.js';
import { openDialog } from 'dhcc-modal-manager';
import { announce, ensureLiveRegions } from 'dhcc-dom';
import { createLatestGate, createAjaxClient, SESSION_EXPIRED_CODE } from 'dhcc-api';

(function () {
	'use strict';

	/**
	 * The admin-ajax client for this page. Its messages come from the translated
	 * PHP island, so an expired session and an unreachable server each get their
	 * own sentence instead of one generic failure.
	 *
	 * @param {string} ajaxUrl - admin-ajax.php URL
	 * @param {Object} i18n    - The island's translated strings
	 * @return {Object} AjaxClient
	 */
	function makeClient(ajaxUrl, i18n) {
		return createAjaxClient({
			ajaxUrl,
			genericMessage: i18n.networkError,
			sessionExpiredMessage: i18n.sessionExpired,
			networkMessage: i18n.unreachable,
		});
	}

	/**
	 * The text to show for a failed request. An expired session, an unreachable
	 * server and a message the server wrote say what happened; anything else gets
	 * the caller's own sentence.
	 *
	 * @param {Error}  error    - Error thrown by the client
	 * @param {string} fallback - Text for any other failure
	 * @return {string} Message to show
	 */
	function failureMessage(error, fallback) {
		if (
			error &&
			(SESSION_EXPIRED_CODE === error.code || 'network' === error.code)
		) {
			return error.message;
		}
		if (error && error.data && 'string' === typeof error.data.message && error.data.message) {
			return error.data.message;
		}
		return fallback;
	}

	function init() {
		// Persistent live regions must exist before the first announcement.
		ensureLiveRegions();
		initDispatchTrigger();
		initSessionPlanSend();
		initCatchupModal();
	}

	// Deferred modules normally run before DOMContentLoaded, but a late or dynamic
	// load would miss that event entirely, so check the state rather than assume.
	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	function initDispatchTrigger() {
		const btn = document.getElementById('dcc-trigger-dispatch');

		if (!btn) {
			return;
		}

		// NR1/2E-309: the trigger button used to fire a real bulk send with no
		// confirmation — an accidental click sent the whole cohort's weekly
		// guidance early. 2E-003: the confirmation text is rendered by the server
		// (EmailDashboardPage::dispatch_confirm_html) so it names the classes and
		// weeks a run now would send; this script only opens the dialog. The result
		// messages come from the translated PHP i18n island. If the island or the
		// confirmation body is missing there is nothing safe to confirm with, so the
		// trigger is disabled rather than falling back to English text or an
		// unconfirmed send.
		const d = readModuleData('dhcc-email-dashboard');
		const i18n = d && d.i18n;
		const confirmTextEl = document.getElementById(
			'dcc-dispatch-confirm-text'
		);

		if (!i18n || !confirmTextEl || !confirmTextEl.textContent.trim()) {
			btn.disabled = true;
			return;
		}

		const spinner = document.getElementById('dcc-dispatch-spinner');
		const result = document.getElementById('dcc-dispatch-result');
		const confirmBox = document.getElementById('dcc-dispatch-confirm');
		const confirmYesBtn = document.getElementById(
			'dcc-dispatch-confirm-yes'
		);
		const confirmCancelBtn = document.getElementById(
			'dcc-dispatch-confirm-cancel'
		);
		// Focus successor once a send starts: the trigger is disabled while it runs, and a
		// disabled control cannot hold focus. The section heading carries tabindex="-1".
		const dispatchHeading = document.getElementById('dcc-dispatch-heading');

		// The confirmation is a native modal <dialog>: the browser supplies inertness,
		// Escape and focus containment; openDialog() adds deterministic focus.
		let confirmHandle = null;
		let sendConfirmed = false;

		function hideConfirm() {
			if (confirmHandle) {
				confirmHandle.close();
			}
		}

		function showConfirm() {
			if (!confirmBox || !confirmYesBtn || confirmHandle) {
				// No confirmation surface available — do not fall back to an
				// unconfirmed send; bail out safely instead.
				return;
			}
			// R3-14: an alert dialog guarding a destructive action opens on the SAFE choice. Focus on
			// "Yes, send now" meant one Enter/Space after the trigger click mailed the whole cohort.
			// Backdrop clicks do not dismiss it: the choice is made on a button.
			confirmHandle = openDialog(confirmBox, {
				initialFocus: confirmCancelBtn || confirmYesBtn,
				returnFocus: () =>
					sendConfirmed && dispatchHeading ? dispatchHeading : btn,
				dismissOnBackdrop: false,
				onClose() {
					confirmHandle = null;
					sendConfirmed = false;
				},
			});
		}

		// UXR-F3: the AJAX response now carries real post-dispatch totals; push
		// them into the health-strip cards in place instead of leaving the
		// pre-trigger numbers on screen after a successful dispatch.
		function updateKpi(id, value) {
			const el = document.getElementById(id);
			if (!el || typeof value !== 'number') {
				return;
			}
			el.textContent = value.toLocaleString();
		}

		function refreshKpis(stats) {
			if (!stats) {
				return;
			}
			updateKpi('dcc-kpi-total', stats.total);
			updateKpi('dcc-kpi-delivered', stats.sent);
			const failedEl = document.getElementById('dcc-kpi-failed');
			if (failedEl && typeof stats.failed === 'number') {
				failedEl.textContent = stats.failed.toLocaleString();
				// Same modifier EmailDashboardPage::render_card() renders on the card.
				const card = failedEl.closest('.dcc-kpi-card');
				if (card) {
					card.classList.toggle('dcc-kpi-card--error', stats.failed > 0);
					card.classList.toggle('dcc-kpi-card--neutral', stats.failed <= 0);
				}
			}
		}

		function runDispatch() {
			btn.disabled = true;
			spinner.style.visibility = 'visible';
			result.style.display = 'none';
			result.textContent = '';

			makeClient(btn.dataset.ajaxurl, i18n)
				.post('dhcc_trigger_dispatch', {
					_ajax_nonce: btn.dataset.nonce,
				})
				.then(function (data) {
					spinner.style.visibility = 'hidden';
					btn.disabled = false;
					const msg =
						data && data.message
							? data.message
							: i18n.unknownResponse;
					result.textContent = msg;
					result.className = 'notice notice-success inline';
					result.style.display = '';
					announce(msg, 'polite');
					if (data) {
						refreshKpis(data.stats);
					}
				})
				.catch(function (error) {
					spinner.style.visibility = 'hidden';
					btn.disabled = false;
					// A refusal carries the server's own sentence (such as "a
					// dispatch is already running"); an expired session or an
					// unreachable server carries its own.
					const failMsg = error.message || i18n.networkError;
					result.textContent = failMsg;
					result.className = 'notice notice-error inline';
					result.style.display = '';
					announce(failMsg, 'assertive');
				});
		}

		btn.addEventListener('click', function () {
			showConfirm();
		});

		if (confirmYesBtn) {
			confirmYesBtn.addEventListener('click', function () {
				// Close first (focus lands on the heading), then disable the trigger.
				sendConfirmed = true;
				hideConfirm();
				runDispatch();
			});
		}

		if (confirmCancelBtn) {
			confirmCancelBtn.addEventListener('click', hideConfirm);
		}
	}

	/**
	 * "Send one trainer this week's guidance" (D-13): one POST for the picked
	 * course and trainer. The server's sentence says whether it was sent, was
	 * already held, or why not; it is shown and announced either way.
	 */
	function initSessionPlanSend() {
		const btn = document.getElementById('dcc-send-session-plan');
		const pick = document.getElementById('dcc-session-plan-pick');
		const result = document.getElementById('dcc-session-plan-result');
		const d = readModuleData('dhcc-email-dashboard');
		const i18n = d && d.i18n;
		if (!btn || !pick || !result || !i18n) {
			return;
		}

		function show(msg, ok) {
			result.textContent = msg;
			result.className = ok
				? 'notice notice-success inline'
				: 'notice notice-error inline';
			result.style.display = '';
			announce(msg, ok ? 'polite' : 'assertive');
		}

		btn.addEventListener('click', function () {
			const [courseId, trainerId] = String(pick.value).split(':');
			if (!courseId || !trainerId) {
				return;
			}
			btn.disabled = true;
			btn.setAttribute('aria-busy', 'true');
			result.style.display = 'none';
			makeClient(btn.dataset.ajaxurl, i18n)
				.post('dhcc_send_session_plan', {
					_ajax_nonce: btn.dataset.nonce,
					course_id: courseId,
					trainer_id: trainerId,
				})
				.then(function (data) {
					show(
						data && data.message ? data.message : i18n.unknownResponse,
						true
					);
				})
				.catch(function (error) {
					show(failureMessage(error, i18n.networkError), false);
				})
				.finally(function () {
					btn.disabled = false;
					btn.removeAttribute('aria-busy');
				});
		});
	}

	function initCatchupModal() {
		const d = readModuleData('dhcc-email-dashboard');
		if (!d || !d.ajaxUrl) {
			return;
		}

		const openBtn = document.getElementById('dcc-open-catchup-modal');
		const modal = document.getElementById('dcc-catchup-modal');

		if (!openBtn || !modal) {
			return;
		}

		const closeBtn = document.getElementById('dcc-catchup-modal-close');
		const cancelBtn = document.getElementById('dcc-catchup-cancel');
		const courseSelect = document.getElementById('dcc-catchup-course');
		const studentRow = document.getElementById('dcc-catchup-student-row');
		const studentSelect = document.getElementById('dcc-catchup-student');
		const spinner = document.getElementById('dcc-catchup-spinner');
		const sendBtn = document.getElementById('dcc-send-manual-catchup');
		const msgEl = document.getElementById('dcc-catchup-message');
		const scopeEl = document.getElementById('dcc-catchup-scope');

		// Handle for the open dialog; null while it is closed.
		let dialogHandle = null;
		// One latest-request gate per loader: a response that is no longer the newest
		// (the selection changed while it was in flight) is dropped, and its fetch aborted.
		const scopeGate = createLatestGate();
		const studentGate = createLatestGate();
		const ajax = makeClient(d.ajaxUrl, d.i18n);

		function clearScope() {
			scopeGate.abort();
			if (scopeEl) {
				scopeEl.textContent = '';
				scopeEl.style.display = 'none';
			}
		}

		// `spoken` routes the settled outcome (not the transient "checking" text)
		// to the screen-reader announcer; the visible element is not a live region.
		function showScope(text, spoken) {
			if (scopeEl) {
				scopeEl.textContent = text;
				scopeEl.style.display = '';
			}
			if (spoken) {
				announce(text);
			}
		}

		function formatWeeks(weeks) {
			const nums = weeks.map(String);
			if (typeof Intl !== 'undefined' && Intl.ListFormat) {
				return new Intl.ListFormat(
					document.documentElement.lang || undefined,
					{ style: 'long', type: 'conjunction' }
				).format(nums);
			}
			return nums.join(', ');
		}

		// Preview which weeks the send will deliver; the send button stays disabled until
		// the server confirms the student is eligible.
		function loadScope(courseId, userId) {
			const token = scopeGate.next();
			sendBtn.disabled = true;
			showScope(d.i18n.scopeLoading);

			ajax.post(
				'dhcc_get_manual_catchup_scope',
				{
					course_id: courseId,
					user_id: userId,
					_ajax_nonce: d.catchupNonce,
				},
				{ signal: token.signal }
			)
				.then(function (res) {
					if (!token.isLatest()) {
						return;
					}
					const data = res || {};
					if (data.eligible) {
						// One week listed reads "week 2", several read "weeks 2 and 3".
						const willSend =
							data.weeks.length === 1
								? d.i18n.scopeWillSendOne
								: d.i18n.scopeWillSendMany;
						showScope(
							willSend
								.replace('%1$s', formatWeeks(data.weeks))
								.replace('%2$s', String(data.due_week)),
							true
						);
						sendBtn.disabled = false;
					} else {
						showScope(data.message || d.i18n.scopeError, true);
						sendBtn.disabled = true;
					}
				})
				.catch(function (error) {
					if (!token.isLatest()) {
						return;
					}
					showScope(failureMessage(error, d.i18n.scopeError), true);
					sendBtn.disabled = true;
				});
		}

		function openModal() {
			if (dialogHandle) {
				return;
			}
			// A native modal <dialog>: inertness, Escape and focus containment come from
			// the browser; openDialog() adds initial focus, focus return and the backdrop rule.
			dialogHandle = openDialog(modal, {
				initialFocus: courseSelect,
				returnFocus: () => openBtn,
				onClose() {
					dialogHandle = null;
					resetForm();
				},
			});
		}

		function closeModal() {
			if (dialogHandle) {
				dialogHandle.close();
			}
		}

		function buildDefaultOption() {
			const opt = document.createElement('option');
			opt.value = '';
			opt.textContent = d.i18n.selectStudent;
			return opt;
		}

		function resetStudentSelect() {
			while (studentSelect.firstChild) {
				studentSelect.removeChild(studentSelect.firstChild);
			}
			studentSelect.appendChild(buildDefaultOption());
		}

		function resetForm() {
			courseSelect.value = '';
			studentRow.style.display = 'none';
			resetStudentSelect();
			spinner.style.visibility = 'hidden';
			sendBtn.disabled = true;
			sendBtn.textContent = d.i18n.sendLabel;
			msgEl.style.display = 'none';
			msgEl.textContent = '';
			studentGate.abort();
			clearScope();
		}

		function showMessage(text, isError) {
			msgEl.textContent = text;
			msgEl.className = isError
				? 'notice notice-error inline'
				: 'notice notice-success inline';
			msgEl.style.display = '';
			announce(text, isError ? 'assertive' : 'polite');
		}

		openBtn.addEventListener('click', openModal);
		closeBtn.addEventListener('click', closeModal);
		cancelBtn.addEventListener('click', closeModal);

		courseSelect.addEventListener('change', function () {
			const courseId = this.value;
			sendBtn.disabled = true;
			msgEl.style.display = 'none';
			clearScope();

			if (!courseId) {
				studentGate.abort();
				spinner.style.visibility = 'hidden';
				studentRow.style.display = 'none';
				return;
			}

			studentRow.style.display = '';
			spinner.style.visibility = 'visible';
			resetStudentSelect();

			const token = studentGate.next();
			ajax.post(
				'dhcc_get_course_students',
				{
					course_id: courseId,
					include_opted_out: 1,
					_ajax_nonce: d.studentNonce,
				},
				{ signal: token.signal }
			)
				.then(function (res) {
					// A newer course selection superseded this response.
					if (!token.isLatest()) {
						return;
					}
					spinner.style.visibility = 'hidden';
					resetStudentSelect();
					// A malformed reply is an error, not an empty course.
					if (!Array.isArray(res)) {
						showMessage(d.i18n.loadError, true);
						return;
					}
					if (res.length) {
						res.forEach(function (s) {
							const o = document.createElement('option');
							o.value = s.id;
							// Listed so that choosing them shows why nothing can be sent (R-04).
							o.textContent = s.opted_out
								? d.i18n.optedOutStudent.replace('%s', () => s.name)
								: s.name;
							studentSelect.appendChild(o);
						});
					} else {
						const empty = document.createElement('option');
						empty.disabled = true;
						empty.textContent = d.i18n.noStudents;
						studentSelect.appendChild(empty);
						// The option is hidden until the list is opened, so say it here too.
						showMessage([d.i18n.noStudents, d.i18n.enrolHelp].filter(Boolean).join(' '), false);
						msgEl.className = 'notice notice-warning inline';
					}
				})
				.catch(function (error) {
					if (!token.isLatest()) {
						return;
					}
					spinner.style.visibility = 'hidden';
					showMessage(failureMessage(error, d.i18n.loadError), true);
				});
		});

		studentSelect.addEventListener('change', function () {
			msgEl.style.display = 'none';
			clearScope();
			if (this.value) {
				loadScope(courseSelect.value, this.value);
			} else {
				sendBtn.disabled = true;
			}
		});

		sendBtn.addEventListener('click', function () {
			const courseId = courseSelect.value;
			const userId = studentSelect.value;
			if (!courseId || !userId) {
				return;
			}

			sendBtn.disabled = true;
			sendBtn.textContent = d.i18n.sending;
			msgEl.style.display = 'none';

			ajax.post('dhcc_send_manual_catchup', {
				course_id: courseId,
				user_id: userId,
				_ajax_nonce: d.catchupNonce,
			})
				.then(function (data) {
					sendBtn.disabled = false;
					sendBtn.textContent = d.i18n.sendLabel;
					showMessage(
						data && data.message
							? data.message
							: d.i18n.networkError,
						false
					);
				})
				.catch(function (error) {
					sendBtn.disabled = false;
					sendBtn.textContent = d.i18n.sendLabel;
					showMessage(error.message || d.i18n.networkError, true);
				});
		});
	}
})();
