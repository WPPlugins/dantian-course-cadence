/**
 * Prompt Type Field Component
 *
 * The Session plan / Notice choice for a Trainer prompt (DB v2). A radio group in a
 * fieldset with a visible legend (D-36). Shown only while the audience is Trainer (D-23),
 * with or without Training Hub (D-30): a Notice is useful as a highlighted message
 * even when no session routing exists.
 *
 * @module components/prompts/PromptTypeField
 */

import { PROMPT_TYPE_LABELS } from '../../utils/audience.js';

const { createElement } = wp.element;
const { __ } = wp.i18n;

/**
 * PromptTypeField component.
 *
 * @param {Object}   props
 * @param {string}   props.idPrefix - Id prefix unique to the host modal ('dcc-create' | 'dcc-edit').
 * @param {string}   props.value    - Current type ('guidance' | 'notice').
 * @param {Function} props.onChange - Called with the chosen type.
 * @param {boolean}  [props.locked] - A save is out: the choice is shown but not changed.
 * @return {Object|null} The field, or null when not rendered.
 */
export const PromptTypeField = ({
	idPrefix,
	value,
	onChange,
	locked = false,
}) => {
	const name = `${idPrefix}-prompt-type`;
	const current = 'notice' === value ? 'notice' : 'guidance';
	const options = [
		{
			value: 'guidance',
			label: PROMPT_TYPE_LABELS.guidance,
			help: __(
				'The week’s plan. Where sessions decide who is emailed, only the trainers running that week’s sessions receive it.',
				'dantian-course-cadence'
			),
		},
		{
			value: 'notice',
			label: PROMPT_TYPE_LABELS.notice,
			help: __(
				'A message for every trainer of the class in this week’s email, shown as a highlighted block above the session plan.',
				'dantian-course-cadence'
			),
		},
	];

	return createElement(
		'fieldset',
		{ className: 'dcc-form-row dcc-prompt-type-field' },
		createElement(
			'legend',
			{ className: 'dcc-prompt-type-field__legend' },
			__('Prompt type', 'dantian-course-cadence')
		),
		options.map((option) => {
			const id = `${name}-${option.value}`;
			const helpId = `${id}-help`;
			return createElement(
				'div',
				{ key: option.value, className: 'dcc-prompt-type-field__option' },
				createElement('input', {
					type: 'radio',
					id,
					name,
					value: option.value,
					checked: current === option.value,
					// aria-disabled, not disabled: Enter here submits the form, and focus must stay.
					'aria-disabled': locked ? 'true' : undefined,
					onChange: () => !locked && onChange(option.value),
					'aria-describedby': helpId,
				}),
				createElement(
					'div',
					{ className: 'dcc-prompt-type-field__text' },
					createElement('label', { htmlFor: id }, option.label),
					createElement(
						'p',
						{ id: helpId, className: 'dcc-form-help-text' },
						option.help
					)
				)
			);
		})
	);
};
