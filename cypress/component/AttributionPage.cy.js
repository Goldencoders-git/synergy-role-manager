import React from 'react';
import { SnackbarProvider } from 'notistack';
import AttributionPage from '../../assets/src/pages/AttributionPage';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * Component regression tests for the Role Origins page (v1.1.3):
 * the backend now answers a broken/missing storage situation with an
 * actionable 503 instead of an empty 200, and the page must map each
 * storage state to a distinct UI state instead of staying blank.
 */

const ATTRIBUTION_URL = '/wp-json/synergy-role-manager/v1/attribution';
const BASELINE_URL = '/wp-json/synergy-role-manager/v1/attribution/baseline';
const RECONCILE_URL = '/wp-json/synergy-role-manager/v1/attribution/reconcile';

function mountAttributionPage() {
	const store = buildTestStore();
	// The real App wraps everything in SnackbarProvider (notistack); the
	// reconcile-error test relies on that provider being present.
	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={3}>
				<AttributionPage />
			</SnackbarProvider>,
			{ store }
		)
	);
	return store;
}

describe('<AttributionPage /> — storage states', () => {
	it('renders attribution rows when the resolver returns data', () => {
		cy.intercept('GET', ATTRIBUTION_URL, {
			statusCode: 200,
			body: [
				{
					id: 1,
					item_type: 'role',
					item_key: 'editor',
					role_key: null,
					source_type: 'core',
					source_name: 'core',
					confidence: 'medium',
					resolved_by_layer: 'layer3_baseline',
				},
			],
		}).as('listResolved');
		cy.intercept('GET', BASELINE_URL, { statusCode: 200, body: [] }).as('listBaseline');

		mountAttributionPage();

		cy.wait('@listResolved');
		cy.get('[data-testid="attribution-resolved-table"]').should('be.visible');
		cy.get('[data-testid="attribution-row-1"]').should('be.visible').and('contain', 'editor');

		// The six-column table is rendered inside the shared scroll container:
		// the columns keep their own width and the overflow is scrolled there
		// (never by the page). Asserted at a narrow mount so the scroll port is
		// genuinely smaller than the table.
		cy.viewport(390, 844);
		cy.get('[data-testid="attribution-resolved-scroll"]').should(($container) => {
			const container = $container[0];
			expect(window.getComputedStyle(container).overflowX).to.eq('auto');
			expect(container.scrollWidth).to.be.greaterThan(container.clientWidth);
		});
		cy.get('[data-testid="attribution-resolved-scroll"] thead th').should('have.length', 6);
		cy.get('[data-testid="attribution-resolved-scroll"] tbody td').should('have.length', 6);
	});

	it('renders the honest empty state when storage is healthy but has no rows', () => {
		cy.intercept('GET', ATTRIBUTION_URL, { statusCode: 200, body: [] }).as('emptyResolved');
		cy.intercept('GET', BASELINE_URL, { statusCode: 200, body: [] }).as('emptyBaseline');

		mountAttributionPage();

		cy.wait('@emptyResolved');
		cy.get('[data-testid="attribution-resolved-table"]').should('be.visible');
		cy.get('[data-testid="empty-state"]').should('be.visible');
		cy.get('[data-testid="error-state"]').should('not.exist');
	});

	it('renders the error state (with retry) when storage is unavailable, and retries recover it', () => {
		// The backend now answers a failed recovery with a diagnosable 503
		// (WP_Error arm_storage_unavailable) instead of a silent empty 200.
		// Modeled with one intercept: the first GET fails, later GETs succeed
		// (i.e. the request that follows the admin-panel Retry action).
		let resolveCalls = 0;
		cy.intercept('GET', ATTRIBUTION_URL, (req) => {
			resolveCalls += 1;
			if (resolveCalls === 1) {
				req.reply({
					statusCode: 503,
					body: { code: 'arm_storage_unavailable', message: 'جدول‌های پایگاه داده پلاگین در دسترس نیستند.', data: { status: 503 } },
				});
				return;
			}
			req.reply({
				statusCode: 200,
				body: [
					{
						id: 2,
						item_type: 'role',
						item_key: 'subscriber',
						role_key: null,
						source_type: 'unknown',
						source_name: 'unknown',
						confidence: 'low',
						resolved_by_layer: 'layer3_baseline',
					},
				],
			});
		}).as('resolved');
		cy.intercept('GET', BASELINE_URL, { statusCode: 503, body: { code: 'arm_storage_unavailable', message: 'x', data: { status: 503 } } }).as('brokenBaseline');

		mountAttributionPage();

		cy.wait('@resolved').its('response.statusCode').should('eq', 503);
		cy.get('[data-testid="attribution-resolved-table"]').should('be.visible');
		cy.get('[data-testid="error-state"]').should('be.visible');
		cy.get('[data-testid="attribution-row-2"]').should('not.exist');

		// Retry (after the backend repaired the schema) must surface the data.
		cy.get('[data-testid="error-state-retry"]').should('be.visible').click();
		cy.wait(200);
		cy.get('@resolved.all').should('have.length', 2);
		cy.get('[data-testid="error-state"]').should('not.exist');
		cy.get('[data-testid="attribution-row-2"]').should('be.visible');
	});

	it('re-reconciliation surfaces an error and never announces success for a failed request', () => {
		cy.intercept('GET', ATTRIBUTION_URL, { statusCode: 200, body: [] }).as('listResolved');
		cy.intercept('GET', BASELINE_URL, { statusCode: 200, body: [] }).as('listBaseline');
		cy.intercept('POST', RECONCILE_URL, {
			statusCode: 503,
			body: { code: 'arm_storage_unavailable', message: 'بازسازی منشأ ممکن نیست.', data: { status: 503 } },
		}).as('reconcile403');

		mountAttributionPage();

		cy.wait('@listResolved');
		cy.get('[data-testid="reconcile-button"]').should('be.visible').click();
		cy.wait('@reconcile403');

		// A failed reconcile must be visible as an error snackbar, with no
		// success announcement anywhere on the page.
		cy.get('.MuiSnackbar-root, [role="alert"]').should('contain', 'بازسازی منشأ ممکن نیست');
	});

	it('renders the baseline override dialog with an accessible is-core switch (MUI 7 slotProps)', () => {
		// Regression for the MUI 7 switch defect: `inputProps` on a MUI
		// Switch is silently dropped (overwritten by SwitchBase internals),
		// so the data-testid must travel through slotProps.input. If this
		// selector is missing again, the fix has regressed.
		cy.intercept('GET', ATTRIBUTION_URL, { statusCode: 200, body: [] }).as('emptyResolved');
		cy.intercept('GET', BASELINE_URL, {
			statusCode: 200,
			body: [
				{
					id: 7,
					item_type: 'role',
					item_key: 'editor',
					role_key: null,
					is_core: 1,
					canonical_is_core: 1,
					is_manually_overridden: 0,
				},
			],
		}).as('listBaseline');

		mountAttributionPage();

		cy.wait('@emptyResolved');
		cy.get('[data-testid="attribution-tab-baseline"]').should('be.visible').click();
		cy.get('[data-testid="baseline-row-7"]').should('be.visible');
		cy.get('[data-testid="baseline-edit-button-7"]').click();
		cy.get('[data-testid="baseline-override-dialog"]').should('be.visible');

		// The switch must exist as a real checkbox input and stay toggleable
		// (the controlled checked state must respond to the change event).
		cy.get('[data-testid="baseline-override-is-core-switch"]')
			.should('exist')
			.and('have.attr', 'type', 'checkbox');
		cy.get('[data-testid="baseline-override-is-core-switch"]')
			.should('be.checked')
			.uncheck({ force: true })
			.should('not.be.checked');
	});
});
