/**
 * E2E coverage for the User Guide page, in the REAL WordPress admin.
 *
 * This spec complements cypress/component/UserGuidePage.cy.js: the component
 * tests prove the page's structure in isolation, this one proves the page
 * inside the actual panel (WordPress admin bar, sticky app bar, HashRouter,
 * bundled screenshots served from dist/).
 *
 * The panel has no language of its own: it follows the WordPress admin
 * language (see cypress/support/commands.js#wpAdminLocale). Every test pins
 * that language explicitly instead of inheriting whatever a previous test
 * left behind, and the language tests reload the page - which is exactly how
 * WordPress' locale reaches the bundle.
 */
describe('User Guide', () => {
	// One entry per documented page, in navigation order.
	const SECTIONS = [
		'getting-started',
		'dashboard',
		'matrix',
		'roles',
		'lifecycle',
		'attribution',
		'audit',
		'inspector',
		'simulator',
		'rules',
		'settings',
	];

	// Sections added by F-05. They document real plugin pages, have full
	// control/step/note copy, and deliberately do not carry screenshots.
	const F05_SECTIONS = ['lifecycle', 'inspector', 'simulator'];

	// "Permission Matrix" is the third section: numbering comes from the
	// section order and is language independent.
	const MATRIX_ENTRY_POSITION = 3;

	// The Persian locale is named explicitly rather than "site default": the
	// site default is an install-level setting an administrator can change,
	// and these tests must not depend on how this install is configured.
	const PERSIAN = 'fa_IR';
	const ENGLISH = 'en_US';

	before(() => {
		cy.loginAsAdmin();
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		// Pin the WordPress admin language, then load the panel with it.
		cy.wpAdminLocale(PERSIAN);
		cy.visitPluginPage('#/guide');
	});

	after(() => {
		cy.wpAdminLocale(PERSIAN);
	});

	it('is reachable from the main admin navigation', () => {
		cy.visitPluginPage();
		cy.contains('.MuiListItemButton-root', /راهنمای کاربر|User Guide/).click();
		cy.contains('h1', /راهنمای کاربر|User Guide/).should('be.visible');
		cy.url().should('include', '#/guide');
	});

	it('renders every documented section, in navigation order, on direct navigation', () => {
		// The route above (`#/guide`) is the direct-navigation case.
		cy.contains('h1', 'راهنمای کاربر').should('be.visible');
		cy.get('[data-testid="guide-content"]').should('be.visible');

		SECTIONS.forEach((id) => {
			cy.get(`[data-testid="guide-section-${id}"]`).should('exist');
		});
		cy.get('[data-testid="guide-content"] section').should('have.length', SECTIONS.length);

		cy.get('[data-testid^="guide-section-"]').then(($sections) => {
			const order = Array.from($sections).map((element) => element.getAttribute('data-guide-section'));
			expect(order, 'section order').to.deep.equal(SECTIONS);
		});

		cy.get('[data-testid="guide-toc"] [data-testid^="guide-toc-"]').should(
			'have.length',
			SECTIONS.length
		);

		// Controls, steps and the "good to know" note are rendered from the
		// locale files, so a missing translation would leave empty blocks.
		cy.get('[data-testid="guide-section-matrix"]').within(() => {
			cy.contains('h2', 'ماتریس دسترسی').should('be.visible');
			cy.get('ul li').should('have.length.greaterThan', 0);
			cy.get('ol li').should('have.length.greaterThan', 0);
		});
		cy.get('[data-testid="guide-note-rules"]').should('contain', 'ARM_DISABLE_RULES');

		// F-05 sections: real headings, controls, steps and notes in order.
		const F05_PERSIAN_TITLES = {
			lifecycle: 'چرخه عمر نقش',
			inspector: 'بازرس دسترسی',
			simulator: 'شبیه‌ساز دسترسی',
		};
		F05_SECTIONS.forEach((id) => {
			cy.get(`[data-testid="guide-section-${id}"]`).within(() => {
				cy.contains('h2', F05_PERSIAN_TITLES[id]).should('be.visible');
				cy.get('ul li').should('have.length.at.least', 4);
				cy.get('ol li').should('have.length.at.least', 3);
				cy.get(`[data-testid="guide-note-${id}"]`).should('not.be.empty');
				cy.get('figure').should('have.length', 0);
			});
			cy.get(`[data-testid="guide-toc-${id}"]`).should(
				'contain',
				`${SECTIONS.indexOf(id) + 1}. `
			);
		});
	});

	it('navigates to a section from the contents list and highlights it', () => {
		cy.get('[data-testid="guide-toc-roles"]').click();

		cy.get('[data-testid="guide-toc-roles"]').should('have.attr', 'aria-current', 'true');
		cy.get('[data-testid="guide-section-roles"]').should('be.visible');
		// The guide must not navigate: it stays on the same HashRouter route.
		cy.url().should('include', '#/guide');
	});

	it('renders the twelve bundled screenshots, with captions and alt text', () => {
		cy.get('[data-testid^="guide-screenshot-placeholder-"]').should('have.length', 0);
		cy.get('figure[data-screenshot-name]').should('have.length', 12);

		cy.get('figure[data-screenshot-name]').each(($figure) => {
			const name = $figure.attr('data-screenshot-name');

			// Keep the element as the subject: asserting an attribute would
			// hand the string to the next assertion in the chain.
			cy.wrap($figure)
				.find('img')
				.should(($img) => {
					expect($img.attr('src'), `${name}: src`).to.be.a('string').and.not.empty;
					expect($img.attr('alt'), `${name}: alt`).to.be.a('string').and.not.empty;
				})
				// Scrolls the figure in, which also resolves loading="lazy".
				.scrollIntoView()
				.should(($img) => {
					expect($img[0].complete, `${name}: complete`).to.be.true;
					expect($img[0].naturalWidth, `${name}: naturalWidth`).to.be.greaterThan(0);
					expect($img[0].naturalHeight, `${name}: naturalHeight`).to.be.greaterThan(0);
				});

			// The alt text is the reviewer-visible caption of that figure.
			cy.wrap($figure).then(($fig) => {
				const caption = $fig.find('figcaption').text();
				expect(caption, `${name}: caption`).to.not.be.empty;
				expect($fig.find('img').attr('alt'), `${name}: alt text`).to.equal(caption);
			});
		});
	});

	it('returns to the top of the guide from the desktop contents panel', () => {
		cy.get('[data-testid="guide-toc-settings"]').click();
		cy.get('[data-testid="guide-toc-settings"]').should('have.attr', 'aria-current', 'true');
		cy.window().its('scrollY').should('be.gt', 0);

		cy.get('[data-testid="guide-back-to-top"]').click();

		cy.window().should((win) => {
			expect(win.scrollY, 'scroll position after back to top').to.be.lessThan(5);
		});
		cy.get('[data-testid="guide-toc-getting-started"]').should('have.attr', 'aria-current', 'true');
	});

	it('keeps the contents usable on a small screen', () => {
		cy.viewport('iphone-x');
		cy.visitPluginPage('#/guide');

		// The sticky sidebar is replaced by a jump menu on narrow screens.
		cy.get('[data-testid="guide-sidebar"]').should('not.be.visible');

		// MUI's select keeps the value in a visually hidden native input; the
		// rendered control is its input wrapper.
		cy.get('[data-testid="guide-toc-select"]')
			.parents('.MuiInputBase-root')
			.should('be.visible')
			.and('contain', '1. شروع کار');
		cy.get('[data-testid="guide-back-to-top-mobile"]').should('be.visible');
		cy.get('[data-testid="guide-section-matrix"]').should('be.visible');

		// Every section is offered, and choosing one highlights it.
		cy.get('[data-testid="guide-toc-select"]').parents('.MuiInputBase-root').click();
		cy.get('[role="option"]').should('have.length', SECTIONS.length);
		cy.get('[role="option"]').contains('لاگ تغییرات').click();
		cy.get('[data-testid="guide-toc-audit"]').should('have.attr', 'aria-current', 'true');

		// The small-screen action returns to the first section.
		cy.get('[data-testid="guide-back-to-top-mobile"]').click();
		cy.window().should((win) => {
			expect(win.scrollY, 'scroll position after back to top').to.be.lessThan(5);
		});
		cy.get('[data-testid="guide-toc-getting-started"]').should('have.attr', 'aria-current', 'true');
	});

	it('follows the WordPress admin language: English LTR, then Persian RTL', () => {
		// English: switching the WordPress admin language is the only switch
		// there is - the panel has none of its own.
		cy.wpAdminLocale(ENGLISH);
		cy.visitPluginPage('#/guide');

		cy.get('#arm-root').should('have.attr', 'dir', 'ltr');
		cy.get('#arm-root').should('have.css', 'direction', 'ltr');
		cy.get('#arm-root [data-testid="language-toggle"]').should('not.exist');
		cy.contains('h1', 'User Guide').should('be.visible');
		cy.contains('h2', 'Permission Matrix').should('be.visible');
		cy.get('[data-testid="guide-toc-matrix"]').should(
			'contain',
			`${MATRIX_ENTRY_POSITION}. Permission Matrix`
		);
		cy.get('[data-testid="guide-toc-getting-started"]').should('contain', '1. Getting started');
		cy.contains('h2', 'Role Lifecycle').should('be.visible');
		cy.contains('h2', 'Access Inspector').should('be.visible');
		cy.contains('h2', 'Permission Simulator').should('be.visible');
		cy.get('[data-testid="guide-toc-lifecycle"]').should('contain', '5. Role Lifecycle');
		cy.get('[data-testid="guide-toc-inspector"]').should('contain', '8. Access Inspector');
		cy.get('[data-testid="guide-toc-simulator"]').should('contain', '9. Permission Simulator');
		cy.get('[data-testid="guide-section-lifecycle"]').should('contain', 'New time-limited assignment');
		cy.get('[data-testid="guide-section-inspector"]').should('contain', 'Compare roles');
		cy.get('[data-testid="guide-section-simulator"]').should('contain', 'read-only');
		cy.get('[data-testid="guide-content"] section').should('have.length', SECTIONS.length);
		cy.get('figure[data-screenshot-name]')
			.first()
			.find('img')
			.should(($img) => {
				// The alt text follows the WordPress admin language, not the file
				// name.
				expect($img.attr('alt')).to.match(/[A-Za-z]/);
			});

		// The pictures follow the WordPress admin language too: every figure
		// resolves from `assets/guide/en/`, and the image really decodes.
		cy.get('figure[data-screenshot-language="en"]').should('have.length', 12);
		cy.get('figure[data-screenshot-language="fa"]').should('have.length', 0);
		cy.get('figure[data-screenshot-path]').each(($figure) => {
			expect($figure.attr('data-screenshot-path'), 'english asset path').to.match(
				/^assets\/guide\/en\/[a-z-]+\.png$/
			);
		});
		cy.get('[data-testid="guide-screenshot-overview"] img')
			.scrollIntoView()
			.should(($img) => {
				expect($img[0].complete, 'assets/guide/en/overview.png').to.be.true;
				expect($img[0].naturalWidth, 'assets/guide/en/overview.png').to.be.greaterThan(0);
				expect($img[0].naturalHeight, 'assets/guide/en/overview.png').to.be.greaterThan(0);
			});
		cy.screenshot('guide-en-ltr', { capture: 'viewport', overwrite: true });

		// Back to Persian: RTL again, same numbering, Persian copy.
		cy.wpAdminLocale(PERSIAN);
		cy.visitPluginPage('#/guide');

		cy.get('#arm-root').should('have.attr', 'dir', 'rtl');
		cy.get('#arm-root').should('have.css', 'direction', 'rtl');
		cy.contains('h1', 'راهنمای کاربر').should('be.visible');
		cy.get('[data-testid="guide-toc-matrix"]').should(
			'contain',
			`${MATRIX_ENTRY_POSITION}. ماتریس دسترسی`
		);
		cy.contains('h2', 'چرخه عمر نقش').should('be.visible');
		cy.contains('h2', 'بازرس دسترسی').should('be.visible');
		cy.contains('h2', 'شبیه‌ساز دسترسی').should('be.visible');
		cy.get('[data-testid="guide-content"] section').should('have.length', SECTIONS.length);

		// Persian admin language -> the Persian pictures, twelve of them.
		cy.get('figure[data-screenshot-language="fa"]').should('have.length', 12);
		cy.get('figure[data-screenshot-language="en"]').should('have.length', 0);
		cy.get('figure[data-screenshot-path]').each(($figure) => {
			expect($figure.attr('data-screenshot-path'), 'persian asset path').to.match(
				/^assets\/guide\/fa\/[a-z-]+\.png$/
			);
		});
		cy.get('[data-testid="guide-screenshot-overview"] img')
			.scrollIntoView()
			.should(($img) => {
				expect($img[0].complete, 'assets/guide/fa/overview.png').to.be.true;
				expect($img[0].naturalWidth, 'assets/guide/fa/overview.png').to.be.greaterThan(0);
			});
		cy.screenshot('guide-fa-rtl', { capture: 'viewport', overwrite: true });
	});

	it('does not disturb navigation to the other admin pages', () => {
		cy.contains('.MuiListItemButton-root', 'داشبورد').click();

		cy.get('[data-testid="guide-content"]').should('not.exist');
		cy.contains('h1', 'داشبورد').should('be.visible');

		// ...and the guide is still reachable afterwards.
		cy.contains('.MuiListItemButton-root', 'راهنمای کاربر').click();
		cy.get('[data-testid="guide-content"]').should('be.visible');
	});
});
