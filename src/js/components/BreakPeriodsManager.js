/**
 * Break Periods Manager Component
 *
 * Manages break periods (holidays, mid-semester breaks) within timelines.
 *
 * @module components/BreakPeriodsManager
 */

const { createElement, useRef, useEffect } = wp.element;
const { __, sprintf } = wp.i18n;

/**
 * BreakPeriodsManager component
 *
 * @param {Object}   props              - Component props
 * @param {Array}    props.breakPeriods - Array of break period objects
 * @param {Function} props.onChange     - Callback when break periods change
 * @param {boolean}  [props.locked]     - A save is out: the breaks are shown but not changed
 * @return {Element} React element
 */
export const BreakPeriodsManager = ({
	breakPeriods,
	onChange,
	locked = false,
}) => {
	// Stable client-side row identity. Rows are keyed on this id, never on the
	// editable dates, so typing into a date input does not remount its row.
	// The ids live beside the data (not inside it) so the saved payload keeps
	// its { start_date, end_date, name } shape. They are assigned when a row is
	// created and, for rows that arrive from the parent (load/reset), the first
	// time they are rendered.
	const rowIdsRef = useRef([]);
	const nextIdRef = useRef(0);
	const rowIds = rowIdsRef.current;
	while (rowIds.length < breakPeriods.length) {
		nextIdRef.current += 1;
		rowIds.push(nextIdRef.current);
	}
	rowIds.length = breakPeriods.length;

	// Focus management (WCAG 2.4.3). A mutation that removes or adds the row the
	// user was working in must leave focus somewhere meaningful, never on <body>.
	// The handler records the target; the effect applies it once the DOM matches.
	const nameInputsRef = useRef({});
	const addButtonRef = useRef(null);
	const pendingFocusRef = useRef(null);

	useEffect(() => {
		const target = pendingFocusRef.current;
		if (null === target) {
			return;
		}
		pendingFocusRef.current = null;
		const element =
			'add' === target
				? addButtonRef.current
				: nameInputsRef.current[target];
		if (element) {
			element.focus();
		}
	});

	const addBreakPeriod = () => {
		if (locked) {
			return;
		}
		nextIdRef.current += 1;
		rowIds.push(nextIdRef.current);
		pendingFocusRef.current = nextIdRef.current;
		onChange([...breakPeriods, { start_date: '', end_date: '', name: '' }]);
	};

	const removeBreakPeriod = (index) => {
		if (locked) {
			return;
		}
		// Next row's first field, else the previous row's, else the Add button.
		const successor = rowIds[index + 1] ?? rowIds[index - 1];
		pendingFocusRef.current = undefined === successor ? 'add' : successor;
		rowIds.splice(index, 1);
		onChange(breakPeriods.filter((_, i) => i !== index));
	};

	const updateBreakPeriod = (index, field, value) => {
		// Produce a new inner object rather than mutating in place. A shallow
		// [...breakPeriods] copy shares element references, so updated[index][field] = value
		// mutated the existing state object (JS-LOW-04). map() rebuilds only the changed
		// element; the computed key is a safe hardcoded literal ('name'|'start_date'|'end_date').
		const updated = breakPeriods.map((period, i) =>
			i === index ? { ...period, [field]: value } : period
		);
		onChange(updated);
	};

	return createElement(
		'div',
		{ className: 'dcc-break-periods' },
		createElement(
			'p',
			{ className: 'dcc-break-periods-heading' },
			__(
				'Break Periods (Mid-semester breaks, holidays, etc.)',
				'dantian-course-cadence'
			)
		),
		createElement(
			'p',
			{ className: 'dcc-hint' },
			__(
				'Add any break periods where prompts should not be scheduled. The week number stays where it is during a break and carries on afterwards.',
				'dantian-course-cadence'
			)
		),
		breakPeriods.map((breakPeriod, index) => {
			const rowId = rowIds[index];
			return createElement(
				'fieldset',
				{
					key: rowId,
					className: 'dcc-break-period-item',
				},
				createElement(
					'legend',
					{ className: 'screen-reader-text' },
					sprintf(
						/* translators: %d: position of the break period in the list, starting at 1 */
						__('Break %d', 'dantian-course-cadence'),
						index + 1
					)
				),
				createElement(
					'label',
					{
						htmlFor: `dcc-break-name-${index}`,
						className: 'screen-reader-text',
					},
					__('Break name', 'dantian-course-cadence')
				),
				createElement('input', {
					id: `dcc-break-name-${index}`,
					type: 'text',
					placeholder: __(
						'Break name (e.g., Mid-semester break)',
						'dantian-course-cadence'
					),
					value: breakPeriod.name,
					readOnly: locked,
					onChange: (e) =>
						updateBreakPeriod(index, 'name', e.target.value),
					className: 'dcc-break-name',
				}),
				createElement(
					'label',
					{
						htmlFor: `dcc-break-start-${index}`,
						className: 'screen-reader-text',
					},
					__('Start date', 'dantian-course-cadence')
				),
				createElement('input', {
					id: `dcc-break-start-${index}`,
					type: 'date',
					value: breakPeriod.start_date,
					readOnly: locked,
					onChange: (e) =>
						updateBreakPeriod(index, 'start_date', e.target.value),
					placeholder: __('Start date', 'dantian-course-cadence'),
					className: 'dcc-break-date',
				}),
				createElement(
					'span',
					{ 'aria-hidden': 'true' },
					__('to', 'dantian-course-cadence')
				),
				createElement(
					'label',
					{
						htmlFor: `dcc-break-end-${index}`,
						className: 'screen-reader-text',
					},
					__('End date', 'dantian-course-cadence')
				),
				createElement('input', {
					id: `dcc-break-end-${index}`,
					type: 'date',
					value: breakPeriod.end_date,
					readOnly: locked,
					onChange: (e) =>
						updateBreakPeriod(index, 'end_date', e.target.value),
					placeholder: __('End date', 'dantian-course-cadence'),
					className: 'dcc-break-date',
				}),
				createElement(
					'button',
					{
						type: 'button',
						className: 'dcc-button--icon dcc-button-remove',
						onClick: () => removeBreakPeriod(index),
						'aria-disabled': locked ? 'true' : undefined,
						'aria-label': breakPeriod.name
							? sprintf(
									/* translators: %s: break period name */
									__(
										'Remove break period: %s',
										'dantian-course-cadence'
									),
									breakPeriod.name
								)
							: __(
									'Remove break period',
									'dantian-course-cadence'
								),
					},
					createElement('span', { 'aria-hidden': 'true' }, '×')
				)
			);
		}),
		createElement(
			'button',
			{
				type: 'button',
				ref: addButtonRef,
				className: 'dcc-button dcc-button--secondary',
				onClick: addBreakPeriod,
				'aria-disabled': locked ? 'true' : undefined,
			},
			__('+ Add Break Period', 'dantian-course-cadence')
		)
	);
};
