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
	ToggleButtonGroup,
	ToggleButton,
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
	Menu as MenuIcon,
	Shield as ShieldIcon,
} from '@mui/icons-material';
import { Routes, Route, useNavigate, useLocation } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { useLanguage } from '../../contexts/LanguageContext';

import DashboardPage from '../../pages/DashboardPage';
import MatrixPage from '../../pages/MatrixPage';
import RolesPage from '../../pages/RolesPage';
import AttributionPage from '../../pages/AttributionPage';
import AuditPage from '../../pages/AuditPage';
import RulesPage from '../../pages/RulesPage';
import SettingsPage from '../../pages/SettingsPage';

const DRAWER_WIDTH = 250;

const navItems = [
	{ path: '/', labelKey: 'nav.dashboard', icon: DashboardIcon },
	{ path: '/matrix', labelKey: 'nav.matrix', icon: MatrixIcon },
	{ path: '/roles', labelKey: 'nav.roles', icon: RolesIcon },
	{ path: '/attribution', labelKey: 'nav.attribution', icon: AttributionIcon },
	{ path: '/audit', labelKey: 'nav.audit', icon: AuditIcon },
	{ path: '/rules', labelKey: 'nav.rules', icon: RulesIcon },
	{ path: '/settings', labelKey: 'nav.settings', icon: SettingsIcon },
];

export default function AppLayout() {
	const { t } = useTranslation();
	const { language, setLanguage } = useLanguage();
	const navigate = useNavigate();
	const location = useLocation();
	const [mobileOpen, setMobileOpen] = useState(false);
	const { direction } = useLanguage();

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
				{navItems.map(({ path, labelKey, icon: Icon }) => {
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
						</ListItemButton>
					);
				})}
			</List>
			<Box sx={{ p: 2 }}>
				<ToggleButtonGroup
					size="small"
					value={language}
					exclusive
					fullWidth
					onChange={(_, value) => value && setLanguage(value)}
					data-testid="language-toggle"
				>
					<ToggleButton value="fa" data-testid="language-toggle-fa">فارسی</ToggleButton>
					<ToggleButton value="en" data-testid="language-toggle-en">English</ToggleButton>
				</ToggleButtonGroup>
			</Box>
		</Box>
	);

	return (
		<Box sx={{ display: 'flex', flexDirection: 'column' }}>
			<AppBar
				position="sticky"
				sx={{
					// F-RTL-2: the native WordPress admin bar (#wpadminbar) is
					// position: fixed with z-index 99999, so a bar pinned to
					// the viewport top would sit underneath it. position:
					// sticky keeps the bar in the plugin's own scroll context
					// and anchors to the container WordPress already sized
					// around its menu (correct in LTR/RTL, any menu state, and
					// when the admin bar is absent: the var falls back to 0px).
					top: 'var(--wp-admin--admin-bar--height, 0px)',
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
					<Typography variant="h6" noWrap component="div">
						{navItems.find((n) => n.path === location.pathname)
							? t('app.title') + " - " + t(navItems.find((n) => n.path === location.pathname).labelKey)
							: t('app.title')}
					</Typography>
				</Toolbar>
			</AppBar>

			<Box sx={{ display: 'flex', flexDirection: 'row', minWidth: 0 }}>
				<Drawer
					variant="temporary"
					open={mobileOpen}
					onClose={() => setMobileOpen(false)}
					anchor={direction === 'rtl' ? 'right' : 'left'}
					ModalProps={{ keepMounted: true }}
					sx={{
						display: { xs: 'block', md: 'none' },
						// Keep paper below the WP admin bar when fixed-positioned.
						'& .MuiDrawer-paper': {
							width: DRAWER_WIDTH,
							top: 'var(--wp-admin--admin-bar--height, 0px)',
							height: 'calc(100% - var(--wp-admin--admin-bar--height, 0px))',
						},
					}}
				>
					{drawerContent}
				</Drawer>

				<Drawer
					variant="permanent"
					sx={{
						display: { xs: 'none', md: 'block' },
						'& .MuiDrawer-paper': {
							width: DRAWER_WIDTH,
							boxSizing: 'border-box',
							position: 'sticky',
							top: 'var(--wp-admin--admin-bar--height, 0px)',
							height: 'calc(100vh - var(--wp-admin--admin-bar--height, 0px))',
						},
					}}
				>
					{drawerContent}
				</Drawer>

				<Box
					component="main"
					sx={{
						// Single source of truth for content width: let flexbox
						// reserve space around the permanent drawer. No parallel
						// calc widths / inline margins that can drift apart between
						// LTR/RTL, admin-bar presence, or menu states.
						flexGrow: 1,
						minWidth: 0,
						p: 3,
					}}
				>
					<Routes>
						<Route path="/" element={<DashboardPage />} />
						<Route path="/matrix" element={<MatrixPage />} />
						<Route path="/roles" element={<RolesPage />} />
						<Route path="/attribution" element={<AttributionPage />} />
						<Route path="/audit" element={<AuditPage />} />
						<Route path="/rules" element={<RulesPage />} />
						<Route path="/settings" element={<SettingsPage />} />
					</Routes>
				</Box>
			</Box>
		</Box>
	);
}
