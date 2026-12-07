<?php

declare(strict_types=1);

namespace Cosray\Api;

use Cosray\Assets\Asset;
use Cosray\Context;
use Cosray\DateTime\Codec;
use Cosray\Field\Capability\Translatable;
use Cosray\Field\Entries as EntriesField;
use Cosray\Field\Field;
use Cosray\Node\Factory;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Cosray\Richtext\Inline;
use Cosray\Value\Blocks;
use DateTimeImmutable;
use stdClass;

/**
 * Nodes as the API delivers them. Every view shares the node's identity and
 * state. The resolved view adds `fields`, every value resolved for the
 * request locale through `Value::json()`, and the locales view does the same
 * with translated values by locale. The source view adds `content`, the
 * stored values of every locale without the field class.
 */
final class Serializer
{
	public function __construct(
		private readonly Context $context,
		private readonly Types $types,
	) {}

	/**
	 * @param ?list<string> $fields only these fields; null for all, unknown names are skipped
	 * @return array<string, mixed>
	 */
	public function node(object $node, View $view = View::Resolved, ?array $fields = null): array
	{
		$inner = Wrapper::unwrap($node);
		$data = Factory::dataFor($inner);
		$names = Factory::fieldNamesFor($inner);

		if ($fields !== null) {
			$names = array_values(array_intersect($names, $fields));
		}

		$paths = $this->context->narrow(is_array($data['paths'] ?? null) ? $data['paths'] : []);
		$wrapper = $node instanceof Wrapper ? $node : new Wrapper($inner, Factory::fieldNamesFor($inner), $this->types);
		$result = [
			'uid' => (string) $data['uid'],
			'type' => (string) ($data['type_handle'] ?? $this->types->get($inner::class, 'handle')),
			'handle' => $data['handle'] ?? null,
			'parent' => $data['parent'] ?? null,
			'locale' => $this->context->localeId(),
			'title' => $wrapper->title(),
			'path' => $this->path($paths),
			'paths' => $paths === [] ? new stdClass() : $paths,
			'published' => (bool) $data['published'],
			'hidden' => (bool) $data['hidden'],
			'created' => self::instant($data['created'] ?? null),
			'changed' => self::instant($data['changed'] ?? null),
			'deleted' => self::instant($data['deleted'] ?? null),
		];

		// A record has no publication; it is neither published nor hidden.
		if ((bool) $this->types->get($inner::class, 'record', false)) {
			unset($result['published'], $result['hidden']);
		}

		return [
			...$result,
			...match ($view) {
				View::Resolved => ['fields' => self::object($this->fields($inner, $names))],
				View::Locales => ['fields' => self::object($this->localeFields($inner, $names))],
				View::Source => ['content' => self::object($this->content($inner, $data, $names))],
			},
		];
	}

	/**
	 * A catalog asset: its file, its texts resolved for the locale, and a URL
	 * for every named size.
	 *
	 * @return array<string, mixed>
	 */
	public function asset(Asset $asset): array
	{
		$asset = $asset->at($this->context->origin());
		$sizes = [];

		foreach ($this->context->config->media->sizes->names() as $name) {
			$sizes[$name] = $asset->resizable() ? $asset->sizePath($name) : $asset->path();
		}

		$attribution = $asset->meta['attribution'] ?? null;
		$focal = $asset->meta['focal'] ?? null;

		return [
			'uid' => $asset->uid,
			'url' => $asset->path(),
			'filename' => $asset->filename,
			'kind' => $asset->kind,
			'mime' => $asset->mime,
			'bytes' => $asset->bytes,
			'width' => $asset->width,
			'height' => $asset->height,
			'alt' => $this->localized($asset->metaMap('alt')),
			'title' => $this->localized($asset->metaMap('title')),
			'caption' => $this->caption($asset->metaMap('caption')),
			'attribution' => is_string($attribution) ? $attribution : null,
			'focal' => is_array($focal) ? $focal : null,
			'sizes' => $sizes,
		];
	}

	/**
	 * The node's version as a strong entity tag. It changes with every write
	 * to the node or to an editor's working copy and is the same in every
	 * view, so a client can send it back in `If-Match`.
	 */
	public static function etag(object $node): string
	{
		$data = Factory::dataFor(Wrapper::unwrap($node));
		$draft = is_array($data['draft'] ?? null) ? $data['draft']['revision'] ?? '' : '';
		$version = implode('|', [
			$data['uid'] ?? '',
			$data['revision'] ?? '',
			$draft,
			$data['changed'] ?? '',
			$data['deleted'] ?? '',
		]);

		return '"' . substr(hash('sha256', $version), 0, 32) . '"';
	}

	/**
	 * @param list<string> $names
	 * @return array<string, mixed>
	 */
	private function fields(object $node, array $names): array
	{
		$fields = [];

		foreach ($names as $name) {
			$fields[$name] = Factory::fieldFor($node, $name)->value()->json();
		}

		return $fields;
	}

	/**
	 * @param list<string> $names
	 * @return array<string, mixed>
	 */
	private function localeFields(object $node, array $names): array
	{
		$translated = [];
		$fields = [];

		foreach ($names as $name) {
			$fields[$name] = self::localeField(Factory::fieldFor($node, $name), $translated);
		}

		if ($translated === []) {
			return $fields;
		}

		$owner = $translated[0][0]->owner;

		foreach (iterator_to_array($owner->selected()) as $locale) {
			$owner->withLocale($locale->alone(), static function () use ($translated, $locale): void {
				foreach ($translated as [$field, $values]) {
					$value = $field->value();
					$json = $value->json();
					$empty = in_array($json, [null, '', []], true) || $value instanceof Blocks && !$value->isset();

					if (!$empty) {
						$values->{$locale->id} = $json;
					}
				}
			});
		}

		return $fields;
	}

	/**
	 * The field's value, or where it is translated the map its values by
	 * locale go into. The rows of an entries field are never translated
	 * themselves, but their fields may be.
	 *
	 * @param list<array{Field, stdClass}> $translated
	 */
	private static function localeField(Field $field, array &$translated): mixed
	{
		if ($field instanceof EntriesField) {
			$rows = [];

			foreach ($field->value() as $entry) {
				$fields = [];

				foreach ($entry->fields() as $name => $sub) {
					$fields[$name] = self::localeField($sub, $translated);
				}

				$rows[] = ['uid' => $entry->uid(), 'type' => $field->rowHandle($entry->type), 'fields' => $fields];
			}

			return $rows;
		}

		if ($field instanceof Translatable && $field->isTranslatable()) {
			$translated[] = [$field, $values = new stdClass()];

			return $values;
		}

		return $field->value()->json();
	}

	/**
	 * @param array<mixed> $data
	 * @param list<string> $names
	 * @return array<string, mixed>
	 */
	private function content(object $node, array $data, array $names): array
	{
		$content = [];

		foreach ($names as $name) {
			$stored = $data['content'][$name] ?? [];
			$value = array_merge(Factory::fieldFor($node, $name)->structure(), is_array($stored) ? $stored : []);
			unset($value['type']);

			$values = $value['value'] ?? null;

			if ($this->context->narrowed() && is_array($values) && !array_is_list($values)) {
				$value['value'] = self::object($this->context->narrow($values));
			}

			$content[$name] = $value;
		}

		return $content;
	}

	/** @param array<mixed> $paths */
	private function path(array $paths): ?string
	{
		$locale = $this->context->locale();

		while ($locale) {
			$path = $paths[$locale->id] ?? null;

			if (is_string($path) && $path !== '') {
				return $path;
			}

			$locale = $locale->fallback();
		}

		return null;
	}

	/** @param ?array<array-key, mixed> $map */
	private function localized(?array $map): string
	{
		$value = $this->resolved($map, is_string(...));

		return is_string($value) ? $value : '';
	}

	/**
	 * @param ?array<string, mixed> $map
	 * @return ?array{html: string}
	 */
	private function caption(?array $map): ?array
	{
		$value = $this->resolved($map, static fn(mixed $entry): bool => Inline::text($entry) !== '');

		return $value === null ? null : ['html' => Inline::html($value)];
	}

	/**
	 * @param ?array<string, mixed> $map
	 * @param callable(mixed): bool $usable
	 */
	private function resolved(?array $map, callable $usable): mixed
	{
		$locale = $this->context->locale();

		while ($locale) {
			$value = $map[$locale->id] ?? null;

			if ($value !== '' && $usable($value)) {
				return $value;
			}

			$locale = $locale->fallback();
		}

		$neutral = $map['zxx'] ?? null;

		return $usable($neutral) ? $neutral : null;
	}

	private static function instant(mixed $value): ?string
	{
		return is_string($value) && $value !== '' ? Codec::format(new DateTimeImmutable($value)) : null;
	}

	/**
	 * @param array<string, mixed> $map
	 * @return array<string, mixed>|stdClass
	 */
	private static function object(array $map): array|stdClass
	{
		return $map === [] ? new stdClass() : $map;
	}
}
