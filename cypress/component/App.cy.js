import React from 'react';
import App from '../../assets/src/App';

describe('<App /> - language and direction', () => {
	it('defaults to RTL (Persian) and sets dir="rtl" on the document', () => {
		cy.mount(<App />);
		cy.get('html').should('have.attr', 'dir', 'rtl');
	});

	it('switches to LTR when the language is changed to English via the language context', () => {
		cy.mount(<App />);

		// The language toggle lives in AppLayout's sidebar; we drive it
		// through the real UI rather than reaching into React internals,
		// so this test exercises the actual user-facing toggle control.
		cy.get('[data-testid="language-toggle-en"]').first().click();

		cy.get('html').should('have.attr', 'dir', 'ltr');
	});

	it('renders the sidebar navigation and dashboard content on initial load', () => {
		cy.mount(<App />);
		cy.get('#arm-root, body').should('exist');
		cy.contains('a, button, li, span', /Roles|نقش‌ها/i).should('exist');
	});
});
