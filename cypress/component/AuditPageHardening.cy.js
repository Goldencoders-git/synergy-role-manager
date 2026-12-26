import React from 'react';
import { SnackbarProvider } from 'notistack';
import AuditPage from '../../assets/src/pages/AuditPage';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * SRM-1115-017 / SRM-1115-026 regression coverage for the Audit Log page:
 *   - malformed/legacy state JSON must not crash the detail dialog;
 *   - an inactive license must skip the license-protected audit fetch.
 */

const API = '/wp-json/synergy-role-manager/v1';

function setLicense(active, status) {
	cy.window().then((win) => {
		win.ARM_CONFIG = Object.assign({}, win.ARM_CONFIG, {
			licenseActive: active,
			licenseStatus: status,
		});
	});
}

function mountAuditPage() {
	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={3}>
				<AuditPage />
			</SnackbarProvider>,
			{ store: buildTestStore() }
		)
	);
}

describe('<AuditPage /> - malformed detail JSON (SRM-1115-017)', () => {
	beforeEach(() => {
		setLicense(true, 'active');
	});

	it('opens the detail dialog for invalid before/after JSON, shows the raw text, and never crashes', () => {
		cy.intercept('GET', `${API}/audit*`, {
			statusCode: 200,
			body: {
				items: [
					{
						id: 7,
						action_type: 'update_cap',
						object_type: 'role',
						object_key: 'editor',
						user_login: 'admin',
						ip_address: '127.0.0.1',
						created_at: '2026-01-01 10:00:00',
						before_state: '{"capabilities": ["read"',
						after_state: 'not-json-at-all',
						rollbackable: true,
						is_rolled_back: false,
					},
				],
				total: 1,
				page: 1,
				per_page: 20,
				total_pages: 1,
			},
		}).as('audit');

		mountAuditPage();
		cy.wait('@audit');

		cy.get('[data-testid="audit-view-details-7"]').click();
		cy.get('[data-testid="audit-detail-dialog"]').should('be.visible');
		cy.get('[data-testid="audit-before-state"]')
			.should('contain', '{"capabilities": ["read"')
			.and('have.attr', 'data-invalid-json', 'true');
		cy.get('[data-testid="audit-after-state"]')
			.should('contain', 'not-json-at-all')
			.and('have.attr', 'data-invalid-json', 'true');
		// Table is still mounted (render tree did not throw away the page).
		cy.get('[data-testid="audit-table"]').should('be.visible');
		cy.get('[data-testid="audit-row-7"]').should('be.visible');
	});

	it('still pretty-prints valid JSON states', () => {
		cy.intercept('GET', `${API}/audit*`, {
			statusCode: 200,
			body: {
				items: [
					{
						id: 8,
						action_type: 'update_cap',
						object_type: 'role',
						object_key: 'editor',
						user_login: 'admin',
						ip_address: '127.0.0.1',
						created_at: '2026-01-01 10:00:00',
						before_state: '{"caps":[]}',
						after_state: '{"caps":["edit_posts"]}',
						rollbackable: true,
						is_rolled_back: false,
					},
				],
				total: 1,
				page: 1,
				per_page: 20,
				total_pages: 1,
			},
		}).as('audit');

		mountAuditPage();
		cy.wait('@audit');

		cy.get('[data-testid="audit-view-details-8"]').click();
		cy.get('[data-testid="audit-before-state"]')
			.should('contain', '"caps": []')
			.and('have.attr', 'data-invalid-json', 'false');
		cy.get('[data-testid="audit-after-state"]')
			.should('contain', '"edit_posts"')
			.and('have.attr', 'data-invalid-json', 'false');
	});
});

describe('<AuditPage /> - unlicensed mount skips protected fetch (SRM-1115-026)', () => {
	it('does not call GET /audit while the license is inactive', () => {
		let auditCalls = 0;
		cy.intercept('GET', `${API}/audit*`, (req) => {
			auditCalls += 1;
			req.reply({ statusCode: 403, body: { message: 'license required' } });
		});
		setLicense(false, 'inactive');

		mountAuditPage();

		cy.get('[data-testid="license-locked-notice"]').should('be.visible');
		cy.wait(200);
		cy.then(() => {
			expect(auditCalls, 'no doomed audit fetch while unlicensed').to.eq(0);
		});
		cy.get('[data-testid="error-state"]').should('not.exist');
	});
});
