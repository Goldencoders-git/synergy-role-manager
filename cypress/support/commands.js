// ---------------------------------------------------------------------------
// Non-sensitive plugin configuration. These never change at runtime and
// don't need to flow through Cypress.env()/cy.env() at all - using plain
// constants here avoids the deprecated Cypress.env() API entirely for
// values that were never sensitive in the first place.
//
// If you ever rename the plugin's admin page slug or REST namespace, update
// these two constants to match.
// ---------------------------------------------------------------------------
const PLUGIN_ADMIN_SLUG = 'admin.php?page=synergy-role-manager';
const REST_NAMESPACE = 'synergy-role-manager/v1';

// ---------------------------------------------------------------------------
// loginAsAdmin: logs into wp-admin once per spec run and caches the
// resulting session (cookies + localStorage) via cy.session(), so repeated
// calls across multiple tests in the same run do NOT repeat the full
// login form submission - only the first call actually POSTs credentials.
//
// Credentials are read via cy.env() (not the deprecated Cypress.env()),
// since cy.env() does NOT hydrate values into the browser/AUT context -
// the correct, safer choice for sensitive values like a real admin
// password.
// ---------------------------------------------------------------------------
Cypress.Commands.add('loginAsAdmin', () => {
	cy.session(
		'wp-admin-session',
		() => {
			cy.env(['wpAdminUser', 'wpAdminPassword']).then(({ wpAdminUser, wpAdminPassword }) => {
				cy.visit(`http://projects.test/wp-login.php`);
				// Values are written into the fields via the DOM instead of
				// keystroke simulation (.type()). Measured evidence on this
				// Persian/RTL wp-login page: under Cypress 15 the first
				// keystrokes of .type() were intermittently swallowed inside
				// the AUT, so WordPress received 'min'/'dmin' instead of
				// 'admin' ("username not registered" login errors captured in
				// the diagnostics). Setting the DOM values directly is
				// deterministic: the native form submission serializes the
				// current field values and wp-login.php needs no input events.
				cy.get('#user_login').clear().invoke('val', wpAdminUser);
				cy.get('#user_pass').clear().invoke('val', wpAdminPassword, { log: false });
				cy.get('#wp-submit').click();
			});
			// Confirms the login actually succeeded before caching the session -
			// if this fails, cy.session() will correctly retry/recreate it
			// instead of caching a broken/logged-out state.
			cy.url().should('include', '/wp-admin/');
		},
		{
			validate: () => {
				// Confirms the cached session is still valid by requesting the
				// plugin's own admin page. If the session expired, WordPress
				// transparently serves the login form instead (redirecting),
				// so we check the final response body does NOT contain the
				// login form's distinctive id - a reliable signal regardless
				// of how redirects are reported across Cypress versions.
				cy.request({
					url: `http://projects.test/wp-admin/${PLUGIN_ADMIN_SLUG}`,
					failOnStatusCode: false,
				}).then((response) => {
					expect(response.body).not.to.include('id="loginform"');
				});
				// cy.request({
				// 	url: `http://projects.test/wp-admin/${PLUGIN_ADMIN_SLUG}`,
				// 	failOnStatusCode: false,
				// 	followRedirect: false,
				// }).then((response) => {
				// 	cy.log(`SESSION CHECK STATUS: ${response.status}`);
				// 	cy.log(`SESSION CHECK LOCATION: ${response.headers.location || 'none'}`);
				// 	cy.log(`SESSION CHECK CONTENT-TYPE: ${response.headers['content-type'] || 'none'}`);
				// 	cy.log(`SESSION CHECK BODY: ${String(response.body).slice(0, 500)}`);
				// });
			},
		}
	);
});

// ---------------------------------------------------------------------------
// wpAdminLocale: switches the WordPress admin language of the test user.
//
// The plugin used to ship its own language switch; it no longer does, because
// WordPress' admin language is the single source of truth for the panel's
// language AND text direction. So the Persian/English matrix has to be driven
// the way an administrator drives it - through WordPress.
//
// `''` means "site default", which on this install is Persian (fa_IR);
// `en_US` is English. The Cypress task (cypress.config.js) writes the user
// meta through update_user_meta(), the same field the profile screen writes.
// The plugin page must be reloaded afterwards: ARM_CONFIG, the locale and the
// direction are baked into the page on the server.
// ---------------------------------------------------------------------------
Cypress.Commands.add('wpAdminLocale', (locale) => {
	// The test user matches cypress.config.js env.wpAdminUser.
	cy.task('setWpUserLocale', { login: 'admin', locale }).should('eq', locale);
});

// ---------------------------------------------------------------------------
// visitPluginPage: navigates directly to one of the plugin's React-rendered
// admin tabs (Dashboard, Roles, Matrix, Attribution, Audit, Rules,
// Settings), waiting for the #arm-root mount point to actually render
// content before tests proceed (since the page is a SPA, not a fresh
// server-rendered page per route).
//
// The unique `cypressreload` query parameter forces cy.visit() to perform
// a REAL page load every call, even when the browser is already on this
// admin page at the same hash: a same-URL/hash-only navigation reuses the
// mounted SPA (and its in-memory store) and therefore risks presenting
// STALE data instead of the current server state. With a fresh boot each
// time, every page (re)fetches from the REST API, so tests that "reload
// and verify persistence" genuinely read the server.
// ---------------------------------------------------------------------------
let pluginPageVisitCounter = 0;

Cypress.Commands.add('visitPluginPage', (hash = '') => {
	pluginPageVisitCounter += 1;
	cy.visit(
		`http://projects.test/wp-admin/${PLUGIN_ADMIN_SLUG}&cypressreload=${pluginPageVisitCounter}${hash}`
	);
	cy.get('#arm-root', { timeout: 15000 }).should('exist');
	// Wait for the React app to actually paint something inside the root,
	// not just for the empty mount div to exist in the DOM.
	cy.get('#arm-root').children().should('have.length.greaterThan', 0);
});

// ---------------------------------------------------------------------------
// restRequest: a thin wrapper around cy.request() that automatically targets
// the plugin's REST namespace and attaches a WP REST nonce, for tests that
// want to seed or verify backend state directly instead of only driving the
// UI.
//
// Nonce sourcing is state-independent: if the AUT already sits on the
// plugin page (a previous visitPluginPage), the nonce is read from
// window.ARM_CONFIG as the SPA itself does. Between tests (and before the
// first visit) the AUT is about:blank, where ARM_CONFIG does not exist --
// in that case the plugin's admin page is fetched directly via cy.request()
// (cookies authenticate; the fetched HTML is never executed) and the
// freshly-issued REST nonce is extracted from the inline ARM_CONFIG
// bootstrap JSON. Without this, REST calls made BEFORE the first page visit
// would fail with 401 rest_forbidden (cookie-authenticated REST requires
// the nonce), which earlier made spec-side seeding silently impossible.
// ---------------------------------------------------------------------------
// resolveArmRestNonce: shared nonce sourcing used by both restRequest (plugin
// namespace) and coreRestRequest (core wp/v2 namespace). A wp_rest nonce is
// valid for the whole REST API, not just the plugin's own routes, so the
// extraction logic is identical for both.
//
// State independence: if the AUT already sits on the plugin page the nonce is
// read from window.ARM_CONFIG as the SPA itself does. Between tests (and
// before the first visit) the AUT is about:blank, where ARM_CONFIG does not
// exist -- in that case the plugin's admin page is fetched directly via
// cy.request() (cookies authenticate; the fetched HTML is never executed) and
// the freshly-issued REST nonce is extracted from the inline ARM_CONFIG
// bootstrap JSON. Without this, REST calls made BEFORE the first page visit
// would fail with 401 rest_forbidden (cookie-authenticated REST requires the
// nonce), which earlier made spec-side seeding silently impossible.
// ---------------------------------------------------------------------------
const resolveArmRestNonce = () =>
	cy.window().then((win) => {
		const nonce = win.ARM_CONFIG?.nonce;
		if (nonce) {
			return cy.wrap(nonce);
		}
		return cy
			.request({
				url: `http://projects.test/wp-admin/${PLUGIN_ADMIN_SLUG}`,
				failOnStatusCode: false,
			})
			.then((page) => {
				// The REST nonce lives inside the ARM_CONFIG bootstrap object
				// (wp_localize_script). Other "nonce" strings also appear in
				// the admin HTML (e.g. heartbeatSettings) with a DIFFERENT
				// action, so the extraction must be scoped to the
				// ARM_CONFIG window only -- grabbing the first "nonce" in
				// the whole document is wrong (bug caught in verification:
				// the heartbeat nonce authenticates nothing).
				const body = String(page.body || '');
				const cfgIndex = body.indexOf('ARM_CONFIG');
				const cfgWindow = cfgIndex === -1 ? '' : body.slice(cfgIndex, cfgIndex + 600);
				const match = /"nonce":"([a-f0-9]{10})"/.exec(cfgWindow);
				return cy.wrap(match ? match[1] : null);
			});
	});

Cypress.Commands.add('restRequest', (method, path, body) => {
	const sendRequest = (nonce) =>
		cy.request({
			method,
			url: `http://projects.test/wp-json/${REST_NAMESPACE}${path}`,
			body,
			headers: nonce ? { 'X-WP-Nonce': nonce } : undefined,
			failOnStatusCode: false,
		});

	return resolveArmRestNonce().then((nonce) => sendRequest(nonce));
});

// coreRestRequest: same nonce/auth contract as restRequest but targeting
// CORE REST routes (e.g. /wp/v2/users) instead of the plugin namespace.
// Needed for fixtures that legitimately require core APIs (such as creating
// a disposable fixture user); the plugin namespace cannot host those.
Cypress.Commands.add('coreRestRequest', (method, path, body) => {
	const sendRequest = (nonce) =>
		cy.request({
			method,
			url: `http://projects.test/wp-json${path}`,
			body,
			headers: nonce ? { 'X-WP-Nonce': nonce } : undefined,
			failOnStatusCode: false,
		});

	return resolveArmRestNonce().then((nonce) => sendRequest(nonce));
});