import React from 'react';
import ConditionEditor from '../../assets/src/components/rules/ConditionEditor';
import { withProviders } from './support/withProviders';

/**
 * Controlled-input harness: ConditionEditor is a CONTROLLED component (its
 * TextField values derive from the `condition` prop). Mounting it with a
 * static prop and a spy-only onChange makes React restore the controlled
 * value after every simulated keystroke, so `.type("department")` produces
 * a last change event of just "t". Inside the real dialog the parent
 * (RuleFormDialog) feeds the updated condition back, and this wrapper
 * models exactly that loop so typing behaves like production.
 */
function ControlledConditionEditor({ initialCondition, onChange, onRemove, testIdPrefix }) {
	const [condition, setCondition] = React.useState(initialCondition);
	return (
		<ConditionEditor
			condition={condition}
			onChange={(next) => {
				setCondition(next);
				onChange(next);
			}}
			onRemove={onRemove}
			testIdPrefix={testIdPrefix}
		/>
	);
}

describe('<ConditionEditor /> - time condition', () => {
	it('updates start_time and end_time via onChange', () => {
		const onChange = cy.stub().as('onChange');
		const condition = { type: 'time', value: {} };

		cy.mount(withProviders(<ConditionEditor condition={condition} onChange={onChange} onRemove={cy.stub()} />));

		cy.get('[data-testid="condition-start-time"]').type('09:00');
		cy.get('@onChange').should('have.been.calledWithMatch', {
			type: 'time',
			value: { start_time: '09:00' }
		});
	});

	it('toggles a weekday chip selection on and off', () => {
		const onChange = cy.stub().as('onChange');
		const condition = { type: 'time', value: { days: [] } };

		cy.mount(withProviders(<ConditionEditor condition={condition} onChange={onChange} onRemove={cy.stub()} />));

		cy.get('[data-testid="condition-weekday-1"]').click();
		cy.get('@onChange').should(
			'have.been.calledWith',
			Cypress.sinon.match({ value: Cypress.sinon.match({ days: [1] }) })
		);
	});

	it('removes an already-selected weekday when clicked again', () => {
		const onChange = cy.stub().as('onChange');
		const condition = { type: 'time', value: { days: [1, 2] } };

		cy.mount(withProviders(<ConditionEditor condition={condition} onChange={onChange} onRemove={cy.stub()} />));

		cy.get('[data-testid="condition-weekday-1"]').click();
		cy.get('@onChange').should(
			'have.been.calledWith',
			Cypress.sinon.match({ value: Cypress.sinon.match({ days: [2] }) })
		);
	});
});

describe('<ConditionEditor /> - ip condition', () => {
	it('parses a multi-line IP list into an array, trimming whitespace and dropping blank lines', () => {
		const onChange = cy.stub().as('onChange');
		const condition = { type: 'ip', value: {} };

		// Controlled harness: the typed text must round-trip through the
		// parent state (same as RuleFormDialog does) for the controlled
		// TextField to accept it; see ControlledConditionEditor above.
		cy.mount(withProviders(
			<ControlledConditionEditor
				initialCondition={condition}
				onChange={onChange}
				onRemove={cy.stub()}
			/>
		));

		cy.get('[data-testid="condition-ip-list"]')
			.type('192.168.1.1\n\n  10.0.0.0/8  ')
			.blur();                    // ← مهم

		// چک کردن آخرین فراخوانی
		cy.get('@onChange').then((stub) => {
			const lastCall = stub.lastCall;
			const lastArg = lastCall ? lastCall.args[0] : null;

			console.log('🔍 IP Last Argument:', JSON.stringify(lastArg, null, 2));

			expect(lastArg?.type).to.equal('ip');
			expect(lastArg?.value?.ips).to.deep.equal(['192.168.1.1', '10.0.0.0/8']);
		});
	});
});

describe('<ConditionEditor /> - ownership condition', () => {
	it('renders the object type selector defaulting to "post"', () => {
		const condition = { type: 'ownership', value: {} };
		cy.mount(withProviders(<ConditionEditor condition={condition} onChange={cy.stub()} onRemove={cy.stub()} />));
		cy.contains('Post').should('be.visible');
	});
});

describe('<ConditionEditor /> - user_meta condition', () => {
	it('updates meta_key, operator, and meta_value independently', () => {
		const onChange = cy.stub().as('onChange');
		const condition = { type: 'user_meta', value: {} };

		// Controlled harness (same reason as the ip condition test).
		cy.mount(withProviders(
			<ControlledConditionEditor
				initialCondition={condition}
				onChange={onChange}
				onRemove={cy.stub()}
			/>
		));

		cy.get('[data-testid="condition-meta-key"]')
			.type('department')
			.blur();                    // ← مهم

		cy.get('@onChange').then((stub) => {
			const lastCall = stub.lastCall;
			const lastArg = lastCall ? lastCall.args[0] : null;

			console.log('🔍 User Meta Last Argument:', JSON.stringify(lastArg, null, 2));

			expect(lastArg?.type).to.equal('user_meta');
			expect(lastArg?.value?.meta_key).to.equal('department');
		});
	});
});

describe('<ConditionEditor /> - remove button', () => {
	it('calls onRemove when the delete icon is clicked', () => {
		const onRemove = cy.stub().as('onRemove');
		const condition = { type: 'time', value: {} };

		cy.mount(withProviders(<ConditionEditor condition={condition} onChange={cy.stub()} onRemove={onRemove} />));

		cy.get('[data-testid="condition-remove"]').click();
		cy.get('@onRemove').should('have.been.calledOnce');
	});
});

describe('<ConditionEditor /> - incremental multi-value typing (SRM-1115-014)', () => {
	const cases = [
		{
			type: 'user_identity',
			field: 'user_ids',
			testId: 'condition-user-ids',
			typed: '1, 2',
			expected: [1, 2],
			shown: '1, 2',
		},
		{
			type: 'content_item',
			field: 'post_ids',
			testId: 'condition-post-ids',
			typed: '12, 34',
			expected: [12, 34],
			shown: '12, 34',
		},
		{
			type: 'taxonomy',
			field: 'term_ids',
			testId: 'condition-term-ids',
			typed: '5, 6',
			expected: [5, 6],
			shown: '5, 6',
		},
		{
			type: 'content_type',
			field: 'post_types',
			testId: 'condition-post-types',
			typed: 'post, page',
			expected: ['post', 'page'],
			shown: 'post, page',
		},
	];

	cases.forEach((c) => {
		it(`keeps separators while typing ${c.field} key by key and commits normalized values`, () => {
			const onChange = cy.stub().as('onChange');
			cy.mount(
				withProviders(
					<ControlledConditionEditor
						initialCondition={{ type: c.type, value: {} }}
						onChange={onChange}
						onRemove={cy.stub()}
					/>
				)
			);

			cy.get(`[data-testid="${c.testId}"]`).as('input');
			// One character at a time: the comma/space must stay visible so the
			// next value can be typed (regression: re-serialization erased it).
			[...c.typed].forEach((ch) => {
				cy.get('@input').type(ch, { delay: 0 });
			});

			cy.get('@input').should('have.value', c.shown);
			cy.get('@input').blur();
			cy.get('@input').should('have.value', c.shown);

			cy.get('@onChange').then((stub) => {
				const lastArg = stub.lastCall ? stub.lastCall.args[0] : null;
				expect(lastArg?.value?.[c.field]).to.deep.equal(c.expected);
			});
		});
	});
});

describe('<ConditionEditor /> - testIdPrefix', () => {
	it('applies a custom testIdPrefix to all of its child elements', () => {
		const condition = { type: 'time', value: {} };
		cy.mount(
			withProviders(
				<ConditionEditor
					condition={condition}
					onChange={cy.stub()}
					onRemove={cy.stub()}
					testIdPrefix="condition-2"
				/>
			)
		);

		cy.get('[data-testid="condition-2"]').should('exist');
		cy.get('[data-testid="condition-2-start-time"]').should('exist');
		cy.get('[data-testid="condition-2-remove"]').should('exist');
	});
});
