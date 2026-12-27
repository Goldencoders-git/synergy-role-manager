import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
	Box,
	Paper,
	Grid,
	Typography,
	List,
	ListItemButton,
	ListItemText,
	Divider,
	TextField,
	MenuItem,
	Alert,
	Button,
	Stack,
} from '@mui/material';
import { ArrowUpward, MenuBookOutlined } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import PageHeader from '../components/common/PageHeader';
import GuideScreenshot from '../components/guide/GuideScreenshot';

// ---------------------------------------------------------------------
// Guide sections
// ---------------------------------------------------------------------
// One entry per user-facing page, in the same order as the plugin's own
// navigation. All copy (titles, purposes, control lists, steps, captions)
// lives in the i18n locale files under `guide.sections.<id>`, so adding a
// section for a future page is a content change plus one line here - no
// layout work.
export const GUIDE_SECTIONS = [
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

/** DOM id used for the section and for its table-of-contents entry. */
export function guideSectionDomId(id) {
	return `guide-${id}`;
}

// The sticky AppBar (and WordPress' admin bar above it) must not cover the
// heading of a section that was just scrolled to. --arm-adminbar-offset is
// the height the shared shell measured from the live admin bar (0 when the
// bar is absent or has scrolled away), so this stays in step with the shell.
const ADMIN_BAR_OFFSET = 'var(--arm-adminbar-offset, 0px)';
const SECTION_SCROLL_MARGIN = `calc(${ADMIN_BAR_OFFSET} + 84px)`;

// The "reading line" is the y coordinate a section heading must have passed
// for that section to count as the one being read. It is measured from the
// bottom edge of the live sticky app bar, because that bar - WordPress' admin
// bar plus the plugin's own header - is what actually covers the top of the
// viewport, and its height varies with the admin bar's presence, the language
// and browser zoom. A hard-coded constant below the real header made the
// highlight stay on the previous entry after jumping from the contents list.
const DEFAULT_READING_LINE = 140;
const READING_LINE_GAP = 20;
const ADMIN_BAR_ID = 'wpadminbar';

function guideAppBar() {
	return (
		document.querySelector('#arm-root .MuiAppBar-root') ||
		document.querySelector('.MuiAppBar-root')
	);
}

function guideReadingLine() {
	const bar = guideAppBar();
	const bottom = bar ? bar.getBoundingClientRect().bottom : 0;
	return bottom > 0 ? Math.round(bottom + READING_LINE_GAP) : DEFAULT_READING_LINE;
}

// Height the WordPress admin bar will reserve at a given document scroll
// position. On desktop it is fixed and keeps its height; on narrow screens it
// is absolutely positioned and scrolls away, so its future contribution has
// to be derived from its current document position rather than copied from
// today's viewport measurement.
function guideAdminBarOffsetAtScroll(targetScrollY) {
	const bar = document.getElementById(ADMIN_BAR_ID);
	if (!bar) {
		return 0;
	}
	const style = window.getComputedStyle(bar);
	if (style.display === 'none' || style.visibility === 'hidden') {
		return 0;
	}
	const rect = bar.getBoundingClientRect();
	if (!(rect.height > 0)) {
		return 0;
	}
	if (style.position === 'fixed' || style.position === 'sticky') {
		return Math.round(rect.height);
	}
	const bottomAtTarget = rect.bottom + window.scrollY - targetScrollY;
	const onScreen = Math.min(bottomAtTarget, rect.height);
	return onScreen > 0 ? Math.round(onScreen) : 0;
}

// Effective reading line once the page has scrolled to `targetScrollY`.
// The reading line itself is always measured from the live app bar; this
// predicts where that live bar will sit after sticky docking, so the scroll
// destination and the scroll-spy agree at the end of the smooth scroll. At
// the top of a page with WordPress notices the bar is pushed down, and it
// moves up to its sticky offset as soon as the page scrolls; using only the
// current rect there left the heading exactly that notice-offset too low.
function guideReadingLineAtScroll(targetScrollY) {
	const bar = guideAppBar();
	if (!bar) {
		return DEFAULT_READING_LINE;
	}
	const rect = bar.getBoundingClientRect();
	if (!(rect.height > 0)) {
		return DEFAULT_READING_LINE;
	}
	const style = window.getComputedStyle(bar);
	let bottomAtTarget;
	if (style.position === 'sticky') {
		const naturalTopAbs = rect.top + window.scrollY;
		const stickyTop = guideAdminBarOffsetAtScroll(targetScrollY);
		bottomAtTarget = Math.max(naturalTopAbs - targetScrollY, stickyTop) + rect.height;
	} else if (style.position === 'fixed') {
		bottomAtTarget = rect.bottom;
	} else {
		bottomAtTarget = rect.bottom + window.scrollY - targetScrollY;
	}
	return Math.round(bottomAtTarget + READING_LINE_GAP);
}

function guideSectionTarget(element) {
	const elementTopAbs = window.scrollY + element.getBoundingClientRect().top;
	const maxScroll = Math.max(
		0,
		document.documentElement.scrollHeight - window.innerHeight
	);
	const clamp = (value) => Math.max(0, Math.min(maxScroll, Math.round(value)));
	let target = clamp(elementTopAbs - guideReadingLine());
	// The admin bar's own position can depend on the target scroll position
	// (fixed vs absolute), so converge on the docked reading line with a
	// couple of live measurements instead of relying on a cached offset.
	for (let pass = 0; pass < 4; pass += 1) {
		const next = clamp(elementTopAbs - guideReadingLineAtScroll(target));
		if (next === target) {
			break;
		}
		target = next;
	}
	return target;
}

function useGuideContent() {
	const { t, i18n } = useTranslation();

	return useMemo(() => {
		const asArray = (key) => {
			const value = t(key, { returnObjects: true });
			return Array.isArray(value) ? value : [];
		};

		return GUIDE_SECTIONS.map((id) => {
			const base = `guide.sections.${id}`;
			return {
				id,
				title: t(`${base}.title`),
				purpose: t(`${base}.purpose`),
				controls: asArray(`${base}.controls`),
				steps: asArray(`${base}.steps`),
				note: t(`${base}.note`),
				screenshots: asArray(`${base}.screenshots`).filter(
					(item) => item && typeof item.file === 'string'
				),
			};
		});
		// `i18n.language` is in the dependency list so the guide is rebuilt
		// when the panel language is switched at runtime.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [t, i18n.language]);
}

export default function UserGuidePage() {
	const { t } = useTranslation();
	const sections = useGuideContent();
	const [activeId, setActiveId] = useState(GUIDE_SECTIONS[0]);
	// Programmatic scrolls own the active entry until the destination is
	// reached (or the user takes over). Without this, intermediate scroll
	// events fired during the smooth scroll (and any image/layout change along
	// the way) briefly re-highlighted the previous section and could leave both
	// the TOC and the mobile jump menu out of sync with the section the user
	// asked for. The lock is tied to the computed scroll destination rather
	// than a timer, so a long smooth scroll is never cut short and a short one
	// does not leave a stale lock behind.
	const scrollLockRef = useRef(null);
	const navigationTokenRef = useRef(0);

	// Scroll spy: the active entry is the last section whose heading has
	// already passed the reading line near the top of the viewport. A plain
	// scroll listener is used instead of IntersectionObserver because it also
	// resolves the very bottom of a long page correctly (the final section is
	// often shorter than the viewport, so an observation band can leave the
	// highlight stuck on the previous entry).
	useEffect(() => {
		const raf = window.requestAnimationFrame || ((callback) => window.setTimeout(callback, 16));
		const cancelRaf = window.cancelAnimationFrame || window.clearTimeout;
		let frame = 0;

		const update = () => {
			frame = 0;
			const lock = scrollLockRef.current;
			if (lock) {
				const reached =
					lock.target != null && Math.abs(window.scrollY - lock.target) <= 2;
				if (!reached) {
					setActiveId((previous) => (previous === lock.id ? previous : lock.id));
					return;
				}
				scrollLockRef.current = null;
			}

			let current = GUIDE_SECTIONS[0];
			const readingLine = guideReadingLine();

			GUIDE_SECTIONS.forEach((id) => {
				const element = document.getElementById(guideSectionDomId(id));
				// A 2px tolerance absorbs sub-pixel rounding at the landing
				// position so the section we scrolled to counts as reached.
				if (element && Math.round(element.getBoundingClientRect().top) - readingLine <= 2) {
					current = id;
				}
			});

			// At the very bottom the last section may be on screen while its
			// heading is still below the reading line; the final entry is the
			// honest answer there.
			const atBottom =
				window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4;
			if (atBottom) {
				current = GUIDE_SECTIONS[GUIDE_SECTIONS.length - 1];
			}

			setActiveId((previous) => (previous === current ? previous : current));
		};

		const schedule = () => {
			if (!frame) {
				frame = raf(update);
			}
		};

		const releaseLock = () => {
			if (!scrollLockRef.current) {
				return;
			}
			scrollLockRef.current = null;
			// Cancel a deferred scroll (mobile Select focus restoration) that
			// has not started yet; a real user interaction takes precedence.
			navigationTokenRef.current += 1;
			schedule();
		};

		const handleResize = () => {
			// Re-measure the live app bar and section geometry whenever the
			// viewport/zoom changes; a destination computed for the old layout
			// must not keep owning the active entry.
			const lock = scrollLockRef.current;
			if (lock && lock.target != null) {
				scrollLockRef.current = null;
			}
			schedule();
		};

		const handleScrollEnd = () => {
			const lock = scrollLockRef.current;
			if (!lock || lock.target == null) {
				return;
			}
			// Smooth scrolling has stopped (even if layout changes meant it
			// stopped a few pixels short of the stored destination). Fall back
			// to the live geometry so the active entry is always the section
			// actually reached.
			scrollLockRef.current = null;
			schedule();
		};

		update();
		window.addEventListener('scroll', schedule, { passive: true });
		window.addEventListener('resize', handleResize);
		window.addEventListener('scrollend', handleScrollEnd);
		document.addEventListener('scrollend', handleScrollEnd);
		window.addEventListener('wheel', releaseLock, { passive: true });
		window.addEventListener('touchmove', releaseLock, { passive: true });
		window.addEventListener('keydown', releaseLock);

		const viewport = window.visualViewport;
		if (viewport) {
			viewport.addEventListener('resize', handleResize);
		}

		let observer = null;
		const observed = [
			document.querySelector('[data-testid="guide-content"]'),
			guideAppBar(),
			document.getElementById(ADMIN_BAR_ID),
			document.documentElement,
		].filter(Boolean);
		if (typeof ResizeObserver === 'function' && observed.length > 0) {
			observer = new ResizeObserver(schedule);
			observed.forEach((element) => observer.observe(element));
		}

		return () => {
			window.removeEventListener('scroll', schedule);
			window.removeEventListener('resize', handleResize);
			window.removeEventListener('scrollend', handleScrollEnd);
			document.removeEventListener('scrollend', handleScrollEnd);
			window.removeEventListener('wheel', releaseLock);
			window.removeEventListener('touchmove', releaseLock);
			window.removeEventListener('keydown', releaseLock);
			if (viewport) {
				viewport.removeEventListener('resize', handleResize);
			}
			if (observer) {
				observer.disconnect();
			}
			if (frame) {
				cancelRaf(frame);
			}
		};
	}, []);

	// IMPORTANT: the admin panel is mounted inside a HashRouter. Anchor
	// `href="#id"` links would be interpreted as routes and navigate away
	// from the guide, so every table-of-contents entry scrolls the section
	// into view programmatically instead of changing the URL.
	//
	// The heading is positioned on the effective reading line the sticky app
	// bar will expose after scrolling, so the entry that was clicked is also
	// the entry that ends up highlighted. `scrollIntoView` is deliberately not
	// used here: it honours the CSS `scroll-margin-top` (needed for the sticky
	// header) and can stop a few pixels below that line, which used to leave
	// the previous entry highlighted.
	const scrollToSection = (id) => {
		setActiveId(id);
		const element = document.getElementById(guideSectionDomId(id));
		if (!element) {
			scrollLockRef.current = null;
			return;
		}
		const token = ++navigationTokenRef.current;
		scrollLockRef.current = { id, target: null };
		// Defer the actual scroll: when triggered from the mobile Select, MUI
		// invokes onChange before closing the menu and restoring focus to the
		// select. That focus restoration scrolls the page back to the top if we
		// start scrolling while the menu is still open. Measuring the target
		// inside the deferred callback also uses the post-menu geometry.
		window.setTimeout(() => {
			if (navigationTokenRef.current !== token) {
				return;
			}
			const target = guideSectionTarget(element);
			if (Math.abs(window.scrollY - target) <= 1) {
				if (scrollLockRef.current && scrollLockRef.current.id === id) {
					scrollLockRef.current = null;
				}
				return;
			}
			scrollLockRef.current = { id, target };
			window.scrollTo({ top: target, behavior: 'smooth' });
		}, 0);
	};

	// "Back to top" means the top of the PAGE, not the heading of the first
	// section (that heading sits below the page title, so aligning it on the
	// reading line left the page scrolled down by the height of the header).
	const scrollToTop = () => {
		setActiveId(GUIDE_SECTIONS[0]);
		navigationTokenRef.current += 1;
		if (window.scrollY <= 1) {
			scrollLockRef.current = null;
			return;
		}
		scrollLockRef.current = { id: GUIDE_SECTIONS[0], target: 0 };
		window.scrollTo({ top: 0, behavior: 'smooth' });
	};

	const tocList = () => (
		<List sx={{ px: 1, py: 1 }} data-testid="guide-toc">
			{sections.map((section, index) => {
				const selected = section.id === activeId;
				return (
					<ListItemButton
						key={section.id}
						selected={selected}
						onClick={() => scrollToSection(section.id)}
						aria-current={selected ? 'true' : undefined}
						data-testid={`guide-toc-${section.id}`}
						sx={{
							borderRadius: 2,
							mb: 0.25,
							py: 0.75,
							'&.Mui-selected': { backgroundColor: 'rgba(15,118,110,0.10)' },
						}}
					>
						<ListItemText
							primary={`${index + 1}. ${section.title}`}
							primaryTypographyProps={{
								fontSize: 14,
								fontWeight: selected ? 700 : 500,
								color: selected ? 'primary.main' : 'text.primary',
							}}
						/>
					</ListItemButton>
				);
			})}
		</List>
	);

	return (
		<Box>
			<PageHeader title={t('guide.title')} description={t('guide.description')} />

			<Grid container spacing={3}>
				{/* Table of contents - sticky beside the content on medium and
				    larger screens, collapsed into a jump menu on small ones. */}
				<Grid size={{ xs: 12, md: 3 }}>
					<Paper
						variant="outlined"
						data-testid="guide-sidebar"
						sx={{
							display: { xs: 'none', md: 'block' },
							position: 'sticky',
							top: `calc(${ADMIN_BAR_OFFSET} + 88px)`,
							maxHeight: `calc(100vh - ${ADMIN_BAR_OFFSET} - 112px)`,
							overflowY: 'auto',
							p: 1.5,
						}}
					>
						<Stack direction="row" spacing={1} alignItems="center" sx={{ px: 1, pb: 1 }}>
							<MenuBookOutlined fontSize="small" sx={{ color: 'text.secondary' }} />
							<Typography variant="subtitle2">{t('guide.toc')}</Typography>
						</Stack>
						<Divider sx={{ mb: 1 }} />
						{tocList()}
						<Divider sx={{ mt: 1 }} />
						<Button
							fullWidth
							size="small"
							startIcon={<ArrowUpward />}
							onClick={scrollToTop}
							sx={{ mt: 1, justifyContent: 'flex-start' }}
							data-testid="guide-back-to-top"
						>
							{t('guide.backToTop')}
						</Button>
					</Paper>

					<TextField
						select
						fullWidth
						size="small"
						label={t('guide.jumpToSection')}
						value={GUIDE_SECTIONS.includes(activeId) ? activeId : GUIDE_SECTIONS[0]}
						onChange={(event) => scrollToSection(event.target.value)}
						inputProps={{ 'data-testid': 'guide-toc-select' }}
						SelectProps={{
							MenuProps: { disableScrollLock: true, transitionDuration: 0 },
						}}
						sx={{ display: { xs: 'block', md: 'none' } }}
					>
						{sections.map((section, index) => (
							<MenuItem key={section.id} value={section.id}>
								{`${index + 1}. ${section.title}`}
							</MenuItem>
						))}
					</TextField>
				</Grid>

				<Grid size={{ xs: 12, md: 9 }}>
					<Stack spacing={3} data-testid="guide-content">
						{sections.map((section) => (
							<Paper
								key={section.id}
								id={guideSectionDomId(section.id)}
								data-guide-section={section.id}
								data-testid={`guide-section-${section.id}`}
								variant="outlined"
								component="section"
								aria-labelledby={`${guideSectionDomId(section.id)}-title`}
								sx={{ p: { xs: 2, md: 3 }, scrollMarginTop: SECTION_SCROLL_MARGIN }}
							>
								<Typography
									variant="h5"
									component="h2"
									id={`${guideSectionDomId(section.id)}-title`}
									sx={{ mb: 1 }}
								>
									{section.title}
								</Typography>

								<Typography variant="body1" sx={{ color: 'text.secondary', mb: 2 }}>
									{section.purpose}
								</Typography>

								{section.controls.length > 0 && (
									<Box sx={{ mb: 2 }}>
										<Typography variant="subtitle2" sx={{ mb: 0.5 }}>
											{t('guide.controlsTitle')}
										</Typography>
										<Box component="ul" sx={{ m: 0, pl: 2.5, '& li': { mb: 0.5 } }}>
											{section.controls.map((item, index) => (
												<Typography
													component="li"
													variant="body2"
													key={`${section.id}-control-${index}`}
												>
													{item}
												</Typography>
											))}
										</Box>
									</Box>
								)}

								{section.steps.length > 0 && (
									<Box>
										<Typography variant="subtitle2" sx={{ mb: 0.5 }}>
											{t('guide.stepsTitle')}
										</Typography>
										<Box component="ol" sx={{ m: 0, pl: 2.5, '& li': { mb: 0.5 } }}>
											{section.steps.map((step, index) => (
												<Typography
													component="li"
													variant="body2"
													key={`${section.id}-step-${index}`}
												>
													{step}
												</Typography>
											))}
										</Box>
									</Box>
								)}

								{section.screenshots.map((screenshot) => (
									<GuideScreenshot
										key={screenshot.file}
										name={screenshot.file}
										caption={screenshot.caption}
									/>
								))}

								{section.note && (
									<Alert severity="info" sx={{ mt: 2 }} data-testid={`guide-note-${section.id}`}>
										{section.note}
									</Alert>
								)}
							</Paper>
						))}
					</Stack>

					{/* Same "back to top" affordance for small screens, where the
					    sticky sidebar is not rendered. */}
					<Box sx={{ mt: 2, display: { xs: 'flex', md: 'none' }, justifyContent: 'center' }}>
						<Button
							size="small"
							startIcon={<ArrowUpward />}
							onClick={scrollToTop}
							data-testid="guide-back-to-top-mobile"
						>
							{t('guide.backToTop')}
						</Button>
					</Box>
				</Grid>
			</Grid>
		</Box>
	);
}
