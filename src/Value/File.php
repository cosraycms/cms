<?php

declare(strict_types=1);

namespace Cosray\Value;

use Cosray\Assets\Asset;
use Cosray\Exception\RuntimeException;
use Cosray\Field\Capability\Translatable;
use Cosray\Field\Field;
use Cosray\Field\Owner;
use Cosray\Markup;
use Cosray\Richtext\Inline;
use Cosray\Schema\TranslateMode;
use Override;

use function Cosray\escape;

/**
 * @property-read Field&Translatable $field
 */
class File extends Value
{
	public function __construct(
		Owner $owner,
		Field&Translatable $field,
		ValueContext $context,
		protected int $index = 0,
	) {
		parent::__construct($owner, $field, $context);
	}

	#[Override]
	public function __toString(): string
	{
		return $this->publicPath();
	}

	public function title(): string
	{
		return $this->textValue('title', $this->index);
	}

	/** The caption's HTML, escaped by construction. */
	public function caption(): Markup
	{
		return new Markup(Inline::html($this->captionValue()));
	}

	public function captionText(): string
	{
		return Inline::text($this->captionValue());
	}

	public function url(): string
	{
		$url = $this->owner->origin() . $this->publicPath();

		if ($url = filter_var($url, FILTER_VALIDATE_URL)) {
			return $url;
		}

		throw new RuntimeException('Invalid file url');
	}

	/**
	 * Root-relative URL of the asset. Equal to the file's path below the
	 * public directory, so the web server serves it without PHP.
	 */
	public function publicPath(): string
	{
		return $this->asset($this->index)?->path() ?? '';
	}

	public function filename(): string
	{
		return $this->getFileName($this->index);
	}

	public function mimetype(): string
	{
		return $this->asset($this->index)->mime ?? '';
	}

	/** @return ?array<mixed> */
	#[Override]
	public function raw(): ?array
	{
		return $this->fileItem($this->index);
	}

	/** @return ?array<string, mixed> null without a file or when its asset is gone */
	#[Override]
	public function json(): ?array
	{
		$asset = $this->asset($this->index);

		if ($asset === null) {
			return null;
		}

		return [
			'uid' => $asset->uid,
			'url' => $this->owner->origin() . $this->publicPath(),
			'filename' => $asset->filename,
			'mime' => $asset->mime,
			'bytes' => $asset->bytes,
			'title' => $this->title(),
			'caption' => Inline::text($this->captionValue()) === '' ? null : ['html' => (string) $this->caption()],
		];
	}

	public function count(): int
	{
		return count($this->files());
	}

	#[Override]
	public function isset(): bool
	{
		return $this->fileItem($this->index) !== null;
	}

	/**
	 * Attributes as they stand in a tag, escaped. Null and false leave one out,
	 * and true prints a name alone.
	 *
	 * @param array<array-key, string|int|bool|null> $attributes
	 */
	protected function printed(array $attributes): string
	{
		$html = '';

		foreach ($attributes as $name => $value) {
			if ($value === true) {
				$html .= ' ' . escape((string) $name);
			} elseif ($value !== null && $value !== false) {
				$html .= sprintf(' %s="%s"', escape((string) $name), escape((string) $value));
			}
		}

		return $html;
	}

	protected function asset(int $index): ?Asset
	{
		$uid = (string) ($this->fileItem($index)['uid'] ?? '');

		return $uid === '' ? null : $this->owner->assets()->get($uid);
	}

	/** @return array<mixed> */
	protected function files(): array
	{
		$value = $this->data['value'] ?? [];

		if (
			!isset($this->data['type'])
			&& isset($this->data['files'])
			&& is_array($this->data['files'])
		) {
			if (
				$this->field->translateMode() === TranslateMode::Asymmetric
				&& !array_is_list($this->data['files'])
			) {
				return $this->effectiveFiles($this->data['files']);
			}

			return $this->data['files'];
		}

		if (!is_array($value)) {
			return [];
		}

		if ($this->field->translateMode() === TranslateMode::Asymmetric) {
			return $this->effectiveFiles($value);
		}

		$files = $value[Field::NEUTRAL_LOCALE] ?? [];

		return is_array($files) ? $files : [];
	}

	/** @return ?array<mixed> */
	protected function fileItem(int $index): ?array
	{
		$item = $this->files()[$index] ?? null;

		return is_array($item) ? $item : null;
	}

	/**
	 * @param array<string, mixed> $map
	 * @return array<mixed>
	 */
	protected function effectiveFiles(array $map): array
	{
		$locale = $this->locale;

		while ($locale) {
			$files = $map[$locale->id] ?? null;

			if ($this->hasFile($files)) {
				return $files;
			}

			$locale = $locale->fallback();
		}

		$files = $map[Field::NEUTRAL_LOCALE] ?? null;

		return $this->hasFile($files) ? $files : [];
	}

	protected function hasFile(mixed $files): bool
	{
		if (!is_array($files)) {
			return false;
		}

		foreach ($files as $file) {
			if (is_array($file) && ($file['uid'] ?? null)) {
				return true;
			}
		}

		return false;
	}

	protected function getFileName(int $index): string
	{
		return $this->asset($index)->filename ?? '';
	}

	/**
	 * Per-use meta wins only when it is non-empty for the effective
	 * locale; otherwise the asset's catalog default applies.
	 */
	protected function textValue(string $key, int $index): string
	{
		$item = $this->fileItem($index) ?? [];
		$value = $item['meta'][$key] ?? null;

		if (!is_array($value) && !isset($this->data['type']) && array_key_exists($key, $item)) {
			$value = $item[$key];
		}

		$result = $this->textFrom($value);

		if ($result !== '') {
			return $result;
		}

		return $this->textFrom($this->asset($index)?->metaMap($key));
	}

	/** A document or a plain string, per use or else the catalog's. */
	protected function captionValue(): mixed
	{
		$own = $this->fileItem($this->index)['meta']['caption'] ?? null;
		$own = is_array($own) ? $this->effective($own) : null;

		if ($this->filled($own)) {
			return $own;
		}

		$catalog = $this->asset($this->index)?->metaMap('caption');

		return $catalog === null ? null : $this->effective($catalog);
	}

	protected function textFrom(mixed $value): string
	{
		if (!is_array($value)) {
			return is_string($value) || is_numeric($value) ? (string) $value : '';
		}

		$value = $this->effective($value);

		if (is_string($value) || is_numeric($value)) {
			return (string) $value;
		}

		return '';
	}
}
