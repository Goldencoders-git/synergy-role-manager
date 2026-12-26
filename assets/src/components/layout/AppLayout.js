import React, { useState } from 'react';
import {
	Box,
	AppBar,
	Toolbar,
	Typography,
	Drawer,
	List,
	ListItemButton,
	ListItemIcon,
	ListItemText,
	IconButton,
	Divider,
} from '@mui/material';
import {
	Dashboard as DashboardIcon,
	GridOn as MatrixIcon,
	AdminPanelSettings as RolesIcon,
	AccountTree as AttributionIcon,
	History as AuditIcon,
	Rule as RulesIcon,
	Settings as SettingsIcon,
	MenuBookOutlined as GuideIcon,
	Schedule as LifecycleIcon,
	Search as InspectorIcon,
	Science as SimulatorIcon,
	Menu as MenuIcon,
	Shield as ShieldIcon,
	LockOutlined as LockIcon,
} from '@mui/icons-material';
import { Routes, Route, useNavigate, useLocation } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { useLanguage } from '../../contexts/LanguageContext';
import { readLicenseState } from '../../licensing';
import useWpAdminChrome, {
	ADMIN_BAR_OFFSET_VAR,
	APP_BAR_ID,
	DRAWER_INSET_VAR,
	FIXED_PROBE_ID,
} from './wpAdminChrome';

import DashboardPage from '../../pages/DashboardPage';
import MatrixPage from '../../pages/MatrixPage';
import RolesPage from '../../pages/RolesPage';
import AttributionPage from '../../pages/AttributionPage';
import AuditPage from '../../pages/AuditPage';
import RulesPage from '../../pages/RulesPage';
import SettingsPage from '../../pages/SettingsPage';
import UserGuidePage from '../../pages/UserGuidePage';
import LifecyclePage from '../../pages/LifecyclePage';
import InspectorPage from '../../pages/InspectorPage';
import SimulatorPage from '../../pages/SimulatorPage';

const DRAWER_WIDTH = 250;

// The bar height is measured from the live WordPress admin bar (see
// wpAdminChrome.js) instead of hard-coded, because WordPress switches that
// bar between fixed (desktop) and absolute (small screens, where it scrolls
// out of view) and hides it entirely for users without the toolbar.
const adminBarTop = `var(${ADMIN_BAR_OFFSET_VAR}, 0px)`;

const navItems = [
	{ path: '/', labelKey: 'nav.dashboard', icon: DashboardIcon },
	{ path: '/matrix', labelKey: 'nav.matrix', icon: MatrixIcon },
	{ path: '/roles', labelKey: 'nav.roles', icon: RolesIcon },
	// Time-limited assignments are a core capability, not a rule and not a
	// License-Protected screen.
	{ path: '/lifecycle', labelKey: 'nav.lifecycle', icon: LifecycleIcon },
	// `pro: true` marks License-Protected screens: the entry stays visible
	// (so the feature is discoverable) and gains a lock indicator instead of
	// disappearing, because a vanished menu entry tells the operator nothing.
	{ path: '/attribution', labelKey: 'nav.attribution', icon: AttributionIcon, pro: true },
	{ path: '/audit', labelKey: 'nav.audit', icon: AuditIcon, pro: true },
	{ path: '/inspector', labelKey: 'nav.inspector', icon: InspectorIcon },
	// The simulator reuses the inspector's diagnostics but adds hypothetical
	// inputs. It is a planning aid, not a License-Protected screen.
	{ path: '/simulator', labelKey: 'nav.simulator', icon: SimulatorIcon },
	{ path: '/rules', labelKey: 'nav.rules', icon: RulesIcon, pro: true },
	{ path: '/settings', labelKey: 'nav.settings', icon: SettingsIcon },
	// The user guide sits last: it documents the pages above it and is only
	// consulted when someone needs help with them.
	{ path: '/guide', labelKey: 'nav.guide', icon: GuideIcon },
];

export default function AppLayout() {
	const { t } = useTranslation();
	const { active: licenseActive } = readLicenseState();
	// Language and direction are WordPress' (see contexts/wpLocale.js). There is
	// no plugin-side language switch: WordPress' admin language decides both
	// the copy and the physical side every element is placed on.
	const { direction } = useLanguage();
	const isRtl = direction === 'rtl';
	const navigate = useNavigate();
	const location = useLocation();
	const [mobileOpen, setMobileOpen] = useState(false);
	// Everything the shell and the portaled mobile drawer need, measured from
	// the live WordPress chrome and the plugin's own top bar in one place.
	const { offset: adminBarOffset, drawerInset, appBarBottom } =
		useWpAdminChrome(direction);

	const drawerContent = (
		<Box sx={{ display: 'flex', flexDirection: 'column', height: '100%' }}>
			<Toolbar sx={{ gap: 1.5, py: 2 }}>
				<ShieldIcon sx={{ color: 'primary.light' }} />
				<Box>
					<Typography variant="subtitle1" sx={{ fontWeight: 700, lineHeight: 1.2 }}>
						{t('app.title')}
					</Typography>
					<Typography variant="caption" sx={{ color: 'grey.500' }}>
						{t('app.subtitle')}
					</Typography>
				</Box>
			</Toolbar>
			<Divider sx={{ borderColor: 'rgba(255,255,255,0.08)' }} />
			<List sx={{ flexGrow: 1, px: 1, py: 1.5 }}>
				{navItems.map(({ path, labelKey, icon: Icon, pro }) => {
					const selected = location.pathname === path;
					return (
						<ListItemButton
							key={path}
							selected={selected}
							onClick={() => {
								navigate(path);
								setMobileOpen(false);
							}}
							sx={{
								borderRadius: 2,
								mb: 0.5,
								color: selected ? 'primary.light' : 'rgba(232,236,238,0.85)',
								'&.Mui-selected': {
									backgroundColor: 'rgba(15,118,110,0.18)',
								},
								'&.Mui-selected:hover': {
									backgroundColor: 'rgba(15,118,110,0.26)',
								},
							}}
						>
							<ListItemIcon sx={{ color: 'inherit', minWidth: 40 }}>
								<Icon fontSize="small" />
							</ListItemIcon>
							<ListItemText
								primary={t(labelKey)}
								primaryTypographyProps={{ fontSize: 14, fontWeight: selected ? 700 : 500 }}
							/>
							{pro && !licenseActive ? (
								<LockIcon
									fontSize="small"
									sx={{ ml: 'auto', opacity: 0.75 }}
									aria-label={t('license.lockedTitle')}
									data-testid={`nav-lock-${path.replace(/\//g, '') || 'home'}`}
								/>
							) : null}
						</ListItemButton>
					);
				})}
			</List>
		</Box>
	);

	const drawerSide = isRtl ? 'right' : 'left';

	return (
		<Box
			dir={direction}
			sx={{
				// The shell is one row: the permanent drawer is a full-height
				// column of its own, and the app bar lives in the content column
				// beside it. That removes the previous geometry, where the bar
				// spanned the whole row and the drawer's paper (z-index 1200)
				// painted over the bar (z-index 1100) as soon as it stuck.
				display: 'flex',
				alignItems: 'stretch',
				// Measured by useWpAdminChrome and consumed by the sticky bar and
				// both drawer papers, so every offset comes from one value.
				[ADMIN_BAR_OFFSET_VAR]: `${adminBarOffset}px`,
			}}
		>
			{/* Fixed-position reference probe (F-RTL-6). Invisible, out of flow and
			    interaction-free: it exists only so wpAdminChrome.js can read the
			    exact edges that the permanent drawer's `left:`/`right:` resolve
			    against, in the same coordinate space as the native menu's
			    getBoundingClientRect(). Reading them instead of `innerWidth` is
			    what keeps the sidebar flush at every zoom level and scrollbar
			    style. It must stay inside this shell (same containing block as the
			    drawer paper) to stay meaningful. */}
			<Box
				id={FIXED_PROBE_ID}
				data-testid={FIXED_PROBE_ID}
				aria-hidden="true"
				sx={{
					position: 'fixed',
					top: 0,
					left: 0,
					right: 0,
					height: 0,
					visibility: 'hidden',
					pointerEvents: 'none',
					zIndex: -1,
				}}
			/>

			{/* Mobile drawer: modal, so it deliberately sits ABOVE the app bar
			    (MUI's modal layer) and dims it while open. */}
			<Drawer
				variant="temporary"
				open={mobileOpen}
				onClose={() => setMobileOpen(false)}
				// The physical side comes from WordPress' direction (RTl admin ->
				// right), never from a translation preference.
				anchor={drawerSide}
				// F-RTL-4: MUI docks a horizontal drawer by its PHYSICAL anchor
				// (the paper gets `paperAnchorRight` -> `right: 0`), but it derives
				// the Slide direction from that same anchor after flipping it once
				// for RTL (Drawer's anchorInvariant -> oppositeDirection). With the
				// physical anchor 'right' the flip yields Slide direction 'right',
				// i.e. the paper started one full viewport to the LEFT and swept
				// across the page (over the RTL scrollbar on the left edge) before
				// landing on the right. The direction is therefore stated here in
				// the same physical terms as the anchor, so the resting position
				// and the opening animation can never disagree. In LTR this is the
				// value MUI already computed ('right'), so LTR is unchanged.
				slotProps={{ transition: { direction: isRtl ? 'left' : 'right' } }}
				// F-RTL-7: the page scrollbar stays visible and usable while the
				// drawer is open. MUI's scroll lock hides the classic scrollbar and
				// compensates with body padding, which both removes the scrollbar
				// from the page and moves the layout viewport out from under the
				// drawer's right edge (the drawer then painted over the strip the
				// scrollbar occupies). Without the lock no layout shifts on open,
				// so the measured boundaries stay correct for the whole
				// transition. Modality is unaffected: the backdrop still blocks
				// interaction and Escape/backdrop-click still close the drawer.
				disableScrollLock
				ModalProps={{ keepMounted: true }}
				sx={{
					display: { xs: 'block', md: 'none' },
					// F-RTL-7: the modal root IS the plugin application's boundary.
					// It already spans the layout viewport (so it stops at the
					// scrollbar, unlike window.innerWidth); paint containment makes it
					// the containing block of the portaled papers and clips them to
					// it. That is what keeps the opening animation inside the shell -
					// its first frames are translated a full drawer width past the
					// right boundary and would otherwise paint over the scrollbar.
					contain: 'paint',
					// The backdrop dims the plugin application, not WordPress' own
					// chrome above it: same band as the drawer itself.
					'& .MuiBackdrop-root': {
						top: `${appBarBottom}px`,
						height: `calc(100vh - ${appBarBottom}px)`,
					},
					'& .MuiDrawer-paper': {
						width: DRAWER_WIDTH,
						// The paper is portaled to <body>, outside the shell's dir
						// attribute, so the direction is set explicitly here too.
						direction,
						// The same measured shell edge the permanent sidebar uses
						// (F-RTL-6), so the drawer's boundary is the plugin's, never
						// the browser viewport's outer edge. Inside the contained
						// modal root this is the distance from the shell's
						// inline-start edge and is 0 when the shell is flush.
						...(isRtl
							? { right: `${drawerInset}px` }
							: { left: `${drawerInset}px` }),
						// Starts where the plugin's own top bar ends, so it never
						// covers that bar (it used to start at the native WordPress
						// admin bar and hide the plugin toolbar underneath it).
						top: `${appBarBottom}px`,
						height: `calc(100vh - ${appBarBottom}px)`,
						// Never wider than the application area it is clipped to.
						maxWidth: '100%',
					},
				}}
			>
				{drawerContent}
			</Drawer>

			<Drawer
				variant="permanent"
				// F-22-R2: state the physical anchor explicitly so MUI emits only
				// that edge's inset (paperAnchorRight in RTL -> `right`, `left:auto`;
				// paperAnchorLeft in LTR -> `left`, `right:auto`). Without it the
				// default paperAnchorLeft keeps `left:0` while the sx rule sets the
				// logical `insetInlineStart` (which maps to `right` in RTL), leaving
				// an over-constrained fixed box that Firefox resolves to the left
				// edge once the inset changes after a modal's scroll lock is
				// released. The drawer side is physical, derived from WordPress'
				// direction, exactly like the temporary drawer above.
				anchor={drawerSide}
				sx={{
					display: { xs: 'none', md: 'block' },
					flexShrink: 0,
					// The paper is pinned to the viewport, so the root has to keep
					// reserving its width in the row for the content column.
					width: DRAWER_WIDTH,
					'& .MuiDrawer-paper': {
						width: DRAWER_WIDTH,
						boxSizing: 'border-box',
						direction,
						// Viewport-pinned instead of sticky: a sticky sider is bounded
						// by its containing block, and WordPress' footer plus
						// #wpbody-content bottom padding sit below the plugin shell -
						// so at the end of a page the sider was dragged up by exactly
						// that leftover space (the audited jump). Fixed also keeps it
						// from ever scrolling under the app bar.
						position: 'fixed',
						// Distance from the viewport edge to the shell, measured in
						// the panel's direction (see wpAdminChrome.js).
						insetInlineStart: `var(${DRAWER_INSET_VAR}, 0px)`,
						top: adminBarTop,
						height: `calc(100vh - ${adminBarOffset}px)`,
						overflowY: 'auto',
						// Stays below the app bar in the stacking order, so a
						// transient overlap (resize, zoom) can never cover it.
						zIndex: (theme) => theme.zIndex.appBar - 1,
					},
				}}
			>
				{drawerContent}
			</Drawer>

			<Box
				sx={{
					// Content column: app bar on top, page content below it. The
					// single flex child owns the remaining width, so no parallel
					// calc widths or inline margins can drift between LTR/RTL.
					display: 'flex',
					flexDirection: 'column',
					flexGrow: 1,
					minWidth: 0,
				}}
			>
				<AppBar
					id={APP_BAR_ID}
					position="sticky"
					sx={{
						// Sticky inside the plugin's own scroll context, anchored to
						// the measured admin bar height: the bar never slides under
						// #wpadminbar, and never keeps an offset once that bar has
						// scrolled away on small screens.
						top: adminBarTop,
						// Stays on MUI's app-bar layer: above the permanent sidebar
						// (set one step below), below the modal drawer and its backdrop
						// (MUI's drawer layer), so the mobile drawer still covers it.
					}}
					elevation={0}
				>
					<Toolbar>
						<IconButton
							color="inherit"
							edge="start"
							aria-label={t('common.menu')}
							onClick={() => setMobileOpen(!mobileOpen)}
							sx={{ display: { md: 'none' }, marginInlineEnd: 2 }}
						>
							<MenuIcon />
						</IconButton>
					<Typography
						variant="h6"
						noWrap
						component="div"
						sx={{ flexGrow: 1, minWidth: 0 }}
					>
						{navItems.find((n) => n.path === location.pathname)
							? t('app.title') + " - " + t(navItems.find((n) => n.path === location.pathname).labelKey)
							: t('app.title')}
					</Typography>
				</Toolbar>
				</AppBar>

				<Box
					component="main"
					sx={{
						flexGrow: 1,
						minWidth: 0,
						// Narrow screens get a slightly tighter gutter; the shell
						// itself is already flush with the viewport there.
						p: { xs: 2, md: 3 },
					}}
				>
					<Routes>
						<Route path="/" element={<DashboardPage />} />
						<Route path="/matrix" element={<MatrixPage />} />
						<Route path="/roles" element={<RolesPage />} />
						<Route path="/lifecycle" element={<LifecyclePage />} />
						<Route path="/inspector" element={<InspectorPage />} />
						<Route path="/simulator" element={<SimulatorPage />} />
						<Route path="/attribution" element={<AttributionPage />} />
						<Route path="/audit" element={<AuditPage />} />
						<Route path="/rules" element={<RulesPage />} />
						<Route path="/settings" element={<SettingsPage />} />
						<Route path="/guide" element={<UserGuidePage />} />
					</Routes>
				</Box>
			</Box>
		</Box>
	);
}
