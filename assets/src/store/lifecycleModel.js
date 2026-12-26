import { action, thunk } from 'easy-peasy';
import { lifecycleApi } from '../api/endpoints';

/**
 * Time-limited role assignments.
 *
 * Kept separate from the rules store on purpose: a rule decides WHEN a rule is
 * active, an assignment decides HOW LONG a user keeps a role. They are not the
 * same concept and must not share state.
 */
const lifecycleModel = {
	items: [],
	behavior: 'remove_role',
	expiringDays: 7,
	loading: false,
	saving: false,
	settingsSaving: false,
	error: null,

	setItems: action((state, payload) => {
		state.items = payload;
	}),
	setBehavior: action((state, payload) => {
		state.behavior = payload;
	}),
	setExpiringDays: action((state, payload) => {
		state.expiringDays = payload;
	}),
	setLoading: action((state, payload) => {
		state.loading = payload;
	}),
	setSaving: action((state, payload) => {
		state.saving = payload;
	}),
	// SRM-1115-018: settings save is independent from assignment mutations so
	// the Save button tracks its own in-flight request.
	setSettingsSaving: action((state, payload) => {
		state.settingsSaving = payload;
	}),
	setError: action((state, payload) => {
		state.error = payload;
	}),

	fetchAll: thunk(async (actions, params) => {
		actions.setLoading(true);
		actions.setError(null);
		try {
			const data = await lifecycleApi.list(params);
			actions.setItems(data.items || []);
			actions.setBehavior(data.behavior || 'remove_role');
			actions.setExpiringDays(Number(data.expiring_days) || 7);
		} catch (err) {
			actions.setError(err.message);
		} finally {
			actions.setLoading(false);
		}
	}),

	assign: thunk(async (actions, payload) => {
		actions.setSaving(true);
		try {
			const result = await lifecycleApi.create(payload);
			await actions.fetchAll();
			return result;
		} finally {
			actions.setSaving(false);
		}
	}),

	renew: thunk(async (actions, { id, payload }) => {
		actions.setSaving(true);
		try {
			const result = await lifecycleApi.renew(id, payload);
			await actions.fetchAll();
			return result;
		} finally {
			actions.setSaving(false);
		}
	}),

	cancel: thunk(async (actions, id) => {
		actions.setSaving(true);
		try {
			const result = await lifecycleApi.cancel(id);
			await actions.fetchAll();
			return result;
		} finally {
			actions.setSaving(false);
		}
	}),

	runSweep: thunk(async (actions) => {
		const result = await lifecycleApi.sweep();
		await actions.fetchAll();
		return result;
	}),

	updateSettings: thunk(async (actions, payload) => {
		actions.setSettingsSaving(true);
		try {
			const result = await lifecycleApi.updateSettings(payload);
			actions.setBehavior(result.behavior || 'remove_role');
			actions.setExpiringDays(Number(result.expiring_days) || 0);
			return result;
		} finally {
			actions.setSettingsSaving(false);
		}
	}),
};

export default lifecycleModel;
