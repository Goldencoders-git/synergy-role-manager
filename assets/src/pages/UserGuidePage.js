import React, { useEffect, useMemo, useState } from 'react';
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
	'attribution',
	'audit',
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
// bottom edge of the sticky app bar, because that bar - WordPress' admin bar
// plus the plugin's own header - is what actually covers the top of the
// viewport, and its height varies with the admin bar's presence, the language
// and browser zoom. A hard-coded constant below the real header made the
// highlight stay on the previous entry after jumping from the contents list.
const DEFAULT_READING_LINE = 140;
const READING_LINE_GAP = 20;

function guideReadingLine() {
	const bar =
		document.querySelector('#arm-root .MuiAppBar-root') ||
		document.querySelector('.MuiAppBar-root');
	const bottom = bar ? bar.getBoundingClientRect().bottom : 0;
	return bottom > 0 ? Math.round(bottom + READING_LINE_GAP) : DEFAULT_READING_LINE;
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
			let current = GUIDE_SECTIONS[0];
			const readingLine = guideReadingLine();

			GUIDE_SECTIONS.forEach((id) => {
				const element = document.getElementById(guideSectionDomId(id));
				if (element && Math.round(element.getBoundingClientRect().top) - readingLine <= 0) {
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

		update();
		window.addEventListener('scroll', schedule, { passive: true });
		window.addEventListener('resize', schedule);

		return () => {
			window.removeEventListener('scroll', schedule);
			window.removeEventListener('resize', schedule);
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
	// The heading is positioned EXACTLY on the reading line used by the scroll
	// spy above, so the entry that was clicked is also the entry that ends up
	// highlighted. `scrollIntoView` is deliberately not used here: it honours
	// the CSS `scroll-margin-top` (needed for the sticky header) and can stop
	// a few pixels below that line, which used to leave the previous entry
	// highlighted.
	const scrollToSection = (id) => {
		setActiveId(id);
		const element = document.getElementById(guideSectionDomId(id));
		if (!element) {
			return;
		}
		const target = Math.round(
			window.scrollY + element.getBoundingClientRect().top - guideReadingLine()
		);
		window.scrollTo({ top: Math.max(0, target), behavior: 'smooth' });
	};

	// "Back to top" means the top of the PAGE, not the heading of the first
	// section (that heading sits below the page title, so aligning it on the
	// reading line left the page scrolled down by the height of the header).
	const scrollToTop = () => {
		setActiveId(GUIDE_SECTIONS[0]);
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
						value={activeId}
						onChange={(event) => scrollToSection(event.target.value)}
						inputProps={{ 'data-testid': 'guide-toc-select' }}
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
											{section.controls.map((item) => (
												<Typography component="li" variant="body2" key={item}>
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
											{section.steps.map((step) => (
												<Typography component="li" variant="body2" key={step}>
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
