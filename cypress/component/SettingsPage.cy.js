import React from 'react';
import { SnackbarProvider } from 'notistack';
import SettingsPage from '../../assets/src/pages/SettingsPage';
import i18n from '../../assets/src/i18n';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * Focused component regression tests for the MUI 7 Switch contract on the
 * Settings page: `inputProps` is silently dropped by MUI 7 on <Switch>
 * (overwritten by the internal SwitchBase props), so the `data-testid`
 * must travel through `slotProps.input`. If these selectors vanish again,
 * the production fix has regressed.
 */

const SETTINGS_URL = '/wp-json/synergy-role-manager/v1/settings';

function mountSettingsPage() {
	const store = buildTestStore();
	// The real App wraps everything in SnackbarProvider (notistack); the
	// save-flow snackbar relies on that provider being present.
	cy.mount(
		withProviders(
			<SnackbarProvider maxSnack={3}>
				<SettingsPage />
			</SnackbarProvider>,
			{ store }
		)
	);
	return store;
}

describe('<SettingsPage /> — switch and inputs render their stable test IDs', () => {
	it('renders the backtrace tracking switch as a real, toggleable checkbox input', () => {
		cy.intercept('GET', SETTINGS_URL, {
			statusCode: 200,
			body: {
				backtrace_log_retention_days: 30,
				snapshot_retention_days: 90,
				enable_backtrace_tracking: true,
			},
		}).as('getSettings');

		mountSettingsPage();

		cy.wait('@getSettings');

		// The test ID must exist on the actual <input type="checkbox">
		// element MUI renders inside the Switch.
		cy.get('[data-testid="settings-enable-backtrace-switch"]')
			.should('exist')
			.and('have.attr', 'type', 'checkbox');
		cy.get('[data-testid="settings-enable-backtrace-switch"]').should('be.checked');
		cy.get('[data-testid="settings-enable-backtrace-switch"]')
			.uncheck({ force: true })
			.should('not.be.checked');
	});

	it('still renders the retention TextFields with their test IDs (inputProps is valid on TextField in MUI 7)', () => {
		cy.intercept('GET', SETTINGS_URL, {
			statusCode: 200,
			body: {
				backtrace_log_retention_days: 30,
				snapshot_retention_days: 90,
				enable_backtrace_tracking: true,
			},
		}).as('getSettings');

		mountSettingsPage();

		cy.wait('@getSettings');
		cy.get('[data-testid="settings-backtrace-retention-input"]').should('have.value', '30');
		cy.get('[data-testid="settings-snapshot-retention-input"]').should('have.value', '90');
	});
});

describe('<SettingsPage /> - retention validation and save guard (F-17)', () => {
	const defaults = {
		backtrace_log_retention_days: 30,
		snapshot_retention_days: 90,
		enable_backtrace_tracking: true,
	};

	function mountWithStubs() {
		cy.intercept('GET', SETTINGS_URL, { statusCode: 200, body: defaults }).as('getSettings');
		cy.intercept('PUT', SETTINGS_URL, (req) => {
			req.reply({ statusCode: 200, body: req.body });
		}).as('saveSettings');
		mountSettingsPage();
		cy.wait('@getSettings');
	}

	function field(control) {
		return cy.get(`[data-testid="settings-${control}-retention-input"]`).parents('.MuiFormControl-root');
	}

	function inputRoot(control) {
		return field(control).find('.MuiOutlinedInput-root');
	}

	it('shows a min-specific message for negative values, required for empty, and never saves invalid data', () => {
		mountWithStubs();

		// Negative value: min-specific message, distinct from required.
		cy.get('[data-testid="settings-backtrace-retention-input"]').clear().type('-5');
		cy.get('[data-testid="settings-save-button"]').click();

		inputRoot('backtrace').should('have.class', 'Mui-error');
		field('backtrace')
			.find('.MuiFormHelperText-root')
			.should('be.visible')
			.and('have.class', 'Mui-error')
			.and('contain', i18n.t('settings.retentionMin'))
			.and('not.contain', i18n.t('common.required'));

		cy.wait(150);
		cy.get('@saveSettings.all').should('have.length', 0);

		// Empty value: required message, not the min-specific one.
		cy.get('[data-testid="settings-backtrace-retention-input"]').clear();
		cy.get('[data-testid="settings-save-button"]').click();

		inputRoot('backtrace').should('have.class', 'Mui-error');
		field('backtrace')
			.find('.MuiFormHelperText-root')
			.should('be.visible')
			.and('contain', i18n.t('common.required'))
			.and('not.contain', i18n.t('settings.retentionMin'));

		cy.wait(150);
		cy.get('@saveSettings.all').should('have.length', 0);

		// Snapshot retention uses the same distinct validation contract.
		cy.get('[data-testid="settings-snapshot-retention-input"]').clear().type('-1');
		cy.get('[data-testid="settings-save-button"]').click();
		inputRoot('snapshot').should('have.class', 'Mui-error');
		field('snapshot')
			.find('.MuiFormHelperText-root')
			.should('be.visible')
			.and('contain', i18n.t('settings.retentionMin'))
			.and('not.contain', i18n.t('common.required'));

		cy.wait(150);
		cy.get('@saveSettings.all').should('have.length', 0);

		// Restore both fields to valid values and verify save still works.
		cy.get('[data-testid="settings-backtrace-retention-input"]').clear().type('45');
		cy.get('[data-testid="settings-snapshot-retention-input"]').clear().type('90');
		cy.get('[data-testid="settings-save-button"]').click();

		cy.wait('@saveSettings').its('request.body').should((body) => {
			expect(Number(body.backtrace_log_retention_days)).to.eq(45);
			expect(Number(body.snapshot_retention_days)).to.eq(90);
		});

		inputRoot('backtrace').should('not.have.class', 'Mui-error');
		inputRoot('snapshot').should('not.have.class', 'Mui-error');
	});
});

describe('<SettingsPage /> - failed fetch never exposes editable defaults (SRM-1115-012)', () => {
	it('shows an error with retry, never renders/saves defaults, and recovers with real stored values', () => {
		cy.intercept('GET', SETTINGS_URL, {
			statusCode: 500,
			body: { message: 'Settings fetch failed' },
		}).as('getSettingsFail');
		cy.intercept('PUT', SETTINGS_URL, (req) => {
			req.reply({ statusCode: 200, body: req.body });
		}).as('saveSettings');

		mountSettingsPage();
		cy.wait('@getSettingsFail');

		cy.get('[data-testid="error-state"]')
			.should('be.visible')
			.and('contain', 'Settings fetch failed');
		cy.get('[data-testid="error-state-retry"]').should('be.visible');

		// No editable default form and no way to submit it.
		cy.get('[data-testid="settings-save-button"]').should('not.exist');
		cy.get('[data-testid="settings-backtrace-retention-input"]').should('not.exist');
		cy.get('[data-testid="settings-snapshot-retention-input"]').should('not.exist');
		cy.get('[data-testid="settings-enable-backtrace-switch"]').should('not.exist');
		cy.wait(150);
		cy.get('@saveSettings.all').should('have.length', 0);

		// Retry succeeds: the form appears with the REAL stored values, not
		// the 30/90/true defaults, and can then be saved.
		cy.intercept('GET', SETTINGS_URL, {
			statusCode: 200,
			body: {
				backtrace_log_retention_days: 7,
				snapshot_retention_days: 14,
				enable_backtrace_tracking: false,
			},
		}).as('getSettingsOk');
		cy.get('[data-testid="error-state-retry"]').click();
		cy.wait('@getSettingsOk');

		cy.get('[data-testid="error-state"]').should('not.exist');
		cy.get('[data-testid="settings-backtrace-retention-input"]').should('have.value', '7');
		cy.get('[data-testid="settings-snapshot-retention-input"]').should('have.value', '14');
		cy.get('[data-testid="settings-enable-backtrace-switch"]').should('not.be.checked');

		cy.get('[data-testid="settings-save-button"]').should('not.be.disabled').click();
		cy.wait('@saveSettings').its('request.body').should((body) => {
			expect(Number(body.backtrace_log_retention_days)).to.eq(7);
			expect(Number(body.snapshot_retention_days)).to.eq(14);
			expect(body.enable_backtrace_tracking).to.eq(false);
		});
	});
});
