import React from 'react';
import { Box } from '@mui/material';
import { SnackbarProvider } from 'notistack';
import { MemoryRouter } from 'react-router-dom';
import i18n from '../../assets/src/i18n';
import AttributionPage from '../../assets/src/pages/AttributionPage';
import InspectorPage from '../../assets/src/pages/InspectorPage';
import SimulatorPage from '../../assets/src/pages/SimulatorPage';
import DashboardPage from '../../assets/src/pages/DashboardPage';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * Group E responsive/localization contracts.
 *
 * F-07 scrollable Role Origins tabs, F-08 comparison table scroll container,
 * F-09 simulator decision cards, F-13 dashboard distribution labels and
 * F-11 client-side pagination.
 *
 * 288x640 CSS px is the geometry a 360x800 device produces at 125% browser
 * zoom; 360x800 is the same device at 100%. These are CSS-pixel viewports,
 * not literal Chrome zoom (reported as such in the remediation summary).
 */
const API = '/wp-json/synergy-role-manager/v1';

const ATTRIBUTION_URL = `${API}/attribution`;
const BASELINE_URL = `${API}/attribution/baseline`;

function mountWithSnackbar(node) {
	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={3}>{node}</SnackbarProvider>,
			{ store: buildTestStore() }
		)
	);
}

function expectNoDocumentOverflow() {
	cy.document().should((doc) => {
		const root = doc.documentElement;
		expect(root.scrollWidth, 'document scrollWidth').to.be.at.most(root.clientWidth + 1);
	});
}

describe('Role Origins tabs - scrollable tab strip (F-07)', () => {
	beforeEach(() => {
		cy.intercept('GET', ATTRIBUTION_URL, { statusCode: 200, body: [] });
		cy.intercept('GET', BASELINE_URL, { statusCode: 200, body: [] });
	});

	it('keeps both tab labels reachable through the scroll buttons at 360px', () => {
		cy.viewport(360, 800);
		// A deliberately narrow host makes the tab strip overflow even in the
		// real RTL/Persian layout the plugin boots into on this site.
		cy.mount(
			withProviders(
				<SnackbarProvider maxSnack={3}>
					<Box sx={{ width: 260 }}>
						<AttributionPage />
					</Box>
				</SnackbarProvider>,
				{ store: buildTestStore(), direction: 'rtl', language: 'fa' }
			)
		);

		cy.get('[data-testid="attribution-tab-resolved"]').should('be.visible');
		cy.get('[data-testid="attribution-tab-baseline"]').should('exist');

		cy.get('[data-testid="attribution-tabs"] .MuiTabs-scroller').should(($scroller) => {
			expect($scroller[0].scrollWidth).to.be.greaterThan($scroller[0].clientWidth);
		});

		// Scroll buttons are the reachability mechanism. MUI renders the start
		// button first and the end button last; in RTL the end button sits on
		// the left and scrolls towards the trailing (baseline) tab.
		cy.get('[data-testid="attribution-tabs"] .MuiTabs-scrollButtons').should('have.length', 2);
		cy.get('[data-testid="attribution-tabs"] .MuiTabs-scrollButtons')
			.last()
			.should('not.be.disabled')
			.click();

		cy.get('[data-testid="attribution-tab-baseline"]').should(($tab) => {
			const scroller = $tab[0].closest('.MuiTabs-scroller').getBoundingClientRect();
			const rect = $tab[0].getBoundingClientRect();
			expect(rect.left, 'tab left').to.be.at.least(scroller.left - 1);
			expect(rect.right, 'tab right').to.be.at.most(scroller.right + 1);
		});

		cy.get('[data-testid="attribution-tab-baseline"]').click();
		cy.get('[data-testid="attribution-baseline-table"]').should('be.visible');
	});
});

describe('Access Inspector comparison - narrow viewport (F-08)', () => {
	beforeEach(() => {
		cy.intercept('GET', `${API}/roles*`, {
			statusCode: 200,
			body: [
				{ role_key: 'subscriber', display_name: 'Subscriber' },
				{ role_key: 'editor', display_name: 'Editor' },
			],
		});
		cy.intercept('GET', `${API}/lifecycles/users*`, { statusCode: 200, body: [] });
		cy.intercept('POST', `${API}/access-inspector/compare`, {
			statusCode: 200,
			body: Array.from({ length: 14 }, (_, index) => ({
				role_key: `role-${index}`,
				role_name: `Role Number ${index} With A Long Display Name`,
				overall: index % 2 === 0 ? 'allowed' : 'denied',
				checks: [{ result: 'allow' }, { result: index % 2 === 0 ? 'allow' : 'deny' }],
			})),
		});
	});

	it('confines the comparison table to its own scroll region at 288px', () => {
		cy.viewport(288, 640);
		cy.mount(withProviders(<InspectorPage />, { store: buildTestStore() }));

		cy.get('[data-testid="inspector-url"]').find('input').type('https://example.test/about/');
		cy.get('[data-testid="inspector-compare"]').should('not.be.disabled').click();

		cy.get('[data-testid="inspector-comparison"]').should('be.visible');
		cy.get('[data-testid="inspector-compare-role-13"]').should('exist');

		cy.get('[data-testid="inspector-comparison-scroll"]').should(($container) => {
			const container = $container[0];
			expect(window.getComputedStyle(container).overflowX).to.eq('auto');
			expect(container.scrollWidth, 'table scrollWidth').to.be.greaterThan(container.clientWidth);
		});

		expectNoDocumentOverflow();
	});
});

describe('Permission Simulator decision cards - narrow viewport (F-09)', () => {
	const longRole = 'Subscriber With An Extremely Long Role Name That Must Wrap 1234567890';

	beforeEach(() => {
		cy.intercept('GET', `${API}/roles*`, {
			statusCode: 200,
			body: [{ role_key: 'subscriber', display_name: longRole }],
		});
		cy.intercept('GET', `${API}/capabilities*`, {
			statusCode: 200,
			body: [{ capability_key: 'read' }],
		});
		cy.intercept('GET', `${API}/lifecycles/users*`, { statusCode: 200, body: [] });
		cy.intercept('POST', `${API}/simulator`, {
			statusCode: 200,
			body: {
				read_only: true,
				current: { access: 'restricted', rule: null, runtime_conditions: [], roles: [longRole] },
				hypothetical: { access: 'restricted', rule: null, runtime_conditions: [], roles: [longRole] },
				differences: [],
				limitations: ['Read-only evaluation.'],
			},
		});
	});

	it('keeps both decision cards inside the viewport at 288px', () => {
		cy.viewport(288, 640);
		cy.mount(withProviders(<SimulatorPage />, { store: buildTestStore() }));

		cy.get('[data-testid="simulator-role-select"]').find('[role="combobox"]').click();
		cy.contains('[role="option"]', longRole).click();
		cy.get('[data-testid="simulator-url"]').type('https://example.test/about/');
		cy.get('[data-testid="simulator-run"]').should('not.be.disabled').click();

		cy.get('[data-testid="simulator-result"]').should('be.visible');

		['simulator-current', 'simulator-hypothetical'].forEach((testId) => {
			cy.get(`[data-testid="${testId}"]`).should(($card) => {
				const rect = $card[0].getBoundingClientRect();
				expect(rect.left, `${testId} left`).to.be.at.least(-0.5);
				expect(rect.right, `${testId} right`).to.be.at.most(window.innerWidth + 0.5);
				expect(rect.width, `${testId} width`).to.be.greaterThan(0);
			});
		});

		expectNoDocumentOverflow();
	});
});

describe('Dashboard role distribution labels - narrow viewport (F-13)', () => {
	const longName =
		'Subscriber With An Extremely Long Display Name That Must Wrap 1234567890';

	beforeEach(() => {
		cy.intercept('GET', `${API}/roles*`, {
			statusCode: 200,
			body: [
				{
					role_key: 'subscriber',
					display_name: longName,
					user_count: 4,
				},
				{ role_key: 'editor', display_name: 'Editor', user_count: 2 },
			],
		});
		cy.intercept('GET', `${API}/capabilities*`, {
			statusCode: 200,
			body: [{ capability_key: 'read' }],
		});
		cy.intercept('GET', `${API}/rules`, { statusCode: 200, body: [] });
		cy.intercept('GET', `${API}/audit*`, {
			statusCode: 200,
			body: { items: [], total: 0, page: 1, per_page: 5, total_pages: 0 },
		});
	});

	it('wraps the full role name without widening the page at 288px', () => {
		cy.viewport(288, 640);
		cy.mount(
			withProviders(
				<MemoryRouter>
					<DashboardPage />
				</MemoryRouter>,
				{ store: buildTestStore() }
			)
		);

		cy.get('[data-testid="dashboard-stat-roles"]').should('be.visible');
		cy.get('[data-testid="distribution-label-subscriber"]')
			.should('be.visible')
			.and('have.text', longName)
			.and('have.attr', 'title', longName);

		cy.get('[data-testid="distribution-label-subscriber"]').should(($label) => {
			expect($label[0].scrollWidth).to.be.at.most($label[0].clientWidth + 1);
		});

		expectNoDocumentOverflow();
	});
});

describe('Role Origins pagination - bounded rendered rows (F-11)', () => {
	const resolvedRows = Array.from({ length: 60 }, (_, index) => ({
		id: index + 1,
		item_type: 'role',
		item_key: `role_${index + 1}`,
		role_key: null,
		source_type: 'core',
		source_name: 'core',
		confidence: 'medium',
		resolved_by_layer: 'layer3_baseline',
	}));
	const baselineRows = Array.from({ length: 55 }, (_, index) => ({
		id: 1001 + index,
		item_type: 'role',
		item_key: `base_${index + 1}`,
		role_key: null,
		is_core: 0,
		canonical_is_core: 0,
		is_manually_overridden: 0,
	}));

	beforeEach(() => {
		cy.intercept('GET', ATTRIBUTION_URL, { statusCode: 200, body: resolvedRows });
		cy.intercept('GET', BASELINE_URL, { statusCode: 200, body: baselineRows });
	});

	it('paginates both tables client-side with localized controls', () => {
		cy.viewport(1280, 720);
		mountWithSnackbar(<AttributionPage />);

		cy.get('[data-testid="attribution-row-1"]').should('be.visible');

		const resolvedPagination = '[data-testid="attribution-resolved-pagination"]';
		const baselinePagination = '[data-testid="attribution-baseline-pagination"]';
		const range = (from, to, total) =>
			i18n.t('attribution.paginationRange', { from, to, total });

		// First page: 25 rows only, localized range, no raw English chrome.
		cy.get('[data-testid="attribution-resolved-scroll"] tbody tr').should('have.length', 25);
		cy.get('[data-testid="attribution-row-25"]').should('exist');
		cy.get('[data-testid="attribution-row-26"]').should('not.exist');
		cy.get(resolvedPagination).should('contain', range(1, 25, 60));
		cy.get(resolvedPagination).should(
			'contain',
			i18n.t('attribution.paginationRowsPerPage')
		);
		cy.get(resolvedPagination).should('not.contain', 'Rows per page');

		// Next page: rows 26-50.
		cy.get(
			`${resolvedPagination} button[aria-label="${i18n.t('attribution.paginationNext')}"]`
		).click();
		cy.get('[data-testid="attribution-row-26"]').should('exist');
		cy.get('[data-testid="attribution-row-1"]').should('not.exist');
		cy.get('[data-testid="attribution-row-50"]').should('exist');
		cy.get('[data-testid="attribution-row-51"]').should('not.exist');
		cy.get(resolvedPagination).should('contain', range(26, 50, 60));

		// Changing rows-per-page resets to the first page and re-slices.
		cy.get(`${resolvedPagination} [role="combobox"]`).click();
		cy.contains('[role="option"]', /^10$/).click();
		cy.get('[data-testid="attribution-resolved-scroll"] tbody tr').should('have.length', 10);
		cy.get('[data-testid="attribution-row-1"]').should('exist');
		cy.get('[data-testid="attribution-row-11"]').should('not.exist');
		cy.get(resolvedPagination).should('contain', range(1, 10, 60));

		// The baseline panel paginates independently over its 55 entries.
		cy.get('[data-testid="attribution-tab-baseline"]').click();
		cy.get('[data-testid="baseline-row-1001"]').should('be.visible');
		cy.get('[data-testid="attribution-baseline-scroll"] tbody tr').should('have.length', 25);
		cy.get('[data-testid="baseline-row-1026"]').should('not.exist');
		cy.get(baselinePagination).should('contain', range(1, 25, 55));
		cy.get(baselinePagination).should('not.contain', 'Rows per page');

		cy.get(
			`${baselinePagination} button[aria-label="${i18n.t('attribution.paginationNext')}"]`
		).click();
		cy.get('[data-testid="baseline-row-1026"]').should('exist');
		cy.get('[data-testid="baseline-row-1001"]').should('not.exist');
		cy.get(baselinePagination).should('contain', range(26, 50, 55));
	});
});
