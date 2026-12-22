<?php

declare(strict_types=1);

namespace Quma\Migrations\M261222_184000_ConvertOldRevisions;

use Celema\Quma\Contract;
use Celema\Quma\Database;
use Celema\Quma\Environment;
use Cosray\Config;
use Cosray\Exception\RuntimeException;
use Cosray\Field;
use Cosray\LegacyRichtext\Converter;
use Cosray\LinkTarget;
use Cosray\Migration\BlockPositions;
use Cosray\Migration\BlockRowConverter;
use Cosray\Migration\DateTimeConverter;
use Cosray\Migration\NodeContentNormalizer;
use Cosray\Migration\TextBlocks;
use Cosray\Node\Classes;
use Cosray\References\Sync;
use Cosray\Richtext\Envelope;
use Cosray\Richtext\Normalizer;
use Cosray\Richtext\Spec;
use Cosray\Uid;

/**
 * Brings the revisions the earlier content migrations left in the shape of
 * their time to the current one, and links the menu items that only know
 * the address of their node. Temporary: it goes together with the classes
 * it calls once every site has run it.
 *
 * Revisions that hold HTML need `node` 18 or later on the PATH. The run
 * fails, and rolls back, when an old revision remains.
 */
final class Migration implements Contract\Migration
{
	private const int PAGE = 500;
	private const string ZXX = Field\Field::NEUTRAL_LOCALE;

	/** A field that names its type by an alias instead of its class. */
	private const string OLD = <<<'SQL'
		EXISTS (
			SELECT FROM jsonb_each(CASE WHEN jsonb_typeof(r.content) = 'object' THEN r.content ELSE '{}' END) f
			WHERE jsonb_typeof(f.value) <> 'object' OR coalesce(f.value ->> 'type', '') NOT LIKE '%\\%'
		)
		SQL;

	private const array BLOCKS = ['blocks', 'grid', Field\Blocks::class];
	private const array ENTRIES = ['entries', 'matrix', Field\Entries::class];
	private const array TEXTS = [Field\Text::class, Field\Textarea::class];

	private readonly Uid $uid;

	/** @var array<string, array<string, array{columns: int, min: int}>> */
	private array $grids = [];

	/** @var array<string, string> URL path to node uid; a current path wins over a former one. */
	private array $paths = [];

	/** @var array<string, string> Asset uid to file name. */
	private array $files = [];

	/** @var array<string, string> Former file path to asset uid. */
	private array $moved = [];

	/** @var array<string, string> HTML to convert by its hash. */
	private array $html = [];

	/** @var array<string, null|array<string, mixed>> Documents by the hash of their HTML, as many revisions repeat one. */
	private array $docs = [];

	public function __construct(
		private readonly Database $db,
		private readonly Config $config,
		private readonly Classes $classes,
		private readonly Converter $converter,
	) {
		$this->uid = new Uid($config->uid->alphabet, $config->uid->length);
	}

	public function run(Environment $env): void
	{
		$revisions = $this->revisions($env);
		[$linked, $addresses] = $this->menuItems($env);

		if (($revisions + $linked + $addresses) > 0) {
			echo
				"Converted {$revisions} old revisions, linked {$linked} menu items to their node, "
					. "turned {$addresses} into addresses\n";
		}
	}

	private function revisions(Environment $env): int
	{
		$count = 0;
		$after = 0;

		do {
			$rows = $this->db->execute($this->sql($env, '
				SELECT r.revision, n.uid, t.handle, r.content::text AS content
				FROM /*:cms.prefix:*/revisions r
				INNER JOIN /*:cms.prefix:*/nodes n ON n.node = r.node
				INNER JOIN /*:cms.prefix:*/types t ON t.type = n.type
				WHERE r.revision > :after AND ' . self::OLD . '
				ORDER BY r.revision
				LIMIT ' . self::PAGE), ['after' => $after])->all();

			if ($rows !== [] && $count === 0) {
				$this->load($env);
				$this->checkPending();
				// The check of every updated revision looks for its node by revision.
				$this->db->execute($this->sql($env, '
					CREATE INDEX /*:cms.obj:*/ix_nodes_old_revisions ON /*:cms.prefix:*/nodes (revision)'))->run();
			}

			$contents = [];

			foreach ($rows as $row) {
				$after = (int) $row['revision'];
				$content = json_decode((string) $row['content'], true);
				$content = $this->shaped(is_array($content) ? $content : [], (string) $row['uid']);
				$content = $this->retyped($content, $this->nodeClass((string) $row['handle']));
				$contents[$after] = [$content, (string) $row['handle']];
				$this->collect($content);
			}

			$this->convert();

			foreach ($contents as $revision => [$content, $handle]) {
				$this->db->content->revision([
					'revision' => $revision,
					'content' => json_encode(
						(object) $this->converted($content, $handle, (string) $revision),
						JSON_THROW_ON_ERROR,
					),
				])->run();
				$count++;
			}
		} while (count($rows) === self::PAGE);

		if ($count > 0) {
			$this->checkPending();
			$this->db->execute($this->sql($env, 'DROP INDEX /*:cms.prefix:*//*:cms.obj:*/ix_nodes_old_revisions'))->run();
		}

		$left = (int) $this->db->execute($this->sql($env, '
			SELECT count(*) AS count FROM /*:cms.prefix:*/revisions r WHERE ' . self::OLD))->one()['count'];

		if ($left > 0) {
			throw new RuntimeException("{$left} revisions are still in an old format");
		}

		return $count;
	}

	/** Runs the deferred checks now: an index cannot change while one waits. */
	private function checkPending(): void
	{
		$this->db->execute('SET CONSTRAINTS ALL IMMEDIATE')->run();
		$this->db->execute('SET CONSTRAINTS ALL DEFERRED')->run();
	}

	private function load(Environment $env): void
	{
		foreach ($this->classes->all() as $handle => $class) {
			$this->grids[$handle] = BlockPositions::grids($class);
		}

		$paths = $this->db->execute($this->sql($env, '
			SELECT p.path, n.uid
			FROM /*:cms.prefix:*/url_paths p
			INNER JOIN /*:cms.prefix:*/nodes n ON n.node = p.node
			WHERE n.deleted IS NULL
			ORDER BY p.inactive DESC NULLS LAST, n.node'))->all();

		foreach ($paths as $row) {
			$this->paths[(string) $row['path']] = (string) $row['uid'];
		}

		$assets = $this->db->execute($this->sql($env, 'SELECT uid, filename FROM /*:cms.prefix:*/assets'))->all();

		foreach ($assets as $row) {
			$this->files[(string) $row['uid']] = (string) $row['filename'];
		}

		$file = $this->config->get('path.root') . '/asset-legacy-map.json';
		$moved = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

		foreach (is_array($moved) ? $moved : [] as $path => $uid) {
			if (is_string($uid)) {
				$this->moved[(string) $path] = $uid;
			}
		}
	}

	/** @return null|class-string */
	private function nodeClass(string $handle): ?string
	{
		return $this->classes->has($handle) ? $this->classes->get($handle) : null;
	}

	/**
	 * Fields with their class and a value per locale. Rows of blocks that an
	 * earlier migration typed already keep their layout.
	 *
	 * @param array<mixed> $content
	 * @return array<string, array<mixed>>
	 */
	private function shaped(array $content, string $owner): array
	{
		$normalizer = new NodeContentNormalizer($this->uid, mediaItem: fn(array $item): ?array => $this->mediaItem(
			$item,
			$owner,
		));
		$result = [];

		foreach ($content as $name => $field) {
			if (!is_array($field)) {
				continue;
			}

			$type = $field['type'] ?? null;
			$result[(string) $name] = match (true) {
				in_array($type, self::BLOCKS, true) => $this->blocks($field, $normalizer, $owner),
				in_array($type, self::ENTRIES, true) => $this->entries($field, $owner),
				default => $normalizer->normalize(['field' => $this->webpFirst($field)])['field'],
			};
		}

		return $result;
	}

	/**
	 * @param array<mixed> $field
	 * @return array<mixed>
	 */
	private function blocks(array $field, NodeContentNormalizer $normalizer, string $owner): array
	{
		$value = [];
		$typed = false;

		foreach ($this->lists($field['value'] ?? $field['items'] ?? null) as $locale => $rows) {
			$value[$locale] = [];

			foreach ($rows as $row) {
				if (isset($row['layout'], $row['fields']) && is_array($row['fields'])) {
					$typed = true;
					$row['fields'] = $this->shaped($row['fields'], $owner);
					$value[$locale][] = $row;

					continue;
				}

				$list = $normalizer->normalize(['field' => ['type' => 'blocks', 'value' => [$row]]])['field'];
				array_push($value[$locale], ...array_values($list['value'][self::ZXX] ?? []));
			}
		}

		$result = ['type' => Field\Blocks::class, 'value' => $value];

		// The count of columns typed rows were placed on; older rows take the field's.
		if ($typed && is_int($field['columns'] ?? null)) {
			$result['columns'] = $field['columns'];
		}

		if (is_array($field['meta'] ?? null) && $field['meta'] !== []) {
			$result['meta'] = $field['meta'];
		}

		return $result;
	}

	/**
	 * @param array<mixed> $field
	 * @return array<mixed>
	 */
	private function entries(array $field, string $owner): array
	{
		$value = [];

		foreach ($this->lists($field['value'] ?? null) as $locale => $rows) {
			$value[$locale] = [];

			foreach ($rows as $row) {
				$uid = $row['uid'] ?? null;
				$fields = $row['fields'] ?? $row['value'] ?? null;
				$value[$locale][] = [
					'uid' => is_string($uid) && $uid !== '' ? $uid : $this->uid->generate(),
					'type' => is_string($row['type'] ?? null) ? $row['type'] : '',
					'fields' => $this->shaped(is_array($fields) ? $fields : [], $owner),
				];
			}
		}

		$result = ['type' => Field\Entries::class, 'value' => $value];

		if (is_array($field['meta'] ?? null) && $field['meta'] !== []) {
			$result['meta'] = $field['meta'];
		}

		return $result;
	}

	/** @return array<string, list<array<mixed>>> */
	private function lists(mixed $value): array
	{
		if (!is_array($value)) {
			return [self::ZXX => []];
		}

		$lists = [];

		foreach (array_is_list($value) ? [self::ZXX => $value] : $value as $locale => $rows) {
			$lists[(string) $locale] = array_values(array_filter(is_array($rows) ? $rows : [], is_array(...)));
		}

		return $lists;
	}

	/**
	 * A picture held one image in several formats and is a single image now:
	 * the WebP one, as for the current content.
	 *
	 * @param array<mixed> $field
	 * @return array<mixed>
	 */
	private function webpFirst(array $field): array
	{
		$items = $field['files'] ?? null;

		if (($field['type'] ?? null) !== 'picture' || !is_array($items)) {
			return $field;
		}

		$sort = function (array $items): array {
			$webp = fn(mixed $item): bool => (
				is_array($item)
				&& is_string($item['uid'] ?? null)
				&& str_ends_with(strtolower($this->files[$item['uid']] ?? ''), '.webp')
			);

			return [...array_filter($items, $webp), ...array_filter($items, static fn(mixed $item): bool => !$webp($item))];
		};

		$field['files'] = array_is_list($items)
			? $sort($items)
			: array_map(static fn(mixed $list): mixed => is_array($list) ? $sort($list) : $list, $items);

		return $field;
	}

	/**
	 * @param array<string, mixed> $item
	 * @return null|array{uid: string, meta?: array<string, mixed>}
	 */
	private function mediaItem(array $item, string $owner): ?array
	{
		$uid = $item['uid'] ?? null;
		$file = $item['file'] ?? null;

		if (!is_string($uid) || $uid === '') {
			$uid = is_string($file) ? $this->moved["node/{$owner}/{$file}"] ?? null : null;
		}

		if ($uid === null) {
			return null;
		}

		$meta = [];

		foreach ([...(is_array($item['meta'] ?? null) ? $item['meta'] : []), ...$item] as $key => $value) {
			if (in_array($key, ['uid', 'file', 'meta'], true)) {
				continue;
			}

			$value = is_array($value) ? $value : [self::ZXX => $value];

			if (array_filter($value, static fn(mixed $text): bool => !in_array($text, [null, '', []], true)) !== []) {
				$meta[$key] = $value;
			}
		}

		return $meta === [] ? ['uid' => $uid] : ['uid' => $uid, 'meta' => $meta];
	}

	/**
	 * Plain text whose field is a rich text by now becomes HTML, for the
	 * conversion that follows.
	 *
	 * @param array<mixed> $content
	 * @param null|class-string $class
	 * @return array<mixed>
	 */
	private function retyped(array $content, ?string $class): array
	{
		foreach ($content as $name => $field) {
			$type = $field['type'] ?? null;

			if ($type === Field\Entries::class) {
				foreach ($field['value'] as $locale => $rows) {
					foreach ($rows as $index => $row) {
						$content[$name]['value'][$locale][$index]['fields'] = $this->retyped(
							$row['fields'],
							class_exists($row['type']) ? $row['type'] : null,
						);
					}
				}

				continue;
			}

			$declared = $class === null ? null : Field\Definitions::for($class)->field((string) $name)?->type;

			if (
				$declared === null
				|| !is_a($declared, Field\RichText::class, true)
				|| !in_array($type, self::TEXTS, true)
			) {
				continue;
			}

			$content[$name] = [
				...$field,
				'type' => $declared,
				'value' => array_map(
					static fn(mixed $text): ?string => is_scalar($text) ? self::html((string) $text) : null,
					$field['value'],
				),
			];
		}

		return $content;
	}

	private static function html(string $text): string
	{
		if (preg_match('/<[a-z][^>]*>/i', $text) === 1) {
			return $text;
		}

		$paragraphs = preg_split('/\R\s*\R/', htmlspecialchars(trim($text))) ?: [];

		return implode('', array_map(static fn(string $part): string => '<p>' . nl2br($part) . '</p>', $paragraphs));
	}

	/** @param array<mixed> $data */
	private function isHtml(array $data): bool
	{
		$type = $data['type'] ?? null;

		return (
			is_string($type)
			&& ($type === 'richtext' || $type === 'html' || is_a($type, Field\RichText::class, true))
			&& !isset($data['format'])
			&& is_array($data['value'] ?? null)
		);
	}

	/** @param array<mixed> $data */
	private function collect(array $data): void
	{
		if ($this->isHtml($data)) {
			foreach ($data['value'] as $html) {
				if (is_string($html) && trim($html) !== '' && !array_key_exists(self::hash($html), $this->docs)) {
					$this->html[self::hash($html)] = $this->tagged($html);
				}
			}

			return;
		}

		foreach ($data as $value) {
			if (is_array($value)) {
				$this->collect($value);
			}
		}
	}

	private static function hash(string $html): string
	{
		return hash('xxh128', $html);
	}

	private function convert(): void
	{
		$normalizer = new Normalizer();

		foreach ($this->converter->convert($this->html) as $hash => $doc) {
			$this->docs[$hash] = $doc === null ? null : $normalizer->normalize($this->valid($doc));
		}

		$this->html = [];
	}

	/** Names the asset of inline images, which the conversion drops without. */
	private function tagged(string $html): string
	{
		return preg_replace_callback(
			'#<img\b(?![^>]*\bdata-uid=)[^>]*\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\')[^>]*>#i',
			function (array $match): string {
				$uid = $this->assetOf($match[1] !== '' ? $match[1] : $match[2] ?? '');

				return $uid === null
					? $match[0]
					: '<img data-uid="' . htmlspecialchars($uid) . '"' . substr($match[0], 4);
			},
			$html,
		) ?? $html;
	}

	private function assetOf(string $url): ?string
	{
		$base = $this->config->app->urlPrefix . '/' . trim((string) $this->config->get('path.assets'), '/') . '/';
		$path = rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?: ''));

		if (!str_starts_with($path, $base)) {
			return null;
		}

		$key = substr($path, strlen($base));
		$uid = explode('/', $key)[1] ?? '';

		return isset($this->files[$uid]) ? $uid : $this->moved[$key] ?? null;
	}

	/**
	 * @param array<mixed> $content
	 * @return array<mixed>
	 */
	private function converted(array $content, string $handle, string $at): array
	{
		$content = $this->documents($content);
		$content = new BlockRowConverter($this->uid)->convert($content, 'revisions', $at);
		$content = new DateTimeConverter()->convert($content);
		$content = BlockPositions::content($content, $this->grids[$handle] ?? []);

		return $this->videoIds(TextBlocks::content($content));
	}

	/**
	 * @param array<mixed> $data
	 * @return array<mixed>
	 */
	private function documents(array $data): array
	{
		if ($this->isHtml($data)) {
			$value = array_map(
				fn(mixed $html): ?array => is_string($html) ? $this->docs[self::hash($html)] ?? null : null,
				$data['value'],
			);

			return [...$data, 'format' => Envelope::FORMAT, 'version' => Envelope::VERSION, 'value' => $value];
		}

		foreach ($data as $key => $value) {
			if (is_array($value)) {
				$data[$key] = $this->documents($value);
			}
		}

		return $data;
	}

	/**
	 * The document as an editor could save it: links to the site's own pages
	 * and files by uid; no classes the site does not declare, no unknown
	 * alignment, no link of a scheme that is not allowed. The text stays.
	 *
	 * @param array<string, mixed> $node
	 * @return array<string, mixed>
	 */
	private function valid(array $node): array
	{
		$class = $node['attrs']['class'] ?? null;

		if (
			($node['type'] ?? null) === 'paragraph'
			&& $class !== null
			&& !isset($this->config->richtext->classes[$class])
		) {
			unset($node['attrs']['class']);
		}

		if (isset($node['attrs']['align']) && !in_array($node['attrs']['align'], Spec::ALIGNMENTS, true)) {
			$node['attrs']['align'] = $node['attrs']['align'] === 'end' ? 'right' : null;
		}

		if (is_array($node['marks'] ?? null)) {
			$node['marks'] = array_values(array_filter(array_map($this->mark(...), $node['marks'])));
		}

		if (is_array($node['content'] ?? null)) {
			$node['content'] = array_map($this->valid(...), $node['content']);
		}

		return $node;
	}

	/**
	 * @param array<string, mixed> $mark
	 * @return null|array<string, mixed>
	 */
	private function mark(array $mark): ?array
	{
		if ($mark['type'] === 'style') {
			return isset($this->config->richtext->styles[$mark['attrs']['class'] ?? '']) ? $mark : null;
		}

		$href = $mark['attrs']['href'] ?? null;

		if ($mark['type'] !== 'link' || !is_string($href)) {
			return $mark;
		}

		$path = rtrim(rawurldecode((string) (parse_url($href, PHP_URL_PATH) ?: '')), '/');
		$local = str_starts_with($href, '/') && !str_starts_with($href, '//');
		$target = match (true) {
			!$local => null,
			$this->assetOf($href) !== null => ['asset' => $this->assetOf($href)],
			isset($this->paths[$path]) && !str_contains($href, '#') && !str_contains($href, '?') => [
				'node' => $this->paths[$path],
			],
			default => null,
		};

		if ($target !== null) {
			unset($mark['attrs']['href']);
			$mark['attrs'] = [...$mark['attrs'], ...$target];

			return $mark;
		}

		return $href !== '' && LinkTarget::safe($href) ? $mark : null;
	}

	/**
	 * Video ids without what was copied along with them from an address. One
	 * that was cut off stays as it is, as it names no video.
	 *
	 * @param array<mixed> $data
	 * @return array<mixed>
	 */
	private function videoIds(array $data): array
	{
		if (($data['type'] ?? null) === Field\Youtube::class && is_array($data['value'] ?? null)) {
			$data['value'] = array_map(
				static fn(mixed $id): mixed => (
					is_string($id) && preg_match('#(?:v=|youtu\.be/|embed/|^[\s/]*)([\w-]{11})(?:[?&/\s]|$)#', $id, $match) === 1
						? $match[1]
						: $id
				),
				$data['value'],
			);

			return $data;
		}

		foreach ($data as $key => $value) {
			if (is_array($value)) {
				$data[$key] = $this->videoIds($value);
			}
		}

		return $data;
	}

	/**
	 * Links items to the node their address belongs to; one with an address
	 * of its own, such as a file's, becomes a plain address.
	 *
	 * @return array{int, int}
	 */
	private function menuItems(Environment $env): array
	{
		$items = $this->db->execute($this->sql($env, "
			SELECT i.item, i.data::text AS data, (
				SELECT CASE WHEN count(DISTINCT n.uid) = 1 THEN min(n.uid) END
				FROM jsonb_each_text(
					CASE WHEN jsonb_typeof(i.data -> 'path') = 'object' THEN i.data -> 'path' ELSE '{}' END
				) v
				INNER JOIN /*:cms.prefix:*/url_paths p ON p.path = v.value AND p.inactive IS NULL
				INNER JOIN /*:cms.prefix:*/nodes n ON n.node = p.node AND n.deleted IS NULL
			) AS uid
			FROM /*:cms.prefix:*/menu_items i
			WHERE i.data ->> 'type' = 'node' AND jsonb_typeof(i.data -> 'node') IS DISTINCT FROM 'string'"))->all();
		$linked = 0;
		$addresses = 0;

		foreach ($items as $item) {
			$data = json_decode((string) $item['data'], true, flags: JSON_THROW_ON_ERROR);
			unset($data['node']);

			if ($item['uid'] === null) {
				$data['type'] = 'url';
				$addresses++;
			} else {
				$data['node'] = (string) $item['uid'];
				new Sync($this->db)->replace('menu', (string) $item['item'], [
					'assets' => is_string($data['image'] ?? null) && $data['image'] !== '' ? [$data['image']] : [],
					'nodes' => [$data['node']],
				]);
				$linked++;
			}

			$this->db->execute($this->sql($env, '
				UPDATE /*:cms.prefix:*/menu_items SET data = :data::jsonb WHERE item = :item'), [
				'item' => (string) $item['item'],
				'data' => json_encode($data, JSON_THROW_ON_ERROR),
			])->run();
		}

		return [$linked, $addresses];
	}

	private function sql(Environment $env, string $sql): string
	{
		return $env->conn->config->placeholders?->compileSql($sql, __FILE__) ?? $sql;
	}
}

return Migration::class;
