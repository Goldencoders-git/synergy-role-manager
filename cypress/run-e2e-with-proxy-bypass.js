/**
 * Launcher wrapper for `cypress run --e2e` that guarantees the local
 * proxy bypass is active in the ENVIRONMENT OF THE CYPRESS PROCESS ITSELF.
 *
 * Why this exists: the E2E target (projects.test) is the local WAMP host
 * (hosts file -> 127.0.0.1), but the machine may have a machine-level
 * proxy configured via HTTP_PROXY/HTTPS_PROXY/ALL_PROXY (authorized agents
 * on this network do). Cypress composes its browser-facing proxy chain
 * from the proxy variables present in ITS OWN process environment at
 * Electron startup. Setting NO_PROXY inside cypress.config.js is therefore
 * too late: the config file is loaded by Cypress's plugin (child) process,
 * not the process whose environment reaches the networking layer.
 *
 * This launcher merges `projects.test` (plus loopback defaults) into
 * NO_PROXY / no_proxy in this process and re-execs the Cypress CLI, so
 * the child Cypress + Electron tree inherits the correct bypass. Nothing
 * outside this process tree is modified: the persistent Windows proxy
 * configuration and other applications are untouched.
 *
 * Extra pass-through: any CLI arguments to this script are forwarded to
 * `cypress run --e2e ...`, e.g. `node cypress/run-e2e-with-proxy-bypass.js --spec <path>`.
 *
 * Exit code: forwarded verbatim from Cypress (0 = all green, otherwise the
 * number of failing tests, as reported by Cypress).
 */
const { spawnSync } = require('child_process');
const path = require('path');
const fs = require('fs');

const NO_PROXY_EXTRA = 'projects.test';

function mergeNoProxy(extra) {
	const current = process.env.NO_PROXY || process.env.no_proxy || '';
	const parts = current
		.split(',')
		.map((p) => p.trim())
		.filter(Boolean);
	if (parts.indexOf(extra) === -1) {
		parts.unshift(extra);
	}
	// Loopback forms are normally already present in the machine-default
	// NO_PROXY, but make the bypass self-sufficient when HTTP_PROXY is set
	// without any NO_PROXY at all (defensive; mirrors the default set).
	['localhost', '127.0.0.1', '::1'].forEach((h) => {
		if (parts.indexOf(h) === -1) parts.push(h);
	});
	return parts.join(',');
}

const effective = mergeNoProxy(NO_PROXY_EXTRA);
process.env.NO_PROXY = effective;
process.env.no_proxy = effective;

// Never print credential-like values; NO_PROXY is a host list only.
console.log('[run-e2e-with-proxy-bypass] effective NO_PROXY = ' + effective);

// Invoke the repo-local Cypress CLI with forwarded args. The npm package's
// bin entry is `bin/cypress` (a Node script with a shebang; there is no
// `bin/cypress.js` file), so resolve that and execute it with the Node
// runtime explicitly -- no shell shim needed.
const cypressBinCandidates = [
	path.join('node_modules', 'cypress', 'bin', 'cypress'),
	path.join('node_modules', 'cypress', 'bin', 'cypress.js'),
];
const cypressBin = cypressBinCandidates.find((p) => fs.existsSync(path.resolve(p)));
if (!cypressBin) {
	console.error(
		'[run-e2e-with-proxy-bypass] cypress binary not found (tried: ' +
			cypressBinCandidates.join(', ') + ')'
	);
	process.exit(1);
}

const args = ['run', '--e2e'].concat(process.argv.slice(2));
const result = spawnSync(process.execPath, [path.resolve(cypressBin)].concat(args), {
	stdio: 'inherit',
	env: process.env,
});
process.exit(result.status == null ? 1 : result.status);
