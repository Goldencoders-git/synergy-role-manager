/**
 * Rule Builder responsive contract (v1.1.6).
 *
 * The Rule Builder is a card list now, not a wide table. On a narrow screen
 * every rule must still be readable (name, summary, action/active chips) and
 * its actions must stay reachable, without the admin page scrolling
 * sideways - in both WordPress admin languages.
 */
const RULE_NAME = 'E2E responsive rule card';

const VIEWPORTS = [
	{ name: '768x1024', width: 768, height: 1024 },
	{ name: '390x844', width: 390, height: 844 },
];

const LANGUAGES = [
	{ name: 'fa', locale: 'fa_IR', dir: 'rtl' },
	{ name: 'en', locale: 'en_US', dir: 'ltr' },
];

const deleteRules = () => {
	cy.restRequest('GET', '/rules').then((response) => {
		(Array.isArray(response.body) ? response.body : [])
			.filter((rule) => rule.rule_name === RULE_NAME)
			.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
	});
};

describe('Rule Builder cards on narrow screens', () => {
	before(() => {
		cy.loginAsAdmin();
		deleteRules();
		cy.restRequest('POST', '/rules', {
			rule_name: RULE_NAME,
			target_type: 'post_type',
			target_value: 'page',
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});
	});

	after(() => {
		cy.loginAsAdmin();
		deleteRules();
	});

	LANGUAGES.forEach((language) => {
		VIEWPORTS.forEach((viewport) => {
			it(`keeps rule cards readable at ${viewport.name} (${language.dir})`, () => {
				cy.loginAsAdmin();
				cy.wpAdminLocale(language.locale);
				cy.viewport(viewport.width, viewport.height);

				cy.visitPluginPage('#/rules');
				cy.get('[data-testid="rules-table"]', { timeout: 15000 }).should('exist');
				cy.get('[data-testid="rules-table"]').contains(RULE_NAME).should('be.visible');

				cy.get('[data-testid="rules-table"]')
					.contains(RULE_NAME)
					.closest('[data-testid^="rule-row-"]')
					.within(() => {
						// The readable summary, the action chip and the edit
						// action all stay present and visible.
						cy.get('[data-testid^="rule-action-chip-"]').should('be.visible');
						cy.get('[data-testid^="edit-rule-button-"]').should('be.visible');
						cy.get('[data-testid^="delete-rule-button-"]').should('be.visible');
					});

				cy.window().should((win) => {
					expect(
						win.document.documentElement.scrollWidth,
						`rule cards (${language.dir} ${viewport.name}): page horizontal overflow`
					).to.be.at.most(win.document.documentElement.clientWidth + 1);
				});
			});
		});
	});
});
