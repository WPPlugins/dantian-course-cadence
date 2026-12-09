/**
 * Weekly Overview admin page — select-all filter + prompt preview modal.
 * Data passed via the `dhcc-weekly-overview` Script Module data island.
 */
import { readModuleData } from '../core/config.js';
import { openDialog } from 'dhcc-modal-manager';

(function () {
	'use strict';

	function init() {
		initSelectAll();
		initPromptModal();
	}

	// Deferred modules normally run before DOMContentLoaded, but a late or dynamic
	// load would miss that event entirely, so check the state rather than assume.
	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	function initSelectAll() {
		const all = document.getElementById('dcc-course-select-all');
		if (!all) {
			return;
		}
		const boxes = Array.from(document.querySelectorAll('.dcc-course-cb'));

		// Derive the select-all state from the rows: checked when every row is,
		// indeterminate (mixed) for a partial selection.
		function sync() {
			const checkedCount = boxes.filter(function (b) {
				return b.checked;
			}).length;
			all.checked = boxes.length > 0 && checkedCount === boxes.length;
			all.indeterminate =
				checkedCount > 0 && checkedCount < boxes.length;
		}

		all.addEventListener('change', function () {
			boxes.forEach(function (b) {
				b.checked = all.checked;
			});
			sync();
		});
		boxes.forEach(function (b) {
			b.addEventListener('change', sync);
		});
		sync();
	}

	function initPromptModal() {
		const payload = readModuleData('dhcc-weekly-overview') || {};
		const prompts = payload.prompts || {};
		const labels = payload.labels || {};

		const modal = document.querySelector('.dcc-weekly-prompt-modal');
		const modalTitle = document.getElementById(
			'dcc-weekly-prompt-modal-title'
		);
		const modalContent = document.querySelector(
			'.dcc-weekly-prompt-modal-content'
		);
		const editLink = document.getElementById('dcc-weekly-prompt-edit-link');
		const closeButton = document.getElementById(
			'dcc-weekly-prompt-modal-close'
		);
		const dismissButton = document.getElementById(
			'dcc-weekly-prompt-modal-dismiss'
		);

		if (
			!modal ||
			!modalTitle ||
			!modalContent ||
			!editLink ||
			!closeButton ||
			!dismissButton
		) {
			return;
		}

		// Handle for the open native dialog; null while closed.
		let dialogHandle = null;

		function el(tag, className, text) {
			const node = document.createElement(tag);
			if (className) {
				node.className = className;
			}
			if (text !== null && text !== undefined) {
				node.textContent = String(text);
			}
			return node;
		}

		function summaryItem(labelText, valueText, full) {
			const item = el(
				'p',
				'dcc-weekly-modal-summary-item' +
					(full ? ' dcc-weekly-modal-summary-item--full' : '')
			);
			item.appendChild(el('span', 'dcc-weekly-modal-label', labelText));
			item.appendChild(el('span', 'dcc-weekly-modal-value', valueText));
			return item;
		}

		function appendMultiline(parent, text) {
			String(text)
				.split('\n')
				.forEach(function (line, index) {
					if (index > 0) {
						parent.appendChild(document.createElement('br'));
					}
					parent.appendChild(document.createTextNode(line));
				});
		}

		// Allow only http(s) links on this site's own origin from the localized
		// payload; anything else (javascript:, protocol-relative //host, other
		// origins, unparseable values) falls back to '#'.
		function sameOriginHref(raw) {
			if (!raw) {
				return '#';
			}
			try {
				const url = new URL(String(raw), window.location.href);
				if (
					(url.protocol === 'http:' || url.protocol === 'https:') &&
					url.origin === window.location.origin
				) {
					return url.href;
				}
			} catch (e) {
				// Unparseable URL: fall through to the inert fallback.
			}
			return '#';
		}

		function closeModal() {
			if (dialogHandle) {
				dialogHandle.close();
			}
		}

		function renderPrompt(prompt) {
			const section = el('section', 'dcc-weekly-modal-shell');

			const summary = el('div', 'dcc-weekly-modal-summary');
			summary.appendChild(
				summaryItem(labels.course || 'Course', prompt.course)
			);
			summary.appendChild(
				summaryItem(labels.week || 'Week', prompt.week)
			);
			summary.appendChild(
				summaryItem(labels.audience || 'Audience', prompt.audience)
			);
			summary.appendChild(
				summaryItem(labels.subject || 'Subject', prompt.subject, true)
			);
			section.appendChild(summary);

			const main = el('div', 'dcc-weekly-modal-main');
			main.appendChild(
				el('h3', 'dcc-weekly-modal-heading', labels.body || 'Body')
			);

			const bodyWrap = el('div', 'dcc-weekly-modal-body');
			if (prompt.body && String(prompt.body).trim()) {
				appendMultiline(bodyWrap, String(prompt.body));
			} else {
				bodyWrap.textContent = String(labels.noBody || '');
			}
			main.appendChild(bodyWrap);
			section.appendChild(main);

			return section;
		}

		function openModal(promptId, trigger) {
			const prompt = prompts[promptId];
			if (!prompt || dialogHandle) {
				return;
			}
			modalTitle.textContent =
				prompt.subject || String(labels.title || 'Prompt details');
			while (modalContent.firstChild) {
				modalContent.removeChild(modalContent.firstChild);
			}
			modalContent.appendChild(renderPrompt(prompt));
			editLink.href = sameOriginHref(prompt.edit_url);
			editLink.textContent = String(
				labels.edit || 'Edit in Guidance Scheduler'
			);

			// A native modal <dialog>: the browser supplies inertness, Escape and
			// focus containment; openDialog() adds initial focus, focus return and
			// the backdrop rule. Page scroll is locked by the shared
			// body:has(.dcc-dialog[open]) rule.
			dialogHandle = openDialog(modal, {
				initialFocus: closeButton,
				returnFocus: () => trigger,
				onClose() {
					dialogHandle = null;
				},
			});
		}

		document
			.querySelectorAll('.dcc-weekly-view-btn')
			.forEach(function (button) {
				button.addEventListener('click', function () {
					openModal(button.getAttribute('data-prompt-id'), button);
				});
			});

		closeButton.addEventListener('click', closeModal);
		dismissButton.addEventListener('click', closeModal);
	}
})();
