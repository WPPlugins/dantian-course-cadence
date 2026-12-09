/**
 * Frontend Entry Point — email preferences shortcode ([dhcc_email_prefs]).
 *
 * PERF-2026-04: split from frontend-new.js so the preferences page loads only
 * the email-prefs module instead of the full guidance-display module set.
 *
 * @module frontend-email-prefs
 */

import { initEmailPrefs } from 'dhcc-email-prefs';

const initEmailPrefsPage = () => {
	initEmailPrefs();
};

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', initEmailPrefsPage);
} else {
	initEmailPrefsPage();
}
