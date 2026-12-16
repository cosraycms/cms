import type { ItemMeta } from './data';

export type ModalOptions = {
	hideClose?: boolean;
	label?: string;
	size?: 'compact' | 'wide' | 'stage';
	owner?: HTMLElement;
};

export type UploadResult = {
	ok: boolean;
	error?: string;
	uid?: string;
	filename?: string;
	url?: string;
	thumbUrl?: string;
	previewUrl?: string;
	mime?: string | null;
	bytes?: number | null;
	width?: number | null;
	height?: number | null;
	meta?: ItemMeta;
};

export type BridgeSystem = {
	locale: string;
	defaultLocale: string;
	locales: { id: string; title: string; fallback?: string | null }[];
	customLocales: string[];
	prefix: string;
	assets: string;
	debug: boolean;
	allowedFiles: { file: string[]; image: string[]; video: string[] };
	/** False where the page may not browse the media library: its controls only upload. */
	library?: boolean;
	/** False where the page offers no pages to link to: its links go to addresses and files. */
	pages?: boolean;
};

/**
 * The public runtime API for editor controls implemented as custom
 * elements — cosray's own and plugin-shipped ones alike. Installed by
 * the node editor; only available on panel editor pages.
 */
export type CosrayBridge = {
	version: 1;
	system(): BridgeSystem;
	upload(type: 'image' | 'file' | 'video', file: File): Promise<UploadResult>;
	modal: {
		open(
			render: (host: HTMLElement) => (() => void) | void,
			options?: ModalOptions,
		): { close(): void };
	};
	toast: {
		success(message: string): void;
		error(message: string): void;
	};
};

declare global {
	interface Window {
		Cosray?: CosrayBridge;
	}
}
