/**
 * Error Boundary Component
 *
 * Catches JavaScript errors in child component tree and displays fallback UI.
 * Prevents entire app from crashing when a component has an error.
 *
 * @module components/ErrorBoundary
 */

const { Component, createElement } = wp.element;
const { __ } = wp.i18n;
import { adminConfig } from '../core/config.js';

const isDevMode = () => adminConfig.get('isDev', false) === true;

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
		};
	}

	static getDerivedStateFromError() {
		// Update state so next render shows fallback UI
		return { hasError: true };
	}

	componentDidCatch(error, errorInfo) {
		// Keep the details so the fallback can show them in dev mode. Nothing is
		// sent anywhere, so the user-facing copy must not claim otherwise.
		this.setState({
			error,
			errorInfo,
		});
	}

	handleReset() {
		this.setState({
			hasError: false,
			error: null,
			errorInfo: null,
		});

		// Reload the page to reset app state
		window.location.reload();
	}

	render() {
		if (this.state.hasError) {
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
					__('Something went wrong', 'dantian-course-cadence')
				),
				createElement(
					'p',
					null,
					__(
						'An unexpected error occurred while rendering this component. Reloading the page may fix it; if the problem continues, please report it to the site administrator.',
						'dantian-course-cadence'
					)
				),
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
							__('Error Details', 'dantian-course-cadence')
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
						onClick: () => this.handleReset(),
					},
					__('Reload Page', 'dantian-course-cadence')
				)
			);
		}

		// No error, render children normally
		return this.props.children;
	}
}
