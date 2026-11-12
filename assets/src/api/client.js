import axios from 'axios';
import i18n from '../i18n';

const config = window.ARM_CONFIG || {};

const apiClient = axios.create({
	baseURL: config.restUrl || '/wp-json/advanced-role-manager/v1',
	headers: {
		'X-WP-Nonce': config.nonce || '',
		'Content-Type': 'application/json',
	},
});

// Centralized error normalization so UI components can rely on a consistent
// shape: { message, status }.
apiClient.interceptors.response.use(
	(response) => response,
	(error) => {
		const status = error.response?.status;
		// WP-6B (I18N-001): the fallback is a translation key, resolved with
		// the ACTIVE language — the English locale no longer flips back to a
		// hardcoded Persian sentence on a transport-level failure.
		const message =
			error.response?.data?.message ||
			error.message ||
			i18n.t('common.unknownApiError');

		return Promise.reject({ status, message, original: error });
	}
);

export default apiClient;
