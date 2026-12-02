<?php

declare(strict_types=1);

namespace Cosray\Value;

use Closure;
use Cosray\Block\Layout;
use Cosray\Block\RenderContext;
use Cosray\Contract\Block as BlockType;
use Cosray\Exception\NoSuchProperty;
use Cosray\Field;
use Cosray\Markup;
use Override;
use stdClass;

use function Cosray\escape;

/**
 * One row of a Blocks field: its type, grid placement, block meta and
 * the type's fields, reachable as properties like on an entry. A split
 * has no type and no fields; it holds blocks laid out on its own area.
 *
 * @property-read Field\Blocks $field
 */
class Block extends Value
{
	/** @var array<string, Field\Field> */
	protected array $fields = [];

	/** @var list<Block> */
	protected array $blocks = [];

	protected readonly Layout $layout;

	/** The field grid's column count, which a split's blocks share. */
	protected readonly int $columns;

	/**
	 * @param class-string<BlockType>|null $type null for a split
	 * @param ?Layout $area the split a block sits in, which bounds its layout
	 * @param ?int $columns the grid's column count, the field's default without one
	 */
	public function __construct(
		Field\Owner $owner,
		Field\Blocks $field,
		ValueContext $context,
		public readonly ?string $type,
		?Layout $area = null,
		?int $columns = null,
	) {
		parent::__construct($owner, $field, $context);

		$this->columns = $columns ?? $field->getColumns();
		$min = $field->minOf($this->columns);
		$this->layout = $area === null
			? Layout::normalize($this->data['layout'] ?? null, $this->columns, $min)
			: Layout::normalize($this->data['layout'] ?? null, $area->colspan, $min, $area->rowspan);

		if ($type !== null) {
			$data = $this->data['fields'] ?? [];
			$this->fields = $field->blockFieldsFor($type, is_array($data) ? $data : []);

			return;
		}

		foreach (is_array($this->data['blocks'] ?? null) ? $this->data['blocks'] : [] as $row) {
			$childType = is_array($row) ? $row['type'] ?? null : null;

			if (is_string($childType) && $field->allows($childType)) {
				$this->blocks[] = new self(
					$owner,
					$field,
					new ValueContext($this->fieldName, $row),
					$childType,
					$this->layout,
					$this->columns,
				);
			}
		}
	}

	#[Override]
	public function __toString(): string
	{
		return (string) $this->render();
	}

	public function uid(): ?string
	{
		$uid = $this->data['uid'] ?? null;

		return is_string($uid) ? $uid : null;
	}

	/** The type's `data-type` value; a split has none. */
	public function handle(): ?string
	{
		return $this->type === null ? null : $this->field->blockHandle($this->type);
	}

	public function layout(): Layout
	{
		return $this->layout;
	}

	public function isSplit(): bool
	{
		return $this->type === null;
	}

	/** @return list<Block> a split's blocks in reading order, empty for a block */
	public function blocks(): array
	{
		return $this->blocks;
	}

	/**
	 * `columns` when a split's blocks sit side by side, `rows` when they
	 * are stacked, read off the blocks since the direction is not stored.
	 */
	public function split(): ?string
	{
		if ($this->blocks === []) {
			return null;
		}

		return $this->blocks[0]->layout->colspan < $this->layout->colspan ? 'columns' : 'rows';
	}

	/** A block-level meta entry, such as `class` or `id`. */
	#[Override]
	public function meta(string $key, mixed $default = null): mixed
	{
		return parent::meta($key, $default);
	}

	/** @return array<string, mixed> with the block type's handle as `type`, null for a split */
	#[Override]
	public function json(): array
	{
		$meta = [];

		foreach (array_keys(is_array($this->data['meta'] ?? null) ? $this->data['meta'] : []) as $key) {
			$value = $this->meta((string) $key);

			if ($value !== null) {
				$meta[$key] = $value;
			}
		}

		return [
			'uid' => $this->uid(),
			'type' => $this->handle(),
			'layout' => $this->layout->array(),
			...(
				$this->type === null
					? ['blocks' => array_map(static fn(Block $block): array => $block->json(), $this->blocks)]
					: ['fields' => self::object($this->values(static fn(Value $value): mixed => $value->json()))]
			),
			'meta' => self::object($meta),
		];
	}

	/** @return array{uid: ?string, type: ?string, handle: ?string, layout: array{colspan: int, rowspan: int, col?: int, row?: int}, fields?: array<string, mixed>, blocks?: list<array<string, mixed>>, meta: array<mixed>} */
	#[Override]
	public function raw(): array
	{
		$meta = $this->data['meta'] ?? [];

		return [
			'uid' => $this->uid(),
			'type' => $this->type,
			'handle' => $this->handle(),
			'layout' => $this->layout->array(),
			...(
				$this->type === null
					? ['blocks' => array_map(static fn(Block $block): array => $block->raw(), $this->blocks)]
					: ['fields' => $this->values(static fn(Value $value): mixed => $value->raw())]
			),
			'meta' => is_array($meta) ? $meta : [],
		];
	}

	#[Override]
	public function isset(): bool
	{
		return $this->type === null ? $this->blocks !== [] : count($this->fields) > 0;
	}

	#[Override]
	public function __get(string $name): mixed
	{
		if (isset($this->fields[$name])) {
			return $this->fields[$name]->value();
		}

		throw new NoSuchProperty("Block doesn't have field '{$name}'");
	}

	/**
	 * This block alone, wrapper element included. Supports the same
	 * arguments as `Blocks::render()`.
	 */
	public function render(mixed ...$args): Markup
	{
		$ctx = new RenderContext($this->owner, $this->fieldName, $this->columns, $args);

		return new Markup($this->renderWith($ctx, $this->field->services()->blocks->cached($this->owner)));
	}

	/**
	 * The rendering contract: `{prefix}-block` plus the meta class, the
	 * meta id, `data-type` — or `data-split` for a split, whose blocks
	 * follow inside —, the layout as data attributes and custom
	 * properties, then the type's output. An empty output emits no
	 * element, so a block whose asset is gone leaves no grid cell.
	 *
	 * @param Closure(class-string<BlockType>): BlockType $types
	 */
	public function renderWith(RenderContext $ctx, Closure $types): string
	{
		if ($this->type === null) {
			$inner = '';

			foreach ($this->blocks as $block) {
				$inner .= $block->renderWith($ctx, $types);
			}
		} else {
			$inner = $types($this->type)->render($this, $ctx);
		}

		if ($inner === '') {
			return '';
		}

		$class = $ctx->prefix() . '-block';
		$styleClass = $this->styleClass();

		if ($styleClass !== null) {
			$class .= ' ' . $styleClass;
		}

		$attributes = ' class="' . escape($class) . '"';
		$id = $this->elementId();

		if ($id !== null) {
			$attributes .= ' id="' . escape($id) . '"';
		}

		$attributes .= $this->type === null
			? ' data-split="' . escape((string) $this->split()) . '"'
			: ' data-type="' . escape((string) $this->handle()) . '"';
		$layout = $this->layout;
		// A block on the field's grid carries the lines it starts at; the
		// blocks of a split follow each other on its area.
		$position = $layout->placed() ? " data-col=\"{$layout->col}\" data-row=\"{$layout->row}\"" : '';
		$style =
			"--colspan: {$layout->colspan}; --rowspan: {$layout->rowspan}"
			. ($layout->placed() ? "; --col: {$layout->col}; --row: {$layout->row}" : '');
		$attributes .=
			" data-colspan=\"{$layout->colspan}\" data-rowspan=\"{$layout->rowspan}\"{$position}"
			. " style=\"{$style}\"";

		return "<div{$attributes}>{$inner}</div>";
	}

	/**
	 * @param callable(Value): mixed $resolve
	 * @return array<string, mixed>
	 */
	private function values(callable $resolve): array
	{
		return array_map(static fn(Field\Field $field): mixed => $resolve($field->value()), $this->fields);
	}

	/**
	 * @param array<array-key, mixed> $map
	 * @return array<array-key, mixed>|stdClass
	 */
	private static function object(array $map): array|stdClass
	{
		return $map === [] ? new stdClass() : $map;
	}
}
