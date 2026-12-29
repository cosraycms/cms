// The session's CSRF token, which the server requires on every unsafe
// request; the document carries it in a meta tag.

export const HEADER = 'X-CSRF-Token';
export const EVENT = 'cosray:csrf-expired';
// An embedded editor whose session is over refuses its requests likewise.
export const SESSION_EVENT = 'cosray:embed-expired';
// Maintenance mode refuses requests that write.
export const MAINTENANCE_EVENT = 'cosray:maintenance';

export const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);

/** @returns {string} */
export function csrfToken() {
	return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

/**
 * Raises the refusal event for a fetch() response that is the server's
 * refusal of the token, of a request in an embedded editor whose session
 * is over, or of a write during maintenance mode; htmx raises it from the
 * HX-Trigger header itself. The event's dialog or toast reports the
 * refusal, so a caller need not.
 *
 * @param {Response} response
 * @param {{ quiet?: boolean }} [detail] Quiet for a request the user did not make.
 * @returns {boolean} Whether the response was such a refusal.
 */
export function noticeRefusal(response, detail = {}) {
	const event = { 403: EVENT, 401: SESSION_EVENT, 503: MAINTENANCE_EVENT }[response.status];

	if (event !== undefined && response.headers.get('HX-Trigger') === event) {
		document.dispatchEvent(new CustomEvent(event, { detail }));

		return true;
	}

	return false;
}
