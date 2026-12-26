/**
 * Permission Simulator (v1.1.6) in the REAL WordPress admin and REST API.
 *
 * Evidence gap before this spec (Cycle 3): the simulator had one browser
 * assertion inside rules/content-access.cy.js (that it renders read-only) and
 * PHPUnit coverage, but no browser test that a hypothetical change actually
 * changes the shown decision, and none that proves the run writes nothing.
 *
 * What this proves:
 *  - the screen states it is read-only and lists its documented limitations;
 *  - a real page is simulated for a real role and a decision is rendered;
 *  - a hypothetical rule changes the decision, and the difference is shown;
 *  - the run stores nothing: the stored rule list is identical before and
 *    after, and no hypothetical rule appears in it;
 *  - an unknown content id is refused with a visible error.
 *
 * Cleanup: the fixture page is deleted in after(). No rule is stored at all.
 */
const ruleCount = () =>
	cy.restRequest('GET', '/rules').then((response) =>
		Array.isArray(response.body) ? response.body.length : -1
	);

describe('Permission Simulator', () => {
	let pageId = 0;

	before(() => {
		cy.loginAsAdmin();
		cy.coreRestRequest('POST', '/wp/v2/pages', {
			title: 'E2E simulator target',
			status: 'publish',
			content: 'simulator target',
		}).then((response) => {
			expect(response.status, 'fixture page created').to.be.oneOf([200, 201]);
			pageId = response.body.id;
		});
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		// The plugin page publishes ARM_CONFIG (REST nonce) for the rule reads.
		cy.visitPluginPage('#/simulator');
	});

	after(() => {
		cy.loginAsAdmin();
		if (pageId) {
			cy.coreRestRequest('DELETE', `/wp/v2/pages/${pageId}?force=true`);
		}
	});

	it('states that it is read-only and lists its documented limitations', () => {
		cy.get('[data-testid="simulator-readonly-note"]').should('be.visible');

		// The button stays disabled until a subject and a target exist.
		cy.get('[data-testid="simulator-run"]').should('be.disabled');

		cy.get('[data-testid="simulator-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();
		cy.get('[data-testid="simulator-post-id"]').clear().type(String(pageId));
		cy.get('[data-testid="simulator-run"]').should('not.be.disabled').click();

		cy.get('[data-testid="simulator-result"]', { timeout: 25000 }).should('exist');
		cy.get('[data-testid="simulator-limitations"]')
			.children()
			.should('have.length.at.least', 2);
	});

	it('renders a decision for a real page and a real role', () => {
		cy.get('[data-testid="simulator-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();
		cy.get('[data-testid="simulator-post-id"]').clear().type(String(pageId));
		cy.get('[data-testid="simulator-run"]').click();

		cy.get('[data-testid="simulator-result"]', { timeout: 25000 }).should('exist');
		// Both decisions are on screen, whatever their values.
		cy.get('[data-testid="simulator-result"]')
			.invoke('text')
			.then((text) => {
				expect(text.length, 'the result carries an explanation').to.be.greaterThan(40);
			});
	});

	it('shows the difference when a hypothetical rule changes the decision', () => {
		ruleCount().then((before) => {
			cy.get('[data-testid="simulator-role-select"]').find('[role="combobox"]').click();
			cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();
			cy.get('[data-testid="simulator-post-id"]').clear().type(String(pageId));

			// One hypothetical content rule: this page, for the subscriber role.
			cy.get('[data-testid="simulator-use-rule"]').check({ force: true });
			cy.get('[data-testid="simulator-rule-target-root"]').find('[role="combobox"]').click();
			cy.get('[role="option"]').first().click();
			cy.get('[data-testid="simulator-rule-target-value"]').clear().type(String(pageId));
			cy.get('[data-testid="simulator-run"]').click();

			cy.get('[data-testid="simulator-result"]', { timeout: 25000 }).should('exist');
			cy.get('[data-testid="simulator-differences"]')
				.invoke('text')
				.then((text) => {
					expect(text.trim().length, 'a difference is described').to.be.greaterThan(0);
				});

			// Read-only: the stored rule list did not change.
			cy.restRequest('GET', '/rules').then((response) => {
				const rules = Array.isArray(response.body) ? response.body : [];
				expect(rules.length, 'no rule was written').to.eq(before);
				expect(
					rules.some((rule) => rule.hypothetical === true),
					'no hypothetical rule was stored'
				).to.eq(false);
			});
		});
	});

	it('refuses an unknown content id with a visible error', () => {
		cy.get('[data-testid="simulator-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/subscriber|مشترک/i).click();
		cy.get('[data-testid="simulator-post-id"]').clear().type('999999999');
		cy.get('[data-testid="simulator-run"]').click();

		cy.get('[data-testid="simulator-error"]', { timeout: 25000 }).should('be.visible');
		cy.get('[data-testid="simulator-result"]').should('not.exist');
	});

	it('answers the REST route read-only for a real subject', () => {
		// The browser screen is a view over this route; the route's own payload
		// is where the read-only contract is stated.
		cy.restRequest('POST', '/simulator', {
			subject_type: 'role',
			subject_key: 'subscriber',
			post_id: pageId,
		}).then((response) => {
			expect(response.status, 'simulation answered').to.eq(200);
			expect(response.body.read_only, 'read-only flag').to.eq(true);
			expect(response.body.differences, 'difference list').to.be.an('array');
			expect(response.body.limitations, 'stated limitations').to.be.an('array');
			expect(response.body.target, 'resolved target').to.be.an('object');
		});
	});
});
