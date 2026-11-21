import React, { useMemo, useEffect } from 'react';
import { StoreProvider } from 'easy-peasy';
import { ThemeProvider, CssBaseline } from '@mui/material';
import { CacheProvider } from '@emotion/react';
import createCache from '@emotion/cache';
import { prefixer } from 'stylis';
import rtlPlugin from './utils/stylisRtlPlugin';
import { SnackbarProvider } from 'notistack';
import { HashRouter } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import store from './store';
import { createAppTheme } from './theme/theme';
import AppLayout from './components/layout/AppLayout';
import LanguageContext from './contexts/LanguageContext';
import { resolveWpLocale } from './contexts/wpLocale';

export default function App() {
	const { i18n } = useTranslation();

	// Language and direction describe the WordPress admin context this bundle
	// was bootstrapped into (ARM_CONFIG.locale / ARM_CONFIG.isRtl). They are
	// not React state: WordPress only changes them by reloading the admin
	// page, and the plugin has no control that could change them at runtime.
	const { language, direction } = useMemo(() => resolveWpLocale(), []);

	useEffect(() => {
		i18n.changeLanguage(language);
		// Scope the direction to the plugin's own boundary (#arm-root) instead
		// of writing dir on <html>. WordPress rendered the whole admin page for
		// its own locale, so flipping the document direction would flip the
		// native admin menu and content margins while leaving WordPress' RTL
		// stylesheet in place - placing the shell under the native menu.
		const root = document.getElementById('arm-root');
		if (root) {
			root.setAttribute('dir', direction);
			root.setAttribute('lang', language);
		}
	}, [language, direction, i18n]);

	const theme = useMemo(() => createAppTheme(direction), [direction]);

	const emotionCache = useMemo(
		() =>
			createCache({
				key: direction === 'rtl' ? 'arm-rtl' : 'arm-ltr',
				stylisPlugins: direction === 'rtl' ? [prefixer, rtlPlugin] : [prefixer],
			}),
		[direction]
	);

	const languageContextValue = useMemo(
		() => ({ language, direction }),
		[language, direction]
	);

	return (
		<StoreProvider store={store}>
			<CacheProvider value={emotionCache}>
				<ThemeProvider theme={theme}>
					<CssBaseline />
					<SnackbarProvider
						maxSnack={3}
						anchorOrigin={{
							vertical: 'bottom',
							horizontal: direction === 'rtl' ? 'left' : 'right',
						}}
					>
						<LanguageContext.Provider value={languageContextValue}>
							<HashRouter>
								<AppLayout />
							</HashRouter>
						</LanguageContext.Provider>
					</SnackbarProvider>
				</ThemeProvider>
			</CacheProvider>
		</StoreProvider>
	);
}
