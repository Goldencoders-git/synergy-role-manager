import { action, thunk } from 'easy-peasy';
import { auditApi } from '../api/endpoints';

const auditModel = {
	items: [],
	total: 0,
	page: 1,
	perPage: 20,
	totalPages: 0,
	loading: false,
	rollingBackId: null,
	error: null,

	setListData: action((state, payload) => {
		state.items = payload.items;
		state.total = payload.total;
		state.page = payload.page;
		state.perPage = payload.per_page;
		state.totalPages = payload.total_pages;
	}),
	setLoading: action((state, payload) => {
		state.loading = payload;
	}),
	setRollingBackId: action((state, payload) => {
		state.rollingBackId = payload;
	}),
	setError: action((state, payload) => {
		state.error = payload;
	}),

	fetchEntries: thunk(async (actions, params = {}) => {
		actions.setLoading(true);
		actions.setError(null);
		try {
			const data = await auditApi.list(params);
			actions.setListData(data);
		} catch (err) {
			actions.setError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),

	rollback: thunk(async (actions, id, { getState }) => {
		actions.setRollingBackId(id);
		try {
			const result = await auditApi.rollback(id);
			const { page, perPage } = getState();
			await actions.fetchEntries({ page, per_page: perPage });
			return result;
		} finally {
			actions.setRollingBackId(null);
		}
	}),
};

export default auditModel;
