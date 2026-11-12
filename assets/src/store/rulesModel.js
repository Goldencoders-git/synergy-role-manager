import { action, thunk } from 'easy-peasy';
import { rulesApi } from '../api/endpoints';

const rulesModel = {
	items: [],
	meta: null,
	loading: false,
	saving: false,
	error: null,

	setItems: action((state, payload) => {
		state.items = payload;
	}),
	setMeta: action((state, payload) => {
		state.meta = payload;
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

	fetchAll: thunk(async (actions) => {
		actions.setLoading(true);
		actions.setError(null);
		try {
			const data = await rulesApi.list();
			actions.setItems(data);
		} catch (err) {
			actions.setError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),

	fetchMeta: thunk(async (actions) => {
		const data = await rulesApi.getMeta();
		actions.setMeta(data);
	}),

	createRule: thunk(async (actions, payload) => {
		actions.setSaving(true);
		try {
			const result = await rulesApi.create(payload);
			await actions.fetchAll();
			return result;
		} finally {
			actions.setSaving(false);
		}
	}),

	updateRule: thunk(async (actions, { id, payload }) => {
		actions.setSaving(true);
		try {
			const result = await rulesApi.update(id, payload);
			await actions.fetchAll();
			return result;
		} finally {
			actions.setSaving(false);
		}
	}),

	deleteRule: thunk(async (actions, id) => {
		const result = await rulesApi.remove(id);
		await actions.fetchAll();
		return result;
	}),
};

export default rulesModel;
