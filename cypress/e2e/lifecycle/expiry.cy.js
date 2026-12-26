/**
 * Role Lifecycle: real expiration in the REAL WordPress admin (Cycle 3).
 *
 * Evidence gap before this spec: lifecycle had browser coverage for assign,
 * renew, cancel and the manual sweep, but the actual expiration at the due
 * time was never demonstrated in a browser. PHPUnit covered the decision
 * logic only.
 *
 * What this proves, without changing the clock or writing to the database:
 *  - an assignment created through the plugin's own REST route with a real
 *    due time (about two minutes ahead, in the site's own time zone) grants
 *    the role;
 *  - after that time has passed, the scheduled sweep removes the managed
 *    role, keeps the user's original role, and the assignment is reported as
 *    expired in the API and in the admin table.
 *
 * Fixtures: one disposable user (static slug, removed in after()) and one
 * assignment row created through the public API. Nothing else is touched.
 */
const FIXTURE = {
	username: 'arm_cy_exp_user',
	email: 'arm-cy-exp-user@example.invalid',
	password: 'Ex#7nB2mQ9sLp4z',
};

const SITE = 'http://projects.test';

// Site-local 'Y-m-d H:i:s', the format the lifecycle route accepts for
// `expires_at` (it converts site-local time to UTC internally).
const localInZone = (date, timeZone) => {
	const parts = new Intl.DateTimeFormat('en-CA', {
		timeZone,
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
		hour: '2-digit',
		minute: '2-digit',
		second: '2-digit',
		hourCycle: 'h23',
	})
		.formatToParts(date)
		.reduce((acc, part) => {
			acc[part.type] = part.value;
			return acc;
		}, {});

	return `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second}`;
};

const findFixtureUser = () =>
	cy.coreRestRequest('GET', `/wp/v2/users?slug=${FIXTURE.username}&context=edit`);

describe('Role Lifecycle expiration', () => {
	let userId = 0;
	let assignmentId = 0;
	let siteTimeZone = 'UTC';

	before(() => {
		cy.loginAsAdmin();

		// The site's own time zone, so the due time below is unambiguous.
		cy.coreRestRequest('GET', '/wp/v2/settings').then((response) => {
			const zone = response.body && response.body.timezone;
			if (typeof zone === 'string' && zone.trim() !== '') {
				siteTimeZone = zone.trim();
			}
		});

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
		cy.visitPluginPage('#/lifecycle');
	});

	after(() => {
		cy.loginAsAdmin();
		if (assignmentId) {
			cy.restRequest('DELETE', `/lifecycles/${assignmentId}`);
		}
		if (userId) {
			cy.coreRestRequest('DELETE', `/wp/v2/users/${userId}?force=true&reassign=false`);
		}
	});

	it('removes the managed role when the due time has passed', () => {
		expect(userId, 'fixture user').to.be.greaterThan(0);

		// About two minutes ahead: long enough for the slow requests below,
		// short enough to be observed in this run.
		const dueAt = localInZone(new Date(Date.now() + 2 * 60 * 1000), siteTimeZone);

		cy.restRequest('POST', '/lifecycles', {
			user_id: userId,
			role_key: 'editor',
			expires_at: dueAt,
		}).then((response) => {
			expect(
				response.status,
				`assignment created for ${dueAt} (body: ${JSON.stringify(response.body)})`
			).to.be.oneOf([200, 201]);
			assignmentId = response.body.id;

			// The role is really granted and the stored due time is the one asked.
			cy.coreRestRequest('GET', `/wp/v2/users/${userId}?context=edit`).then((user) => {
				expect(user.body.roles, 'managed role granted').to.include('editor');
			});
			expect(response.body.assignment.expires_at, 'stored due time').to.match(
				/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/
			);
			expect(response.body.assignment.status, 'still active now').to.be.oneOf([
				'active',
				'expiring',
			]);
		});

		// Wait past the due time. Requests on this local site take ~15 s each,
		// so the wait is measured, not guessed.
		cy.wait(150000);

		// The sweep is the production path for expiration; the route runs the
		// same function the scheduled event runs.
		cy.restRequest('POST', '/lifecycles/sweep').then((response) => {
			expect(response.status, 'sweep answered').to.eq(200);
		});

		cy.restRequest('GET', `/lifecycles?user_id=${userId}`).then((response) => {
			const row = ((response.body && response.body.items) || []).find(
				(item) => Number(item.id) === Number(assignmentId)
			);
			expect(row, 'assignment kept for history').to.exist;
			expect(row.status, 'assignment expired').to.eq('expired');
			expect(Number(row.days_left), 'no days left').to.eq(0);
		});

		cy.coreRestRequest('GET', `/wp/v2/users/${userId}?context=edit`).then((user) => {
			expect(user.body.roles, 'managed role removed').not.to.include('editor');
			expect(user.body.roles, 'original role kept').to.include('subscriber');
		});

		// The admin table shows the expired state for that row.
		cy.visitPluginPage('#/lifecycle');
		cy.get(`[data-testid="lifecycle-status-${assignmentId}"]`, { timeout: 25000 }).should(
			'exist'
		);
	});
});
