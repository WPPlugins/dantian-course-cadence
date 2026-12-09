/**
 * Configuration Manager
 *
 * Safely wraps the configuration data islands WordPress prints for Script Modules.
 * Provides type-safe access with fallbacks for missing values.
 *
 * @module core/config
 */

/**
 * Configuration Class
 *
 * Wraps a Script Module data island object with safe access methods
 */
class Config {
	/**
	 * @param {Object} source - Plain data object, sourced from a
	 *                        `script_module_data` JSON island (see
	 *                        readModuleData()). A missing source yields an
	 *                        empty config.
	 */
	constructor(source) {
		this.config = source || {};
	}

	/**
	 * Get configuration value
	 *
	 * @param {string} key          - Configuration key
	 * @param {any}    defaultValue - Default value if key doesn't exist
	 * @return {any} Configuration value or default
	 */
	get(key, defaultValue = null) {
		return this.config[key] !== undefined ? this.config[key] : defaultValue;
	}

	/**
	 * Get nested configuration value using dot notation
	 *
	 * @param {string} path         - Dot-separated path (e.g., 'strings.heading')
	 * @param {any}    defaultValue - Default value if path doesn't exist
	 * @return {any} Configuration value or default
	 */
	getPath(path, defaultValue = null) {
		const keys = path.split('.');
		let value = this.config;

		for (const key of keys) {
			if (value && typeof value === 'object' && key in value) {
				value = value[key];
			} else {
				return defaultValue;
			}
		}

		return value;
	}

	/**
	 * Check if configuration was loaded successfully
	 *
	 * @return {boolean} True if config exists
	 */
	isLoaded() {
		return Object.keys(this.config).length > 0;
	}
}

/**
 * Read a WordPress Script Module data island.
 *
 * WordPress 6.7+ prints `<script type="application/json"
 * id="wp-script-module-data-{id}">…</script>` for any registered module whose
 * `script_module_data_{id}` PHP filter returns data. This parses that island by
 * module id, returning an empty object when absent or malformed so callers
 * degrade gracefully.
 *
 * @param {string} moduleId - Registered Script Module id (e.g. 'dhcc-config').
 * @return {Object} Parsed data object, or {} if unavailable.
 */
export const readModuleData = (moduleId) => {
	if (typeof document === 'undefined') {
		return {};
	}
	const el = document.getElementById(`wp-script-module-data-${moduleId}`);
	if (!el || !el.textContent) {
		return {};
	}
	try {
		return JSON.parse(el.textContent) || {};
	} catch (e) {
		return {};
	}
};

/**
 * Admin configuration (from the `dhcc-admin-app` Script Module data island)
 */
export const adminConfig = new Config(readModuleData('dhcc-admin-app'));

/**
 * Frontend configuration (from the `dhcc-config` Script Module data island)
 */
export const frontendConfig = new Config(readModuleData('dhcc-config'));

/**
 * Settings configuration (from the `dhcc-settings` Script Module data island)
 */
export const settingsConfig = new Config(readModuleData('dhcc-settings'));

/**
 * Get the admin-ajax URL from the data island.
 *
 * There is deliberately no hard-coded fallback: a site with a relocated admin
 * (or a subdirectory install) would send the request to the wrong place. The
 * island always carries `ajaxUrl`; callers must handle `null` (island missing).
 *
 * @param {Config} config - Config instance
 * @return {string|null} AJAX URL, or null when the island does not provide one
 */
export const getAjaxUrl = (config) => {
	return config.get('ajaxUrl', null);
};
