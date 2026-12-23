<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Block as Builtin;
use Cosray\Field\Blocks;
use Cosray\Field\Entries;
use Cosray\Field\File;
use Cosray\Field\Image;
use Cosray\Field\Reference;
use Cosray\Field\RichText;
use Cosray\Field\Text;
use Cosray\Field\Textarea;
use Cosray\Field\Video;
use Cosray\References\Scanner;
use Cosray\Tests\Fixtures\Block\TextBlock;
use Cosray\Tests\Fixtures\Field\TestPlace;
use Cosray\Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class ReferenceScannerTest extends TestCase
{
	public function testAVideosPosterIsAReference(): void
	{
		$found = new Scanner()->scan([
			'clip' => [
				'type' => Video::class,
				'value' => ['zxx' => [['uid' => 'videoasset001', 'meta' => ['poster' => 'posterimage01']]]],
			],
		]);

		$this->assertContains('posterimage01', $found['assets']);
	}

	public function testAFieldTypeDeclaresItsOwnReferences(): void
	{
		$refs = new Scanner()->scan([
			'place' => ['type' => TestPlace::class, 'value' => ['zxx' => 'node-place']],
			'blocks' => [
				'type' => Blocks::class,
				'value' => [
					'zxx' => [
						$this->block(TextBlock::class, [
							'text' => ['type' => TestPlace::class, 'value' => ['zxx' => 'node-in-block']],
						]),
					],
				],
			],
		]);

		$this->assertSame(['node-in-block', 'node-place'], $refs['nodes']);
	}

	public function testCollectsAnImagesLink(): void
	{
		$refs = new Scanner()->scan([
			'hero' => [
				'type' => Image::class,
				'value' => [
					'zxx' => [
						['uid' => 'img-a', 'meta' => ['link' => ['node' => 'node-a']]],
						['uid' => 'img-b', 'meta' => ['link' => ['asset' => 'doc-b', 'target' => '_blank']]],
						['uid' => 'img-c', 'meta' => ['link' => ['href' => 'https://example.com']]],
					],
				],
			],
		]);

		$this->assertSame(['doc-b', 'img-a', 'img-b', 'img-c'], $refs['assets']);
		$this->assertSame(['node-a'], $refs['nodes']);
	}

	public function testCollectsEveryCarrierKind(): void
	{
		$refs = new Scanner()->scan([
			'title' => ['type' => Text::class, 'value' => ['de' => 'Titel']],
			'hero' => [
				'type' => Image::class,
				'value' => ['zxx' => [['uid' => 'img-hero'], ['uid' => 'img-dup']]],
			],
			'download' => [
				'type' => File::class,
				'value' => ['zxx' => [['uid' => 'file-doc', 'meta' => ['zxx' => []]]]],
			],
			'body' => [
				'type' => RichText::class,
				'format' => 'cosray-richtext',
				'version' => 1,
				'value' => [
					'de' => $this->doc([
						$this->paragraph([
							$this->text('Datei', [['type' => 'link', 'attrs' => ['asset' => 'file-linked']]]),
							$this->text('Seite', [['type' => 'link', 'attrs' => ['node' => 'node-target']]]),
							['type' => 'image', 'attrs' => ['uid' => 'img-inline']],
						]),
					]),
					'en' => null,
				],
			],
			'blocks' => [
				'type' => Blocks::class,
				'value' => [
					'en' => [
						$this->block(Builtin\Image::class, [
							'image' => ['type' => Image::class, 'value' => ['zxx' => [['uid' => 'img-block']]]],
						]),
						$this->block(Builtin\Images::class, [
							'images' => [
								'type' => Image::class,
								'value' => ['zxx' => [['uid' => 'img-dup'], ['uid' => 'img-gallery']]],
							],
						]),
					],
					'de' => [
						$this->block(Builtin\Video::class, [
							'video' => ['type' => Video::class, 'value' => ['zxx' => [['uid' => 'vid-block']]]],
						]),
						$this->block(Builtin\RichText::class, [
							'text' => [
								'type' => RichText::class,
								'format' => 'cosray-richtext',
								'version' => 1,
								'value' => ['zxx' => $this->doc([
									$this->paragraph([
										$this->text('Link', [[
											'type' => 'link',
											'attrs' => ['node' => 'node-from-block'],
										]]),
									]),
								])],
							],
						]),
						$this->block(TextBlock::class, [
							'text' => ['type' => Textarea::class, 'value' => ['zxx' => 'plain']],
						]),
					],
				],
			],
			'staff' => [
				'type' => Entries::class,
				'value' => [
					'zxx' => [
						[
							'uid' => 'entry-own-uid',
							'type' => 'App\Node\Entries\Staff',
							'fields' => [
								'photo' => [
									'type' => Image::class,
									'value' => ['zxx' => [['uid' => 'img-entry']]],
								],
							],
						],
					],
				],
			],
		]);

		$this->assertSame(
			[
				'file-doc',
				'file-linked',
				'img-block',
				'img-dup',
				'img-entry',
				'img-gallery',
				'img-hero',
				'img-inline',
				'vid-block',
			],
			$refs['assets'],
		);
		$this->assertSame(['node-from-block', 'node-target'], $refs['nodes']);
	}

	public function testCollectsReferenceFieldTargets(): void
	{
		$refs = new Scanner()->scan([
			'related' => [
				'type' => Reference::class,
				'value' => ['zxx' => [['uid' => 'ref-b'], ['uid' => 'ref-a'], ['uid' => '']]],
			],
			'hero' => [
				'type' => Image::class,
				'value' => ['zxx' => [['uid' => 'img-hero']]],
			],
			'staff' => [
				'type' => Entries::class,
				'value' => [
					'zxx' => [
						[
							'uid' => 'entry-own-uid',
							'type' => 'App\Node\Entries\Staff',
							'fields' => [
								'author' => [
									'type' => Reference::class,
									'value' => ['zxx' => [['uid' => 'ref-nested']]],
								],
							],
						],
					],
				],
			],
		]);

		// Reference targets land in nodes; the media field stays an asset.
		$this->assertSame(['img-hero'], $refs['assets']);
		$this->assertSame(['ref-a', 'ref-b', 'ref-nested'], $refs['nodes']);
	}

	public function testEntryUidsAreNotReferences(): void
	{
		$refs = new Scanner()->scan([
			'staff' => [
				'type' => Entries::class,
				'value' => [
					'zxx' => [
						['uid' => 'embedded-entry', 'type' => 'App\Staff', 'fields' => []],
					],
				],
			],
		]);

		$this->assertSame([], $refs['assets']);
		$this->assertSame([], $refs['nodes']);
	}

	public function testCollectsTheBlocksOfASplit(): void
	{
		$refs = new Scanner()->scan([
			'blocks' => [
				'type' => Blocks::class,
				'value' => [
					'zxx' => [[
						'uid' => 'split',
						'layout' => ['colspan' => 12, 'rowspan' => 1, 'indent' => 0],
						'blocks' => [
							$this->block(Builtin\Image::class, [
								'image' => ['type' => Image::class, 'value' => ['zxx' => [['uid' => 'img-in-split']]]],
							]),
							$this->block(Builtin\Video::class, [
								'video' => ['type' => Video::class, 'value' => ['zxx' => [['uid' => 'vid-in-split']]]],
							]),
						],
					]],
				],
			],
		]);

		$this->assertSame(['img-in-split', 'vid-in-split'], $refs['assets']);
	}

	public function testToleratesMalformedContent(): void
	{
		$refs = new Scanner()->scan([
			'junk' => 'not a field',
			'untyped' => ['value' => ['zxx' => [['uid' => 'ignored']]]],
			'unknown' => ['type' => 'no-such-type', 'value' => ['zxx' => [['uid' => 'ignored']]]],
			'hero' => [
				'type' => Image::class,
				'value' => [
					'zxx' => [
						['uid' => ''],
						['uid' => 42],
						['meta' => []],
						'not-an-item',
						['uid' => 'img-valid'],
					],
				],
			],
			'blocks' => [
				'type' => Blocks::class,
				'value' => ['zxx' => ['not-a-block', ['type' => Builtin\Image::class, 'fields' => 'nope']]],
			],
		]);

		$this->assertSame(['img-valid'], $refs['assets']);
		$this->assertSame([], $refs['nodes']);
	}

	public function testEmptyAndNonArrayContent(): void
	{
		$this->assertSame(['assets' => [], 'nodes' => []], new Scanner()->scan([]));
		$this->assertSame(['assets' => [], 'nodes' => []], new Scanner()->scan(null));
		$this->assertSame(['assets' => [], 'nodes' => []], new Scanner()->scan('html'));
	}

	public function testAMenuItemReferencesItsNodeWhateverItsType(): void
	{
		foreach (['node', 'children', 'teaser'] as $type) {
			$this->assertSame(
				['assets' => ['item-file', 'item-icon'], 'nodes' => ['item-node']],
				new Scanner()->menuItem([
					'type' => $type,
					'node' => 'item-node',
					'image' => 'item-icon',
					'asset' => 'item-file',
				]),
			);
		}
	}

	public function testAMenuItemsValuesThatAreNoUidsAreNoReferences(): void
	{
		$none = ['assets' => [], 'nodes' => []];

		$this->assertSame($none, new Scanner()->menuItem([
			'type' => 'teaser',
			'node' => 0,
			'image' => 7,
			'asset' => [],
		]));
		$this->assertSame($none, new Scanner()->menuItem([
			'type' => 'node',
			'node' => '',
			'image' => '',
			'asset' => null,
		]));
		$this->assertSame($none, new Scanner()->menuItem(['type' => 'label']));
		$this->assertSame($none, new Scanner()->menuItem(null));
	}

	private function block(string $type, array $fields): array
	{
		return [
			'uid' => 'block-own-uid',
			'type' => $type,
			'layout' => ['colspan' => 12, 'rowspan' => 1, 'indent' => 0],
			'fields' => $fields,
		];
	}

	private function doc(array $content): array
	{
		return ['type' => 'doc', 'content' => $content];
	}

	private function paragraph(array $content): array
	{
		return ['type' => 'paragraph', 'content' => $content];
	}

	private function text(string $text, array $marks = []): array
	{
		$node = ['type' => 'text', 'text' => $text];

		if ($marks !== []) {
			$node['marks'] = $marks;
		}

		return $node;
	}
}
