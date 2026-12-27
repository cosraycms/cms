// Loads the panel anew once it was updated on the server. Links swap pages
// into the document, which keeps the modules and styles it loaded, so after a
// deploy the old ones would handle the new markup until a reload. Each page
// names the assets it was rendered for; a link to one with others reloads.

import { assetsBase } from '../lib/runtime.js';
import { autosaved, keeping } from './autosave.js';
import { release } from './dirty.js';

const MARK = 'meta[name="panel-assets"]';
const REGIONS = ['main', 'frame'];

/**
 * @typedef {object} SwapTask
 * @property {string} [type]
 * @property {unknown} [target]
 * @property {ParentNode} [fragment]
 */

/** @typedef {{ ctx?: { sourceElement?: unknown, push?: unknown }, tasks?: SwapTask[] }} SwapDetail */

/**
 * @param {Event} event
 */
function refresh(event) {
	const { ctx, tasks } = /** @type {CustomEvent<SwapDetail>} */ (event).detail ?? {};
	const page = tasks?.find((task) => task.type === 'main');
	const mark = page?.fragment?.querySelector(MARK);

	if (!(mark instanceof HTMLMetaElement)) {
		return;
	}

	mark.remove();

	// Only a link leaves the page as it is: a form's answer may hold what was
	// typed, and a dialog shows its page beside an editor. The address is the
	// new page's already, unless the link keeps it.
	if (
		mark.content === assetsBase() ||
		!(ctx?.sourceElement instanceof HTMLAnchorElement) ||
		ctx.push === 'false' ||
		!(page?.target instanceof Element) ||
		!REGIONS.includes(page.target.id)
	) {
		return;
	}

	// An autosave on its way would end with the page; the next link reloads then.
	if (keeping() && !autosaved()) {
		return;
	}

	event.preventDefault();
	release();
	window.location.reload();
}

/** @returns {() => void} */
export function install() {
	document.addEventListener('htmx:before:swap', refresh);

	return () => document.removeEventListener('htmx:before:swap', refresh);
}
