import { action, thunk } from 'easy-peasy';
import { capabilitiesApi } from '../api/endpoints';

const capabilitiesModel = {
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
			const data = await capabilitiesApi.list();
			actions.setItems(data);
		} catch (err) {
			actions.setError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),
};

export default capabilitiesModel;
