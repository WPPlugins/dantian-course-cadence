/**
 * View Mode Toggle Module
 *
 * Manages the student/trainer view mode preference.
 * Saves user preference via AJAX for persistence across sessions.
 *
 * @module modules/view-mode
 */

import { queryAll, on } from 'dhcc-dom';
import { createAjaxClient } from 'dhcc-api';
import { frontendConfig } from 'dhcc-config';

/**
 * Initialize view mode toggle functionality
 *
 * Sets up event listeners for view mode toggle buttons and
 * saves preference via AJAX (optional - for remembering preference).
 */
export const initViewModeToggle = () => {
	const toggleButtons = queryAll('.dcc-view-toggle-btn');

	// Check if AJAX is available
	const ajaxUrl = frontendConfig.get('ajaxUrl');
	const nonce = frontendConfig.get('nonce');

	toggleButtons.forEach((button) => {
		on(button, 'click', async () => {
			const mode = button.dataset.mode;

			if (!mode) {
				return;
			}

			// Save preference via AJAX if configured
			if (ajaxUrl && nonce) {
				try {
					const ajaxClient = createAjaxClient({
						ajaxUrl,
						nonce,
					});

					// keepalive lets the request outlive the navigation the
					// toggle link triggers on this same click.
					await ajaxClient.post(
						'dhcc_save_view_mode',
						{
							mode,
							course_id: button.dataset.courseId || '',
						},
						{ keepalive: true }
					);
				} catch {
					// Non-critical error - view mode still works without persistence
				}
			}
		});
	});
};
