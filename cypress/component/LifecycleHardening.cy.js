import React from 'react';
import { SnackbarProvider } from 'notistack';
import LifecyclePage from '../../assets/src/pages/LifecyclePage';
import i18n from '../../assets/src/i18n';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * SRM-1115-018 regression coverage:
 *  - paginated + server-searchable user picker (>20 users, load more, search)
 *  - user-load failure is visible and retryable
 *  - dialog state resets on close/reopen
 *  - settings save owns its saving state and surfaces errors
 *  - sweep result includes failed/locked counts
 *  - refetch errors stay visible when stale rows exist
 */

const API = '/wp-json/synergy-role-manager/v1';

function makeUsers(count) {
	return Array.from({ length: count }, (_, idx) => {
		const id = idx + 1;
		return { id, user_login: `user${id}`, display_name: `User ${id}` };
	});
}

function makeAssignments() {
	return [
		{
			id: 1,
			user_id: 5,
			user_login: 'user5',
			display_name: 'User Five',
			role_key: 'editor',
			role_name: 'Editor',
			status: 'active',
			expires_at: '2026-12-31 20:29:59',
			expires_local: '2026-12-31 23:59',
			days_left: 22,
			renewal_count: 0,
		},
	];
}

function replyUsersPage(req, dataset) {
	const url = new URL(req.url);
	const search = (url.searchParams.get('search') || '').toLowerCase();
	const page = Number(url.searchParams.get('page') || 1);
	const perPage = Number(url.searchParams.get('per_page') || 50);
	const filtered = search
		? dataset.filter(
				(u) =>
					u.user_login.toLowerCase().includes(search) ||
					u.display_name.toLowerCase().includes(search)
			)
		: dataset;
	const start = (page - 1) * perPage;
	const items = filtered.slice(start, start + perPage);
	req.reply({
		statusCode: 200,
		body: {
			items,
			total: filtered.length,
			page,
			per_page: perPage,
			pages: perPage > 0 ? Math.ceil(filtered.length / perPage) : 0,
			has_more: start + items.length < filtered.length,
		},
	});
}

function mountLifecycle() {
	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={4}>
				<LifecyclePage />
			</SnackbarProvider>,
			{ store: buildTestStore() }
		)
	);
}

function stubCore({ users = makeUsers(3), assignments = makeAssignments() } = {}) {
	cy.intercept('GET', `${API}/roles*`, {
		statusCode: 200,
		body: [{ role_key: 'editor', display_name: 'Editor' }],
	});
	cy.intercept('GET', `${API}/lifecycles/users*`, (req) => replyUsersPage(req, users));
	cy.intercept('GET', `${API}/lifecycles*`, {
		statusCode: 200,
		body: { items: assignments, behavior: 'remove_role', expiring_days: 7 },
	});
}

function openCreateDialog() {
	cy.get('[data-testid="lifecycle-add-button"]').click();
	cy.get('[data-testid="lifecycle-create-dialog"]').should('be.visible');
}

function userInput() {
	return cy.get('[data-testid="lifecycle-user-select"]').find('input');
}

describe('LifecyclePage - paginated user picker (SRM-1115-018)', () => {
	beforeEach(() => stubCore({ users: makeUsers(60) }));

	it('loads the next page and searches server-side to find users past the first page', () => {
		const requests = [];
		cy.intercept('GET', `${API}/lifecycles/users*`, (req) => {
			const url = new URL(req.url);
			requests.push({
				search: url.searchParams.get('search'),
				page: Number(url.searchParams.get('page') || 1),
			});
			replyUsersPage(req, makeUsers(60));
		});

		mountLifecycle();
		openCreateDialog();
		userInput().click();

		// First page is 50 users; user 51+ is not loaded yet.
		cy.contains('[role="option"]', 'User 1 (user1)').should('be.visible');
		cy.get('[role="option"]').should('have.length', 50);
		cy.contains('[role="option"]', 'User 51 (user51)').should('not.exist');

		// Close the options popup so it no longer covers the load-more button.
		userInput().type('{esc}');
		cy.get('[role="option"]').should('not.exist');

		// Load more appends page 2.
		cy.get('[data-testid="lifecycle-users-load-more"]').click();
		userInput().click();
		cy.get('[role="option"]').should('have.length', 60);
		cy.contains('[role="option"]', 'User 51 (user51)').should('exist');

		// Typing searches server-side and finds a user beyond page 1.
		userInput().clear().type('user6');
		cy.contains('[role="option"]', 'User 60 (user60)').should('exist');
		// The filtered response replaces the 60 loaded users with only the
		// server-side matches, proving the debounced search request landed.
		cy.contains('[role="option"]', 'User 1 (user1)').should('not.exist');
		cy.then(() => {
			expect(requests.some((r) => r.page === 2), 'page 2 requested').to.eq(true);
			expect(
				requests.some((r) => r.search === 'user6' && r.page === 1),
				'server-side search requested'
			).to.eq(true);
		});
	});
});

describe('LifecyclePage - user picker error handling and reset (SRM-1115-018)', () => {
	it('shows a load error with retry and recovers when retry succeeds', () => {
		let fail = true;
		cy.intercept('GET', `${API}/roles*`, { statusCode: 200, body: [] });
		cy.intercept('GET', `${API}/lifecycles*`, {
			statusCode: 200,
			body: { items: [], behavior: 'remove_role', expiring_days: 7 },
		});
		cy.intercept('GET', `${API}/lifecycles/users*`, (req) => {
			if (fail) {
				req.reply({ statusCode: 500, body: { message: 'User lookup failed' } });
			} else {
				replyUsersPage(req, [
					{ id: 5, user_login: 'user5', display_name: 'User Five' },
				]);
			}
		});

		mountLifecycle();
		openCreateDialog();

		cy.get('[data-testid="lifecycle-users-error"]')
			.should('be.visible')
			.and('contain', 'User lookup failed');

		cy.then(() => {
			fail = false;
		});
		cy.get('[data-testid="lifecycle-users-retry"]').click();
		cy.get('[data-testid="lifecycle-users-error"]').should('not.exist');
		userInput().click();
		cy.contains('[role="option"]', 'User Five (user5)').should('be.visible');
	});

	it('resets every draft field when the dialog closes and reopens', () => {
		stubCore();
		mountLifecycle();
		openCreateDialog();

		// Populate the draft: select user, select role, switch to date mode.
		userInput().click();
		cy.contains('[role="option"]', 'User 1 (user1)').click();
		cy.get('[data-testid="lifecycle-role-select"]').find('[role="combobox"]').click();
		cy.contains('[role="option"]', 'Editor').click();
		cy.get('[data-testid="lifecycle-mode-select"]').find('[role="combobox"]').click();
		cy.contains('[role="option"]', i18n.t('lifecycle.modeDate')).click();
		cy.get('[data-testid="lifecycle-date-input"]').find('input').type('2027-01-20');
		cy.get('[data-testid="lifecycle-create-submit"]').should('not.be.disabled');

		// Cancel closes the dialog; reopening must start clean.
		cy.contains('[data-testid="lifecycle-create-dialog"] button', i18n.t('common.cancel')).click();
		cy.get('[data-testid="lifecycle-create-dialog"]').should('not.exist');

		openCreateDialog();
		userInput().should('have.value', '');
		cy.get('[data-testid="lifecycle-mode-select"]').should(
			'contain',
			i18n.t('lifecycle.modeDuration')
		);
		cy.get('[data-testid="lifecycle-duration-input"]').find('input').should('have.value', '30');
		cy.get('[data-testid="lifecycle-create-submit"]').should('be.disabled');
	});
});

describe('LifecyclePage - settings saving and sweep feedback (SRM-1115-018)', () => {
	it('disables Save while settings are saving and surfaces a save failure', () => {
		stubCore();
		cy.intercept('PUT', `${API}/lifecycles/settings`, (req) => {
			req.reply({
				statusCode: 500,
				body: { message: 'Settings write failed' },
				delay: 1500,
			});
		});

		mountLifecycle();
		cy.get('[data-testid="lifecycle-save-settings"]').should('not.be.disabled').click();
		cy.get('[data-testid="lifecycle-save-settings"]').should('be.disabled');

		cy.contains('Settings write failed', { timeout: 8000 }).should('be.visible');
		cy.get('[data-testid="lifecycle-save-settings"]').should('not.be.disabled');
	});

	it('reports failed and locked sweep counts, and keeps refetch errors visible over stale rows', () => {
		let listFails = false;
		cy.intercept('GET', `${API}/roles*`, { statusCode: 200, body: [] });
		cy.intercept('GET', `${API}/lifecycles*`, (req) => {
			if (listFails) {
				req.reply({ statusCode: 500, body: { message: 'Refresh failed' } });
				return;
			}
			req.reply({
				statusCode: 200,
				body: { items: makeAssignments(), behavior: 'remove_role', expiring_days: 7 },
			});
		});
		cy.intercept('POST', `${API}/lifecycles/sweep`, {
			statusCode: 200,
			body: { expired: 1, restored: 0, skipped: 2, failed: 3, locked: true },
		});

		mountLifecycle();
		cy.get('[data-testid="lifecycle-row-1"]').should('be.visible');

		cy.then(() => {
			listFails = true;
		});
		cy.get('[data-testid="lifecycle-run-sweep"]').click();

		cy.contains(
			i18n.t('lifecycle.sweepResult', { expired: 1, skipped: 2, failed: 3 })
		).should('be.visible');
		cy.contains(i18n.t('lifecycle.sweepLocked')).should('be.visible');

		// Refetch after the sweep failed, but the stale row remains visible and
		// the failure is surfaced instead of silently disappearing.
		cy.get('[data-testid="lifecycle-error-banner"]')
			.should('be.visible')
			.and('contain', 'Refresh failed');
		cy.get('[data-testid="lifecycle-row-1"]').should('be.visible');
		cy.get('[data-testid="lifecycle-error-retry"]').should('be.visible');
	});
});
