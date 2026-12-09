/**
 * Settings Entry Point
 *
 * Initializes test email functionality for plugin settings page.
 * Replaces the original settings.js jQuery-based implementation.
 *
 * @module settings
 */

import { initTestSingle } from './modules/test-single.js';
import { initTestAll } from './modules/test-all.js';

/**
 * Initialize all settings modules
 */
const initSettings = () => {
	initTestSingle();
	initTestAll();
};

// Initialize immediately (settings page loads in admin)
initSettings();
