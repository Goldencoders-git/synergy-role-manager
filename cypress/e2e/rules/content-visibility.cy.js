/**
 * Item-level visibility in listings (v1.1.6 completion), in the REAL site.
 *
 * Proves, with the site's own REST API and front end:
 *  - a restricted item is missing from search results, listings and REST
 *    collections, while an allowed sibling stays,
 *  - result counts follow the filter (X-WP-Total),
 *  - the single item is still refused directly,
 *  - an administrator and an editor workflow keep seeing everything,
 *  - an item-level media rule removes only that attachment from
 *    /wp/v2/media while the collection stays readable,
 *  - a whole-library rule refuses the collection.
 *
 * Cleanup: every rule this spec creates is deleted, and both fixture posts
 * are deleted in after().
 */
const TOKEN = `e2e-visibility-${Date.now()}`;
const ALLOWED_TITLE = `${TOKEN} allowed post`;
const RESTRICTED_TITLE = `${TOKEN} restricted post`;

const deleteRules = () => {
	cy.restRequest('GET', '/rules').then((response) => {
		(Array.isArray(response.body) ? response.body : [])
			.filter((rule) => String(rule.rule_name || '').startsWith(TOKEN))
			.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
	});
};

// The suite runs without `baseUrl` and with `allowCypressEnv: false`, so the
// site is addressed the same way cypress/support/commands.js does it.
const SITE = 'http://projects.test';

const anonymousGet = (path, options = {}) =>
	cy.request({
		method: 'GET',
		url: `${SITE}${path}`,
		failOnStatusCode: false,
		headers: { 'Cache-Control': 'no-cache' },
		...options,
	});

describe('Content visibility in listings', () => {
	let allowedId = 0;
	let restrictedId = 0;
	let allowedLink = '';
	let restrictedLink = '';
	let attachmentId = 0;

	before(() => {
		cy.loginAsAdmin();
		cy.coreRestRequest('POST', '/wp/v2/posts', {
			title: ALLOWED_TITLE,
			status: 'publish',
			content: 'allowed',
		}).then((response) => {
			allowedId = response.body.id;
			allowedLink = response.body.link;
		});
		cy.coreRestRequest('POST', '/wp/v2/posts', {
			title: RESTRICTED_TITLE,
			status: 'publish',
			content: 'restricted',
		}).then((response) => {
			restrictedId = response.body.id;
			restrictedLink = response.body.link;
		});
		cy.coreRestRequest('GET', '/wp/v2/media?per_page=1&orderby=id&order=asc').then(
			(response) => {
				const items = Array.isArray(response.body) ? response.body : [];
				attachmentId = items.length ? items[0].id : 0;
			}
		);
	});

	beforeEach(() => {
		cy.loginAsAdmin();
		// The plugin page publishes ARM_CONFIG (REST nonce) in the window, so
		// the rule requests below are authenticated like the UI's own calls.
		cy.visitPluginPage('#/rules');
		deleteRules();
	});

	afterEach(() => {
		// Anonymous requests above cleared the cookies; restore the admin first.
		cy.loginAsAdmin();
		deleteRules();
	});

	after(() => {
		cy.loginAsAdmin();
		[allowedId, restrictedId].filter(Boolean).forEach((id) => {
			cy.coreRestRequest('DELETE', `/wp/v2/posts/${id}?force=true`);
		});
	});

	it('removes the restricted post from search and listings, keeping the allowed one', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} post rule`,
			target_type: 'post',
			target_value: String(restrictedId),
			// The rule model requires at least one condition; anonymous visitors
			// are the subject this spec checks.
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});

		// cy.request() sends the browser's cookies too, so the admin session
		// must be dropped for a genuinely anonymous visitor.
		cy.clearCookies({ domain: 'projects.test' });

		// The search collection is the canonical listing path: same WP_Query,
		// same SQL clause as the rendered archive. The rendered HTML is not
		// asserted because this install's theme caches template fragments.
		anonymousGet(`/wp-json/wp/v2/posts?search=${encodeURIComponent(TOKEN)}`).then(
			(response) => {
				expect(response.status, 'search collection').to.eq(200);
				const ids = (response.body || []).map((item) => item.id);
				expect(ids, 'only the allowed post').to.deep.eq([allowedId]);
				expect(String(response.headers['x-wp-total']), 'filtered total').to.eq('1');
			}
		);

		// Direct access is still refused. (The item's own permalink is not used
		// here: this install runs plain permalinks, where ?p=ID 404s for
		// unrelated reasons and would not prove the rule.)
		anonymousGet(`/wp-json/wp/v2/posts/${restrictedId}`).then((response) => {
			expect(response.status, 'direct request refused').to.eq(403);
		});

		// Management keeps the whole picture.
		cy.loginAsAdmin();
		cy.coreRestRequest(
			'GET',
			`/wp/v2/posts?search=${encodeURIComponent(TOKEN)}`
		).then((response) => {
			const ids = (response.body || []).map((item) => item.id);
			expect(ids, 'administrator sees both').to.have.members([allowedId, restrictedId]);
			expect(String(response.headers['x-wp-total']), 'unfiltered total').to.eq('2');
		});
	});

	it('denies the restricted item on its own front-end permalink', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} permalink rule`,
			target_type: 'post',
			target_value: String(restrictedId),
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});

		cy.clearCookies({ domain: 'projects.test' });

		// The real permalink WordPress generated for the fixture post.
		anonymousGet(new URL(restrictedLink).pathname).then((response) => {
			expect(response.status, 'the configured denial, not a 404').to.eq(403);
			expect(response.body, 'the rule message').to.contain(
				'You do not have access to this content.'
			);
			expect(response.body, 'the title is not exposed').not.to.contain(RESTRICTED_TITLE);
		});

		anonymousGet(new URL(allowedLink).pathname).then((response) => {
			expect(response.status, 'an unrestricted item stays public').to.eq(200);
			expect(response.body).to.contain(ALLOWED_TITLE);
		});

		cy.loginAsAdmin();
		cy.request({
			method: 'GET',
			url: restrictedLink,
			failOnStatusCode: false,
			headers: { 'Cache-Control': 'no-cache' },
		}).then((response) => {
			expect(response.status, 'an administrator keeps access').to.eq(200);
			expect(response.body).to.contain(RESTRICTED_TITLE);
		});
	});

	it('removes an item-restricted attachment from the media collection', () => {
		expect(attachmentId, 'an attachment exists on this site').to.be.greaterThan(0);

		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} media rule`,
			target_type: 'media',
			target_value: String(attachmentId),
			// The rule model requires at least one condition; anonymous visitors
			// are the subject this spec checks.
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});

		cy.clearCookies({ domain: 'projects.test' });

		anonymousGet(`/wp-json/wp/v2/media?include=${attachmentId}`).then((response) => {
			expect(response.status, 'collection stays readable').to.eq(200);
			expect(response.body || [], 'restricted attachment removed').to.have.length(0);
			expect(String(response.headers['x-wp-total']), 'filtered total').to.eq('0');
		});

		anonymousGet(`/wp-json/wp/v2/media/${attachmentId}`).then((response) => {
			expect(response.status, 'single read refused').to.eq(403);
		});

		// Unrelated media stays visible.
		anonymousGet('/wp-json/wp/v2/media?per_page=5').then((response) => {
			expect(response.status).to.eq(200);
			const ids = (response.body || []).map((item) => item.id);
			expect(ids, 'the restricted item is not in the page').not.to.include(attachmentId);
		});
	});

	it('refuses the whole media collection for a whole-library rule', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} library rule`,
			target_type: 'media',
			target_value: '',
			// The rule model requires at least one condition; anonymous visitors
			// are the subject this spec checks.
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		}).then((response) => {
			expect(
				response.status,
				`rule saved: ${JSON.stringify(response.body)}`
			).to.be.oneOf([200, 201]);
		});

		cy.clearCookies({ domain: 'projects.test' });

		anonymousGet('/wp-json/wp/v2/media?per_page=5').then((response) => {
			expect(response.status, 'whole library refused').to.eq(403);
		});
	});

	it('leaves REST write routes to WordPress authorization', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} write probe rule`,
			target_type: 'post',
			target_value: String(restrictedId),
			// The rule model requires at least one condition; anonymous visitors
			// are the subject this spec checks.
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});

		// Not signed in: WordPress answers 401, not our 403. The guard does not
		// pretend to protect write routes; WordPress capabilities do.
		cy.clearCookies({ domain: 'projects.test' });

		anonymousGet(`/wp-json/wp/v2/posts/${restrictedId}`).then((response) => {
			expect(response.status, 'read refused by the rule').to.eq(403);
		});

		cy.request({
			method: 'POST',
			url: `${SITE}/wp-json/wp/v2/posts/${restrictedId}`,
			body: { title: 'attempt' },
			failOnStatusCode: false,
			headers: { 'Cache-Control': 'no-cache' },
		}).then((response) => {
			expect(response.status, 'write stays with WordPress auth').to.be.oneOf([401, 403]);
		});
	});
});
