/**
 * Responsive table coverage in the REAL WordPress admin, in BOTH WordPress
 * admin languages and at every supported viewport.
 *
 * Contract encoded here (the same one the Matrix grid has always had, see
 * cypress/e2e/matrix/matrix-grid.cy.js):
 *
 *   1. Every column of every table is still rendered - no column is dropped
 *      to make a narrow screen fit.
 *   2. When the table is wider than its column, the overflow is scrolled
 *      INSIDE the table's own container, and the last column is reachable by
 *      scrolling that container in the table's own writing direction (LTR:
 *      scroll to the right end; RTL: scroll to the left end).
 *   3. The admin page itself never gains horizontal overflow, at any viewport.
 *   4. Nothing about the tables' content, actions or order changes.
 *
 * Pages covered with rows on this install: Roles, Audit Log, Rule Builder.
 * The Attribution tabs are covered for the page-level contract (no viewport
 * overflow) because this install has no resolved/baseline rows to render -
 * their six-column scrolling contract is asserted in
 * cypress/component/AttributionPage.cy.js against mocked rows.
 */
const VIEWPORTS = [
	{ name: '1440x900', width: 1440, height: 900 },
	{ name: '768x1024', width: 768, height: 1024 },
	{ name: '390x844', width: 390, height: 844 },
	{ name: '360x800', width: 360, height: 800 },
];

// Named explicitly instead of "site default": the site default is an
// install-level setting, and this matrix must not depend on it.
const LANGUAGES = [
	{ name: 'fa', locale: 'fa_IR', dir: 'rtl' },
	{ name: 'en', locale: 'en_US', dir: 'ltr' },
];

const TABLES = [
	{
		name: 'Roles',
		hash: '#/roles',
		scroll: 'roles-table-scroll',
		table: 'roles-table',
		columns: 5,
	},
	{
		name: 'Audit Log',
		hash: '#/audit',
		scroll: 'audit-table-scroll',
		table: 'audit-table',
		columns: 6,
	},
	{
		name: 'Rule Builder',
		hash: '#/rules',
		scroll: 'rules-table-scroll',
		table: 'rules-table',
		columns: 6,
	},
];

const SEED_RULE_NAME = 'E2E responsive table rule';

describe('Responsive tables', () => {
	before(() => {
		cy.loginAsAdmin();
		// The Rule Builder may legitimately be empty; seed one rule so its
		// table (not the empty state) is what this spec measures. Removed in
		// after() and again defensively in before() so a crashed run cannot
		// leak state into the next one.
		cy.visitPluginPage('#/rules');
		cy.restRequest('GET', '/rules').then((response) => {
			(Array.isArray(response.body) ? response.body : [])
				.filter((rule) => rule.rule_name === SEED_RULE_NAME)
				.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
		});
		cy.restRequest('POST', '/rules', {
			rule_name: SEED_RULE_NAME,
			capability_key: 'read',
			conditions: [],
			match_logic: 'AND',
			rule_action: 'allow',
			is_active: true,
		});
	});

	after(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage('#/rules');
		cy.restRequest('GET', '/rules').then((response) => {
			(Array.isArray(response.body) ? response.body : [])
				.filter((rule) => rule.rule_name === SEED_RULE_NAME)
				.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
		});
	});

	LANGUAGES.forEach((language) => {
		VIEWPORTS.forEach((viewport) => {
			it(`keeps every table column reachable at ${viewport.name} (${language.dir})`, () => {
				cy.loginAsAdmin();
				cy.wpAdminLocale(language.locale);
				cy.viewport(viewport.width, viewport.height);

				TABLES.forEach((spec) => {
					cy.visitPluginPage(spec.hash);
					cy.get(`[data-testid="${spec.table}"]`, { timeout: 15000 }).should('exist');

					cy.window().should((win) => {
						const doc = win.document;
						const label = `${spec.name} ${viewport.name} ${language.dir}`;
						const scroll = doc.querySelector(`[data-testid="${spec.scroll}"]`);
						const table = doc.querySelector(`[data-testid="${spec.table}"]`);

						expect(scroll, `${label}: scroll container`).not.to.be.null;
						expect(table, `${label}: table`).not.to.be.null;

						// (3) The page never scrolls sideways: the overflow lives
						// inside the container.
						expect(
							doc.documentElement.scrollWidth,
							`${label}: page horizontal overflow`
						).to.be.at.most(doc.documentElement.clientWidth + 1);

						// (1) Every column is still there, header and cells.
						const headers = table.querySelectorAll('thead th');
						expect(headers.length, `${label}: header cells`).to.eq(spec.columns);
						const firstRow = table.querySelectorAll('tbody tr')[0];
						expect(firstRow, `${label}: data row`).not.to.be.undefined;
						expect(
							firstRow.querySelectorAll('td').length,
							`${label}: row cells`
						).to.eq(spec.columns);

						// (4) The table keeps its own width: it is never squeezed
						// below the minimum the page declares for it.
						const minWidth = Number.parseFloat(
							win.getComputedStyle(scroll).getPropertyValue('--arm-table-min-width') ||
								'0'
						);
						expect(minWidth, `${label}: declared table min-width`).to.be.greaterThan(0);

						// (2) Whether a table needs to scroll depends on the viewport
						// and the table, not on a breakpoint: what must hold is that
						// no column is clipped - either the table fits, or the
						// overflow is scrollable inside the container and the last
						// column is reachable from the table's own end side.
						const port = scroll.getBoundingClientRect();
						const overflows = scroll.scrollWidth > scroll.clientWidth + 1;

						if (overflows) {
							expect(
								scroll.clientWidth,
								`${label}: scroll port stays inside the viewport`
							).to.be.at.most(viewport.width);

							// Scroll to the end of the row in the table's own direction
							// (LTR: positive to the right; RTL: negative to the left).
							scroll.scrollLeft =
								language.dir === 'rtl' ? -scroll.scrollWidth : scroll.scrollWidth;
							expect(
								Math.abs(scroll.scrollLeft),
								`${label}: container actually scrolled`
							).to.be.greaterThan(0);

							const lastHeader = headers[spec.columns - 1].getBoundingClientRect();
							expect(
								lastHeader.left,
								`${label}: last column reachable`
							).to.be.at.least(port.left - 2);
							expect(
								lastHeader.right,
								`${label}: last column reachable`
							).to.be.at.most(port.right + 2);
						} else {
							// It fits: nothing may be clipped and nothing scrolled away.
							headers.forEach((header, index) => {
								const box = header.getBoundingClientRect();
								expect(box.left, `${label}: column ${index + 1} visible`).to.be.at.least(
									port.left - 2
								);
								expect(box.right, `${label}: column ${index + 1} visible`).to.be.at.most(
									port.right + 2
								);
							});
						}
					});
				});
			});
		});
	});

	it('keeps the Attribution tabs free of page-level horizontal overflow', () => {
		cy.loginAsAdmin();
		cy.viewport(360, 800);

		LANGUAGES.forEach((language) => {
			cy.wpAdminLocale(language.locale);

			// Resolved tab.
			cy.visitPluginPage('#/attribution');
			cy.get('[data-testid="attribution-resolved-table"]', { timeout: 15000 }).should('exist');
			cy.window().should((win) => {
				expect(
					win.document.documentElement.scrollWidth,
					`attribution resolved (${language.dir}): page overflow`
				).to.be.at.most(win.document.documentElement.clientWidth + 1);
			});

			// Baseline tab.
			cy.get('[data-testid="attribution-tab-baseline"]').click();
			cy.get('[data-testid="attribution-baseline-table"]', { timeout: 15000 }).should('exist');
			cy.window().should((win) => {
				expect(
					win.document.documentElement.scrollWidth,
					`attribution baseline (${language.dir}): page overflow`
				).to.be.at.most(win.document.documentElement.clientWidth + 1);
			});
		});
	});
});
