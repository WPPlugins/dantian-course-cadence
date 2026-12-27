/**
 * Test All Courses Email Module
 *
 * Manages the multi-course test email functionality in admin settings.
 * Sends test emails for all courses a student is enrolled in.
 *
 * @module modules/test-all
 */

import {
	byId,
	on,
	setDisabled,
	announce,
	ensureLiveRegions,
} from '../utils/dom.js';
import { createAjaxClient } from '../utils/api.js';
import { settingsConfig } from '../core/config.js';
import {
	readValue,
	getIdleLabel,
	fillSelect,
	isBusy,
	clearNotice,
	showNotice,
	runSend,
} from './test-email-shared.js';

const { __, _n, sprintf } = window.wp.i18n;

/**
 * Messages the request layer shows for an expired session and an unreachable
 * server, instead of its generic fallback.
 *
 * @return {{sessionExpiredMessage: string, networkMessage: string}} Translated messages
 */
const ajaxMessages = () => ({
	sessionExpiredMessage: __(
		'Your session has expired. Reload the page and try again.',
		'dantian-course-cadence'
	),
	networkMessage: __(
		'Could not reach the server. Check your connection and try again.',
		'dantian-course-cadence'
	),
});

/**
 * Initialize multi-course test email functionality
 */
export const initTestAll = () => {
	const studentSelect = byId('dcc-test-all-student');
	const sendButton = byId('dcc-send-all-test');

	if (!studentSelect || !sendButton) {
		return;
	}

	// Setup AJAX client
	const ajaxUrl = settingsConfig.get('ajaxUrl');
	const nonce = settingsConfig.get('nonce');

	if (!ajaxUrl || !nonce) {
		return;
	}

	// The idle button label is rendered by the template (data-label), so it
	// never hard-codes a noun that the active provider names differently.
	const idleLabel = getIdleLabel(sendButton);

	const dateInput = byId('dcc-test-all-date');
	const messageDiv = byId('dcc-all-test-message');
	const spinner = byId('dcc-students-spinner');

	const ajaxClient = createAjaxClient({
		ajaxUrl,
		nonce,
		...ajaxMessages(),
	});

	// Persistent live regions must exist before the first announcement.
	ensureLiveRegions();

	// The in-flight or settled load. Focus and click both ask for students; they
	// share one request, and a failure clears it so the next attempt retries.
	let loadPromise = null;

	/**
	 * Fetch the students and fill the select.
	 *
	 * @return {Promise<boolean>} True when the request succeeded (even with no students)
	 */
	const fetchStudents = async () => {
		let succeeded = false;

		// Show loading option in dropdown for sighted users
		const loadingOpt = fillSelect(
			studentSelect,
			[],
			__('Loading students…', 'dantian-course-cadence')
		);
		loadingOpt.disabled = true;

		if (spinner) {
			spinner.style.display = 'inline-block';
			spinner.classList.add('is-active');
		}

		announce(__('Loading students…', 'dantian-course-cadence'));
		clearNotice(messageDiv);

		try {
			const response = await ajaxClient.post('dhcc_get_students', {
				security: nonce,
			});
			const students = Array.isArray(response?.students)
				? response.students
				: [];

			if (students.length > 0) {
				fillSelect(
					studentSelect,
					students.map((student) => {
						const name = student.display_name || '';
						const email = student.user_email || '';
						return {
							value: String(student.ID || ''),
							label: email ? `${name} (${email})` : name,
						};
					}),
					__('Select a student', 'dantian-course-cadence')
				);
				announce(
					sprintf(
						/* translators: %d: number of students loaded */
						_n(
							'%d student loaded.',
							'%d students loaded.',
							students.length,
							'dantian-course-cadence'
						),
						students.length
					)
				);
			} else {
				// A visible empty state, not only text for screen readers.
				const emptyText = __(
					'No enrolled students are subscribed to guidance emails.',
					'dantian-course-cadence'
				);
				fillSelect(studentSelect, [], emptyText);
				showNotice(messageDiv, 'warning', emptyText);
			}
			succeeded = true;
		} catch {
			// Leave a visible failed state: focusing or clicking the select loads again.
			fillSelect(
				studentSelect,
				[],
				__(
					'Could not load students — select to retry',
					'dantian-course-cadence'
				)
			);
			showNotice(
				messageDiv,
				'error',
				__(
					'Failed to load students. Please try again.',
					'dantian-course-cadence'
				)
			);
		} finally {
			if (spinner) {
				spinner.classList.remove('is-active');
				spinner.style.display = 'none';
			}
		}

		return succeeded;
	};

	/**
	 * Load the students once per open: concurrent callers share one request.
	 *
	 * @return {Promise<boolean>} Resolves when the shared load settles
	 */
	const loadStudents = () => {
		if (!loadPromise) {
			loadPromise = fetchStudents().then((succeeded) => {
				if (!succeeded) {
					loadPromise = null;
				}
				return succeeded;
			});
		}
		return loadPromise;
	};

	/**
	 * Send multi-course test email
	 */
	const sendTestEmail = () => {
		const studentId = studentSelect.value;

		if (!studentId) {
			return Promise.resolve();
		}

		return runSend({
			button: sendButton,
			notice: messageDiv,
			idleLabel,
			isReady: () => studentSelect.value !== '',
			send: () =>
				ajaxClient.post('dhcc_test_all_courses', {
					user_id: studentId,
					test_date: readValue(dateInput),
					security: nonce,
				}),
		});
	};

	// Event listeners
	on(studentSelect, 'change', () => {
		const hasStudent = studentSelect.value !== '';
		setDisabled(sendButton, !hasStudent);
	});

	on(studentSelect, 'focus', () => {
		loadStudents();
	});

	on(studentSelect, 'click', () => {
		loadStudents();
	});

	on(sendButton, 'click', (e) => {
		e.preventDefault();
		if (isBusy(sendButton)) {
			return;
		}
		sendTestEmail();
	});
};
