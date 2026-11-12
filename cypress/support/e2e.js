import './commands';

// ---------------------------------------------------------------------------
// Global E2E setup
// ---------------------------------------------------------------------------

// The plugin's own React app and various WordPress admin scripts sometimes
// produce console warnings (e.g. from third-party libraries) that are not
// actual test failures. We only fail the test on genuine uncaught JS errors
// thrown by OUR application code, not on noisy third-party warnings.
Cypress.on('uncaught:exception', (err) => {
	// Returning false here tells Cypress not to fail the test for this
	// specific, known-benign class of error. Be conservative: only swallow
	// errors we've explicitly identified as noise, never a blanket catch-all.
	if (err.message.includes('ResizeObserver loop')) {
		return false;
	}
	return true;
});
