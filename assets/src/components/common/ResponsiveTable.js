import React from 'react';
import { TableContainer } from '@mui/material';

/**
 * Horizontal scroll container for the plugin's data tables.
 *
 * Why this exists: every table used to be rendered directly inside a MUI
 * `Paper`. A `<Table>` without a scroll container is `width: 100%` inside a
 * block whose width is the page column, so on a narrow viewport (mobile, or a
 * browser window at 768 px) the browser either squeezed the columns until
 * their content clipped, or let unbreakable content (monospace role/capability
 * keys, IP addresses, dates) push the table wider than the Paper - which made
 * the whole admin page scroll sideways instead of just the table.
 *
 * The contract this wrapper encodes:
 *
 *   1. `minWidth` is applied to the inner `<table>`, so columns keep a usable
 *      width instead of collapsing. Every column keeps its own width and stays
 *      reachable by scrolling; nothing is hidden to make a narrow screen fit.
 *   2. The scroll is confined to this container (`overflow-x: auto`), never the
 *      application viewport - MUI's TableContainer is already `overflow-x:
 *      auto`, and `maxWidth: 100%` keeps it from growing past its column.
 *   3. Touch scrolling works (`-webkit-overflow-scrolling: touch`, plus the
 *      native overflow scrolling every current mobile browser uses).
 *   4. RTL/LTR both work without extra rules: overflow scrolling follows the
 *      element's own direction, which the shell sets from the WordPress admin
 *      language, so a Persian admin scrolls from the right edge (the start
 *      side) exactly like a native RTL table.
 *   5. The container is keyboard reachable (`tabIndex={0}` + `role="region"` +
 *      an accessible name), which is the standard way to make a scrollable
 *      region operable without a mouse.
 *
 * The Matrix page keeps its MUI `DataGrid`, which already scrolls inside its
 * own virtual scroller (`.MuiDataGrid-virtualScroller`); that grid is the
 * reference behaviour these wrappers reproduce for plain tables.
 *
 * @param {object} props
 * @param {React.ReactNode} props.children The `<Table>` to make scrollable.
 * @param {number} props.minWidth Minimum width of the table, in CSS pixels.
 * @param {string} [props.label] Accessible name for the scroll region.
 * @param {object} [props.sx] Extra styles for the container.
 */
export default function ResponsiveTable({ children, minWidth, label, sx, ...rest }) {
	return (
		<TableContainer
			role="region"
			aria-label={label}
			tabIndex={0}			sx={{
				width: '100%',
				maxWidth: '100%',
				overflowX: 'auto',
				// Published for the layout tests: the minimum width this table
				// refuses to go below, so "was it squeezed?" is measurable.
				'--arm-table-min-width': `${minWidth}px`,
				// Momentum scrolling on iOS/Android.
				WebkitOverflowScrolling: 'touch',
				// A visible focus ring: this element is a scrollable region, so
				// it is operable from the keyboard.
				'&:focus-visible': {
					outline: (theme) => `2px solid ${theme.palette.primary.main}`,
					outlineOffset: -2,
				},
				'& > .MuiTable-root': {
					minWidth,
				},
				// Horizontal scrollbar stays a normal size on desktop, where it
				// is the only hint that more columns exist.
				'&::-webkit-scrollbar': { height: 8 },
				'&::-webkit-scrollbar-thumb': {
					backgroundColor: (theme) => theme.palette.action.disabled,
					borderRadius: 4,
				},
				...sx,
			}}
			{...rest}
		>
			{children}
		</TableContainer>
	);
}
