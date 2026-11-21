import React from 'react';
import App from '../../assets/src/App';
import i18n from '../../assets/src/i18n';

/**
 * The plugin has no language preference of its own: language and direction
 * are read from the WordPress bootstrap object (ARM_CONFIG.locale /
 * ARM_CONFIG.isRtl), which AdminMenu.php fills from get_user_locale() and
 * is_rtl().
 *
 * These tests mount the app with the two WordPress contexts the plugin
 * supports and assert that:
 *   - the shell follows WordPress' direction (not a stored preference);
 *   - the app never rewrites <html dir>, because that would flip the native
 *     WordPress admin menu around its own stylesheet;
 *   - no independent language switch exists anywhere in the panel.
 */

/** Sets the WordPress bootstrap object for the next mount. */
const seedWpConfig = (config) =>
	cy.window().then((win) => {
		win.ARM_CONFIG = config;
	});

/**
 * Remembers the document's direction as it was BEFORE the app mounted, so
 * the test can prove the app did not rewrite it. (The component runner's own
 * document may already carry a direction; the contract is that WordPress'
 * value is left alone.)
 */
const captureHtmlDir = () =>
	cy.document().then((doc) => doc.documentElement.getAttribute('dir')).as('htmlDirBefore');

const expectHtmlDirUnchanged = () =>
	cy.get('@htmlDirBefore').then((before) => {
		cy.document().should((doc) => {
			expect(doc.documentElement.getAttribute('dir'), 'document dir').to.eq(before);
		});
	});

describe('<App /> - language and direction from WordPress', () => {
	afterEach(() => {
		cy.window().then((win) => {
			delete win.ARM_CONFIG;
		});
		i18n.changeLanguage('fa');
		cy.document().then((doc) => {
			doc.documentElement.removeAttribute('dir');
			doc.documentElement.removeAttribute('lang');
		});
	});

	it('renders RTL for a Persian WordPress admin and leaves <html dir> to WordPress', () => {
		captureHtmlDir();
		seedWpConfig({ locale: 'fa_IR', isRtl: '1' });
		cy.mount(<App />);

		cy.get('.MuiAppBar-root').closest('[dir]').should('have.attr', 'dir', 'rtl');

		// WordPress already rendered the admin page RTL; the plugin must not
		// touch the document direction, or the native menu and content
		// margins would flip while WordPress' RTL stylesheet stays loaded.
		expectHtmlDirUnchanged();
	});

	it('renders LTR for an English WordPress admin', () => {
		captureHtmlDir();
		seedWpConfig({ locale: 'en_US', isRtl: '' });
		cy.mount(<App />);

		cy.get('.MuiAppBar-root').closest('[dir]').should('have.attr', 'dir', 'ltr');
		cy.contains('Synergy Advanced Role Manager').should('exist');
		expectHtmlDirUnchanged();
	});

	it('falls back to the primary language when no WordPress bootstrap exists', () => {
		cy.mount(<App />);
		cy.get('.MuiAppBar-root').closest('[dir]').should('have.attr', 'dir', 'rtl');
	});

	it('renders no independent language switch, in the top bar or anywhere else', () => {
		seedWpConfig({ locale: 'fa_IR', isRtl: '1' });
		cy.mount(<App />);

		cy.get('[data-testid="language-toggle"]').should('not.exist');
		cy.get('[data-testid^="language-toggle"]').should('not.exist');
		// The top bar carries only the navigation button and the page title.
		cy.get('.MuiAppBar-root').should(($bar) => {
			expect(
				$bar.find('button[aria-label*="English"], button[aria-label*="فارسی"]').length
			).to.eq(0);
		});
	});

	it('renders the sidebar navigation and dashboard content on initial load', () => {
		cy.mount(<App />);
		cy.get('#arm-root, body').should('exist');
		cy.contains('a, button, li, span', /Roles|نقش‌ها/i).should('exist');
	});
});
