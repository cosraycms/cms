// The session's CSRF token, which the server requires on every unsafe
// request; the document carries it in a meta tag.

export const HEADER = 'X-CSRF-Token';
export const EVENT = 'cosray:csrf-expired';
// An embedded editor whose session is over refuses its requests likewise.
export const SESSION_EVENT = 'cosray:embed-expired';

/** @returns {string} */
export function csrfToken() {
	return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

/**
 * Raises the refusal event for a fetch() response that is the server's
 * refusal of the token, or of a request in an embedded editor whose session
 * is over; htmx raises it from the HX-Trigger header itself. The event's
 * dialog reports the refusal, so a caller need not.
 *
 * @param {Response} response
 * @returns {boolean} Whether the response was such a refusal.
 */
export function noticeRefusal(response) {
	const event = { 403: EVENT, 401: SESSION_EVENT }[response.status];

	if (event !== undefined && response.headers.get('HX-Trigger') === event) {
		document.dispatchEvent(new CustomEvent(event));

		return true;
	}

	return false;
}
