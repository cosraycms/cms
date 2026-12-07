// Embeds the asset library in a control's dialog. The server renders the
// picker (search, tiles, further pages) and htmx drives it; this loads it
// into place and reports the asset of a picked tile. Where the page may
// not browse the library, an upload takes its place.

import { cosray } from './bridge.js';
import { __ } from './locale.js';
import { panelBase } from './runtime.js';

/**
 * An asset as the picker hands it over.
 *
 * @typedef {import('../types/data').AssetInfo & { uid: string, thumbUrl: string }} LibraryItem
 */

/**
 * @typedef {object} BrowseOptions
 * @property {'image' | 'video' | 'file' | null} [kind] Images or videos narrow the listing; a file
 *     context accepts every kind, so it browses the whole pool.
 * @property {string | null} [selected] The uid of the current pick, marked in the grid.
 * @property {(item: LibraryItem) => void} pick
 */

/**
 * Whether the page's controls browse the media library. An embedded editor
 * can be limited to uploads, as the library is one for all who edit.
 */
export function libraryOffered() {
	return window.Cosray?.system().library !== false;
}

/**
 * An upload in place of the library: the new file is handed over like a pick.
 *
 * @param {HTMLElement} container
 * @param {BrowseOptions} options
 * @returns {() => void} Stops reporting picks.
 */
function uploadInstead(container, { kind = null, pick }) {
	const type = kind ?? 'file';
	let stopped = false;
	const file = document.createElement('input');
	file.type = 'file';
	file.hidden = true;
	file.accept = cosray()
		.system()
		.allowedFiles[type].map((suffix) => `.${suffix}`)
		.join(',');
	const trigger = document.createElement('button');
	trigger.type = 'button';
	trigger.className = 'cms-button cms-button-secondary';
	trigger.textContent = __('upload:from-device');
	trigger.addEventListener('click', () => file.click());
	const status = document.createElement('p');
	status.setAttribute('role', 'status');

	file.addEventListener('change', async () => {
		const chosen = file.files?.[0];
		file.value = '';

		if (!chosen) return;

		trigger.disabled = true;
		status.className = '';
		status.textContent = __('upload:uploading');
		const result = await cosray().upload(type, chosen);

		if (stopped) return;

		trigger.disabled = false;

		if (!result.ok || !result.uid) {
			// A toast would wait behind the dialog the upload sits in.
			status.className = 'cms-field-error';
			status.textContent = result.error ?? __('upload:failed');

			return;
		}

		status.textContent = result.filename ?? '';
		pick({
			uid: result.uid,
			filename: result.filename ?? '',
			url: result.url ?? '',
			thumbUrl: result.thumbUrl ?? result.url ?? '',
			kind: type,
			mime: result.mime,
			bytes: result.bytes,
			width: result.width,
			height: result.height,
			meta: result.meta,
		});
	});

	container.replaceChildren(file, trigger, status);

	return () => {
		stopped = true;
	};
}

/**
 * @param {HTMLElement} container
 * @param {BrowseOptions} options
 * @returns {() => void} Stops reporting picks.
 */
export function browseLibrary(container, { kind = null, selected = null, pick }) {
	if (!libraryOffered()) {
		return uploadInstead(container, { kind, pick });
	}

	const params = new URLSearchParams();

	if (kind === 'image' || kind === 'video') {
		params.set('kind', kind);
	}

	if (selected) {
		params.set('file', selected);
	}

	const query = params.toString();

	/** @param {MouseEvent} event */
	function click(event) {
		const tile = event.target instanceof Element ? event.target.closest('[data-pick]') : null;

		if (!(tile instanceof HTMLElement) || !container.contains(tile)) {
			return;
		}

		for (const other of container.querySelectorAll('[data-pick]')) {
			other.classList.toggle('is-active', other === tile);
		}

		pick(JSON.parse(tile.dataset.pick ?? '{}'));
	}

	// Loading the library leaves the editor where it is, unsaved edits and all.
	container.dataset.dirtyBypass = '';
	container.addEventListener('click', click);
	void htmx.ajax('GET', `${panelBase()}media/picker${query === '' ? '' : `?${query}`}`, {
		target: container,
		swap: 'innerHTML',
	});

	return () => container.removeEventListener('click', click);
}
