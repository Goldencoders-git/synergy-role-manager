import { createAppTheme } from '../../assets/src/theme/theme';

/**
 * F-01: plugin modal/overlay layers must sit above WordPress' fixed admin
 * menu (#adminmenuwrap, z-index 9990) while remaining below the WordPress
 * admin bar (#wpadminbar, z-index 99999). Assert the shared theme contract
 * rather than a one-off dialog override.
 */
describe('MUI overlay stacking against WordPress admin chrome', () => {
	it('keeps dialogs/popovers above the admin menu and below the admin bar', () => {
		['rtl', 'ltr'].forEach((direction) => {
			const theme = createAppTheme(direction);

			expect(theme.zIndex.modal, `${direction} modal`).to.be.greaterThan(9990);
			expect(theme.zIndex.modal, `${direction} modal stays below WP admin bar`).to.be.lessThan(99999);
			expect(theme.zIndex.tooltip, `${direction} tooltip above dialog`).to.be.greaterThan(theme.zIndex.modal);
			expect(theme.zIndex.snackbar, `${direction} snackbar above dialog`).to.be.greaterThan(theme.zIndex.modal);
			expect(theme.zIndex.tooltip, `${direction} tooltip above snackbar`).to.be.greaterThan(theme.zIndex.snackbar);
		});
	});
});
