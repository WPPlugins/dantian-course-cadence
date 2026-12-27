/**
 * Pending Edits Summary Component
 *
 * One line under the screen's title: how many edits wait for review, with a link
 * to the Pending Suggestions page. Nothing when none wait (UX-25).
 *
 * @module components/PendingEdits
 */

const { createElement, useState, useEffect } = wp.element;
const { __, _n, sprintf } = wp.i18n;

const pendingPageUrl = 'admin.php?page=dantian-course-cadence-pending';

/**
 * PendingEdits component
 *
 * @param {Object}   props           - Component props
 * @param {Function} props.fetchJSON - Function to fetch JSON data
 * @return {Element} React element
 */
export const PendingEdits = ({ fetchJSON }) => {
	const [count, setCount] = useState(0);
	const [loading, setLoading] = useState(true);

	useEffect(() => {
		(async () => {
			try {
				const data = await fetchJSON('edits/pending/count');
				setCount(Number(data.count) || 0);
			} catch {
				// Endpoint is bare (JS-2026-06-001 fix); restRoot already carries
				// the dhcc/v1 namespace, so the duplicated-namespace 404 is gone.
				// A transient failure now degrades to a zero count (the badge
				// simply does not render) — acceptable since the path is correct.
			} finally {
				setLoading(false);
			}
		})();
	}, [fetchJSON]);

	if (loading || count === 0) {
		return null;
	}

	return createElement(
		'p',
		{ className: 'dcc-admin-header__pending' },
		sprintf(
			/* translators: %d: number of edits suggested by trainers that wait for review */
			_n(
				'%d pending edit suggestion',
				'%d pending edit suggestions',
				count,
				'dantian-course-cadence'
			),
			count
		),
		' — ',
		createElement(
			'a',
			{ href: pendingPageUrl },
			__('Review now', 'dantian-course-cadence')
		)
	);
};
