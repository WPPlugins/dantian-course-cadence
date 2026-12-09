/**
 * Latest-request hooks for admin async loaders
 *
 * `useLatestRequest()` gives a stable `run(factory)` that keeps only the most
 * recent request alive: starting a new one aborts the previous, and a result
 * that was superseded (or arrives after unmount) is reported as stale so the
 * caller never writes it to state.
 *
 * `useAsyncResource(loader, deps)` builds the common load-on-mount/deps
 * pattern on top of it and exposes an explicit status.
 *
 * Rendering rule: show the empty state only when `status === 'ok'` and the
 * data is empty; show an error with a retry (`reload`) when `status === 'error'`.
 * Never infer "empty" from `data.length === 0` alone - that conflates "not
 * loaded yet" and "failed" with "nothing there".
 *
 * @module components/useLatestRequest
 */

const { useRef, useEffect, useCallback, useState } = wp.element;

const STALE = Object.freeze({ stale: true });

/**
 * Whether a thrown value is a fetch abort.
 *
 * @param {*} error - Thrown value
 * @return {boolean} True for an AbortError
 */
const isAbortError = (error) => !!error && 'AbortError' === error.name;

/**
 * Keep only the latest of a series of async requests.
 *
 * Usage:
 *   const run = useLatestRequest();
 *   const result = await run((signal) => fetchJSON('edits/pending', { signal }));
 *   if (result.stale) return;
 *   setItems(result.data);
 *
 * @return {Function} Stable `run(factory)`; `factory(signal)` returns a promise.
 *                    Resolves `{ stale: true }` when superseded, aborted or
 *                    after unmount, else `{ stale: false, data }`. Errors from
 *                    the latest call reject.
 */
export const useLatestRequest = () => {
	const controllerRef = useRef(null);
	const counterRef = useRef(0);
	const mountedRef = useRef(true);

	useEffect(() => {
		mountedRef.current = true;
		return () => {
			mountedRef.current = false;
			if (controllerRef.current) {
				controllerRef.current.abort();
				controllerRef.current = null;
			}
		};
	}, []);

	return useCallback(async (factory) => {
		if (controllerRef.current) {
			controllerRef.current.abort();
		}
		const controller = new AbortController();
		controllerRef.current = controller;
		counterRef.current += 1;
		const token = counterRef.current;
		const isCurrent = () =>
			mountedRef.current && token === counterRef.current;

		try {
			const data = await factory(controller.signal);
			return isCurrent() ? { stale: false, data } : STALE;
		} catch (error) {
			if (!isCurrent() || isAbortError(error)) {
				return STALE;
			}
			throw error;
		}
	}, []);
};

/**
 * Load a resource and track its status.
 *
 * Usage:
 *   const { status, data, error, reload } = useAsyncResource(
 *       (signal) => fetchJSON('edits/pending', { signal }),
 *       []
 *   );
 *
 * Pass a falsy `loader` while its inputs are not ready; status is then
 * `'idle'` and any in-flight request is cancelled. Previous `data` is kept
 * while a reload is `'loading'`; it is cleared on `'error'`.
 *
 * @param {Function|null} loader `loader(signal)` returns a promise of the data.
 * @param {Array}         deps   Re-load when any of these change.
 * @return {{status: string, data: *, error: *, reload: Function}} Resource state.
 */
export const useAsyncResource = (loader, deps = []) => {
	const run = useLatestRequest();
	const loaderRef = useRef(loader);
	loaderRef.current = loader;

	const [state, setState] = useState({
		status: loader ? 'loading' : 'idle',
		data: null,
		error: null,
	});

	const load = useCallback(async () => {
		const current = loaderRef.current;

		if (!current) {
			// Supersede anything in flight, then settle as idle.
			const result = await run(() => Promise.resolve());
			if (!result.stale) {
				setState({ status: 'idle', data: null, error: null });
			}
			return;
		}

		setState((prev) => ({ status: 'loading', data: prev.data, error: null }));

		try {
			const result = await run(current);
			if (result.stale) {
				return;
			}
			setState({ status: 'ok', data: result.data, error: null });
		} catch (error) {
			setState({ status: 'error', data: null, error });
		}
	}, [run]);

	// Collapse the caller's deps into one version number: it bumps only when a
	// dep changes (Object.is), which keeps the effect's dependency list static.
	const depsRef = useRef(deps);
	const versionRef = useRef(0);
	if (
		depsRef.current.length !== deps.length ||
		depsRef.current.some((dep, i) => !Object.is(dep, deps[i]))
	) {
		depsRef.current = deps;
		versionRef.current += 1;
	}
	const version = versionRef.current;

	useEffect(() => {
		load();
	}, [load, version]);

	return { ...state, reload: load };
};
