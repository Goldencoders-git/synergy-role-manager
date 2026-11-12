const { defineConfig } = require('cypress');

module.exports = defineConfig({
	// ---------------------------------------------------------------------
	// E2E testing: runs against a real, running WordPress site with the
	// plugin installed and activated.
	// ---------------------------------------------------------------------
	e2e: {
		baseUrl: null,
		specPattern: 'cypress/e2e/**/*.cy.js',
		supportFile: 'cypress/support/e2e.js',
		viewportWidth: 1440,
		viewportHeight: 900,
		defaultCommandTimeout: 8000,
		requestTimeout: 10000,
		responseTimeout: 15000,
		video: false,
		screenshotOnRunFailure: true,
		retries: {
			runMode: 2,
			openMode: 0,
		},
		env: {
			wpAdminUser: 'admin',
			wpAdminPassword: 'admin',
			APP_URL: 'http://projects.test',
			// Base path of the plugin's admin page, as registered in
			// AdminMenu.php (menu_slug). Update if you changed the slug.
			pluginAdminSlug: 'admin.php?page=advanced-role-manager',
			// REST namespace, must match RestServer::NAMESPACE_V1.
			restNamespace: 'advanced-role-manager/v1',
		},
		setupNodeEvents(on, config) {
			// Reserved for future custom tasks (e.g. direct DB resets between
			// test runs via a WP-CLI task). Intentionally minimal for now.
			// NOTE: the local proxy bypass for projects.test is applied by
			// cypress/run-e2e-with-proxy-bypass.js (npm run test:e2e), because
			// the Cypress networking layer reads proxy environment variables
			// when the Electron main process boots -- long before this config
			// file is loaded.
			return config;
		},
		allowCypressEnv: false,
	},

	// ---------------------------------------------------------------------
	// Component testing: mounts individual React components in isolation,
	// using the same Webpack config the plugin itself builds with, so no
	// running WordPress instance is required for this layer at all.
	// ---------------------------------------------------------------------
	component: {
		specPattern: 'cypress/component/**/*.cy.js',
		supportFile: 'cypress/support/component.js',
		devServer: {
			framework: 'react',
			bundler: 'webpack',
			webpackConfig: require('./cypress/webpack.cypress.config.js'),
		},
		viewportWidth: 1024,
		viewportHeight: 768,
		video: false,
		allowCypressEnv: false,
	},
});
