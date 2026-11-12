import { action, thunk } from 'easy-peasy';
import { attributionApi } from '../api/endpoints';

const attributionModel = {
	items: [],
	baselineEntries: [],
	loading: false,
	reconciling: false,
	error: null,
	// Tracked separately so a resolved-table failure doesn't blank the
	// baseline panel (or vice versa) with a misleading full-page state.
	baselineError: null,

	setItems: action((state, payload) => {
		state.items = payload;
	}),
	setBaselineEntries: action((state, payload) => {
		state.baselineEntries = payload;
	}),
	setLoading: action((state, payload) => {
		state.loading = payload;
	}),
	setReconciling: action((state, payload) => {
		state.reconciling = payload;
	}),
	setError: action((state, payload) => {
		state.error = payload;
	}),
	setBaselineError: action((state, payload) => {
		state.baselineError = payload;
	}),

	fetchAll: thunk(async (actions) => {
		actions.setLoading(true);
		actions.setError(null);
		try {
			const data = await attributionApi.list();
			actions.setItems(data);
		} catch (err) {
			actions.setError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),

	fetchBaseline: thunk(async (actions) => {
		actions.setLoading(true);
		actions.setBaselineError(null);
		try {
			const data = await attributionApi.listBaseline();
			actions.setBaselineEntries(data);
		} catch (err) {
			// Must not be silent: capture for the panel's error state.
			actions.setBaselineError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),

	reconcile: thunk(async (actions) => {
		actions.setReconciling(true);
		try {
			await attributionApi.reconcile();
			await actions.fetchAll();
		} finally {
			actions.setReconciling(false);
		}
	}),

	overrideBaselineEntry: thunk(async (actions, { id, isCore, source }) => {
		await attributionApi.overrideBaselineEntry(id, { is_core: isCore, source });
		await actions.fetchBaseline();
		await actions.fetchAll();
	}),

	addBaselineEntry: thunk(async (actions, payload) => {
		await attributionApi.addBaselineEntry(payload);
		await actions.fetchBaseline();
		await actions.fetchAll();
	}),
};

export default attributionModel;
