describe('Dashboard', () => {
	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage();
	});

	it('shows the four summary stat cards', () => {
		cy.get('[data-testid="dashboard-stat-roles"]').should('be.visible');
		cy.get('[data-testid="dashboard-stat-capabilities"]').should('be.visible');
		cy.get('[data-testid="dashboard-stat-recent-changes"]').should('be.visible');
		cy.get('[data-testid="dashboard-stat-active-rules"]').should('be.visible');
	});

	it('the roles count matches the actual number of roles from the REST API', () => {
		cy.restRequest('GET', '/roles').then((response) => {
			const expectedCount = (response.body || []).length;
			cy.get('[data-testid="dashboard-stat-roles-value"]').should('have.text', String(expectedCount));
		});
	});
});

describe('App navigation', () => {
	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage();
	});

	it('navigates between every section by changing the URL hash', () => {
		const sections = [
			{ hash: '#/roles', testid: 'roles-table' },
			{ hash: '#/matrix', testid: 'matrix-grid' },
			{ hash: '#/attribution', testid: 'attribution-resolved-table' },
			{ hash: '#/audit', testid: 'audit-table' },
			{ hash: '#/rules', testid: 'rules-table' },
		];

		sections.forEach(({ hash, testid }) => {
			// HashRouter listens for the browser's native `hashchange` event,
			// which setting window.location.hash triggers correctly (unlike
			// history.pushState + a manually dispatched popstate, which
			// HashRouter does not listen for).
			cy.window().then((win) => {
				win.location.hash = hash;
			});
			cy.url().should('include', hash);
			cy.get(`[data-testid="${testid}"], [data-testid="empty-state"]`).should('exist');
		});
	});

	it('loads each plugin page directly via a deep link without requiring prior navigation', () => {
		// Confirms HashRouter correctly resolves the requested route on a
		// fresh, direct page load (not just on in-app client-side
		// navigation), which is a common class of bug for hash-based SPA
		// routing inside a server-rendered host page.
		cy.visitPluginPage('#/audit');
		cy.get('[data-testid="audit-table"], [data-testid="empty-state"]').should('exist');
	});
});
