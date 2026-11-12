import React from 'react';
import RuleFormDialog from '../../assets/src/components/rules/RuleFormDialog';
import { normalizeBool } from '../../assets/src/pages/DashboardPage';
import { withProviders } from './support/withProviders';

const sampleCapabilities = ['edit_posts', 'manage_options', 'publish_posts'];
const sampleRoles = [
	{ role_key: 'editor', display_name: 'Editor' },
	{ role_key: 'subscriber', display_name: 'Subscriber' },
];

describe('normalizeBool (boolean-like contract)', () => {
	it('treats string "0" as false - regression guard for the inactive-rule reactivation bug', () => {
		expect(normalizeBool('0')).to.equal(false);
		expect(normalizeBool('1')).to.equal(true);
		expect(normalizeBool(0)).to.equal(false);
		expect(normalizeBool(1)).to.equal(true);
		expect(normalizeBool(false)).to.equal(false);
		expect(normalizeBool(true)).to.equal(true);
		expect(normalizeBool('false')).to.equal(false);
		expect(normalizeBool('true')).to.equal(true);
		expect(normalizeBool(null)).to.equal(false);
		expect(normalizeBool(undefined)).to.equal(false);
	});
});

describe('<RuleFormDialog /> - editing an inactive rule', () => {
	it('REGRESSION: pre-fills is_active=false when the API returns the string "0"', () => {
		// The REST API returns database integers as JSON numbers, but any
		// caching/object layer can surface them as strings. Boolean("0") is
		// true in JS, which silently REACTIVATED an inactive rule on edit.
		const inactiveRule = {
			rule_name: 'Inactive Rule',
			description: '',
			capability_key: 'edit_posts',
			role_key: '',
			match_logic: 'AND',
			rule_action: 'deny',
			priority: 10,
			is_active: '0',
			conditions: [{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } }],
		};

		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={inactiveRule}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-is-active-switch"]')
			.should('not.be.checked');
	});

	it('pre-fills is_active=true when the API returns the string "1"', () => {
		const activeRule = {
			rule_name: 'Active Rule',
			description: '',
			capability_key: 'edit_posts',
			role_key: '',
			match_logic: 'AND',
			rule_action: 'deny',
			priority: 10,
			is_active: '1',
			conditions: [{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } }],
		};

		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={activeRule}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-is-active-switch"]').should('be.checked');
	});
});

describe('<RuleFormDialog /> - protected capabilities', () => {
	it('disables protected capability options and shows the lockout warning', () => {
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		// The searchable selector only renders options while the listbox is
		// open, so the test opens it first (same interaction a user performs).
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get('[data-testid="rule-capability-option-manage_options"]')
			.should('have.attr', 'aria-disabled', 'true');
		cy.get('[data-testid="rule-capability-option-edit_posts"]')
			.should('not.have.attr', 'aria-disabled', 'true');
	});
});

describe('<RuleFormDialog /> - searchable capability selector', () => {
	it('filters the capability list as the user types and keeps the raw stored value', () => {
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-capability-select"]').type('publish');
		cy.get('[data-testid="rule-capability-option-publish_posts"]').should('exist');
		cy.get('[data-testid="rule-capability-option-edit_posts"]').should('not.exist');

		cy.get('[data-testid="rule-capability-option-publish_posts"]').click();
		cy.get('[data-testid="rule-capability-select"]').should('have.value', 'publish_posts');
	});

	it('shows a no-results message for unmatched searches without changing the stored value', () => {
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-capability-select"]').type('zzz_no_match');
		cy.contains('.MuiAutocomplete-noOptions', /قابلیتی یافت نشد|No capability found/i).should('be.visible');

		// Clearing the search restores the full option list.
		cy.get('[data-testid="rule-capability-select"]').clear();
		cy.get('[data-testid="rule-capability-option-edit_posts"]').should('exist');
	});

	it('pre-fills an existing rule capability for editing', () => {
		const initialRule = {
			rule_name: 'Edit-cap pre-fill',
			capability_key: 'publish_posts',
			role_key: 'editor',
			is_active: true,
			conditions: [{ type: 'ip', value: { mode: 'whitelist', ips: ['127.0.0.1'] } }],
		};

		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={initialRule}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-capability-select"]').should('have.value', 'publish_posts');
	});
});

describe('<RuleFormDialog /> - validation', () => {
	it('shows a required-field error when submitting without a rule name', () => {
		const onSubmit = cy.stub().as('onSubmit');
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={onSubmit}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="submit-rule-form"]').click();
		cy.get('[data-testid="rule-name-input"]').should(
			'have.attr', 'aria-invalid', 'true'
		);
		cy.get('@onSubmit').should('not.have.been.called');
	});

	it('REGRESSION (silent submission): the conditions requirement is surfaced, not silently swallowed', () => {
		const onSubmit = cy.stub().as('onSubmit');
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={onSubmit}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-name-input"]').type('Valid name');
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get('[data-testid="rule-capability-option-edit_posts"]').click();

		// No condition configured: submitting MUST NOT proceed AND the user
		// must get an explicit explanation instead of a silent no-op.
		cy.get('[data-testid="submit-rule-form"]').click();
		cy.get('@onSubmit').should('not.have.been.called');
		cy.get('[data-testid="no-conditions-alert"]')
			.should('be.visible')
			.and('contain.text', 'شرط');
	});

	it('surfaces an invalid condition value with a per-condition message', () => {
		const onSubmit = cy.stub().as('onSubmit');
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={onSubmit}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-name-input"]').type('IP rule');
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get('[data-testid="rule-capability-option-edit_posts"]').click();
		cy.get('[data-testid="add-condition-ip"]').click();

		// An empty IP list is invalid client-side AND server-side.
		cy.get('[data-testid="submit-rule-form"]').click();
		cy.get('[data-testid="conditions-error"]').should('be.visible').and('contain.text', 'IP');
		cy.get('@onSubmit').should('not.have.been.called');
	});

	it('shows a "no conditions" warning until at least one condition is added', () => {
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="no-conditions-alert"]').should('be.visible');
		cy.get('[data-testid="add-condition-time"]').click();
		cy.get('[data-testid="no-conditions-alert"]').should('not.exist');
	});
});

describe('<RuleFormDialog /> - condition management', () => {
	it('adds a new condition card for each of the 4 supported types', () => {
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		['time', 'ip', 'ownership', 'user_meta'].forEach((type) => {
			cy.get(`[data-testid="add-condition-${type}"]`).click();
		});

		cy.get('[data-testid="conditions-list"]').children().should('have.length', 4);
	});

	it('removes a condition card when its remove button is clicked', () => {
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="add-condition-time"]').click();
		cy.get('[data-testid="add-condition-ip"]').click();
		cy.get('[data-testid="conditions-list"]').children().should('have.length', 2);

		cy.get('[data-testid="condition-0-remove"]').click();
		cy.get('[data-testid="conditions-list"]').children().should('have.length', 1);
	});
});

describe('<RuleFormDialog /> - editing an existing rule (pre-fill)', () => {
	it('pre-fills the form fields from initialRule', () => {
		const initialRule = {
			rule_name: 'Office Hours Only',
			description: 'Restrict to business hours',
			capability_key: 'edit_posts',
			role_key: 'editor',
			match_logic: 'AND',
			rule_action: 'deny',
			priority: 5,
			is_active: true,
			conditions: [{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } }],
		};

		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={initialRule}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-name-input"]').should('have.value', 'Office Hours Only');
		cy.get('[data-testid="rule-priority-input"]').should('have.value', '5');
		cy.get('[data-testid="conditions-list"]').children().should('have.length', 1);
		cy.get('[data-testid="condition-0-start-time"]').should('have.value', '09:00');
	});
});

describe('<RuleFormDialog /> - submission', () => {
	it('calls onSubmit with the full form payload once required fields and a condition are filled in', () => {
		const onSubmit = cy.stub().as('onSubmit').callsFake((values, helpers) => helpers.setSubmitting(false));

		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={onSubmit}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="rule-name-input"]').type('My Test Rule');
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get('[data-testid="rule-capability-option-edit_posts"]').click();
		cy.get('[data-testid="add-condition-time"]').click();
		cy.get('[data-testid="condition-0-start-time"]').type('09:00');
		// The time condition is only valid with BOTH bounds
		// (validateConditionShape: hasStart !== hasEnd -> timeIncomplete),
		// mirroring the server contract. The incomplete condition in the
		// original version of this test was correctly rejected.
		cy.get('[data-testid="condition-0-end-time"]').type('17:00');

		cy.get('[data-testid="submit-rule-form"]').click();

		cy.get('@onSubmit').should('have.been.calledOnce');
		cy.get('@onSubmit').should(
			'have.been.calledWith',
			Cypress.sinon.match({
				rule_name: 'My Test Rule',
				capability_key: 'edit_posts',
			})
		);
	});

	it('calls onClose when the cancel button is clicked', () => {
		const onClose = cy.stub().as('onClose');
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={onClose}
					onSubmit={cy.stub()}
					initialRule={null}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);

		cy.get('[data-testid="cancel-rule-form"]').click();
		cy.get('@onClose').should('have.been.calledOnce');
	});
});
