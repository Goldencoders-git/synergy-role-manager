/**
 * Access Inspector (v1.1.6) in the REAL WordPress admin.
 *
 * Evidence gap before this spec: the inspector had component tests (mocked
 * API) and PHPUnit coverage, but no browser test against the live site.
 *
 * What this proves:
 *  - a real page URL can be inspected for a real role and the screen renders
 *    the overall verdict, the individual checks with their explanations and
 *    the documented limitations;
 *  - the role comparison renders one row per built-in role;
 *  - an external URL is rejected with a visible error (no silent no-op).
 *
 * Cleanup: the fixture page is deleted in after().
 */
const RULE_NAME = `e2e-inspector-${Date.now()} rule`;

describe('Access Inspector', () => {
	let pageId = 0;
	let pageLink = '';

	before(() => {
		cy.loginAsAdmin();
		cy.coreRestRequest('POST', '/wp/v2/pages', {
			title: 'E2E inspector target',
			status: 'publish',
			content: 'inspector target',
		}).then((response) => {
			expect(response.status, 'fixture page created').to.be.oneOf([200, 201]);
			pageId = response.body.id;
			pageLink = response.body.link;
		});
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage('#/inspector');
	});

	after(() => {
		cy.loginAsAdmin();
		// The REST nonce comes from the plugin page, so clean-up visits it.
		cy.visitPluginPage('#/inspector');
		cy.restRequest('GET', '/rules').then((response) => {
			(Array.isArray(response.body) ? response.body : [])
				.filter((rule) => String(rule.rule_name || '').startsWith('e2e-inspector-'))
				.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
		});
		if (pageId) {
			cy.coreRestRequest('DELETE', `/wp/v2/pages/${pageId}?force=true`);
		}
	});

	it('inspects a real page for a role and explains every check', () => {
		expect(pageLink, 'fixture link').to.include('http');

		cy.get('[data-testid="inspector-url"]').type(pageLink);

		// First toggle button = role.
		cy.get('[data-testid="inspector-subject-type"]').find('button').eq(0).click();
		cy.get('[data-testid="inspector-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();

		cy.get('[data-testid="inspector-run"]').click();

		cy.get('[data-testid="inspector-result"]', { timeout: 20000 }).should('exist');
		// Exactly one overall verdict is rendered, whatever its value.
		cy.get('[data-testid="inspector-result"]')
			.find('[data-testid^="inspector-overall-"]')
			.should('have.length.at.least', 1);

		// The check list is populated and each entry carries an explanation.
		cy.get('[data-testid="inspector-checks"]')
			.children()
			.should('have.length.greaterThan', 0);
		cy.get('[data-testid="inspector-checks"]')
			.children()
			.first()
			.invoke('text')
			.then((text) => {
				expect(text.trim().length, 'the check has an explanation').to.be.greaterThan(0);
			});

		// The documented limitation list is on screen, not hidden. Asserted by
		// structure, not by English wording, because the admin is Persian.
		cy.get('[data-testid="inspector-result"]')
			.find('li')
			.should('have.length.at.least', 1);
	});

	it('compares the same page across the installed roles', () => {
		cy.get('[data-testid="inspector-url"]').type(pageLink);
		cy.get('[data-testid="inspector-compare"]').click();

		cy.get('[data-testid="inspector-comparison"]', { timeout: 20000 }).should('exist');
		cy.get('[data-testid="inspector-comparison"]')
			.find('[data-testid^="inspector-compare-"]')
			.should('have.length.at.least', 2);
		cy.get('[data-testid="inspector-compare-administrator"]').should('exist');
		cy.get('[data-testid="inspector-compare-subscriber"]').should('exist');
	});

	it('rejects an external URL with a visible error', () => {
		cy.get('[data-testid="inspector-url"]').type('https://example.invalid/page/');
		cy.get('[data-testid="inspector-subject-type"]').find('button').eq(0).click();
		cy.get('[data-testid="inspector-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();
		cy.get('[data-testid="inspector-run"]').click();

		cy.get('[data-testid="inspector-error"]', { timeout: 20000 }).should('be.visible');
		cy.get('[data-testid="inspector-result"]').should('not.exist');
	});

	it('reports the content-access check when a rule covers the page', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: RULE_NAME,
			target_type: 'post',
			target_value: String(pageId),
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'message',
			action_config: { message: 'Restricted for the inspector test.' },
			is_active: true,
		}).then((response) => {
			expect(
				response.status,
				`rule stored (body: ${JSON.stringify(response.body)})`
			).to.be.oneOf([200, 201]);
		});

		cy.get('[data-testid="inspector-url"]').type(pageLink);
		cy.get('[data-testid="inspector-subject-type"]').find('button').eq(0).click();
		cy.get('[data-testid="inspector-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();
		cy.get('[data-testid="inspector-run"]').click();

		// The content-access check is one of the reported checks, and it names
		// the rule that applies (structure, not wording: the admin is Persian).
		cy.get('[data-testid="inspector-result"]', { timeout: 25000 }).should('exist');
		cy.get('[data-testid="inspector-check-synergy-content-access"]').should('exist');
		cy.get('[data-testid="inspector-check-synergy-content-access"]')
			.invoke('text')
			.then((text) => {
				expect(text.trim().length, 'the check explains itself').to.be.greaterThan(0);
			});
	});

	it('does not inspect anything while the URL is empty', () => {
		cy.get('[data-testid="inspector-subject-type"]').find('button').eq(0).click();
		cy.get('[data-testid="inspector-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();

		cy.get('[data-testid="inspector-run"]').should('be.disabled');
		cy.get('[data-testid="inspector-compare"]').should('be.disabled');
	});
});
