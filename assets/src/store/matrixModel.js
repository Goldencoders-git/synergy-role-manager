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
		// SRM-1115-016: a refresh (including the post-save refetch) must not
		// overwrite local edits that are still pending — e.g. toggles made
		// while a bulk save was in flight. Re-apply every remaining pending
		// change on top of the authoritative grid.
		Object.values(state.pendingChanges || {}).forEach((change) => {
			const role = change.role;
			if (!state.grid[role] || Array.isArray(state.grid[role])) {
				state.grid[role] = {};
			}
			state.grid[role][change.capability] = change.granted;
		});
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
		// SRM-1115-016: discarding while a save is in flight would race the
		// submitted snapshot and could drop edits made during the save.
		if (state.saving) {
			return;
		}
		state.pendingChanges = {};
		// Note: grid values already mutated optimistically will be restored
		// by the next fetchMatrix() call from the component.
	}),

	clearPendingChanges: action((state) => {
		state.pendingChanges = {};
	}),

	// SRM-1115-016: after a bulk save completes, clear only the entries that
	// were actually submitted and have not been superseded by a newer local
	// toggle while the request was in flight. A key toggled again during the
	// save stays pending (and visible after the refetch overlays it).
	resolvePendingChanges: action((state, submitted) => {
		const remaining = {};
		Object.entries(state.pendingChanges || {}).forEach(([key, change]) => {
			const sent = submitted ? submitted[key] : undefined;
			const unchanged = sent && sent.granted === change.granted;
			if (!unchanged) {
				remaining[key] = change;
			}
		});
		state.pendingChanges = remaining;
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
		// Snapshot the submitted set so newer toggles made while the request
		// is in flight are not discarded when it resolves.
		const submitted = {};
		Object.entries(pendingChanges).forEach(([key, change]) => {
			submitted[key] = { ...change };
		});
		const changes = Object.values(submitted);

		if (changes.length === 0) {
			return { applied: 0 };
		}

		actions.setSaving(true);
		try {
			const result = await matrixApi.bulkUpdate(changes);
			actions.resolvePendingChanges(submitted);
			await actions.fetchMatrix();
			return result;
		} finally {
			actions.setSaving(false);
		}
	}),
};

export default matrixModel;
