import React from 'react';
import PageHeader from '../../assets/src/components/common/PageHeader';

describe('<PageHeader />', () => {
	it('renders the title text', () => {
		cy.mount(<PageHeader title="Roles" />);
		cy.contains('h1', 'Roles').should('be.visible');
	});

	it('renders an optional description below the title', () => {
		cy.mount(<PageHeader title="Roles" description="Manage all WordPress roles" />);
		cy.contains('Manage all WordPress roles').should('be.visible');
	});

	it('does not render a description block when none is provided', () => {
		cy.mount(<PageHeader title="Roles" />);
		cy.get('body').should('not.contain.text', 'undefined');
	});

	it('renders the actions slot when provided', () => {
		cy.mount(<PageHeader title="Roles" actions={<button data-testid="custom-action">Add Role</button>} />);
		cy.get('[data-testid="custom-action"]').should('be.visible').and('contain.text', 'Add Role');
	});
});
