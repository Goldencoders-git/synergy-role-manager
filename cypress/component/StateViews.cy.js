import React from 'react';
import { LoadingState, EmptyState } from '../../assets/src/components/common/StateViews';
import { withProviders } from './support/withProviders';

describe('<LoadingState />', () => {
	it('renders a spinner and loading text', () => {
		cy.mount(withProviders(<LoadingState />));
		cy.get('[data-testid="loading-state"]').should('be.visible');
		cy.get('.MuiCircularProgress-root').should('be.visible');
	});
});

describe('<EmptyState />', () => {
	it('renders a default message when none is provided', () => {
		cy.mount(withProviders(<EmptyState />));
		cy.get('[data-testid="empty-state"]').should('be.visible');
	});

	it('renders a custom message when provided', () => {
		cy.mount(withProviders(<EmptyState message="No audit entries yet" />));
		cy.contains('No audit entries yet').should('be.visible');
	});
});
