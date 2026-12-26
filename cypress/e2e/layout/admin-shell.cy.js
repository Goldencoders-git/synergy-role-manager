/**
 * E2E coverage for the shared admin shell, inside the REAL WordPress admin,
 * in BOTH WordPress admin languages.
 *
 * Contracts encoded here:
 *
 *   1. The plugin occupies the area the native WordPress admin menu leaves
 *      free - to the RIGHT of a left-docked menu (English/LTR), to the LEFT
 *      of a right-docked menu (Persian/RTL). The shell, its sidebar and its
 *      top bar never overlap the menu, and the side is read from the live
 *      admin layout, not from a hard-coded assumption.
 *   2. The app bar is a sibling of the permanent sidebar, never underneath it,
 *      and it wins the stacking order.
 *   3. The sidebar is pinned directly below the WordPress admin bar, spans the
 *      viewport height, and stays put while the page scrolls.
 *   4. The sticky app bar reserves exactly the admin bar height WordPress
 *      actually occupies (including the small-screen absolute bar and the
 *      case where it has scrolled away).
 *   5. The mobile drawer opens from the WordPress side (left in LTR, right in
 *      RTL), stays inside the viewport, keeps the backdrop and the Escape key
 *      working, and navigation still works.
 *   6. The panel has NO language switch of its own: the language and the
 *      direction follow the WordPress admin language.
 *
 * The language is switched the way an administrator switches it - by changing
 * the WordPress admin language (see cypress/support/commands.js#wpAdminLocale,
 * backed by cypress.config.js#setWpUserLocale).
 *
 * Environment note: this local install runs with PHP display_errors/xdebug on,
 * and an unrelated plugin emits a PHP warning that HTML-renders as an error
 * table BEFORE WordPress' #wpwrap. That foreign table widens the layout
 * viewport and pushes the whole admin page down, so `stripForeignDiagnostics()`
 * removes only that output (never anything inside #wpwrap).
 */
describe('Admin shell layout', () => {
	// MUI's `md` breakpoint (900px) is where the permanent drawer appears.
	const VIEWPORTS = [
		{ name: '1440x900', width: 1440, height: 900, docked: true },
		{ name: '1280x800', width: 1280, height: 800, docked: true },
		{ name: '768x1024', width: 768, height: 1024, docked: false },
		{ name: '390x844', width: 390, height: 844, docked: false },
		{ name: '360x800', width: 360, height: 800, docked: false },
	];

	// The Persian locale is named explicitly instead of "site default": the
	// site default is an install-level setting that a real administrator can
	// change, and the matrix must not depend on it.
	const LANGUAGES = [
		{ name: 'fa', locale: 'fa_IR', dir: 'rtl', title: 'سینرژی: مدیریت نقش‌های پیشرفته' },
		{ name: 'en', locale: 'en_US', dir: 'ltr', title: 'Synergy Advanced Role Manager' },
	];

	// Whatever the install was left with, restore it afterwards.
	let originalLocale = '';

	const stripForeignDiagnostics = () =>
		cy.window().then((win) => {
			const doc = win.document;
			const wrap = doc.getElementById('wpwrap');

			doc.querySelectorAll('table.xdebug-error, .xdebug-error').forEach((node) => {
				const holder = node.closest('font') || node;
				if (!wrap || !wrap.contains(holder)) {
					holder.remove();
				}
			});

			// The stray line break that precedes that output.
			doc.querySelectorAll('body > br').forEach((node) => node.remove());
		});

	const rect = (element) => {
		if (!element) {
			return null;
		}
		const box = element.getBoundingClientRect();
		return {
			top: box.top,
			left: box.left,
			right: box.right,
			bottom: box.bottom,
			width: box.width,
			height: box.height,
		};
	};

	/** Everything the assertions need, read in one trip through the DOM. */
	const buildState = (win) => {
		const doc = win.document;
		const adminBar = doc.getElementById('wpadminbar');
		const menu = doc.getElementById('adminmenuwrap');
		const content = doc.getElementById('wpcontent');
		const root = doc.getElementById('arm-root');
		const appBar = doc.querySelector('#arm-root .MuiAppBar-root');
		const dockedDrawer = doc.querySelector('#arm-root .MuiDrawer-docked');
		const drawerPaper = dockedDrawer
			? dockedDrawer.querySelector('.MuiDrawer-paper')
			: null;
		const openModal = Array.from(doc.querySelectorAll('.MuiDrawer-modal')).find(
			(modal) => win.getComputedStyle(modal).visibility !== 'hidden'
		);
		const openBackdrop = Array.from(doc.querySelectorAll('.MuiBackdrop-root')).find(
			(backdrop) => win.getComputedStyle(backdrop).visibility !== 'hidden'
		);

		return {
			// The shell is the plugin's own boundary: its dir attribute comes
			// from WordPress' is_rtl() (LTR is WordPress' default, so it does
			// not always appear on <html>).
			dir: root ? root.getAttribute('dir') : null,
			direction: root ? win.getComputedStyle(root).direction : null,
			documentDir: doc.documentElement.getAttribute('dir'),
			lang: doc.documentElement.getAttribute('lang'),
			clientWidth: doc.documentElement.clientWidth,
			clientHeight: doc.documentElement.clientHeight,
			// The window's own width, scrollbar included.
			innerWidth: win.innerWidth,
			scrollbarWidth: win.innerWidth - doc.documentElement.clientWidth,
			// The layout viewport in window coordinates: the document element's
			// border box. Its width is `clientWidth`, but its EDGES are what a
			// `position: fixed` box (the modal root) is drawn against - and a
			// classic scrollbar offsets them to one physical side. Which side
			// differs per engine (Chromium 138 in Cypress' Electron paints an RTL
			// scrollbar on the LEFT, the installed Chrome paints it on the RIGHT),
			// so `clientWidth` alone is a width, not a boundary, and neither is
			// `innerWidth` on its own.
			layout: rect(doc.documentElement),
			scrollWidth: doc.documentElement.scrollWidth,
			scrollY: win.scrollY,
			menu: menu ? { ...rect(menu), display: win.getComputedStyle(menu).display } : null,
			content: rect(content),
			root: rect(root),
			appBar: rect(appBar),
			appBarZ: appBar ? Number(win.getComputedStyle(appBar).zIndex) : null,
			drawer: rect(drawerPaper),
			drawerZ: drawerPaper ? Number(win.getComputedStyle(drawerPaper).zIndex) : null,
			drawerDisplay: dockedDrawer ? win.getComputedStyle(dockedDrawer).display : null,
			drawerPosition: drawerPaper ? win.getComputedStyle(drawerPaper).position : null,
			openDrawer: openModal ? rect(openModal.querySelector('.MuiDrawer-paper')) : null,
			// The mobile drawer's own boundary: MUI's modal root, which the
			// drawer is clipped to (F-RTL-7).
			openDrawerModal: rect(openModal),
			openDrawerContain: openModal ? win.getComputedStyle(openModal).contain : null,
			backdrop: rect(openBackdrop),
			backdropVisible: Boolean(openBackdrop),
			// No plugin-side language control may exist anywhere in the panel.
			languageControls: doc.querySelectorAll(
				'#arm-root [data-testid="language-toggle"], #arm-root [data-testid^="language-toggle-"]'
			).length,
			adminBar: adminBar
				? {
						...rect(adminBar),
						position: win.getComputedStyle(adminBar).position,
						display: win.getComputedStyle(adminBar).display,
				  }
				: null,
		};
	};

	/**
	 * The parts of the window that lie outside the layout viewport: the
	 * classic scrollbar, on whichever physical side the engine paints it.
	 * Empty when the browser uses overlay scrollbars (strip width 0).
	 */
	const scrollbarStrips = (state) => {
		const strips = [];
		if (!state.layout) {
			return strips;
		}
		if (state.layout.left > 0.05) {
			strips.push({ side: 'left', from: 0, to: state.layout.left });
		}
		if (state.layout.right < state.innerWidth - 0.05) {
			strips.push({ side: 'right', from: state.layout.right, to: state.innerWidth });
		}
		return strips;
	};

	/**
	 * The menu that actually reserves layout space beside the content: a
	 * docked (in-flow) menu with a real rectangle. The small-screen menu is
	 * off-canvas/fixed and is intentionally not part of this check.
	 */
	const dockedMenu = (state) => {
		const { menu } = state;
		if (!menu || menu.display === 'none' || menu.width < 1 || menu.height < 1) {
			return null;
		}
		if (state.clientWidth < 900) {
			return null;
		}
		return menu;
	};

	const assertShell = (state, { docked, dir, label }) => {
		expect(state.appBar, `${label}: app bar`).to.not.be.null;
		expect(state.root, `${label}: arm root`).to.not.be.null;
		expect(state.content, `${label}: wp content`).to.not.be.null;

		// --- language: WordPress decides, and the plugin has no switch ------
		expect(state.dir, `${label}: shell dir`).to.eq(dir);
		expect(state.direction, `${label}: shell text direction`).to.eq(dir);
		expect(state.languageControls, `${label}: no language switch`).to.eq(0);

		// --- nothing may stick out horizontally ----------------------------
		expect(state.scrollWidth, `${label}: horizontal page overflow`).to.be.at.most(
			state.clientWidth + 1
		);

		// --- the shell spans the admin content box exactly -----------------
		expect(state.root.left, `${label}: leading edge`).to.be.closeTo(state.content.left, 1);
		expect(state.root.right, `${label}: trailing edge`).to.be.closeTo(
			state.content.right,
			1.5
		);

		// --- and never runs under the native admin menu --------------------
		const menu = dockedMenu(state);
		if (menu) {
			if (dir === 'ltr') {
				expect(menu.left, `${label}: native menu is on the left`).to.be.at.most(1);
				expect(
					Math.min(state.root.left, state.drawer ? state.drawer.left : Infinity),
					`${label}: shell starts after the native menu`
				).to.be.at.least(menu.right - 1);
			} else {
				// Pinned to the physical right edge - not to clientWidth, which
				// excludes the scrollbar that RTL renders on the left.
				expect(menu.right, `${label}: native menu is on the right`).to.be.at.least(
					state.clientWidth - 1
				);
				expect(
					menu.right,
					`${label}: native menu reaches the viewport edge`
				).to.be.at.most(state.innerWidth + 1);
				expect(
					Math.max(state.root.right, state.drawer ? state.drawer.right : -Infinity),
					`${label}: shell ends before the native menu`
				).to.be.at.most(menu.left + 1);
			}
		}

		if (docked) {
			expect(state.drawer, `${label}: docked drawer`).to.not.be.null;
			expect(state.drawer.width, `${label}: sidebar width`).to.be.closeTo(250, 0.05);

			// F-RTL-5: the sidebar is viewport-fixed, so its menu-facing edge
			// must land exactly on the native menu's edge - no hairline gap,
			// no overlap. Asserted against WordPress' own box (not against the
			// shell) so it is a real check, and to sub-pixel precision so a
			// rounded inset (browser zoom, DPR scaling, fractional admin
			// layout) cannot pass.
			if (menu) {
				if (dir === 'ltr') {
					expect(
						state.drawer.left,
						`${label}: sidebar flush with the native menu`
					).to.be.closeTo(menu.right, 0.05);
				} else {
					expect(
						state.drawer.right,
						`${label}: sidebar flush with the native menu`
					).to.be.closeTo(menu.left, 0.05);
				}
			}

			// (2) Side by side, app bar on top of the stacking order.
			const sideBySide =
				state.appBar.left >= state.drawer.right - 1 ||
				state.appBar.right <= state.drawer.left + 1;
			expect(sideBySide, `${label}: app bar beside the sidebar`).to.be.true;
			expect(state.appBarZ, `${label}: app bar z-index`).to.be.greaterThan(state.drawerZ);

			// The sidebar sits on the shell's inline-start edge (right in RTL,
			// left in LTR) and the app bar fills the rest of the content area.
			if (dir === 'ltr') {
				expect(state.drawer.left, `${label}: sidebar on the left`).to.be.closeTo(
					state.root.left,
					0.05
				);
				expect(state.appBar.left, `${label}: bar starts after the sidebar`).to.be.closeTo(
					state.drawer.right,
					1
				);
				expect(state.appBar.right, `${label}: bar ends at the content edge`).to.be.closeTo(
					state.root.right,
					1.5
				);
			} else {
				expect(state.drawer.right, `${label}: sidebar on the right`).to.be.closeTo(
					state.root.right,
					0.05
				);
				expect(state.appBar.right, `${label}: bar ends before the sidebar`).to.be.closeTo(
					state.drawer.left,
					1
				);
				expect(state.appBar.left, `${label}: bar starts at the content edge`).to.be.closeTo(
					state.root.left,
					1
				);
			}

			// (3) On screen top to bottom, pinned below the admin bar (KI-15).
			const adminBottom = state.adminBar ? Math.max(state.adminBar.bottom, 0) : 0;
			expect(state.drawer.top, `${label}: sidebar top`).to.be.closeTo(adminBottom, 1);
			expect(state.drawer.bottom, `${label}: sidebar bottom`).to.be.at.most(
				state.clientHeight + 1
			);
		} else {
			expect(state.drawerDisplay, `${label}: docked drawer hidden`).to.eq('none');
		}

		// (4) The bar never slides under the WordPress chrome above the shell,
		// and reserves no dead band of its own.
		//
		// The bar is `position: sticky` INSIDE the shell, so at rest it sits at
		// the shell's own top edge. That edge equals the admin bar's bottom only
		// when nothing is rendered between them. WordPress draws its admin
		// notices (#wpbody-content > .notice) exactly there, on any screen that
		// has one, and the shell follows them - which is unchanged WordPress
		// behaviour, not a plugin decision. So the contract asserted here is:
		//  - the bar is never above the admin bar (never slides underneath it),
		//  - the bar's top is max(admin bar bottom, shell top): the chrome edge
		//    when the shell starts there, the shell's own edge otherwise, and
		//    an already-stuck bar once the page has scrolled.
		const barOnScreen =
			state.adminBar &&
			state.adminBar.display !== 'none' &&
			state.adminBar.bottom > 0;
		const chromeBottom = barOnScreen ? Math.max(state.adminBar.bottom, 0) : 0;
		const expectedBarTop = Math.max(chromeBottom, Math.min(state.root.top, state.clientHeight));

		expect(state.appBar.top, `${label}: app bar never under the admin bar`).to.be.at.least(
			chromeBottom - 1
		);
		expect(
			state.appBar.top,
			barOnScreen
				? `${label}: app bar rests on the chrome or the shell edge`
				: `${label}: no dead band without a visible admin bar`
		).to.be.closeTo(expectedBarTop, 1);
	};

	/**
	 * The open mobile drawer's boundary contract (F-RTL-7), independent of
	 * which physical side the engine puts the classic scrollbar on.
	 *
	 * `clientWidth` is the layout viewport's WIDTH, not its right edge: with a
	 * classic scrollbar the viewport is offset to one physical side, and in RTL
	 * that side is engine-dependent (Electron/Chromium 138 puts it on the
	 * leading edge, the installed Chrome on the trailing one). The boundary is
	 * the document element's rect; the scrollbar is whatever part of the window
	 * that rect leaves uncovered.
	 */
	const assertDrawerBoundary = (win, state) => {
		const strips = scrollbarStrips(state);
		expect(
			strips.reduce((total, strip) => total + (strip.to - strip.from), 0),
			'scrollbar strip is the window outside the layout viewport'
		).to.be.closeTo(state.scrollbarWidth, 0.5);
		expect(
			state.openDrawerModal.left,
			'modal root starts at the layout viewport'
		).to.be.closeTo(state.layout.left, 0.05);
		expect(
			state.openDrawerModal.right,
			'modal root ends at the layout viewport'
		).to.be.closeTo(state.layout.right, 0.05);
		expect(state.openDrawerContain, 'drawer is clipped to the shell').to.include(
			'paint'
		);
		expect(state.openDrawer.left, 'drawer stays in the application area').to.be.at.least(
			state.layout.left - 0.05
		);
		expect(
			state.openDrawer.right,
			'drawer stays inside the layout viewport'
		).to.be.at.most(state.layout.right + 0.05);

		// The scrollbar stays visible and unobstructed: no layer of the drawer
		// may reach into the strip, and the strip's own hit test must not land
		// on the drawer (a `null` hit means the browser is painting its
		// scrollbar there, which is the intended outcome).
		[
			['modal root', state.openDrawerModal],
			['backdrop', state.backdrop],
			['drawer', state.openDrawer],
		].forEach(([name, box]) => {
			strips.forEach((strip) => {
				if (strip.side === 'left') {
					expect(box.left, `${name} stays clear of the left scrollbar strip`).to.be.at.least(
						strip.to - 0.05
					);
				} else {
					expect(
						box.right,
						`${name} stays clear of the right scrollbar strip`
					).to.be.at.most(strip.from + 0.05);
				}
			});
		});
		strips.forEach((strip) => {
			const hit = win.document.elementFromPoint(
				(strip.from + strip.to) / 2,
				Math.round(win.innerHeight / 2)
			);
			expect(
				hit ? hit.closest('.MuiDrawer-modal') : null,
				`the ${strip.side} scrollbar strip is not covered by the drawer`
			).to.be.null;
		});
	};

	/** Retryable: the shell re-measures a frame after a resize. */
	const expectShell = (options) =>
		cy.window().should((win) => assertShell(buildState(win), options));

	const scrollTo = (y) =>
		cy.window().then((win) => {
			win.scrollTo(0, y);
			return cy.wait(150, { log: false });
		});

	const scrollToEnd = () =>
		cy.window().then((win) => {
			win.scrollTo(0, win.document.documentElement.scrollHeight);
			return cy.wait(250, { log: false });
		});

	const openMobileDrawer = () =>
		cy.get('#arm-root .MuiAppBar-root button').first().click();

	const applyLanguage = (language) => {
		cy.wpAdminLocale(language.locale);
		cy.viewport(1440, 900);
		cy.visitPluginPage('#/');
		stripForeignDiagnostics();
		// A page load is the only way WordPress' locale reaches the bundle.
		cy.get('#arm-root').should('have.attr', 'dir', language.dir);
	};

	before(() => {
		cy.loginAsAdmin();
		cy.task('getWpUserLocale', { login: 'admin' }).then((locale) => {
			originalLocale = locale;
		});
	});

	after(() => {
		cy.task('setWpUserLocale', { login: 'admin', locale: originalLocale });
	});

	LANGUAGES.forEach((language) => {
		describe(`WordPress admin language: ${language.name} (${language.dir})`, () => {
			VIEWPORTS.forEach((viewport) => {
				it(`keeps the shell correct at ${viewport.name}`, () => {
					cy.loginAsAdmin();
					applyLanguage(language);

					cy.viewport(viewport.width, viewport.height);
					const label = `${viewport.name} ${language.dir}`;
					const options = { docked: viewport.docked, dir: language.dir };

					// --- top of the page -------------------------------------
					expectShell({ ...options, label: `${label} top` });

					// --- scrolled, on a page long enough to really scroll -----
					cy.window().then((win) => {
						win.location.hash = '#/guide';
					});
					cy.get('[data-testid="guide-content"]', { timeout: 10000 }).should('exist');
					scrollTo(700);
					expectShell({ ...options, label: `${label} scrolled` });

					// --- page end: no sidebar jump ---------------------------
					scrollToEnd();
					expectShell({ ...options, label: `${label} bottom` });

					scrollTo(0);
				});
			});

			it('re-anchors the sidebar when WordPress folds the menu after the page has settled', () => {
				// F-RTL-6: WordPress collapses its menu (160px -> 36px) and pulls
				// #wpcontent in to match through its own stylesheet. It fires NO
				// resize event for that, and its own JS can rewrite the chrome after
				// the plugin has already measured once. A measurement taken before
				// that change leaves the fixed sidebar with a stale inset, which is
				// the "sidebar jumps toward the left and stays there" symptom after
				// a zoom step crosses WordPress' auto-fold breakpoint.
				cy.loginAsAdmin();
				applyLanguage(language);
				cy.viewport(1440, 900);
				cy.wait(300, { log: false });
				expectShell({ docked: true, dir: language.dir, label: `${language.dir} unfolded` });

				cy.document().then((doc) => {
					doc.body.classList.add('folded');
				});

				cy.window().should((win) => {
					const state = buildState(win);
					const menu = dockedMenu(state);
					expect(menu, `${language.dir} folded menu`).to.not.be.null;
					expect(menu.width, `${language.dir} menu really folded`).to.be.closeTo(36, 1);
				});
				expectShell({ docked: true, dir: language.dir, label: `${language.dir} folded` });

				cy.document().then((doc) => {
					doc.body.classList.remove('folded');
				});
				expectShell({ docked: true, dir: language.dir, label: `${language.dir} unfolded again` });
			});

			it('opens the mobile drawer from the WordPress side, inside the viewport', () => {
				cy.loginAsAdmin();
				applyLanguage(language);
				cy.viewport(390, 844);
				cy.wait(300, { log: false });

				// F-RTL-4: the OPENING ANIMATION is part of the contract, not just
				// the resting position. MUI applies the entry transform in an effect,
				// so the first painted frame of the transition shows the paper
				// completely outside its anchor edge. A frame recorder is installed
				// BEFORE the click and runs through the transition, so the sampled
				// frames prove the drawer enters from the WordPress side instead of
				// sweeping across the page from the opposite edge.
				cy.window().then((win) => {
					const doc = win.document;
					win.__armDrawerSamples = [];
					const started = win.performance.now();
					const record = () => {
						const modal = Array.from(doc.querySelectorAll('.MuiDrawer-modal')).find(
							(node) => win.getComputedStyle(node).visibility !== 'hidden'
						);
						const paper = modal ? modal.querySelector('.MuiDrawer-paper') : null;
						if (paper) {
							const box = paper.getBoundingClientRect();
							win.__armDrawerSamples.push({ left: box.left, right: box.right });
						}
						if (win.performance.now() - started < 1200) {
							win.requestAnimationFrame(record);
						}
					};
					win.requestAnimationFrame(record);
				});

				openMobileDrawer();
				cy.wait(700, { log: false });

				cy.window().then((win) => {
					const samples = win.__armDrawerSamples || [];
					expect(samples.length, 'opening frames sampled').to.be.greaterThan(0);

					// F-RTL-7: the boundary the drawer belongs to is the plugin
					// application - the plugin's own top bar - not the browser
					// viewport. `innerWidth` includes the scrollbar strip that the
					// shell and the drawer have to stay clear of, so the origin is
					// asserted against the top bar's edge.
					const state = buildState(win);

					if (language.dir === 'rtl') {
						const boundary = state.appBar.right;
						expect(
							samples.some((sample) => sample.left >= boundary - 0.5),
							'RTL: the drawer starts outside the shell boundary'
						).to.be.true;
						expect(
							samples.every((sample) => sample.left >= boundary - 250 - 0.5),
							'RTL: the drawer never travels in from the left side'
						).to.be.true;
					} else {
						// Existing LTR behaviour: enters from, and only from, the left
						// edge of the same application boundary.
						const boundary = state.appBar.left;
						expect(
							samples.some((sample) => sample.right <= boundary + 0.5),
							'LTR: the drawer starts outside the shell boundary'
						).to.be.true;
						expect(
							samples.every((sample) => sample.right <= boundary + 250 + 0.5),
							'LTR: the drawer never travels in from the right side'
						).to.be.true;
					}
				});

				cy.window().should((win) => {
					const state = buildState(win);

					expect(state.openDrawer, 'open drawer').to.not.be.null;
					expect(state.backdropVisible, 'backdrop visible').to.be.true;
					expect(state.languageControls, 'no language switch').to.eq(0);

					// --- F-RTL-7: the drawer is the plugin application's child -----
					// Top: immediately below the plugin's own top bar. It used to
					// start below the native WordPress admin bar, which left it
					// covering the plugin toolbar underneath that bar.
					expect(state.openDrawer.top, 'drawer top is the top bar bottom').to.be.closeTo(
						state.appBar.bottom,
						0.5
					);
					expect(state.openDrawer.bottom, 'drawer reaches the bottom edge').to.be.closeTo(
						state.clientHeight,
						0.5
					);

					// Boundary: the plugin shell's edge, read from the live top bar
					// rather than derived from a viewport constant. On a page whose
					// classic scrollbar is on the trailing side the shell edge is 15 px
					// inside `clientWidth`; on the RTL admin in a browser that paints
					// that scrollbar on the leading side the shell edge equals
					// `innerWidth`. Only the measured edge is correct in both.
					if (language.dir === 'rtl') {
						expect(
							state.openDrawer.right,
							'RTL drawer rests on the shell edge'
						).to.be.closeTo(state.appBar.right, 0.05);
					} else {
						expect(
							state.openDrawer.left,
							'LTR drawer rests on the shell edge'
						).to.be.closeTo(state.appBar.left, 0.05);
					}

					// Nothing may be painted outside the application area: the
					// modal root is that boundary and clips the paper (including
					// the entry frames, which start a full drawer width outside
					// it).
					assertDrawerBoundary(win, state);

					// The page keeps its own scrollbar: no scroll lock, so no body
					// padding compensation and no layout viewport that grows under
					// the drawer.
					expect(
						win.getComputedStyle(win.document.body).paddingRight,
						'no scroll-lock padding compensation'
					).to.eq('0px');

					// The backdrop dims the application, not WordPress' chrome.
					expect(state.backdrop.top, 'backdrop starts under the top bar').to.be.closeTo(
						state.appBar.bottom,
						0.5
					);

					expect(state.openDrawer.width, 'drawer width').to.be.closeTo(250, 0.05);
					expect(state.scrollWidth, 'no horizontal overflow').to.be.at.most(
						state.clientWidth + 1
					);
				});

				// Escape is a real user action: no forced clicks anywhere.
				cy.get('body').type('{esc}');
				cy.window().should((win) => {
					expect(buildState(win).openDrawer, 'drawer closed by Escape').to.be.null;
				});
			});

			it('navigates from the mobile drawer and closes it', () => {
				cy.loginAsAdmin();
				applyLanguage(language);
				cy.viewport(360, 800);
				cy.wait(300, { log: false });

				openMobileDrawer();
				cy.get('.MuiDrawer-modal .MuiDrawer-paper').should('be.visible');

				// The same boundary contract at the second mobile width: at 360x800
				// the drawer must still rest on the shell edge and leave the
				// scrollbar strip alone.
				cy.window().should((win) => assertDrawerBoundary(win, buildState(win)));

				const target = language.dir === 'rtl' ? 'نقش‌ها' : 'Roles';
				cy.get('.MuiDrawer-modal .MuiListItemButton-root')
					.contains(target)
					.click();

				cy.url().should('include', '#/roles');
				cy.window().should((win) => {
					expect(buildState(win).openDrawer, 'drawer closed after navigation').to.be
						.null;
				});
				cy.get('[data-testid="roles-table"], [data-testid="empty-state"]').should(
					'exist'
				);
			});
		});
	});

	it('follows the WordPress admin language and offers no switch of its own', () => {
		cy.loginAsAdmin();

		// Persian: RTL shell, Persian copy, no language control.
		cy.wpAdminLocale('fa_IR');
		cy.viewport(1440, 900);
		cy.visitPluginPage('#/');
		stripForeignDiagnostics();

		cy.get('#arm-root').should('have.attr', 'dir', 'rtl');
		cy.get('#arm-root').should('have.css', 'direction', 'rtl');
		cy.document().should((doc) => {
			expect(doc.documentElement.getAttribute('dir'), 'WordPress document dir').to.eq(
				'rtl'
			);
		});
		cy.get('#arm-root .MuiAppBar-root').should('contain', 'سینرژی');
		cy.get('#arm-root [data-testid="language-toggle"]').should('not.exist');

		// English: the same page, reloaded after WordPress' locale changed,
		// is LTR and English - from the WordPress setting alone.
		cy.wpAdminLocale('en_US');
		cy.visitPluginPage('#/');
		stripForeignDiagnostics();

		cy.get('#arm-root').should('have.attr', 'dir', 'ltr');
		cy.get('#arm-root').should('have.css', 'direction', 'ltr');
		// WordPress does not put dir="ltr" on <html> (LTR is its default), so
		// only the absence of a contradicting RTL declaration can be asserted.
		cy.document().should((doc) => {
			expect(doc.documentElement.getAttribute('dir'), 'WordPress document dir').to.not.eq(
				'rtl'
			);
		});
		cy.get('#arm-root .MuiAppBar-root').should('contain', 'Synergy');
		cy.get('#arm-root [data-testid="language-toggle"]').should('not.exist');
		// Translations are still bundled for both languages.
		cy.contains('.MuiListItemButton-root', 'Roles').should('exist');

		// Restore, and prove the plugin follows WordPress back. The expected
		// direction is read from the admin page WordPress rendered, not
		// assumed: the site default is an install-level setting.
		cy.wpAdminLocale(originalLocale);
		cy.visitPluginPage('#/');
		stripForeignDiagnostics();
		cy.window().should((win) => {
			const root = win.document.getElementById('arm-root');
			expect(root.getAttribute('dir'), 'panel dir follows WordPress').to.eq(
				win.getComputedStyle(win.document.body).direction
			);
		});
	});

	it('keeps the small-screen drawer out of the content flow while closed', () => {
		cy.loginAsAdmin();
		cy.viewport(390, 844);
		cy.visitPluginPage('#/');
		stripForeignDiagnostics();
		cy.wait(300, { log: false });

		cy.window().should((win) => {
			const state = buildState(win);

			expect(state.drawerDisplay, 'docked drawer hidden').to.eq('none');
			expect(state.scrollWidth, 'no horizontal page overflow').to.be.at.most(
				state.clientWidth + 1
			);
			expect(state.root.left).to.be.closeTo(state.content.left, 1);
			expect(state.root.right).to.be.closeTo(state.content.right, 1.5);

			// The modal drawer is kept mounted, but MUI hides it when closed:
			// it must not be visible, focusable or in the page's width.
			const modals = Array.from(win.document.querySelectorAll('.MuiDrawer-modal'));
			expect(modals.length, 'modal drawer mounted').to.be.greaterThan(0);
			modals.forEach((modal) => {
				expect(
					win.getComputedStyle(modal).visibility,
					'closed modal drawer hidden'
				).to.eq('hidden');
			});
			const backdrop = win.document.querySelector('.MuiBackdrop-root');
			if (backdrop) {
				expect(
					win.getComputedStyle(backdrop).visibility,
					'closed backdrop hidden'
				).to.eq('hidden');
			}
		});
	});
});
