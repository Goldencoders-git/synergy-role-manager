import { action, thunk } from 'easy-peasy';
import { settingsApi } from '../api/endpoints';

const settingsModel = {
	data: null,
	loading: false,
	loaded: false,
	saving: false,
	error: null,

	setData: action((state, payload) => {
		state.data = payload;
	}),
	setLoading: action((state, payload) => {
		state.loading = payload;
	}),
	// SRM-1115-012: whether `data` is a real server response. Only a
	// successful GET/PUT sets this; a failed fetch leaves it false so the
	// page can never present Formik defaults as editable stored settings.
	setLoaded: action((state, payload) => {
		state.loaded = Boolean(payload);
	}),
	setSaving: action((state, payload) => {
		state.saving = payload;
	}),
	setError: action((state, payload) => {
		state.error = payload;
	}),

	fetch: thunk(async (actions) => {
		actions.setLoading(true);
		actions.setError(null);
		actions.setLoaded(false);
		try {
			const data = await settingsApi.get();
			actions.setData(data);
			actions.setLoaded(true);
		} catch (err) {
			actions.setError(err && err.message ? err.message : '');
			actions.setLoaded(false);
		} finally {
			actions.setLoading(false);
		}
	}),

	update: thunk(async (actions, payload) => {
		actions.setSaving(true);
		try {
			const data = await settingsApi.update(payload);
			actions.setData(data);
			actions.setLoaded(true);
			return data;
		} finally {
			actions.setSaving(false);
		}
	}),
};

export default settingsModel;
