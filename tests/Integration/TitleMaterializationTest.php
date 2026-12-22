<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Container\Container;
use Celema\Core\Request;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Field\Services;
use Cosray\Field\Text;
use Cosray\Locales;
use Cosray\Node\Classes;
use Cosray\Node\Types;
use Cosray\Tests\Fixtures\Node\NodeWithClassTitleAttribute;
use Cosray\Tests\Fixtures\Node\TestEmbeddedDocument;
use Cosray\Tests\Fixtures\Node\TestPage;
use Cosray\Tests\IntegrationTestCase;
use Cosray\Title\Rebuild;

/**
 * @internal
 *
 * @coversNothing
 */
final class TitleMaterializationTest extends IntegrationTestCase
{
	public function container(): Container
	{
		$container = parent::container();
		$container->instance(Classes::class)->add('title-field-type', NodeWithClassTitleAttribute::class);
		$container->instance(Classes::class)->add('title-dynamic-type', TestPage::class);
		$container->instance(Classes::class)->add('title-embedded-type', TestEmbeddedDocument::class);

		return $container;
	}

	public function testRebuildCopiesFieldTitleVerbatim(): void
	{
		$type = $this->createTestType('title-field-type');
		$this->createTestNode([
			'uid' => 'title-mat-field',
			'type' => $type,
			'content' => ['heading' => ['type' => Text::class, 'value' => ['en' => ' Doc ', 'de' => 'Dok']]],
		]);

		$this->rebuild();

		// Field titles are copied per locale (blanks aside), no fallback baked in.
		// jsonb reorders keys, so compare order-insensitively.
		$this->assertEquals(['en' => 'Doc', 'de' => 'Dok'], $this->titleOf('title-mat-field'));
	}

	public function testRebuildEvaluatesDynamicTitlePerLocale(): void
	{
		$type = $this->createTestType('title-dynamic-type');
		$this->createTestNode([
			'uid' => 'title-mat-dyn',
			'type' => $type,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Hello', 'de' => 'Hallo']]],
		]);

		$this->rebuild();

		$this->assertEquals(['en' => 'Hello', 'de' => 'Hallo'], $this->titleOf('title-mat-dyn'));
	}

	public function testRebuildEvaluatesEmbeddedTitleProviderPerLocale(): void
	{
		$type = $this->createTestType('title-embedded-type');
		$this->createTestNode([
			'uid' => 'title-mat-embedded',
			'type' => $type,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Embedded', 'de' => 'Eingebettet']],
			],
		]);

		$this->rebuild();

		$this->assertEquals(
			['en' => 'Embedded', 'de' => 'Eingebettet'],
			$this->titleOf('title-mat-embedded'),
		);
	}

	public function testRebuildCollapsesDynamicTitleToNeutral(): void
	{
		$type = $this->createTestType('title-dynamic-type');
		// Only English is set; German falls back to it, so every locale resolves
		// to the same string and the map collapses to the neutral key.
		$this->createTestNode([
			'uid' => 'title-mat-solo',
			'type' => $type,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Solo']]],
		]);

		$this->rebuild();

		$this->assertSame(['zxx' => 'Solo'], $this->titleOf('title-mat-solo'));
	}

	public function testRebuildDoesNotRecordHistoryOrBumpChanged(): void
	{
		$type = $this->createTestType('title-dynamic-type');
		$this->createTestNode([
			'uid' => 'title-mat-quiet',
			'type' => $type,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Quiet']]],
		]);

		$before = $this->changedOf('title-mat-quiet');
		$history = $this->historyCount('title-mat-quiet');

		$this->rebuild();

		$this->assertSame($before, $this->changedOf('title-mat-quiet'));
		$this->assertSame($history, $this->historyCount('title-mat-quiet'));
	}

	public function testLabelReadsTheMaterializedTitle(): void
	{
		$type = $this->createTestType('title-dynamic-type');
		$this->createTestNode([
			'uid' => 'title-label-stored',
			'type' => $type,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Live']]],
		]);
		$this->storeTitle('title-label-stored', ['en' => 'Stored']);

		$node = $this->cmsFor('en')->node->byUid('title-label-stored');

		$this->assertNotNull($node);
		// Labelling reads the column; title() keeps resolving live.
		$this->assertSame('Stored', $node->label());
		$this->assertSame('Live', $node->title());
	}

	public function testLabelFallsBackToLiveResolution(): void
	{
		$type = $this->createTestType('title-dynamic-type');
		$this->createTestNode([
			'uid' => 'title-label-empty',
			'type' => $type,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Live']]],
		]);

		// Nothing materialized the title yet, so the map is still empty.
		$node = $this->cmsFor('en')->node->byUid('title-label-empty');

		$this->assertNotNull($node);
		$this->assertSame('Live', $node->label());
	}

	public function testLabelFollowsTheRequestLocale(): void
	{
		$type = $this->createTestType('title-dynamic-type');
		$this->createTestNode([
			'uid' => 'title-label-locales',
			'type' => $type,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Live']]],
		]);
		$this->storeTitle('title-label-locales', ['en' => 'Hello', 'de' => 'Hallo']);

		$this->assertSame('Hallo', $this->cmsFor('de')->node->byUid('title-label-locales')?->label());
		$this->assertSame('Hello', $this->cmsFor('en')->node->byUid('title-label-locales')?->label());
	}

	public function testLabelWalksTheLocaleFallbackChain(): void
	{
		$type = $this->createTestType('title-dynamic-type');
		$this->createTestNode([
			'uid' => 'title-label-fallback',
			'type' => $type,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Live']]],
		]);
		$this->storeTitle('title-label-fallback', ['en' => 'Hello']);

		// 'Live' would mean it gave up on the column and resolved the node again.
		$this->assertSame('Hello', $this->cmsFor('de')->node->byUid('title-label-fallback')?->label());
	}

	private function cmsFor(string $localeId): Cms
	{
		$request = new Request($this->psrRequest($localeId));
		$locales = $request->get('locales');
		assert($locales instanceof Locales, 'The psr request fixture carries the locales');
		// Live title resolution reads the default locale off the request, which
		// the psr request fixture does not carry.
		$request = $request->with('defaultLocale', $locales->getDefault());

		$context = new Context(
			$this->db(),
			$request,
			$this->config(),
			$this->container(),
			$this->factory(),
		);

		return new Cms($context, Services::withDefaults());
	}

	/** @param array<string, string> $map */
	private function storeTitle(string $uid, array $map): void
	{
		$this->db()->execute(
			'UPDATE cms.nodes SET title = :title::jsonb WHERE uid = :uid',
			['uid' => $uid, 'title' => json_encode($map)],
		)->run();
	}

	private function rebuild(): array
	{
		$context = $this->createContext();
		$cms = new Cms($context, Services::withDefaults());

		return new Rebuild($context, $cms, $this->titleLocales(), new Types())->run();
	}

	private function titleLocales(): Locales
	{
		$locales = new Locales();
		$locales->add('en', title: 'English');
		$locales->add('de', title: 'Deutsch', fallback: 'en');

		return $locales;
	}

	/**
	 * @return array<string, string>
	 */
	private function titleOf(string $uid): array
	{
		$title = $this->db()->execute(
			'SELECT title FROM cms.nodes WHERE uid = :uid',
			['uid' => $uid],
		)->one()['title'];

		return json_decode((string) $title, true);
	}

	private function changedOf(string $uid): string
	{
		return (string) $this->db()->execute(
			'SELECT changed FROM cms.nodes WHERE uid = :uid',
			['uid' => $uid],
		)->one()['changed'];
	}

	private function historyCount(string $uid): int
	{
		return (int) $this->db()->execute(
			'SELECT count(*) AS c FROM cms.events e
				JOIN cms.nodes n ON n.node = e.node WHERE n.uid = :uid',
			['uid' => $uid],
		)->one()['c'];
	}
}
