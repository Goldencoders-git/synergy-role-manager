import { action, thunk } from 'easy-peasy';
import { settingsApi } from '../api/endpoints';

const settingsModel = {
	data: null,
	loading: false,
	saving: false,
	error: null,

	setData: action((state, payload) => {
		state.data = payload;
	}),
	setLoading: action((state, payload) => {
		state.loading = payload;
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
		try {
			const data = await settingsApi.get();
			actions.setData(data);
		} catch (err) {
			actions.setError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),

	update: thunk(async (actions, payload) => {
		actions.setSaving(true);
		try {
			const data = await settingsApi.update(payload);
			actions.setData(data);
			return data;
		} finally {
			actions.setSaving(false);
		}
	}),
};

export default settingsModel;
