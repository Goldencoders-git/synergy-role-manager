import { action, thunk } from 'easy-peasy';
import { matrixApi } from '../api/endpoints';

const matrixModel = {
	roles: [],
	capabilities: [],
	grid: {},
	attribution: {},
	pendingChanges: {}, // key: `${role}|${capability}` -> { role, capability, granted }
	loading: false,
	saving: false,
	error: null,

	setData: action((state, payload) => {
		state.roles = payload.roles;
		state.capabilities = payload.capabilities;
		state.grid = payload.grid;
		state.attribution = payload.attribution;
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

	toggleCell: action((state, { role, capability }) => {
		const currentValue = state.grid[role]?.[capability] ?? false;
		const newValue = !currentValue;

		// Defensive check: grid[role] must be a plain object before we set
		// a (non-numeric) capability key on it. If it's missing, OR if it
		// ever comes through as a JS array (e.g. an empty PHP array() that
		// serialized to JSON `[]` instead of `{}`), replace it with a fresh
		// object first - otherwise Immer throws "Immer only supports
		// setting array indices and the 'length' property" the moment we
		// try to assign a string key to what it sees as an array.
		if (!state.grid[role] || Array.isArray(state.grid[role])) {
			state.grid[role] = {};
		}
		state.grid[role][capability] = newValue;

		const key = `${role}|${capability}`;
		state.pendingChanges[key] = { role, capability, granted: newValue };
	}),

	discardChanges: action((state) => {
		state.pendingChanges = {};
		// Note: grid values already mutated optimistically will be restored
		// by the next fetchMatrix() call from the component.
	}),

	clearPendingChanges: action((state) => {
		state.pendingChanges = {};
	}),

	fetchMatrix: thunk(async (actions) => {
		actions.setLoading(true);
		actions.setError(null);
		try {
			const data = await matrixApi.get();
			actions.setData(data);
		} catch (err) {
			actions.setError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),

	saveBulkChanges: thunk(async (actions, _, { getState }) => {
		const { pendingChanges } = getState();
		const changes = Object.values(pendingChanges);

		if (changes.length === 0) {
			return { applied: 0 };
		}

		actions.setSaving(true);
		try {
			const result = await matrixApi.bulkUpdate(changes);
			actions.clearPendingChanges();
			await actions.fetchMatrix();
			return result;
		} finally {
			actions.setSaving(false);
		}
	}),
};

export default matrixModel;
