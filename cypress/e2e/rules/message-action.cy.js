/**
 * Message action (v1.1.6) end to end in the REAL site.
 *
 * Evidence gap before this spec (Cycle 3): `content-access.cy.js` created a
 * message rule for a whole post type and checked the stored payload, and
 * `content-visibility.cy.js` read the default deny text. Nobody had verified
 * that a CUSTOM message is what the visitor actually sees for one item.
 *
 * What this proves:
 *  - the rule is built in the visual builder with the message action and a
 *    custom text, and the stored rule carries that text verbatim;
 *  - an anonymous request for the item answers 403 with that custom text, and
 *    without the item's title;
 *  - the administrator keeps the item.
 *
 * Cleanup: every rule this spec creates is deleted, and the fixture post is
 * deleted in after().
 */
const TOKEN = `e2e-message-${Date.now()}`;
const MESSAGE = `Sign in to read ${TOKEN}.`;
const SITE = 'http://projects.test';

const anonymousGet = (path) =>
	cy.request({
		method: 'GET',
		url: `${SITE}${path}`,
		failOnStatusCode: false,
		headers: { 'Cache-Control': 'no-cache' },
	});

const deleteRules = () => {
	cy.restRequest('GET', '/rules').then((response) => {
		(Array.isArray(response.body) ? response.body : [])
			.filter((rule) => String(rule.rule_name || '').startsWith(TOKEN))
			.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
	});
};

describe('Message action', () => {
	let postId = 0;
	let postLink = '';
	let title = '';

	before(() => {
		cy.loginAsAdmin();
		title = `${TOKEN} restricted`;
		cy.coreRestRequest('POST', '/wp/v2/posts', {
			title,
			status: 'publish',
			content: 'restricted',
		}).then((response) => {
			expect(response.status, 'fixture post created').to.be.oneOf([200, 201]);
			postId = response.body.id;
			postLink = response.body.link;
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
		if (postId) {
			cy.coreRestRequest('DELETE', `/wp/v2/posts/${postId}?force=true`);
		}
	});

	it('builds a message rule in the UI and shows that message to the visitor', () => {
		expect(postId, 'fixture post').to.be.greaterThan(0);

		cy.get('[data-testid="add-rule-button"]').click();
		cy.get('[data-testid="rule-form-dialog"]').should('be.visible');

		cy.get('[data-testid="rule-name-input"]').type(`${TOKEN} item rule`);

		// Target: this one post.
		cy.get('[data-testid="rule-target-type-root"]').parent().click();
		cy.get('[data-testid="rule-target-type-option-post"]').click();
		cy.get('[data-testid="rule-target-value-input"]').type(String(postId));

		// Condition: anonymous visitors only.
		cy.get('[data-testid="add-condition-login_state"]').click();
		cy.get('[data-testid="condition-0-login-state-root"]').parent().click();
		cy.get('[role="option"]').contains(/anonymous|ناشناس/i).click();

		// Action: a custom message.
		cy.get('[data-testid="rule-action-select-root"]').parent().click();
		cy.get('[data-testid="rule-action-option-message"]').click();
		cy.get('[data-testid="rule-message-input"]').type(MESSAGE);

		cy.get('[data-testid="submit-rule-form"]').click();
		cy.get('[data-testid="rule-form-dialog"]').should('not.exist');
		cy.get('[data-testid="rules-table"]').contains(`${TOKEN} item rule`).should('exist');

		// The stored rule is a one-item message rule with the typed text.
		cy.restRequest('GET', '/rules').then((response) => {
			const rule = (Array.isArray(response.body) ? response.body : []).find(
				(row) => row.rule_name === `${TOKEN} item rule`
			);
			expect(rule, 'stored rule').to.exist;
			expect(rule.target_type).to.eq('post');
			expect(String(rule.target_value)).to.eq(String(postId));
			expect(rule.rule_action).to.eq('message');
			expect(rule.action_config.message).to.eq(MESSAGE);
		});

		// The visitor sees the configured message, not the item.
		cy.clearCookies({ domain: 'projects.test' });
		anonymousGet(new URL(postLink).pathname).then((response) => {
			expect(response.status, 'the configured refusal').to.eq(403);
			expect(response.body, 'the custom message').to.contain(MESSAGE);
			expect(response.body, 'the title is not exposed').not.to.contain(title);
		});

		// The administrator keeps the item.
		cy.loginAsAdmin();
		cy.request({
			method: 'GET',
			url: postLink,
			failOnStatusCode: false,
			headers: { 'Cache-Control': 'no-cache' },
		}).then((response) => {
			expect(response.status, 'administrator keeps access').to.eq(200);
			expect(response.body).to.contain(title);
		});
	});

	it('refuses the item through REST with the same configured message', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: `${TOKEN} rest rule`,
			target_type: 'post',
			target_value: String(postId),
			conditions: [{ type: 'login_state', value: { state: 'anonymous' } }],
			match_logic: 'AND',
			rule_action: 'message',
			action_config: { message: MESSAGE },
			is_active: true,
		}).then((response) => {
			expect(
				response.status,
				`rule stored (body: ${JSON.stringify(response.body)})`
			).to.be.oneOf([200, 201]);
		});

		cy.clearCookies({ domain: 'projects.test' });
		anonymousGet(`/wp-json/wp/v2/posts/${postId}`).then((response) => {
			expect(response.status, 'REST single read refused').to.eq(403);
			expect(JSON.stringify(response.body), 'the message reaches the client').to.contain(
				MESSAGE
			);
		});
	});
});
