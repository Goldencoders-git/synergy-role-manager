import React from 'react';
import { HashRouter, Routes, Route } from 'react-router-dom';
import DashboardPage from '../../assets/src/pages/DashboardPage';
import AuditPage from '../../assets/src/pages/AuditPage';
import { withProviders, buildTestStore } from './support/withProviders';
import { SnackbarProvider } from 'notistack';
import i18n from '../../assets/src/i18n';

/**
 * F-10 regression: the Dashboard's audit preview (page 1, per_page=5) must not
 * race or overwrite the Audit Log's own dataset (page 1, per_page=20).
 *
 * The preview response is deliberately delivered AFTER the Audit Log's
 * response, reproducing the original failure where the late 5-row response
 * left the Audit Log showing 5 rows and 420 pages.
 */
const API = '/wp-json/synergy-role-manager/v1';

function auditPageBody(perPage, page, total) {
	const items = Array.from({ length: perPage }, (_, index) => ({
		id: (page - 1) * perPage + index + 1,
		action_type: 'add_cap',
		object_type: 'capability',
		object_key: `editor|cap_${index + 1}`,
		user_login: 'admin',
		ip_address: '127.0.0.1',
		created_at: '2026-01-01 10:00:00',
		rollbackable: true,
		is_rolled_back: false,
	}));
	return {
		items,
		total,
		page,
		per_page: perPage,
		total_pages: Math.ceil(total / perPage),
	};
}

describe('Dashboard prefetch vs Audit Log dataset (F-10)', () => {
	beforeEach(() => {
		cy.intercept('GET', `${API}/roles*`, {
			statusCode: 200,
			body: [{ role_key: 'editor', display_name: 'Editor', user_count: 1 }],
		});
		cy.intercept('GET', `${API}/capabilities*`, {
			statusCode: 200,
			body: [{ capability_key: 'edit_posts' }],
		});
		cy.intercept('GET', `${API}/rules`, { statusCode: 200, body: [] });

		cy.intercept('GET', `${API}/audit*`, (req) => {
			const url = new URL(req.url);
			const perPage = Number(url.searchParams.get('per_page') || 20);
			const page = Number(url.searchParams.get('page') || 1);
			const body = auditPageBody(perPage, page, 2100);
			if (perPage === 5) {
				req.reply({ delay: 400, body });
			} else {
				req.reply({ delay: 50, body });
			}
		}).as('audit');
	});

	it('keeps the Audit Log on its own 20-row dataset when the Dashboard preview resolves later', () => {
		const store = buildTestStore();
		cy.window().then((win) => {
			win.location.hash = '#/';
		});
		cy.mount(
			withProviders(
				<SnackbarProvider maxSnack={3}>
					<HashRouter>
						<Routes>
							<Route path="/" element={<DashboardPage />} />
							<Route path="/audit" element={<AuditPage />} />
						</Routes>
					</HashRouter>
				</SnackbarProvider>,
				{ store }
			)
		);

		// Wait until the Dashboard's preview request (per_page=5) is in flight,
		// then navigate to the Audit Log while that slow response is pending.
		cy.wait('@audit').its('request.url').should('include', 'per_page=5');
		cy.window().then((win) => {
			win.location.hash = '#/audit';
		});

		cy.get('[data-testid="audit-table"] tbody tr', { timeout: 10000 }).should(
			'have.length',
			20
		);
		// Give the slower preview response time to arrive and prove it cannot
		// replace the Audit Log dataset or its pagination.
		cy.wait(600);
		cy.get('[data-testid="audit-table"] tbody tr').should('have.length', 20);
		cy.contains('.MuiPagination-root', '105').should('be.visible');
		cy.contains('.MuiPagination-root', '420').should('not.exist');
	});

	it('keeps the Dashboard preview in its own fields while the Audit Log owns items', () => {
		const store = buildTestStore();
		cy.window().then((win) => {
			win.location.hash = '#/';
		});
		cy.mount(
			withProviders(
				<SnackbarProvider maxSnack={3}>
					<HashRouter>
						<Routes>
							<Route path="/" element={<DashboardPage />} />
							<Route path="/audit" element={<AuditPage />} />
						</Routes>
					</HashRouter>
				</SnackbarProvider>,
				{ store }
			)
		);

		cy.wait('@audit').its('request.url').should('include', 'per_page=5');
		cy.window().then((win) => {
			win.location.hash = '#/audit';
		});
		cy.get('[data-testid="audit-table"] tbody tr', { timeout: 10000 }).should(
			'have.length',
			20
		);
		cy.wait(600);
		cy.window().then(() => {
			const state = store.getState().audit;
			expect(state.items, 'audit page rows').to.have.length(20);
			expect(state.totalPages, 'audit page totalPages').to.equal(105);
			expect(state.previewItems, 'dashboard preview rows').to.have.length(5);
			expect(state.previewTotal, 'dashboard preview total').to.equal(2100);
		});
	});
});

describe('Audit pagination accessible names (N-01)', () => {
	beforeEach(() => {
		cy.intercept('GET', `${API}/audit*`, (req) => {
			const url = new URL(req.url);
			const perPage = Number(url.searchParams.get('per_page') || 20);
			const page = Number(url.searchParams.get('page') || 1);
			req.reply({ body: auditPageBody(perPage, page, 2100) });
		}).as('audit');
	});

	afterEach(() => {
		i18n.changeLanguage('fa');
	});

	function mountAudit(options = {}) {
		cy.mount(
			withProviders(
				<SnackbarProvider maxSnack={3}>
					<AuditPage />
				</SnackbarProvider>,
				{ direction: 'rtl', language: 'fa', ...options }
			)
		);
	}

	function paginationLabels($pagination) {
		const root = $pagination[0];
		return {
			root: root.getAttribute('aria-label'),
			buttons: Array.from(root.querySelectorAll('button')).map((button) => ({
				aria: button.getAttribute('aria-label'),
				title: button.getAttribute('title'),
				disabled: button.disabled,
			})),
		};
	}

	it('uses Persian accessible names for previous, next and page-number controls', () => {
		mountAudit();
		cy.get('[data-testid="audit-table"] tbody tr').should('have.length', 20);
		cy.get('[data-testid="audit-pagination"]').should(($pagination) => {
			const labels = paginationLabels($pagination);
			const aris = labels.buttons.map((button) => button.aria).filter(Boolean);

			expect(labels.root, 'pagination landmark name').to.equal(
				i18n.t('common.paginationNavigation')
			);
			expect(aris).to.include(i18n.t('common.paginationPrevious'));
			expect(aris).to.include(i18n.t('common.paginationNext'));
			expect(aris).to.include(i18n.t('common.paginationPageCurrent', { page: 1 }));
			expect(aris).to.include(i18n.t('common.paginationPage', { page: 2 }));
			expect(aris).to.include(i18n.t('common.paginationPage', { page: 105 }));

			aris.forEach((label) => {
				expect(label, 'localized aria-label').to.be.a('string').and.not.empty;
				expect(label, 'no English pagination label').to.not.match(
					/Go to|previous|next|page\s*\d/i
				);
			});
			labels.buttons.forEach((button) => {
				if (button.title) {
					expect(button.title, 'localized title').to.not.match(
						/Go to|previous|next|page\s*\d/i
					);
				}
			});
		});
	});

	it('keeps English accessible names in the English locale', () => {
		mountAudit({ direction: 'ltr', language: 'en' });
		cy.then(() => i18n.changeLanguage('en'));

		cy.get('[data-testid="audit-table"] tbody tr').should('have.length', 20);
		cy.get('[data-testid="audit-pagination"]').should(($pagination) => {
			const labels = paginationLabels($pagination);
			const aris = labels.buttons.map((button) => button.aria).filter(Boolean);

			expect(labels.root, 'pagination landmark name').to.equal('pagination navigation');
			expect(aris).to.include('Go to previous page');
			expect(aris).to.include('Go to next page');
			expect(aris).to.include('page 1');
			expect(aris).to.include('Go to page 2');
			expect(aris).to.include('Go to page 105');
			aris.forEach((label) => {
				expect(label, 'English aria-label').to.match(
					/^(Go to (previous|next|first|last) page|Go to page \d+|page \d+)$/
				);
			});
		});
	});
});
