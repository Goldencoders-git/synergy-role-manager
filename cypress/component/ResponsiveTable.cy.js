import React from 'react';
import { Table, TableBody, TableCell, TableHead, TableRow } from '@mui/material';
import ResponsiveTable from '../../assets/src/components/common/ResponsiveTable';
import { withProviders } from './support/withProviders';

/**
 * Contract tests for the shared scroll container used by every plain table in
 * the plugin (Roles, Attribution ×2, Audit, Rules).
 *
 * The behaviour that matters on a narrow viewport:
 *
 *   - the table keeps a minimum width instead of squeezing its columns;
 *   - the overflow is scrolled INSIDE the container, not by the page;
 *   - the container is a keyboard-reachable, named region;
 *   - RTL and LTR both scroll, from their own start edge.
 */

const COLUMNS = ['Column one', 'Column two', 'Column three', 'Column four', 'Column five', 'Column six'];

function mountTable({ direction = 'ltr', minWidth = 900 } = {}) {
	// The component harness document itself is RTL; the real app puts the
	// WordPress direction on #arm-root, so the fixture does the same.
	cy.mount(
		withProviders(
			<div dir={direction} style={{ width: 320 }}>
				<ResponsiveTable minWidth={minWidth} label="Fixture table" data-testid="fixture-table-scroll">
					<Table data-testid="fixture-table">
						<TableHead>
							<TableRow>
								{COLUMNS.map((column) => (
									<TableCell key={column}>{column}</TableCell>
								))}
							</TableRow>
						</TableHead>
						<TableBody>
							<TableRow>
								{COLUMNS.map((column) => (
									<TableCell key={column}>{`${column} value`}</TableCell>
								))}
							</TableRow>
						</TableBody>
					</Table>
				</ResponsiveTable>
			</div>,
			{ direction }
		)
	);
}

describe('<ResponsiveTable /> - scroll container contract', () => {
	it('keeps the table at its minimum width instead of shrinking the columns', () => {
		mountTable({ minWidth: 900 });

		// The wrapper's host column is 320 px; the table must ignore that and
		// keep the width the page asked for, so no column is squeezed.
		cy.get('[data-testid="fixture-table"]').then(($table) => {
			expect($table[0].getBoundingClientRect().width).to.be.at.least(900);
		});
		cy.get('[data-testid="fixture-table"] th').should('have.length', COLUMNS.length);
	});

	it('scrolls horizontally inside the container, not the page', () => {
		mountTable({ minWidth: 900 });

		cy.get('[data-testid="fixture-table-scroll"]').then(($container) => {
			const container = $container[0];
			const style = window.getComputedStyle(container);

			// The container is the scroll port: its content is wider than the
			// box, and the overflow is auto.
			expect(container.scrollWidth, 'content width').to.be.greaterThan(container.clientWidth);
			expect(['auto', 'scroll']).to.include(style.overflowX);

			// The page itself must not gain horizontal overflow: the fixture is
			// 320 px wide inside the mount point, and the table never pushes it.
			expect(container.getBoundingClientRect().width).to.be.at.most(320);
		});
	});

	it('is a keyboard-reachable, named region', () => {
		mountTable();

		cy.get('[data-testid="fixture-table-scroll"]')
			.should('have.attr', 'role', 'region')
			.and('have.attr', 'aria-label', 'Fixture table')
			.and('have.attr', 'tabindex', '0');
	});

	// NOTE: the two tests below assert the *geometry* of the overflow rather
	// than assigning `scrollLeft`. Cypress' component harness does not let a
	// test drive an inner element's scroll offset (verified: even a plain
	// overflowing div reports scrollLeft 0 after assignment), so the real
	// scrolling is exercised in cypress/e2e/layout/responsive-tables.cy.js
	// against the live WordPress admin page. The geometry asserted here is
	// what makes that scrolling possible and direction-correct.
	it('overflows toward its own end edge in LTR', () => {
		mountTable({ direction: 'ltr' });

		cy.get('[data-testid="fixture-table-scroll"]').then(($container) => {
			const container = $container[0];
			const port = container.getBoundingClientRect();
			const headers = Array.from(container.querySelectorAll('th'));
			const first = headers[0].getBoundingClientRect();
			const last = headers[headers.length - 1].getBoundingClientRect();

			// LTR: the start column is at the left edge of the scroll port and
			// the remaining columns continue past its right edge (scrollable).
			expect(window.getComputedStyle(container).direction).to.eq('ltr');
			expect(first.left).to.be.closeTo(port.left, 2);
			expect(last.right).to.be.greaterThan(port.right);
		});
	});

	it('overflows toward its own end edge in RTL', () => {
		mountTable({ direction: 'rtl' });

		cy.get('[data-testid="fixture-table-scroll"]').then(($container) => {
			const container = $container[0];
			const port = container.getBoundingClientRect();
			const headers = Array.from(container.querySelectorAll('th'));
			const first = headers[0].getBoundingClientRect();
			const last = headers[headers.length - 1].getBoundingClientRect();

			// RTL: the start column is at the RIGHT edge of the scroll port and
			// the remaining columns continue past its left edge.
			expect(window.getComputedStyle(container).direction).to.eq('rtl');
			expect(first.right).to.be.closeTo(port.right, 2);
			expect(last.left).to.be.lessThan(port.left);
		});
	});
});
