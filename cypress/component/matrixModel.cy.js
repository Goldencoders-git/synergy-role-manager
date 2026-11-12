import React from 'react';
import { StoreProvider, createStore, useStoreState, useStoreActions } from 'easy-peasy';
import matrixModel from '../../assets/src/store/matrixModel';

/**
 * Minimal test harness exposing matrixModel's state and actions through
 * plain DOM elements, so Cypress can drive and assert on the store's
 * behaviour directly without needing the full MatrixPage UI.
 */
function MatrixModelHarness() {
	const grid = useStoreState((s) => s.grid);
	const pendingChanges = useStoreState((s) => s.pendingChanges);
	const toggleCell = useStoreActions((a) => a.toggleCell);
	const discardChanges = useStoreActions((a) => a.discardChanges);

	return (
		<div>
			<pre data-testid="grid-json">{JSON.stringify(grid)}</pre>
			<pre data-testid="pending-changes-json">{JSON.stringify(pendingChanges)}</pre>
			<button data-testid="toggle-editor-edit_posts" onClick={() => toggleCell({ role: 'editor', capability: 'edit_posts' })}>
				toggle
			</button>
			<button data-testid="toggle-empty_role-some_cap" onClick={() => toggleCell({ role: 'empty_role', capability: 'some_cap' })}>
				toggle empty role
			</button>
			<button data-testid="discard" onClick={discardChanges}>
				discard
			</button>
		</div>
	);
}

function mountWithInitialGrid(grid) {
	const store = createStore(matrixModel, {
		initialState: { ...matrixModel, grid, roles: [], capabilities: [], attribution: {}, pendingChanges: {} },
	});

	cy.mount(
		<StoreProvider store={store}>
			<MatrixModelHarness />
		</StoreProvider>
	);
}

describe('matrixModel - toggleCell', () => {
	it('toggles a capability from false to true and records a pending change', () => {
		mountWithInitialGrid({ editor: { edit_posts: false } });

		cy.get('[data-testid="toggle-editor-edit_posts"]').click();

		cy.get('[data-testid="grid-json"]').invoke('text').then((json) => {
			const grid = JSON.parse(json);
			expect(grid.editor.edit_posts).to.eq(true);
		});

		cy.get('[data-testid="pending-changes-json"]').invoke('text').then((json) => {
			const pending = JSON.parse(json);
			expect(pending['editor|edit_posts']).to.deep.eq({
				role: 'editor',
				capability: 'edit_posts',
				granted: true,
			});
		});
	});

	it('toggles back to false on a second click (full round trip)', () => {
		mountWithInitialGrid({ editor: { edit_posts: false } });

		cy.get('[data-testid="toggle-editor-edit_posts"]').click();
		cy.get('[data-testid="toggle-editor-edit_posts"]').click();

		cy.get('[data-testid="grid-json"]').invoke('text').then((json) => {
			const grid = JSON.parse(json);
			expect(grid.editor.edit_posts).to.eq(false);
		});
	});

	it(
		'REGRESSION: does not throw an Immer error when grid[role] is a JS array ' +
			'(simulating the PHP empty-array-serializes-to-JSON-[]-not-{} bug)',
		() => {
			// This exact shape - grid.empty_role being [] instead of {} - is
			// precisely what PHP's wp_json_encode(array()) used to produce
			// for a role with zero capabilities before MatrixController.php
			// was fixed to force an stdClass cast. This test guards against
			// the underlying toggleCell logic ever regressing on this case,
			// independent of whether the PHP-side fix also stays in place.
			mountWithInitialGrid({ empty_role: [] });

			cy.get('[data-testid="toggle-empty_role-some_cap"]').click();

			cy.get('[data-testid="grid-json"]').invoke('text').then((json) => {
				const grid = JSON.parse(json);
				expect(grid.empty_role).to.deep.eq({ some_cap: true });
			});
		}
	);

	it('creates a fresh object for a role key that does not exist yet in the grid at all', () => {
		mountWithInitialGrid({});

		cy.get('[data-testid="toggle-empty_role-some_cap"]').click();

		cy.get('[data-testid="grid-json"]').invoke('text').then((json) => {
			const grid = JSON.parse(json);
			expect(grid.empty_role).to.deep.eq({ some_cap: true });
		});
	});

	it('accumulates multiple pending changes across different toggles', () => {
		mountWithInitialGrid({ editor: { edit_posts: false }, empty_role: {} });

		cy.get('[data-testid="toggle-editor-edit_posts"]').click();
		cy.get('[data-testid="toggle-empty_role-some_cap"]').click();

		cy.get('[data-testid="pending-changes-json"]').invoke('text').then((json) => {
			const pending = JSON.parse(json);
			expect(Object.keys(pending)).to.have.length(2);
		});
	});
});

describe('matrixModel - discardChanges', () => {
	it('clears all pending changes without altering the grid itself', () => {
		mountWithInitialGrid({ editor: { edit_posts: false } });

		cy.get('[data-testid="toggle-editor-edit_posts"]').click();
		cy.get('[data-testid="pending-changes-json"]').invoke('text').should('not.eq', '{}');

		cy.get('[data-testid="discard"]').click();
		cy.get('[data-testid="pending-changes-json"]').invoke('text').should('eq', '{}');

		// The grid itself keeps the optimistic value - per the model's own
		// comment, restoring the grid to server truth is the caller's
		// responsibility via a subsequent fetchMatrix(), not discardChanges().
		cy.get('[data-testid="grid-json"]').invoke('text').then((json) => {
			const grid = JSON.parse(json);
			expect(grid.editor.edit_posts).to.eq(true);
		});
	});
});
