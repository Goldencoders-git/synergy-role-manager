import React from 'react';
import { createRoot } from 'react-dom/client';
import App from './App';
import './i18n';
import './styles/global.scss';

document.addEventListener('DOMContentLoaded', () => {
	const container = document.getElementById('arm-root');
	if (!container) {
		return;
	}

	const root = createRoot(container);
	root.render(<App />);
});
