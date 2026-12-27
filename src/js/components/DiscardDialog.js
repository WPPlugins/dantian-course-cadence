/**
 * "Discard what you typed?" question
 *
 * A nested alert dialog, never window.confirm(). The dialog that holds the form
 * mounts it when the user asks to close with unsaved typing; Escape and "Keep
 * editing" go back to the form, which keeps its state because it never unmounted.
 *
 * @module components/DiscardDialog
 */

import { Dialog, DialogFooter } from './Dialog.js';

const { createElement } = wp.element;
const { __ } = wp.i18n;

/**
 * DiscardDialog component
 *
 * @param {Object}   props              - Component props
 * @param {string}   props.idPrefix     - Prefix of the ids inside (unique per host dialog)
 * @param {string}   props.title        - The question
 * @param {string}   props.confirmLabel - Label of the discard button
 * @param {Function} props.onKeep       - Go back to the form
 * @param {Function} props.onDiscard    - Close the form and drop its content
 * @return {Element} React element
 */
export const DiscardDialog = ({
	idPrefix,
	title,
	confirmLabel,
	onKeep,
	onDiscard,
}) =>
	createElement(
		Dialog,
		{
			role: 'alertdialog',
			labelledBy: `${idPrefix}-discard-title`,
			describedBy: `${idPrefix}-discard-desc`,
			initialFocus: `#${idPrefix}-keep-editing`,
			onClose: onKeep,
		},
		createElement(
			'div',
			{ className: 'dcc-modal-header' },
			createElement('h2', { id: `${idPrefix}-discard-title` }, title)
		),
		createElement(
			'div',
			{ className: 'dcc-modal-body' },
			createElement(
				'p',
				{ id: `${idPrefix}-discard-desc` },
				__(
					'What you have entered will be lost if you close this window.',
					'dantian-course-cadence'
				)
			)
		),
		createElement(DialogFooter, {
			secondary: createElement(
				'button',
				{
					id: `${idPrefix}-keep-editing`,
					type: 'button',
					className: 'dcc-button dcc-button--ghost',
					onClick: onKeep,
				},
				__('Keep editing', 'dantian-course-cadence')
			),
			primary: createElement(
				'button',
				{
					type: 'button',
					className: 'dcc-button dcc-button--danger',
					onClick: onDiscard,
				},
				confirmLabel
			),
		})
	);
