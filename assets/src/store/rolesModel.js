import { action, thunk } from 'easy-peasy';
import { rolesApi } from '../api/endpoints';

const rolesModel = {
	items: [],
	loading: false,
	error: null,

	setItems: action((state, payload) => {
		state.items = payload;
	}),
	setLoading: action((state, payload) => {
		state.loading = payload;
	}),
	setError: action((state, payload) => {
		state.error = payload;
	}),

	fetchAll: thunk(async (actions) => {
		actions.setLoading(true);
		actions.setError(null);
		try {
			const data = await rolesApi.list();
			actions.setItems(data);
		} catch (err) {
			actions.setError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),

	createRole: thunk(async (actions, payload) => {
		const result = await rolesApi.create(payload);
		await actions.fetchAll();
		return result;
	}),

	updateRole: thunk(async (actions, { roleKey, payload }) => {
		const result = await rolesApi.update(roleKey, payload);
		await actions.fetchAll();
		return result;
	}),

	deleteRole: thunk(async (actions, roleKey) => {
		const result = await rolesApi.remove(roleKey);
		await actions.fetchAll();
		return result;
	}),
};

export default rolesModel;
