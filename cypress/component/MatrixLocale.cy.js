import React from 'react';
import { SnackbarProvider } from 'notistack';
import MatrixPage from '../../assets/src/pages/MatrixPage';
import i18n from '../../assets/src/i18n';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * F-15: the Access Matrix DataGrid must render its built-in chrome
 * (pagination range, rows-per-page, empty overlay, sort controls, column menu)
 * in the WordPress interface language instead of falling back to English.
 */
const MATRIX_URL = '/wp-json/synergy-role-manager/v1/matrix';

const MATRIX_RESPONSE = {
	roles: [
		{ role_key: 'editor', display_name: 'Editor' },
		{ role_key: 'subscriber', display_name: 'Subscriber' },
	],
	capabilities: ['edit_posts', 'read', 'manage_options'],
	grid: {
		editor: { edit_posts: true, read: true, manage_options: false },
		subscriber: { edit_posts: false, read: true, manage_options: false },
	},
	attribution: {},
};

function mountMatrix({ direction = 'rtl', language = 'fa' } = {}) {
	cy.intercept('GET', MATRIX_URL, { statusCode: 200, body: MATRIX_RESPONSE }).as('matrix');
	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={3}>
				<MatrixPage />
			</SnackbarProvider>,
			{ store: buildTestStore(), direction, language }
		)
	);
	cy.wait('@matrix');
}

describe('<MatrixPage /> - DataGrid locale (F-15)', () => {
	afterEach(() => {
		i18n.changeLanguage('fa');
	});

	it('renders Persian DataGrid chrome in the Persian RTL UI', () => {
		// cy.mount defaults the shared i18n instance to fa; make it explicit.
		cy.then(() => i18n.changeLanguage('fa'));
		mountMatrix({ direction: 'rtl', language: 'fa' });

		cy.get('[data-testid="matrix-grid"]').should('be.visible');

		// Pagination range and rows-per-page label are localized, not English.
		cy.get('[data-testid="matrix-grid"]').should('contain.text', 'تعداد سطرهای هر صفحه:');
		cy.get('[data-testid="matrix-grid"]').should('contain.text', '1–3 از 3');
		cy.get('body').should('not.contain.text', 'Rows per page');
		cy.get('body').should('not.contain.text', 'of 3');

		// Sort button labels use the localized columnHeaderSortIconLabel.
		cy.get('[data-testid="matrix-grid"] .MuiDataGrid-sortButton').should(($buttons) => {
			expect($buttons.length).to.be.greaterThan(0);
			$buttons.each((_, button) => {
				expect(button.getAttribute('aria-label')).to.eq('مرتب‌سازی');
			});
		});
		cy.get('[data-testid="matrix-grid"] [aria-label="Sort"]').should('not.exist');

		// Column menu aria-label uses the localized columnMenuAriaLabel.
		cy.get('[data-testid="matrix-grid"] .MuiDataGrid-menuIconButton').should(($buttons) => {
			expect($buttons.length).to.be.greaterThan(0);
			$buttons.each((_, button) => {
				expect(button.getAttribute('aria-label')).to.match(/^منوی ستون /);
			});
		});

		// Empty overlay is localized when no capability matches the filter.
		cy.get('[data-testid="matrix-capability-filter"]').clear().type('zzz_no_such_capability');
		cy.get('[data-testid="matrix-grid"]').should('contain.text', 'بدون سطر');
		cy.get('body').should('not.contain.text', 'No rows');
	});

	it('keeps English DataGrid chrome when WordPress resolves an English locale', () => {
		mountMatrix({ direction: 'ltr', language: 'en' });
		cy.then(() => i18n.changeLanguage('en'));

		cy.get('[data-testid="matrix-grid"]').should('be.visible');
		cy.get('[data-testid="matrix-grid"]').should('contain.text', 'Rows per page:');
		cy.get('body').should('not.contain.text', 'تعداد سطرهای هر صفحه:');
		cy.get('[data-testid="matrix-grid"] .MuiDataGrid-sortButton').first().should('have.attr', 'aria-label', 'Sort');

		cy.get('[data-testid="matrix-capability-filter"]').clear().type('zzz_no_such_capability');
		cy.get('[data-testid="matrix-grid"]').should('contain.text', 'No rows');
	});
});
