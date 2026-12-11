<?php

declare(strict_types=1);

namespace Cosray;

use Cosray\Exception\RuntimeException;
use Cosray\Field\Services;
use Cosray\Finder\Menu;
use Cosray\Finder\Node;
use Cosray\Finder\Nodes;
use Cosray\Finder\Render;
use Cosray\Node\Factory;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Cosray\Util\LiveReload;

/**
 * @property-read Nodes $nodes
 * @property-read Node $node
 */
class Cms
{
	private readonly Factory $nodeFactory;
	private readonly Types $types;

	public function __construct(
		private readonly Context $context,
		Services $services,
	) {
		$uid = $context->config->uid;
		$this->types = $services->types;
		$this->nodeFactory = new Factory(
			$context->container,
			$services,
			new Uid($uid->alphabet, $uid->length),
		);
	}

	public function __get(string $key): Nodes|Node|Menu
	{
		return match ($key) {
			'nodes' => new Nodes($this->context, $this, $this->nodeFactory, $this->types),
			'node' => new Node($this->context, $this, $this->nodeFactory, $this->types),
			default => throw new RuntimeException('Property not supported'),
		};
	}

	public function nodes(
		string $query = '',
	): Nodes {
		return new Nodes($this->context, $this, $this->nodeFactory, $this->types)->filter($query);
	}

	/**
	 * @param list<string> $types
	 * @return array<int, Wrapper>
	 */
	public function node(
		string $query,
		array $types = [],
		int $limit = 0,
		string $order = '',
	): array {
		$finder = new Nodes($this->context, $this, $this->nodeFactory, $this->types)->filter($query);

		if ($types !== []) {
			$finder->types(...$types);
		}

		if ($order !== '') {
			$finder->order($order);
		}

		if ($limit > 0) {
			$finder->limit($limit);
		}

		return iterator_to_array($finder);
	}

	public function menu(string $menu): Menu
	{
		return new Menu($this->context, $menu, $this);
	}

	/** @param array<string, mixed> $templateContext */
	public function render(
		string $id,
		array $templateContext = [],
		?bool $deleted = false,
		?bool $published = true,
	): Markup {
		return new Markup((string) new Render(
			$this->context,
			$this,
			$this->nodeFactory,
			$this->types,
			$id,
			$templateContext,
			$deleted,
			$published,
		));
	}

	/**
	 * The script tag for the dev server's live reload, or an empty string.
	 * `celema/server` only sets the script URL while running with
	 * `--watch`, so layouts can include it unconditionally.
	 */
	public function liveReload(): Markup
	{
		$url = LiveReload::url($this->context->request);

		return new Markup(
			$url === null ? '' : '<script src="' . htmlspecialchars($url, ENT_QUOTES) . '" defer></script>',
		);
	}

	/**
	 * A page's entry for search engines and link previews in the current
	 * locale, for the document's head: `<?= $cms->seo($node)->head() ?>`.
	 * Pass null on a page without a node, such as an error page.
	 */
	public function seo(?object $node): Seo\Meta
	{
		return new Seo\Resolver($this->context, $this, $this->types)->meta($node);
	}

	public function nodeFactory(): Factory
	{
		return $this->nodeFactory;
	}
}
