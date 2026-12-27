import React from 'react';
import { MemoryRouter } from 'react-router-dom';
import DashboardPage from '../../assets/src/pages/DashboardPage';
import i18n from '../../assets/src/i18n';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * SRM-1115-030 regression: each dashboard data source owns its failure state
 * and scoped retry. A failed source must not render as a real zero, must not
 * hide the cards that did load, and the partial-load count must follow the
 * declared source list instead of a hard-coded total.
 */
const API = '/wp-json/synergy-role-manager/v1';

const ROLES = [{ role_key: 'editor', display_name: 'Editor', user_count: 3 }];
const CAPABILITIES = [{ capability_key: 'edit_posts' }];
const RULES = [
	{ id: 1, rule_name: 'Active rule', is_active: true },
	{ id: 2, rule_name: 'Inactive rule', is_active: false },
];
const AUDIT = {
	items: [
		{
			id: 7,
			action_type: 'update_role',
			object_type: 'role',
			object_key: 'editor',
			user_login: 'admin',
			created_at: '2026-01-01 10:00:00',
		},
	],
	total: 1,
	page: 1,
	per_page: 5,
	total_pages: 1,
};

function ok(req, body) {
	req.reply({ statusCode: 200, body });
}

function fail(req, message) {
	req.reply({ statusCode: 500, body: { message } });
}

function interceptSource(path, firstFailureMessage) {
	let calls = 0;
	return cy.intercept('GET', path, (req) => {
		calls += 1;
		if (calls === 1 && firstFailureMessage) {
			fail(req, firstFailureMessage);
			return;
		}
		if (path.includes('/roles')) return ok(req, ROLES);
		if (path.includes('/capabilities')) return ok(req, CAPABILITIES);
		if (path.includes('/rules')) return ok(req, RULES);
		return ok(req, AUDIT);
	});
}

function mountDashboard() {
	cy.mount(
		withProviders(
			<MemoryRouter>
				<DashboardPage />
			</MemoryRouter>,
			{ store: buildTestStore() }
		)
	);
}

describe('Dashboard per-source failures and retries (SRM-1115-030)', () => {
	it('shows a roles failure on its own cards while other sources still render', () => {
		interceptSource(`${API}/roles*`, 'Roles source offline').as('roles');
		interceptSource(`${API}/capabilities*`, null).as('capabilities');
		interceptSource(`${API}/rules`, null).as('rules');
		interceptSource(`${API}/audit*`, null).as('audit');

		mountDashboard();

		cy.get('[data-testid="dashboard-partial-load-warning"]')
			.should('be.visible')
			.and('contain', i18n.t('dashboard.partialLoad', { failed: 1, total: 4 }));

		// Failed roles source: card and distribution panel explain + retry.
		cy.get('[data-testid="dashboard-stat-roles-error"]')
			.should('be.visible')
			.and('contain', 'Roles source offline');
		cy.get('[data-testid="dashboard-stat-roles-value"]').should('not.exist');
		cy.get('[data-testid="dashboard-distribution-error"]')
			.should('be.visible')
			.and('contain', 'Roles source offline');
		cy.get('[data-testid="dashboard-distribution-retry"]').should('be.visible');

		// Sources that loaded keep their real values.
		cy.get('[data-testid="dashboard-stat-capabilities-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-stat-recent-changes-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-stat-active-rules-value"]').should('have.text', '1');
		cy.get('[data-testid="activity-entry-7"]').should('be.visible');

		// Scoped retry only touches the roles source and recovers it.
		cy.get('[data-testid="dashboard-stat-roles-retry"]').click();
		cy.wait('@roles');

		cy.get('[data-testid="dashboard-partial-load-warning"]').should('not.exist');
		cy.get('[data-testid="dashboard-stat-roles-error"]').should('not.exist');
		cy.get('[data-testid="dashboard-stat-roles-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-distribution-error"]').should('not.exist');
		cy.get('[data-testid="distribution-label-editor"]').should('be.visible');
	});

	it('propagates an audit failure to both the stat card and activity card, and recovers on retry', () => {
		interceptSource(`${API}/roles*`, null).as('roles');
		interceptSource(`${API}/capabilities*`, null).as('capabilities');
		interceptSource(`${API}/rules`, null).as('rules');
		interceptSource(`${API}/audit*`, 'Audit source offline').as('audit');

		mountDashboard();

		cy.get('[data-testid="dashboard-partial-load-warning"]')
			.should('be.visible')
			.and('contain', i18n.t('dashboard.partialLoad', { failed: 1, total: 4 }));
		cy.get('[data-testid="dashboard-stat-recent-changes-error"]')
			.should('be.visible')
			.and('contain', 'Audit source offline');
		cy.get('[data-testid="dashboard-activity-error"]')
			.should('be.visible')
			.and('contain', 'Audit source offline');
		cy.get('[data-testid="dashboard-stat-roles-value"]').should('have.text', '1');

		cy.get('[data-testid="dashboard-activity-retry"]').click();
		cy.wait('@audit');

		cy.get('[data-testid="dashboard-partial-load-warning"]').should('not.exist');
		cy.get('[data-testid="dashboard-activity-error"]').should('not.exist');
		cy.get('[data-testid="dashboard-stat-recent-changes-value"]').should('have.text', '1');
		cy.get('[data-testid="activity-entry-7"]').should('be.visible');
	});

	it('shows capabilities and rules failures without disturbing loaded data', () => {
		interceptSource(`${API}/roles*`, null).as('roles');
		interceptSource(`${API}/capabilities*`, 'Capabilities source offline').as('capabilities');
		interceptSource(`${API}/rules`, 'Rules source offline').as('rules');
		interceptSource(`${API}/audit*`, null).as('audit');

		mountDashboard();

		cy.get('[data-testid="dashboard-partial-load-warning"]')
			.should('be.visible')
			.and('contain', i18n.t('dashboard.partialLoad', { failed: 2, total: 4 }));

		cy.get('[data-testid="dashboard-stat-capabilities-error"]')
			.should('be.visible')
			.and('contain', 'Capabilities source offline');
		cy.get('[data-testid="dashboard-stat-capabilities-value"]').should('not.exist');
		cy.get('[data-testid="dashboard-stat-active-rules-error"]')
			.should('be.visible')
			.and('contain', 'Rules source offline');
		cy.get('[data-testid="dashboard-stat-active-rules-value"]').should('not.exist');

		cy.get('[data-testid="dashboard-stat-roles-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-stat-recent-changes-value"]').should('have.text', '1');
		cy.get('[data-testid="distribution-label-editor"]').should('be.visible');

		cy.get('[data-testid="dashboard-stat-capabilities-retry"]').click();
		cy.wait('@capabilities');
		cy.get('[data-testid="dashboard-stat-capabilities-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-partial-load-warning"]')
			.should('contain', i18n.t('dashboard.partialLoad', { failed: 1, total: 4 }));

		cy.get('[data-testid="dashboard-stat-active-rules-retry"]').click();
		cy.wait('@rules');
		cy.get('[data-testid="dashboard-stat-active-rules-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-partial-load-warning"]').should('not.exist');
	});

	it('keeps the all-failed error state driven by the source list and retries every source', () => {
		interceptSource(`${API}/roles*`, 'Roles down').as('roles');
		interceptSource(`${API}/capabilities*`, 'Capabilities down').as('capabilities');
		interceptSource(`${API}/rules`, 'Rules down').as('rules');
		interceptSource(`${API}/audit*`, 'Audit down').as('audit');

		mountDashboard();

		cy.get('[data-testid="error-state"]').should('be.visible').and('contain', 'Roles down');
		cy.get('[data-testid="dashboard-stat-roles"]').should('not.exist');

		cy.get('[data-testid="error-state-retry"]').click();
		cy.wait(['@roles', '@capabilities', '@rules', '@audit']);

		cy.get('[data-testid="error-state"]').should('not.exist');
		cy.get('[data-testid="dashboard-stat-roles-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-stat-capabilities-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-stat-recent-changes-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-stat-active-rules-value"]').should('have.text', '1');
		cy.get('[data-testid="dashboard-partial-load-warning"]').should('not.exist');
	});
});
