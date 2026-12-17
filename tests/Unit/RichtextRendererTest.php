<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Assets\Asset;
use Cosray\References\Resolver;
use Cosray\Richtext\Renderer;
use Cosray\Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class RichtextRendererTest extends TestCase
{
	private function resolver(): Resolver
	{
		return new class implements Resolver {
			public function testALinkPrintsTheRelTheEditorAdded(): void
			{
				$html = new Renderer($this->resolver())->render([
					'type' => 'doc',
					'content' => [
						[
							'type' => 'paragraph',
							'content' => [
								[
									'type' => 'text',
									'text' => 'x',
									'marks' => [['type' => 'link', 'attrs' => ['href' => '/a', 'rel' => 'sponsored']]],
								],
							],
						],
					],
				]);

				$this->assertSame('<p><a href="/a" rel="noopener sponsored">x</a></p>', $html);
			}

			public function testAStoredLinkWithAnUnsafeSchemeBecomesPlainText(): void
			{
				$renderer = new Renderer($this->resolver());

				$html = $renderer->render([
					'type' => 'doc',
					'content' => [
						[
							'type' => 'paragraph',
							'content' => [
								[
									'type' => 'text',
									'text' => 'klick',
									'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]],
								],
							],
						],
					],
				]);

				$this->assertSame('<p>klick</p>', $html);
				$this->assertSame(['unsafe link href'], $renderer->notices());
			}

			public function asset(string $uid): ?Asset
			{
				return match ($uid) {
					'img1' => new Asset(
						uid: 'img1',
						disk: 'local',
						key: 'ab/img1/photo.jpg',
						filename: 'Photo.jpg',
						mime: 'image/jpeg',
						meta: ['alt' => ['zxx' => 'Ein Foto']],
					),
					'doc1' => new Asset(
						uid: 'doc1',
						disk: 'local',
						key: 'cd/doc1/paper.pdf',
						filename: 'Paper.pdf',
						mime: 'application/pdf',
					),
					default => null,
				};
			}

			public function nodePath(string $uid): ?string
			{
				return $uid === 'n1' ? '/de/ueber-uns' : null;
			}

			public function localize(array $map): mixed
			{
				return $map['de'] ?? $map['zxx'] ?? null;
			}
		};
	}

	public function testRendersBlocksAndAttributes(): void
	{
		$renderer = new Renderer($this->resolver());
		$html = $renderer->render([
			'type' => 'doc',
			'content' => [
				[
					'type' => 'paragraph',
					'attrs' => ['class' => 'intro', 'align' => 'center'],
					'content' => [['type' => 'text', 'text' => 'Auf & davon']],
				],
				[
					'type' => 'heading',
					'attrs' => ['level' => 2],
					'content' => [['type' => 'text', 'text' => 'Titel']],
				],
				[
					'type' => 'orderedList',
					'attrs' => ['start' => 3],
					'content' => [
						[
							'type' => 'listItem',
							'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Drei']]]],
						],
					],
				],
				[
					'type' => 'blockquote',
					'content' => [
						['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Zitat']]],
					],
				],
				['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => '<?php echo 1;']]],
				['type' => 'horizontalRule', 'attrs' => ['class' => 'fancy']],
				[
					'type' => 'paragraph',
					'content' => [
						['type' => 'text', 'text' => 'Zeile'],
						['type' => 'hardBreak'],
						['type' => 'text', 'text' => 'zwei'],
					],
				],
			],
		]);

		$this->assertSame(
			'<p class="intro" style="text-align: center">Auf &amp; davon</p>'
				. '<h2>Titel</h2>'
				. '<ol start="3"><li>Drei</li></ol>'
				. '<blockquote><p>Zitat</p></blockquote>'
				. '<pre><code>&lt;?php echo 1;</code></pre>'
				. '<hr class="fancy">'
				. '<p>Zeile<br>zwei</p>',
			$html,
		);
		$this->assertSame([], $renderer->notices());
	}

	public function testAListOfPlainParagraphsIsTight(): void
	{
		$html = $this->renderBlocks([
			self::bulletList(
				self::item(self::paragraph('Eins')),
				self::item(self::paragraph('Zwei'), self::bulletList(self::item(self::paragraph('Unten')))),
			),
		]);

		$this->assertSame('<ul><li>Eins</li><li>Zwei<ul><li>Unten</li></ul></li></ul>', $html);
	}

	public function testAnItemOfMoreThanAParagraphMakesItsListLoose(): void
	{
		$html = $this->renderBlocks([
			self::bulletList(
				self::item(self::paragraph('Eins')),
				self::item(self::paragraph('Zwei'), self::paragraph('Mehr')),
			),
		]);

		$this->assertSame('<ul><li><p>Eins</p></li><li><p>Zwei</p><p>Mehr</p></li></ul>', $html);
	}

	public function testAParagraphWithAttributesMakesItsListLoose(): void
	{
		$html = $this->renderBlocks([
			self::bulletList(
				self::item(self::paragraph('Eins')),
				self::item(self::paragraph('Zwei', ['align' => 'center'])),
			),
		]);

		$this->assertSame(
			'<ul><li><p>Eins</p></li><li><p style="text-align: center">Zwei</p></li></ul>',
			$html,
		);
	}

	public function testANestedListIsTightOrLooseOnItsOwn(): void
	{
		$html = $this->renderBlocks([
			self::orderedList(
				self::item(self::paragraph('Eins'), self::paragraph('Mehr')),
				self::item(self::paragraph('Zwei'), self::bulletList(self::item(self::paragraph('Unten')))),
			),
		]);

		$this->assertSame(
			'<ol><li><p>Eins</p><p>Mehr</p></li><li><p>Zwei</p><ul><li>Unten</li></ul></li></ol>',
			$html,
		);
	}

	public function testMarkNestingAndLinkKinds(): void
	{
		$renderer = new Renderer($this->resolver());
		$html = $renderer->render([
			'type' => 'doc',
			'content' => [
				[
					'type' => 'paragraph',
					'content' => [
						[
							'type' => 'text',
							'text' => 'extern',
							'marks' => [
								['type' => 'bold'],
								['type' => 'link', 'attrs' => ['href' => 'https://x.de?a=1&b=2', 'target' => '_blank']],
							],
						],
						[
							'type' => 'text',
							'text' => 'intern',
							'marks' => [['type' => 'link', 'attrs' => ['node' => 'n1', 'class' => 'button']]],
						],
						[
							'type' => 'text',
							'text' => 'Datei',
							'marks' => [['type' => 'link', 'attrs' => ['asset' => 'doc1']]],
						],
						[
							'type' => 'text',
							'text' => 'groß',
							'marks' => [
								['type' => 'style', 'attrs' => ['class' => 'cms-text-xl']],
								['type' => 'italic'],
							],
						],
						['type' => 'text', 'text' => 'H2O', 'marks' => [['type' => 'subscript']]],
						['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'code']]],
					],
				],
			],
		]);

		$this->assertSame(
			'<p>'
				. '<a href="https://x.de?a=1&amp;b=2" target="_blank" rel="noopener"><strong>extern</strong></a>'
				. '<a href="/de/ueber-uns" class="button">intern</a>'
				. '<a href="/assets/cd/doc1/paper.pdf">Datei</a>'
				. '<span class="cms-text-xl"><em>groß</em></span>'
				. '<sub>H2O</sub>'
				. '<code>x</code>'
				. '</p>',
			$html,
		);
	}

	public function testImagesResolveThroughTheCatalog(): void
	{
		$renderer = new Renderer($this->resolver());
		$html = $renderer->render([
			'type' => 'doc',
			'content' => [
				[
					'type' => 'paragraph',
					'content' => [
						['type' => 'image', 'attrs' => ['uid' => 'img1']],
						[
							'type' => 'image',
							'attrs' => ['uid' => 'img1', 'meta' => ['alt' => 'Anders', 'title' => 'Titel']],
						],
					],
				],
			],
		]);

		$this->assertSame(
			'<p>'
				. '<img src="/cache/ab/img1/photo-block.jpg" alt="Ein Foto" loading="lazy">'
				. '<img src="/cache/ab/img1/photo-block.jpg" alt="Anders" loading="lazy" title="Titel">'
				. '</p>',
			self::withoutFingerprints($html),
		);
	}

	public function testDegradesOnUnknownAndUnresolvable(): void
	{
		$renderer = new Renderer($this->resolver());
		$html = $renderer->render([
			'type' => 'doc',
			'content' => [
				['type' => 'callout', 'content' => [['type' => 'paragraph', 'content' => []]]],
				[
					'type' => 'paragraph',
					'content' => [
						['type' => 'image', 'attrs' => ['uid' => 'gone']],
						[
							'type' => 'text',
							'text' => 'tot',
							'marks' => [['type' => 'link', 'attrs' => ['node' => 'gone']]],
						],
						['type' => 'text', 'text' => 'markiert', 'marks' => [['type' => 'blink']]],
					],
				],
			],
		]);

		$this->assertSame('<p>totmarkiert</p>', $html);
		$this->assertSame(
			[
				"unknown node type 'callout'",
				"unresolvable image 'gone'",
				"unresolvable node link 'gone'",
				"unknown mark type 'blink'",
			],
			$renderer->notices(),
		);
	}

	public function testNonDocInputRendersEmpty(): void
	{
		$renderer = new Renderer($this->resolver());

		$this->assertSame('', $renderer->render(null));
		$this->assertSame('', $renderer->render(['type' => 'paragraph']));
	}

	/** @param list<array<string, mixed>> $blocks */
	private function renderBlocks(array $blocks): string
	{
		return new Renderer($this->resolver())->render(['type' => 'doc', 'content' => $blocks]);
	}

	/**
	 * @param array<string, mixed> $attrs
	 *
	 * @return array<string, mixed>
	 */
	private static function paragraph(string $text, array $attrs = []): array
	{
		return ['type' => 'paragraph', 'attrs' => $attrs, 'content' => [['type' => 'text', 'text' => $text]]];
	}

	/** @return array<string, mixed> */
	private static function item(array ...$blocks): array
	{
		return ['type' => 'listItem', 'content' => $blocks];
	}

	/** @return array<string, mixed> */
	private static function bulletList(array ...$items): array
	{
		return ['type' => 'bulletList', 'content' => $items];
	}

	/** @return array<string, mixed> */
	private static function orderedList(array ...$items): array
	{
		return ['type' => 'orderedList', 'content' => $items];
	}
}
