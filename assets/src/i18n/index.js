import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';
import faTranslations from './locales/fa/translation.json';
import enTranslations from './locales/en/translation.json';
import { resolveLanguage } from '../contexts/wpLocale';

// The initial language is the one WordPress resolved for this user
// (ARM_CONFIG.locale, written by AdminMenu.php from get_user_locale()).
// There is no plugin-side language preference to read: WordPress owns it.
// Without a bootstrap (component tests) the product's primary language is
// used, and App.js re-syncs to ARM_CONFIG on mount.
const initialLanguage = resolveLanguage();

i18n.use(initReactI18next).init({
	resources: {
		fa: { translation: faTranslations },
		en: { translation: enTranslations },
	},
	lng: initialLanguage,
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
