import React from 'react';
import i18n from '../../assets/src/i18n';
import InspectorPage from '../../assets/src/pages/InspectorPage';
import SimulatorPage from '../../assets/src/pages/SimulatorPage';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * F-18 contracts: Access Inspector and Permission Simulator must not present
 * an old result/comparison as the answer for changed inputs or after an error,
 * and a late response from an invalidated request must be ignored.
 */
const API = '/wp-json/synergy-role-manager/v1';

function inspectorBody(url, label) {
	return {
		url,
		path: '/about/',
		subject: { type: 'role', key: 'subscriber', label, roles: ['subscriber'] },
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
	};
}

function simulatorBody(role) {
	return {
		read_only: true,
		current: { access: 'restricted', rule: null, runtime_conditions: [], roles: [role] },
		hypothetical: { access: 'restricted', rule: null, runtime_conditions: [], roles: [role] },
		differences: [],
		limitations: ['Read-only evaluation.', 'Does not persist anything.'],
	};
}

function mountInspector() {
	cy.mount(withProviders(<InspectorPage />, { store: buildTestStore() }));
}

function mountSimulator() {
	cy.mount(withProviders(<SimulatorPage />, { store: buildTestStore() }));
}

function stubSharedLookups() {
	cy.intercept('GET', `${API}/roles*`, {
		statusCode: 200,
		body: [{ role_key: 'subscriber', display_name: 'Subscriber' }],
	});
	cy.intercept('GET', `${API}/capabilities*`, {
		statusCode: 200,
		body: [{ capability_key: 'read' }],
	});
	cy.intercept('GET', `${API}/lifecycles/users*`, {
		statusCode: 200,
		body: [{ id: 7, user_login: 'user7', display_name: 'User Seven' }],
	});
}

describe('Access Inspector - stale result/comparison guards (F-18)', () => {
	beforeEach(() => {
		stubSharedLookups();
		cy.intercept('POST', `${API}/access-inspector/compare`, {
			statusCode: 200,
			body: [
				{
					role_key: 'subscriber',
					role_name: 'Subscriber',
					overall: 'allowed',
					checks: [{ result: 'allow' }],
				},
			],
		});
	});

	function selectSubscriber() {
		cy.get('[data-testid="inspector-role-select"]').find('[role="combobox"]').click();
		cy.contains('[role="option"]', 'Subscriber').click();
	}

	it('clears both result and comparison when the subject type changes', () => {
		cy.intercept('POST', `${API}/access-inspector`, (req) =>
			req.reply({ statusCode: 200, body: inspectorBody(req.body.url, 'Initial Result') })
		);

		mountInspector();
		cy.get('[data-testid="inspector-url"]').find('input').type('https://example.test/about/');
		selectSubscriber();
		cy.get('[data-testid="inspector-run"]').click();
		cy.get('[data-testid="inspector-result"]').should('contain', 'Initial Result');

		cy.get('[data-testid="inspector-compare"]').click();
		cy.get('[data-testid="inspector-comparison"]').should('be.visible');
		cy.get('[data-testid="inspector-result"]').should('be.visible');

		cy.get('[data-testid="inspector-subject-type"]').find('button').eq(1).click();

		cy.get('[data-testid="inspector-result"]').should('not.exist');
		cy.get('[data-testid="inspector-comparison"]').should('not.exist');
		cy.get('[data-testid="inspector-error"]').should('not.exist');
	});

	it('clears result, comparison and errors as soon as the URL changes', () => {
		cy.intercept('POST', `${API}/access-inspector`, (req) =>
			req.reply({ statusCode: 200, body: inspectorBody(req.body.url, 'Initial Result') })
		);

		mountInspector();
		cy.get('[data-testid="inspector-url"]').find('input').type('https://example.test/about/');
		selectSubscriber();
		cy.get('[data-testid="inspector-run"]').click();
		cy.get('[data-testid="inspector-result"]').should('be.visible');
		cy.get('[data-testid="inspector-compare"]').click();
		cy.get('[data-testid="inspector-comparison"]').should('be.visible');

		cy.get('[data-testid="inspector-url"]').find('input').clear();

		cy.get('[data-testid="inspector-result"]').should('not.exist');
		cy.get('[data-testid="inspector-comparison"]').should('not.exist');
		cy.get('[data-testid="inspector-error"]').should('not.exist');
		cy.get('[data-testid="inspector-run"]').should('be.disabled');
		cy.get('[data-testid="inspector-compare"]').should('be.disabled');
		cy.contains(i18n.t('inspector.empty')).should('be.visible');
	});

	it('clears the previous result when a later run fails validation', () => {
		let calls = 0;
		cy.intercept('POST', `${API}/access-inspector`, (req) => {
			calls += 1;
			if (calls === 1) {
				req.reply({ statusCode: 200, body: inspectorBody(req.body.url, 'First Result') });
			} else {
				req.reply({
					statusCode: 400,
					body: { code: 'arm_inspector_external_url', message: 'This URL is not on this site.' },
				});
			}
		});

		mountInspector();
		cy.get('[data-testid="inspector-url"]').find('input').type('https://example.test/about/');
		selectSubscriber();
		cy.get('[data-testid="inspector-run"]').click();
		cy.get('[data-testid="inspector-result"]').should('contain', 'First Result');

		cy.get('[data-testid="inspector-run"]').click();
		cy.get('[data-testid="inspector-error"]').should('be.visible');
		cy.get('[data-testid="inspector-result"]').should('not.exist');
		cy.get('[data-testid="inspector-comparison"]').should('not.exist');
	});

	it('ignores a slow response from an invalidated request after inputs change', () => {
		cy.intercept('POST', `${API}/access-inspector`, (req) => {
			const url = String(req.body.url || '');
			if (url.includes('slow')) {
				req.reply({ delay: 600, body: inspectorBody(url, 'Slow Result') });
			} else {
				req.reply({ delay: 30, body: inspectorBody(url, 'Fast Result') });
			}
		});

		mountInspector();
		selectSubscriber();
		cy.get('[data-testid="inspector-url"]').find('input').type('https://example.test/slow/');
		cy.get('[data-testid="inspector-run"]').click();

		// Changing the URL invalidates the pending slow request and re-enables
		// the run action for the new inputs.
		cy.get('[data-testid="inspector-url"]').find('input').clear().type('https://example.test/fast/');
		cy.get('[data-testid="inspector-run"]').should('not.be.disabled').click();

		cy.get('[data-testid="inspector-result"]', { timeout: 5000 }).should('contain', 'Fast Result');
		cy.wait(900);
		cy.get('[data-testid="inspector-result"]').should('contain', 'Fast Result');
		cy.get('[data-testid="inspector-result"]').should('not.contain', 'Slow Result');
		cy.get('[data-testid="inspector-error"]').should('not.exist');
	});
});

describe('Permission Simulator - stale result guards (F-18)', () => {
	beforeEach(() => {
		stubSharedLookups();
	});

	function selectSubscriber() {
		cy.get('[data-testid="simulator-role-select"]').find('[role="combobox"]').click();
		cy.contains('[role="option"]', 'Subscriber').click();
	}

	it('clears the displayed result as soon as any input changes', () => {
		cy.intercept('POST', `${API}/simulator`, (req) =>
			req.reply({ statusCode: 200, body: simulatorBody('role-fast') })
		);

		mountSimulator();
		selectSubscriber();
		cy.get('[data-testid="simulator-url"]').type('https://example.test/fast/');
		cy.get('[data-testid="simulator-run"]').click();
		cy.get('[data-testid="simulator-result"]').should('contain', 'role-fast');

		cy.get('[data-testid="simulator-url"]').type('/edited');
		cy.get('[data-testid="simulator-result"]').should('not.exist');
		cy.get('[data-testid="simulator-error"]').should('not.exist');
		cy.contains(i18n.t('simulator.empty')).should('be.visible');

		// Editing a different input after another run clears the result too.
		cy.get('[data-testid="simulator-run"]').click();
		cy.get('[data-testid="simulator-result"]').should('contain', 'role-fast');
		cy.get('[data-testid="simulator-post-id"]').clear().type('42');
		cy.get('[data-testid="simulator-result"]').should('not.exist');
	});

	it('clears the previous result when a later run returns an error', () => {
		let calls = 0;
		cy.intercept('POST', `${API}/simulator`, (req) => {
			calls += 1;
			if (calls === 1) {
				req.reply({ statusCode: 200, body: simulatorBody('role-first') });
			} else {
				req.reply({
					statusCode: 400,
					body: { code: 'arm_simulator_invalid_target', message: 'This URL is not on this site.' },
				});
			}
		});

		mountSimulator();
		selectSubscriber();
		cy.get('[data-testid="simulator-url"]').type('https://example.test/fast/');
		cy.get('[data-testid="simulator-run"]').click();
		cy.get('[data-testid="simulator-result"]').should('contain', 'role-first');

		cy.get('[data-testid="simulator-run"]').click();
		cy.get('[data-testid="simulator-error"]').should('be.visible');
		cy.get('[data-testid="simulator-result"]').should('not.exist');
	});

	it('ignores a slow response from an invalidated request after inputs change', () => {
		cy.intercept('POST', `${API}/simulator`, (req) => {
			const url = String(req.body.url || '');
			if (url.includes('slow')) {
				req.reply({ delay: 600, body: simulatorBody('role-slow') });
			} else {
				req.reply({ delay: 30, body: simulatorBody('role-fast') });
			}
		});

		mountSimulator();
		selectSubscriber();
		cy.get('[data-testid="simulator-url"]').type('https://example.test/slow/');
		cy.get('[data-testid="simulator-run"]').click();

		cy.get('[data-testid="simulator-url"]').clear().type('https://example.test/fast/');
		cy.get('[data-testid="simulator-run"]').should('not.be.disabled').click();

		cy.get('[data-testid="simulator-result"]', { timeout: 5000 }).should('contain', 'role-fast');
		cy.wait(900);
		cy.get('[data-testid="simulator-result"]').should('contain', 'role-fast');
		cy.get('[data-testid="simulator-result"]').should('not.contain', 'role-slow');
		cy.get('[data-testid="simulator-error"]').should('not.exist');
	});
});
