import React from 'react';
import SourceChip from '../../assets/src/components/common/SourceChip';
import { withProviders } from './support/withProviders';

describe('<SourceChip />', () => {
	// MANUAL-ONLY ORIGIN CONTRACT (WP-6H): SourceChip never infers ownership
	// from sourceName/prefixes. A chip shows the admin-registered label ONLY
	// when isManuallyRegistered is true (server field origin_is_manual);
	// anything else renders the localized "Not registered" label.
	it('renders the admin-registered plugin origin label verbatim when the origin is manually registered', () => {
		cy.mount(withProviders(
			<SourceChip sourceType="plugin" sourceName="plugin:woocommerce" isManuallyRegistered />
		));
		cy.get('.arm-source-chip').should('contain.text', 'woocommerce');
	});

	it('renders the admin-registered theme origin label verbatim when the origin is manually registered', () => {
		cy.mount(withProviders(
			<SourceChip sourceType="theme" sourceName="theme:twentytwentyfour" isManuallyRegistered />
		));
		cy.get('.arm-source-chip').should('contain.text', 'twentytwentyfour');
	});

	it('falls back to a translated label when sourceName has no colon', () => {
		cy.mount(withProviders(<SourceChip sourceType="core" sourceName="core" />));
		cy.get('.arm-source-chip').should('be.visible');
		// Should not literally render "core:something" since there's no colon to split.
		cy.get('.arm-source-chip').invoke('text').should('not.contain', ':');
	});

	it('renders an unregistered origin as an outlined "not registered" chip (manual-only display contract)', () => {
		// No isManuallyRegistered: the chip must NOT infer "unknown => filled
		// warning" or any ownership claim. It renders the localized
		// "Not registered" label, outlined, without evidence of origin.
		cy.mount(withProviders(<SourceChip sourceType="unknown" sourceName="unknown" />));
		cy.get('.arm-source-chip')
			.should('have.attr', 'data-manual-origin', '0')
			.and('have.class', 'MuiChip-outlined')
			.and('not.have.class', 'MuiChip-filled')
			.and('contain.text', 'ثبت نشده');
	});

	it('renders as an outlined chip for known source types', () => {
		cy.mount(withProviders(<SourceChip sourceType="core" sourceName="core" />));
		cy.get('.arm-source-chip').should('have.class', 'MuiChip-outlined');
	});

	it('shows a tooltip combining source type and confidence on hover', () => {
		cy.mount(withProviders(<SourceChip sourceType="plugin" sourceName="plugin:woocommerce" confidence="high" />));
		cy.get('.arm-source-chip').trigger('mouseover');
		cy.get('[role="tooltip"]').should('be.visible');
	});
});
