import React from 'react';
import { SnackbarProvider } from 'notistack';
import SettingsPage from '../../assets/src/pages/SettingsPage';
import { withProviders, buildTestStore } from './support/withProviders';

/**
 * Focused component regression tests for the MUI 7 Switch contract on the
 * Settings page: `inputProps` is silently dropped by MUI 7 on <Switch>
 * (overwritten by the internal SwitchBase props), so the `data-testid`
 * must travel through `slotProps.input`. If these selectors vanish again,
 * the production fix has regressed.
 */

const SETTINGS_URL = '/wp-json/advanced-role-manager/v1/settings';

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
