/**
 * Course Selector Component
 *
 * Dropdown selector for choosing a course from available courses.
 * Includes year filter (v1.1.0) and timeline indicator (v1.1.0). The years
 * come from GET /courses (`course.years`); this component never parses titles.
 * The visible noun ("Class" / "Course") follows the active provider (R-10).
 *
 * @module components/CourseSelector
 */

const { createElement, useState, useMemo, useEffect } = wp.element;
const { __, _n, sprintf } = wp.i18n;
import {
	extractYears,
	filterCoursesByYear,
} from '../utils/courseYearFilter.js';
import { entityLabel, entityCountLabel } from './entityLabels.js';
import { adminConfig } from '../core/config.js';
import { announce } from '../utils/dom.js';

/**
 * The classes a year filter hides, as a whole phrase ("1 more class in other
 * years"), on the provider's untranslated `noun` like entityCountLabel().
 *
 * @param {number} count The number of hidden classes.
 * @return {string} The formatted, translated phrase.
 */
const entityHiddenLabel = (count) => {
	if (adminConfig.getPath('entityLabels.noun', 'course') === 'class') {
		return sprintf(
			/* translators: %d: number of classes the selected year filter hides */
			_n(
				'%d more class in other years',
				'%d more classes in other years',
				count,
				'dantian-course-cadence'
			),
			count
		);
	}
	return sprintf(
		/* translators: %d: number of courses the selected year filter hides */
		_n(
			'%d more course in other years',
			'%d more courses in other years',
			count,
			'dantian-course-cadence'
		),
		count
	);
};

/**
 * CourseSelector component
 *
 * @param {Object}   props                - Component props
 * @param {Array}    props.courses        - Array of course objects with id, title, years (resolved by the server; empty when the class has no year, which lists it under every year), and optional is_active_now (true when a timeline is running today)
 * @param {number}   props.selectedCourse - Currently selected course ID
 * @param {Function} props.onChange       - Callback when selection changes
 * @param {boolean}  props.requireChoice  - True when nothing is selected on purpose: a lone course is then offered in the dropdown, not shown as if it were selected
 * @return {Element} React element
 */
export const CourseSelector = ({
	courses,
	selectedCourse,
	onChange,
	requireChoice = false,
}) => {
	const years = useMemo(() => extractYears(courses), [courses]);
	// The server decides the opening year (the site's year, never the browser's
	// clock; R7). 'all' or a year no class has opens on every year.
	const serverYear = courses.length > 0 ? String(courses[0].default_year) : '';
	const defaultYear = years.includes(serverYear) ? serverYear : '';
	// null = the trainer has not chosen a year yet. The default is derived on
	// every render, so it applies as soon as the courses (and their years)
	// arrive instead of being locked in while the list is still empty.
	const [chosenYear, setChosenYear] = useState(null);
	const selectedYear = chosenYear === null ? defaultYear : chosenYear;

	const filteredCourses = useMemo(
		() => filterCoursesByYear(courses, selectedYear),
		[courses, selectedYear]
	);

	// The year filter must never hide the course that is currently selected:
	// a controlled <select> with no matching option would show the placeholder
	// while the workspace keeps showing that course. Keep it in the list.
	const optionCourses = useMemo(() => {
		const selectedId = parseInt(selectedCourse, 10);
		if (
			!selectedId ||
			filteredCourses.some((c) => parseInt(c.id, 10) === selectedId)
		) {
			return filteredCourses;
		}
		const selected = courses.find((c) => parseInt(c.id, 10) === selectedId);
		return selected ? [...filteredCourses, selected] : filteredCourses;
	}, [courses, filteredCourses, selectedCourse]);

	// Speak the new course count after the trainer changes the year filter. The
	// count text itself is not a live region (it mounts with its value); nothing
	// is announced for the initial or loaded-later list, only for a user choice.
	const filteredCount = filteredCourses.length;
	useEffect(() => {
		if (null !== chosenYear) {
			announce(entityCountLabel(filteredCount));
		}
	}, [chosenYear, filteredCount]);

	const handleYearChange = (event) => {
		setChosenYear(event.target.value);
	};

	// R7: a chosen year hides the classes of other years, so say how many.
	const hiddenCount =
		selectedYear === '' ? 0 : courses.length - filteredCourses.length;

	const courseLabel = (course) => {
		if (course.is_active_now) {
			return sprintf(
				/* translators: %s: course title of a course whose timeline is running today */
				__('%s (timeline running)', 'dantian-course-cadence'),
				course.title
			);
		}
		return course.title;
	};

	// A trainer with exactly one course has no real choice to make \u2014 skip the
	// interactive dropdown (and its "Select a course" placeholder) and show
	// the course name as a static, accessible label instead. TimelineExplorer's
	// course loader (useAsyncResource) already auto-selects the only course, so
	// selection state stays correct without an extra callback here.
	const singleCourse =
		courses.length === 1 && !requireChoice ? courses[0] : null;

	return createElement(
		'div',
		{ className: 'dcc-course-selector' },
		years.length > 0 &&
			createElement(
				'div',
				{ className: 'dcc-year-filter' },
				createElement(
					'label',
					{ htmlFor: 'dcc-year-select' },
					__('Year', 'dantian-course-cadence')
				),
				createElement(
					'select',
					{
						id: 'dcc-year-select',
						value: selectedYear,
						onChange: handleYearChange,
					},
					createElement(
						'option',
						{ value: '' },
						__('All years', 'dantian-course-cadence')
					),
					years.map((year) =>
						createElement(
							'option',
							{ key: year, value: year },
							year
						)
					)
				),
				createElement(
					'span',
					{
						className: 'dcc-course-count',
					},
					hiddenCount > 0
						? sprintf(
								/* translators: 1: year, 2: classes shown, e.g. "1 class", 3: classes in other years, e.g. "1 more class in other years" */
								__('%1$s: %2$s · %3$s', 'dantian-course-cadence'),
								selectedYear,
								entityCountLabel(filteredCourses.length),
								entityHiddenLabel(hiddenCount)
							)
						: entityCountLabel(filteredCourses.length)
				),
				hiddenCount > 0 &&
					createElement(
						'button',
						{
							type: 'button',
							className: 'button-link',
							onClick: () => setChosenYear(''),
						},
						__('Show all years', 'dantian-course-cadence')
					)
			),
		createElement(
			'div',
			{ className: 'dcc-course-selector__item' },
			createElement(
				'label',
				{ htmlFor: 'dcc-course-select' },
				entityLabel('singular', __('Course', 'dantian-course-cadence'))
			),
			singleCourse
				? createElement(
						'output',
						{
							id: 'dcc-course-select',
							className: 'dcc-course-selector__single',
						},
						courseLabel(singleCourse)
				  )
				: createElement(
						'select',
						{
							id: 'dcc-course-select',
							value: selectedCourse,
							onChange: (event) =>
								onChange(parseInt(event.target.value, 10) || 0),
						},
						createElement(
							'option',
							{ value: 0 },
							entityLabel(
								'select_item',
								__('Select a course', 'dantian-course-cadence')
							)
						),
						optionCourses.map((course) =>
							createElement(
								'option',
								{ key: course.id, value: course.id },
								courseLabel(course)
							)
						)
				  )
		)
	);
};
