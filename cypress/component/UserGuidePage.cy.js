import React from 'react';
import { AppBar, Box, Toolbar } from '@mui/material';
import UserGuidePage, { GUIDE_SECTIONS, guideSectionDomId } from '../../assets/src/pages/UserGuidePage';
import GuideScreenshot, {
	GUIDE_LANGUAGES,
	guideScreenshotImage,
	guideScreenshotPath,
} from '../../assets/src/components/guide/GuideScreenshot';
import { withProviders } from './support/withProviders';
import i18n from '../../assets/src/i18n';

/**
 * Component tests for the User Guide page (release 1.1.14).
 *
 * The page is intentionally data-free: every section, control list, step and
 * screenshot caption comes from the i18n locale files, so these tests assert
 * the rendered structure (sections, table of contents, screenshots) rather
 * than any network behaviour.
 */

// The suite's default locale is Persian, so the guide is mounted the way the
// real panel runs there: RTL theme, `fa` language (which also selects the
// Persian screenshot folder). English mounts pass their own options.
function mountGuide(options = {}) {
	cy.mount(
		withProviders(<UserGuidePage />, { direction: 'rtl', language: 'fa', ...options })
	);
}

// Mirrors the live shell geometry that exposed F-04: notices above the app
// push a sticky app bar down at the top of the page, then the bar docks at
// its sticky offset as soon as the guide scrolls. The standalone reading-line
// fallback cannot reproduce that, so this fixture provides a real `.MuiAppBar-root`
// followed by the real page.
function mountStickyGuideFixture(options = {}) {
	cy.mount(
		withProviders(
			<Box data-testid="sticky-guide-fixture">
				<Box data-testid="fixture-notice-space" sx={{ height: 158, flexShrink: 0 }} />
				<AppBar position="sticky" sx={{ top: 0 }} data-testid="fixture-guide-appbar">
					<Toolbar />
				</AppBar>
				<UserGuidePage />
			</Box>,
			{ direction: 'rtl', language: 'fa', ...options }
		)
	);
}

function guideGeometry(win) {
	const bar = win.document.querySelector('.MuiAppBar-root');
	const barRect = bar.getBoundingClientRect();
	return {
		barBottom: barRect.bottom,
		barHeight: barRect.height,
		readingLine: Math.round(barRect.bottom + 20),
	};
}

// The twelve screenshot names, in guide order.
const SCREENSHOTS = [
	'overview',
	'dashboard',
	'matrix',
	'matrix-save',
	'roles',
	'roles-create',
	'attribution',
	'attribution-baseline',
	'audit',
	'rules',
	'rules-form',
	'settings',
];

describe('<UserGuidePage /> - structure', () => {
	let restoreGuideResources = null;

	afterEach(() => {
		if (restoreGuideResources) {
			restoreGuideResources();
			restoreGuideResources = null;
		}
		// i18n is a module singleton shared across the whole component run.
		i18n.changeLanguage('fa');
	});

	it('renders one section per documented page, in navigation order', () => {
		mountGuide();

		cy.get('[data-testid="guide-content"]').should('be.visible');
		GUIDE_SECTIONS.forEach((id, index) => {
			cy.get(`[data-testid="guide-section-${id}"]`)
				.should('be.visible')
				// The heading of every section is linked from the TOC, so the
				// id must exist exactly once and be referenced by aria-labelledby.
				.and('have.attr', 'id', guideSectionDomId(id));
			cy.get(`[data-testid="guide-toc-${id}"]`).should('contain', `${index + 1}. `);
		});

		// Every plugin page plus the "Getting started" introduction.
		cy.get('[data-testid="guide-content"] section').should('have.length', GUIDE_SECTIONS.length);
	});

	it('renders the purpose, control list and step list of each section', () => {
		mountGuide();

		cy.get('[data-testid="guide-section-matrix"]').within(() => {
			cy.contains('h2', 'ماتریس دسترسی').should('be.visible');
			cy.contains('ul li', 'فیلتر نقش').should('exist');
			cy.contains('ol li', 'ذخیرهٔ تغییرات').should('exist');
		});
	});

	it('renders the real image for every screenshot, from the Persian folder', () => {
		mountGuide();

		// All twelve screenshots ship with the plugin, so every figure must
		// render its bundled image instead of the labelled fallback.
		SCREENSHOTS.forEach((name) => {
			cy.get(`[data-testid="guide-screenshot-placeholder-${name}"]`).should('not.exist');
			cy.get(`[data-testid="guide-screenshot-${name}"] img`)
				.should(($img) => {
					const src = $img.attr('src');
					const alt = $img.attr('alt');

					expect(src, `${name}: image src`).to.be.a('string').and.not.empty;
					expect(alt, `${name}: image alt`).to.be.a('string').and.not.empty;
				})				.scrollIntoView()
				.should(($img) => {
					const path = guideScreenshotPath(name, 'fa');

					expect($img[0].complete, path).to.be.true;
					expect($img[0].naturalWidth, path).to.be.greaterThan(0);
					expect($img[0].naturalHeight, path).to.be.greaterThan(0);
				});
			cy.get(`[data-testid="guide-screenshot-${name}"]`).should(
				'have.attr',
				'data-screenshot-language',
				'fa'
			);
			cy.get(`[data-testid="guide-screenshot-${name}"]`).should(
				'have.attr',
				'data-screenshot-path',
				guideScreenshotPath(name, 'fa')
			);

			// The alt text is the reviewer-visible caption of that figure, so a
			// missing or swapped caption cannot pass unnoticed.
			cy.get(`[data-testid="guide-screenshot-${name}"]`).then(($figure) => {
				const caption = $figure.find('figcaption').text();
				expect(caption, `${name}: caption`).to.not.be.empty;
				expect($figure.find('img').attr('alt'), `${name}: alt text`).to.equal(caption);
			});
		});

		cy.get('[data-testid^="guide-screenshot-placeholder-"]').should('have.length', 0);
		cy.get('[data-testid="guide-screenshot-overview"] figcaption').should('contain', 'منوی کنار');
	});

	it('renders the "Good to know" note of a section as an info alert', () => {
		mountGuide();
		cy.get('[data-testid="guide-note-rules"]').should('contain', 'ARM_DISABLE_RULES');
	});

	it('uses content-independent keys when control/step text is duplicated (SRM-1115-029)', () => {
		const originalControls = i18n.getResource(
			'en',
			'translation',
			'guide.sections.getting-started.controls'
		);
		const originalSteps = i18n.getResource(
			'en',
			'translation',
			'guide.sections.getting-started.steps'
		);

		i18n.addResource('en', 'translation', 'guide.sections.getting-started.controls', [
			'Duplicate control text',
			'Duplicate control text',
		]);
		i18n.addResource('en', 'translation', 'guide.sections.getting-started.steps', [
			'Duplicate step text',
			'Duplicate step text',
		]);
		restoreGuideResources = () => {
			i18n.addResource(
				'en',
				'translation',
				'guide.sections.getting-started.controls',
				originalControls
			);
			i18n.addResource(
				'en',
				'translation',
				'guide.sections.getting-started.steps',
				originalSteps
			);
		};

		cy.window().then((win) => {
			cy.spy(win.console, 'error').as('consoleError');
		});

		mountGuide({ language: 'en', direction: 'ltr' });
		// changeLanguage resolves asynchronously; queue it as a command so the
		// mounted page re-renders with the patched English bundle before assertions.
		cy.then(() => i18n.changeLanguage('en'));

		cy.get('[data-testid="guide-section-getting-started"]').within(() => {
			cy.get('ul li').should('have.length', 2).each(($li) => {
				expect($li.text(), 'duplicate control text').to.equal('Duplicate control text');
			});
			cy.get('ol li').should('have.length', 2).each(($li) => {
				expect($li.text(), 'duplicate step text').to.equal('Duplicate step text');
			});
		});

		cy.get('@consoleError').should((spy) => {
			const duplicateKeyWarnings = spy
				.getCalls()
				.filter((call) => call.args.some((arg) => String(arg).includes('same key')));
			expect(duplicateKeyWarnings, 'React duplicate-key warnings').to.have.length(0);
		});
	});
});

describe('<UserGuidePage /> - table of contents', () => {
	afterEach(() => {
		i18n.changeLanguage('fa');
	});

	it('marks the first section active on load', () => {
		mountGuide();
		cy.get('[data-testid="guide-toc-getting-started"]').should('have.attr', 'aria-current', 'true');
		cy.get('[data-testid="guide-toc-dashboard"]').should('not.have.attr', 'aria-current');
	});

	it('scrolls to a section and highlights it, without changing the route hash', () => {
		mountGuide();

		cy.get('[data-testid="guide-toc-audit"]').click();

		cy.get('[data-testid="guide-toc-audit"]').should('have.attr', 'aria-current', 'true');
		cy.get('[data-testid="guide-section-audit"]').should('be.visible');
		cy.window().its('scrollY').should('be.gt', 0);

		// The panel runs inside a HashRouter: the entries must never carry an
		// href that would be treated as a route.
		cy.get('[data-testid="guide-toc-audit"]').should('not.have.attr', 'href');
	});

	it('exposes every section in the small-screen jump menu', () => {
		cy.viewport(390, 844);
		mountGuide();

		cy.get('[data-testid="guide-toc-select"]')
			.parents('.MuiInputBase-root')
			.should('be.visible');
		cy.get('[data-testid="guide-toc-select"]')
			.should('have.value', 'getting-started');

		// MUI's select is not a native <select>: the options live in a menu
		// portal once it is opened. Opening it proves every section is listed.
		cy.get('[data-testid="guide-toc-select"]')
			.parents('.MuiInputBase-root')
			.click();
		cy.get('[role="option"]').should('have.length', GUIDE_SECTIONS.length);
		cy.get('[role="option"]').contains('لاگ تغییرات').click();
		cy.get('[data-testid="guide-toc-audit"]').should('have.attr', 'aria-current', 'true');
	});

	it('renders the sticky contents panel with a back-to-top action', () => {
		mountGuide();
		cy.get('[data-testid="guide-sidebar"]').should('exist');
		cy.get('[data-testid="guide-back-to-top"]').should('contain', 'بازگشت به بالا');
	});

	it('lands the selected section on the reading line and keeps it active after smooth scrolling', () => {
		mountGuide();

		cy.get('[data-testid="guide-toc-roles"]').click();
		cy.get('[data-testid="guide-toc-roles"]').should('have.attr', 'aria-current', 'true');

		// Let the smooth scroll and its lock window settle; the lazy-image
		// layout stability must keep Roles highlighted and positioned below
		// the sticky header (the standalone guide uses the 140px default).
		cy.wait(1200);
		cy.get('[data-testid="guide-toc-roles"]').should('have.attr', 'aria-current', 'true');
		cy.get('[data-testid="guide-section-roles"]').should(($section) => {
			const top = $section[0].getBoundingClientRect().top;
			expect(top, 'roles heading top').to.be.within(118, 162);
		});
	});

	it('keeps the mobile jump menu value and active marker synchronized after selection', () => {
		cy.viewport(390, 844);
		mountGuide();

		cy.get('[data-testid="guide-toc-select"]')
			.should('have.value', 'getting-started');
		cy.get('[data-testid="guide-toc-select"]')
			.parents('.MuiInputBase-root')
			.click();
		cy.get('[role="option"][data-value="audit"]').click();

		cy.get('[data-testid="guide-toc-select"]').should('have.value', 'audit');
		cy.wait(1200);
		cy.get('[data-testid="guide-toc-select"]').should('have.value', 'audit');
		cy.get('[data-testid="guide-toc-audit"]').should('have.attr', 'aria-current', 'true');
	});
});

describe('<UserGuidePage /> - sticky app bar & notices geometry (F-04)', () => {
	afterEach(() => {
		i18n.changeLanguage('fa');
	});

	it('lands on the docked reading line when notices push the sticky bar down at the top', () => {
		cy.viewport(1280, 900);
		mountStickyGuideFixture();

		// Confirm the fixture starts with the bar pushed below the notices,
		// so a target computed from the top-of-page rect is genuinely stale.
		cy.window().then((win) => {
			const top = guideGeometry(win);
			const dockedLine = top.barHeight + 20;
			expect(top.readingLine - dockedLine, 'notice push distance').to.be.greaterThan(100);
		});

		cy.get('[data-testid="guide-toc-roles"]').click();

		cy.wait(1200);
		cy.get('[data-testid="guide-toc-roles"]').should('have.attr', 'aria-current', 'true');
		cy.get('[data-testid="guide-toc-matrix"]').should('not.have.attr', 'aria-current');
		cy.get('[data-testid="guide-toc-select"]').should('not.be.visible');
		cy.window().then((win) => {
			const line = guideGeometry(win).readingLine;
			const section = win.document.querySelector('[data-testid="guide-section-roles"]');
			const top = section.getBoundingClientRect().top;
			expect(Math.abs(top - line), 'roles top vs live reading line').to.be.at.most(8);
			const de = win.document.documentElement;
			expect(de.scrollWidth - de.clientWidth, 'horizontal overflow').to.equal(0);
		});
	});

	it('keeps the mobile jump menu and heading synchronized against the docked bar', () => {
		cy.viewport(390, 844);
		mountStickyGuideFixture();

		cy.get('[data-testid="guide-toc-select"]')
			.parents('.MuiInputBase-root')
			.click();
		cy.get('[role="option"][data-value="roles"]').click();

		cy.wait(1200);
		cy.get('[data-testid="guide-toc-select"]').should('have.value', 'roles');
		cy.get('[data-testid="guide-toc-roles"]').should('have.attr', 'aria-current', 'true');
		cy.get('[data-testid="guide-toc-matrix"]').should('not.have.attr', 'aria-current');
		cy.window().then((win) => {
			const line = guideGeometry(win).readingLine;
			const section = win.document.querySelector('[data-testid="guide-section-roles"]');
			const top = section.getBoundingClientRect().top;
			expect(Math.abs(top - line), 'mobile roles top vs live reading line').to.be.at.most(8);
		});
	});

	it('updates the active section when the user scrolls manually after a jump', () => {
		cy.viewport(1280, 900);
		mountStickyGuideFixture();

		cy.get('[data-testid="guide-toc-roles"]').click();
		cy.wait(1200);
		cy.get('[data-testid="guide-toc-roles"]').should('have.attr', 'aria-current', 'true');

		cy.window().then((win) => {
			const line = guideGeometry(win).readingLine;
			const matrix = win.document.querySelector('[data-testid="guide-section-matrix"]');
			const target = win.scrollY + matrix.getBoundingClientRect().top - line;
			win.scrollTo(0, target);
		});
		cy.get('[data-testid="guide-toc-matrix"]').should('have.attr', 'aria-current', 'true');
		cy.get('[data-testid="guide-toc-roles"]').should('not.have.attr', 'aria-current');

		cy.window().then((win) => {
			const line = guideGeometry(win).readingLine;
			const audit = win.document.querySelector('[data-testid="guide-section-audit"]');
			const target = win.scrollY + audit.getBoundingClientRect().top - line;
			win.scrollTo(0, target);
		});
		cy.get('[data-testid="guide-toc-audit"]').should('have.attr', 'aria-current', 'true');
	});

	it('does not keep a stale reading-line measurement after the viewport changes', () => {
		cy.viewport(1280, 900);
		mountStickyGuideFixture();

		cy.get('[data-testid="guide-toc-roles"]').click();
		cy.wait(1200);
		cy.get('[data-testid="guide-toc-roles"]').should('have.attr', 'aria-current', 'true');

		cy.viewport(1024, 768);
		cy.get('[data-testid="guide-toc-audit"]').click();
		cy.wait(1200);

		cy.get('[data-testid="guide-toc-audit"]').should('have.attr', 'aria-current', 'true');
		cy.window().then((win) => {
			const line = guideGeometry(win).readingLine;
			const section = win.document.querySelector('[data-testid="guide-section-audit"]');
			const top = section.getBoundingClientRect().top;
			expect(Math.abs(top - line), 'audit top vs resized live reading line').to.be.at.most(8);
		});
	});
});

describe('<UserGuidePage /> - localisation', () => {
	afterEach(() => {
		i18n.changeLanguage('fa');
	});

	it('renders the English copy when the panel language is English', () => {
		mountGuide();
		cy.then(() => i18n.changeLanguage('en'));

		cy.contains('h1', 'User Guide').should('be.visible');
		cy.contains('h2', 'Permission Matrix').should('be.visible');

		// The contents entries are numbered from the section order, which is
		// language independent: "Permission Matrix" is the third section, so
		// its English entry is "3. Permission Matrix". Asserting the number
		// derived from GUIDE_SECTIONS keeps this honest if the order changes.
		const matrixPosition = GUIDE_SECTIONS.indexOf('matrix') + 1;
		expect(matrixPosition, 'matrix position').to.equal(3);
		cy.get('[data-testid="guide-toc-matrix"]').should(
			'contain',
			`${matrixPosition}. Permission Matrix`
		);

		// At the desktop viewport the sticky contents panel is the navigation;
		// the jump menu is deliberately mobile-only (xs only).
		cy.get('[data-testid="guide-sidebar"]').should('be.visible');
		cy.get('[data-testid="guide-toc-select"]').should('not.be.visible');
	});

	it('labels the small-screen jump menu in English after switching language', () => {
		cy.viewport(390, 844);
		mountGuide();
		cy.then(() => i18n.changeLanguage('en'));

		cy.get('[data-testid="guide-toc-select"]')
			.parents('.MuiInputBase-root')
			.should('be.visible')
			.and('contain', '1. Getting started');

		// The options only exist in the portal once the menu is opened.
		cy.get('[data-testid="guide-toc-select"]')
			.parents('.MuiInputBase-root')
			.click();
		cy.get('[role="option"]').contains('3. Permission Matrix').should('be.visible');
	});

	it('numbers the contents identically in Persian and English', () => {
		mountGuide();

		// Persian is the default locale: every entry is numbered, in order.
		cy.get('[data-testid="guide-toc"] [data-testid^="guide-toc-"]').then(($entries) => {
			expect($entries).to.have.length(GUIDE_SECTIONS.length);
			$entries.each((index, element) => {
				expect(element.textContent, `persian entry ${index + 1}`).to.match(
					new RegExp(`^${index + 1}\\.\\s`)
				);
			});
		});

		// Switching the panel language must not drop or renumber the entries.
		cy.then(() => i18n.changeLanguage('en'));
		cy.get('[data-testid="guide-toc"] [data-testid^="guide-toc-"]').then(($entries) => {
			expect($entries).to.have.length(GUIDE_SECTIONS.length);
			$entries.each((index, element) => {
				expect(element.textContent, `english entry ${index + 1}`).to.match(
					new RegExp(`^${index + 1}\\.\\s`)
				);
			});
		});
	});
});

describe('<GuideScreenshot /> - rendered image contract', () => {
	afterEach(() => {
		i18n.changeLanguage('fa');
	});

	it('renders the bundled image for a known screenshot name', () => {
		cy.mount(withProviders(<GuideScreenshot name="dashboard" caption="شرح تصویر" />));

		cy.get('[data-testid="guide-screenshot-placeholder-dashboard"]').should('not.exist');
		cy.get('[data-testid="guide-screenshot-dashboard"] img')
			.should(($img) => {
				expect($img.attr('alt')).to.equal('شرح تصویر');

				const src = $img.attr('src');
				expect(src).to.be.a('string').and.not.empty;
			})
			.scrollIntoView()
			.should(($img) => {
				const path = guideScreenshotPath('dashboard');

				expect($img[0].complete, path).to.be.true;
				expect($img[0].naturalWidth, path).to.be.greaterThan(0);
			});
		cy.get('[data-testid="guide-screenshot-dashboard"] figcaption').should('have.text', 'شرح تصویر');
	});

	it('builds the localized path from the panel language, keeping the file name', () => {
		// The twelve file names are the owner's, unchanged in both folders.
		expect(guideScreenshotPath('matrix-save', 'en')).to.equal(
			'assets/guide/en/matrix-save.png'
		);
		expect(guideScreenshotPath('matrix-save', 'fa')).to.equal(
			'assets/guide/fa/matrix-save.png'
		);
		// Default (no WordPress bootstrap) is the product's primary language.
		expect(guideScreenshotPath('matrix-save')).to.equal('assets/guide/fa/matrix-save.png');
		// Locale tags are normalized to a folder.
		expect(guideScreenshotPath('overview', 'en_US')).to.equal('assets/guide/en/overview.png');

		// Both language folders are actually bundled: the lookup found them,
		// which is what makes the resolution above more than a string.
		expect(GUIDE_LANGUAGES, 'bundled screenshot languages').to.deep.equal(['en', 'fa']);
	});

	it('resolves only from the active language folder, with no fallback chain', () => {
		// The two folders are independent webpack sources: nothing is shared
		// and nothing is borrowed across languages.
		expect(guideScreenshotImage('overview', 'en'), 'english source').to.be.a('string');
		expect(guideScreenshotImage('overview', 'fa'), 'persian source').to.be.a('string');
		expect(guideScreenshotImage('not-a-screenshot', 'en'), 'unknown name (en)').to.be.null;
		expect(guideScreenshotImage('not-a-screenshot', 'fa'), 'unknown name (fa)').to.be.null;
		// A language without its own folder never renders another language's
		// picture: it falls through to the labelled placeholder.
		expect(guideScreenshotImage('overview', 'de'), 'unbundled language').to.be.null;
	});

	it('reserves the intrinsic aspect ratio of lazy screenshots so layout does not shift', () => {
		mountGuide();

		cy.get('[data-testid="guide-screenshot-matrix"] img').should(($img) => {
			const element = $img[0];
			const style = window.getComputedStyle(element);
			expect(style.aspectRatio.replace(/\s+/g, '')).to.equal('1751/755');
			const rect = element.getBoundingClientRect();
			expect(rect.height, 'reserved height').to.be.greaterThan(0);
			expect(rect.width / rect.height, 'rendered aspect ratio').to.be.closeTo(1751 / 755, 0.02);
		});
	});

	it('resolves an image for every entry in both language folders', () => {
		// The webpack context saw `en/` and `fa/`: every one of the twelve
		// names resolves in both, so neither language can render a placeholder
		// for an entry that exists.
		SCREENSHOTS.forEach((name) => {
			expect(guideScreenshotImage(name, 'en'), `${name} (en)`).to.be.a('string').and.not.empty;
			expect(guideScreenshotImage(name, 'fa'), `${name} (fa)`).to.be.a('string').and.not.empty;
		});
	});

	it('loads the English folder when the WordPress admin language is English', () => {
		cy.mount(
			withProviders(<GuideScreenshot name="audit" caption="Audit Log" />, {
				direction: 'ltr',
				language: 'en',
			})
		);

		cy.get('[data-testid="guide-screenshot-audit"]').should(
			'have.attr',
			'data-screenshot-language',
			'en'
		);
		cy.get('[data-testid="guide-screenshot-audit"]').should(
			'have.attr',
			'data-screenshot-path',
			'assets/guide/en/audit.png'
		);
		cy.get('[data-testid="guide-screenshot-audit"] img')
			.scrollIntoView()
			.should(($img) => {
				expect($img.attr('alt')).to.equal('Audit Log');
				expect($img[0].complete, 'assets/guide/en/audit.png').to.be.true;
				expect($img[0].naturalWidth, 'assets/guide/en/audit.png').to.be.greaterThan(0);
			});
	});

	it('serves all twelve entries from the English folder in an English panel', () => {
		mountGuide({ direction: 'ltr', language: 'en' });
		cy.then(() => i18n.changeLanguage('en'));

		SCREENSHOTS.forEach((name) => {
			cy.get(`[data-testid="guide-screenshot-${name}"]`).should(
				'have.attr',
				'data-screenshot-path',
				`assets/guide/en/${name}.png`
			);
			cy.get(`[data-testid="guide-screenshot-${name}"] img`)
				.scrollIntoView()
				.should(($img) => {
					expect($img[0].complete, name).to.be.true;
					expect($img[0].naturalWidth, name).to.be.greaterThan(0);
				});
		});

		// No entry may fall back to the other language's folder.
		cy.get('[data-testid="guide-content"] figure[data-screenshot-language="fa"]').should(
			'have.length',
			0
		);
		cy.get('[data-testid="guide-content"] figure[data-screenshot-language="en"]').should(
			'have.length',
			SCREENSHOTS.length
		);
	});

	it('keeps every entry in the Persian folder in a Persian panel', () => {
		mountGuide();

		cy.get('[data-testid="guide-content"] figure[data-screenshot-language="en"]').should(
			'have.length',
			0
		);
		cy.get('[data-testid="guide-content"] figure[data-screenshot-language="fa"]').should(
			'have.length',
			SCREENSHOTS.length
		);
	});
});

describe('<UserGuidePage /> - complete page coverage (F-05)', () => {
	afterEach(() => {
		i18n.changeLanguage('fa');
	});

	it('documents Role Lifecycle, Access Inspector and Permission Simulator in navigation order', () => {
		expect(GUIDE_SECTIONS).to.deep.equal([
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
		]);

		mountGuide();

		cy.get('[data-testid="guide-content"] section').should('have.length', GUIDE_SECTIONS.length);
		cy.get('[data-testid="guide-content"] section').then(($sections) => {
			const ids = Array.from($sections).map((section) => section.dataset.guideSection);
			expect(ids).to.deep.equal(GUIDE_SECTIONS);
			expect(ids.indexOf('lifecycle')).to.be.greaterThan(ids.indexOf('roles'));
			expect(ids.indexOf('lifecycle')).to.be.lessThan(ids.indexOf('attribution'));
			expect(ids.indexOf('inspector')).to.be.greaterThan(ids.indexOf('audit'));
			expect(ids.indexOf('inspector')).to.be.lessThan(ids.indexOf('simulator'));
			expect(ids.indexOf('simulator')).to.be.lessThan(ids.indexOf('rules'));
		});

		['lifecycle', 'inspector', 'simulator'].forEach((id) => {
			cy.get(`[data-testid="guide-section-${id}"]`)
				.should('be.visible')
				.within(() => {
					cy.contains('h2', i18n.t(`guide.sections.${id}.title`)).should('be.visible');
					cy.get('ul li').should('have.length.at.least', 4);
					cy.get('ol li').should('have.length.at.least', 3);
					cy.get(`[data-testid="guide-note-${id}"]`).should('not.be.empty');
					cy.get('figure').should('have.length', 0);
				});
			cy.get(`[data-testid="guide-toc-${id}"]`).should(
				'contain',
				`${GUIDE_SECTIONS.indexOf(id) + 1}. `
			);
		});
	});

	it('renders localized English copy for the three new sections without placeholders', () => {
		mountGuide();
		cy.then(() => i18n.changeLanguage('en'));

		cy.contains('h2', 'Role Lifecycle').should('be.visible');
		cy.contains('h2', 'Access Inspector').should('be.visible');
		cy.contains('h2', 'Permission Simulator').should('be.visible');

		cy.get('[data-testid="guide-toc-lifecycle"]').should('contain', 'Role Lifecycle');
		cy.get('[data-testid="guide-toc-inspector"]').should('contain', 'Access Inspector');
		cy.get('[data-testid="guide-toc-simulator"]').should('contain', 'Permission Simulator');

		cy.get('[data-testid="guide-section-lifecycle"]').should('contain', 'New time-limited assignment');
		cy.get('[data-testid="guide-section-inspector"]').should('contain', 'Compare roles');
		cy.get('[data-testid="guide-section-simulator"]').should('contain', 'read-only');

		cy.get('[data-testid^="guide-screenshot-placeholder-"]').should('have.length', 0);
		cy.get('[data-testid="guide-content"] figure').should('have.length', SCREENSHOTS.length);
	});
});
