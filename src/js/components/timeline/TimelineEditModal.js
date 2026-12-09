/**
 * Timeline Edit Modal Component
 *
 * Dialog shell for editing an existing timeline, so editing a timeline behaves
 * like editing a prompt (modal) instead of mounting the form inline. This is a
 * container only: the form, its state, validation and submit handling all live
 * in TimelineForm and are rendered here unchanged.
 *
 * Mounted only while a timeline is being edited, so there is no `isOpen` prop;
 * unmounting (on save or cancel) closes the dialog.
 *
 * @module components/timeline/TimelineEditModal
 */

const { createElement } = wp.element;
const { __ } = wp.i18n;
import { Dialog } from '../Dialog.js';
import { TimelineForm } from './TimelineForm.js';

/**
 * TimelineEditModal component
 *
 * @param {Object}   props                 - Component props
 * @param {number}   props.courseId        - Selected course ID
 * @param {Function} props.onSuccess       - Success callback (passed to TimelineForm); receives (timelineId, message)
 * @param {Function} props.putJSON         - Function to put JSON data
 * @param {Object}   props.editingTimeline - Timeline being edited
 * @param {Function} props.onClose         - Close / cancel callback
 * @param {Function} [props.returnFocus]   - () => Element|null, evaluated when the dialog closes
 * @param {Function} [props.fallbackFocus] - () => Element|null, used if returnFocus gives nothing
 * @return {Element} React element
 */
export const TimelineEditModal = ({
	courseId,
	onSuccess,
	putJSON,
	editingTimeline,
	onClose,
	returnFocus,
	fallbackFocus,
}) =>
	createElement(
		Dialog,
		{
			labelledBy: 'dcc-timeline-edit-modal-title',
			onClose: () => onClose(),
			returnFocus,
			fallbackFocus,
		},
		createElement(
			'div',
			{ className: 'dcc-modal-header' },
			createElement(
				'h2',
				{ id: 'dcc-timeline-edit-modal-title' },
				__('Edit timeline', 'dantian-course-cadence')
			),
			createElement(
				'button',
				{
					className: 'dcc-modal-close',
					onClick: () => onClose(),
					'aria-label': __('Close modal', 'dantian-course-cadence'),
					type: 'button',
				},
				'×'
			)
		),
		createElement(
			'div',
			{ className: 'dcc-modal-body' },
			createElement(TimelineForm, {
				courseId,
				onSuccess,
							putJSON,
				editingTimeline,
				onCancel: () => onClose(),
			})
		)
	);
