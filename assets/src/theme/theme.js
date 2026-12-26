import { createTheme } from '@mui/material/styles';

// ---------------------------------------------------------------------
// Design tokens
// ---------------------------------------------------------------------
// This is an admin security/governance tool, not a marketing surface, so
// the palette leans toward "control room" neutrality with one deliberate
// accent: a deep teal that reads as "trust / verified" rather than the
// default MUI blue. A warm amber is reserved exclusively for attention
// states (unknown attribution, pending changes) so it stays meaningful.
// WordPress' admin menu is fixed with z-index 9990. MUI's stock modal layer
// (1300) and its popovers therefore paint underneath the native menu when
// the dialog is wider than the plugin content column. Keep the plugin's
// modal/overlay layers just above the admin menu (but well below the
// WordPress admin bar, which sits at 99999) instead of escalating every
// component arbitrarily.
const WP_ADMIN_MENU_Z_INDEX = 9990;
const PLUGIN_OVERLAY_Z_INDEX = WP_ADMIN_MENU_Z_INDEX + 10;

const tokens = {
	graphite900: '#15191c', // app shell background
	graphite800: '#1d2226', // surface / paper
	graphite700: '#272d32', // elevated surface, hover
	graphite600: '#3a4148', // borders / dividers
	graphite400: '#717a82', // secondary text
	graphite200: '#c7ccd0', // disabled text on dark
	paperLight: '#ffffff',
	bgLight: '#f4f6f6',
	teal: '#0f766e', // primary accent - "verified / trusted"
	tealLight: '#14b8a6',
	tealDark: '#0a5048',
	amber: '#b45309', // attention accent - "needs review"
	amberLight: '#f59e0b',
	red: '#b91c1c', // destructive
	textPrimaryDark: '#e8ecee',
	textPrimaryLight: '#1a2024',
};

export function createAppTheme(direction = 'rtl') {
	const isRtl = direction === 'rtl';

	return createTheme({
		direction,
		// Keep MUI's overlay layers above WordPress' fixed #adminmenuwrap
		// (z-index 9990) while staying below #wpadminbar (z-index 99999).
		// Snackbar/tooltip are offset from the same base so they remain above
		// dialogs, preserving MUI's relative stacking contract.
		zIndex: {
			modal: PLUGIN_OVERLAY_Z_INDEX,
			snackbar: PLUGIN_OVERLAY_Z_INDEX + 10,
			tooltip: PLUGIN_OVERLAY_Z_INDEX + 20,
		},
		palette: {
			mode: 'light',
			primary: {
				main: tokens.teal,
				light: tokens.tealLight,
				dark: tokens.tealDark,
				contrastText: '#ffffff',
			},
			secondary: {
				main: tokens.graphite700,
				contrastText: '#ffffff',
			},
			warning: {
				main: tokens.amber,
				light: tokens.amberLight,
			},
			error: {
				main: tokens.red,
			},
			background: {
				default: tokens.bgLight,
				paper: tokens.paperLight,
			},
			text: {
				primary: tokens.textPrimaryLight,
				secondary: '#5b6670',
			},
		},
		typography: {
			fontFamily: isRtl
				? "'Vazirmatn', 'Inter', sans-serif"
				: "'Inter', 'Vazirmatn', sans-serif",
			h1: { fontWeight: 700, fontSize: '1.75rem' },
			h2: { fontWeight: 700, fontSize: '1.5rem' },
			h3: { fontWeight: 600, fontSize: '1.25rem' },
			h4: { fontWeight: 600, fontSize: '1.1rem' },
			h5: { fontWeight: 600, fontSize: '1rem' },
			h6: { fontWeight: 600, fontSize: '0.9rem' },
			button: { fontWeight: 600, textTransform: 'none' },
		},
		shape: {
			borderRadius: 8,
		},
		components: {
			MuiInputLabel: {
				styleOverrides: {
					root: {
						...(isRtl && {
							textAlign: 'right',
							'&.MuiInputLabel-outlined.MuiInputLabel-formControl': {
								left: 'auto',
								right: 0,
								transform: 'translate(-5px, 10px) scale(1)',
							},
							'&.MuiInputLabel-outlined.MuiInputLabel-formControl.MuiInputLabel-shrink': {
								left: 'auto',
								right: 0,
								transform: 'translate(0px, -18px) scale(0.75)',
								transformOrigin: 'top right',
							},
						}),
					},
				},
			},
			MuiButton: {
				styleOverrides: {
					root: {
						borderRadius: 8,
						boxShadow: 'none',
					},
					contained: {
						boxShadow: 'none',
						'&:hover': { boxShadow: 'none' },
					},
				},
			},
			MuiPaper: {
				styleOverrides: {
					root: {
						backgroundImage: 'none',
					},
				},
			},
			MuiAppBar: {
				styleOverrides: {
					root: {
						backgroundColor: tokens.graphite900,
						color: tokens.textPrimaryDark,
					},
				},
			},
			MuiDrawer: {
				styleOverrides: {
					paper: {
						backgroundColor: tokens.graphite900,
						color: tokens.textPrimaryDark,
						borderInlineEnd: `1px solid ${tokens.graphite600}`,
					},
				},
			},
			MuiChip: {
				styleOverrides: {
					root: {
						fontWeight: 600,
					},
				},
			},
			MuiTableCell: {
				styleOverrides: {
					head: {
						fontWeight: 700,
						backgroundColor: tokens.bgLight,
					},
				},
			},
		},
	});
}

export default tokens;
