import React from 'react';
import { ThemeProvider, CssBaseline } from '@mui/material';
import { StoreProvider, createStore } from 'easy-peasy';
import { I18nextProvider } from 'react-i18next';
import i18n from '../../../assets/src/i18n';
import LanguageContext from '../../../assets/src/contexts/LanguageContext';
import { createAppTheme } from '../../../assets/src/theme/theme';
import rolesModel from '../../../assets/src/store/rolesModel';
import capabilitiesModel from '../../../assets/src/store/capabilitiesModel';
import matrixModel from '../../../assets/src/store/matrixModel';
import attributionModel from '../../../assets/src/store/attributionModel';
import auditModel from '../../../assets/src/store/auditModel';
import rulesModel from '../../../assets/src/store/rulesModel';
import settingsModel from '../../../assets/src/store/settingsModel';
import lifecycleModel from '../../../assets/src/store/lifecycleModel';

/**
 * Builds a fresh easy-peasy store for a single test, optionally seeded with
 * initial state for any of the plugin's models. Using a brand-new store per
 * test (rather than the app's real singleton) keeps every component test
 * fully isolated from any other test's state.
 */
export function buildTestStore(initialState = {}) {
	const storeModel = {
		roles: rolesModel,
		capabilities: capabilitiesModel,
		matrix: matrixModel,
		attribution: attributionModel,
		audit: auditModel,
		rules: rulesModel,
		settings: settingsModel,
		lifecycle: lifecycleModel,
	};

	return createStore(storeModel, { initialState });
}

/**
 * Wraps a component with the exact same provider stack the real App.js
 * uses (MUI theme via createAppTheme + CssBaseline, i18next, easy-peasy
 * StoreProvider), so components that rely on theme tokens, translation
 * hooks, or store hooks render and behave identically to how they do
 * inside WordPress.
 *
 * @param {React.ReactNode} children
 * @param {object} [options]
 * @param {object} [options.store] - a pre-built easy-peasy store (see
 *   buildTestStore). If omitted, a fresh empty-state store is created.
 * @param {'ltr'|'rtl'} [options.direction] - text direction for the theme,
 *   defaults to 'ltr'. Pass 'rtl' for tests specifically covering Persian/
 *   RTL layout behaviour.
 * @param {'en'|'fa'} [options.language] - the WordPress admin language the
 *   panel is running under, published through LanguageContext (it selects the
 *   User Guide screenshot folder). Defaults to the language that goes with
 *   `direction`.
 */
export function withProviders(children, { store, direction = 'ltr', language } = {}) {
	const testStore = store || buildTestStore();
	const theme = createAppTheme(direction);
	const resolvedLanguage = language || (direction === 'rtl' ? 'fa' : 'en');
	const languageContext = { language: resolvedLanguage, direction };

	return (
		<I18nextProvider i18n={i18n}>
			<ThemeProvider theme={theme}>
				<CssBaseline />
				<StoreProvider store={testStore}>
					<LanguageContext.Provider value={languageContext}>
						{children}
					</LanguageContext.Provider>
				</StoreProvider>
			</ThemeProvider>
		</I18nextProvider>
	);
}

/**
 * i18n is a module-level singleton (see assets/src/i18n/index.js), shared
 * across every component test in the same Cypress run. Tests that call
 * i18n.changeLanguage() to verify locale-specific behaviour MUST restore
 * the default language afterwards (e.g. in an afterEach hook), or the
 * language change will silently leak into unrelated tests that run later
 * in the same spec file or suite.
 */
export function resetLanguage() {
	i18n.changeLanguage('fa');
}
