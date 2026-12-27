/**
 * Error Boundary Component
 *
 * Catches JavaScript errors in child component tree and displays fallback UI.
 * Prevents entire app from crashing when a component has an error.
 *
 * The fallback names the part of the page that failed (the `area` prop), offers
 * Reload, and hands back what the user had typed: a crash unmounts the tree, so
 * an open prompt editor's unsaved text would otherwise be lost with it.
 *
 * @module components/ErrorBoundary
 */

const { Component, createElement } = wp.element;
const { __, sprintf } = wp.i18n;
import { adminConfig } from '../core/config.js';

const isDevMode = () => adminConfig.get('isDev', false) === true;

/**
 * Whether an input event came from a field whose text is worth handing back.
 * Plain text only: never a password, a checkbox or a select.
 *
 * @param {EventTarget} field The event target.
 * @return {boolean} True for a textarea or a text input.
 */
const isTextField = (field) =>
	!!field &&
	(field.tagName === 'TEXTAREA' ||
		(field.tagName === 'INPUT' && field.type === 'text'));

/**
 * The name a field is known by on screen: its label, else its aria-label.
 *
 * @param {HTMLInputElement|HTMLTextAreaElement} field The field.
 * @return {string} A short label.
 */
const fieldLabel = (field) => {
	const label = field.labels && field.labels[0];
	const text = label ? label.textContent.trim() : '';
	return text || field.getAttribute('aria-label') || field.name || field.id;
};

/**
 * ErrorBoundary class component
 *
 * React error boundaries must be class components.
 * Catches errors during rendering, in lifecycle methods, and in constructors.
 *
 * @class
 */
export class ErrorBoundary extends Component {
	constructor(props) {
		super(props);
		this.state = {
			hasError: false,
			error: null,
			errorInfo: null,
			typed: [],
		};
		// The latest text typed into each field, kept outside state so typing
		// never re-renders the tree. Read once, when the boundary catches.
		this.typedFields = new Map();
		this.recordTyping = this.recordTyping.bind(this);
	}

	static getDerivedStateFromError() {
		// Update state so next render shows fallback UI
		return { hasError: true };
	}

	recordTyping(event) {
		const field = event.target;
		if (!isTextField(field)) {
			return;
		}
		const key = field.id || field.name;
		if (!key) {
			return;
		}
		if (field.value.trim() === '') {
			this.typedFields.delete(key);
			return;
		}
		this.typedFields.set(key, {
			label: fieldLabel(field),
			value: field.value,
		});
	}

	componentDidCatch(error, errorInfo) {
		// Keep the details so the fallback can show them in dev mode. Nothing is
		// sent anywhere, so the user-facing copy must not claim otherwise.
		this.setState({
			error,
			errorInfo,
			typed: Array.from(this.typedFields.values()),
		});
	}

	renderTyped() {
		const { typed } = this.state;
		if (!typed.length) {
			return null;
		}
		return createElement(
			'div',
			{ className: 'dcc-error-boundary__typed' },
			createElement(
				'p',
				null,
				__(
					'Reloading clears what you typed. Copy your text first:',
					'dantian-course-cadence'
				)
			),
			typed.map((field, index) => {
				const id = `dcc-error-boundary-typed-${index}`;
				return createElement(
					'div',
					{ key: id, className: 'dcc-error-boundary__typed-field' },
					createElement('label', { htmlFor: id }, field.label),
					createElement('textarea', {
						id,
						className: 'dcc-error-boundary__typed-text',
						readOnly: true,
						rows: 4,
						value: field.value,
						onFocus: (event) => event.target.select(),
					})
				);
			})
		);
	}

	render() {
		if (this.state.hasError) {
			const { area } = this.props;
			// Render fallback UI
			return createElement(
				'div',
				{
					className: 'dcc-error-boundary',
					role: 'alert',
				},
				createElement(
					'h2',
					null,
					area
						? sprintf(
								/* translators: %s: name of the part of the page that failed, e.g. "Timelines and prompts" */
								__('%s could not be shown', 'dantian-course-cadence'),
								area
							)
						: __(
								'This section could not be shown',
								'dantian-course-cadence'
							)
				),
				createElement(
					'p',
					null,
					__(
						'An error stopped this part of the page; the rest of the page still works. Reload the page to try again. If it happens again, tell your site administrator.',
						'dantian-course-cadence'
					)
				),
				this.renderTyped(),
				isDevMode() &&
					this.state.error &&
					createElement(
						'details',
						{
							className: 'dcc-error-boundary__details',
						},
						createElement(
							'summary',
							{
								className: 'dcc-error-boundary__summary',
							},
							__('Technical details', 'dantian-course-cadence')
						),
						createElement(
							'pre',
							{
								className: 'dcc-error-boundary__code',
							},
							this.state.error.toString()
						),
						this.state.errorInfo &&
							createElement(
								'pre',
								{
									className: 'dcc-error-boundary__code',
								},
								this.state.errorInfo.componentStack
							)
					),
				createElement(
					'button',
					{
						type: 'button',
						className: 'dcc-button dcc-error-boundary__button',
						onClick: () => window.location.reload(),
					},
					__('Reload page', 'dantian-course-cadence')
				)
			);
		}

		// No error: render the children inside a layout-neutral wrapper that
		// notes what is typed (React's onInput bubbles from every field below,
		// including a native <dialog> rendered in the tree).
		return createElement(
			'div',
			{
				className: 'dcc-error-boundary-scope',
				onInput: this.recordTyping,
			},
			this.props.children
		);
	}
}
