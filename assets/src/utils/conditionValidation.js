/**
 * Client-side condition-shape validation, mirroring the authoritative
 * server-side contract in includes/Rules/RuleRepository.php
 * (validate_condition). The server stays the single source of truth (and
 * re-validates everything); this exists purely so the Rules form can show
 * actionable, field-adjacent messages BEFORE the REST round-trip instead
 * of silently blocking submission (pre-release manual-testing defect).
 *
 * @param {object} condition e.g. { type: 'time', value: { start_time, ... } }
 * @returns {{ key: string, params?: object } | null} null when valid.
 */

const HHMM_RE = /^([01]\d|2[0-3]):[0-5]\d$/;

function isIpv4(host) {
	const octets = String(host).split('.');
	if (octets.length !== 4) return false;
	return octets.every((octet) => /^\d{1,3}$/.test(octet) && Number(octet) >= 0 && Number(octet) <= 255);
}

// Pragmatic IPv6 check: the server (PHP filter_var / IpHelper) remains the
// authority, so the client only needs to keep obviously broken input out.
const IPV6_RE = /^[0-9A-Fa-f]{0,4}(:[0-9A-Fa-f]{0,4}){1,7}$/;

function isIpv6(host) {
	const match = String(host).match(/::/g);
	return IPV6_RE.test(host) && (match ? match.length <= 1 : true);
}

function isIpHost(host) {
	return isIpv4(host) || isIpv6(host);
}

export function isValidIpEntry(entry) {
	if (typeof entry !== 'string' || entry.trim() === '') return false;
	if (!entry.includes('/')) return isIpHost(entry.trim());
	const [subnet, bits] = entry.trim().split('/', 2);
	if (!/^\d+$/.test(bits)) return false;
	const bitsNumber = parseInt(bits, 10);
	if (isIpv4(subnet)) return bitsNumber <= 32;
	if (isIpv6(subnet)) return bitsNumber <= 128;
	return false;
}

export function validateConditionShape(condition) {
	if (!condition || typeof condition !== 'object') {
		return { key: 'rules.conditionErrors.typeInvalid' };
	}
	const { type } = condition;
	const value = condition.value || {};

	switch (type) {
		case 'time': {
			const hasStart = Boolean(value.start_time);
			const hasEnd = Boolean(value.end_time);
			const hasDays = Array.isArray(value.days) && value.days.length > 0;
			if (!hasStart && !hasEnd && !hasDays) {
				return { key: 'rules.conditionErrors.timeEmpty' };
			}
			if (hasStart !== hasEnd) {
				return { key: 'rules.conditionErrors.timeIncomplete' };
			}
			if (hasStart && (!HHMM_RE.test(String(value.start_time)) || !HHMM_RE.test(String(value.end_time)))) {
				return { key: 'rules.conditionErrors.timeFormat' };
			}
			if (hasDays && !value.days.every((day) => Number.isInteger(Number(day)) && Number(day) >= 0 && Number(day) <= 6)) {
				return { key: 'rules.conditionErrors.daysInvalid' };
			}
			return null;
		}

		case 'ip': {
			const ips = Array.isArray(value.ips) ? value.ips : [];
			if (ips.length === 0) {
				return { key: 'rules.conditionErrors.ipRequired' };
			}
			for (const ip of ips) {
				if (!isValidIpEntry(ip)) {
					return { key: 'rules.conditionErrors.ipInvalid', params: { value: String(ip) } };
				}
			}
			return null;
		}

		case 'ownership': {
			// Intentional design (server RuleRepository): 'post' is the only
			// supported object type and carries no additional field - selecting
			// it already completes the condition.
			return null;
		}

		case 'user_meta': {
			if (String(value.meta_key ?? '').trim() === '') {
				return { key: 'rules.conditionErrors.metaKeyRequired' };
			}
			return null;
		}

		// v1.1.6 content-access condition types. The server re-validates
		// every one of them; these mirrors only keep the form honest.
		case 'role': {
			const roles = Array.isArray(value.roles) ? value.roles : [];
			if (roles.length === 0) {
				return { key: 'rules.conditionErrors.rolesRequired' };
			}
			return null;
		}

		case 'user_identity': {
			const ids = Array.isArray(value.user_ids) ? value.user_ids : [];
			if (ids.length === 0 || !ids.every((id) => Number.isInteger(Number(id)) && Number(id) > 0)) {
				return { key: 'rules.conditionErrors.userIdsRequired' };
			}
			return null;
		}

		case 'login_state': {
			if (!['authenticated', 'anonymous'].includes(String(value.state ?? ''))) {
				return { key: 'rules.conditionErrors.loginStateInvalid' };
			}
			return null;
		}

		case 'content_type': {
			const types = Array.isArray(value.post_types) ? value.post_types : [];
			if (types.length === 0) {
				return { key: 'rules.conditionErrors.postTypesRequired' };
			}
			return null;
		}

		case 'content_item': {
			const ids = Array.isArray(value.post_ids) ? value.post_ids : [];
			if (ids.length === 0 || !ids.every((id) => Number.isInteger(Number(id)) && Number(id) > 0)) {
				return { key: 'rules.conditionErrors.postIdsRequired' };
			}
			return null;
		}

		case 'taxonomy': {
			if (String(value.taxonomy ?? '').trim() === '') {
				return { key: 'rules.conditionErrors.taxonomyRequired' };
			}
			return null;
		}

		default:
			return { key: 'rules.conditionErrors.typeInvalid' };
	}
}
