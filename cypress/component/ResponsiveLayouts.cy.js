import React from 'react';
import { SnackbarProvider } from 'notistack';
import LifecyclePage from '../../assets/src/pages/LifecyclePage';
import RulesPage from '../../assets/src/pages/RulesPage';
import { withProviders, buildTestStore } from './support/withProviders';
import i18n from '../../assets/src/i18n';

/**
 * Focused responsive contracts for Group B layout fixes.
 *
 * 288x640 CSS px is the viewport produced by a 360x800 device at 125% browser
 * zoom, where the audit reproduced document/card overflow.
 */
const API = '/wp-json/synergy-role-manager/v1';

function mountWithSnackbar(node) {
	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={3}>{node}</SnackbarProvider>,
			{ store: buildTestStore() }
		)
	);
}

describe('Role Lifecycle page - narrow zoomed layout (F-03)', () => {
	beforeEach(() => {
		cy.intercept('GET', `${API}/roles*`, {
			statusCode: 200,
			body: [{ role_key: 'editor', display_name: 'Editor' }],
		});
		cy.intercept('GET', `${API}/lifecycles/users*`, { statusCode: 200, body: [] });
		cy.intercept('GET', `${API}/lifecycles*`, {
			statusCode: 200,
			body: {
				items: [
					{
						id: 1,
						user_id: 5,
						user_login: 'user5',
						display_name: 'User Five',
						role_key: 'editor',
						role_name: 'Editor',
						status: 'active',
						expires_at: '2026-12-31 20:29:59',
						expires_local: '2026-12-31 23:59',
						days_left: 22,
						renewal_count: 0,
					},
				],
				behavior: 'remove_role',
				expiring_days: 7,
			},
		});
	});

	it('does not overflow the document horizontally at 288px CSS width', () => {
		cy.viewport(288, 640);
		mountWithSnackbar(<LifecyclePage />);

		cy.get('[data-testid="lifecycle-row-1"]').should('be.visible');

		cy.document().should((doc) => {
			const root = doc.documentElement;
			expect(root.scrollWidth, 'document scrollWidth').to.be.at.most(root.clientWidth);
		});

		// The settings controls and status filter must fit inside their
		// containers instead of forcing fixed min-widths.
		cy.get('[data-testid="lifecycle-behavior-select"]')
			.closest('.MuiFormControl-root')
			.then(($field) => {
				const paper = $field.closest('.MuiPaper-root')[0].getBoundingClientRect();
				const rect = $field[0].getBoundingClientRect();
				expect(rect.left).to.be.at.least(paper.left - 0.5);
				expect(rect.right).to.be.at.most(paper.right + 0.5);
			});
		cy.get('[data-testid="lifecycle-status-filter"]')
			.closest('.MuiFormControl-root')
			.then(($field) => {
				const rect = $field[0].getBoundingClientRect();
				expect(rect.width).to.be.at.most(288);
			});
	});
});

describe('Rules page - card action controls at narrow zoomed width (F-02)', () => {
	beforeEach(() => {
		cy.intercept('GET', `${API}/rules`, {
			statusCode: 200,
			body: [
				{
					id: 326,
					rule_name: i18n.t('rules.createRule'),
					description: '',
					target_type: 'capability',
					target_value: 'edit_posts',
					capability_key: 'edit_posts',
					role_key: 'editor',
					match_logic: 'AND',
					rule_action: 'deny',
					action_config: '{}',
					priority: 10,
					is_active: 1,
					conditions: [{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } }],
				},
			],
		});
		cy.intercept('GET', `${API}/roles*`, { statusCode: 200, body: [] });
		cy.intercept('GET', `${API}/capabilities*`, { statusCode: 200, body: [] });
	});

	it('keeps every card action button fully inside the card at 288px CSS width', () => {
		cy.viewport(288, 640);
		mountWithSnackbar(<RulesPage />);

		cy.get('[data-testid="rule-row-326"]').should('be.visible');

		cy.get('[data-testid="rule-row-326"]').within(() => {
			cy.get('[data-testid^="toggle-rule-button-"], [data-testid^="rule-move-up-"], [data-testid^="rule-move-down-"], [data-testid^="duplicate-rule-button-"], [data-testid^="edit-rule-button-"], [data-testid^="delete-rule-button-"]').then(
				($buttons) => {
					expect($buttons.length, 'all six action buttons').to.equal(6);
					const card = $buttons[0].closest('.MuiCard-root').getBoundingClientRect();
					$buttons.each((_, button) => {
						const rect = button.getBoundingClientRect();
						expect(rect.left, button.dataset.testid).to.be.at.least(card.left - 0.5);
						expect(rect.right, button.dataset.testid).to.be.at.most(card.right + 0.5);
						expect(rect.width, button.dataset.testid).to.be.greaterThan(0);
					});
				}
			);
		});

		cy.document().should((doc) => {
			const root = doc.documentElement;
			expect(root.scrollWidth, 'document scrollWidth').to.be.at.most(root.clientWidth);
		});
	});
});
