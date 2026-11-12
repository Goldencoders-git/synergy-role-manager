import React, { useMemo, useState, useEffect } from 'react';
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

export default function App() {
	const { i18n } = useTranslation();
	const [language, setLanguage] = useState(i18n.language);

	useEffect(() => {
		const dir = language === 'fa' ? 'rtl' : 'ltr';
		document.documentElement.setAttribute('dir', dir);
		i18n.changeLanguage(language);
	}, [language]);

	const direction = language === 'fa' ? 'rtl' : 'ltr';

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
		() => ({ language, setLanguage, direction }),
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
