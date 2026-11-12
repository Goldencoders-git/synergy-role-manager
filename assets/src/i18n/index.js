import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';
import faTranslations from './locales/fa/translation.json';
import enTranslations from './locales/en/translation.json';

// Default language follows the locale WordPress passed us via ARM_CONFIG,
// falling back to Persian (the product's primary language) when unset.
const isCypress = typeof window !== 'undefined' && window.Cypress;

const wpLocale = isCypress ? 'fa' : (window.ARM_CONFIG?.locale || 'fa_IR');

const defaultLanguage = wpLocale.startsWith('en') ? 'en' : 'fa';

i18n.use(initReactI18next).init({
	resources: {
		fa: { translation: faTranslations },
		en: { translation: enTranslations },
	},
	lng: defaultLanguage,
	fallbackLng: 'fa',
	interpolation: {
		escapeValue: false,
	},
	returnEmptyString: false,
	react: {
		useSuspense: false,
	},
});

export const isRtlLanguage = (lng) => lng === 'fa';

export default i18n;
