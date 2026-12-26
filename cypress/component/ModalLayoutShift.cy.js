import React from 'react';
import App from '../../assets/src/App';
import i18n from '../../assets/src/i18n';

/**
 * F-22 regression: opening and closing a plugin modal must not move the
 * fixed sidebar.
 *
 * MUI's ModalManager locks background scrolling by setting
 * `body.style.overflow = 'hidden'` and compensating with `padding-right`.
 * On a classic-scrollbar desktop, that widens the layout viewport by the
 * scrollbar width (documentElement.clientWidth changes without a window
 * resize). The shell's ResizeObserver must publish the recalculated
 * `--arm-drawer-inset` in the SAME ResizeObserver delivery, before paint;
 * deferring it to a requestAnimationFrame painted one frame with the stale
 * inset (the sidebar jumped 15px on open and -15px on close).
 */

const API = '/wp-json/synergy-role-manager/v1';
const ROLE_ROWS = [
	{
		role_key: 'administrator',
		display_name: 'Administrator',
		capability_count: 4,
		user_count: 1,
	},
	{
		role_key: 'editor',
		display_name: 'Editor',
		capability_count: 2,
		user_count: 1,
	},
];

const HARNESS_CSS = `
.arm-root-container {
	--arm-wp-inset-left: 0px;
	--arm-wp-inset-right: 0px;
	--arm-shell-clearance-left: 0px;
	--arm-shell-clearance-right: 0px;
	margin-left: calc(var(--arm-shell-clearance-left) - var(--arm-wp-inset-left));
	margin-right: calc(var(--arm-shell-clearance-right) - var(--arm-wp-inset-right));
}
.arm-root-container * { box-sizing: border-box; }
/*
 * Electron 138 (Cypress' bundled browser) still lays an RTL root's classic
 * scrollbar out on the LEFT; the target admin page (Chromium 159) paints it
 * on the RIGHT like an LTR root. To reproduce the live layout in either
 * browser the harness keeps the root's computed direction LTR (so the
 * scrollbar is on the right) and puts RTL on the page content instead.
 * MUI's permanent drawer paper carries a physical left:0 for its default
 * anchor; on a real RTL root the over-constrained box resolves against the
 * right inset, so release left in the RTL harness to keep the same result.
 */
#arm-root[dir="rtl"] .MuiDrawer-docked .MuiDrawer-paper { left: auto !important; }
`;

function Harness({ direction }) {
	const side = direction === 'rtl' ? 'right' : 'left';

	return (
		<>
			<div
				id="wpadminbar"
				style={{ position: 'fixed', top: 0, left: 0, width: '100%', height: 32 }}
			/>
			<div
				id="adminmenuwrap"
				style={{
					position: 'relative',
					float: side,
					width: 160,
					height: 400,
					marginTop: 32,
				}}
			/>
			<div
				id="wpcontent"
				style={{
					marginTop: 32,
					// Match the real WordPress RTL/LTR #wpcontent padding.
					padding: side === 'left' ? '0 0 0 20px' : '0 20px 0 0',
					[side === 'left' ? 'marginLeft' : 'marginRight']: 160,
					direction,
					height: 400,
				}}
			>
				<div id="arm-root" className="arm-root-container">
					<App />
				</div>
			</div>
			{/* Natural document scrollbar, like a real WordPress admin page. */}
			<div style={{ clear: 'both', height: 3000 }} />
		</>
	);
}

const seedWpConfig = (config) =>
	cy.window().then((win) => {
		win.ARM_CONFIG = config;
	});

function prepareHarness(direction) {
	cy.document().then((doc) => {
		doc.documentElement.setAttribute('dir', direction === 'rtl' ? 'ltr' : direction);
		// See HARNESS_CSS: root/body are LTR so the classic scrollbar sits on
		// the right as on the live page; #wpcontent and #arm-root carry RTL.
		doc.documentElement.style.direction = direction === 'rtl' ? 'ltr' : direction;
		doc.body.style.direction = direction === 'rtl' ? 'ltr' : direction;
		doc.body.style.margin = '0px';
		doc.getElementById('f22-harness-style')?.remove();
		const style = doc.createElement('style');
		style.id = 'f22-harness-style';
		style.textContent = HARNESS_CSS;
		doc.head.appendChild(style);
	});
}

const rect = (element) => {
	if (!element) return null;
	const box = element.getBoundingClientRect();
	return {
		x: +box.x.toFixed(2),
		y: +box.y.toFixed(2),
		w: +box.width.toFixed(2),
		h: +box.height.toFixed(2),
		right: +box.right.toFixed(2),
		bottom: +box.bottom.toFixed(2),
	};
};

const readShell = (win) => {
	const doc = win.document;
	const root = doc.getElementById('arm-root');
	return {
		viewport: {
			innerWidth: win.innerWidth,
			innerHeight: win.innerHeight,
			clientWidth: doc.documentElement.clientWidth,
		},
		drawer: rect(doc.querySelector('#arm-root .MuiDrawer-docked .MuiDrawer-paper')),
		main: rect(doc.querySelector('#arm-root main')),
		menu: rect(doc.getElementById('adminmenuwrap')),
		probe: rect(doc.getElementById('arm-fixed-probe')),
		inset: root ? root.style.getPropertyValue('--arm-drawer-inset') : null,
		body: {
			overflow: doc.body.style.overflow,
			paddingRight: doc.body.style.paddingRight,
			paddingLeft: doc.body.style.paddingLeft,
		},
		htmlStyle: {
			overflow: doc.documentElement.style.overflow,
			overflowX: doc.documentElement.style.overflowX,
			overflowY: doc.documentElement.style.overflowY,
		},
	};
};

const assertStableNow = (label) =>
	cy.window().then((win) => {
		assertStableShell(win, readShell(win), label);
	});

function assertStableShell(win, actual, label) {
	const baseline = win.__f22Baseline;
	expect(actual.drawer, `${label}: drawer exists`).to.exist;
	expect(actual.drawer.x, `${label}: drawer x`).to.be.closeTo(baseline.drawer.x, 1);
	expect(actual.drawer.right, `${label}: drawer right`).to.be.closeTo(
		baseline.drawer.right,
		1
	);
	expect(actual.drawer.w, `${label}: drawer width`).to.be.closeTo(baseline.drawer.w, 1);
	expect(actual.main.x, `${label}: main x`).to.be.closeTo(baseline.main.x, 1);
	expect(actual.main.right, `${label}: main right`).to.be.closeTo(baseline.main.right, 1);
	expect(actual.menu.x, `${label}: native menu x`).to.be.closeTo(baseline.menu.x, 1);
	expect(actual.probe.right, `${label}: probe right`).to.be.closeTo(
		baseline.probe.right,
		1
	);
	expect(actual.body.overflow, `${label}: body overflow restored`).to.eq('');
	expect(actual.body.paddingRight, `${label}: body padding-right restored`).to.eq('');
	expect(actual.body.paddingLeft, `${label}: body padding-left restored`).to.eq('');
	expect(actual.htmlStyle.overflow, `${label}: html overflow restored`).to.eq(
		baseline.htmlStyle.overflow
	);
	expect(actual.htmlStyle.overflowX, `${label}: html overflow-x restored`).to.eq(
		baseline.htmlStyle.overflowX
	);
	expect(actual.htmlStyle.overflowY, `${label}: html overflow-y restored`).to.eq(
		baseline.htmlStyle.overflowY
	);
	expect(actual.viewport.clientWidth, `${label}: layout viewport restored`).to.eq(
		baseline.viewport.clientWidth
	);
	expect(actual.inset, `${label}: drawer inset restored`).to.eq(baseline.inset);
}

/**
 * Installs a ResizeObserver AFTER the app's own observer (created on mount),
 * so its callback runs in the same ResizeObserver delivery but after the
 * shell's callback. Whatever it reads is the pre-paint state of that frame.
 */
function installLateObserver() {
	return cy.window().then((win) => {
		const doc = win.document;
		const root = doc.getElementById('arm-root');
		const state = { samples: [] };
		win.__f22Probe = state;
		const sample = (tag) => {
			const dialog = [...doc.querySelectorAll('[data-testid$="-dialog"]')].find(
				(el) => el.getBoundingClientRect().width > 1
			);
			const body = doc.body;
			const de = doc.documentElement;
			const drawer = doc.querySelector('#arm-root .MuiDrawer-docked .MuiDrawer-paper');
			const main = doc.querySelector('#arm-root main');
			const menu = doc.getElementById('adminmenuwrap');
			const probe = doc.getElementById('arm-fixed-probe');
			const row = {
				tag,
				t: +win.performance.now().toFixed(1),
				drawer: rect(drawer),
				main: rect(main),
				menu: rect(menu),
				probe: rect(probe),
				inset: root ? root.style.getPropertyValue('--arm-drawer-inset') : null,
				bodyOverflow: body.style.overflow,
				bodyPadR: body.style.paddingRight,
				bodyPadL: body.style.paddingLeft,
				clientW: de.clientWidth,
				dialog: Boolean(dialog),
			};
			state.samples.push(row);
			return row;
		};
		state.read = () => sample('manual');
		state.clear = () => {
			state.samples.length = 0;
		};
		const observer = new win.ResizeObserver(() => sample('ro-late'));
		observer.observe(doc.documentElement);
		observer.observe(root);
		observer.observe(doc.getElementById('wpcontent'));
		state.disconnect = () => observer.disconnect();
	});
}

function assertLateSamplesStable({ expectOpen = true, requireSamples = true } = {}) {
	cy.window().then((win) => {
		const baseline = win.__f22Baseline;
		const state = win.__f22Probe;
		expect(state, 'late observer installed').to.exist;
		const samples = state.samples;
		if (requireSamples) {
			expect(samples.length, 'ResizeObserver samples captured').to.be.greaterThan(0);
		}

		const shifted = samples.filter(
			(sample) =>
				!sample.drawer ||
				Math.abs(sample.drawer.x - baseline.drawer.x) > 1 ||
				Math.abs(sample.drawer.right - baseline.drawer.right) > 1 ||
				Math.abs(sample.main.right - baseline.main.right) > 1 ||
				Math.abs(sample.menu.x - baseline.menu.x) > 1
		);
		expect(
			shifted,
			`pre-paint geometry moved: ${JSON.stringify({ baseline: { drawer: baseline.drawer, mainRight: baseline.main.right, menuX: baseline.menu.x }, shifted: shifted.slice(0, 2) })}`
		).to.have.length(0);

		if (expectOpen) {
			const scrollbar =
				baseline.viewport.innerWidth - baseline.viewport.clientWidth;
			expect(scrollbar, 'classic scrollbar width').to.be.greaterThan(9);
			const openSamples = samples.filter((sample) => sample.bodyOverflow === 'hidden');
			expect(openSamples.length, 'open-state pre-paint samples').to.be.greaterThan(0);
			const openSample = openSamples[openSamples.length - 1];
			expect(openSample.clientW, 'open layout viewport widens').to.be.closeTo(
				baseline.viewport.clientWidth + scrollbar,
				1
			);
			expect(
				Number.parseFloat(openSample.inset),
				'open drawer inset updated in the same ResizeObserver delivery'
			).to.be.closeTo(Number.parseFloat(baseline.inset) + scrollbar, 0.5);
		}
	});
}

function waitForClosedDialog(testId) {
	cy.get('body').should(($body) => {
		expect($body[0].style.overflow, 'body overflow cleaned up').to.eq('');
		expect($body[0].style.paddingRight, 'body padding cleaned up').to.eq('');
	});
	cy.get(`[data-testid="${testId}"]`).should('not.exist');
	cy.wait(320);
}

function openDialog(testId, triggerSelector) {
	cy.get(triggerSelector).click();
	cy.get(`[data-testid="${testId}"]`).should('be.visible');
	cy.wait(180);
}

function assertOpenDialogState(testId) {
	cy.window().then((win) => {
		const baseline = win.__f22Baseline;
		const scrollbar = baseline.viewport.innerWidth - baseline.viewport.clientWidth;
		const state = readShell(win);
		expect(state.body.overflow, 'body scroll locked').to.eq('hidden');
		expect(state.body.paddingRight, 'scrollbar compensation applied').to.eq(
			`${scrollbar}px`
		);
		expect(state.drawer.x, 'drawer stays put while modal is open').to.be.closeTo(
			baseline.drawer.x,
			1
		);
		expect(state.drawer.right, 'drawer right stays put while modal is open').to.be.closeTo(
			baseline.drawer.right,
			1
		);
		expect(state.inset, 'drawer inset present').to.exist;
		expect(Number.parseFloat(state.inset), 'drawer inset while open').to.be.closeTo(
			Number.parseFloat(baseline.inset) +
				(win.document.getElementById('arm-root').getAttribute('dir') === 'rtl'
					? scrollbar
					: 0),
			0.5
		);
	});
	cy.get(`[data-testid="${testId}"]`).should(($dialog) => {
		const paper = $dialog.find('.MuiDialog-paper')[0] || $dialog[0];
		const box = paper.getBoundingClientRect();
		expect(box.width, 'dialog has width').to.be.greaterThan(100);
		expect(box.height, 'dialog has height').to.be.greaterThan(60);
		expect(box.left, 'dialog inside viewport left').to.be.at.least(-0.5);
		expect(box.right, 'dialog inside viewport right').to.be.at.most(
			window.innerWidth + 0.5
		);
		expect(box.top, 'dialog inside viewport top').to.be.at.least(-0.5);
		expect(box.bottom, 'dialog inside viewport bottom').to.be.at.most(
			window.innerHeight + 0.5
		);
	});
}

function runDialogCycle({ testId, triggerSelector, close }) {
	cy.window().then((win) => win.__f22Probe?.clear());
	openDialog(testId, triggerSelector);
	if (close === 'cancel') {
		cy.get(`[data-testid="${testId}"] button`)
			.not('[data-testid="submit-create-role"], [data-testid="confirm-delete-role"]')
			.first()
			.click();
	} else if (close === 'escape') {
		cy.get(`[data-testid="${testId}"]`).find('[role="dialog"]').type('{esc}');
	} else if (close === 'backdrop') {
		// The dialog container fills the viewport and sits above the backdrop;
		// a mousedown/click on the container outside the paper is what MUI
		// Dialog reports as reason "backdropClick".
		cy.get(`[data-testid="${testId}"] .MuiDialog-container`).then(($container) => {
			const container = $container[0];
			const paper = document.querySelector(
				`[data-testid="${testId}"] .MuiDialog-paper`
			);
			const box = paper.getBoundingClientRect();
			const cbox = container.getBoundingClientRect();
			let x = 12;
			let y = Math.max(12, Math.min(cbox.height - 12, 200));
			if (
				x + cbox.left >= box.left &&
				x + cbox.left <= box.right &&
				y + cbox.top >= box.top &&
				y + cbox.top <= box.bottom
			) {
				y = Math.min(cbox.height - 12, box.bottom - cbox.top + 24);
			}
			expect(cbox.width).to.be.greaterThan(0);
			cy.wrap($container).click(x, y, { force: true });
		});
	}

	waitForClosedDialog(testId);
}

describe('F-22 modal layout shift - sidebar geometry', () => {
	beforeEach(() => {
		cy.viewport(1440, 900);
		cy.intercept('GET', `**${API}/roles*`, {
			statusCode: 200,
			body: ROLE_ROWS,
		}).as('roles');
		cy.intercept('POST', `**${API}/roles`, {
			statusCode: 201,
			body: { role_key: 'qa_role', display_name: 'QA Role' },
		}).as('createRole');
	});

	afterEach(() => {
		cy.window().then((win) => {
			win.__f22Probe?.disconnect?.();
			delete win.__f22Probe;
			delete win.__f22Baseline;
			delete win.ARM_CONFIG;
		});
		cy.document().then((doc) => {
			doc.getElementById('f22-harness-style')?.remove();
			doc.body.style.margin = '';
			doc.body.style.overflow = '';
			doc.body.style.paddingRight = '';
			doc.body.style.paddingLeft = '';
			doc.documentElement.style.overflow = '';
			doc.documentElement.style.overflowX = '';
			doc.documentElement.style.overflowY = '';
			doc.documentElement.removeAttribute('dir');
			doc.documentElement.style.direction = '';
			doc.body.style.direction = '';
		});
		i18n.changeLanguage('fa');
	});

	it('publishes the drawer inset synchronously inside the app ResizeObserver delivery (RTL and LTR)', () => {
		['rtl', 'ltr'].forEach((direction) => {
			prepareHarness(direction);
			seedWpConfig(
				direction === 'rtl'
					? { locale: 'fa_IR', isRtl: '1' }
					: { locale: 'en_US', isRtl: '' }
			);
			cy.window().then((win) => {
				win.location.hash = '#/roles';
			});
			cy.mount(<Harness direction={direction} />);
			cy.get('[data-testid="add-role-button"]').should('be.visible');
			cy.window().then(
				(win) =>
					new Promise((resolve, reject) => {
						const doc = win.document;
						const root = doc.getElementById('arm-root');
						const content = doc.getElementById('wpcontent');
						const baselineInset = Number.parseFloat(
							root.style.getPropertyValue('--arm-drawer-inset')
						);
						expect(baselineInset, `${direction} baseline inset`).to.be.closeTo(
							160,
							1
						);
						win.__f22Probe?.disconnect?.();
						let resolved = false;
						let lateSample = null;
						const late = new win.ResizeObserver(() => {
							const drawerEl = doc.querySelector(
								'#arm-root .MuiDrawer-docked .MuiDrawer-paper'
							);
							const ds = win.getComputedStyle(drawerEl);
							lateSample = {
								inset: root.style.getPropertyValue('--arm-drawer-inset'),
								drawer: rect(drawerEl),
								probe: rect(doc.getElementById('arm-fixed-probe')),
								clientW: doc.documentElement.clientWidth,
								innerW: win.innerWidth,
								dir: root.getAttribute('dir'),
								computed: {
									right: ds.right,
									left: ds.left,
									insetInlineStart: ds.insetInlineStart,
								},
							};
							if (!resolved) {
								resolved = true;
								win.setTimeout(() => resolve(lateSample), 80);
							}
						});
						late.observe(content);
						late.observe(doc.documentElement);
						if (direction === 'rtl') {
							content.style.marginRight = '175px';
						} else {
							content.style.marginLeft = '175px';
						}
						win.setTimeout(() => {
							if (!resolved) {
								resolved = true;
								late.disconnect();
								reject(new Error(`${direction} ResizeObserver did not fire`));
							}
						}, 2500);
						win.__f22Late = { late, get: () => lateSample };
					}).then((sample) => {
						expect(
							Number.parseFloat(sample.inset),
							`${direction} inset updated before paint: ${JSON.stringify(sample)}`
						).to.be.closeTo(175, 0.5);
						if (direction === 'rtl') {
							expect(
								sample.drawer.right,
								`rtl drawer right: ${JSON.stringify(sample)}`
							).to.be.closeTo(sample.probe.right - 175, 1);
						} else {
							expect(
								sample.drawer.x,
								`ltr drawer left: ${JSON.stringify(sample)}`
							).to.be.closeTo(sample.probe.x + 175, 1);
						}
					})
			);
			cy.window().then((win) => {
				win.__f22Late?.late?.disconnect?.();
				delete win.__f22Late;
				// Restore the harness for the next direction.
				const content = win.document.getElementById('wpcontent');
				content.style.marginRight = '';
				content.style.marginLeft = '';
			});
			cy.mount(<div />);
		});
	});

	it('keeps the Persian RTL Roles page stable through New Role -> Cancel, repeated dismissals, delete confirm and successful create close', () => {
		prepareHarness('rtl');
		seedWpConfig({ locale: 'fa_IR', isRtl: '1' });
		cy.window().then((win) => {
			win.location.hash = '#/roles';
		});
		cy.mount(<Harness direction="rtl" />);
		cy.get('[data-testid="add-role-button"]').should('be.visible');
		cy.get('[data-testid="role-row-editor"]').should('be.visible');
		cy.wait(500);

		cy.window().then((win) => {
			const baseline = readShell(win);
			expect(baseline.drawer, 'baseline drawer').to.exist;
			expect(baseline.drawer.w, 'drawer width').to.be.closeTo(250, 1);
			expect(baseline.drawer.right, 'drawer flush with shell edge').to.be.closeTo(
				baseline.probe.right - 160,
				1
			);
			const scrollbar =
				baseline.viewport.innerWidth - baseline.viewport.clientWidth;
			expect(scrollbar, 'classic scrollbar present').to.be.greaterThan(9);
			expect(Number.parseFloat(baseline.inset), 'baseline inset').to.be.closeTo(
				160,
				1
			);
			expect(baseline.body.overflow).to.eq('');
			expect(baseline.body.paddingRight).to.eq('');
			win.__f22Baseline = baseline;
		});

		installLateObserver();

		// 1. The exact reported repro: New Role -> Cancel.
		runDialogCycle({
			testId: 'create-role-dialog',
			triggerSelector: '[data-testid="add-role-button"]',
			close: 'cancel',
		});
		assertLateSamplesStable();
		assertStableNow('after cancel');

		// 2. While open, the dialog itself is on screen and scroll lock is active.
		cy.window().then((win) => win.__f22Probe.clear());
		openDialog('create-role-dialog', '[data-testid="add-role-button"]');
		assertOpenDialogState('create-role-dialog');
		assertLateSamplesStable();
		// Dismiss via Escape, then verify the closed state again.
		cy.get('[data-testid="create-role-dialog"]').find('[role="dialog"]').type('{esc}');
		waitForClosedDialog('create-role-dialog');
		assertStableNow('after escape close');
		assertLateSamplesStable();

		// 3. Repeated cycles: backdrop click then Cancel again, no cumulative shift.
		runDialogCycle({
			testId: 'create-role-dialog',
			triggerSelector: '[data-testid="add-role-button"]',
			close: 'backdrop',
		});
		assertStableNow('after backdrop close');
		assertLateSamplesStable();

		runDialogCycle({
			testId: 'create-role-dialog',
			triggerSelector: '[data-testid="add-role-button"]',
			close: 'cancel',
		});
		assertStableNow('after second cancel');
		assertLateSamplesStable();

		// 4. A sibling dialog (delete confirm) shares the same contract.
		cy.window().then((win) => win.__f22Probe.clear());
		runDialogCycle({
			testId: 'delete-role-dialog',
			triggerSelector: '[data-testid="delete-role-button"]',
			close: 'cancel',
		});
		assertStableNow('after delete-confirm cancel');
		assertLateSamplesStable();

		// 5. Successful action close: creating a role closes the dialog through
		//    the state handler; asserted with a mocked response (no live write).
		cy.window().then((win) => win.__f22Probe.clear());
		openDialog('create-role-dialog', '[data-testid="add-role-button"]');
		cy.get('[data-testid="role-key-input"]').type('qa_role');
		cy.get('[data-testid="display-name-input"]').type('QA Role');
		cy.get('[data-testid="submit-create-role"]').click();
		cy.wait('@createRole');
		waitForClosedDialog('create-role-dialog');
		assertStableNow('after successful create close');
		assertLateSamplesStable();
		cy.get('body').should(($body) => {
			expect($body[0].style.overflow).to.eq('');
			expect($body[0].style.paddingRight).to.eq('');
			expect($body[0].style.paddingLeft).to.eq('');
		});
	});

	it('keeps the English LTR Roles page stable through open/close and repeated cycles', () => {
		prepareHarness('ltr');
		seedWpConfig({ locale: 'en_US', isRtl: '' });
		cy.window().then((win) => {
			win.location.hash = '#/roles';
		});
		cy.mount(<Harness direction="ltr" />);
		cy.contains('Roles').should('exist');
		cy.get('[data-testid="add-role-button"]').should('be.visible');
		cy.get('[data-testid="role-row-editor"]').should('be.visible');
		cy.wait(500);

		cy.window().then((win) => {
			const baseline = readShell(win);
			expect(baseline.drawer, 'LTR baseline drawer').to.exist;
			expect(baseline.drawer.w, 'drawer width').to.be.closeTo(250, 1);
			expect(
				baseline.viewport.innerWidth - baseline.viewport.clientWidth,
				'classic scrollbar present'
			).to.be.greaterThan(9);
			expect(Number.parseFloat(baseline.inset), 'LTR baseline inset').to.be.closeTo(
				160,
				1
			);
			win.__f22Baseline = baseline;
		});

		installLateObserver();

		runDialogCycle({
			testId: 'create-role-dialog',
			triggerSelector: '[data-testid="add-role-button"]',
			close: 'cancel',
		});
		assertStableNow('LTR after cancel');
		assertLateSamplesStable({ expectOpen: false, requireSamples: false });

		cy.window().then((win) => win.__f22Probe.clear());
		openDialog('create-role-dialog', '[data-testid="add-role-button"]');
		// LTR: the drawer is on the left, unaffected by the right scrollbar,
		// but scroll lock still compensates body padding and must not move it.
		assertOpenDialogState('create-role-dialog');
		cy.get('[data-testid="create-role-dialog"]').find('[role="dialog"]').type('{esc}');
		waitForClosedDialog('create-role-dialog');
		assertStableNow('LTR after escape');
		assertLateSamplesStable({ expectOpen: false, requireSamples: false });

		runDialogCycle({
			testId: 'create-role-dialog',
			triggerSelector: '[data-testid="add-role-button"]',
			close: 'backdrop',
		});
		assertStableNow('LTR after backdrop');
	});
});
