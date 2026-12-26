<?php

declare(strict_types=1);

namespace Cosray\Api;

use Celema\Core\Exception\HttpBadRequest;
use Celema\Core\Exception\HttpConflict;
use Celema\Sire\Issue;
use Closure;
use Cosray\Actor;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Node\Factory;
use Cosray\Node\Parents;
use Cosray\Node\Store;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;

/**
 * Turns API request bodies into node writes. A body uses the source view:
 * `content` holds stored values without the field class, which the writer
 * adds; the derived members of the representation are ignored, so a node
 * read in the source view can be written back as it is.
 */
final class Writer
{
	private const array DERIVED = ['locale', 'title', 'path', 'created', 'changed', 'deleted', 'fields'];
	private const array MEMBERS = ['type', 'uid', 'handle', 'parent', 'published', 'hidden', 'paths', 'content'];

	/** Matches the check on `nodes.uid`. */
	private const string UID = '/^(?!.*[.][.])[A-Za-z0-9](?:[A-Za-z0-9._-]{0,62}[A-Za-z0-9])?$/D';

	private readonly Store $store;
	private readonly Parents $parents;

	public function __construct(
		private readonly Context $context,
		private readonly Cms $cms,
		private readonly Types $types,
	) {
		$this->store = Store::of($context, $cms, $types);
		$this->parents = new Parents($cms, $types);
	}

	/**
	 * Runs the work in a transaction that holds the node, so what the work
	 * reads of it, such as the version an `If-Match` names, stays current
	 * until its writes are done.
	 *
	 * @template T
	 *
	 * @param Closure(): T $work
	 * @return T
	 */
	public function exclusive(string $uid, Closure $work): mixed
	{
		return $this->context->db->transaction(function () use ($uid, $work): mixed {
			$this->store->lock($uid);

			return $work();
		});
	}

	/**
	 * Members the body leaves out start empty, content fields at their defaults.
	 *
	 * @param class-string $class
	 * @param array<array-key, mixed> $body
	 * @return string the new node's uid
	 */
	public function create(string $class, array $body, Actor $actor, ?string $uid = null): string
	{
		self::assertMembers($body);
		self::assertUid($uid);
		$node = $this->cms->nodeFactory()->blueprint($class, $this->context, $this->cms);
		$this->assertPublication($node, $body);
		$this->assertLocales($body['paths'] ?? null, ['paths'], '`paths`');
		$parent = self::nullableString($body, 'parent', null);
		$this->parents->assertAllows($parent, $class);
		$data = [
			'published' => self::bool($body, 'published', false),
			'hidden' => self::bool($body, 'hidden', false),
			'locked' => false,
			'handle' => self::nullableString($body, 'handle', null),
			'parent' => $parent,
			'paths' => self::paths($body, []),
			'content' => $this->content($node, $this->withDefaults($node, $this->given($body))),
		];

		if ($uid !== null) {
			$data['uid'] = $uid;
		}

		return $this->store->create($node, $data, $this->context->locales(), $actor)['uid'];
	}

	/**
	 * Checks the values a new node starts with in the panel's editor, as
	 * an embedding application gives them: fields of the type in the shape
	 * `content` has in a write, each `value` a map by locale.
	 *
	 * @param class-string $class
	 * @param array<array-key, mixed> $values
	 * @return array<string, mixed> the values without field classes
	 */
	public function prefill(string $class, array $values): array
	{
		$node = $this->cms->nodeFactory()->blueprint($class, $this->context, $this->cms);
		$prefill = [];

		foreach ($this->content($node, $values) as $name => $value) {
			unset($value['type']);
			$locales = $value['value'] ?? [];

			if (!is_array($locales) || $locales !== [] && array_is_list($locales)) {
				throw self::invalid(
					['content', $name, 'value'],
					'object',
					"`{$name}.value` is an object of values by locale, like {\"zxx\": …}.",
				);
			}

			$prefill[$name] = $value;
		}

		return $prefill;
	}

	/**
	 * Replaces the content; fields the body leaves out return to their
	 * defaults, while node members it leaves out keep their values. A
	 * request that selected its locales replaces their values alone.
	 *
	 * @param array<array-key, mixed> $body
	 */
	public function replace(object $node, array $body, Actor $actor): void
	{
		self::assertMembers($body);
		$inner = Wrapper::unwrap($node);

		if ($this->store->holdsDrafts($inner) && Factory::meta($inner, 'draft') !== null) {
			throw new HttpConflict(payload: [
				'message' => 'The node has a draft from an editor; PATCH it, or have the draft applied or discarded first.',
			]);
		}

		$data = $this->data($inner, $body);
		$content = $this->content($inner, $this->withDefaults($inner, $this->given($body)));
		$stored = Factory::dataFor($inner)['content'] ?? null;
		// Values of fields the type no longer has would fail the write.
		$data['content'] = $this->keeping($content, array_intersect_key(is_array($stored) ? $stored : [], $content));
		$this->store->save($inner, $data, $this->context->locales(), $actor);
	}

	/**
	 * Applies a JSON Merge Patch to the live node and to an editor's working
	 * copy alike, so applying that copy later does not undo the patch; the
	 * copy stays up to date with the main version. A patch that takes the
	 * node offline makes the patched working copy its main version.
	 *
	 * @param array<array-key, mixed> $patch
	 */
	public function patch(object $node, array $patch, Actor $actor): void
	{
		self::assertMembers($patch);
		$inner = Wrapper::unwrap($node);
		$uid = (string) Factory::meta($inner, 'uid');
		$working = Factory::meta($inner, 'draft') !== null ? $this->cms->node->working($uid) : null;
		$locales = $this->context->locales();

		$this->context->db->transaction(function () use ($inner, $patch, $actor, $working, $locales): void {
			$live = $this->patched($inner, $patch);

			if ($working === null) {
				$this->store->save($inner, $live, $locales, $actor);

				return;
			}

			$draft = Wrapper::unwrap($working);
			$patched = $this->patched($draft, $patch);

			// Only a published node holds a working copy: going offline makes the patched one main.
			if (!(bool) ($live['published'] ?? false)) {
				$this->store->apply($inner, $patched, $locales, $actor);

				return;
			}

			$this->store->save($inner, $live, $locales, $actor);
			$this->store->draft($draft, $patched, $locales, $actor, rebase: true);
		});
	}

	public function delete(object $node, Actor $actor, bool $children): void
	{
		$this->store->delete(Wrapper::unwrap($node), $actor, $children);
	}

	/**
	 * @param array<array-key, mixed> $patch
	 * @return array<string, mixed>
	 */
	private function patched(object $node, array $patch): array
	{
		$current = Factory::dataFor($node);
		$stored = is_array($current['content'] ?? null) ? $current['content'] : [];
		// Values of fields the type no longer has would fail the write.
		$stored = array_intersect_key($stored, array_flip(Factory::fieldNamesFor($node)));
		$data = $this->data($node, $patch);

		if (array_key_exists('content', $patch)) {
			if (!is_array($patch['content']) || $patch['content'] !== [] && array_is_list($patch['content'])) {
				throw self::invalid(['content'], 'object', '`content` is an object of fields.');
			}

			$this->assertFields($node, $patch['content']);
			$this->assertSelected($patch['content']);
			$merged = MergePatch::apply($stored, $patch['content']);
			$stored = $this->keeping(is_array($merged) ? $merged : [], $stored);
		}

		$data['content'] = $this->content($node, $stored);

		return $data;
	}

	/**
	 * The node members for a write over an existing node: what the body
	 * names, the node's current values otherwise.
	 *
	 * @param array<array-key, mixed> $body
	 * @return array<string, mixed>
	 */
	private function data(object $node, array $body): array
	{
		$current = Factory::meta(...);
		$type = $body['type'] ?? null;
		$uid = $body['uid'] ?? null;

		if ($uid !== null && $uid !== $current($node, 'uid')) {
			throw self::invalid(['uid'], 'immutable', 'The uid of a node does not change.');
		}

		if ($type !== null && $type !== $this->types->get($node::class, 'handle')) {
			throw new HttpConflict(payload: ['message' => 'The node has another type.']);
		}

		$publication = !$this->assertPublication($node, $body);
		$this->assertLocales($body['paths'] ?? null, ['paths'], '`paths`');
		$parent = self::nullableString($body, 'parent', $current($node, 'parent'));

		if ($parent !== $current($node, 'parent')) {
			$this->parents->assertAllows($parent, $node::class);
		}

		return [
			'uid' => (string) $current($node, 'uid'),
			'handle' => self::nullableString($body, 'handle', $current($node, 'handle')),
			'parent' => $parent,
			'published' => $publication && self::bool($body, 'published', (bool) $current($node, 'published')),
			'hidden' => $publication && self::bool($body, 'hidden', (bool) $current($node, 'hidden')),
			'locked' => (bool) $current($node, 'locked'),
			'paths' => self::paths($body, is_array($current($node, 'paths')) ? $current($node, 'paths') : []),
		];
	}

	/**
	 * The content a body gives. A request that selected its locales writes
	 * no other: a value for one is refused.
	 *
	 * @param array<array-key, mixed> $body
	 * @return array<array-key, mixed>
	 */
	private function given(array $body): array
	{
		$content = self::contentOf($body);
		$this->assertSelected($content);

		return $content;
	}

	/** @param array<array-key, mixed> $content */
	private function assertSelected(array $content): void
	{
		foreach ($content as $name => $field) {
			$values = is_array($field) ? $field['value'] ?? null : null;
			$this->assertLocales($values, ['content', (string) $name, 'value'], "`{$name}.value`");
		}
	}

	/**
	 * @param mixed $map what a body gives by locale
	 * @param list<string> $path
	 */
	private function assertLocales(mixed $map, array $path, string $member): void
	{
		$map = is_array($map) && !array_is_list($map) ? $map : [];

		foreach (array_keys(array_diff_key($map, $this->context->narrow($map))) as $locale) {
			throw self::invalid(
				[...$path, (string) $locale],
				'locale',
				"{$member} names `{$locale}`, a locale the request's `locales` leaves out.",
			);
		}
	}

	/**
	 * The content to write with the values stored for locales the request
	 * did not select, which it leaves as they are.
	 *
	 * @param array<array-key, mixed> $content
	 * @param array<array-key, mixed> $stored
	 * @return array<array-key, mixed>
	 */
	private function keeping(array $content, array $stored): array
	{
		if (!$this->context->narrowed()) {
			return $content;
		}

		foreach ($stored as $name => $field) {
			$old = is_array($field) && is_array($field['value'] ?? null) ? $field['value'] : [];
			$kept = array_is_list($old) ? [] : array_diff_key($old, $this->context->narrow($old));

			if ($kept === []) {
				continue;
			}

			// A patch that drops the field drops the selected locales' values.
			if (!is_array($content[$name] ?? null)) {
				$content[$name] = [...$field, 'value' => $kept];

				continue;
			}

			$new = $content[$name]['value'] ?? [];

			if (is_array($new) && ($new === [] || !array_is_list($new))) {
				$content[$name]['value'] = $this->context->narrow($new) + $kept;
			}
		}

		return $content;
	}

	/**
	 * Adds every field's class, as stored content carries it.
	 *
	 * @param array<array-key, mixed> $values
	 * @return array<string, mixed>
	 */
	private function content(object $node, array $values): array
	{
		$this->assertFields($node, $values);
		$content = [];

		foreach ($values as $name => $value) {
			if (!is_array($value) || $value !== [] && array_is_list($value)) {
				throw self::invalid(['content', $name], 'object', "`{$name}` is an object like {\"value\": …}.");
			}

			$content[$name] = ['type' => Factory::fieldFor($node, (string) $name)::class, ...$value];
		}

		return $content;
	}

	/**
	 * @param array<array-key, mixed> $values
	 * @return array<array-key, mixed>
	 */
	private function withDefaults(object $node, array $values): array
	{
		$this->assertFields($node, $values);
		$blueprint = $this->cms->nodeFactory()->blueprint($node::class, $this->context, $this->cms);
		$content = [];

		foreach (Factory::fieldNamesFor($blueprint) as $name) {
			$default = Factory::fieldFor($blueprint, $name)->structure();
			unset($default['type']);
			$content[$name] = $values[$name] ?? $default;
		}

		return $content;
	}

	/** @param array<array-key, mixed> $values */
	private function assertFields(object $node, array $values): void
	{
		$unknown = array_diff(array_map(strval(...), array_keys($values)), Factory::fieldNamesFor($node));

		if ($unknown !== []) {
			throw new HttpBadRequest(payload: [
				'message' => 'The node type has no field ' . implode(', ', $unknown) . '.',
				'errors' => array_values(array_map(
					static fn(string $name): Issue => new Issue(
						['content', $name],
						'unknown',
						'The type has no such field.',
					),
					$unknown,
				)),
			]);
		}
	}

	/**
	 * A record has no publication, so a body that sets one is refused.
	 * Says whether the node is a record.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private function assertPublication(object $node, array $body): bool
	{
		if (!(bool) $this->types->get($node::class, 'record', false)) {
			return false;
		}

		foreach (['published', 'hidden'] as $member) {
			if (($body[$member] ?? null) !== null) {
				throw self::invalid([$member], 'record', 'A record has no publication.');
			}
		}

		return true;
	}

	private static function assertUid(?string $uid): void
	{
		if ($uid !== null && preg_match(self::UID, $uid) !== 1) {
			throw new HttpBadRequest(payload: [
				'message' =>
					'`uid` is up to 64 letters, digits, dashes, underscores and dots.'
						. ' It starts and ends with a letter or digit and has no two dots in a row.',
			]);
		}
	}

	/** @param array<array-key, mixed> $body */
	private static function assertMembers(array $body): void
	{
		$unknown = array_diff(array_map(strval(...), array_keys($body)), [...self::MEMBERS, ...self::DERIVED]);

		if ($unknown !== []) {
			throw new HttpBadRequest(payload: ['message' => 'Unknown member: ' . implode(', ', $unknown) . '.']);
		}
	}

	/**
	 * @param array<array-key, mixed> $body
	 * @return array<array-key, mixed>
	 */
	private static function contentOf(array $body): array
	{
		$content = $body['content'] ?? [];

		if (!is_array($content) || $content !== [] && array_is_list($content)) {
			throw self::invalid(['content'], 'object', '`content` is an object of fields.');
		}

		return $content;
	}

	/**
	 * Null in a body or patch keeps the current value.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private static function bool(array $body, string $member, bool $default): bool
	{
		$value = $body[$member] ?? $default;

		return is_bool($value) ? $value : throw self::invalid([$member], 'bool', "`{$member}` is true or false.");
	}

	/** @param array<array-key, mixed> $body */
	private static function nullableString(array $body, string $member, mixed $default): ?string
	{
		$value = array_key_exists($member, $body) ? $body[$member] : $default;

		return (
			$value === null || is_string($value)
				? $value
				: throw self::invalid([$member], 'string', "`{$member}` is a string or null.")
		);
	}

	/**
	 * Paths the body names replace those locales' paths; null removes one.
	 *
	 * @param array<array-key, mixed> $body
	 * @param array<array-key, mixed> $current
	 * @return array<string, string>
	 */
	private static function paths(array $body, array $current): array
	{
		$given = $body['paths'] ?? [];

		if (!is_array($given) || $given !== [] && array_is_list($given)) {
			throw self::invalid(['paths'], 'object', '`paths` maps locales to paths.');
		}

		$merged = MergePatch::apply($current, $given);
		$paths = [];

		foreach (is_array($merged) ? $merged : [] as $locale => $path) {
			if (!is_string($path)) {
				throw self::invalid(['paths', (string) $locale], 'string', 'A path is a string.');
			}

			$paths[(string) $locale] = $path;
		}

		return $paths;
	}

	/** @param list<string|int> $path */
	private static function invalid(array $path, string $code, string $message): HttpBadRequest
	{
		return new HttpBadRequest(payload: ['message' => $message, 'errors' => [new Issue($path, $code, $message)]]);
	}
}
