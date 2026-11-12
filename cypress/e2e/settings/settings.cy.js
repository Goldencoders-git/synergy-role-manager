describe('Settings', () => {
	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage('#/settings');
	});

	afterEach(() => {
		// Restore default settings so this spec never leaves the site in a
		// state that could affect other specs (e.g. backtrace tracking
		// disabled would silently break the matrix attribution tests).
		cy.restRequest('PUT', '/settings', {
			backtrace_log_retention_days: 30,
			snapshot_retention_days: 90,
			enable_backtrace_tracking: true,
		});
	});

	it('loads current settings from the server', () => {
		cy.get('[data-testid="settings-backtrace-retention-input"]').should('have.value', '30');
		cy.get('[data-testid="settings-snapshot-retention-input"]').should('have.value', '90');
		cy.get('[data-testid="settings-enable-backtrace-switch"]').should('be.checked');
	});

	it('updates the retention values and persists them after reload', () => {
		cy.get('[data-testid="settings-backtrace-retention-input"]').clear().type('45');
		cy.get('[data-testid="settings-snapshot-retention-input"]').clear().type('120');
		cy.get('[data-testid="settings-save-button"]').click();

		cy.get('.notistack-SnackbarContainer').should('exist');

		cy.visitPluginPage('#/settings');
		cy.get('[data-testid="settings-backtrace-retention-input"]').should('have.value', '45');
		cy.get('[data-testid="settings-snapshot-retention-input"]').should('have.value', '120');
	});

	it('rejects a negative retention value client-side', () => {
		cy.get('[data-testid="settings-backtrace-retention-input"]').clear().type('-5');
		cy.get('[data-testid="settings-save-button"]').click();

		// The form's Yup schema requires min(0), so submitting a negative
		// value should surface a validation message and NOT call the API.
		cy.get('[data-testid="settings-backtrace-retention-input"]')
			.parents('.MuiFormControl-root')
			.find('.Mui-error')
			.should('exist');
	});

	it('toggling off backtrace tracking persists after reload', () => {
		cy.get('[data-testid="settings-enable-backtrace-switch"]').uncheck({ force: true });
		cy.get('[data-testid="settings-save-button"]').click();
		cy.get('.notistack-SnackbarContainer').should('exist');

		cy.visitPluginPage('#/settings');
		cy.get('[data-testid="settings-enable-backtrace-switch"]').should('not.be.checked');

		cy.restRequest('GET', '/settings').then((response) => {
			expect(response.body.enable_backtrace_tracking).to.eq(false);
		});
	});
});
