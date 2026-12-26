/**
 * F-22-R2 permanent E2E regression: opening and cancelling the "Create role"
 * modal must never move the fixed plugin sidebar, in the REAL WordPress admin
 * with the installed dist bundle.
 *
 * Scenario (Persian RTL, which is the install default):
 *   Roles page -> Create new role -> Cancel -> settled geometry
 *   repeated after a full page reload, with frame-level sampling around the
 *   separate opening and closing phases.
 *
 * English LTR comparison is done WITHOUT writing WordPress user meta (the R2
 * boundary forbids persistent DB changes): cy.intercept rewrites only the
 * in-memory admin HTML response for that test (locale, dir, rtl body class
 * and WP core RTL stylesheet links). The server, database and installed asset
 * files are untouched; the same real plugin bundle and REST API are used.
 *
 * Measurements are sampled every animation frame (plus a late ResizeObserver
 * and a body/HTML attribute MutationObserver). The invariant is that the
 * fixed sidebar must stay flush with the native WordPress admin shell
 * (sidebar/menu/main/container relative geometry) and at the edge published
 * by --arm-drawer-inset, within 1 CSS px, in every open/close phase. Absolute
 * displacement is also checked whenever the native admin shell itself does
 * not move. On Chromium RTL documents with a classic left-side scrollbar,
 * MUI's scroll-lock padding shifts the whole native admin layout left by the
 * scrollbar width while the modal is open and restores it on close; the
 * sidebar must track that native shift exactly (and the shift may not exceed
 * the scrollbar width), never drift relative to the shell. The original
 * Firefox defect moved the sidebar 17px during scroll-lock compensation and
 * then permanently to x=0 after close, so it fails these assertions.
 */
describe('F-22-R2 modal sidebar layout shift', () => {
	const VIEWPORT = { width: 1440, height: 900 };
	const TOLERANCE = 1;

	const round = (value) =>
		typeof value === 'number' && Number.isFinite(value)
			? Math.round(value * 100) / 100
			: value;

	const rect = (element) => {
		if (!element) return null;
		const box = element.getBoundingClientRect();
		return {
			x: round(box.x),
			y: round(box.y),
			left: round(box.left),
			right: round(box.right),
			top: round(box.top),
			bottom: round(box.bottom),
			width: round(box.width),
			height: round(box.height),
		};
	};

	const stripForeignDiagnostics = () =>
		cy.window().then((win) => {
			const doc = win.document;
			const wrap = doc.getElementById('wpwrap');
			doc.querySelectorAll('table.xdebug-error, .xdebug-error').forEach((node) => {
				const holder = node.closest('font') || node;
				if (!wrap || !wrap.contains(holder)) holder.remove();
			});
			doc.querySelectorAll('body > br').forEach((node) => {
				if (!wrap || !wrap.contains(node)) node.remove();
			});
		});

	/**
	 * In-memory English/LTR transform of the real admin page response.
	 * No file or database value is changed.
	 */
	const toEnglishLtrHtml = (html) => {
		let output = String(html);

		output = output.replace(/<html([^>]*)>/i, (match, attrs) => {
			let next = attrs
				.replace(/\sdir="rtl"/i, '')
				.replace(/\slang="fa-IR"/i, '')
				.replace(/\bclass="([^"]*)"/i, (m, value) => {
					const tokens = value.split(/\s+/).filter((token) => token && token !== 'rtl');
					return `class="${tokens.join(' ')}"`;
				});
			next += ' dir="ltr" lang="en-US"';
			return `<html${next}>`;
		});

		output = output.replace(/<body([^>]*)>/i, (match, attrs) => {
			const next = attrs.replace(/\bclass="([^"]*)"/i, (m, value) => {
				const tokens = value
					.split(/\s+/)
					.filter((token) => token && token !== 'rtl' && token !== 'locale-fa-ir');
				tokens.push('locale-en-us');
				return `class="${tokens.join(' ')}"`;
			});
			return `<body${next}>`;
		});

		output = output.replace(
			/"locale":"fa_IR","isRtl":"1"/g,
			'"locale":"en_US","isRtl":"0"'
		);
		output = output.replace(/"locale":"fa_IR"/g, '"locale":"en_US"');
		output = output.replace(/"isRtl":"1"/g, '"isRtl":"0"');

		// Only WP core's own RTL stylesheets get their LTR counterparts. Plugin
		// and theme assets are left exactly as WordPress emitted them.
		output = output.replace(
			/http:\/\/projects\.test\/(wp-admin|wp-includes)\/([^"']*?)-rtl(\.min)?\.css/gi,
			(match, root, path, min) =>
				`http://projects.test/${root}/${path}${min || ''}.css`
		);

		return output;
	};

	const installRecorder = (win) => {
		const doc = win.document;
		const state = {
			start: win.performance.now(),
			phase: 'before-open',
			active: true,
			rafCount: 0,
			samples: [],
		};

		const read = (tag) => {
			const drawer = doc.querySelector('#arm-root .MuiDrawer-docked .MuiDrawer-paper');
			const main = doc.querySelector('#arm-root main');
			const menu = doc.getElementById('adminmenuwrap');
			const container = doc.getElementById('wpcontent');
			const probe = doc.getElementById('arm-fixed-probe');
			const root = doc.getElementById('arm-root');
			const body = doc.body;
			const de = doc.documentElement;
			const drawerStyle = drawer ? win.getComputedStyle(drawer) : null;
			const rootStyle = root ? win.getComputedStyle(root) : null;
			const containerStyle = container ? win.getComputedStyle(container) : null;
			const bodyStyle = body ? win.getComputedStyle(body) : null;
			const dialog = doc.querySelector('[data-testid="create-role-dialog"]');
			const dialogStyle = dialog ? win.getComputedStyle(dialog) : null;

			return {
				tag,
				phase: state.phase,
				t: round(win.performance.now() - state.start),
				raf: state.rafCount,
				rootDir: root ? root.getAttribute('dir') : null,
				sidebar: drawer
					? {
							...rect(drawer),
							position: drawerStyle.position,
							leftCss: drawerStyle.left,
							rightCss: drawerStyle.right,
							insetInlineStart: drawerStyle.insetInlineStart,
							transform: drawerStyle.transform,
							className: drawer.className,
					  }
					: null,
				main: rect(main),
				menu: rect(menu),
				container: rect(container),
				probe: rect(probe),
				root: rect(root),
				rootOverflow: root
					? { x: rootStyle.overflowX, y: rootStyle.overflowY }
					: null,
				containerOverflow: containerStyle
					? { x: containerStyle.overflowX, y: containerStyle.overflowY }
					: null,
				innerWidth: win.innerWidth,
				outerWidth: win.outerWidth,
				innerHeight: win.innerHeight,
				outerHeight: win.outerHeight,
				clientWidth: de.clientWidth,
				clientHeight: de.clientHeight,
				bodyClientWidth: body.clientWidth,
				body: {
					inline: body.getAttribute('style') || '',
					paddingLeft: body.style.paddingLeft,
					paddingRight: body.style.paddingRight,
					overflow: body.style.overflow,
					computedPaddingRight: bodyStyle.paddingRight,
					computedOverflow: bodyStyle.overflow,
				},
				inset: root ? root.style.getPropertyValue('--arm-drawer-inset') : null,
				dialog: dialog
					? {
							present: true,
							visibility: dialogStyle.visibility,
							opacity: dialogStyle.opacity,
							rect: rect(dialog),
					  }
					: { present: false },
			};
		};

		const observer = new win.MutationObserver(() => {
			if (state.active) state.samples.push(read('mo'));
		});
		observer.observe(doc.body, { attributes: true, attributeFilter: ['style', 'class'] });
		observer.observe(doc.documentElement, {
			attributes: true,
			attributeFilter: ['style', 'class', 'dir', 'lang'],
		});

		let resizeObserver = null;
		if (typeof win.ResizeObserver === 'function') {
			resizeObserver = new win.ResizeObserver(() => {
				if (state.active) state.samples.push(read('ro-late'));
			});
			[
				doc.documentElement,
				doc.body,
				doc.getElementById('arm-root'),
				doc.getElementById('arm-fixed-probe'),
				doc.getElementById('wpcontent'),
				doc.getElementById('adminmenuwrap'),
				doc.querySelector('#arm-root .MuiDrawer-docked .MuiDrawer-paper'),
			]
				.filter(Boolean)
				.forEach((element) => resizeObserver.observe(element));
		}

		const frame = () => {
			if (!state.active) return;
			state.rafCount += 1;
			state.samples.push(read('raf'));
			win.requestAnimationFrame(frame);
		};
		win.requestAnimationFrame(frame);
		state.samples.push(read('start'));

		win.__f22Recorder = {
			state,
			setPhase(phase) {
				state.phase = phase;
			},
			sample(tag) {
				const sample = read(tag);
				state.samples.push(sample);
				return sample;
			},
			stop() {
				state.active = false;
				observer.disconnect();
				if (resizeObserver) resizeObserver.disconnect();
				state.samples.push(read('stop'));
				return state;
			},
		};

		return state.samples[0];
	};

	const geometryDisplacement = (sample, baseline) => {
		if (!sample || !sample.sidebar || !baseline || !baseline.sidebar) {
			return Infinity;
		}
		const pairs = [
			['sidebar.x', sample.sidebar.x, baseline.sidebar.x],
			['sidebar.right', sample.sidebar.right, baseline.sidebar.right],
			['sidebar.width', sample.sidebar.width, baseline.sidebar.width],
			['main.x', sample.main.x, baseline.main.x],
			['main.right', sample.main.right, baseline.main.right],
			['menu.x', sample.menu.x, baseline.menu.x],
			['menu.right', sample.menu.right, baseline.menu.right],
			['container.x', sample.container.x, baseline.container.x],
			['container.right', sample.container.right, baseline.container.right],
		];
		return pairs.reduce(
			(best, [pair, actual, expected]) => {
				const delta =
					typeof actual !== 'number' || typeof expected !== 'number'
						? Infinity
						: Math.abs(actual - expected);
				return delta > best.max
					? { max: delta, pair, actual, expected }
					: best;
			},
			{ max: 0, pair: null, actual: null, expected: null }
		);
	};

	/**
	 * Edge relationships that define the sidebar's alignment with the native
	 * WordPress admin shell. They are direction-dependent and independent of
	 * a pure translation of the whole admin layout (for example the classic
	 * scrollbar compensation shift seen in Chromium RTL).
	 */
	const relativeGaps = (sample, direction) => {
		if (
			!sample ||
			!sample.sidebar ||
			!sample.menu ||
			!sample.container ||
			!sample.main
		) {
			return null;
		}
		if (direction === 'rtl') {
			return {
				'sidebar right to menu left': sample.sidebar.right - sample.menu.left,
				'sidebar left to main right': sample.sidebar.x - sample.main.right,
				'sidebar right to container right':
					sample.sidebar.right - sample.container.right,
				'container right to menu left': sample.container.right - sample.menu.left,
				'main left to container left': sample.main.x - sample.container.x,
				'main right to container right': sample.main.right - sample.container.right,
			};
		}
		return {
			'sidebar left to menu right': sample.sidebar.x - sample.menu.right,
			'sidebar right to main left': sample.sidebar.right - sample.main.x,
			'sidebar left to container left': sample.sidebar.x - sample.container.x,
			'container left to menu right': sample.container.x - sample.menu.right,
			'main left to container left': sample.main.x - sample.container.x,
			'main right to container right': sample.main.right - sample.container.right,
		};
	};

	const relativeDisplacement = (sample, baseline) => {
		const direction = baseline.rootDir || sample.rootDir;
		const current = relativeGaps(sample, direction);
		const expected = relativeGaps(baseline, direction);
		if (!current || !expected) {
			return {
				max: Infinity,
				pair: 'missing relative geometry',
				actual: null,
				expected: null,
			};
		}
		return Object.keys(expected).reduce(
			(best, pair) => {
				const delta = Math.abs(current[pair] - expected[pair]);
				return delta > best.max
					? { max: delta, pair, actual: current[pair], expected: expected[pair] }
					: best;
			},
			{ max: 0, pair: null, actual: null, expected: null }
		);
	};

	const insetMisalignment = (sample, direction) => {
		if (!sample || !sample.sidebar || !sample.probe || !sample.inset) {
			return Infinity;
		}
		const inset = Number.parseFloat(sample.inset);
		if (!Number.isFinite(inset)) {
			return Infinity;
		}
		return direction === 'rtl'
			? Math.abs(sample.sidebar.right - (sample.probe.right - inset))
			: Math.abs(sample.sidebar.x - (sample.probe.x + inset));
	};

	const summarizeRecorder = (state, baseline, label) => {
		const direction = baseline.rootDir;
		const allowedNativeShift = Math.max(
			0,
			baseline.innerWidth - baseline.clientWidth
		);
		const phases = {};
		const rafByPhase = {};
		state.samples.forEach((sample) => {
			const displacement = geometryDisplacement(sample, baseline);
			const relative = relativeDisplacement(sample, baseline);
			const insetDelta = insetMisalignment(sample, direction);
			const nativeShift =
				sample.menu && baseline.menu ? sample.menu.x - baseline.menu.x : null;
			const nativeStable =
				nativeShift !== null && Math.abs(nativeShift) <= TOLERANCE;
			const bucket = (phases[sample.phase] = phases[sample.phase] || {
				count: 0,
				rafFrames: 0,
				maxDisplacement: 0,
				worstTag: null,
				worstT: null,
				worstPair: null,
				worstActual: null,
				worstExpected: null,
				maxRelativeDisplacement: 0,
				relativeWorstTag: null,
				relativeWorstT: null,
				relativeWorstPair: null,
				maxInsetMisalignment: 0,
				insetWorstTag: null,
				insetWorstT: null,
				maxStableAbsoluteDisplacement: 0,
				maxShiftedAbsoluteDisplacement: 0,
				maxAbsNativeShift: 0,
				shiftedSamples: 0,
			});
			bucket.count += 1;
			if (sample.tag === 'raf') bucket.rafFrames += 1;
			if (displacement.max > bucket.maxDisplacement) {
				bucket.maxDisplacement = displacement.max;
				bucket.worstTag = sample.tag;
				bucket.worstT = sample.t;
				bucket.worstPair = displacement.pair;
				bucket.worstActual = displacement.actual;
				bucket.worstExpected = displacement.expected;
			}
			if (relative.max > bucket.maxRelativeDisplacement) {
				bucket.maxRelativeDisplacement = relative.max;
				bucket.relativeWorstTag = sample.tag;
				bucket.relativeWorstT = sample.t;
				bucket.relativeWorstPair = relative.pair;
			}
			if (insetDelta > bucket.maxInsetMisalignment) {
				bucket.maxInsetMisalignment = insetDelta;
				bucket.insetWorstTag = sample.tag;
				bucket.insetWorstT = sample.t;
			}
			if (nativeShift !== null) {
				bucket.maxAbsNativeShift = Math.max(
					bucket.maxAbsNativeShift,
					Math.abs(nativeShift)
				);
				if (nativeStable) {
					bucket.maxStableAbsoluteDisplacement = Math.max(
						bucket.maxStableAbsoluteDisplacement,
						displacement.max
					);
				} else {
					bucket.shiftedSamples += 1;
					bucket.maxShiftedAbsoluteDisplacement = Math.max(
						bucket.maxShiftedAbsoluteDisplacement,
						displacement.max
					);
				}
			} else {
				bucket.maxStableAbsoluteDisplacement = Infinity;
			}
			rafByPhase[sample.phase] =
				(rafByPhase[sample.phase] || 0) + (sample.tag === 'raf' ? 1 : 0);
		});

		const openingSamples = state.samples.filter((sample) => sample.phase === 'opening');
		const openSettled = state.samples.find(
			(sample) => sample.phase === 'open-settled' && sample.tag === 'manual'
		);
		const afterClose = state.samples.find(
			(sample) => sample.phase === 'after-close' && sample.tag === 'manual'
		);
		const lockSample = openingSamples.find(
			(sample) => sample.body.overflow === 'hidden'
		);

		return {
			label,
			direction,
			allowedNativeShift,
			baseline: {
				rootDir: baseline.rootDir,
				sidebar: baseline.sidebar,
				main: baseline.main,
				menu: baseline.menu,
				container: baseline.container,
				probe: baseline.probe,
				inset: baseline.inset,
				innerWidth: baseline.innerWidth,
				outerWidth: baseline.outerWidth,
				clientWidth: baseline.clientWidth,
				innerHeight: baseline.innerHeight,
				clientHeight: baseline.clientHeight,
				bodyInline: baseline.body.inline,
				bodyClientWidth: baseline.bodyClientWidth,
				dialog: baseline.dialog,
			},
			phases,
			openingRafFrames: rafByPhase.opening || 0,
			closingRafFrames: rafByPhase.closing || 0,
			scrollLock: {
				observed: Boolean(lockSample),
				bodyInlineDuringOpen: lockSample ? lockSample.body.inline : null,
				clientWidthDuringOpen: lockSample ? lockSample.clientWidth : null,
				insetDuringOpen: lockSample ? lockSample.inset : null,
			},
			openSettled: openSettled
				? {
						sidebar: openSettled.sidebar,
						main: openSettled.main,
						menu: openSettled.menu,
						inset: openSettled.inset,
						bodyInline: openSettled.body.inline,
						clientWidth: openSettled.clientWidth,
						dialog: openSettled.dialog,
				  }
				: null,
			afterClose: afterClose
				? {
						sidebar: afterClose.sidebar,
						main: afterClose.main,
						menu: afterClose.menu,
						inset: afterClose.inset,
						bodyInline: afterClose.body.inline,
						clientWidth: afterClose.clientWidth,
						dialog: afterClose.dialog,
				  }
				: null,
			finalSample: state.samples[state.samples.length - 1],
		};
	};

	const assertCycleSummary = (summary) => {
		const { label, baseline, direction } = summary;
		expect(baseline.sidebar, `${label}: sidebar baseline`).to.exist;
		expect(baseline.main, `${label}: main baseline`).to.exist;
		expect(baseline.menu, `${label}: native menu baseline`).to.exist;
		expect(baseline.container, `${label}: native container baseline`).to.exist;
		expect(direction, `${label}: recorded direction`).to.be.oneOf(['rtl', 'ltr']);
		expect(direction, `${label}: directions match`).to.eq(baseline.rootDir);

		// Baseline: the sidebar starts flush with the native admin shell.
		const sidebarMenuGap =
			direction === 'rtl'
				? baseline.sidebar.right - baseline.menu.left
				: baseline.sidebar.x - baseline.menu.right;
		const sidebarMainGap =
			direction === 'rtl'
				? baseline.sidebar.x - baseline.main.right
				: baseline.sidebar.right - baseline.main.x;
		expect(
			Math.abs(sidebarMenuGap),
			`${label}: baseline sidebar flush with native menu`
		).to.be.at.most(TOLERANCE);
		expect(
			Math.abs(sidebarMainGap),
			`${label}: baseline sidebar flush with plugin main`
		).to.be.at.most(TOLERANCE);
		expect(
			insetMisalignment(baseline, direction),
			`${label}: baseline inset matches sidebar edge`
		).to.be.at.most(TOLERANCE);

		// Separate opening/closing phases: every sampled frame (including the
		// opening and closing transients) must preserve the sidebar's relative
		// alignment with the native shell and with --arm-drawer-inset within 1
		// CSS px. When the native shell does not move, absolute geometry must
		// also stay within 1 CSS px. A native co-shift (Chromium RTL classic
		// left scrollbar) may be at most the baseline scrollbar width and the
		// sidebar must follow it exactly.
		['before-open', 'opening', 'open-settled', 'closing', 'after-close'].forEach(
			(phase) => {
				const bucket = summary.phases[phase];
				expect(bucket, `${label}: ${phase} was sampled`).to.exist;
				expect(
					bucket.maxRelativeDisplacement,
					`${label}: ${phase} max relative displacement (worst ${bucket.relativeWorstPair} ${bucket.relativeWorstTag} @ ${bucket.relativeWorstT}ms)`
				).to.be.at.most(TOLERANCE);
				expect(
					bucket.maxInsetMisalignment,
					`${label}: ${phase} max inset/edge misalignment (worst ${bucket.insetWorstTag} @ ${bucket.insetWorstT}ms)`
				).to.be.at.most(TOLERANCE);
				expect(
					bucket.maxStableAbsoluteDisplacement,
					`${label}: ${phase} max stable-native absolute displacement (worst ${bucket.worstPair} ${bucket.worstActual} vs ${bucket.worstExpected}, ${bucket.worstTag} @ ${bucket.worstT}ms)`
				).to.be.at.most(TOLERANCE);
				expect(
					bucket.maxAbsNativeShift,
					`${label}: ${phase} native shell shift within scrollbar compensation`
				).to.be.at.most(summary.allowedNativeShift + TOLERANCE);
				expect(
					bucket.maxShiftedAbsoluteDisplacement,
					`${label}: ${phase} shifted-native absolute displacement tracks native shift`
				).to.be.at.most(summary.allowedNativeShift + TOLERANCE);
			}
		);

		expect(summary.openingRafFrames, `${label}: opening rAF frames`).to.be.greaterThan(
			0
		);
		expect(summary.closingRafFrames, `${label}: closing rAF frames`).to.be.greaterThan(
			0
		);

		// Scroll lock really happened and was really released.
		expect(summary.scrollLock.observed, `${label}: scroll lock observed`).to.eq(
			true
		);
		expect(summary.scrollLock.bodyInlineDuringOpen, `${label}: body lock inline`).to
			.include('overflow: hidden');
		expect(summary.scrollLock.bodyInlineDuringOpen, `${label}: body padding`).to
			.include('padding-right:');
		expect(summary.openSettled, `${label}: open settled sample`).to.exist;
		expect(summary.openSettled.dialog.present, `${label}: dialog open settled`).to.eq(
			true
		);
		expect(summary.afterClose, `${label}: after close sample`).to.exist;
		expect(summary.afterClose.dialog.present, `${label}: dialog removed`).to.eq(false);
		expect(summary.afterClose.bodyInline, `${label}: body style restored`).to.eq(
			baseline.bodyInline
		);
		expect(summary.afterClose.clientWidth, `${label}: layout width restored`).to.eq(
			baseline.clientWidth
		);
		expect(summary.afterClose.inset, `${label}: inset restored`).to.eq(baseline.inset);
		expect(summary.afterClose.sidebar.x, `${label}: sidebar settled x`).to.be.closeTo(
			baseline.sidebar.x,
			TOLERANCE
		);
		expect(summary.afterClose.sidebar.right, `${label}: sidebar settled right`).to.be.closeTo(
			baseline.sidebar.right,
			TOLERANCE
		);

		// The sidebar keeps its physical side and a single resolved edge: the
		// old defect used MUI's default left anchor (paperAnchorLeft) in RTL,
		// leaving left:0 + right:<inset>, so Firefox moved the box to x=0 once
		// the inset changed. The explicit anchor must match the direction.
		const sidebarClass = baseline.sidebar.className || '';
		const expectedAnchor =
			direction === 'rtl' ? 'MuiDrawer-paperAnchorRight' : 'MuiDrawer-paperAnchorLeft';
		const wrongAnchor =
			direction === 'rtl' ? 'MuiDrawer-paperAnchorLeft' : 'MuiDrawer-paperAnchorRight';
		expect(
			sidebarClass,
			`${label}: explicit physical drawer anchor ${expectedAnchor}`
		).to.include(expectedAnchor);
		expect(
			sidebarClass,
			`${label}: sidebar does not carry the opposite anchor`
		).to.not.include(wrongAnchor);
		if (direction === 'rtl') {
			expect(baseline.sidebar.rightCss, `${label}: physical right inset`).to.not.eq(
				'auto'
			);
		} else {
			expect(baseline.sidebar.leftCss, `${label}: physical left inset`).to.not.eq(
				'auto'
			);
		}
	};

	const prepareRolesPage = (label, dir) => {
		cy.viewport(VIEWPORT.width, VIEWPORT.height);
		cy.loginAsAdmin();
		cy.visitPluginPage('#/roles');
		stripForeignDiagnostics();
		cy.get('#arm-root').should('have.attr', 'dir', dir);
		cy.get('#arm-root [data-testid="add-role-button"]', { timeout: 20000 }).should(
			'be.visible'
		);
		cy.get('[data-testid^="role-row-"]', { timeout: 20000 }).should(
			'have.length.greaterThan',
			0
		);
		cy.window().then((win) => {
			win.scrollTo(0, 0);
		});
		// Let WordPress' own admin chrome settle before taking the baseline.
		cy.wait(500, { log: false });

		// Runtime/build evidence: the page must load the installed dist bundle
		// whose `ver` equals dist/app.asset.php.
		cy.readFile('dist/app.asset.php').then((assetPhp) => {
			const match = /'version'\s*=>\s*'([^']+)'/.exec(assetPhp);
			expect(match, 'dist/app.asset.php version').to.not.be.null;
			const version = match[1];
			cy.get('script[src*="/wp-content/plugins/synergy-role-manager/dist/app.js"]')
				.invoke('attr', 'src')
				.should('match', new RegExp(`dist/app\\.js\\?ver=${version}(&|$)`))
				.then((src) => {
					cy.request({ url: src }).then((response) => {
						expect(response.status, `${label}: loaded app.js status`).to.eq(200);
					});
				});
		});
	};

	const runModalCycle = (label) => {
		let baseline = null;

		cy.window().then((win) => {
			baseline = installRecorder(win);
			expect(baseline.sidebar, `${label}: sidebar present before open`).to.exist;
			expect(baseline.sidebar.width, `${label}: sidebar width`).to.be.closeTo(
				250,
				0.05
			);
			// The native admin menu must be laid out before running the modal cycle.
			expect(
				baseline.menu && baseline.menu.width,
				`${label}: native menu width`
			).to.be.greaterThan(0);
			win.__f22Recorder.setPhase('opening');
		});

		// OPEN: real pointer click on the Roles page action.
		cy.get('[data-testid="add-role-button"]').should('be.visible').click();
		cy.get('[data-testid="create-role-dialog"]', { timeout: 10000 }).should(
			'be.visible'
		);
		// MUI Fade is 225ms; wait past the transition to sample settled open.
		cy.wait(650, { log: false });
		cy.window().then((win) => {
			win.__f22Recorder.setPhase('open-settled');
			const openSample = win.__f22Recorder.sample('manual');
			expect(openSample.dialog.present, `${label}: dialog visible at open`).to.eq(
				true
			);
			expect(openSample.dialog.visibility, `${label}: dialog visibility`).to.eq(
				'visible'
			);
		});

		// CLOSE: real pointer click on Cancel (the only type=button in the
		// create dialog; submit is type=submit and must never be clicked).
		cy.window().then((win) => {
			win.__f22Recorder.setPhase('closing');
			win.__f22Recorder.sample('manual');
		});
		cy.get('[data-testid="create-role-dialog"] button[type="button"]')
			.should('be.visible')
			.click();
		cy.get('[data-testid="create-role-dialog"]').should('not.exist');
		// MUI Fade exit + ModalManager cleanup + settle.
		cy.wait(650, { log: false });
		cy.window().then((win) => {
			win.__f22Recorder.setPhase('after-close');
			win.__f22Recorder.sample('manual');
			const state = win.__f22Recorder.stop();
			const summary = summarizeRecorder(state, baseline, label);
			win.__f22Summaries = win.__f22Summaries || {};
			win.__f22Summaries[label] = summary;
			assertCycleSummary(summary);
			cy.log(
				`${label}: absolute=${summary.phases.opening.maxDisplacement.toFixed(
					2
				)}px relative=${summary.phases.opening.maxRelativeDisplacement.toFixed(
					2
				)}px inset=${summary.phases.opening.maxInsetMisalignment.toFixed(
					2
				)}px nativeShift=${summary.phases.opening.maxAbsNativeShift.toFixed(
					2
				)}px`
			);
		});
	};

	it('keeps the sidebar fixed through Role modal open/cancel, repeated after full reload (Persian RTL)', () => {
		prepareRolesPage('fa-RTL first load', 'rtl');

		ctBaselineDirection('rtl');
		runModalCycle('fa-RTL first load');

		// Full real page reload (fresh WordPress request + fresh React boot).
		prepareRolesPage('fa-RTL full reload', 'rtl');
		ctBaselineDirection('rtl');
		runModalCycle('fa-RTL full reload');

		// A second cycle without reload proves repeated open/close does not
		// accumulate drift.
		runModalCycle('fa-RTL repeated cycle');
	});

	it('keeps the sidebar fixed in the English LTR comparison without persistent DB changes', () => {
		cy.viewport(VIEWPORT.width, VIEWPORT.height);
		cy.loginAsAdmin();

		cy.intercept(
			'GET',
			'**/wp-admin/admin.php?page=synergy-role-manager*',
			(req) => {
				req.reply((res) => {
					if (typeof res.body === 'string') {
						res.body = toEnglishLtrHtml(res.body);
					}
				});
			}
		).as('armEnglishAdmin');

		cy.visitPluginPage('#/roles');
		stripForeignDiagnostics();
		cy.get('#arm-root').should('have.attr', 'dir', 'ltr');
		cy.get('#arm-root').should('have.css', 'direction', 'ltr');
		cy.document().should((doc) => {
			expect(doc.documentElement.getAttribute('dir'), 'in-memory LTR html').to.eq(
				'ltr'
			);
			expect(doc.body.classList.contains('rtl'), 'in-memory LTR body class').to.eq(
				false
			);
			const cfg = doc.defaultView.ARM_CONFIG;
			expect(cfg.locale, 'in-memory English locale').to.eq('en_US');
			expect(String(cfg.isRtl), 'in-memory LTR config').to.eq('0');
		});
		cy.wait(500, { log: false });
		cy.window().then((win) => {
			const menu = win.document.getElementById('adminmenuwrap').getBoundingClientRect();
			expect(menu.left, 'English LTR native menu on the left').to.be.at.most(1);
		});

		ctBaselineDirection('ltr');
		runModalCycle('en-LTR comparison');
	});

	function ctBaselineDirection(dir) {
		cy.window().then((win) => {
			const doc = win.document;
			expect(doc.getElementById('arm-root').getAttribute('dir'), `root dir ${dir}`).to.eq(
				dir
			);
			expect(
				win.getComputedStyle(doc.getElementById('arm-root')).direction,
				`root computed direction ${dir}`
			).to.eq(dir);
		});
	}
});


