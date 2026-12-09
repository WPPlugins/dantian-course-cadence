/**
 * Course Year Filter Utility
 *
 * Lists the years on offer and filters courses by one of them. It does not
 * work the years out: GET /courses returns each course's `years`, resolved on
 * the server by CourseYearResolver from the class's structured year (with the
 * course name as the fallback for LMS providers that store none). A second,
 * browser-side copy of that rule is what hid classes from the default view.
 *
 * @module utils/courseYearFilter
 */

/**
 * The server-resolved years of one course.
 *
 * @param {Object} course - A /courses row.
 * @return {string[]} Year strings; empty when the course has no year.
 */
const yearsOf = (course) =>
	Array.isArray(course.years) ? course.years.map(String) : [];

/**
 * Collect the unique years across an array of course objects.
 *
 * @param {Array} courses - Array of { id, title, years } objects.
 * @return {string[]} Sorted array of year strings, descending.
 */
export const extractYears = (courses) => {
	const yearSet = new Set();

	courses.forEach((course) => {
		yearsOf(course).forEach((y) => yearSet.add(y));
	});

	return Array.from(yearSet).sort().reverse();
};

/**
 * Filter courses to those listed under a given year.
 *
 * A course with no year is listed under every year, so the filter never hides
 * a class just because nobody recorded when it runs (same rule as
 * CourseYearResolver::matches_year()).
 *
 * @param {Array}  courses      - Full course list.
 * @param {string} selectedYear - Year string to match, or '' for all.
 * @return {Array} Filtered courses.
 */
export const filterCoursesByYear = (courses, selectedYear) => {
	if (!selectedYear) {
		return courses;
	}

	const year = String(selectedYear);

	return courses.filter((course) => {
		const years = yearsOf(course);
		return years.length === 0 || years.includes(year);
	});
};
