import React from 'react';
import i18n from '../../assets/src/i18n';
import LifecyclePage from '../../assets/src/pages/LifecyclePage';
import InspectorPage from '../../assets/src/pages/InspectorPage';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * v1.1.5 UI contracts for the two new administration screens.
 *
 * Lifecycle: the list shows the stored assignment with its derived status and
 * offers the actions that are valid for that status.
 * Inspector: a confirmed result is rendered with its checks and limitations,
 * and the limitation text is always visible - the tool never claims to be a
 * universal permission simulator.
 */

const API = '/wp-json/synergy-role-manager/v1';

function mountPage(node) {
	cy.mount(withProviders(node, { store: buildTestStore() }));
}

describe('Role Lifecycle page', () => {
	beforeEach(() => {
		cy.intercept('GET', `${API}/roles*`, {
			statusCode: 200,
			body: [{ role_key: 'editor', display_name: 'Editor' }],
		});
		cy.intercept('GET', `${API}/lifecycles/users*`, {
			statusCode: 200,
			body: [{ id: 5, user_login: 'user5', display_name: 'User Five' }],
		});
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
					{
						id: 2,
						user_id: 6,
						user_login: 'user6',
						display_name: 'User Six',
						role_key: 'editor',
						role_name: 'Editor',
						status: 'expired',
						expires_at: '2026-01-01 10:00:00',
						expires_local: '2026-01-01 13:30',
						days_left: 0,
						renewal_count: 1,
					},
				],
				behavior: 'remove_role',
				expiring_days: 7,
			},
		});
	});

	it('shows the assignments with their derived status and explains the expiry behavior', () => {
		mountPage(<LifecyclePage />);

		cy.get('[data-testid="lifecycle-row-1"]').should('contain', 'User Five');
		cy.get('[data-testid="lifecycle-status-1"]').should(
			'contain',
			i18n.t('lifecycle.status.active')
		);
		cy.get('[data-testid="lifecycle-status-2"]').should(
			'contain',
			i18n.t('lifecycle.status.expired')
		);

		// An active assignment can be renewed; an expired one cannot.
		cy.get('[data-testid="lifecycle-renew-1"]').should('exist');
		cy.get('[data-testid="lifecycle-renew-2"]').should('not.exist');
		cy.get('[data-testid="lifecycle-history-2"]').should('exist');

		cy.get('[data-testid="lifecycle-behavior-note"]').should(
			'contain',
			i18n.t('lifecycle.behaviorRemove')
		);

		// WP-Cron is request-driven: the page must not promise exact-time removal.
		cy.get('[data-testid="lifecycle-cron-note"]').should(
			'contain',
			i18n.t('lifecycle.cronNote')
		);
	});

	it('opens the creation dialog with both expiry modes', () => {
		mountPage(<LifecyclePage />);

		cy.get('[data-testid="lifecycle-add-button"]').click();
		cy.get('[data-testid="lifecycle-create-dialog"]').should('be.visible');
		cy.get('[data-testid="lifecycle-role-select"]').should('exist');
		cy.get('[data-testid="lifecycle-mode-select"]').should('exist');
		cy.get('[data-testid="lifecycle-duration-input"]').should('exist');
	});

	it('blocks assignment submit and shows a localized message for invalid durations (F-16)', () => {
		cy.intercept('POST', `${API}/lifecycles`, {
			statusCode: 201,
			body: {
				id: 99,
				expires_at: '2027-01-20 10:00:00',
				assignment: {
					id: 99,
					user_id: 5,
					user_login: 'user5',
					display_name: 'User Five',
					role_key: 'editor',
					role_name: 'Editor',
					status: 'active',
					expires_at: '2027-01-20 10:00:00',
					expires_local: '2027-01-20 13:30',
					days_left: 30,
					renewal_count: 0,
				},
			},
		}).as('createAssignment');

		mountPage(<LifecyclePage />);

		cy.get('[data-testid="lifecycle-add-button"]').click();
		cy.get('[data-testid="lifecycle-user-select"]').find('input').click();
		cy.contains('[role="option"]', 'User Five').click();
		cy.get('[data-testid="lifecycle-role-select"]').find('[role="combobox"]').click();
		cy.contains('[role="option"]', 'Editor').click();

		const submit = () => cy.get('[data-testid="lifecycle-create-submit"]');
		const duration = () => cy.get('[data-testid="lifecycle-duration-input"]').find('input');

		// Default 30 days is valid.
		submit().should('not.be.disabled');

		['0', '-5', '1.5', '3651'].forEach((invalid) => {
			duration().clear().type(invalid);
			submit().should('be.disabled');
			duration().should('have.attr', 'aria-invalid', 'true');
			cy.get('[data-testid="lifecycle-create-dialog"]').should(
				'contain',
				i18n.t('lifecycle.durationInvalid')
			);
		});

		// Empty is invalid as well and never submits.
		duration().clear();
		submit().should('be.disabled');

		// A valid whole number re-enables submit and sends a numeric value.
		duration().clear().type('1');
		duration().should('not.have.attr', 'aria-invalid', 'true');
		submit().should('not.be.disabled').click();
		cy.wait('@createAssignment').its('request.body.duration_days').should('equal', 1);
	});

	it('blocks renewal submit and shows a localized message for invalid durations (F-16)', () => {
		mountPage(<LifecyclePage />);

		cy.get('[data-testid="lifecycle-renew-1"]').click();
		cy.get('[data-testid="lifecycle-renew-dialog"]').should('be.visible');

		const submit = () => cy.get('[data-testid="lifecycle-renew-submit"]');
		const days = () => cy.get('[data-testid="lifecycle-renew-days"]').find('input');

		submit().should('not.be.disabled');

		['0', '-2', '1.5', '3651'].forEach((invalid) => {
			days().clear().type(invalid);
			submit().should('be.disabled');
			days().should('have.attr', 'aria-invalid', 'true');
			cy.get('[data-testid="lifecycle-renew-dialog"]').should(
				'contain',
				i18n.t('lifecycle.durationInvalid')
			);
		});

		days().clear().type('10');
		submit().should('not.be.disabled');
	});
});

describe('Access Inspector page', () => {
	beforeEach(() => {
		cy.intercept('GET', `${API}/roles*`, {
			statusCode: 200,
			body: [{ role_key: 'subscriber', display_name: 'Subscriber' }],
		});
		cy.intercept('GET', `${API}/lifecycles/users*`, { statusCode: 200, body: [] });
		cy.intercept('POST', `${API}/access-inspector`, {
			statusCode: 200,
			body: {
				url: 'https://example.test/about/',
				path: '/about/',
				subject: { type: 'role', key: 'subscriber', label: 'Subscriber', roles: ['subscriber'] },
				target: { resolution: 'post', post_id: 42, explanation: 'Published page.' },
				overall: 'allowed',
				checks: [
					{
						id: 'wordpress-visibility',
						source: 'wordpress',
						result: 'allow',
						label: 'WordPress content visibility',
						capability: '',
						explanation: 'Published content requires no capability.',
					},
				],
				limitations: ['WordPress has no central URL-permission registry.'],
				links: [{ label: 'Rule Builder', url: '#/rules' }],
			},
		});
	});

	it('renders a confirmed result with its checks, limitations and links', () => {
		mountPage(<InspectorPage />);

		cy.get('[data-testid="inspector-url"]').type('https://example.test/about/');
		cy.get('[data-testid="inspector-role-select"]').click();
		cy.contains('li', 'Subscriber').click();
		cy.get('[data-testid="inspector-run"]').click();

		cy.get('[data-testid="inspector-overall-allowed"]').should(
			'contain',
			i18n.t('inspector.overall.allowed')
		);
		cy.get('[data-testid="inspector-check-wordpress-visibility"]').should('exist');
		cy.get('[data-testid="inspector-result"]').should(
			'contain',
			'no central URL-permission registry'
		);
		cy.contains('a', 'Rule Builder').should('have.attr', 'href', '#/rules');
	});

	it('shows a server error instead of a fabricated result', () => {
		cy.intercept('POST', `${API}/access-inspector`, {
			statusCode: 400,
			body: { code: 'arm_inspector_external_url', message: 'This URL is not on this site.' },
		});

		mountPage(<InspectorPage />);

		cy.get('[data-testid="inspector-url"]').type('https://other.example/x/');
		cy.get('[data-testid="inspector-role-select"]').click();
		cy.contains('li', 'Subscriber').click();
		cy.get('[data-testid="inspector-run"]').click();

		cy.get('[data-testid="inspector-error"]').should('be.visible');
		cy.get('[data-testid="inspector-result"]').should('not.exist');
	});
});
