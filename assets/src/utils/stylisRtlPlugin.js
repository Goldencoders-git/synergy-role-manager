/**
 * Minimal RTL flipping plugin for stylis, used only when the active UI
 * language is Persian. We intentionally avoid pulling in the
 * `stylis-plugin-rtl` package (not present in the project's package.json)
 * and instead flip the small set of directional CSS properties that MUI
 * + our own components actually rely on. This is a deliberately narrow
 * implementation matched to this app's real usage, not a general-purpose
 * RTL engine.
 *
 * Handles: margin/padding-left/right, left/right positioning, text-align,
 * border-left/right. It deliberately does NOT touch the MUI Drawer's
 * physical `left: 0` / `right: 0` position declarations: MUI v7 already
 * resolves the anchor for RTL (see Drawer getAnchor(): an RTL context maps
 * anchor 'left' -> positioned at the START side physically), so any
 * additional physical flip here produced a DOUBLE flip (F-RTL-1), landing
 * the plugin sidebar on the wrong physical side where it overlapped the
 * main content instead of resting beside it.
 */

const SWAP_PAIRS = [
	['margin-left', 'margin-right'],
	['padding-left', 'padding-right'],
	['border-left', 'border-right'],
	['border-top-left-radius', 'border-top-right-radius'],
	['border-bottom-left-radius', 'border-bottom-right-radius'],
];

function flipProperty(property) {
	for (const [a, b] of SWAP_PAIRS) {
		if (property === a) return b;
		if (property === b) return a;
	}
	// DO NOT flip physical `left` / `right` position declarations
	// unconditionally: MUI v7's Drawer already resolves its anchor for RTL
	// (getAnchor() maps anchor 'left' to a physically START-side element),
	// and re-flipping the emitted `left/right` CSS produces a double flip
	// (the plugin sidebar landing on the wrong physical side, F-RTL-1).
	// Emotion styles that genuinely need a physical left/right flip should
	// already be expressed with logical properties (e.g. insetInlineStart)
	// where the direction matters.
	return property;
}

function flipTextAlign(value) {
	if (value === 'left') return 'right';
	if (value === 'right') return 'left';
	return value;
}

/**
 * Stylis 4.x plugin signature: (element) => void | string
 * We operate on "decl" (declaration) elements, mutating `element.props`
 * (the property name) and leaving values untouched except for text-align.
 */
const rtlPlugin = (element) => {
	if (element.type !== 'decl') {
		return;
	}

	const prop = Array.isArray(element.props) ? element.props[0] : element.props;

	if (prop === 'text-align') {
		element.return = `text-align:${flipTextAlign(element.children)};`;
		return;
	}

	const flipped = flipProperty(prop);
	if (flipped !== prop) {
		element.return = `${flipped}:${element.children};`;
	}
};

export default rtlPlugin;
