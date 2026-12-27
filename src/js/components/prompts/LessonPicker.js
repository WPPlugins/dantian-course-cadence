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
import { announce, retractAnnouncement } from '../../utils/dom.js';
import { entityLabel } from '../entityLabels.js';

const {
	createElement,
	Fragment,
	useState,
	useCallback,
	useEffect,
	useId,
	useRef,
} = wp.element;
const { __, sprintf } = wp.i18n;

/**
 * A lesson's length in minutes (1.1.0, D-29).
 *
 * A length the LMS stores is shown read-only with where it is set; otherwise an administrator
 * types it here and it is saved on leaving the field (empty or 0 clears it). Without a POST
 * helper the length is display-only.
 *
 * @param {Object}        root0
 * @param {Object}        root0.lesson   - Lesson row: { id, title, minutes, minutes_source }.
 * @param {number}        root0.courseId - Course the lesson belongs to.
 * @param {Function|null} root0.postJSON - REST POST helper, or null for display only.
 * @param {Function}      root0.onSaved  - Receives (lessonId, minutes|null) after a save.
 * @param {boolean}       root0.locked   - The dialog's own save is out: no typing.
 */
const LessonLength = ({ lesson, courseId, postJSON, onSaved, locked }) => {
	const fromLms = 'lms' === lesson.minutes_source;
	const [saved, setSaved] = useState(lesson.minutes || 0);
	const [value, setValue] = useState(saved ? String(saved) : '');
	// A number input reports unparseable text ("-", "1e") as '', so '' alone is not "cleared".
	const inputRef = useRef(null);
	const [busy, setBusy] = useState(false);
	const [error, setError] = useState('');
	const readOnly = fromLms || !postJSON;
	if (readOnly && !saved) {
		return null;
	}
	const fieldId = `dcc-lesson-length-${lesson.id}`;
	const noteId = `${fieldId}-note`;
	const label = sprintf(
		/* translators: %s: lesson title */
		__('Length of %s, in minutes', 'dantian-course-cadence'),
		lesson.title
	);

	if (readOnly) {
		return createElement(
			'span',
			{ className: 'dcc-lesson-length' },
			createElement('input', {
				id: fieldId,
				type: 'number',
				value: String(saved),
				disabled: true,
				'aria-label': label,
				'aria-describedby': noteId,
			}),
			createElement(
				'span',
				{ id: noteId, className: 'dcc-lesson-length__note' },
				fromLms
					? sprintf(
							/* translators: %s: LMS name, e.g. "Tutor LMS" */
							__('min · set in %s', 'dantian-course-cadence'),
							adminConfig.getPath('lmsLabel', '')
						)
					: __('min', 'dantian-course-cadence')
			)
		);
	}

	const save = async () => {
		const trimmed = value.trim();
		const minutes = '' === trimmed ? 0 : Number(trimmed);
		if (
			!!inputRef.current?.validity?.badInput ||
			!Number.isInteger(minutes) ||
			minutes < 0 ||
			minutes > 1440
		) {
			const message = __(
				'Enter whole minutes from 1 to 1440, or leave it empty.',
				'dantian-course-cadence'
			);
			setError(message);
			announce(message, 'assertive');
			return;
		}
		if (minutes === saved) {
			setError('');
			return;
		}
		setBusy(true);
		setError('');
		try {
			const result = await postJSON(`lessons/${lesson.id}/minutes`, {
				course_id: courseId,
				minutes,
			});
			const stored = result?.minutes || 0;
			setSaved(stored);
			setValue(stored ? String(stored) : '');
			onSaved(lesson.id, stored || null);
			announce(
				stored
					? sprintf(
							/* translators: 1: lesson title, 2: number of minutes */
							__(
								'Saved: %1$s takes %2$d minutes.',
								'dantian-course-cadence'
							),
							lesson.title,
							stored
						)
					: sprintf(
							/* translators: %s: lesson title */
							__(
								'Cleared the length of %s.',
								'dantian-course-cadence'
							),
							lesson.title
						)
			);
		} catch (err) {
			const message =
				err?.message ||
				__('The length could not be saved.', 'dantian-course-cadence');
			setError(message);
			announce(message, 'assertive');
		} finally {
			setBusy(false);
		}
	};

	return createElement(
		'span',
		{ className: 'dcc-lesson-length' },
		createElement('input', {
			id: fieldId,
			type: 'number',
			min: 1,
			max: 1440,
			step: 1,
			inputMode: 'numeric',
			value,
			disabled: busy,
			readOnly: locked,
			ref: inputRef,
			onChange: (event) => setValue(event.target.value),
			onBlur: save,
			onKeyDown: (event) => {
				// Enter saves the length; it must not submit the prompt form.
				if ('Enter' === event.key) {
					event.preventDefault();
					save();
				}
			},
			'aria-label': label,
			'aria-invalid': error ? 'true' : undefined,
			'aria-describedby': noteId,
		}),
		createElement(
			'span',
			{
				id: noteId,
				className: error
					? 'dcc-lesson-length__note dcc-field-error'
					: 'dcc-lesson-length__note',
			},
			error || __('min', 'dantian-course-cadence')
		)
	);
};

/**
 * Single accordion topic panel.
 * @param {Object}   root0
 * @param {Object}   root0.topicGroup
 * @param {number[]} root0.selectedLessons
 * @param {Function} root0.onToggleLesson
 * @param {number}   root0.courseId        - Course ID (for the length write).
 * @param {Function} root0.postJSON        - REST POST helper, or null.
 * @param {Function} root0.onLengthSaved   - Receives (lessonId, minutes|null).
 * @param {boolean}  root0.locked          - The dialog's save is out: nothing changes.
 */
const TopicPanel = ({
	topicGroup,
	selectedLessons,
	onToggleLesson,
	courseId,
	postJSON,
	onLengthSaved,
	locked,
}) => {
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
								{
									key: lesson.id,
									className: 'dcc-lesson-picker-row',
								},
								createElement(
									'label',
									{ className: 'dcc-lesson-picker-label' },
									createElement('input', {
										type: 'checkbox',
										checked: selectedLessons.includes(
											lesson.id
										),
										'aria-disabled': locked
											? 'true'
											: undefined,
										onChange: () =>
											onToggleLesson(lesson.id),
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
								),
								createElement(LessonLength, {
									lesson,
									courseId,
									postJSON,
									onSaved: onLengthSaved,
									locked,
								})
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
 * @param {Function} [props.postJSON]      - REST POST helper; with it an administrator can enter
 *                                         a lesson's length (D-29).
 * @param {boolean}  [props.locked]        - A save is out: the choices are shown but not changed.
 * @return {Element|null} React element or null
 */
export const LessonPicker = ({
	courseId,
	selectedLessons = [],
	onChange,
	fetchJSON,
	postJSON = null,
	locked = false,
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

	// Every lesson linked since the picker opened, so an unticked one stays on screen to be ticked again.
	// Kept after each render: the edit dialog mounts with an empty form and fills it a moment later.
	const everLinked = useRef(selectedLessons);
	useEffect(() => {
		everLinked.current = [
			...new Set([...everLinked.current, ...selectedLessons]),
		];
	}, [selectedLessons]);
	const wasLoading = useRef(false);

	// The loading note is plain text; the shared announcer speaks the change
	// (a live region mounted together with its message is not reliably read).
	useEffect(() => {
		if (loadingLessons) {
			announce(__('Loading lessons…', 'dantian-course-cadence'));
			wasLoading.current = true;
		} else if (wasLoading.current) {
			// Replace the note once the load settles, so it does not stay in the live region.
			wasLoading.current = false;
			if (ready) {
				announce(__('Lessons loaded.', 'dantian-course-cadence'));
			} else {
				retractAnnouncement(__('Loading lessons…', 'dantian-course-cadence'));
			}
		}
	}, [loadingLessons, ready]);

	// Closing the dialog mid-load takes the note with it.
	useEffect(
		() => () => {
			if (wasLoading.current) {
				retractAnnouncement(__('Loading lessons…', 'dantian-course-cadence'));
			}
		},
		[]
	);

	const toggleLesson = useCallback(
		(lessonId) => {
			if (locked) {
				return;
			}
			const id = parseInt(lessonId, 10);
			const updated = selectedLessons.includes(id)
				? selectedLessons.filter((l) => l !== id)
				: [...selectedLessons, id];
			onChange(updated);
		},
		[selectedLessons, onChange, locked]
	);

	// D-29: a saved length updates the shared course cache, so the next open shows it.
	const lengthSaved = useCallback(
		(lessonId, minutes) => {
			const cached = lessonsByCourse.get(courseId);
			if (!cached) {
				return;
			}
			lessonsByCourse.set(
				courseId,
				cached.then((groups) =>
					groups.map((group) => ({
						...group,
						lessons: group.lessons.map((lesson) =>
							lesson.id === lessonId
								? {
										...lesson,
										minutes,
										minutes_source: minutes
											? 'cadence'
											: 'none',
									}
								: lesson
						),
					}))
				)
			);
		},
		[courseId]
	);

	const linked = [...new Set([...everLinked.current, ...selectedLessons])];

	// R-22: the Native provider has no lessons — render nothing, not an
	// empty "No lessons found" section. A link left from another LMS still shows, so it can be removed.
	if (!courseId || (!supportsLessons && !linked.length)) {
		return null;
	}

	if (supportsLessons && 'error' !== status && !ready) {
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

	// Linked lessons the course does not list: deleted, moved to another course or unpublished. An edit
	// keeps them, so they are shown and can be unlinked.
	const listed = new Set(
		topics.flatMap((group) => group.lessons.map((lesson) => lesson.id))
	);
	const unlisted = linked.filter((id) => !listed.has(id));

	if (!topics.length && !unlisted.length) {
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
		topics.length > 0 &&
			createElement(
				Fragment,
				null,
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
							courseId,
							postJSON: adminConfig.getPath('canManageOptions', false)
								? postJSON
								: null,
							onLengthSaved: lengthSaved,
							locked,
						})
					)
				)
			),
		unlisted.length
			? createElement(
					'div',
					{
						role: 'group',
						'aria-labelledby': 'dcc-lesson-picker-unlisted',
					},
					createElement(
						'p',
						{
							id: 'dcc-lesson-picker-unlisted',
							className: 'dcc-form-help-text',
						},
						__(
							'Linked, but no longer in the lesson list: unpublished, moved or deleted. Untick a lesson to remove its link.',
							'dantian-course-cadence'
						)
					),
					createElement(
						'ul',
						{ className: 'dcc-lesson-picker-lessons' },
						unlisted.map((id) =>
							createElement(
								'li',
								{ key: id, className: 'dcc-lesson-picker-row' },
								createElement(
									'label',
									{ className: 'dcc-lesson-picker-label' },
									createElement('input', {
										type: 'checkbox',
										checked: selectedLessons.includes(id),
										'aria-disabled': locked
											? 'true'
											: undefined,
										onChange: () => toggleLesson(id),
									}),
									sprintf(
										/* translators: %d: lesson ID number */
										__('Lesson ID %d', 'dantian-course-cadence'),
										id
									)
								)
							)
						)
					)
				)
			: null
	);
};
