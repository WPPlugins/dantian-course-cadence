/**
 * Test Single Course Email Module
 *
 * Manages the single course test email functionality in admin settings.
 * Loads course students dynamically and sends test emails.
 *
 * @module modules/test-single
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
 * Initialize single course test email functionality
 */
export const initTestSingle = () => {
	const courseSelect = byId('dcc-test-course');
	const studentSelect = byId('dcc-test-student');
	const sendButton = byId('dcc-send-single-test');

	if (!courseSelect || !studentSelect || !sendButton) {
		return;
	}

	// Setup AJAX client
	const ajaxUrl = settingsConfig.get('ajaxUrl');

	if (!ajaxUrl) {
		return;
	}

	const nonce = settingsConfig.get('nonce');
	const testEmailNonce = settingsConfig.get('testEmailNonce');
	const dateInput = byId('dcc-test-date');
	const audienceSelect = byId('dcc-test-audience');
	const messageDiv = byId('dcc-single-test-message');
	const studentRow = byId('dcc-student-row');
	const dateRow = byId('dcc-date-row');
	const audienceRow = byId('dcc-audience-row');

	// The idle button label is rendered by the template (data-label), so it
	// never hard-codes a noun that the active provider names differently.
	const idleLabel = getIdleLabel(sendButton);

	const ajaxClient = createAjaxClient({
		ajaxUrl,
		nonce,
		...ajaxMessages(),
	});
	let latestRequest = 0;

	// Persistent live regions must exist before the first announcement.
	ensureLiveRegions();

	/**
	 * Show a single placeholder option (empty state / loading / error), block
	 * sending and announce the state, since the select text alone is silent.
	 * @param {string} text
	 * @param {string} politeness 'polite' (default) or 'assertive' for errors
	 */
	const showPlaceholder = (text, politeness = 'polite') => {
		fillSelect(studentSelect, [], text);
		setDisabled(sendButton, true);
		announce(text, politeness);
	};

	/**
	 * Announce how many recipients the loaded list offers.
	 * @param {number} count
	 */
	const announceLoaded = (count) => {
		announce(
			sprintf(
				/* translators: %d: number of recipients available to choose */
				_n(
					'%d recipient available.',
					'%d recipients available.',
					count,
					'dantian-course-cadence'
				),
				count
			)
		);
	};

	/**
	 * Load the recipients for the selected course and email type.
	 * Student: the course's enrolled students. Trainer: "Send to me" (default) + the course's trainers.
	 * @param {number} courseId
	 */
	const loadRecipients = async (courseId) => {
		if (!courseId) {
			// Invalidate any recipient load still in flight for the previous course.
			latestRequest++;
			[studentRow, dateRow, audienceRow].forEach((row) => {
				if (row) {
					row.style.display = 'none';
				}
			});
			setDisabled(sendButton, true);
			return;
		}

		const audience = readValue(audienceSelect, 'student');
		const isTrainer = audience === 'trainer';
		const adminId = audienceSelect?.dataset.adminId || '';
		const adminLabel =
			audienceSelect?.dataset.adminLabel ||
			__('Send to me (admin)', 'dantian-course-cadence');

		// Email Type and date are available as soon as a course is chosen.
		[audienceRow, dateRow, studentRow].forEach((row) => {
			if (row) {
				row.style.display = '';
			}
		});
		showPlaceholder(
			__('Loading recipients…', 'dantian-course-cadence')
		);

		const requestId = ++latestRequest;

		try {
			const recipients = await ajaxClient.post('dhcc_get_course_students', {
				course_id: courseId,
				audience,
				_ajax_nonce: nonce,
			});

			if (requestId !== latestRequest) {
				return;
			}

			// PHP only returns id/name (security fix HIGH-008 omits email)
			const people = Array.isArray(recipients) ? recipients : [];
			// An admin who is also enrolled is offered once, as "Send to me".
			const others = people.filter(
				(person) => String(person.id) !== adminId
			);
			const toItem = (person) => ({
				value: String(person.id),
				label: person.name,
			});

			if (isTrainer) {
				// "Send to me" is the default: this is a test tool.
				fillSelect(studentSelect, [
					{ value: adminId, label: adminLabel },
					...others.map(toItem),
				]);
				studentSelect.value = adminId;
				setDisabled(sendButton, !adminId);
				announceLoaded(studentSelect.options.length);
			} else if (people.length > 0) {
				// "Send to me" is offered after the students, never as the default:
				// the preview is rendered at course level, not for a chosen student.
				const items = [
					...others.map(toItem),
					...(adminId ? [{ value: adminId, label: adminLabel }] : []),
				];
				fillSelect(
					studentSelect,
					items,
					__('Select a student', 'dantian-course-cadence')
				);
				setDisabled(sendButton, true);
				announceLoaded(items.length);
			} else {
				showPlaceholder(
					__(
						'No enrolled students are subscribed to guidance emails.',
						'dantian-course-cadence'
					)
				);
			}
		} catch {
			if (requestId !== latestRequest) {
				return;
			}
			showPlaceholder(
				__('The recipients could not be loaded. Reload the page and try again.', 'dantian-course-cadence'),
				'assertive'
			);
		}
	};

	/**
	 * Send test email
	 */
	const sendTestEmail = () => {
		const courseId = courseSelect.value;
		const studentId = studentSelect.value;

		if (!courseId || !studentId) {
			return Promise.resolve();
		}

		return runSend({
			button: sendButton,
			notice: messageDiv,
			idleLabel,
			isReady: () => studentSelect.value !== '',
			send: () =>
				createAjaxClient({
					ajaxUrl,
					nonce: testEmailNonce,
					...ajaxMessages(),
				}).post('dhcc_send_test_email', {
					course_id: courseId,
					user_id: studentId,
					test_date: readValue(dateInput),
					audience: readValue(audienceSelect, 'student'),
					security: testEmailNonce,
				}),
		});
	};

	// Event listeners
	on(courseSelect, 'change', () => {
		loadRecipients(courseSelect.value);
	});

	if (audienceSelect) {
		on(audienceSelect, 'change', () => {
			loadRecipients(courseSelect.value);
		});
	}

	on(studentSelect, 'change', () => {
		const hasStudent = studentSelect.value !== '';
		setDisabled(sendButton, !hasStudent);
	});

	on(sendButton, 'click', (e) => {
		e.preventDefault();
		if (isBusy(sendButton)) {
			return;
		}
		sendTestEmail();
	});
};
