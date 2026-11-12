import { createContext, useContext } from 'react';

const LanguageContext = createContext({
	language: 'fa',
	setLanguage: () => {},
	direction: 'rtl',
});

export const useLanguage = () => useContext(LanguageContext);

export default LanguageContext;
