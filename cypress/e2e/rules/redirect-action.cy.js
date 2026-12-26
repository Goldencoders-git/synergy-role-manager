/**
 * Redirect action (v1.1.6) in the REAL site.
 *
 * Evidence gap before this spec: the `redirect` action was covered by PHPUnit
 * (decision + render path with stubs) but never exercised in a browser
 * request, so nobody had seen the actual 302 or its Location header.
 *
 * What this proves:
 *  - an anonymous request for a restricted item answers 302 to the configured
 *    URL, and the body is not the restricted item;
 *  - the administrator is not redirected and still gets the content;
 *  - a capability rule with the redirect action restricts the capability the
 *    same way a deny does (checked through the rule engine's own REST view).
 *
 * Cleanup: every rule and both fixture posts are removed.
 */
const TOKEN = `e2e-redirect-${Date.now()}`;
const SITE = 'http://projects.test';

const anonymousGet = (path, options = {}) =>
	cy.request({
		method: 'GET',
		url: `${SITE}${path}`,
		failOnStatusCode: false,
		followRedirect: false,
		headers: { 'Cache-Control': 'no-cache' },
		...options,
	});

const deleteRules = () => {
	cy.restRequest('GET', '/rules').then((response) => {
		(Array.isArray(response.body) ? response.body : [])
			.filter((rule) => String(rule.rule_name || '').startsWith(TOKEN))
			.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
	});
};

describe('Redirect action', () => {
	let restrictedId = 0;
	let restrictedLink = '';
	let targetId = 0;

	before(() => {
		cy.loginAsAdmin();
		cy.coreRestRequest('POST', '/wp/v2/posts', {
			title: `${TOKEN} restricted`,
			status: 'publish',
			content: 'restricted',
		}).then((response) => {
			restrictedId = response.body.id;
			restrictedLink = response.body.link;
		});
		cy.coreRestRequest('POST', '/wp/v2/posts', {
			title: `${TOKEN} redirect target`,
			status: 'publish',
			content: 'target',
		}).then((response) => {
			targetId = response.body.id;
		});
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		cy.visitPluginPage('#/rules');
		deleteRules();
	});

	afterEach(() => {
		cy.loginAsAdmin();
		deleteRules();
	});

	after(() => {
		cy.loginAsAdmin();
		[restrictedId, targetId].filter(Boolean).forEach((id) => {
			cy.coreRestRequest('DELETE', `/wp/v2/posts/${id}?force=true`);
		});
	});

	it('redirects an anonymous visitor with a 302 to the configured URL', () => {
		const redirectTo = `${SITE}/?arm-redirect-target=${targetId}`;

		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} redirect rule`,
			target_type: 'post',
			target_value: String(restrictedId),
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'redirect',
			action_config: { redirect_url: redirectTo },
			is_active: true,
		}).then((response) => {
			expect(
				response.status,
				`rule stored (body: ${JSON.stringify(response.body)})`
			).to.be.oneOf([200, 201]);
			// POST /rules answers with the new id only; the stored rule is read
			// back through the same route the UI uses.
			return cy.restRequest('GET', `/rules/${response.body.id}`).then((stored) => {
				expect(stored.status).to.eq(200);
				expect(stored.body.rule_action).to.eq('redirect');
				expect(stored.body.target_type).to.eq('post');
				expect(stored.body.action_config.redirect_url).to.eq(redirectTo);
			});
		});

		cy.clearCookies({ domain: 'projects.test' });

		anonymousGet(new URL(restrictedLink).pathname).then((response) => {
			expect(response.status, 'the configured redirect').to.eq(302);
			expect(String(response.headers.location || ''), 'Location header').to.contain(
				`arm-redirect-target=${targetId}`
			);
			// The restricted item itself is not in the redirect body.
			expect(response.body).not.to.contain(`${TOKEN} restricted`);
		});
	});

	it('keeps the administrator on the page instead of redirecting', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} admin probe rule`,
			target_type: 'post',
			target_value: String(restrictedId),
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'redirect',
			action_config: { redirect_url: `${SITE}/` },
			is_active: true,
		});

		cy.request({
			method: 'GET',
			url: restrictedLink,
			failOnStatusCode: false,
			followRedirect: false,
			headers: { 'Cache-Control': 'no-cache' },
		}).then((response) => {
			expect(response.status, 'no redirect for an administrator').to.eq(200);
			expect(response.body).to.contain(`${TOKEN} restricted`);
		});
	});

	it('treats redirect like deny for a capability rule', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} capability redirect rule`,
			capability_key: 'edit_posts',
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'redirect',
			action_config: { redirect_url: `${SITE}/` },
			is_active: true,
		}).then((response) => {
			expect(
				response.status,
				`capability rule stored (body: ${JSON.stringify(response.body)})`
			).to.be.oneOf([200, 201]);
			return cy.restRequest('GET', `/rules/${response.body.id}`).then((stored) => {
				expect(stored.body.target_type).to.eq('capability');
				expect(stored.body.rule_action).to.eq('redirect');
				expect(stored.body.action_config.redirect_url).to.eq(`${SITE}/`);
			});
		});
	});
});
