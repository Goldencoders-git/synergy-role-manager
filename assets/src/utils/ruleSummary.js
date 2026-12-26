/**
 * Readable rule text (v1.1.6).
 *
 * The visual rule builder shows what a rule MEANS, not only its stored
 * fields. These helpers build those sentences from the same rule object the
 * server stores, so a summary can never describe something the engine would
 * not do.
 */

export const TARGET_TYPES = ['capability', 'post_type', 'post', 'taxonomy', 'media'];
export const ACTIONS = ['allow', 'deny', 'redirect', 'message'];
export const CONDITION_TYPES = [
	'role',
	'user_identity',
	'login_state',
	'content_type',
	'content_item',
	'taxonomy',
	'ownership',
	'user_meta',
	'time',
	'ip',
];

/** @param {object} rule */
export function targetText(rule, t) {
	const type = rule.target_type || 'capability';
	const value = rule.target_value || '';

	if (type === 'capability') {
		return `${t('contentAccess.targetTypes.capability')}: ${rule.capability_key || '—'}`;
	}
	if (type === 'post_type') {
		return `${t('contentAccess.targetTypes.post_type')}: ${value || '—'}`;
	}
	if (type === 'post') {
		return `${t('contentAccess.targetTypes.post')}: #${value || '—'}`;
	}
	if (type === 'taxonomy') {
		return `${t('contentAccess.targetTypes.taxonomy')}: ${value || '—'}`;
	}
	if (type === 'media') {
		return value
			? `${t('contentAccess.targetTypes.media')}: #${value}`
			: t('contentAccess.targetTypes.media');
	}
	return value || '—';
}

/** @param {object} condition */
export function conditionText(condition, t) {
	const value = condition?.value || {};

	switch (condition?.type) {
		case 'role': {
			const roles = value.roles || [];
			const logicKey = value.match === 'all' ? 'roleMatchAll' : 'roleMatchAny';
			return `${t('rules.conditionTypes.role')}: ${roles.join(', ') || '—'} (${t(`rules.fields.${logicKey}`)})`;
		}
		case 'user_identity':
			return `${t('rules.conditionTypes.user_identity')}: ${(value.user_ids || []).join(', ') || '—'}`;
		case 'login_state':
			return `${t('rules.conditionTypes.login_state')}: ${
				value.state === 'anonymous' ? t('rules.fields.loginAnonymous') : t('rules.fields.loginAuthenticated')
			}`;
		case 'content_type':
			return `${t('rules.conditionTypes.content_type')}: ${(value.post_types || []).join(', ') || '—'}`;
		case 'content_item':
			return `${t('rules.conditionTypes.content_item')}: ${(value.post_ids || []).join(', ') || '—'}`;
		case 'taxonomy': {
			const terms = (value.term_ids || []).join(', ');
			return `${t('rules.conditionTypes.taxonomy')}: ${value.taxonomy || '—'}${terms ? ` (${terms})` : ''}`;
		}
		case 'ownership':
			return t('rules.conditionTypes.ownership');
		case 'user_meta':
			return `${t('rules.conditionTypes.user_meta')}: ${value.meta_key || '—'} ${value.operator || 'equals'} "${value.meta_value || ''}"`;
		case 'time': {
			const days = (value.days || []).map((day) => t(`rules.weekdays.${day}`)).join(', ');
			const range = value.start_time && value.end_time ? `${value.start_time}–${value.end_time}` : '';
			return [t('rules.conditionTypes.time'), range, days].filter(Boolean).join(': ');
		}
		case 'ip':
			return `${t('rules.conditionTypes.ip')}: ${(value.ips || []).join(', ') || '—'}`;
		default:
			return condition?.type || '—';
	}
}

/** @param {object} rule */
export function conditionsText(rule, t) {
	const conditions = rule.conditions || [];
	if (conditions.length === 0) {
		return t('contentAccess.summaryNoConditions');
	}
	const joiner = (rule.match_logic || 'AND') === 'OR' ? ` ${t('contentAccess.or')} ` : ` ${t('contentAccess.and')} `;
	return conditions.map((condition) => conditionText(condition, t)).join(joiner);
}

/** @param {object} rule */
export function actionText(rule, t) {
	const action = rule.rule_action || 'deny';
	return t(`contentAccess.actions.${action}`);
}

/** Full human-readable sentence for one rule. */
export function ruleSummary(rule, t) {
	return t('contentAccess.summaryText', {
		action: actionText(rule, t),
		target: targetText(rule, t),
		conditions: conditionsText(rule, t),
	});
}
