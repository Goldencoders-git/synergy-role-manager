import { useEffect, useState } from 'react';

// ---------------------------------------------------------------------
// WordPress admin chrome measurement
// ---------------------------------------------------------------------
// The plugin renders inside WordPress' own admin page, so the shared shell
// has to deal with two things it does not own:
//
//  1. #wpadminbar - fixed at the top on desktop, but switched to
//     position:absolute on narrow screens, where it scrolls away with the
//     document. A hard-coded "admin bar is 32px tall" offset then leaves a
//     dead band under the top edge long after the bar has left the viewport,
//     and a hard-coded 0 breaks the opposite case.
//  2. #wpcontent - WordPress insets the admin content with a direction-aware
//     padding whose width differs between desktop (20px) and small screens
//     (10px) and between RTL/LTR builds. Hard-coding one of those numbers
//     produces an off-by-N gap on every other configuration.
//
// Both are measured from the live DOM and published as CSS custom properties
// on the plugin root, so the stylesheet never has to guess.

export const ADMIN_BAR_ID = 'wpadminbar';
export const ADMIN_MENU_ID = 'adminmenuwrap';
// The plugin's own top bar. Its bottom edge is the boundary the mobile
// drawer has to open below: the drawer belongs to the plugin application,
// not to the WordPress admin bar above it.
export const APP_BAR_ID = 'arm-appbar';
export const ADMIN_BAR_OFFSET_VAR = '--arm-adminbar-offset';
export const APP_BAR_BOTTOM_VAR = '--arm-appbar-bottom';
export const CONTENT_INSET_LEFT_VAR = '--arm-wp-inset-left';
export const CONTENT_INSET_RIGHT_VAR = '--arm-wp-inset-right';
export const SHELL_CLEARANCE_LEFT_VAR = '--arm-shell-clearance-left';
export const SHELL_CLEARANCE_RIGHT_VAR = '--arm-shell-clearance-right';
export const DRAWER_INSET_VAR = '--arm-drawer-inset';
// Zero-height, invisible sibling of the sidebar. Its whole purpose is to
// answer one question from the browser itself: which edges do `left:` and
// `right:` resolve against here? See measureFixedEdges().
export const FIXED_PROBE_ID = 'arm-fixed-probe';

/**
 * Height, in CSS pixels, that the WordPress admin bar currently occupies at
 * the top of the viewport. Returns 0 when the bar is absent, hidden, or has
 * scrolled out of view (the position:absolute variant on small screens).
 */
export function measureAdminBarOffset(doc = document, win = window) {
	const bar = doc.getElementById(ADMIN_BAR_ID);
	if (!bar) {
		return 0;
	}

	const style = win.getComputedStyle(bar);
	if (style.display === 'none' || style.visibility === 'hidden') {
		return 0;
	}

	const rect = bar.getBoundingClientRect();
	if (!rect.height) {
		return 0;
	}

	// Fixed (and sticky) bars are always pinned to the top edge while shown.
	if (style.position === 'fixed' || style.position === 'sticky') {
		return Math.round(rect.height);
	}

	// Absolutely positioned bar: it scrolls with the page, so only the part
	// still on screen may be reserved.
	const onScreen = Math.min(rect.bottom, rect.height);
	return onScreen > 0 ? Math.round(onScreen) : 0;
}

/**
 * Padding WordPress applies to the admin content wrapper.
 *
 * The values are PHYSICAL (left/right), not logical, on purpose: the admin
 * page has its own text direction (WordPress' locale, e.g. RTL for a Persian
 * install) while the plugin panel can be showing either language. Mapping
 * "inline-start" through two different directions flips the sides and leaves
 * the shell off by the inset on one edge. Physical measurements cancel the
 * physical padding, so the result is the same whichever language the panel
 * is in.
 */
export function measureContentInsets(doc = document, win = window) {
	const content =
		doc.getElementById('wpcontent') || doc.getElementById('wpbody-content');
	if (!content) {
		return { left: 0, right: 0 };
	}

	const style = win.getComputedStyle(content);
	const left = parseFloat(style.paddingLeft || '0') || 0;
	const right = parseFloat(style.paddingRight || '0') || 0;

	return { left, right };
}

/**
 * The native WordPress admin menu, measured physically.
 *
 * WordPress decides which side that menu is on from the ADMINISTRATOR's
 * locale (its RTL stylesheet mirrors #wpcontent's margin), so the plugin must
 * never assume "menu on the right" or "menu on the left" from its own
 * translation language. This reads the live geometry instead.
 *
 * Returns null when the menu does not occupy layout space: narrow screens
 * take it off-canvas (zero-sized wrapper), and it can be toggled open as an
 * overlay without ever reserving room in the content flow.
 */
export function measureAdminMenu(doc = document, win = window) {
	const menu = doc.getElementById(ADMIN_MENU_ID);
	if (!menu) {
		return null;
	}

	const style = win.getComputedStyle(menu);
	if (style.display === 'none' || style.visibility === 'hidden') {
		return null;
	}

	// Overlay configurations (the small-screen slide-out menu) float above
	// the content by design; only a docked menu reserves space beside it.
	if (style.position === 'fixed' || style.position === 'absolute') {
		return null;
	}

	const rect = menu.getBoundingClientRect();
	if (rect.width < 1 || rect.height < 1) {
		return null;
	}

	const viewportWidth = doc.documentElement.clientWidth || win.innerWidth;

	return {
		left: rect.left,
		right: rect.right,
		width: rect.width,
		// The physical side the docked menu occupies. Derived from where it
		// actually is, not from the document direction.
		side: rect.left + rect.width / 2 <= viewportWidth / 2 ? 'left' : 'right',
	};
}

/**
 * Extra PHYSICAL margin the shell needs, beyond cancelling #wpcontent's
 * padding, so it never runs under a docked native admin menu.
 *
 * Usually 0: WordPress already insets #wpcontent away from its menu. It is
 * non-zero when the admin page's own stylesheet and the shell disagree about
 * the side (for example a stale RTL stylesheet against an LTR document), and
 * that is exactly the state that used to put the shell - and its fixed
 * sidebar - on top of the native menu.
 *
 * @returns {{left: number, right: number}} physical margins in CSS pixels.
 */
export function measureShellClearance(doc = document, win = window) {
	const content =
		doc.getElementById('wpcontent') || doc.getElementById('wpbody-content');
	const none = { left: 0, right: 0 };
	if (!content) {
		return none;
	}

	const menu = measureAdminMenu(doc, win);
	if (!menu) {
		return none;
	}

	// Measured from #wpcontent's border box (what the shell spans once its
	// padding cancellation is applied), never from the shell itself: reading
	// the shell would feed its own margin back into the next measurement.
	// Sub-pixel on purpose (see measureDrawerInset): rounding here would push
	// the shell off the fractional edge it is cancelling.
	const rect = content.getBoundingClientRect();
	if (menu.side === 'left') {
		return { left: Math.max(0, menu.right - rect.left), right: 0 };
	}
	return { left: 0, right: Math.max(0, rect.right - menu.left) };
}

/**
 * The bottom edge of the plugin's own top bar, in viewport pixels.
 *
 * The mobile drawer is anchored to the plugin application: its top edge is
 * this value, so it starts where the top bar ends instead of under the
 * native WordPress admin bar (which used to leave the drawer covering the
 * plugin's own toolbar). Measured from the live element because the bar is
 * sticky under a WordPress admin bar that is itself either fixed or absolute
 * (scrolling away on small screens) - a constant would be wrong in half of
 * those states.
 *
 * @returns {number} distance from the top of the viewport, 0 when the bar is
 *   absent or hidden.
 */
export function measureAppBarBottom(doc = document, win = window) {
	const bar = doc.getElementById(APP_BAR_ID);
	if (!bar) {
		return 0;
	}

	const style = win.getComputedStyle(bar);
	if (style.display === 'none' || style.visibility === 'hidden') {
		return 0;
	}

	const rect = bar.getBoundingClientRect();
	if (!(rect.height > 0) || !(rect.bottom > 0)) {
		return 0;
	}

	// Sub-pixel on purpose, like the drawer inset: the drawer's top edge has
	// to land on the bar's bottom edge at fractional zoom levels too.
	return Math.round(rect.bottom * 100) / 100;
}

/**
 * The physical edges that `position: fixed` offsets resolve against, read
 * from the live layout instead of assumed from `window.innerWidth` (F-RTL-6).
 *
 * A fixed box's `left`/`right` are resolved against its containing block's
 * padding box, and its `getBoundingClientRect()` is reported in that same
 * coordinate space. `window.innerWidth` is NOT that edge: it includes the
 * vertical scrollbar. On an RTL admin page Chrome paints that scrollbar on
 * the LEFT, so the fixed containing block ends `scrollbarWidth` short of
 * `innerWidth` while the layout boxes (`#wpcontent`, `#adminmenuwrap`) are
 * measured in a space whose right edge is `documentElement.clientWidth`.
 * Mixing the two put the sidebar exactly one scrollbar too far in, painted as
 * a gap between the native menu and the sidebar that changed size with browser
 * zoom (the scrollbar is a fixed device width, so its CSS width becomes
 * 15 / zoom: 15 px at 100 %, 16.43 px at 80 %, 22.4 px at 67 %).
 *
 * The probe is an empty `position: fixed; left: 0; right: 0` element rendered
 * next to the sidebar inside the same shell, so it shares the sidebar's
 * containing block (including any transformed ancestor) and reports the exact
 * edges the sidebar's `left:`/`right:` will resolve against - at every zoom
 * level, DPR, scrollbar style and writing direction, with no arithmetic about
 * scrollbars anywhere.
 *
 * @returns {{left: number, right: number}|null} fixed containing-block edges
 *   in the same coordinate space as every other getBoundingClientRect() here.
 */
export function measureFixedEdges(doc = document) {
	const probe = doc.getElementById(FIXED_PROBE_ID);
	if (!probe) {
		return null;
	}

	const rect = probe.getBoundingClientRect();
	// A probe that spans nothing cannot define an edge (it would also be a
	// zero-width containing block); fall back to the arithmetic path.
	if (!(rect.width > 0)) {
		return null;
	}

	return { left: rect.left, right: rect.right };
}

/**
 * The sidebar is pinned to the viewport (a sticky sidebar can only stay put
 * while its containing block is on screen, and WordPress' own footer and
 * #wpbody-content bottom padding sit below the plugin shell - which is what
 * made the sidebar lift by a few dozen pixels at the end of a page).
 *
 * A viewport-pinned element needs its inline-start distance from the edge of
 * the shell, measured in the panel's own writing direction: from the left in
 * LTR, from the right in RTL. Publishing it as one variable keeps the CSS
 * direction-agnostic.
 */
export function measureDrawerInset(doc = document, win = window, direction) {
	// The panel direction is passed in rather than read from the DOM: the
	// shell's dir attribute is applied in an effect, i.e. after this child's
	// effects run, so reading it here could lag one render behind.
	const rtl =
		direction === 'rtl' ||
		(!direction &&
			(win.getComputedStyle(doc.body).direction === 'rtl' ||
				doc.documentElement.getAttribute('dir') === 'rtl'));

	// The reference edges come from the probe whenever it is on the page (see
	// measureFixedEdges). `innerWidth` is only the fallback for callers that
	// measure without the shell mounted (unit tests, the pre-mount frame), and
	// it is the value that overshoots by the scrollbar width.
	const fixed = measureFixedEdges(doc);
	const referenceRight = fixed
		? fixed.right
		: win.innerWidth || doc.documentElement.clientWidth;
	const referenceLeft = fixed ? fixed.left : 0;

	const content =
		doc.getElementById('wpcontent') || doc.getElementById('wpbody-content');

	if (!content) {
		// No admin content box to measure against: fall back to the shell.
		const root = doc.getElementById('arm-root');
		if (!root) {
			return 0;
		}
		const rect = root.getBoundingClientRect();
		return (
			Math.round(
				Math.max(0, rtl ? referenceRight - rect.right : rect.left - referenceLeft) *
					100
			) / 100
		);
	}

	// Derived from the admin content box plus the clearance the shell will
	// apply, not from the shell's current rectangle: the paper is fixed, so
	// it must land on the same edge the shell will occupy on the very next
	// paint (one measurement, no feedback loop).
	const contentRect = content.getBoundingClientRect();
	const clearance = measureShellClearance(doc, win);
	const shellLeft = contentRect.left + clearance.left;
	const shellRight = contentRect.right - clearance.right;

  // SUB-PIXEL, deliberately not rounded (F-RTL-5): the sidebar is a
  // viewport-fixed box, so this number is the only thing keeping its
  // menu-facing edge on the native menu's edge. Rounding it to whole CSS
  // pixels leaves a hairline gap (or a hairline overlap) whenever the admin
  // layout edge is fractional - which it is at any browser zoom other than
  // 100%, under DPR scaling, and whenever WordPress' menu/footer leave a
  // fractional width. Two decimals are kept purely to avoid float noise.
  //
  // Measured against the probe's edges, not innerWidth (F-RTL-6): the
  // subtraction is only exact in the coordinate space the browser will use
  // for `right:`/`left:`.
  const inset = Math.max(
    0,
    rtl ? referenceRight - shellRight : shellLeft - referenceLeft
  );
  return Math.round(inset * 100) / 100;
}

/**
 * Writes the measured values onto the shell, skipping unchanged ones.
 *
 * Skipping matters: the shell's margins and the sidebar's inset are observed
 * (see useWpAdminChrome), so writing an identical value on every pass would
 * feed the observer that triggered the pass. Comparing first makes repeated
 * passes free and keeps the resize -> measure -> write cycle from oscillating.
 *
 * @returns {{drawerInset: number, appBarBottom: number}} the measured numbers,
 *   for the React-side consumers (the portaled mobile drawer) that cannot
 *   read the custom properties - those live on the plugin root, and MUI
 *   portals the drawer paper to <body>.
 */
function publishInsets(doc, direction) {
	const drawerInset = measureDrawerInset(doc, window, direction);
	const appBarBottom = measureAppBarBottom(doc, window);

	// Measured even when the plugin root is absent: the React consumers (the
	// portaled drawer) need the numbers, not the custom properties.
	const root = doc.getElementById('arm-root');
	if (root) {
		const { left, right } = measureContentInsets(doc);
		const clearance = measureShellClearance(doc);
		const values = [
			[CONTENT_INSET_LEFT_VAR, `${left}px`],
			[CONTENT_INSET_RIGHT_VAR, `${right}px`],
			[SHELL_CLEARANCE_LEFT_VAR, `${clearance.left}px`],
			[SHELL_CLEARANCE_RIGHT_VAR, `${clearance.right}px`],
			[DRAWER_INSET_VAR, `${drawerInset}px`],
			[APP_BAR_BOTTOM_VAR, `${appBarBottom}px`],
		];

		for (const [name, value] of values) {
			if (root.style.getPropertyValue(name) !== value) {
				root.style.setProperty(name, value);
			}
		}
	}

	return { drawerInset, appBarBottom };
}

/**
 * Publishes the admin chrome geometry the shell and the portaled mobile
 * drawer need, and returns it for React. Re-measures on mount, on scroll (the
 * absolute-positioned admin bar and the sticky app bar move with it), on
 * resize, on browser zoom, and whenever the observed admin boxes change size.
 *
 * @returns {{offset: number, drawerInset: number, appBarBottom: number}}
 *   offset - height the native admin bar occupies at the top of the viewport;
 *   drawerInset - distance from the shell's inline-start edge to the fixed
 *   containing block's same edge; appBarBottom - bottom edge of the plugin's
 *   own top bar, in viewport pixels.
 */
/**
 * @param {'ltr'|'rtl'} [direction] Panel direction. Switching language flips
 *   the sidebar to the other edge, so the measured inset has to be taken
 *   again even though nothing was resized.
 */
export default function useWpAdminChrome(direction) {
	const [chrome, setChrome] = useState(() => ({
		offset: typeof window === 'undefined' ? 0 : measureAdminBarOffset(),
		// Read from the DOM only once the shell (and its probe) is mounted.
		drawerInset: 0,
		appBarBottom: 0,
	}));

	useEffect(() => {
		if (typeof window === 'undefined') {
			return undefined;
		}

		const doc = document;
		let frame = 0;
		const settleTimers = [];

		const apply = () => {
			frame = 0;
			const { drawerInset, appBarBottom } = publishInsets(doc, direction);
			const offset = measureAdminBarOffset(doc, window);
			setChrome((previous) =>
				previous.offset === offset &&
				previous.drawerInset === drawerInset &&
				previous.appBarBottom === appBarBottom
					? previous
					: { offset, drawerInset, appBarBottom }
			);
		};

		const schedule = () => {
			if (!frame) {
				frame = window.requestAnimationFrame(apply);
			}
		};

		// WordPress switches its own admin chrome (menu collapsed, admin bar
		// absolute, 10px instead of 20px content padding) purely through media
		// queries, and its own JS rewrites the menu widths afterwards. Those
		// land after the resize event and after the first paint, so a single
		// measurement taken then is a measurement of the *old* layout - which
		// is how the sidebar kept a pre-fold inset (140 px off the menu) after
		// a zoom step crossed WordPress' auto-fold breakpoint and never
		// corrected itself until the next scroll. Re-measuring a few times over
		// the settling window (and again whenever the admin boxes actually
		// change size, see the ResizeObserver below) converges on the final
		// layout instead of trusting one reading.
		const SETTLE_DELAYS = [120, 400];
		const scheduleSettled = () => {
			schedule();
			settleTimers.forEach((timer) => window.clearTimeout(timer));
			settleTimers.length = 0;
			SETTLE_DELAYS.forEach((delay) => {
				settleTimers.push(window.setTimeout(apply, delay));
			});
		};

		apply();
		// The shell's own width settles one frame after the first paint
		// (drawer width, scrollbar, fonts), so measure again then: the
		// sidebar's viewport inset is derived from it. The settle chain covers
		// WordPress' own responsive script, which can rewrite the admin menu
		// and content margins after the page has loaded.
		window.requestAnimationFrame(() => window.requestAnimationFrame(apply));
		scheduleSettled();

		window.addEventListener('scroll', schedule, { passive: true });
		window.addEventListener('resize', scheduleSettled);
		window.addEventListener('load', scheduleSettled);

		let observer = null;
		const observed = [
			doc.getElementById(ADMIN_BAR_ID),
			doc.getElementById('arm-root'),
			// The boxes whose size IS the sidebar's target geometry: the admin
			// content wrapper (folds to a 36px margin under WordPress'
			// auto-fold, and changes padding between breakpoints) and the native
			// menu (160px -> 36px -> off-canvas overlay). Observing them means a
			// WordPress-driven layout change re-measures even when no resize
			// event fires at all.
			doc.getElementById('wpcontent'),
			doc.getElementById('wpbody-content'),
			doc.getElementById(ADMIN_MENU_ID),
			doc.documentElement,
		].filter(Boolean);

		// Sync the viewport-fixed sidebar's inset without waiting for a paint:
		// a modal's scroll lock changes the fixed containing block width in a
		// layout effect, without firing a window resize. Publishing the inset
		// here (ResizeObserver callbacks run after layout, before paint) keeps
		// the sidebar on the same edge in that frame instead of painting once
		// with the stale offset. The deferred pass below still publishes every
		// other measured value and settles WordPress' own late layout changes.
		const syncDrawerInset = () => {
			const root = doc.getElementById('arm-root');
			if (!root) {
				return;
			}
			const value = `${measureDrawerInset(doc, window, direction)}px`;
			if (root.style.getPropertyValue(DRAWER_INSET_VAR) !== value) {
				root.style.setProperty(DRAWER_INSET_VAR, value);
			}
		};

		if (typeof ResizeObserver === 'function') {
			observer = new ResizeObserver(() => {
				syncDrawerInset();
				scheduleSettled();
			});
			observed.forEach((element) => observer.observe(element));
		}

		// MUI's modal scroll lock mutates <body>'s inline style (padding-right
		// and overflow) in a layout effect, which changes the layout viewport
		// width and therefore the sidebar's inset. ResizeObserver runs after
		// layout, but Firefox can still deliver a requestAnimationFrame callback
		// against the old inset before the observer callback paints; observing
		// the attribute mutation directly lets us publish the new inset in the
		// microtask right after the mutation, before the next frame is sampled
		// or painted. The observer stays scoped to the admin chrome roots and
		// never observes #arm-root, so writing --arm-drawer-inset cannot feed
		// back into it.
		let chromeObserver = null;
		if (typeof MutationObserver === 'function') {
			chromeObserver = new MutationObserver(() => {
				syncDrawerInset();
				scheduleSettled();
			});
			const chromeTargets = [doc.body, doc.documentElement].filter(Boolean);
			chromeTargets.forEach((element) => {
				chromeObserver.observe(element, {
					attributes: true,
					attributeFilter: ['style', 'class'],
				});
			});
		}

		// Browser zoom can change the CSS geometry without a window resize in
		// some embedders; the visual viewport's own event covers that case, and
		// the device-pixel-ratio watch covers a zoom step that leaves the CSS
		// size untouched (e.g. only the DPR changes).
		const viewport = window.visualViewport;
		if (viewport) {
			viewport.addEventListener('resize', scheduleSettled);
		}

		let resolutionQuery = null;
		const watchResolution = () => {
			if (typeof window.matchMedia !== 'function') {
				return;
			}
			if (resolutionQuery) {
				resolutionQuery.removeEventListener('change', onResolutionChange);
			}
			resolutionQuery = window.matchMedia(
				`(resolution: ${window.devicePixelRatio || 1}dppx)`
			);
			resolutionQuery.addEventListener('change', onResolutionChange);
		};
		function onResolutionChange() {
			scheduleSettled();
			watchResolution();
		}
		watchResolution();

		return () => {
			if (frame) {
				window.cancelAnimationFrame(frame);
			}
			settleTimers.forEach((timer) => window.clearTimeout(timer));
			window.removeEventListener('scroll', schedule);
			window.removeEventListener('resize', scheduleSettled);
			window.removeEventListener('load', scheduleSettled);
			if (viewport) {
				viewport.removeEventListener('resize', scheduleSettled);
			}
			if (resolutionQuery) {
				resolutionQuery.removeEventListener('change', onResolutionChange);
			}
			if (observer) {
				observer.disconnect();
			}
			if (chromeObserver) {
				chromeObserver.disconnect();
			}
		};
	}, [direction]);

	return chrome;
}
