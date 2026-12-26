describe('Rule Builder', () => {
	const testRuleName = 'Cypress Test Rule';
	const testCapability = 'edit_posts';

	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage('#/rules');
	});

	afterEach(() => {
		// Best-effort cleanup: delete any rule left over with our test name,
		// so failed assertions in one test don't leak state into the next.
		cy.restRequest('GET', '/rules').then((response) => {
			const leftover = (response.body || []).filter((r) => r.rule_name === testRuleName);
			leftover.forEach((r) => cy.restRequest('DELETE', `/rules/${r.id}`));
		});
	});

	it('shows an empty-conditions warning when no condition has been added yet', () => {
		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="rule-form-dialog"]').should('be.visible');
		cy.get('[data-testid="no-conditions-alert"]').should('exist');
	});

	it('creates a rule with a time condition', () => {
		cy.get('[data-testid="add-rule-button"]').click();

		cy.get('[data-testid="rule-name-input"]').type(testRuleName);

		// MUI Autocomplete: the data-testid sits on the rendered text input;
		// the opened options appear in the shared `rule-capability-listbox`
		// as `rule-capability-option-<capability>` items.
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get(`[data-testid="rule-capability-option-${testCapability}"]`).click();

		cy.get('[data-testid="add-condition-time"]').click();
		cy.get('[data-testid="condition-0"]').should('exist');

		cy.get('[data-testid="condition-0-start-time"]').type('09:00');
		cy.get('[data-testid="condition-0-end-time"]').type('18:00');
		cy.get('[data-testid="condition-0-weekday-1"]').click();
		cy.get('[data-testid="condition-0-weekday-2"]').click();

		cy.get('[data-testid="submit-rule-form"]').click();

		cy.get('[data-testid="rule-form-dialog"]').should('not.exist');
		cy.get('[data-testid="rules-table"]').contains(testRuleName).should('exist');
	});

	it('creates a rule with an IP condition', () => {
		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="rule-name-input"]').type(testRuleName);
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get(`[data-testid="rule-capability-option-${testCapability}"]`).click();

		cy.get('[data-testid="add-condition-ip"]').click();
		cy.get('[data-testid="condition-0-ip-list"]').type('192.168.1.1{enter}10.0.0.0/8');

		cy.get('[data-testid="submit-rule-form"]').click();
		cy.get('[data-testid="rules-table"]').contains(testRuleName).should('exist');
	});

	it('creates a rule with a user_meta condition', () => {
		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="rule-name-input"]').type(testRuleName);
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get(`[data-testid="rule-capability-option-${testCapability}"]`).click();

		cy.get('[data-testid="add-condition-user_meta"]').click();
		cy.get('[data-testid="condition-0-meta-key"]').type('department');
		cy.get('[data-testid="condition-0-meta-value"]').type('engineering');

		cy.get('[data-testid="submit-rule-form"]').click();
		cy.get('[data-testid="rules-table"]').contains(testRuleName).should('exist');
	});

	it('creates a rule with an ownership condition', () => {
		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="rule-name-input"]').type(testRuleName);
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get(`[data-testid="rule-capability-option-${testCapability}"]`).click();

		cy.get('[data-testid="add-condition-ownership"]').click();
		cy.get('[data-testid="condition-0"]').should('exist');

		cy.get('[data-testid="submit-rule-form"]').click();
		cy.get('[data-testid="rules-table"]').contains(testRuleName).should('exist');
	});

	it('removing a condition before save leaves the form in the empty state', () => {
		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="add-condition-time"]').click();
		cy.get('[data-testid="condition-0"]').should('exist');

		cy.get('[data-testid="condition-0-remove"]').click();
		cy.get('[data-testid="no-conditions-alert"]').should('exist');
	});

	it('edits an existing rule', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: testRuleName,
			capability_key: testCapability,
			conditions: [{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});
		cy.visitPluginPage('#/rules');

		cy.get('[data-testid="rules-table"]')
			.contains(testRuleName)
			.closest('[data-testid^="rule-row-"]')
			.within(() => {
				cy.get('[data-testid^="edit-rule-button-"]').click();
			});

		cy.get('[data-testid="rule-form-dialog"]').should('be.visible');
		cy.get('[data-testid="rule-name-input"]').should('have.value', testRuleName);

		cy.get('[data-testid="rule-name-input"]').clear().type(`${testRuleName} Updated`);
		cy.get('[data-testid="submit-rule-form"]').click();

		cy.get('[data-testid="rules-table"]').contains(`${testRuleName} Updated`).should('exist');

		// Cleanup uses the updated name since the afterEach hook only
		// matches the original testRuleName.
		cy.restRequest('GET', '/rules').then((response) => {
			const updated = (response.body || []).find((r) => r.rule_name === `${testRuleName} Updated`);
			if (updated) cy.restRequest('DELETE', `/rules/${updated.id}`);
		});
	});

	it('deletes a rule', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: testRuleName,
			capability_key: testCapability,
			conditions: [{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});
		cy.visitPluginPage('#/rules');

		cy.get('[data-testid="rules-table"]')
			.contains(testRuleName)
			.closest('[data-testid^="rule-row-"]')
			.within(() => {
				cy.get('[data-testid^="delete-rule-button-"]').click();
			});

		cy.get('[data-testid="delete-rule-dialog"]').should('be.visible');
		cy.get('[data-testid="confirm-delete-rule-button"]').click();

		cy.get('[data-testid="rules-table"]').contains(testRuleName).should('not.exist');
	});

	it('toggling the active switch off deactivates the rule', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: testRuleName,
			capability_key: testCapability,
			conditions: [{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});
		cy.visitPluginPage('#/rules');

		cy.get('[data-testid="rules-table"]')
			.contains(testRuleName)
			.closest('[data-testid^="rule-row-"]')
			.within(() => {
				cy.get('[data-testid^="edit-rule-button-"]').click();
			});

		cy.get('[data-testid="rule-is-active-switch"]').uncheck({ force: true });
		cy.get('[data-testid="submit-rule-form"]').click();

		// Wait for the save to finish: the dialog only closes after the PUT
		// returns, and this site answers in ~15 s.
		cy.get('[data-testid="rule-form-dialog"]').should('not.exist');

		// Verify against the actual backend state rather than the chip's
		// translated label text, which would break depending on locale.
		cy.restRequest('GET', '/rules').then((response) => {
			const rule = (response.body || []).find((r) => r.rule_name === testRuleName);
			expect(Number(rule.is_active)).to.eq(0);
		});
	});
});
