describe('Permission Matrix', () => {
	// The fixture is an ARM-OWNED role, not a built-in: the ownership
	// policy in MatrixController::bulk_update (error code not_role_owner)
	// only permits capability changes on roles ARM itself created and
	// registered through its own POST /roles endpoint. Writes on built-in
	// roles such as `subscriber` are silently rejected (applied: 0), which
	// is exactly why these scenarios previously failed.
	const testRoleKey = 'arm_cypress_matrix_role';
	const testRoleName = 'Cypress Matrix Role';
	const testCapability = 'arm_cypress_test_capability';

	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		// Ensure the owned fixture role exists. 201 on the first run, 409 on
		// a re-run whose cleanup could not execute after an aborted test.
		// Both outcomes are safe: only ARM's own creation path writes the
		// ownership registry, and only ARM's own delete path releases it.
		cy.restRequest('POST', '/roles', {
			role_key: testRoleKey,
			display_name: testRoleName,
		});
		// Materialize the test capability in the grid's capability universe
		// in a known, REVOKED state: grant it once (this creates the
		// capability on the owned role -- and therefore in the server's
		// aggregate capability list the grid renders), then revoke it. The
		// grid row then renders as an unchecked checkbox, which is the
		// starting state every UI-flow test below assumes.
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: testRoleKey, capability: testCapability, granted: true }],
		});
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: testRoleKey, capability: testCapability, granted: false }],
		});
		cy.visitPluginPage('#/matrix');
		cy.get('[data-testid="matrix-grid"]').should('be.visible');
	});

	afterEach(() => {
		// Cleanup that MUST also run after failed assertions: deleting the
		// owned fixture role through ARM's own endpoint removes the role and
		// its fixture capability in one step, so nothing leaks into the next
		// run. Built-in WordPress roles and their capabilities are never
		// touched.
		cy.restRequest('DELETE', `/roles/${testRoleKey}`);
	});

	// Selects the fixture role in the matrix role filter. The fixture role
	// is created last, so its column is the rightmost one of ~14 role
	// columns; MUI X DataGrid virtualizes horizontally, and outside the
	// default 1280px viewport the fixture cells (including the checkbox
	// test-ids) are simply never rendered. Filtering to the fixture role is
	// both supported UI behaviour and the only way its cells observe the
	// viewport, so every fixture-cell interaction goes through this helper.
	const applyFixtureRoleFilter = () => {
		cy.restRequest('GET', '/matrix').then((response) => {
			const fixtureRole = response.body.roles.find((r) => r.role_key === testRoleKey);
			cy.get('[data-testid="matrix-role-filter"]').parents('.MuiFormControl-root').click();
			cy.get('li.MuiMenuItem-root').contains(fixtureRole.display_name).click();
		});
	};

	it('loads the grid with built-in roles as columns', () => {
		// Column headers render the role display name (MatrixPage uses
		// role.display_name as the DataGrid headerName), so the expected
		// text is taken from the server response rather than assuming the
		// lowercase role key appears verbatim.
		cy.restRequest('GET', '/matrix').then((response) => {
			const names = ['administrator', 'subscriber'].map(
				(key) => response.body.roles.find((r) => r.role_key === key).display_name
			);
			cy.get('.MuiDataGrid-columnHeaders').contains(names[0]).should('exist');
			cy.get('.MuiDataGrid-columnHeaders').contains(names[1]).should('exist');
		});
	});

	it('toggling a checkbox shows a pending-changes indicator', () => {
		applyFixtureRoleFilter();
		cy.get('[data-testid="matrix-capability-filter"]').type(testCapability);
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).click();

		cy.get('[data-testid="matrix-pending-count"]').should('exist');
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).should('be.checked');
	});

	it('discarding pending changes reverts the checkbox without saving', () => {
		applyFixtureRoleFilter();
		cy.get('[data-testid="matrix-capability-filter"]').type(testCapability);
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).click();
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).should('be.checked');

		cy.get('[data-testid="matrix-discard-button"]').click();

		cy.get('[data-testid="matrix-capability-filter"]').clear().type(testCapability);
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).should('not.be.checked');
	});

	it('persists a toggled capability after saving and reloading the page', () => {
		// This is the exact regression scenario that was previously broken:
		// toggling a checkbox, confirming the bulk save, and verifying the
		// change actually survives a full page reload (i.e. was written to
		// the database), not just reflected in client-side state.
		applyFixtureRoleFilter();
		cy.get('[data-testid="matrix-capability-filter"]').type(testCapability);
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).click();

		cy.get('[data-testid="matrix-save-button"]').click();
		cy.get('[data-testid="matrix-confirm-dialog"]').should('be.visible');
		cy.get('[data-testid="matrix-confirm-save-button"]').click();

		cy.get('.notistack-SnackbarContainer').should('exist');

		// Reload completely (fresh GET /matrix from the server) rather than
		// relying on the in-memory store, to genuinely verify persistence.
		// A fresh load also resets the role filter, so it is re-applied.
		cy.visitPluginPage('#/matrix');
		applyFixtureRoleFilter();
		cy.get('[data-testid="matrix-capability-filter"]').type(testCapability);
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).should('be.checked');

		// Cross-check directly against the REST API as well, independent of
		// the UI, for a second, backend-only confirmation of persistence.
		cy.restRequest('GET', '/matrix').then((response) => {
			expect(response.body.grid[testRoleKey][testCapability]).to.eq(true);
		});
	});

	it('removing a capability via the matrix persists after reload', () => {
		// Seed the capability as granted first via REST.
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: testRoleKey, capability: testCapability, granted: true }],
		});
		cy.visitPluginPage('#/matrix');
		applyFixtureRoleFilter();

		cy.get('[data-testid="matrix-capability-filter"]').type(testCapability);
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).should('be.checked');
		cy.get(`[data-testid="matrix-checkbox-${testRoleKey}-${testCapability}"]`).click();

		cy.get('[data-testid="matrix-save-button"]').click();
		cy.get('[data-testid="matrix-confirm-save-button"]').click();
		cy.get('.notistack-SnackbarContainer').should('exist');

		cy.restRequest('GET', '/matrix').then((response) => {
			expect(response.body.grid[testRoleKey][testCapability]).to.eq(false);
		});
	});

	it('filters the grid by role', () => {
		// The role filter is a MUI Select; the visible clickable element is
		// the rendered value box, not the underlying hidden input, so we
		// target it via its accessible role rather than the data-testid
		// (which MUI applies to the hidden input for Select components).
		// Menu items and column headers display role display_name, not the
		// role key, so the expected text comes from the server response.
		cy.restRequest('GET', '/matrix').then((response) => {
			const adminName = response.body.roles.find((r) => r.role_key === 'administrator').display_name;
			const fixtureName = response.body.roles.find((r) => r.role_key === testRoleKey).display_name;

			cy.get('[data-testid="matrix-role-filter"]').parents('.MuiFormControl-root').click();
			cy.get('li.MuiMenuItem-root').contains(fixtureName).click();

			cy.get('.MuiDataGrid-columnHeaders').contains(adminName).should('not.exist');
			cy.get('.MuiDataGrid-columnHeaders').contains(fixtureName).should('exist');
		});
	});
});
