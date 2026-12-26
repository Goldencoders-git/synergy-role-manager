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
		// This local install answers each request in ~15 s (Xdebug is enabled
		// for Apache on this machine, see docs/ROLE_LIFECYCLE_EXPIRY.md), so
		// the stock timeouts expired before WordPress replied. These are
		// transport timeouts only: no assertion is relaxed.
		defaultCommandTimeout: 20000,
		requestTimeout: 60000,
		responseTimeout: 60000,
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
			pluginAdminSlug: 'admin.php?page=synergy-role-manager',
			// REST namespace, must match RestServer::NAMESPACE_V1.
			restNamespace: 'synergy-role-manager/v1',
		},
		setupNodeEvents(on, config) {
			// -----------------------------------------------------------------
			// WordPress admin language (test-only bridge)
			// -----------------------------------------------------------------
			// The plugin no longer has a language switch: the WordPress admin
			// language is the single source of truth. The profile screen cannot
			// produce "English" on a Persian install (WordPress maps en_US to the
			// site default, which is Persian here), so the E2E suite writes the
			// same user meta the profile form writes - through WordPress' own API
			// (update_user_meta), from a short PHP CLI call that boots wp-load.
			// Nothing in the plugin or the site's options is touched, and each
			// spec restores the locale it found.
			const path = require('path');
			const { execFile } = require('child_process');
			const wpRoot = path.resolve(__dirname, '../../..');
			const phpBin = process.env.PHP_BIN || 'php';

			// Asynchronous on purpose: a synchronous child process blocks
			// Cypress' own Node event loop, which stops the browser<->server
			// task channel from answering and turns a slow PHP boot into a
			// `cy.task` timeout. Xdebug is disabled for the call because this
			// install runs with it enabled and a debugging client connect can
			// stall a CLI process that has no request to serve.
			const runWp = (code) =>
				new Promise((resolve, reject) => {
					execFile(
						phpBin,
						['-d', 'xdebug.mode=off', '-d', 'display_errors=0', '-r', code],
						{ cwd: wpRoot, encoding: 'utf8', timeout: 30000, maxBuffer: 1024 * 1024 },
						(error, stdout, stderr) => {
							if (error) {
								reject(
									new Error(
										`wp CLI call failed: ${error.message}\n${String(stderr).slice(0, 500)}`
									)
								);
								return;
							}
							resolve(String(stdout).trim());
						}
					);
				});

			const userLookup = (login) =>
				`require 'wp-load.php'; $u = get_user_by('login', ${JSON.stringify(login)});` +
				` if (!$u) { fwrite(STDERR, 'user not found'); exit(1); }`;

			on('task', {
				getWpUserLocale({ login }) {
					return runWp(
						userLookup(login) +
							` echo (string) get_user_meta($u->ID, 'locale', true);`
					);
				},
				setWpUserLocale({ login, locale }) {
					return runWp(
						userLookup(login) +
							` update_user_meta($u->ID, 'locale', ${JSON.stringify(locale)});` +
							` echo (string) get_user_meta($u->ID, 'locale', true);`
					);
				},
			});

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
