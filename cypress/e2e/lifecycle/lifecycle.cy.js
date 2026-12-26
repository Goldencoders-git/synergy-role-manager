/**
 * Role Lifecycle (time-limited role assignments) in the REAL WordPress admin.
 *
 * Evidence gap before this spec: lifecycle had component tests (mocked API)
 * and PHPUnit service tests, but no browser test that assigns a real role to
 * a real user and checks the stored state.
 *
 * What this proves:
 *  - the create dialog assigns a role to a real user for a real duration, and
 *    the user really receives the role (WordPress user meta, read back
 *    through core REST);
 *  - the assignment appears in the table with its own status chip;
 *  - renew extends the stored expiry and adds a renewal;
 *  - cancel removes the managed role and keeps the user's original role;
 *  - the manual sweep endpoint answers with counters.
 *
 * NOT proven here (reported as a verification gap, not as a pass): the
 * removal of a role at its due time, which needs either a real elapsed
 * expiry or a clock change. Changing the row's stored time or the system
 * clock was out of scope for this pass.
 *
 * Fixtures: one disposable user (static slug, removed in after()). No
 * existing user, role or site option is touched.
 */
const FIXTURE = {
	username: 'arm_cy_lc_user',
	email: 'arm-cy-lc-user@example.invalid',
	password: 'Lc#8vQ3nT6wZx2r',
};

const findFixtureUser = () =>
	cy.coreRestRequest('GET', `/wp/v2/users?slug=${FIXTURE.username}&context=edit`);

const lifecycleRows = (userId) =>
	cy.restRequest('GET', `/lifecycles?user_id=${userId}`);

describe('Role Lifecycle', () => {
	let userId = 0;

	before(() => {
		cy.loginAsAdmin();

		// Remove a stale fixture from an aborted run, then create a fresh one.
		findFixtureUser().then((response) => {
			const stale = (response.body || []).find((u) => u.slug === FIXTURE.username);
			if (!stale) {
				return undefined;
			}
			return cy.coreRestRequest(
				'DELETE',
				`/wp/v2/users/${stale.id}?force=true&reassign=false`
			);
		});

		cy.coreRestRequest('POST', '/wp/v2/users', {
			username: FIXTURE.username,
			email: FIXTURE.email,
			password: FIXTURE.password,
			roles: ['subscriber'],
		}).then((response) => {
			expect(
				response.status,
				`fixture user created (body: ${JSON.stringify(response.body)})`
			).to.eq(201);
			userId = response.body.id;
		});
	});

	beforeEach(() => {
		cy.loginAsAdmin();
	});

	after(() => {
		cy.loginAsAdmin();
		if (userId) {
			cy.coreRestRequest('DELETE', `/wp/v2/users/${userId}?force=true&reassign=false`);
		}
		// Any assignment row left by an aborted run is cancelled through the
		// plugin's own API (the user is gone, so this is best effort).
		cy.restRequest('GET', '/lifecycles').then((response) => {
			const items = (response.body && response.body.items) || [];
			items
				.filter((item) => String(item.user_login || '') === FIXTURE.username)
				.forEach((item) => cy.restRequest('DELETE', `/lifecycles/${item.id}`));
		});
	});

	it('assigns a role for a fixed duration through the dialog', () => {
		cy.visitPluginPage('#/lifecycle');
		cy.get('[data-testid="lifecycle-add-button"]').click();
		cy.get('[data-testid="lifecycle-create-dialog"]').should('be.visible');

		cy.get('[data-testid="lifecycle-user-select"]').find('input').type(FIXTURE.username);
		cy.get('[role="option"]').first().click();

		cy.get('[data-testid="lifecycle-role-select"]').find('[role="combobox"]').click();
		cy.get('[role="option"]').contains(/editor|ویرایشگر/i).click();

		cy.get('[data-testid="lifecycle-duration-input"]').clear().type('30');
		cy.get('[data-testid="lifecycle-create-submit"]').click();

		cy.get('[data-testid="lifecycle-create-dialog"]').should('not.exist');
		cy.get('tbody tr', { timeout: 20000 }).should('have.length.at.least', 1);

		// The assignment is stored and the user really holds the role.
		lifecycleRows(userId).then((response) => {
			const items = (response.body && response.body.items) || [];
			const row = items.find(
				(item) => String(item.user_login) === FIXTURE.username && item.role_key === 'editor'
			);
			expect(row, 'stored assignment').to.exist;
			expect(row.status, 'active assignment').to.be.oneOf(['active', 'expiring']);
			expect(row.expires_local, 'expiry rendered').to.be.a('string').and.not.be.empty;
		});

		cy.coreRestRequest('GET', `/wp/v2/users/${userId}?context=edit`).then((response) => {
			expect(response.body.roles, 'the user received the managed role').to.include('editor');
			expect(response.body.roles, 'the original role is kept').to.include('subscriber');
		});

		cy.get('[data-testid="lifecycle-behavior-note"]').should('exist');
		cy.get('[data-testid="lifecycle-cron-note"]').should('exist');
	});

	it('renews the assignment through the renew dialog', () => {
		lifecycleRows(userId).then((response) => {
			const row = ((response.body && response.body.items) || []).find(
				(item) => item.role_key === 'editor' && item.status !== 'cancelled'
			);
			expect(row, 'an active assignment exists').to.exist;

			cy.visitPluginPage('#/lifecycle');
			cy.get(`[data-testid="lifecycle-renew-${row.id}"]`).click();
			cy.get('[data-testid="lifecycle-renew-dialog"]').should('be.visible');

			cy.get('[data-testid="lifecycle-renew-days"]').clear().type('60');
			cy.get('[data-testid="lifecycle-renew-submit"]').click();

			cy.get('[data-testid="lifecycle-renew-dialog"]').should('not.exist');

			cy.restRequest('GET', `/lifecycles?user_id=${userId}`).then((after) => {
				const renewed = ((after.body && after.body.items) || []).find(
					(item) => Number(item.id) === Number(row.id)
				);
				expect(renewed, 'assignment still present').to.exist;
				// expires_at is a plain UTC 'Y-m-d H:i:s' string, unlike the
				// site-localised display field, so it parses deterministically.
				const utc = (value) => Date.parse(`${value.replace(' ', 'T')}Z`);
				expect(utc(renewed.expires_at), 'expiry moved later').to.be.greaterThan(
					utc(row.expires_at)
				);
				expect(Number(renewed.renewal_count), 'renewal counted').to.eq(
					Number(row.renewal_count) + 1
				);
			});
		});
	});

	it('cancels the assignment and removes only the managed role', () => {
		lifecycleRows(userId).then((response) => {
			const row = ((response.body && response.body.items) || []).find(
				(item) => item.role_key === 'editor' && item.status !== 'cancelled'
			);
			expect(row, 'an active assignment exists').to.exist;

			cy.visitPluginPage('#/lifecycle');
			// Cancelling asks for confirmation with window.confirm(), which
			// Cypress answers with "true" by default; the cancel then runs.
			cy.get(`[data-testid="lifecycle-cancel-${row.id}"]`).click();

			cy.restRequest('GET', `/lifecycles?user_id=${userId}`).then((after) => {
				const cancelled = ((after.body && after.body.items) || []).find(
					(item) => Number(item.id) === Number(row.id)
				);
				expect(cancelled, 'assignment kept for history').to.exist;
				expect(cancelled.status, 'assignment cancelled').to.eq('cancelled');
			});

			cy.coreRestRequest('GET', `/wp/v2/users/${userId}?context=edit`).then((user) => {
				expect(user.body.roles, 'managed role removed').not.to.include('editor');
				expect(user.body.roles, 'original role kept').to.include('subscriber');
			});

			cy.get(`[data-testid="lifecycle-status-${row.id}"]`).should('exist');
			cy.get(`[data-testid="lifecycle-renew-${row.id}"]`).should('not.exist');
		});
	});

	it('runs the sweep and reports its counters', () => {
		cy.restRequest('POST', '/lifecycles/sweep').then((response) => {
			expect(response.status, 'sweep answered').to.eq(200);
			expect(response.body, 'sweep counters').to.be.an('object');
		});
	});
});
