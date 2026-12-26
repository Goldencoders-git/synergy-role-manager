import { action, thunk } from 'easy-peasy';
import { auditApi } from '../api/endpoints';

// Monotonic request tokens. Each dataset applies only the response of its
// latest request, so an earlier slow response cannot overwrite a newer page
// or page size (F-10).
let lastEntriesRequest = 0;
let lastPreviewRequest = 0;

const auditModel = {
	// Audit Log dataset (page size 20). Owned exclusively by AuditPage.
	items: [],
	total: 0,
	page: 1,
	perPage: 20,
	totalPages: 0,
	loading: false,
	rollingBackId: null,
	error: null,
	entriesRequestToken: 0,

	// Dashboard preview dataset (page 1, page size 5). Kept separate so the
	// Dashboard's lightweight prefetch can never race or replace the Audit
	// Log's own page-size-20 dataset (F-10).
	previewItems: [],
	previewTotal: 0,
	previewLoading: false,
	previewError: null,
	previewRequestToken: 0,

	setListData: action((state, payload) => {
		state.items = payload.items;
		state.total = payload.total;
		state.page = payload.page;
		state.perPage = payload.per_page;
		state.totalPages = payload.total_pages;
	}),
	setEntriesRequestToken: action((state, token) => {
		state.entriesRequestToken = token;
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
	setPreviewData: action((state, payload) => {
		state.previewItems = payload.items;
		state.previewTotal = payload.total;
	}),
	setPreviewRequestToken: action((state, token) => {
		state.previewRequestToken = token;
	}),
	setPreviewLoading: action((state, payload) => {
		state.previewLoading = payload;
	}),
	setPreviewError: action((state, payload) => {
		state.previewError = payload;
	}),

	fetchEntries: thunk(async (actions, params = {}, { getState }) => {
		const token = ++lastEntriesRequest;
		actions.setEntriesRequestToken(token);
		actions.setLoading(true);
		actions.setError(null);
		try {
			const data = await auditApi.list(params);
			if (getState().entriesRequestToken !== token) {
				return;
			}
			actions.setListData(data);
		} catch (err) {
			if (getState().entriesRequestToken !== token) {
				return;
			}
			actions.setError(err.message);
		} finally {
			if (getState().entriesRequestToken === token) {
				actions.setLoading(false);
			}
		}
	}),

	fetchPreview: thunk(async (actions, params = {}, { getState }) => {
		const token = ++lastPreviewRequest;
		actions.setPreviewRequestToken(token);
		actions.setPreviewLoading(true);
		actions.setPreviewError(null);
		try {
			const data = await auditApi.list(params);
			if (getState().previewRequestToken !== token) {
				return;
			}
			actions.setPreviewData(data);
		} catch (err) {
			if (getState().previewRequestToken !== token) {
				return;
			}
			actions.setPreviewError(err.message);
		} finally {
			if (getState().previewRequestToken === token) {
				actions.setPreviewLoading(false);
			}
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
