import React from 'react';
import App from '../../assets/src/App';
import i18n from '../../assets/src/i18n';
import {
	FIXED_PROBE_ID,
	measureAdminBarOffset,
	measureAdminMenu,
	measureContentInsets,
	measureDrawerInset,
	measureFixedEdges,
	measureShellClearance,
} from '../../assets/src/components/layout/wpAdminChrome';

/**
 * Shell layout contracts (responsive admin shell correction).
 *
 * These assertions encode the geometry that used to be wrong:
 *   - the app bar must sit BESIDE the permanent drawer, never underneath it;
 *   - the app bar must win the stacking order against the drawer paper;
 *   - the drawer must be sized against the space actually left on screen, so
 *     its footer stays visible (KI-15);
 *   - the admin bar offset, the native admin menu's side and the shell
 *     clearance all come from measurement, not from constants or from the
 *     panel language;
 *   - there is no plugin-side language switch: WordPress owns language and
 *     direction.
 *
 * No WordPress chrome exists in a component test, which is also the
 * "admin bar absent" case: the shell must then reserve nothing at the top.
 */

const rectOf = (element) => element.getBoundingClientRect();

function addAdminBar(style = {}) {
	return cy.document().then((doc) => {
		const existing = doc.getElementById('wpadminbar');
		if (existing) {
			existing.remove();
		}
		const bar = doc.createElement('div');
		bar.id = 'wpadminbar';
		Object.assign(bar.style, {
			position: 'fixed',
			top: '0px',
			left: '0px',
			width: '100%',
			height: '32px',
			...style,
		});
		doc.body.appendChild(bar);
		return cy.wrap(bar, { log: false });
	});
}

function removeAdminBar() {
	return cy.document().then((doc) => {
		doc.getElementById('wpadminbar')?.remove();
		doc.getElementById('wpcontent')?.remove();
		doc.getElementById('adminmenuwrap')?.remove();
	});
}

/** Places a docked native admin menu and the admin content box beside it. */
function addDockedAdminMenu({ side = 'left', width = 160, padding = 20 } = {}) {
	return cy.document().then((doc) => {
		doc.getElementById('adminmenuwrap')?.remove();
		doc.getElementById('wpcontent')?.remove();
		// Deterministic geometry: no default 8px body margin.
		doc.body.style.margin = '0px';

		const menu = doc.createElement('div');
		menu.id = 'adminmenuwrap';
		Object.assign(menu.style, {
			position: 'relative',
			float: side,
			width: `${width}px`,
			height: '400px',
			marginTop: '32px',
		});

		const content = doc.createElement('div');
		content.id = 'wpcontent';
		Object.assign(content.style, {
			marginTop: '32px',
			padding: side === 'left' ? `0px 0px 0px ${padding}px` : `0px ${padding}px 0px 0px`,
			// The admin page itself keeps the menu and content apart...
			[side === 'left' ? 'marginLeft' : 'marginRight']: `${width}px`,
			direction: side === 'left' ? 'ltr' : 'rtl',
			height: '400px',
		});

		doc.body.appendChild(menu);
		doc.body.appendChild(content);
		return cy.wrap({ menu, content }, { log: false });
	});
}

const seedWpConfig = (config) =>
	cy.window().then((win) => {
		win.ARM_CONFIG = config;
	});

describe('<App /> - shared shell geometry', () => {
	beforeEach(() => {
		cy.viewport(1440, 900);
	});

	afterEach(() => {
		removeAdminBar();
		cy.window().then((win) => {
			delete win.ARM_CONFIG;
		});
		i18n.changeLanguage('fa');
	});

	it('renders the app bar beside the permanent drawer, never over it', () => {
		cy.mount(<App />);

		cy.get('.MuiAppBar-root').should(($bar) => {
			const paper = document.querySelector('.MuiDrawer-docked .MuiDrawer-paper');
			expect(paper, 'permanent drawer paper').to.exist;

			const bar = rectOf($bar[0]);
			const drawer = rectOf(paper);

			// RTL is the default test language, so the drawer is on the right.
			expect(bar.right, 'app bar ends before the drawer starts').to.be.at.most(
				drawer.left + 0.5
			);
			expect(drawer.width, 'drawer keeps its width').to.be.closeTo(250, 1);
			// ...and both start at the same top edge (no admin bar here).
			expect(bar.top, 'app bar top').to.be.closeTo(drawer.top, 1);
		});
	});

	it('keeps the app bar above the drawer paper in the stacking order', () => {
		cy.mount(<App />);

		cy.get('.MuiAppBar-root').should(($bar) => {
			const paper = document.querySelector('.MuiDrawer-docked .MuiDrawer-paper');
			const barZ = Number(window.getComputedStyle($bar[0]).zIndex);
			const paperZ = Number(window.getComputedStyle(paper).zIndex);

			expect(barZ, 'app bar z-index').to.be.greaterThan(paperZ);
		});
	});

	it('sizes the drawer to the space left on screen', () => {
		cy.mount(<App />);

		cy.get('.MuiDrawer-docked .MuiDrawer-paper').should(($paper) => {
			const drawer = rectOf($paper[0]);

			expect(drawer.top, 'drawer starts at the top of the shell').to.be.at.most(1);
			expect(drawer.height, 'drawer is as tall as the viewport').to.be.closeTo(
				window.innerHeight,
				2
			);
		});
	});

	it('renders no language switch in the top bar (WordPress owns the language)', () => {
		cy.mount(<App />);

		cy.get('[data-testid="language-toggle"]').should('not.exist');
		cy.get('.MuiAppBar-root').should(($bar) => {
			// Only the navigation button remains: no language control, and no
			// disabled/placeholder stand-in for one either.
			expect($bar.find('[aria-label*="English"]').length).to.eq(0);
			expect($bar.find('[aria-label*="فارسی"]').length).to.eq(0);
			expect($bar.find('button').length, 'top bar buttons').to.eq(1);
		});
	});

	it('anchors the mobile drawer on the WordPress side in both directions', () => {
		cy.viewport(390, 844);
		cy.mount(<App />);

		// Persian WordPress admin: RTL, so the drawer opens from the right.
		cy.get('.MuiAppBar-root button').first().click();
		cy.get('.MuiDrawer-modal .MuiDrawer-paper').should(($paper) => {
			const box = rectOf($paper[0]);
			const bar = rectOf(document.querySelector('.MuiAppBar-root'));

			expect(box.right, 'RTL drawer hugs the shell edge').to.be.closeTo(bar.right, 0.05);
			// Boundary: the layout viewport's edge, not `innerWidth` (which
			// includes a classic scrollbar's strip).
			expect(box.left, 'RTL drawer stays inside the application').to.be.at.least(
				document.documentElement.getBoundingClientRect().left - 0.05
			);
		});
		cy.get('body').type('{esc}');
		cy.get('.MuiDrawer-modal .MuiDrawer-paper').should('not.be.visible');

		// English WordPress admin: LTR, so the same drawer opens from the left.
		seedWpConfig({ locale: 'en_US', isRtl: '' });
		cy.mount(<App />);
		cy.get('.MuiAppBar-root button').first().click();
		cy.get('.MuiDrawer-modal .MuiDrawer-paper').should(($paper) => {
			const box = rectOf($paper[0]);
			const bar = rectOf(document.querySelector('.MuiAppBar-root'));

			expect(box.left, 'LTR drawer hugs the shell edge').to.be.closeTo(bar.left, 0.05);
			expect(box.right, 'LTR drawer stays inside the application').to.be.at.most(
				document.documentElement.getBoundingClientRect().right + 0.05
			);
		});
	});

	it('places the mobile drawer inside the plugin application, below its top bar', () => {
		// F-RTL-7: the drawer belongs to the plugin shell. It must start where
		// the plugin's own top bar ends (not below the native WordPress admin
		// bar, which the plugin bar itself sits under), stop at the shell's
		// inline edge, reach the bottom of the layout viewport, and be clipped
		// to that area so neither its resting position nor its entry frames
		// can paint over the page scrollbar next to the shell.
		cy.viewport(390, 844);
		addAdminBar({ position: 'fixed', height: '32px' });
		cy.mount(<App />);

		cy.get('.MuiAppBar-root button').first().click();
		cy.get('.MuiDrawer-modal .MuiDrawer-paper').should(($paper) => {
			const paper = rectOf($paper[0]);
			const bar = rectOf(document.querySelector('.MuiAppBar-root'));
			const modal = $paper[0].closest('.MuiDrawer-modal');
			const backdrop = document.querySelector('.MuiBackdrop-root');

			// The plugin top bar is under the 32px admin bar, so its bottom
			// edge is somewhere below 32 - the drawer has to follow it there.
			expect(bar.top, 'top bar starts under the admin bar').to.be.closeTo(32, 1);
			expect(paper.top, 'drawer starts at the top bar bottom').to.be.closeTo(bar.bottom, 0.05);
			expect(paper.top, 'drawer does not start at the admin bar').to.be.greaterThan(32);
			expect(paper.bottom, 'drawer reaches the bottom edge').to.be.closeTo(
				window.innerHeight,
				0.5
			);
			expect(paper.right, 'drawer stops at the shell edge').to.be.closeTo(bar.right, 0.05);

			// Clipped to the application area, and the backdrop dims that same
			// area instead of WordPress' chrome.
			expect(modal, 'drawer modal root').to.exist;
			expect(window.getComputedStyle(modal).contain, 'modal clips its content').to.include(
				'paint'
			);
			expect(window.getComputedStyle(backdrop).top, 'backdrop top').to.eq(
				`${Math.round(paper.top)}px`
			);
		});

		// Escape still closes it, so the modal-drawer contract is unchanged.
		cy.get('body').type('{esc}');
		cy.get('.MuiDrawer-modal .MuiDrawer-paper').should('not.be.visible');
	});

	it('stays flush with the viewport on a small screen and offsets the bar by the measured admin chrome', () => {
		cy.viewport(390, 844);
		cy.mount(<App />);

		cy.get('.MuiAppBar-root').should(($bar) => {
			const bar = rectOf($bar[0]);
			const drawer = document.querySelector('.MuiDrawer-docked .MuiDrawer-paper');

			expect(bar.left, 'no leading gap').to.be.at.most(1);
			expect(bar.right, 'no trailing gap').to.be.at.most(window.innerWidth + 0.5);
			expect(bar.right - bar.left, 'bar spans the viewport').to.be.closeTo(
				window.innerWidth,
				2
			);
			// The permanent drawer is not part of the small-screen shell.
			expect(window.getComputedStyle(drawer.parentElement).display).to.eq('none');
		});
	});
});

describe('wpAdminChrome measurements', () => {
	afterEach(() => {
		removeAdminBar();
	});

	it('reserves the height of a fixed admin bar', () => {
		addAdminBar({ position: 'fixed', height: '32px' });
		cy.window().then((win) => {
			expect(measureAdminBarOffset(win.document, win)).to.eq(32);
		});
	});

	it('reserves nothing when the absolutely positioned bar has scrolled away', () => {
		addAdminBar({ position: 'absolute', top: '-400px', height: '46px' });
		cy.window().then((win) => {
			expect(measureAdminBarOffset(win.document, win)).to.eq(0);
		});
	});

	it('reserves the visible part of a partially scrolled absolute bar', () => {
		addAdminBar({ position: 'absolute', top: '-20px', height: '46px' });
		cy.window().then((win) => {
			expect(measureAdminBarOffset(win.document, win)).to.eq(26);
		});
	});

	it('reserves nothing when there is no admin bar', () => {
		cy.window().then((win) => {
			expect(measureAdminBarOffset(win.document, win)).to.eq(0);
		});
	});

	it('reads the physical padding WordPress puts on the content wrapper', () => {
		cy.document().then((doc) => {
			const content = doc.createElement('div');
			content.id = 'wpcontent';
			content.style.padding = '0px 10px 0px 20px';
			doc.body.appendChild(content);
		});

		cy.window().then((win) => {
			// Physical left/right, so a panel language that differs from the
			// admin page's own direction cannot swap the sides.
			expect(measureContentInsets(win.document, win)).to.deep.eq({
				left: 20,
				right: 10,
			});
		});
	});

	it('publishes the measured offset to the shell', () => {
		addAdminBar({ position: 'fixed', height: '32px' });
		cy.mount(<App />);

		// The hook only runs its measurement after mount; a resize is one of
		// the events it listens to, so this is the same path a real page
		// breakpoint change takes.
		cy.window().trigger('resize');

		cy.get('.MuiAppBar-root').should(($bar) => {
			expect(window.getComputedStyle($bar[0]).top, 'sticky top').to.eq('32px');
		});
	});

	it('reads which physical side the docked native admin menu is on', () => {
		addDockedAdminMenu({ side: 'left' });
		cy.window().then((win) => {
			const menu = measureAdminMenu(win.document, win);
			expect(menu, 'docked menu').to.exist;
			expect(menu.side, 'menu side').to.eq('left');
			expect(menu.width, 'menu width').to.be.closeTo(160, 1);
		});
	});

	it('reads a right-docked menu as being on the right, not from the language', () => {
		addDockedAdminMenu({ side: 'right' });
		cy.window().then((win) => {
			expect(measureAdminMenu(win.document, win).side).to.eq('right');
		});
	});

	it('ignores an overlay (small-screen) admin menu', () => {
		cy.document().then((doc) => {
			const menu = doc.createElement('div');
			menu.id = 'adminmenuwrap';
			Object.assign(menu.style, {
				position: 'fixed',
				left: '0px',
				top: '0px',
				width: '160px',
				height: '100%',
			});
			doc.body.appendChild(menu);
		});
		cy.window().then((win) => {
			expect(measureAdminMenu(win.document, win)).to.be.null;
		});
	});

	it('needs no clearance when WordPress already insets the content from its menu', () => {
		addDockedAdminMenu({ side: 'left' });
		cy.window().then((win) => {
			expect(measureShellClearance(win.document, win)).to.deep.eq({ left: 0, right: 0 });
		});
	});

	it('adds clearance when the content box runs under a left-docked menu', () => {
		// The stale-stylesheet case: the admin page keeps an RTL margin while
		// the document is LTR, so #wpcontent starts under the native menu.
		cy.document().then((doc) => {
			doc.getElementById('adminmenuwrap')?.remove();
			doc.getElementById('wpcontent')?.remove();
			doc.body.style.margin = '0px';

			const menu = doc.createElement('div');
			menu.id = 'adminmenuwrap';
			menu.style.cssText =
				'position:relative;float:left;width:160px;height:400px;margin-top:32px';
			doc.body.appendChild(menu);

			const content = doc.createElement('div');
			content.id = 'wpcontent';
			content.style.cssText =
				'margin-top:32px;margin-right:160px;padding:0 20px 0 0;height:400px';
			doc.body.appendChild(content);
		});

		cy.window().then((win) => {
			const clearance = measureShellClearance(win.document, win);
			expect(clearance.left, 'physical clearance on the menu side').to.be.closeTo(160, 1);
			expect(clearance.right, 'no clearance on the other side').to.eq(0);
		});
	});

	it('derives the fixed sidebar inset from the admin content box, not the panel language', () => {
		addDockedAdminMenu({ side: 'left' });
		cy.mount(<App />);

		cy.window().then((win) => {
			const content = win.document.getElementById('wpcontent').getBoundingClientRect();
			// LTR: the sidebar's inline start is the content box's left edge.
			expect(measureDrawerInset(win.document, win, 'ltr')).to.be.closeTo(
				content.left,
				1
			);
			// RTL: measured from the right edge of the viewport to the box's
			// right edge -- the admin menu's side never enters the answer.
			expect(measureDrawerInset(win.document, win, 'rtl')).to.be.closeTo(
				win.document.documentElement.clientWidth - content.right,
				1
			);
		});
	});

	it('renders the fixed-position reference probe inside the shell', () => {
		addDockedAdminMenu({ side: 'right' });
		cy.mount(<App />);

		cy.get(`[data-testid="${FIXED_PROBE_ID}"]`).should(($probe) => {
			const probe = $probe[0];
			const box = probe.getBoundingClientRect();
			const style = window.getComputedStyle(probe);

			expect(style.position, 'probe is fixed').to.eq('fixed');
			expect(style.visibility, 'probe paints nothing').to.eq('hidden');
			expect(style.pointerEvents, 'probe takes no input').to.eq('none');
			expect(box.height, 'probe is out of the way vertically').to.eq(0);
			// It spans the fixed containing block, which is what makes its edges
			// the edges the sidebar's `left:`/`right:` resolve against.
			expect(box.width, 'probe spans the fixed containing block').to.be.closeTo(
				document.documentElement.clientWidth,
				1
			);
		});
	});

	it('measures the sidebar inset against the fixed reference edges, not innerWidth', () => {
		// A classic (non-overlay) scrollbar makes the fixed containing block end
		// before window.innerWidth: exactly the RTL Desktop gap this correction
		// is about. The probe is the only thing that knows the difference, so
		// moving its edge by 15px must move the measured inset by 15px too -
		// while an innerWidth-based measurement would not budge.
		addDockedAdminMenu({ side: 'right' });
		cy.mount(<App />);

		cy.get(`[data-testid="${FIXED_PROBE_ID}"]`).then(($probe) => {
			$probe[0].style.right = '15px';
		});

		cy.window().then((win) => {
			const doc = win.document;
			const content = doc.getElementById('wpcontent').getBoundingClientRect();
			const edges = measureFixedEdges(doc);
			const inset = measureDrawerInset(doc, win, 'rtl');

			expect(edges.right, 'probe right edge honours the reserved strip').to.be.closeTo(
				win.innerWidth - 15,
				1
			);
			expect(inset, 'inset is derived from the probe edge').to.be.closeTo(
				edges.right - content.right,
				0.01
			);
			expect(inset, 'inset excludes the strip innerWidth counts').to.be.closeTo(
				win.innerWidth - content.right - 15,
				0.5
			);
		});
	});

	it('keeps the sidebar inset sub-pixel so a fractional layout cannot leave a seam', () => {
		// Browser zoom other than 100%, DPR scaling and fractional admin chrome
		// all make the admin layout edge fractional. Here WordPress' native
		// menu is 160.4px wide and #wpcontent reserves exactly that much: the
		// fixed sidebar must sit on the menu's edge to the same sub-pixel, not
		// on a rounded whole-pixel offset (which left a hairline gap, or a
		// hairline overlap, along the whole height of the sidebar).
		addDockedAdminMenu({ side: 'right', width: 160.4 });

		cy.window().then((win) => {
			const doc = win.document;
			const menu = doc.getElementById('adminmenuwrap').getBoundingClientRect();
			const content = doc.getElementById('wpcontent').getBoundingClientRect();
			const inset = measureDrawerInset(doc, win, 'rtl');

			expect(inset, 'inset follows the fractional content edge').to.be.closeTo(
				win.innerWidth - content.right,
				0.001
			);
			expect(inset, 'sidebar edge lands on the native menu edge').to.be.closeTo(
				win.innerWidth - menu.left,
				0.01
			);
			expect(Number.isInteger(inset), 'inset is not rounded to whole pixels').to.be
				.false;
		});
	});
});
