describe('Roles management', () => {
	const testRoleKey = 'arm_cypress_test_role';
	const testRoleName = 'Cypress Test Role';

	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage('#/roles');
	});

	// Disposable fixture account used by the "role in use" guard test.
	// A STATIC slug on purpose: afterEach removes any account with this
	// slug (current run or a stale leftover from an aborted run), so the
	// cascade of runs stays clean and identical.
	const fixtureUser = {
		username: 'arm_cy_fx_user',
		email: 'arm-cy-fx-user@example.invalid',
		password: 'Fx#9kQ2mL7vZt4p',
	};

	afterEach(() => {
		// Safety cleanup FIRST for the fixture user: it must never leak
		// between runs (it is a suite-created disposable account; real site
		// users are never touched). Removing it also frees the test role's
		// user count so the role delete below always succeeds.
		// NOTE: wp/v2 requires the `reassign` parameter on user deletion
		// (rest_missing_callback_param otherwise). `reassign=false` is the
		// core-sanctioned "no reassignment" value (check_reassign returns
		// false for it; the fixture user's roles are simply removed since
		// it owns no content). The cleanup status is ASSERTED so a leak can
		// never happen silently again: an earlier `?force=true`-only URL
		// failed 400 on every run while the suite stayed green, left the
		// user attached to the test role, and cascaded 409s into every
		// subsequent spec run.
		cy.coreRestRequest('GET', '/wp/v2/users?slug=arm_cy_fx_user&context=edit').then((response) => {
			const stale = (response.body || []).find((u) => u.slug === 'arm_cy_fx_user');
			if (!stale) return undefined;
			return cy
				.coreRestRequest('DELETE', `/wp/v2/users/${stale.id}?force=true&reassign=false`)
				.then((deleted) => {
					expect(
						deleted.status,
						`fixture user cleanup must succeed (body: ${JSON.stringify(deleted.body)})`
					).to.eq(200);
				});
		});
		// Best-effort cleanup: if the test role still exists after a test
		// (e.g. an earlier assertion failed before reaching the delete
		// step), remove it directly via REST so it never leaks into
		// subsequent test runs.
		cy.restRequest('DELETE', `/roles/${testRoleKey}`);
	});

	it('lists the built-in WordPress roles', () => {
		cy.get('[data-testid="roles-table"]').within(() => {
			cy.contains('administrator').should('exist');
			cy.contains('editor').should('exist');
			cy.contains('author').should('exist');
			cy.contains('subscriber').should('exist');
		});
	});

	it('creates a new custom role', () => {
		cy.get('[data-testid="add-role-button"]').click();
		cy.get('[data-testid="create-role-dialog"]').should('be.visible');

		cy.get('[data-testid="role-key-input"]').type(testRoleKey);
		cy.get('[data-testid="display-name-input"]').type(testRoleName);
		cy.get('[data-testid="submit-create-role"]').click();

		cy.get('[data-testid="create-role-dialog"]').should('not.exist');
		cy.get(`[data-testid="role-row-${testRoleKey}"]`).should('exist');
		cy.get(`[data-testid="role-row-${testRoleKey}"]`).contains(testRoleName);
	});

	it('rejects creating a role with a duplicate key', () => {
		cy.restRequest('POST', '/roles', {
			role_key: testRoleKey,
			display_name: testRoleName,
		});
		cy.visitPluginPage('#/roles');

		cy.get('[data-testid="add-role-button"]').click();
		cy.get('[data-testid="role-key-input"]').type(testRoleKey);
		cy.get('[data-testid="display-name-input"]').type('Duplicate Attempt');
		cy.get('[data-testid="submit-create-role"]').click();

		// The backend's 409 conflict should surface as a visible error
		// (snackbar) rather than silently closing the dialog.
		cy.get('.notistack-SnackbarContainer').should('exist');
		cy.get('[data-testid="create-role-dialog"]').should('be.visible');
	});

	it('prevents deleting the administrator role', () => {
		cy.get('[data-testid="role-row-administrator"]').within(() => {
			cy.get('[data-testid="delete-role-button-disabled"]').should('be.disabled');
		});
	});

	it('deletes a custom role with no assigned users', () => {
		cy.restRequest('POST', '/roles', {
			role_key: testRoleKey,
			display_name: testRoleName,
		});
		cy.visitPluginPage('#/roles');

		cy.get(`[data-testid="role-row-${testRoleKey}"]`).within(() => {
			cy.get('[data-testid="delete-role-button"]').click();
		});

		cy.get('[data-testid="delete-role-dialog"]').should('be.visible');
		cy.get('[data-testid="confirm-delete-role"]').click();

		cy.get(`[data-testid="role-row-${testRoleKey}"]`).should('not.exist');
	});

	it('blocks deleting a role that still has users assigned', () => {
		cy.restRequest('POST', '/roles', {
			role_key: testRoleKey,
			display_name: testRoleName,
		});

		// Make the role "in use" by assigning it to a DISPOSABLE fixture
		// user. Assigning it to the operator account itself (user 1) is
		// impossible by WordPress core design: check_role_update refuses
		// self-assigning any role that lacks edit_users
		// (rest_user_invalid_role, anti-self-lockout policy), which is why
		// the previous user-1-based fixture silently 403'd and made this
		// test's delete succeed instead of being refused.
		cy.coreRestRequest('POST', '/wp/v2/users', {
			username: fixtureUser.username,
			email: fixtureUser.email,
			password: fixtureUser.password,
			roles: [testRoleKey],
		}).then((response) => {
			expect(response.status, `fixture user created (body: ${JSON.stringify(response.body)})`).to.eq(201);
			expect(response.body.roles).to.include(testRoleKey);
		});

		// A fresh load is required: the beforeEach visit happened before
		// the role was seeded, and the SPA does not refetch the roles list
		// on its own.
		cy.visitPluginPage('#/roles');

		cy.get(`[data-testid="role-row-${testRoleKey}"]`).within(() => {
			cy.get('[data-testid="delete-role-button"]').click();
		});
		cy.get('[data-testid="delete-role-dialog"]').should('be.visible');
		cy.get('[data-testid="confirm-delete-role"]').click();

		// The backend refuses to delete a role that still has users; the
		// snackbar surfaces the error and the row must remain in the table.
		cy.get('.notistack-SnackbarContainer').should('exist');
		cy.get(`[data-testid="role-row-${testRoleKey}"]`).should('exist');
	});
});
