/**
 * Media Library list filtering (v1.1.6) in the REAL WordPress admin.
 *
 * Evidence gap before this spec: the library grid/list filtering
 * (`pre_get_posts`, `ajax_query_attachments_args`) had PHPUnit evidence only.
 * REST filtering was already proven by rules/content-visibility.cy.js.
 *
 * What this proves:
 *  - a non-administrator who cannot edit the attachment does not see it in
 *    the server-rendered Media Library list (`upload.php?mode=list`);
 *  - the same user still sees unrelated media, so the filter is targeted;
 *  - the administrator (manage_options) keeps the whole library.
 *
 * Fixture: one disposable author account, removed in after(). No existing
 * user, role or media item is modified.
 */
const FIXTURE = {
	username: 'arm_cy_media_user',
	email: 'arm-cy-media-user@example.invalid',
	password: 'Md#5kR8pW2sYq7t',
};

const SITE = 'http://projects.test';

const loginAsFixture = () =>
	cy.session(
		'wp-media-fixture-session',
		() => {
			cy.visit(`${SITE}/wp-login.php`);
			cy.get('#user_login').clear().invoke('val', FIXTURE.username);
			cy.get('#user_pass').clear().invoke('val', FIXTURE.password, { log: false });
			cy.get('#wp-submit').click();
			cy.url().should('include', '/wp-admin/');
		},
		{
			validate: () => {
				cy.request({
					url: `${SITE}/wp-admin/upload.php?mode=list`,
					failOnStatusCode: false,
				}).then((response) => {
					expect(response.body).not.to.include('id="loginform"');
				});
			},
		}
	);

const deleteRules = () => {
	cy.restRequest('GET', '/rules').then((response) => {
		(Array.isArray(response.body) ? response.body : [])
			.filter((rule) => String(rule.rule_name || '').startsWith('e2e-media-library'))
			.forEach((rule) => cy.restRequest('DELETE', `/rules/${rule.id}`));
	});
};

describe('Media Library list filtering', () => {
	let userId = 0;
	let attachmentId = 0;
	let otherId = 0;

	before(() => {
		cy.loginAsAdmin();

		cy.coreRestRequest('GET', '/wp/v2/users?slug=arm_cy_media_user&context=edit').then(
			(response) => {
				const stale = (response.body || []).find((u) => u.slug === FIXTURE.username);
				if (!stale) {
					return undefined;
				}
				return cy.coreRestRequest(
					'DELETE',
					`/wp/v2/users/${stale.id}?force=true&reassign=false`
				);
			}
		);

		cy.coreRestRequest('POST', '/wp/v2/users', {
			username: FIXTURE.username,
			email: FIXTURE.email,
			password: FIXTURE.password,
			roles: ['author'],
		}).then((response) => {
			expect(
				response.status,
				`fixture user created (body: ${JSON.stringify(response.body)})`
			).to.eq(201);
			userId = response.body.id;
		});

		// Newest first: the Media Library list shows the newest page first, so
		// both fixtures must sit on that page for the assertions to be about
		// the rule and not about pagination.
		cy.coreRestRequest('GET', '/wp/v2/media?per_page=2&orderby=id&order=desc').then(
			(response) => {
				const items = Array.isArray(response.body) ? response.body : [];
				expect(items.length, 'this site has media').to.be.at.least(2);
				attachmentId = items[0].id;
				otherId = items[1].id;
			}
		);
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
		if (userId) {
			cy.coreRestRequest('DELETE', `/wp/v2/users/${userId}?force=true&reassign=false`);
		}
	});

	it('hides the restricted attachment from a non-administrator in the library list', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: 'e2e-media-library item rule',
			target_type: 'media',
			target_value: String(attachmentId),
			conditions: [{ type: 'login_state', value: { state: 'authenticated' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		}).then((response) => {
			expect(
				response.status,
				`rule stored (body: ${JSON.stringify(response.body)})`
			).to.be.oneOf([200, 201]);
		});

		// The browser session must be the non-administrator from here on.
		cy.clearCookies({ domain: 'projects.test' });
		cy.clearAllLocalStorage();
		cy.clearAllSessionStorage();

		loginAsFixture();

		cy.visit(`${SITE}/wp-admin/upload.php?mode=list`);
		// The server-rendered list is complete when WordPress prints its rows.
		cy.get('.wp-list-table', { timeout: 20000 }).should('exist');

		cy.get(`#post-${attachmentId}`, { timeout: 15000 }).should('not.exist');
		cy.get(`#post-${otherId}`, { timeout: 15000 }).should('exist');
	});

	it('shows the whole library to the administrator', () => {
		cy.restRequest('POST', '/rules', {
			rule_name: 'e2e-media-library admin probe',
			target_type: 'media',
			target_value: String(attachmentId),
			conditions: [{ type: 'login_state', value: { state: 'authenticated' } }],
			match_logic: 'AND',
			rule_action: 'deny',
			is_active: true,
		});

		cy.loginAsAdmin();
		cy.visit(`${SITE}/wp-admin/upload.php?mode=list`);
		cy.get('.wp-list-table', { timeout: 20000 }).should('exist');
		cy.get(`#post-${attachmentId}`, { timeout: 15000 }).should('exist');
	});
});
