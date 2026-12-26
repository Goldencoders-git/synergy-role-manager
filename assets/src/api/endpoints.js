import apiClient from './client';

// ---------------------------------------------------------------------
// Roles
// ---------------------------------------------------------------------
export const rolesApi = {
	list: () => apiClient.get('/roles').then((r) => r.data),
	get: (roleKey) => apiClient.get(`/roles/${roleKey}`).then((r) => r.data),
	create: (payload) => apiClient.post('/roles', payload).then((r) => r.data),
	update: (roleKey, payload) => apiClient.put(`/roles/${roleKey}`, payload).then((r) => r.data),
	remove: (roleKey) => apiClient.delete(`/roles/${roleKey}`).then((r) => r.data),
};

// ---------------------------------------------------------------------
// Capabilities (read-only discovery)
// ---------------------------------------------------------------------
export const capabilitiesApi = {
	list: () => apiClient.get('/capabilities').then((r) => r.data),
};

// ---------------------------------------------------------------------
// Permission Matrix
// ---------------------------------------------------------------------
export const matrixApi = {
	get: () => apiClient.get('/matrix').then((r) => r.data),
	bulkUpdate: (changes) => apiClient.post('/matrix/bulk', { changes }).then((r) => r.data),
};

// ---------------------------------------------------------------------
// Source Attribution
// ---------------------------------------------------------------------
export const attributionApi = {
	list: () => apiClient.get('/attribution').then((r) => r.data),
	reconcile: () => apiClient.post('/attribution/reconcile').then((r) => r.data),
	listBaseline: () => apiClient.get('/attribution/baseline').then((r) => r.data),
	addBaselineEntry: (payload) => apiClient.post('/attribution/baseline', payload).then((r) => r.data),
	overrideBaselineEntry: (id, payload) =>
		apiClient.post(`/attribution/baseline/${id}/override`, payload).then((r) => r.data),
};

// ---------------------------------------------------------------------
// Audit Log
// ---------------------------------------------------------------------
export const auditApi = {
	list: (params) => apiClient.get('/audit', { params }).then((r) => r.data),
	get: (id) => apiClient.get(`/audit/${id}`).then((r) => r.data),
	rollback: (id) => apiClient.post(`/audit/${id}/rollback`).then((r) => r.data),
};

// ---------------------------------------------------------------------
// Rule Builder
// ---------------------------------------------------------------------
export const rulesApi = {
	list: () => apiClient.get('/rules').then((r) => r.data),
	get: (id) => apiClient.get(`/rules/${id}`).then((r) => r.data),
	getMeta: () => apiClient.get('/rules/meta').then((r) => r.data),
	create: (payload) => apiClient.post('/rules', payload).then((r) => r.data),
	update: (id, payload) => apiClient.put(`/rules/${id}`, payload).then((r) => r.data),
	remove: (id) => apiClient.delete(`/rules/${id}`).then((r) => r.data),
};

// ---------------------------------------------------------------------
// Role Lifecycle (time-limited role assignments)
// ---------------------------------------------------------------------
export const lifecycleApi = {
	list: (params) => apiClient.get('/lifecycles', { params }).then((r) => r.data),
	users: (search, page = 1, perPage = 50) =>
		apiClient
			.get('/lifecycles/users', { params: { search, page, per_page: perPage } })
			.then((r) => r.data),
	create: (payload) => apiClient.post('/lifecycles', payload).then((r) => r.data),
	renew: (id, payload) => apiClient.post(`/lifecycles/${id}/renew`, payload).then((r) => r.data),
	cancel: (id) => apiClient.delete(`/lifecycles/${id}`).then((r) => r.data),
	events: (id) => apiClient.get(`/lifecycles/${id}/events`).then((r) => r.data),
	sweep: () => apiClient.post('/lifecycles/sweep').then((r) => r.data),
	settings: () => apiClient.get('/lifecycles/settings').then((r) => r.data),
	updateSettings: (payload) => apiClient.put('/lifecycles/settings', payload).then((r) => r.data),
};

// ---------------------------------------------------------------------
// Access Inspector
// ---------------------------------------------------------------------
export const inspectorApi = {
	inspect: (payload) => apiClient.post('/access-inspector', payload).then((r) => r.data),
	compare: (url) => apiClient.post('/access-inspector/compare', { url }).then((r) => r.data),
};

// ---------------------------------------------------------------------
// Permission Simulator (read-only; the server never persists a simulation)
// ---------------------------------------------------------------------
export const simulatorApi = {
	simulate: (payload) => apiClient.post('/simulator', payload).then((r) => r.data),
};

// ---------------------------------------------------------------------
// Settings
// ---------------------------------------------------------------------
export const settingsApi = {
	get: () => apiClient.get('/settings').then((r) => r.data),
	update: (payload) => apiClient.put('/settings', payload).then((r) => r.data),
};
