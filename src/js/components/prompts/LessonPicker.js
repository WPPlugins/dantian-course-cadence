/**
 * Lesson Picker Component
 *
 * Accordion-style multi-select of LMS lessons grouped by topic (Tutor LMS) or section (LifterLMS).
 * Each group is a collapsible header; expanding reveals checkboxes.
 *
 * @module components/prompts/LessonPicker
 */

import { adminConfig } from '../../core/config.js';
import { useAsyncResource } from '../useLatestRequest.js';
import { announce } from '../../utils/dom.js';
import { entityLabel } from '../entityLabels.js';

const { createElement, useState, useCallback, useEffect, useId } = wp.element;
const { __, sprintf } = wp.i18n;

/**
 * Single accordion topic panel.
 * @param {Object}   root0
 * @param {Object}   root0.topicGroup
 * @param {number[]} root0.selectedLessons
 * @param {Function} root0.onToggleLesson
 */
const TopicPanel = ({ topicGroup, selectedLessons, onToggleLesson }) => {
	const [open, setOpen] = useState(false);
	// Instance-unique ids: topic titles repeat ("Introduction") and non-ASCII
	// titles cannot be turned into a safe, distinct slug.
	const instanceId = useId();
	const panelId = `dcc-lp-panel-${instanceId}`;
	const headerId = `${panelId}-header`;

	const selectedCount = topicGroup.lessons.filter((l) =>
		selectedLessons.includes(l.id)
	).length;

	return createElement(
		'div',
		{ className: 'dcc-lesson-picker-topic' },
		createElement(
			'button',
			{
				type: 'button',
				className: 'dcc-lesson-picker-topic-toggle',
				id: headerId,
				'aria-expanded': String(open),
				'aria-controls': panelId,
				onClick: () => setOpen(!open),
			},
			createElement('span', {
				className: `dcc-lesson-picker-chevron${open ? ' dcc-lesson-picker-chevron--open' : ''}`,
				'aria-hidden': 'true',
			}),
			topicGroup.topic,
			selectedCount > 0
				? createElement(
						'span',
						{ className: 'dcc-lesson-picker-count' },
						sprintf(
							/* translators: %d: number of selected lessons */
							__('%d selected', 'dantian-course-cadence'),
							selectedCount
						)
					)
				: null
		),
		open
			? createElement(
					'div',
					{
						id: panelId,
						role: 'group',
						'aria-labelledby': headerId,
					},
					createElement(
						'ul',
						{ className: 'dcc-lesson-picker-lessons' },
						topicGroup.lessons.map((lesson) =>
							createElement(
								'li',
								{ key: lesson.id },
								createElement(
									'label',
									{ className: 'dcc-lesson-picker-label' },
									createElement('input', {
										type: 'checkbox',
										checked: selectedLessons.includes(
											lesson.id
										),
										onChange: () => onToggleLesson(lesson.id),
										'aria-label': sprintf(
											/* translators: %s: lesson title */
											__(
												'Link lesson: %s',
												'dantian-course-cadence'
											),
											lesson.title
										),
									}),
									lesson.title
								)
							)
						)
					)
				)
			: null
	);
};

// Course lessons by course ID, as a Promise of the topic list. Both prompt
// modals unmount their body when closed, so every open mounts a new picker:
// without this each open re-sent the same course-lessons request (the provider
// walks topic and lesson posts to build it). There is no invalidation within a
// page view: a course's structure is edited in the LMS, not in this workspace,
// and a reload clears the cache.
const lessonsByCourse = new Map();

/**
 * Fetch (once per course per page view) the topics and lessons of a course.
 *
 * The shared request is deliberately sent without the caller's abort signal:
 * one consumer unmounting must not cancel the response another is waiting on.
 * A failed request is dropped from the cache so the next open retries.
 *
 * @param {number}   courseId  - Course ID.
 * @param {Function} fetchJSON - REST helper (endpoint → Promise).
 * @return {Promise<Array>} Topic groups (an empty array for an unexpected response).
 */
const getCourseLessons = (courseId, fetchJSON) => {
	if (!lessonsByCourse.has(courseId)) {
		const request = Promise.resolve(fetchJSON(`course-lessons/${courseId}`))
			.then((response) => (Array.isArray(response) ? response : []))
			.catch((err) => {
				lessonsByCourse.delete(courseId);
				throw err;
			});
		lessonsByCourse.set(courseId, request);
	}
	return lessonsByCourse.get(courseId);
};

/**
 * LessonPicker component
 *
 * @param {Object}   props
 * @param {number}   props.courseId        - Course ID to load lessons for.
 * @param {number[]} props.selectedLessons - Currently selected lesson IDs.
 * @param {Function} props.onChange        - Callback receiving updated lesson ID array.
 * @param {Function} props.fetchJSON       - REST helper (endpoint → Promise).
 * @return {Element|null} React element or null
 */
export const LessonPicker = ({
	courseId,
	selectedLessons = [],
	onChange,
	fetchJSON,
}) => {
	const supportsLessons = adminConfig.getPath('supportsLessons', true);

	// useAsyncResource aborts a superseded request, drops a response that
	// arrives after unmount or for a previous course, and tracks the status.
	// The loader tags its result with the course it was fetched for, so the
	// one render between a course change and the new fetch starting never
	// shows the previous course's lessons.
	const { status, data, error } = useAsyncResource(
		courseId && supportsLessons
			? async () => ({
					courseId,
					topics: await getCourseLessons(courseId, fetchJSON),
				})
			: null,
		[courseId, fetchJSON, supportsLessons]
	);

	const isCurrent = !!data && data.courseId === courseId;
	const topics = isCurrent ? data.topics : [];
	const ready = 'ok' === status && isCurrent;
	const loadingLessons =
		!!courseId && supportsLessons && 'error' !== status && !ready;

	// The loading note is plain text; the shared announcer speaks the change
	// (a live region mounted together with its message is not reliably read).
	useEffect(() => {
		if (loadingLessons) {
			announce(__('Loading lessons…', 'dantian-course-cadence'));
		}
	}, [loadingLessons]);

	const toggleLesson = useCallback(
		(lessonId) => {
			const id = parseInt(lessonId, 10);
			const updated = selectedLessons.includes(id)
				? selectedLessons.filter((l) => l !== id)
				: [...selectedLessons, id];
			onChange(updated);
		},
		[selectedLessons, onChange]
	);

	// R-22: the Native provider has no lessons — render nothing, not an
	// empty "No lessons found" section.
	if (!courseId || !supportsLessons) {
		return null;
	}

	if ('error' !== status && !ready) {
		return createElement(
			'div',
			{ className: 'dcc-form-row' },
			createElement(
				'p',
				{
					className: 'dcc-form-label',
				},
				__('Linked lessons', 'dantian-course-cadence')
			),
			createElement(
				'p',
				{ className: 'dcc-form-help-text' },
				__('Loading lessons…', 'dantian-course-cadence')
			)
		);
	}

	if ('error' === status) {
		return createElement(
			'div',
			{ className: 'dcc-form-row' },
			createElement(
				'p',
				{
					className: 'dcc-form-label',
				},
				__('Linked lessons', 'dantian-course-cadence')
			),
			createElement(
				'p',
				{ className: 'dcc-form-error', role: 'alert' },
				error && error.message
					? error.message
					: __('Failed to load lessons.', 'dantian-course-cadence')
			)
		);
	}

	if (!topics.length) {
		return createElement(
			'div',
			{ className: 'dcc-form-row' },
			createElement(
				'p',
				{
					className: 'dcc-form-label',
				},
				__('Linked lessons', 'dantian-course-cadence')
			),
			createElement(
				'p',
				{ className: 'dcc-form-help-text' },
				__(
					'No lessons found for this course.',
					'dantian-course-cadence'
				)
			)
		);
	}

	return createElement(
		'fieldset',
		{ className: 'dcc-lesson-picker' },
		createElement(
			'legend',
			null,
			__('Linked lessons', 'dantian-course-cadence')
		),
		createElement(
			'p',
			{
				className: 'dcc-form-help-text',
				id: 'dcc-lesson-picker-help',
			},
			entityLabel(
				'lesson_picker_help',
				__(
					'Click a topic to expand and select lessons.',
					'dantian-course-cadence'
				)
			)
		),
		createElement(
			'div',
			{
				className: 'dcc-lesson-picker-list',
				role: 'group',
				'aria-describedby': 'dcc-lesson-picker-help',
			},
			topics.map((topicGroup) =>
				createElement(TopicPanel, {
					key: topicGroup.topic,
					topicGroup,
					selectedLessons,
					onToggleLesson: toggleLesson,
				})
			)
		)
	);
};
