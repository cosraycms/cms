<?php

declare(strict_types=1);

namespace Cosray\Assets;

use Cosray\Config;

/** A row from the asset catalog. */
final class Asset
{
	private const array RESIZABLE = ['image/avif', 'image/gif', 'image/jpeg', 'image/png', 'image/webp'];

	/**
	 * Coarse classification for pickers and tiles. `list.tpql` filters on
	 * the same mime prefixes, so the two have to move together.
	 */
	public string $kind {
		get => self::classify($this->mime);
	}

	/** @param array<string, mixed> $meta */
	public function __construct(
		public readonly string $uid,
		public readonly string $disk,
		public readonly string $key,
		public readonly string $filename,
		public readonly ?string $mime = null,
		public readonly ?int $bytes = null,
		public readonly ?int $width = null,
		public readonly ?int $height = null,
		public readonly array $meta = [],
		private readonly string $assetsBase = '/assets',
		private readonly string $cacheBase = '/cache',
		private readonly Sizes $sizes = new Sizes([]),
	) {}

	/** @param array<mixed> $row */
	public static function fromRow(array $row, Config $config): self
	{
		$meta = json_decode((string) ($row['meta'] ?? '{}'), true);
		$prefix = $config->app->urlPrefix;

		return new self(
			uid: (string) $row['uid'],
			disk: (string) $row['disk'],
			key: (string) $row['key'],
			filename: (string) $row['filename'],
			mime: isset($row['mime']) ? (string) $row['mime'] : null,
			bytes: isset($row['bytes']) ? (int) $row['bytes'] : null,
			width: isset($row['width']) ? (int) $row['width'] : null,
			height: isset($row['height']) ? (int) $row['height'] : null,
			meta: is_array($meta) ? $meta : [],
			assetsBase: $prefix . '/' . trim($config->path->assets, '/'),
			cacheBase: $prefix . '/' . trim($config->path->cache, '/'),
			sizes: $config->media->sizes,
		);
	}

	/** The asset with absolute URLs, starting with a scheme and host. */
	public function at(string $origin): self
	{
		return clone($this, [
			'assetsBase' => $origin . $this->assetsBase,
			'cacheBase' => $origin . $this->cacheBase,
		]);
	}

	/**
	 * Root-relative URL of the original. The URL equals the file's path
	 * below the public directory, so the web server serves it natively.
	 */
	public function path(): string
	{
		return "{$this->assetsBase}/" . $this->encode($this->key);
	}

	/**
	 * Root-relative URL of a named rendition. Served natively once generated;
	 * misses fall through to the cache route.
	 */
	public function sizePath(string $size, string $variant = ''): string
	{
		return $this->renditionPath($this->sizes->get($size), $variant);
	}

	/** The same for a size at hand. A use's crop or focal point adds its signed variant. */
	public function renditionPath(SizeSpec $spec, string $variant = ''): string
	{
		return "{$this->cacheBase}/" . $this->encode(dirname($this->key) . '/' . $this->renditionFile($spec, $variant));
	}

	/** A rendition's name: `{stem}-{size}~{fingerprint}{variant}.{ext}`. */
	public function renditionFile(SizeSpec $spec, string $variant = ''): string
	{
		$base = basename($this->key);
		$dot = strrpos($base, '.');
		[$stem, $ext] = $dot === false || $dot === 0 ? [$base, ''] : [substr($base, 0, $dot), substr($base, $dot)];
		$format = $this->format($spec);
		$ext = $format === null ? $ext : ".{$format->extension()}";

		return "{$stem}-{$spec->name}~{$spec->fingerprint()}{$variant}{$ext}";
	}

	/**
	 * What a rendition's name says, whether it is one of this asset or not: the
	 * size, the fingerprint and for a variant its recipe and signature; null for
	 * another name.
	 *
	 * @return ?list<string>
	 */
	public function renditionParts(string $file): ?array
	{
		$stem = pathinfo($this->key, PATHINFO_FILENAME);

		if (!str_starts_with($file, "{$stem}-")) {
			return null;
		}

		$parts = explode('~', substr($file, strlen($stem) + 1));

		if (count($parts) !== 2 && count($parts) !== 4) {
			return null;
		}

		$last = (string) array_pop($parts);

		return [...$parts, explode('.', $last, 2)[0]];
	}

	/**
	 * What a size turns this asset into, null for its own format. A GIF stays one,
	 * as the catalog cannot tell an animated one, which stays a copy of its original.
	 */
	public function format(SizeSpec $spec): ?Format
	{
		return $this->mime === 'image/gif' ? null : $spec->format;
	}

	public function spec(string $size): SizeSpec
	{
		return $this->sizes->get($size);
	}

	/**
	 * The size of the file at a size, the original without one; nulls when it is
	 * unknown, as an animated GIF stays a copy of its original and the catalog
	 * cannot tell one.
	 *
	 * @return array{?int, ?int}
	 */
	public function dimensions(?SizeSpec $spec = null, ?Transform $transform = null): array
	{
		if ($this->width === null || $this->height === null) {
			return [null, null];
		}

		if (!$this->resizable()) {
			return [$this->width, $this->height];
		}

		if ($this->mime === 'image/gif') {
			return [null, null];
		}

		$recipe = Recipe::for($this->width, $this->height, $spec ?? Sizes::original(), $transform);

		return [$recipe->width, $recipe->height];
	}

	/** Whether the resize pipeline can process this asset. */
	public function resizable(): bool
	{
		return in_array($this->mime, self::RESIZABLE, true);
	}

	/**
	 * A mime type reduced to the vocabulary the panel filters on. Audio,
	 * documents and an unreadable type all land on `file`.
	 */
	public static function classify(?string $mime): string
	{
		if ($mime === null) {
			return 'file';
		}

		return match (true) {
			str_starts_with($mime, 'image/') => 'image',
			str_starts_with($mime, 'video/') => 'video',
			default => 'file',
		};
	}

	/**
	 * Locale map for a catalog meta key, or null when absent.
	 *
	 * @return ?array<string, mixed>
	 */
	public function metaMap(string $key): ?array
	{
		$value = $this->meta[$key] ?? null;

		return is_array($value) ? $value : null;
	}

	private function encode(string $path): string
	{
		return implode('/', array_map(rawurlencode(...), explode('/', $path)));
	}
}
