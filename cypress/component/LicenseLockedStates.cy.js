import React from 'react';
import { SnackbarProvider } from 'notistack';
import i18n from '../../assets/src/i18n';
import App from '../../assets/src/App';
import RulesPage from '../../assets/src/pages/RulesPage';
import AuditPage from '../../assets/src/pages/AuditPage';
import AttributionPage from '../../assets/src/pages/AttributionPage';
import SettingsPage from '../../assets/src/pages/SettingsPage';
import RuleFormDialog from '../../assets/src/components/rules/RuleFormDialog';
import { withProviders, buildTestStore, resetLanguage } from './support/withProviders';

/**
 * Licensing UI contracts (v1.1.15).
 *
 * The server refuses every License-Protected operation with
 * 403/arm_license_required; these tests pin the *presentation* half:
 *
 *   - a locked screen must say why and must not offer a control that cannot
 *     succeed (no create/edit/delete/reconcile/save affordances);
 *   - Core screens must stay fully usable, because the licence never disables
 *     the whole plugin;
 *   - navigation keeps the protected entries visible with a lock indicator -
 *     a vanished menu entry would tell the operator nothing;
 *   - all three states are distinguishable, and both locales are wired.
 *
 * ARM_CONFIG is written onto the component-test window before mount; the
 * fail-closed reader treats anything other than `licenseActive === true` as
 * licensed-off, which is asserted in its own test at the bottom.
 */

const API = '/wp-json/synergy-role-manager/v1';

function useLicense(active, status) {
	cy.window().then((win) => {
		win.ARM_CONFIG = Object.assign({}, win.ARM_CONFIG, {
			licenseActive: active,
			licenseStatus: status,
		});
	});
}

function stubGet(resource, body) {
	cy.intercept('GET', `${API}/${resource}*`, { statusCode: 200, body });
}

function stubCoreLookups() {
	stubGet('rules', []);
	stubGet('roles', []);
	stubGet('capabilities', []);
	stubGet('attribution', []);
	stubGet('audit', { items: [], total: 0, page: 1, per_page: 20, total_pages: 0 });
	stubGet('settings', {
		backtrace_log_retention_days: 30,
		snapshot_retention_days: 90,
		enable_backtrace_tracking: true,
	});
}

function mountPage(node, options = {}) {
	// `language` is consumed by the project's cy.mount overwrite (which wraps
	// the tree in I18nextProvider and switches i18n before mounting); the rest
	// configures withProviders' theme direction / store.
	const { language, ...providerOptions } = options;

	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={3}>{node}</SnackbarProvider>,
			Object.assign({ store: buildTestStore() }, providerOptions)
		),
		language ? { language } : {}
	);
}

describe('License-Protected screens while the license is inactive', () => {
	beforeEach(() => {
		stubCoreLookups();
		useLicense(false, 'inactive');
	});

	it('locks rule management but keeps the stored rules readable', () => {
		mountPage(<RulesPage />);

		cy.get('[data-testid="license-locked-notice"]')
			.should('be.visible')
			.and('have.attr', 'data-license-status', 'inactive');

		// No affordance that the server would refuse anyway.
		cy.get('[data-testid="add-rule-button"]').should('not.exist');
		cy.get('[data-testid^="edit-rule-button-"]').should('not.exist');
		cy.get('[data-testid^="delete-rule-button-"]').should('not.exist');
	});

	it('renders the rule form as a locked explanation if it is ever opened', () => {
		cy.mount(
			withProviders(
				<RuleFormDialog
					open
					onClose={() => {}}
					onSubmit={() => {}}
					capabilityOptions={[]}
					roleOptions={[]}
				/>
			)
		);

		cy.get('[data-testid="rule-form-dialog"]').should(
			'contain',
			i18n.t('license.lockedTitle')
		);
		// The point: no editable form is presented at all.
		cy.get('[data-testid="rule-form-dialog"] input').should('not.exist');
	});

	it('locks rollback controls on the audit log', () => {
		stubGet('audit', {
			items: [
				{
					id: 1,
					action_type: 'add_cap',
					object_type: 'capability',
					object_key: 'editor|edit_posts',
					created_at: '2026-01-01 10:00:00',
					rollbackable: true,
					is_rolled_back: false,
				},
			],
			total: 1,
			page: 1,
			per_page: 20,
			total_pages: 1,
		});

		mountPage(<AuditPage />);

		cy.get('[data-testid="license-locked-notice"]').should('be.visible');
		cy.get('[data-testid^="audit-rollback-button-"]').should('not.exist');
	});

	it('locks reconciliation and the baseline override panel', () => {
		mountPage(<AttributionPage />);

		cy.get('[data-testid="license-locked-notice"]').should('be.visible');
		cy.get('[data-testid="reconcile-button"]').should('not.exist');
		cy.get('[data-testid="attribution-tab-baseline"]').should('not.exist');
	});

	it('does not issue license-protected fetches on mount while locked (SRM-1115-026)', () => {
		const calls = [];
		cy.intercept('GET', `${API}/*`, (req) => {
			calls.push(req.url);
			req.reply({ statusCode: 200, body: [] });
		});

		mountPage(
			<>
				<RulesPage />
				<AuditPage />
				<AttributionPage />
			</>
		);

		cy.get('[data-testid="license-locked-notice"]').should('have.length', 3);
		cy.wait(200).then(() => {
			const protectedCalls = calls.filter((url) =>
				/\/(rules|audit|attribution|capabilities|roles)(\/|\?|$)/.test(url)
			);
			expect(protectedCalls, 'no protected endpoint fetched while locked').to.deep.equal([]);
		});
	});

	it('keeps protected settings visible but read-only (PO-4)', () => {
		mountPage(<SettingsPage />);

		cy.get('[data-testid="license-locked-notice"]').should('be.visible');

		// Visible, so the operator can still see what is in force...
		cy.get('[data-testid="settings-enable-backtrace-switch"]').should('exist');
		// ...but not editable, and not saveable.
		cy.get('[data-testid="settings-enable-backtrace-switch"]').should('be.disabled');
		cy.get('[data-testid="settings-backtrace-retention-input"]').should('be.disabled');
		cy.get('[data-testid="settings-save-button"]').should('be.disabled');
	});

	it('marks protected navigation entries with a lock indicator', () => {
		cy.mount(withProviders(<App />, { store: buildTestStore() }));

		cy.get('[data-testid="nav-lock-rules"]').should('exist');
		cy.get('[data-testid="nav-lock-audit"]').should('exist');
		cy.get('[data-testid="nav-lock-attribution"]').should('exist');
		// Core entries carry no lock.
		cy.get('[data-testid="nav-lock-roles"]').should('not.exist');
		cy.get('[data-testid="nav-lock-matrix"]').should('not.exist');
	});

	it('keeps the dashboard available and shows the licence notice there', () => {
		cy.mount(withProviders(<App />, { store: buildTestStore() }));

		cy.get('[data-testid="license-locked-notice"]').should('exist');
	});
});

describe('License-Protected screens while the license is active', () => {
	beforeEach(() => {
		stubCoreLookups();
		useLicense(true, 'active');
	});

	it('shows no notice and restores rule management', () => {
		mountPage(<RulesPage />);

		cy.get('[data-testid="license-locked-notice"]').should('not.exist');
		cy.get('[data-testid="add-rule-button"]').should('be.visible');
	});

	it('restores reconciliation and the baseline panel', () => {
		mountPage(<AttributionPage />);

		cy.get('[data-testid="license-locked-notice"]').should('not.exist');
		cy.get('[data-testid="reconcile-button"]').should('exist');
	});

	it('restores editable settings', () => {
		mountPage(<SettingsPage />);

		cy.get('[data-testid="license-locked-notice"]').should('not.exist');
		cy.get('[data-testid="settings-enable-backtrace-switch"]').should('not.be.disabled');
	});

	it('shows no lock indicators in navigation', () => {
		cy.mount(withProviders(<App />, { store: buildTestStore() }));

		cy.get('[data-testid^="nav-lock-"]').should('not.exist');
	});
});

describe('Unverified license state', () => {
	beforeEach(() => {
		stubCoreLookups();
		useLicense(false, 'unverified');
	});

	it('is reported distinctly from inactive and still locks the screen', () => {
		mountPage(<RulesPage />);

		cy.get('[data-testid="license-locked-notice"]')
			.should('be.visible')
			.and('have.attr', 'data-license-status', 'unverified');

		cy.get('[data-testid="add-rule-button"]').should('not.exist');
	});

	it('selects the error severity for an unverifiable artifact', () => {
		mountPage(<RulesPage />);

		cy.get('[data-testid="license-locked-notice"]').should('have.class', 'MuiAlert-standardError');
	});
});

describe('License state is fail-closed', () => {
	beforeEach(() => {
		stubCoreLookups();
	});

	it('treats a missing licenseActive flag as licensed-off', () => {
		cy.window().then((win) => {
			win.ARM_CONFIG = { apiUrl: API, nonce: 'test' };
		});

		mountPage(<RulesPage />);

		cy.get('[data-testid="license-locked-notice"]').should('be.visible');
		cy.get('[data-testid="add-rule-button"]').should('not.exist');
	});

	it('accepts the nested license object the server publishes (real boolean survives wp_localize_script)', () => {
		// wp_localize_script turns scalar `true` into the string "1"; the
		// server therefore publishes `license` as an object, whose booleans
		// pass through untouched. This is what a licensed live site receives.
		cy.window().then((win) => {
			win.ARM_CONFIG = { license: { active: true, status: 'active' } };
		});

		mountPage(<RulesPage />);

		cy.get('[data-testid="add-rule-button"]').should('exist');
		cy.get('[data-testid="license-locked-notice"]').should('not.exist');
	});

	it('treats a truthy-but-not-true value as licensed-off', () => {
		cy.window().then((win) => {
			win.ARM_CONFIG = { licenseActive: '1', licenseStatus: 'active' };
		});

		mountPage(<RulesPage />);

		cy.get('[data-testid="add-rule-button"]').should('not.exist');
	});
});

describe('Localization of licensing messages', () => {
	beforeEach(() => {
		stubCoreLookups();
		useLicense(false, 'inactive');
	});

	afterEach(() => {
		resetLanguage();
	});

	it('renders Persian copy in RTL', () => {
		mountPage(<RulesPage />, { direction: 'rtl', language: 'fa' });

		cy.get('[data-testid="license-locked-notice"]').should('contain', i18n.t('license.lockedTitle'));
		cy.get('[data-testid="license-locked-notice"]').should('contain', i18n.t('license.lockedRules'));
	});

	it('renders English copy in LTR', () => {
		// The project's cy.mount overwrite switches i18n to Persian unless a
		// language is passed, so pass 'en' explicitly here.
		mountPage(<RulesPage />, { direction: 'ltr', language: 'en' });

		cy.get('[data-testid="license-locked-notice"]').should(
			'contain',
			'License-protected feature'
		);
	});
});
