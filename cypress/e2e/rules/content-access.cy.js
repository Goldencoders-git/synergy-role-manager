/**
 * Content access control, visual rule builder and permission simulator in the
 * REAL WordPress admin (v1.1.6).
 *
 * Everything here runs against the live site through the plugin's own REST
 * API and the rendered React screens, using the credentials already
 * configured in cypress.config.js.
 *
 * Cleanup contract: every rule this spec creates is deleted in afterEach, and
 * the fixture page is deleted in after(). A crashed run can therefore not
 * leave an enforcing content rule behind.
 */
const RULE_NAME = 'E2E content access rule';

// The duplicate suffix is translated by the admin locale, so the copy is
// identified by its id (a new row whose name starts with RULE_NAME), never by
// English wording.
const findCopy = (response, baseId) =>
	(response.body || []).find(
		(row) => Number(row.id) !== Number(baseId) && String(row.rule_name || '').startsWith(RULE_NAME)
	);

const deleteRules = () => {
	cy.restRequest('GET', '/rules').then((response) => {
		(Array.isArray(response.body) ? response.body : [])
			.filter((rule) => String(rule.rule_name || '').startsWith(RULE_NAME))
			.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
	});
};

describe('Content access control and visual rule builder', () => {
	let pageId = null;

	before(() => {
		cy.loginAsAdmin();
		cy.coreRestRequest('POST', '/wp/v2/pages', {
			title: 'E2E content access target',
			status: 'publish',
		}).then((response) => {
			expect(response.status, 'fixture page created').to.be.oneOf([200, 201]);
			pageId = response.body.id;
		});
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		deleteRules();
		cy.visitPluginPage('#/rules');
	});

	afterEach(() => {
		deleteRules();
	});

	after(() => {
		cy.loginAsAdmin();
		if (pageId) {
			cy.coreRestRequest('DELETE', `/wp/v2/pages/${pageId}?force=true`);
		}
	});

	it('creates a content rule with a readable summary and a restriction message', () => {
		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="rule-form-dialog"]').should('be.visible');

		cy.get('[data-testid="rule-name-input"]').type(RULE_NAME);

		// Target: a content type (page) - not a capability.
		cy.get('[data-testid="rule-target-type-root"]').parent().click();
		cy.get('[data-testid="rule-target-type-option-post_type"]').click();
		cy.get('[data-testid="rule-target-value-input"]').type('page');

		// Condition: anonymous visitors only.
		cy.get('[data-testid="add-condition-login_state"]').click();
		cy.get('[data-testid="condition-0-login-state-root"]').parent().click();
		cy.get('[role="option"]').contains(/anonymous|ناشناس/i).click();

		// Action: show a restriction message.
		cy.get('[data-testid="rule-action-select-root"]').parent().click();
		cy.get('[data-testid="rule-action-option-message"]').click();
		cy.get('[data-testid="rule-message-input"]').type('Sign in to read this page.');

		// The readable summary describes the rule before it is saved (the UI
		// runs in the site's admin language, so it is asserted on the stored
		// facts - the target value and the typed message - not on English
		// wording).
		cy.get('[data-testid="rule-summary"]').should('contain.text', 'page');
		cy.get('[data-testid="rule-message-input"]').should('have.value', 'Sign in to read this page.');

		cy.get('[data-testid="submit-rule-form"]').click();
		cy.get('[data-testid="rule-form-dialog"]').should('not.exist');

		cy.get('[data-testid="rules-table"]').contains(RULE_NAME).should('exist');

		// The stored rule really is a content rule with the message action.
		cy.restRequest('GET', '/rules').then((response) => {
			const rule = (response.body || []).find((row) => row.rule_name === RULE_NAME);
			expect(rule, 'stored rule').to.exist;
			expect(rule.target_type).to.eq('post_type');
			expect(rule.target_value).to.eq('page');
			expect(rule.rule_action).to.eq('message');
			expect(rule.action_config.message).to.eq('Sign in to read this page.');
		});
	});

	it('requires a target value before saving a content rule', () => {
		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="rule-name-input"]').type(RULE_NAME);
		cy.get('[data-testid="rule-target-type-root"]').parent().click();
		cy.get('[data-testid="rule-target-type-option-post_type"]').click();
		cy.get('[data-testid="add-condition-login_state"]').click();
		cy.get('[data-testid="submit-rule-form"]').click();

		// Still open, with a field error on the target value.
		cy.get('[data-testid="rule-form-dialog"]').should('be.visible');
		cy.get('[data-testid="rule-target-value-input"]').should('have.attr', 'aria-invalid', 'true');
	});

	it('duplicates a rule as an inactive copy and toggles it off and on', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: RULE_NAME,
			target_type: 'post_type',
			target_value: 'page',
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});
		cy.visitPluginPage('#/rules');

		cy.get('[data-testid="rules-table"]')
			.contains(RULE_NAME)
			.closest('[data-testid^="rule-row-"]')
			.within(() => {
				cy.get('[data-testid^="duplicate-rule-button-"]').click();
			});

		cy.get('[data-testid="rules-table"]')
			.contains(RULE_NAME)
			.closest('[data-testid^="rule-row-"]')
			.invoke('attr', 'data-testid')
			.then((testId) => {
				const baseId = testId.replace('rule-row-', '');

				cy.restRequest('GET', '/rules').then((response) => {
					const copy = findCopy(response, baseId);
					expect(copy, 'copied rule').to.exist;
					expect(Number(copy.is_active), 'copy starts inactive').to.eq(0);
					expect(copy.target_type).to.eq('post_type');
					expect(copy.action_config, 'copy keeps the action config shape').to.be.an('object');

					// The card for the copy is on screen, and its toggle works.
					cy.get(`[data-testid="rule-row-${copy.id}"]`).should('exist');
					cy.get(`[data-testid="toggle-rule-button-${copy.id}"]`).click();

					cy.restRequest('GET', '/rules').then((after) => {
						const toggled = (after.body || []).find((row) => Number(row.id) === Number(copy.id));
						expect(Number(toggled.is_active), 'copy is active after the toggle').to.eq(1);
					});
				});
			});
	});

	it('moves a condition with the reorder controls', () => {
		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="add-condition-time"]').click();
		cy.get('[data-testid="add-condition-login_state"]').click();

		cy.get('[data-testid="condition-0"]').should('have.attr', 'data-condition-type', 'time');
		cy.get('[data-testid="condition-1"]').should('have.attr', 'data-condition-type', 'login_state');

		cy.get('[data-testid="condition-1-move-up"]').click();

		cy.get('[data-testid="condition-0"]').should('have.attr', 'data-condition-type', 'login_state');
		cy.get('[data-testid="condition-1"]').should('have.attr', 'data-condition-type', 'time');
	});

	it('compares current and hypothetical access in the Permission Simulator', () => {
		cy.visitPluginPage('#/simulator');
		cy.get('[data-testid="simulator-readonly-note"]').should('be.visible');

		// First toggle = role (the label is translated by the admin locale).
		cy.get('[data-testid="simulator-subject-type"]').find('button').eq(0).click();
		// `data-testid` sits on the FormControl wrapper here, so the combobox
		// itself is clicked (clicking the wrapper opens nothing).
		cy.get('[data-testid="simulator-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();

		cy.get('[data-testid="simulator-post-id"]').type(String(pageId));

		// Hypothetical: a deny rule for this single page.
		cy.get('[data-testid="simulator-use-rule"]').check({ force: true });
		cy.get('[data-testid="simulator-rule-target-root"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/single content item|محتوای مشخص/i).click();
		cy.get('[data-testid="simulator-rule-target-value"]').type(String(pageId));

		cy.get('[data-testid="simulator-run"]').click();

		cy.get('[data-testid="simulator-current"]', { timeout: 15000 }).should('exist');
		cy.get('[data-testid="simulator-hypothetical"]').should('exist');
		// The card carries the decision as data, so this holds in any admin
		// language: the hypothetical deny rule applies, the stored one does not.
		cy.get('[data-testid="simulator-current"]').should('have.attr', 'data-rule-hypothetical', 'false');
		cy.get('[data-testid="simulator-hypothetical"]')
			.should('have.attr', 'data-rule-hypothetical', 'true')
			.and('have.attr', 'data-decision', 'restricted');
		cy.get('[data-testid="simulator-differences"]').should('exist');
		cy.get('[data-testid="simulator-limitations"]').should('exist');

		// Read-only: no rule was stored by the simulation.
		cy.restRequest('GET', '/rules').then((response) => {
			const hypothetical = (response.body || []).filter((rule) => String(rule.rule_name || '').includes('hypothetical'));
			expect(hypothetical, 'simulation persisted nothing').to.have.length(0);
		});
	});
});
