/**
 * i18n bootstrap — intentionally empty.
 *
 * This file exists only to provide a *classic* script handle (`dhcc-i18n`) that
 * `wp_set_script_translations()` can attach JED locale data to. Script Modules
 * cannot receive `wp_set_script_translations()`, but the admin React components
 * call `wp.i18n.__()` at render time against the shared `window.wp.i18n` global.
 * Loading this classic, non-deferred handle (with a `wp-i18n` dependency) makes
 * WordPress print the `wp.i18n.setLocaleData()` call before the deferred admin
 * modules render, preserving translatability of the in-component strings.
 *
 * No runtime code is required here — the translation data is injected by
 * WordPress as an inline script attached to this handle.
 */
