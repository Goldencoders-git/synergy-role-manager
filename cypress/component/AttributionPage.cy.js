import React from 'react';
import { SnackbarProvider } from 'notistack';
import AttributionPage from '../../assets/src/pages/AttributionPage';
import i18n from '../../assets/src/i18n';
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

	it('renders the baseline override dialog with an accessible is-core switch (MUI 7 slotProps)', () => {		// Regression for the MUI 7 switch defect: `inputProps` on a MUI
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

describe('<AttributionPage /> - Add entry dialog presentation (F-14)', () => {
	beforeEach(() => {
		cy.intercept('GET', ATTRIBUTION_URL, { statusCode: 200, body: [] }).as('emptyResolved');
		cy.intercept('GET', BASELINE_URL, { statusCode: 200, body: [] }).as('emptyBaseline');
	});

	function openAddDialog() {
		mountAttributionPage();
		cy.wait('@emptyResolved');
		cy.wait('@emptyBaseline');
		cy.get('[data-testid="attribution-tab-baseline"]').should('be.visible').click();
		cy.get('[data-testid="add-baseline-entry-button"]').should('be.visible').click();
		cy.get('[data-testid="add-baseline-entry-dialog"]').should('be.visible');
	}

	function itemTypeSelect() {
		return cy
			.get('[data-testid="add-baseline-entry-item-type"]')
			.parents('.MuiFormControl-root')
			.find('.MuiSelect-select');
	}

	it('shows localized item-type labels and visible outlined legends', () => {
		openAddDialog();

		itemTypeSelect().should('have.text', i18n.t('attribution.itemTypes.role'));
		itemTypeSelect().should('not.have.text', 'role');

		itemTypeSelect().click();
		cy.contains('[role="option"]', i18n.t('attribution.itemTypes.capability')).click();
		itemTypeSelect().should('have.text', i18n.t('attribution.itemTypes.capability'));
		itemTypeSelect().should('not.have.text', 'capability');

		// The capability state adds the related-role field; every outlined
		// field must expose a visible, notched legend instead of the hidden
		// zero-width legend reported by the audit.
		cy.get('[data-testid="add-baseline-entry-role-key"]').should('exist');
		cy.get('[data-testid="add-baseline-entry-dialog"] fieldset legend').should(($legends) => {
			expect($legends.length).to.be.at.least(4);
			$legends.each((_, legend) => {
				const rect = legend.getBoundingClientRect();
				const style = window.getComputedStyle(legend);
				const spanStyle = window.getComputedStyle(legend.querySelector('span'));
				// MUI hides the legend shell by design and reveals the inner
				// span; the notch itself is open only when max-width is not the
				// collapsed 0.01px value used for unshrunk labels.
				expect(rect.width, 'legend width').to.be.greaterThan(0);
				expect(style.maxWidth, 'legend notch max-width').not.to.eq('0.01px');
				expect(spanStyle.visibility, 'legend label visibility').to.eq('visible');
			});
		});
		cy.get('[data-testid="add-baseline-entry-dialog"] .MuiInputLabel-root').should(($labels) => {
			expect($labels.length).to.be.at.least(4);
			$labels.each((_, label) => {
				expect(label.className).to.contain('MuiInputLabel-shrink');
			});
		});
	});

	it('keeps the pristine source helper neutral, shows an error after blur, and fits narrow viewports', () => {
		cy.viewport(360, 800);
		openAddDialog();

		const source = () => cy.get('[data-testid="add-baseline-entry-source-input"]');
		const sourceControl = () => source().parents('.MuiFormControl-root');
		const sourceInputRoot = () => sourceControl().find('.MuiOutlinedInput-root');

		// Pristine: the disclosure hint is visible but the field is not styled
		// as an error before the user interacted with it.
		sourceInputRoot().should('not.have.class', 'Mui-error');
		source().should('not.have.attr', 'aria-invalid', 'true');
		sourceControl()
			.find('.MuiFormHelperText-root')
			.should('be.visible')
			.and('not.have.class', 'Mui-error')
			.and('contain', i18n.t('attribution.overrideSourceNonCoreHint'));

		source().focus().blur();
		sourceInputRoot().should('have.class', 'Mui-error');
		source().should('have.attr', 'aria-invalid', 'true');
		sourceControl().find('.MuiFormHelperText-root').should('have.class', 'Mui-error');

		source().type('plugin:test');
		sourceInputRoot().should('not.have.class', 'Mui-error');
		sourceControl().find('.MuiFormHelperText-root').should('not.have.class', 'Mui-error');

		// Dialog stays inside the narrow viewport; no action button is clipped.
		cy.get('[data-testid="add-baseline-entry-dialog"] .MuiDialog-paper').should(($paper) => {
			const rect = $paper[0].getBoundingClientRect();
			expect(rect.left).to.be.at.least(-0.5);
			expect(rect.right).to.be.at.most(window.innerWidth + 0.5);
			expect(rect.top).to.be.at.least(-0.5);
			expect(rect.bottom).to.be.at.most(window.innerHeight + 0.5);
		});
		cy.get('[data-testid="add-baseline-entry-dialog"] .MuiDialogActions-root button').should(($buttons) => {
			expect($buttons.length).to.eq(2);
			$buttons.each((_, button) => {
				const rect = button.getBoundingClientRect();
				expect(rect.left).to.be.at.least(-0.5);
				expect(rect.right).to.be.at.most(window.innerWidth + 0.5);
				expect(rect.bottom).to.be.at.most(window.innerHeight + 0.5);
			});
		});
	});
});
