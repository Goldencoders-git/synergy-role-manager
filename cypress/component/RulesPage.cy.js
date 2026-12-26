import React from 'react';
import { SnackbarProvider } from 'notistack';
import RulesPage from '../../assets/src/pages/RulesPage';
import i18n from '../../assets/src/i18n';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * SRM-1115-015 regression coverage: reorder operates on the visible
 * (filtered) list, compensates a partial two-write swap, reconciles with the
 * server and locks all mutating controls while a mutation is in flight.
 */

const API = '/wp-json/synergy-role-manager/v1';

function setLicense(active, status) {
	cy.window().then((win) => {
		win.ARM_CONFIG = Object.assign({}, win.ARM_CONFIG, {
			licenseActive: active,
			licenseStatus: status,
		});
	});
}

function makeRule(id, name, targetType, priority) {
	return {
		id,
		rule_name: name,
		description: '',
		target_type: targetType,
		target_value: targetType === 'capability' ? 'edit_posts' : 'post',
		capability_key: targetType === 'capability' ? 'edit_posts' : '',
		role_key: '',
		match_logic: 'AND',
		rule_action: 'deny',
		action_config: {},
		priority,
		is_active: 1,
		conditions: [],
	};
}

function mountRulesPage() {
	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={4}>
				<RulesPage />
			</SnackbarProvider>,
			{ store: buildTestStore() }
		)
	);
}

// Cypress only retries assertions when the query is part of the same command
// chain; a `.then()` helper returns a static array snapshot, so assert inside
// `.should(($rows) => ...)` on the live query instead.
function expectRowOrder(expected) {
	cy.get('[data-testid="rules-list"] [data-testid^="rule-row-"]').should(($rows) => {
		expect([...$rows].map((el) => el.getAttribute('data-testid'))).to.deep.equal(expected);
	});
}

function selectCapabilityFilter() {
	cy.get('[data-testid="rules-target-filter-root"]')
		.parents('.MuiFormControl-root')
		.find('.MuiSelect-select')
		.click();
	cy.contains('[role="option"]', i18n.t('contentAccess.targetTypes.capability')).click();
}

describe('<RulesPage /> - filtered reorder and atomicity (SRM-1115-015)', () => {
	beforeEach(() => {
		setLicense(true, 'active');
		cy.intercept('GET', `${API}/roles*`, { statusCode: 200, body: [] });
		cy.intercept('GET', `${API}/capabilities*`, { statusCode: 200, body: [] });
	});

	it('moves a visible rule against its visible neighbour, never a hidden rule', () => {
		const serverRules = [
			makeRule(1, 'Capability one', 'capability', 10),
			makeRule(2, 'Hidden content type rule', 'post_type', 20),
			makeRule(3, 'Capability two', 'capability', 30),
			makeRule(4, 'Capability three', 'capability', 40),
		];
		const puts = [];
		const sorted = () =>
			serverRules.slice().sort((a, b) => a.priority - b.priority || a.id - b.id);

		cy.intercept('GET', `${API}/rules`, (req) => {
			req.reply({ statusCode: 200, body: sorted() });
		}).as('getRules');
		cy.intercept('PUT', `${API}/rules/*`, (req) => {
			const id = Number(String(req.url).split('/').pop());
			puts.push({ id, priority: Number(req.body.priority) });
			const rule = serverRules.find((item) => item.id === id);
			if (rule) {
				rule.priority = Number(req.body.priority);
			}
			req.reply({ statusCode: 200, body: { id } });
		});

		mountRulesPage();
		cy.wait('@getRules');

		selectCapabilityFilter();
		expectRowOrder(['rule-row-1', 'rule-row-3', 'rule-row-4']);

		cy.get('[data-testid="rule-move-down-1"]').click();

		cy.wrap(null).should(() => {
			expect(puts).to.deep.equal([
				{ id: 1, priority: 30 },
				{ id: 3, priority: 10 },
			]);
		});
		expectRowOrder(['rule-row-3', 'rule-row-1', 'rule-row-4']);
		cy.then(() => {
			expect(serverRules.find((r) => r.id === 2).priority, 'hidden rule untouched').to.eq(20);
		});
	});

	it('moves the last visible rule up against its visible neighbour, not the hidden one', () => {
		const serverRules = [
			makeRule(1, 'Capability one', 'capability', 10),
			makeRule(2, 'Hidden content type rule', 'post_type', 20),
			makeRule(3, 'Capability two', 'capability', 30),
		];
		const puts = [];
		const sorted = () =>
			serverRules.slice().sort((a, b) => a.priority - b.priority || a.id - b.id);

		cy.intercept('GET', `${API}/rules`, (req) => {
			req.reply({ statusCode: 200, body: sorted() });
		}).as('getRules');
		cy.intercept('PUT', `${API}/rules/*`, (req) => {
			const id = Number(String(req.url).split('/').pop());
			puts.push({ id, priority: Number(req.body.priority) });
			const rule = serverRules.find((item) => item.id === id);
			if (rule) {
				rule.priority = Number(req.body.priority);
			}
			req.reply({ statusCode: 200, body: { id } });
		});

		mountRulesPage();
		cy.wait('@getRules');
		selectCapabilityFilter();
		expectRowOrder(['rule-row-1', 'rule-row-3']);

		// Visible index 1 (rule 3): up must swap with visible rule 1, not
		// hidden rule 2 that sits immediately before rule 3 in the full list.
		cy.get('[data-testid="rule-move-up-3"]').click();

		cy.wrap(null).should(() => {
			expect(puts).to.deep.equal([
				{ id: 3, priority: 10 },
				{ id: 1, priority: 30 },
			]);
		});
		expectRowOrder(['rule-row-3', 'rule-row-1']);
		cy.then(() => {
			expect(serverRules.find((r) => r.id === 2).priority, 'hidden rule untouched').to.eq(20);
		});
	});

	it('rolls back the first priority write when the second update fails and refreshes from the server', () => {
		const serverRules = [
			makeRule(1, 'Capability one', 'capability', 10),
			makeRule(2, 'Hidden content type rule', 'post_type', 20),
			makeRule(3, 'Capability two', 'capability', 30),
		];
		const puts = [];
		const sorted = () =>
			serverRules.slice().sort((a, b) => a.priority - b.priority || a.id - b.id);

		cy.intercept('GET', `${API}/rules`, (req) => {
			req.reply({ statusCode: 200, body: sorted() });
		}).as('getRules');
		cy.intercept('PUT', `${API}/rules/*`, (req) => {
			const id = Number(String(req.url).split('/').pop());
			puts.push({ id, priority: Number(req.body.priority) });
			if (id === 3) {
				req.reply({ statusCode: 500, body: { message: 'second update failed' } });
				return;
			}
			const rule = serverRules.find((item) => item.id === id);
			if (rule) {
				rule.priority = Number(req.body.priority);
			}
			req.reply({ statusCode: 200, body: { id } });
		});

		mountRulesPage();
		cy.wait('@getRules');
		selectCapabilityFilter();
		expectRowOrder(['rule-row-1', 'rule-row-3']);

		cy.get('[data-testid="rule-move-down-1"]').click();

		cy.wrap(null).should(() => {
			expect(puts).to.deep.equal([
				{ id: 1, priority: 30 },
				{ id: 3, priority: 10 },
				{ id: 1, priority: 10 },
			]);
		});
		// No half-applied priority: the stored order is back to the original.
		cy.then(() => {
			expect(serverRules.find((r) => r.id === 1).priority).to.eq(10);
			expect(serverRules.find((r) => r.id === 2).priority).to.eq(20);
			expect(serverRules.find((r) => r.id === 3).priority).to.eq(30);
		});
		expectRowOrder(['rule-row-1', 'rule-row-3']);
		cy.contains(i18n.t('rules.reorderRolledBack')).should('be.visible');
	});

	it('reports a failed compensation and still refreshes the list', () => {
		const serverRules = [
			makeRule(1, 'Capability one', 'capability', 10),
			makeRule(3, 'Capability two', 'capability', 30),
		];
		let putCalls = 0;

		cy.intercept('GET', `${API}/rules`, (req) => {
			req.reply({ statusCode: 200, body: serverRules });
		}).as('getRules');
		cy.intercept('PUT', `${API}/rules/*`, (req) => {
			putCalls += 1;
			const id = Number(String(req.url).split('/').pop());
			if (putCalls === 1) {
				serverRules[0].priority = 30; // first write applied
				req.reply({ statusCode: 200, body: { id } });
				return;
			}
			// second write and compensation both fail
			req.reply({ statusCode: 500, body: { message: 'storage down' } });
		});

		mountRulesPage();
		cy.wait('@getRules');
		cy.get('[data-testid="rule-move-down-1"]').click();

		cy.contains(i18n.t('rules.reorderRollbackFailed')).should('be.visible');
		cy.wrap(null).should(() => {
			expect(putCalls).to.eq(3);
		});
		// Refetched server state (rule 1 is now priority 30) is rendered.
		expectRowOrder(['rule-row-1', 'rule-row-3']);
	});

	it('disables every mutating control while a reorder is in flight', () => {
		const serverRules = [
			makeRule(1, 'Capability one', 'capability', 10),
			makeRule(3, 'Capability two', 'capability', 30),
		];

		cy.intercept('GET', `${API}/rules`, (req) => {
			req.reply({ statusCode: 200, body: serverRules });
		}).as('getRules');
		cy.intercept('PUT', `${API}/rules/*`, (req) => {
			const id = Number(String(req.url).split('/').pop());
			const rule = serverRules.find((item) => item.id === id);
			if (rule) {
				rule.priority = Number(req.body.priority);
			}
			// Hold both writes long enough for the disabled-state assertions.
			req.reply({ statusCode: 200, body: { id }, delay: 2500 });
		});

		mountRulesPage();
		cy.wait('@getRules');

		cy.get('[data-testid="rule-move-down-1"]').click();

		cy.get('[data-testid="rule-move-down-1"]').should('be.disabled');
		cy.get('[data-testid="toggle-rule-button-1"]').should('be.disabled');
		cy.get('[data-testid="duplicate-rule-button-1"]').should('be.disabled');
		cy.get('[data-testid="edit-rule-button-1"]').should('be.disabled');
		cy.get('[data-testid="delete-rule-button-1"]').should('be.disabled');
		cy.get('[data-testid="add-rule-button"]').should('be.disabled');

		cy.get('[data-testid="duplicate-rule-button-1"]', { timeout: 8000 }).should('not.be.disabled');
		cy.get('[data-testid="add-rule-button"]').should('not.be.disabled');
	});
});

describe('<RulesPage /> - unlicensed mount does not fetch management data (SRM-1115-015)', () => {
	it('skips the license-gated rules/roles/capabilities requests while inactive', () => {
		let ruleListCalls = 0;
		cy.intercept('GET', `${API}/rules*`, (req) => {
			ruleListCalls += 1;
			req.reply({ statusCode: 403, body: { message: 'license required' } });
		});
		cy.intercept('GET', `${API}/roles*`, { statusCode: 403, body: {} });
		cy.intercept('GET', `${API}/capabilities*`, { statusCode: 403, body: {} });
		setLicense(false, 'inactive');

		mountRulesPage();
		cy.get('[data-testid="license-locked-notice"]').should('be.visible');
		cy.wait(150);
		cy.then(() => {
			expect(ruleListCalls, 'no doomed rules fetch while unlicensed').to.eq(0);
		});
		cy.get('[data-testid="error-state"]').should('not.exist');
	});
});
