describe('Audit Log + Rollback', () => {
	// The fixture is an ARM-OWNED role (same reason as matrix-grid.cy.js):
	// the server's ownership policy rejects matrix capability writes on
	// roles ARM did not create, so the bulk update / rollback scenarios run
	// on a role minted through ARM's own POST /roles endpoint, which
	// registers ownership server-side at create time.
	const testRoleKey = 'arm_cypress_audit_role';
	const testRoleName = 'Cypress Audit Role';
	const testCapability = 'arm_cypress_test_capability';

	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		// A fresh owned fixture role per test guarantees no capability or
		// audit residue from earlier tests: the previous afterEach removed
		// the role (and with it its capability), so the capability starts
		// absent (revoked) and the very first new audit entry belongs to
		// THIS test's fixture creation, not anyone else's.
		cy.restRequest('POST', '/roles', {
			role_key: testRoleKey,
			display_name: testRoleName,
		});
	});

	afterEach(() => {
		// Best-effort cleanup that must also run after failed assertions:
		// deleting the owned fixture role removes the role and its fixture
		// capability in one step. Built-in WordPress roles are never touched.
		cy.restRequest('DELETE', `/roles/${testRoleKey}`);
	});

	it('records a new audit log entry after a matrix bulk update', () => {
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: testRoleKey, capability: testCapability, granted: true }],
		});

		cy.visitPluginPage('#/audit');
		cy.get('[data-testid="audit-table"]').should('be.visible');

		// The newest row must be OUR bulk update. The action_type label is
		// asserted through the data-action-type attribute, not the visible
		// label, since "bulk_update_matrix" does have a real Persian
		// translation and would not appear as raw text in that locale.
		cy.get('[data-testid="audit-table"] tbody tr')
			.first()
			.within(() => {
				cy.get('[data-testid^="audit-action-type-"]').should('have.attr', 'data-action-type', 'bulk_update_matrix');
			});
	});

	it('shows before/after state in the detail dialog', () => {
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: testRoleKey, capability: testCapability, granted: true }],
		});

		cy.visitPluginPage('#/audit');
		cy.get('[data-testid="audit-table"] tbody tr')
			.first()
			.within(() => {
				cy.get('[data-testid^="audit-view-details-"]').click();
			});

		cy.get('[data-testid="audit-detail-dialog"]').should('be.visible');
		cy.get('[data-testid="audit-after-state"]').should('contain.text', testCapability);
		cy.get('[data-testid="audit-after-state"]').should('contain.text', 'true');
	});

	it('rolls back a capability grant and the change is reverted in the database', () => {
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: testRoleKey, capability: testCapability, granted: true }],
		});

		// Confirm the capability really is granted before attempting rollback,
		// so the test's later assertion genuinely proves the rollback worked
		// rather than coincidentally matching an already-false value.
		cy.restRequest('GET', '/matrix').then((response) => {
			expect(response.body.grid[testRoleKey][testCapability]).to.eq(true);
		});

		cy.visitPluginPage('#/audit');
		cy.get('[data-testid="audit-table"] tbody tr')
			.first()
			.then(($row) => {
				const rowTestId = $row.attr('data-testid');
				const entryId = rowTestId.replace('audit-row-', '');

				cy.get(`[data-testid="audit-rollback-button-${entryId}"]`).click();
				cy.get('[data-testid="audit-rollback-dialog"]').should('be.visible');
				cy.get('[data-testid="audit-confirm-rollback-button"]').click();
				cy.get('.notistack-SnackbarContainer').should('exist');

				// After the rollback the audit page refetches, so the NEWEST
				// row is the rollback EVENT itself: action_type 'rollback',
				// which shows NEITHER a rollback button NOR a rolled-back
				// indicator in its own cell (rollback entries are not
				// re-rollback-able). The rolled-back indicator appears on the
				// ORIGINAL bulk-update entry row instead.
				cy.get('[data-testid="audit-table"] tbody tr')
					.first()
					.within(() => {
						cy.get('[data-testid^="audit-action-type-"]').should('have.attr', 'data-action-type', 'rollback');
					});
				cy.get(`[data-testid="audit-rolled-back-indicator-${entryId}"]`).should('exist');
				cy.get(`[data-testid="audit-rollback-button-${entryId}"]`).should('not.exist');

				// And, critically, the actual database state must reflect the
				// reverted value - this is the real proof the rollback worked,
				// not just that the UI updated optimistically. The server may
				// express "revoked" either as the key valued false (role keeps
				// the key) or the key ABSENT (add_cap(cap,false)/remove_cap
				// keep-and-clear differ); the backend contract here is that
				// the capability must NOT be granted. Assert exactly that.
				cy.restRequest('GET', '/matrix').then((response) => {
					expect(Boolean(response.body.grid?.[testRoleKey]?.[testCapability])).to.eq(false);
				});
			});
	});

	it('prevents rolling back the same entry twice', () => {
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: testRoleKey, capability: testCapability, granted: true }],
		});

		cy.visitPluginPage('#/audit');
		cy.get('[data-testid="audit-table"] tbody tr')
			.first()
			.then(($row) => {
				const rowTestId = $row.attr('data-testid');
				const entryId = rowTestId.replace('audit-row-', '');

				cy.get(`[data-testid="audit-rollback-button-${entryId}"]`).click();
				cy.get('[data-testid="audit-confirm-rollback-button"]').click();
				cy.get('.notistack-SnackbarContainer').should('exist');

				// After a successful rollback, the rollback button should be
				// replaced entirely by the "already rolled back" indicator -
				// there should be no way to trigger a second rollback attempt
				// on this entry through the UI at all.
				cy.get(`[data-testid="audit-rollback-button-${entryId}"]`).should('not.exist');
				cy.get(`[data-testid="audit-rolled-back-indicator-${entryId}"]`).should('exist');
			});
	});

	it('rollback entries themselves also appear as new audit log rows', () => {
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: testRoleKey, capability: testCapability, granted: true }],
		});

		cy.visitPluginPage('#/audit');
		cy.get('[data-testid="audit-table"] tbody tr')
			.first()
			.within(() => {
				cy.get('[data-testid^="audit-rollback-button-"]').click();
			});
		cy.get('[data-testid="audit-confirm-rollback-button"]').click();
		cy.get('.notistack-SnackbarContainer').should('exist');

		// RollbackService::rollback() logs the rollback itself as a brand
		// new audit entry (action_type: 'rollback') for full traceability -
		// after reloading, the newest row should reflect that, and it
		// should have NO rollback button of its own (rollback entries are
		// not themselves re-rollback-able, per RollbackService's design).
		cy.visitPluginPage('#/audit');
		cy.get('[data-testid="audit-table"] tbody tr')
			.first()
			.within(() => {
				cy.get('[data-testid^="audit-action-type-"]').should('have.attr', 'data-action-type', 'rollback');
				cy.get('[data-testid^="audit-rollback-button-"]').should('not.exist');
				cy.get('[data-testid^="audit-rolled-back-indicator-"]').should('not.exist');
			});
	});
});
