/**
 * Frontend Entry Point — guidance display shortcodes (student / trainer).
 *
 * PERF-2026-04: the email-preferences module is loaded separately by
 * frontend-email-prefs.js (only on the [dhcc_email_prefs] page), so guidance
 * pages no longer download it.
 *
 * @module frontend
 */

import { initViewModeToggle } from 'dhcc-view-mode';
import { initEditSuggestions } from 'dhcc-edit-suggestions';
import { initGuidanceSearch } from 'dhcc-guidance-search';

/**
 * Run one module init in isolation.
 *
 * A throw is re-raised on a later task, so the next init still runs and the
 * browser still reports the error through its normal uncaught-error channel.
 *
 * @param {Function} init Module init function.
 */
const runInit = (init) => {
	try {
		init();
	} catch (error) {
		setTimeout(() => {
			throw error;
		});
	}
};

/**
 * Initialize the guidance-display frontend modules
 */
const initFrontend = () => {
	[initViewModeToggle, initEditSuggestions, initGuidanceSearch].forEach(runInit);
};

// Initialize when DOM is ready
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', initFrontend);
} else {
	// DOM already loaded
	initFrontend();
}
