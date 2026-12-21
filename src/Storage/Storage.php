<?php

declare(strict_types=1);

namespace Cosray\Storage;

use Cosray\Config;
use Cosray\Util\Path;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Normalizer;
use Transliterator;

/**
 * Storage seam for the asset pool.
 *
 * Keys are sharded per-asset paths like `ab/abcdefghij123/logo.png`,
 * relative to the disk root. The only disk in phase 1a is `local`, rooted
 * at the public assets directory. path() resolves a key to an absolute
 * local file, which the resize pipeline, Response::file() and X-Sendfile
 * require; a non-local disk will need a temp-download strategy for those
 * before it can exist.
 */
class Storage
{
	public readonly string $disk;
	protected readonly Filesystem $filesystem;
	protected readonly string $root;

	public function __construct(Config $config)
	{
		$this->disk = 'local';
		$this->root = rtrim($config->path->public, '\\/') . '/' . trim($config->path->assets, '/');
		$this->filesystem = new Filesystem(new LocalFilesystemAdapter($this->root));
	}

	/**
	 * The pool key for an asset: `{uid[:2]}/{uid}/{slug}`. One directory
	 * per asset, so slugs can never collide. Names whose slug loses its
	 * stem (e.g. all-CJK filenames) fall back to the uid as stem.
	 */
	public static function key(string $uid, string $filename): string
	{
		$slug = self::slug($filename);

		if ($slug === '' || str_starts_with($slug, '.')) {
			$slug = $uid . $slug;
		}

		return substr($uid, 0, 2) . "/{$uid}/{$slug}";
	}

	/**
	 * Conservative lowercase slug of an uploaded filename, safe as URL
	 * path segment and pool basename. May return an empty string or a
	 * bare extension for names without transliterable characters.
	 */
	public static function slug(string $filename): string
	{
		$slug = Normalizer::normalize($filename, Normalizer::FORM_C) ?: $filename;
		$latin = Transliterator::create('Any-Latin; Latin-ASCII')?->transliterate($slug);

		if (is_string($latin)) {
			$slug = $latin;
		}

		$slug = mb_strtolower($slug);
		$slug = preg_replace('/\s+/u', '-', $slug) ?? '';
		$slug = preg_replace('/[^a-z0-9._-]/', '', $slug) ?? '';
		$slug = preg_replace('/-{2,}/', '-', $slug) ?? '';
		$slug = preg_replace('/\.{2,}/', '.', $slug) ?? '';

		// A leading dot survives so key() can keep the
		// extension when it swaps in the uid as stem.
		return rtrim(ltrim($slug, '-'), '-.');
	}

	public function write(string $key, string $contents): void
	{
		$this->filesystem->write($key, $contents);
	}

	/** @param resource $stream */
	public function writeStream(string $key, mixed $stream): void
	{
		$this->filesystem->writeStream($key, $stream);
	}

	public function read(string $key): string
	{
		return $this->filesystem->read($key);
	}

	public function delete(string $key): void
	{
		$this->filesystem->delete($key);
	}

	/** Removes an asset's whole pool directory (`{shard}/{uid}/`). */
	public function deleteDirectory(string $path): void
	{
		$this->filesystem->deleteDirectory($path);
	}

	public function exists(string $key): bool
	{
		return $this->filesystem->fileExists($key);
	}

	public function move(string $source, string $target): void
	{
		$this->filesystem->move($source, $target);
	}

	/** Absolute local path for an existing key; only valid on the local disk. */
	public function path(string $key): string
	{
		return Path::inside($this->root, $key, checkIsFile: true);
	}
}
