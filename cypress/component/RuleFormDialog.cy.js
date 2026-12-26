import React from 'react';
import RuleFormDialog from '../../assets/src/components/rules/RuleFormDialog';
import { normalizeBool } from '../../assets/src/pages/DashboardPage';
import i18n from '../../assets/src/i18n';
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

		cy.get('[data-testid="no-conditions-alert"]').should('exist');
		cy.get('[data-testid="no-conditions-alert"]').scrollIntoView().should('be.visible');
		cy.get('[data-testid="add-condition-time"]').click();
		cy.get('[data-testid="no-conditions-alert"]').should('not.exist');
	});
});

describe('<RuleFormDialog /> - footer visibility (F-12)', () => {
	[
		{ width: 1366, height: 768 },
		{ width: 288, height: 640 },
	].forEach(({ width, height }) => {
		it(`keeps the Cancel/Save footer visible inside the dialog paper at ${width}x${height}`, () => {
			cy.viewport(width, height);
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

			cy.get('[data-testid="rule-form-dialog"] .MuiDialog-paper').should('be.visible');

			// The content area is the scrolling region; the footer stays fixed
			// between the paper edges without scrolling the dialog.
			cy.get('[data-testid="rule-form-dialog"] .MuiDialogContent-root').should(($content) => {
				expect($content[0].scrollHeight, 'scrollable content').to.be.greaterThan($content[0].clientHeight);
			});

			cy.get('[data-testid="rule-form-actions"]').should(($actions) => {
				const paper = $actions[0].closest('.MuiDialog-paper').getBoundingClientRect();
				const rect = $actions[0].getBoundingClientRect();
				expect(rect.top, 'footer top within paper').to.be.at.least(paper.top - 0.5);
				expect(rect.bottom, 'footer bottom within paper').to.be.at.most(paper.bottom + 0.5);
				expect(rect.bottom, 'footer inside viewport').to.be.at.most(window.innerHeight + 0.5);
				expect(rect.left, 'footer left inside viewport').to.be.at.least(-0.5);
				expect(rect.right, 'footer right inside viewport').to.be.at.most(window.innerWidth + 0.5);

				const buttons = $actions[0].querySelectorAll('button');
				expect(buttons.length, 'cancel and save buttons').to.equal(2);
				buttons.forEach((button) => {
					const buttonRect = button.getBoundingClientRect();
					expect(buttonRect.width, 'button width').to.be.greaterThan(0);
					expect(buttonRect.left, 'button left').to.be.at.least(rect.left - 0.5);
					expect(buttonRect.right, 'button right').to.be.at.most(rect.right + 0.5);
					expect(buttonRect.bottom, 'button bottom').to.be.at.most(paper.bottom + 0.5);
				});
			});

			cy.get('[data-testid="submit-rule-form"]').should('be.visible');
			cy.get('[data-testid="cancel-rule-form"]').should('be.visible');
		});
	});
});

describe('<RuleFormDialog /> - localized rule summary (F-06)', () => {
	const twoConditions = [
		{ type: 'login_state', value: { state: 'authenticated' } },
		{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } },
	];

	function mountSummary(matchLogic) {
		cy.mount(
			withProviders(
				<RuleFormDialog
					open={true}
					onClose={cy.stub()}
					onSubmit={cy.stub()}
					initialRule={{
						rule_name: 'Summary joiners',
						capability_key: 'edit_posts',
						role_key: '',
						match_logic: matchLogic,
						rule_action: 'deny',
						priority: 10,
						is_active: true,
						conditions: twoConditions,
					}}
					capabilityOptions={sampleCapabilities}
					roleOptions={sampleRoles}
				/>
			)
		);
	}

	it('renders the localized AND joiner instead of the raw contentAccess.and key', () => {
		mountSummary('AND');

		cy.get('[data-testid="rule-summary"]')
			.invoke('text')
			.then((text) => {
				expect(text).to.contain(i18n.t('contentAccess.and'));
				expect(text).not.to.contain('contentAccess.and');
				expect(text).not.to.contain('contentAccess.or');
				expect(text).not.to.contain('contentAccess.');
			});
	});

	it('renders the localized OR joiner instead of the raw contentAccess.or key', () => {
		mountSummary('OR');

		cy.get('[data-testid="rule-summary"]')
			.invoke('text')
			.then((text) => {
				expect(text).to.contain(i18n.t('contentAccess.or'));
				expect(text).not.to.contain('contentAccess.or');
				expect(text).not.to.contain('contentAccess.and');
				expect(text).not.to.contain('contentAccess.');
			});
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

	it('keeps a condition local draft attached to its card across reorder and removal (SRM-1115-025)', () => {
		const initialRule = {
			rule_name: 'Draft tracking rule',
			capability_key: 'edit_posts',
			role_key: '',
			match_logic: 'AND',
			rule_action: 'deny',
			priority: 10,
			is_active: true,
			conditions: [
				{ type: 'user_identity', value: { user_ids: [12] } },
				{ type: 'time', value: { start_time: '09:00', end_time: '17:00' } },
			],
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

		// Local draft text ("12, ") differs from the parsed/committed value
		// ("12"), so an instance reuse after reorder would visibly drop it.
		cy.get('[data-testid="condition-0-user-ids"]').clear().type('12, ');
		cy.get('[data-testid="condition-0-user-ids"]').should('have.value', '12, ');

		// Programmatic click avoids blurring the active input (which would
		// legitimately clear its local draft) while still invoking the move.
		cy.get('[data-testid="condition-0-move-down"]').then(($btn) => {
			$btn[0].click();
		});

		cy.get('[data-testid="condition-0"]').should('have.attr', 'data-condition-type', 'time');
		cy.get('[data-testid="condition-1"]').should('have.attr', 'data-condition-type', 'user_identity');
		cy.get('[data-testid="condition-1-user-ids"]').should('have.value', '12, ');

		cy.get('[data-testid="condition-0-remove"]').then(($btn) => {
			$btn[0].click();
		});
		cy.get('[data-testid="condition-0"]').should('have.attr', 'data-condition-type', 'user_identity');
		cy.get('[data-testid="condition-0-user-ids"]').should('have.value', '12, ');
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

	it('strips internal stable condition ids from the submitted payload (SRM-1115-025)', () => {
		let submitted = null;
		const onSubmit = cy.stub()
			.callsFake((values, helpers) => {
				submitted = values;
				helpers.setSubmitting(false);
			})
			.as('onSubmit');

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

		cy.get('[data-testid="rule-name-input"]').type('Stripped ids rule');
		cy.get('[data-testid="rule-capability-select"]').click();
		cy.get('[data-testid="rule-capability-option-edit_posts"]').click();
		cy.get('[data-testid="add-condition-time"]').click();
		cy.get('[data-testid="condition-0-start-time"]').type('09:00');
		cy.get('[data-testid="condition-0-end-time"]').type('17:00');
		cy.get('[data-testid="submit-rule-form"]').click();

		cy.get('@onSubmit').should('have.been.calledOnce');
		cy.then(() => {
			expect(submitted).to.not.equal(null);
			expect(submitted.conditions).to.have.length(1);
			expect(submitted.conditions[0]).to.not.have.property('_uid');
			expect(submitted.conditions[0].type).to.equal('time');
		});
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
