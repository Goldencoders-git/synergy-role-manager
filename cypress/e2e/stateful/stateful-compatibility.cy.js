/**
 * Stateful compatibility contracts in the REAL WordPress admin.
 *
 * Workstream C of SRM-FINAL-CLOSURE-01. These browser tests exercise the
 * stateful behaviours that the component suites cover with mocked stores,
 * but here against a live WordPress REST backend:
 *
 *   1. in-app navigation / remount resets transient page state (dialogs,
 *      drafts, Guide active section) while the SPA document stays alive;
 *   2. stale async response guards (F-18) on Access Inspector;
 *   3. stale async response guards (F-18) on Permission Simulator;
 *   4. repeated actions during an in-flight Roles create issue one request,
 *      and the created role survives a full reload;
 *   5. Dashboard partial failure stays scoped, keeps loaded cards, and
 *      recovers through the per-card retry (SRM-1115-030);
 *   6. Matrix pending edits are lost on reload while a saved cell persists
 *      server-side after reload (SRM-1115-016);
 *   7. WordPress locale/direction change across reload preserves the route,
 *      drops transient state, and in-app RTL navigation keeps its markers.
 *
 * Surfaces touched are the unlicensed ones (Roles, Matrix, Inspector,
 * Simulator, Guide, Dashboard partial failure), so the spec runs on a fresh
 * install without a license artifact. It uses only the shared support
 * commands (no hardcoded host) and cleans up every fixture it creates.
 */
describe('Stateful compatibility', () => {
	const runId = Date.now().toString(36);
	const roleCreateKey = `arm_cy_state_role_${runId}`;
	const roleCreateName = `Stateful Role ${runId}`;
	const matrixRoleKey = `arm_cy_state_mx_${runId}`;
	const matrixRoleName = `Stateful Matrix Role ${runId}`;
	const matrixCapability = `arm_cy_state_cap_${runId}`;

	let originalLocale = '';
	let pageA = null;
	let pageB = null;
	let createdRoles = [];

	// Robust input lookup: MUI TextField puts a direct data-testid on the
	// FormControl root for `data-testid`, while `inputProps` puts it on the
	// native input. Match either shape.
	const inputByTestId = (testId) =>
		cy
			.get(
				`input[data-testid="${testId}"], textarea[data-testid="${testId}"], ` +
					`[data-testid="${testId}"] input, [data-testid="${testId}"] textarea`
			)
			.first();

	const comboboxByTestId = (testId) =>
		cy
			.get(
				`[data-testid="${testId}"] [role="combobox"], ` +
					`[role="combobox"][data-testid="${testId}"]`
			)
			.first();

	const clickDockedNav = (label) => {
		cy.get('.MuiDrawer-docked .MuiListItemButton-root').contains(label).click();
	};

	const selectedDockedNav = () =>
		cy.get('.MuiDrawer-docked .MuiListItemButton-root.Mui-selected');

	const urlFragment = (link) => {
		const parsed = new URL(link);
		return parsed.search || parsed.pathname;
	};

	before(() => {
		cy.loginAsAdmin();

		cy.task('getWpUserLocale', { login: 'admin' }).then((locale) => {
			originalLocale = locale;
		});

		cy.coreRestRequest('POST', '/wp/v2/pages', {
			title: `Stateful inspector page A ${runId}`,
			status: 'publish',
			content: 'stateful inspector target A',
		}).then((response) => {
			expect(
				response.status,
				`fixture page A created (body: ${JSON.stringify(response.body)})`
			).to.be.oneOf([200, 201]);
			pageA = { id: response.body.id, link: response.body.link };
		});

		cy.coreRestRequest('POST', '/wp/v2/pages', {
			title: `Stateful inspector page B ${runId}`,
			status: 'publish',
			content: 'stateful inspector target B',
		}).then((response) => {
			expect(
				response.status,
				`fixture page B created (body: ${JSON.stringify(response.body)})`
			).to.be.oneOf([200, 201]);
			pageB = { id: response.body.id, link: response.body.link };
		});
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		// Pin English for deterministic labels; test 7 switches to Persian
		// explicitly and the original locale is restored in after().
		cy.wpAdminLocale('en_US');
	});

	afterEach(() => {
		const keys = createdRoles;
		createdRoles = [];
		keys.forEach((key) => {
			cy.restRequest('DELETE', `/roles/${key}`).then((response) => {
				expect(
					[200, 404],
					`fixture role ${key} cleanup (body: ${JSON.stringify(response.body)})`
				).to.include(response.status);
			});
		});
	});

	after(() => {
		[pageA, pageB].filter(Boolean).forEach((page) => {
			cy.coreRestRequest('DELETE', `/wp/v2/pages/${page.id}?force=true`).then(
				(response) => {
					expect(
						[200, 404, 410],
						`fixture page ${page.id} cleanup (body: ${JSON.stringify(response.body)})`
					).to.include(response.status);
				}
			);
		});
		cy.task('setWpUserLocale', { login: 'admin', locale: originalLocale });
	});

	it('resets transient page state across in-app navigation without reloading the document', () => {
		cy.visitPluginPage('#/roles');
		cy.get('[data-testid="roles-table"]').should('be.visible');
		selectedDockedNav().should('contain', 'Roles');

		// Prove later navigations stay inside the same document (SPA).
		cy.window().then((win) => {
			win.__armStatefulSentinel = 'alive';
		});

		// Open the create dialog and type a draft that must not survive the
		// component unmount.
		cy.get('[data-testid="add-role-button"]').click();
		cy.get('[data-testid="create-role-dialog"]').should('be.visible');
		cy.get('[data-testid="role-key-input"]').type('stateful_draft_role');
		cy.get('[data-testid="display-name-input"]').type('Stateful Draft Role');

		// In-app hash navigation (HashRouter listens for hashchange).
		cy.window().then((win) => {
			win.location.hash = '#/guide';
		});
		cy.url().should('include', '#/guide');
		cy.get('[data-testid="guide-content"]').should('be.visible');
		cy.get('[data-testid="create-role-dialog"]').should('not.exist');
		selectedDockedNav().should('contain', 'User Guide');
		cy.get('[data-testid="guide-toc-getting-started"]').should(
			'have.attr',
			'aria-current',
			'true'
		);

		// Move the Guide's local active section away from its initial value.
		cy.get('[data-testid="guide-toc-lifecycle"]').click();
		cy.get('[data-testid="guide-toc-lifecycle"]').should(
			'have.attr',
			'aria-current',
			'true'
		);

		// Navigate through the real sidebar. The Guide section state must
		// reset on remount.
		clickDockedNav('Roles');
		cy.url().should('include', '#/roles');
		cy.get('[data-testid="roles-table"]').should('be.visible');
		selectedDockedNav().should('contain', 'Roles');
		cy.get('[data-testid="create-role-dialog"]').should('not.exist');

		// Re-opening the dialog yields a clean form: the draft died with the
		// unmounted page component.
		cy.get('[data-testid="add-role-button"]').click();
		cy.get('[data-testid="create-role-dialog"]').should('be.visible');
		cy.get('[data-testid="role-key-input"]').should('have.value', '');
		cy.get('[data-testid="display-name-input"]').should('have.value', '');
		cy.get('[data-testid="create-role-dialog"] .MuiDialogActions-root button')
			.first()
			.click();
		cy.get('[data-testid="create-role-dialog"]').should('not.exist');

		// Back to the Guide: the active section is back at the first entry.
		clickDockedNav('User Guide');
		cy.url().should('include', '#/guide');
		cy.get('[data-testid="guide-content"]').should('be.visible');
		selectedDockedNav().should('contain', 'User Guide');
		cy.get('[data-testid="guide-toc-getting-started"]').should(
			'have.attr',
			'aria-current',
			'true'
		);
		cy.get('[data-testid="guide-toc-lifecycle"]').should(
			'not.have.attr',
			'aria-current'
		);

		// The document was never reloaded.
		cy.window().its('__armStatefulSentinel').should('eq', 'alive');
	});

	it('ignores a late Inspector response after the URL changed', () => {
		expect(pageA, 'fixture page A').to.not.be.null;
		expect(pageB, 'fixture page B').to.not.be.null;
		const keyA = urlFragment(pageA.link);
		const keyB = urlFragment(pageB.link);

		let inspectorHits = 0;
		cy.intercept('POST', '**/wp-json/synergy-role-manager/v1/access-inspector', (req) => {
			inspectorHits += 1;
			if (inspectorHits === 1) {
				// Hold the first (stale) real response long enough for the
				// second request to complete and render.
				req.continue((res) => {
					res.setDelay(3500);
					res.send();
				});
			} else {
				req.continue();
			}
		});

		cy.visitPluginPage('#/inspector');
		cy.get('[data-testid="inspector-url"]').should('exist');
		inputByTestId('inspector-url').type(pageA.link);
		cy.get('[data-testid="inspector-subject-type"]').find('button').eq(0).click();
		comboboxByTestId('inspector-role-select').click();
		cy.get('[role="option"]').contains(/subscriber/i).click();
		cy.get('[data-testid="inspector-run"]').click();
		// The first request is in flight; the page is busy.
		cy.get('[data-testid="inspector-run"]').should('be.disabled');

		// Change the URL before the stale response arrives. The F-18 guard
		// invalidates the in-flight request and clears the busy state.
		inputByTestId('inspector-url').clear().type(pageB.link);
		cy.get('[data-testid="inspector-run"]').should('not.be.disabled');
		cy.get('[data-testid="inspector-result"]').should('not.exist');

		cy.get('[data-testid="inspector-run"]').click();
		cy.get('[data-testid="inspector-result"]', { timeout: 20000 }).should('exist');
		cy.get('[data-testid="inspector-result"]').should('contain', keyB);

		// Let the delayed stale response finish, then prove it did not
		// overwrite the newer result.
		cy.wait(4000);
		cy.get('[data-testid="inspector-result"]').should('contain', keyB);
		cy.get('[data-testid="inspector-result"]').should('not.contain', keyA);
		cy.wrap(null).should(() => {
			expect(inspectorHits, 'two inspector requests issued').to.eq(2);
		});
	});

	it('ignores a late Simulator response after the subject role changed', () => {
		expect(pageA, 'fixture page A').to.not.be.null;

		let simulatorHits = 0;
		cy.intercept('POST', '**/wp-json/synergy-role-manager/v1/simulator', (req) => {
			simulatorHits += 1;
			if (simulatorHits === 1) {
				req.continue((res) => {
					res.setDelay(3500);
					res.send();
				});
			} else {
				req.continue();
			}
		});

		cy.visitPluginPage('#/simulator');
		comboboxByTestId('simulator-role-select').click();
		cy.get('[role="option"]').contains(/subscriber/i).click();
		inputByTestId('simulator-post-id').clear().type(String(pageA.id));
		cy.get('[data-testid="simulator-run"]').click();
		cy.get('[data-testid="simulator-run"]').should('be.disabled');

		// Change the subject while the first simulation is in flight.
		comboboxByTestId('simulator-role-select').click();
		cy.get('[role="option"]').contains(/administrator/i).click();
		cy.get('[data-testid="simulator-run"]').should('not.be.disabled');
		cy.get('[data-testid="simulator-result"]').should('not.exist');

		cy.get('[data-testid="simulator-run"]').click();
		cy.get('[data-testid="simulator-result"]', { timeout: 20000 }).should('exist');
		cy.get('[data-testid="simulator-current"]').should('contain', 'administrator');

		// The late subscriber response must not replace the newer result.
		cy.wait(4000);
		cy.get('[data-testid="simulator-current"]')
			.should('contain', 'administrator')
			.and('not.contain', 'subscriber');
		cy.wrap(null).should(() => {
			expect(simulatorHits, 'two simulator requests issued').to.eq(2);
		});
	});

	it('submits one Roles create request during an in-flight submit and persists across reload', () => {
		let createHits = 0;
		cy.intercept('POST', '**/wp-json/synergy-role-manager/v1/roles', (req) => {
			createHits += 1;
			req.continue((res) => {
				res.setDelay(2000);
				res.send();
			});
		});

		cy.visitPluginPage('#/roles');
		cy.get('[data-testid="add-role-button"]').click();
		cy.get('[data-testid="create-role-dialog"]').should('be.visible');
		cy.get('[data-testid="role-key-input"]').type(roleCreateKey);
		cy.get('[data-testid="display-name-input"]').type(roleCreateName);
		createdRoles.push(roleCreateKey);

		cy.get('[data-testid="submit-create-role"]').click();
		cy.get('[data-testid="submit-create-role"]').should('be.disabled');

		// Repeated activation attempts while the request is in flight. The
		// native disabled button ignores them; the guarded handler must not
		// issue a second request.
		cy.get('[data-testid="submit-create-role"]').then(($button) => {
			$button[0].click();
			$button[0].click();
		});

		cy.get(`[data-testid="role-row-${roleCreateKey}"]`, { timeout: 20000 })
			.should('exist')
			.and('contain', roleCreateName);
		cy.get('[data-testid="create-role-dialog"]').should('not.exist');
		cy.wrap(null).should(() => {
			expect(createHits, 'exactly one create request').to.eq(1);
		});

		cy.restRequest('GET', '/roles').then((response) => {
			const matching = (response.body || []).filter(
				(role) => role.role_key === roleCreateKey
			);
			expect(matching, 'one stored role for the key').to.have.length(1);
			expect(matching[0].display_name).to.eq(roleCreateName);
		});

		// Full reload: the role is read back from the server, not the store.
		cy.visitPluginPage('#/roles');
		cy.get(`[data-testid="role-row-${roleCreateKey}"]`)
			.should('exist')
			.and('contain', roleCreateName);
	});

	it('keeps loaded Dashboard cards on a scoped failure and recovers through the card retry', () => {
		let rolesHits = 0;
		let capabilitiesHits = 0;

		cy.intercept(
			{ method: 'GET', url: '**/wp-json/synergy-role-manager/v1/roles' },
			(req) => {
				rolesHits += 1;
				if (rolesHits === 1) {
					req.reply({
						statusCode: 500,
						body: {
							code: 'arm_stateful_forced_failure',
							message: 'Forced roles failure for partial recovery test',
						},
					});
				} else {
					req.continue();
				}
			}
		);
		cy.intercept(
			{ method: 'GET', url: '**/wp-json/synergy-role-manager/v1/capabilities' },
			(req) => {
				capabilitiesHits += 1;
				req.continue();
			}
		);

		cy.visitPluginPage('#/');

		// Roles failed; the other sources still loaded and the page announces
		// partial data instead of showing a misleading zero.
		cy.get('[data-testid="dashboard-partial-load-warning"]').should('be.visible');
		cy.get('[data-testid="dashboard-stat-roles-error"]').should('be.visible');
		cy.get('[data-testid="dashboard-stat-roles-retry"]').should('be.visible');
		cy.get('[data-testid="dashboard-stat-roles-value"]').should('not.exist');
		cy.get('[data-testid="dashboard-stat-capabilities-value"]').should('exist');

		// Scoped retry: only the failed roles source is requested again.
		cy.get('[data-testid="dashboard-stat-roles-retry"]').click();
		cy.get('[data-testid="dashboard-stat-roles-value"]', { timeout: 20000 })
			.should('exist')
			.invoke('text')
			.should('match', /^\d+$/);
		cy.get('[data-testid="dashboard-stat-roles-error"]').should('not.exist');

		cy.restRequest('GET', '/roles').then((response) => {
			const expected = (response.body || []).length;
			cy.get('[data-testid="dashboard-stat-roles-value"]').should(
				'have.text',
				String(expected)
			);
		});
		cy.wrap(null).should(() => {
			expect(rolesHits, 'initial failure + one retry').to.eq(2);
			expect(capabilitiesHits, 'capabilities not re-requested by scoped retry').to.eq(1);
		});
	});

	it('drops unsaved Matrix edits on reload while a saved cell persists', () => {
		cy.restRequest('POST', '/roles', {
			role_key: matrixRoleKey,
			display_name: matrixRoleName,
		}).then((response) => {
			expect(
				[200, 201],
				`matrix fixture role created (body: ${JSON.stringify(response.body)})`
			).to.include(response.status);
		});
		createdRoles.push(matrixRoleKey);

		// Materialize the unique capability in the grid's capability universe
		// as revoked: grant once on the owned role, then revoke.
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: matrixRoleKey, capability: matrixCapability, granted: true }],
		}).then((response) => {
			expect(response.body.applied, 'materializing grant applied').to.eq(1);
		});
		cy.restRequest('POST', '/matrix/bulk', {
			changes: [{ role: matrixRoleKey, capability: matrixCapability, granted: false }],
		}).then((response) => {
			expect(response.body.applied, 'materializing revoke applied').to.eq(1);
		});

		const selectFixtureRoleAndCapability = () => {
			cy.get('[data-testid="matrix-grid"]').should('be.visible');
			cy.get('[data-testid="matrix-role-filter"]').parents('.MuiFormControl-root').click();
			cy.get('li.MuiMenuItem-root').contains(matrixRoleName).click();
			inputByTestId('matrix-capability-filter').clear().type(matrixCapability);
			cy.get(
				`[data-testid="matrix-checkbox-${matrixRoleKey}-${matrixCapability}"]`
			).should('exist');
		};

		cy.visitPluginPage('#/matrix');
		selectFixtureRoleAndCapability();

		// Toggle without saving: optimistic UI shows pending, server unchanged.
		cy.get(
			`[data-testid="matrix-checkbox-${matrixRoleKey}-${matrixCapability}"]`
		)
			.should('not.be.checked')
			.click();
		cy.get(
			`[data-testid="matrix-checkbox-${matrixRoleKey}-${matrixCapability}"]`
		).should('be.checked');
		cy.get('[data-testid="matrix-pending-count"]').should('contain', '1');
		cy.restRequest('GET', '/matrix').then((response) => {
			expect(
				Boolean(response.body.grid[matrixRoleKey]?.[matrixCapability]),
				'unsaved toggle is not persisted'
			).to.be.false;
		});

		// Full reload discards pending edits.
		cy.visitPluginPage('#/matrix');
		cy.get('[data-testid="matrix-pending-count"]').should('not.exist');
		selectFixtureRoleAndCapability();
		cy.get(
			`[data-testid="matrix-checkbox-${matrixRoleKey}-${matrixCapability}"]`
		).should('not.be.checked');

		// Toggle and save through the confirmation dialog.
		cy.get(
			`[data-testid="matrix-checkbox-${matrixRoleKey}-${matrixCapability}"]`
		).click();
		cy.get(
			`[data-testid="matrix-checkbox-${matrixRoleKey}-${matrixCapability}"]`
		).should('be.checked');
		cy.get('[data-testid="matrix-save-button"]').click();
		cy.get('[data-testid="matrix-confirm-dialog"]').should('be.visible');
		cy.get('[data-testid="matrix-confirm-save-button"]').click();
		cy.get('[data-testid="matrix-pending-count"]', { timeout: 20000 }).should(
			'not.exist'
		);

		// Full reload: the saved cell is read back from the server.
		cy.visitPluginPage('#/matrix');
		selectFixtureRoleAndCapability();
		cy.get(
			`[data-testid="matrix-checkbox-${matrixRoleKey}-${matrixCapability}"]`
		).should('be.checked');
		cy.restRequest('GET', '/matrix').then((response) => {
			expect(
				response.body.grid[matrixRoleKey]?.[matrixCapability],
				'saved cell persisted server-side'
			).to.be.true;
		});
	});

	it('switches RTL/LTR across reload without leaking state and keeps navigation markers in-app', () => {
		// English LTR, with an open draft dialog.
		cy.visitPluginPage('#/roles');
		cy.get('#arm-root').should('have.attr', 'dir', 'ltr');
		cy.get('#arm-root').should('have.css', 'direction', 'ltr');
		cy.get('#arm-root .MuiDrawer-docked .MuiDrawer-paper').should(
			'have.class',
			'MuiDrawer-paperAnchorLeft'
		);
		cy.get('[data-testid="roles-table"]').should('be.visible');
		selectedDockedNav().should('contain', 'Roles');
		cy.get('[data-testid="add-role-button"]').click();
		cy.get('[data-testid="create-role-dialog"]').should('be.visible');
		cy.get('[data-testid="role-key-input"]').type('ltr_stateful_draft');
		cy.screenshot('stateful-ltr-roles-dialog', {
			capture: 'viewport',
			overwrite: true,
		});

		// Switch WordPress admin language to Persian and reload the same route.
		cy.wpAdminLocale('fa_IR');
		cy.visitPluginPage('#/roles');

		cy.get('#arm-root').should('have.attr', 'dir', 'rtl');
		cy.get('#arm-root').should('have.css', 'direction', 'rtl');
		cy.get('#arm-root .MuiDrawer-docked .MuiDrawer-paper').should(
			'have.class',
			'MuiDrawer-paperAnchorRight'
		);
		cy.get('#arm-root [data-testid="language-toggle"]').should('not.exist');
		cy.get('[data-testid="roles-table"]').should('be.visible');
		selectedDockedNav().should('contain', 'نقش‌ها');
		// The reload dropped the open dialog and its draft.
		cy.get('[data-testid="create-role-dialog"]').should('not.exist');

		cy.get('[data-testid="add-role-button"]').click();
		cy.get('[data-testid="create-role-dialog"]').should('be.visible');
		cy.get('[data-testid="role-key-input"]').should('have.value', '');
		cy.get('[data-testid="display-name-input"]').should('have.value', '');
		cy.get('[data-testid="create-role-dialog"] .MuiDialogActions-root button')
			.first()
			.click();
		cy.get('[data-testid="create-role-dialog"]').should('not.exist');

		// In-app RTL navigation: Guide mounts in Persian, RTL preserved.
		clickDockedNav('راهنمای کاربر');
		cy.url().should('include', '#/guide');
		cy.get('#arm-root').should('have.attr', 'dir', 'rtl');
		cy.get('[data-testid="guide-content"]').should('be.visible');
		selectedDockedNav().should('contain', 'راهنمای کاربر');
		cy.get('[data-testid="guide-toc-getting-started"]').should(
			'have.attr',
			'aria-current',
			'true'
		);
		cy.get('[data-testid="guide-toc-lifecycle"]').click();
		cy.get('[data-testid="guide-toc-lifecycle"]').should(
			'have.attr',
			'aria-current',
			'true'
		);
		cy.url().should('include', '#/guide');
		cy.screenshot('stateful-rtl-guide', {
			capture: 'viewport',
			overwrite: true,
		});

		// In-app RTL navigation back to Roles: no stale dialog, marker moves.
		clickDockedNav('نقش‌ها');
		cy.url().should('include', '#/roles');
		cy.get('[data-testid="roles-table"]').should('be.visible');
		selectedDockedNav().should('contain', 'نقش‌ها');
		cy.get('[data-testid="create-role-dialog"]').should('not.exist');
		cy.get('#arm-root').should('have.attr', 'dir', 'rtl');
	});
});
