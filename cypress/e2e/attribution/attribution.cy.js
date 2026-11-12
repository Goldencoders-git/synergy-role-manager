describe('Source Attribution', () => {
	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage('#/attribution');
	});

	it('shows the resolved attribution table by default', () => {
		cy.get('[data-testid="attribution-resolved-table"]').should('be.visible');
		cy.get('[data-testid="attribution-baseline-table"]').should('not.exist');
	});

	it('switches to the baseline override panel tab', () => {
		cy.get('[data-testid="attribution-tab-baseline"]').click();
		cy.get('[data-testid="attribution-baseline-table"]').should('be.visible');
		cy.get('[data-testid="attribution-resolved-table"]').should('not.exist');
	});

	it('the core WordPress roles appear in the baseline as core entries', () => {
		cy.get('[data-testid="attribution-tab-baseline"]').click();
		cy.get('[data-testid="attribution-baseline-table"]').within(() => {
			cy.contains('administrator').should('exist');
		});
	});

	it('triggers a reconciliation pass without error', () => {
		cy.get('[data-testid="reconcile-button"]').click();
		cy.get('.notistack-SnackbarContainer').should('exist');
	});

	it('manually overrides a baseline entry classification', () => {
		cy.get('[data-testid="attribution-tab-baseline"]').click();

		cy.get('[data-testid="attribution-baseline-table"] tbody tr')
			.first()
			.then(($row) => {
				const rowTestId = $row.attr('data-testid');
				const entryId = rowTestId.replace('baseline-row-', '');

				// Read the current is_core state before flipping it, so this
				// test asserts an actual change rather than assuming a
				// starting value.
				cy.get(`[data-testid="baseline-is-core-chip-${entryId}"]`)
					.invoke('attr', 'data-is-core')
					.then((currentIsCore) => {
						const expectNewValue = currentIsCore === '1' ? false : true;

						cy.get(`[data-testid="baseline-edit-button-${entryId}"]`).click();
						cy.get('[data-testid="baseline-override-dialog"]').should('be.visible');

						// The switch's checked state mirrors is_core - toggle
						// it to flip the value, regardless of which
						// direction it currently points.
						cy.get('[data-testid="baseline-override-is-core-switch"]').click({ force: true });
						cy.get('[data-testid="baseline-override-source-input"]').clear().type('plugin:cypress-test');
						cy.get('[data-testid="baseline-override-save-button"]').click();

						cy.get('.notistack-SnackbarContainer').should('exist');

						cy.get(`[data-testid="baseline-is-core-chip-${entryId}"]`).should(
							'have.attr',
							'data-is-core',
							expectNewValue ? '1' : '0'
						);
					});
			});
	});

	it('a manually overridden baseline entry shows the overridden indicator', () => {
		cy.get('[data-testid="attribution-tab-baseline"]').click();

		cy.get('[data-testid="attribution-baseline-table"] tbody tr')
			.first()
			.then(($row) => {
				const rowTestId = $row.attr('data-testid');
				const entryId = rowTestId.replace('baseline-row-', '');

				cy.get(`[data-testid="baseline-edit-button-${entryId}"]`).click();
				cy.get('[data-testid="baseline-override-is-core-switch"]').click({ force: true });
				cy.get('[data-testid="baseline-override-source-input"]').clear().type('manual:cypress-test');
				cy.get('[data-testid="baseline-override-save-button"]').click();
				cy.get('.notistack-SnackbarContainer').should('exist');

				cy.get(`[data-testid="baseline-overridden-indicator-${entryId}"]`).should('exist');
			});
	});
});
