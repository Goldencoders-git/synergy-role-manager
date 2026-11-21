import { createContext, useContext } from 'react';
import { resolveWpLocale } from './wpLocale';

// Read-only on purpose. The plugin has no language switch and no stored
// language preference: WordPress' admin language is the source of truth
// (see ./wpLocale.js). Consumers get the language WordPress resolved and the
// direction that goes with it.
const LanguageContext = createContext(resolveWpLocale());

export const useLanguage = () => useContext(LanguageContext);

export default LanguageContext;
