/**
 * Pending Edits Summary Component
 *
 * Shows a brief pending-edit count with a link to the dedicated
 * Pending Suggestions admin page (v1.1.0).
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
		'div',
		{ className: 'dcc-card' },
		createElement(
			'div',
			{ className: 'dcc-card-header' },
			createElement(
				'h2',
				null,
				__('Pending Edit Suggestions', 'dantian-course-cadence')
			)
		),
		createElement(
			'div',
			{ className: 'dcc-card-body' },
			createElement(
				'p',
				null,
				sprintf(
					/* translators: %d: number of pending suggestions */
					_n(
						'%d pending suggestion',
						'%d pending suggestions',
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
			)
		)
	);
};
