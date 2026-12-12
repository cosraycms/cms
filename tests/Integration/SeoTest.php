<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Cosray\Bootstrap;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Field\Services;
use Cosray\Locales;
use Cosray\Node\Writer;
use Cosray\Seo\Meta;
use Cosray\Seo\Resolver;
use Cosray\Tests\Fixtures\Node\SeoDataPage;
use Cosray\Tests\Fixtures\Node\SeoHiddenPage;
use Cosray\Tests\Fixtures\Node\SeoPage;
use Cosray\Tests\IntegrationTestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class SeoTest extends IntegrationTestCase
{
	private const string LONG =
		'Seit 1874 braut die Familie in siebter Generation ihr Bier im Dorf, mit Hopfen aus der Region, '
			. 'Malz aus Franken und Wasser aus dem eigenen Brunnen, und schenkt es im Gasthof neben der Brauerei aus.';

	private Context $context;
	private Cms $cms;
	private Writer $writer;
	private Locales $languages;

	/** @var array<string, ?string> the site's locales and their domains */
	private array $domains = ['de' => 'example.de', 'en' => 'example.com'];

	protected function setUp(): void
	{
		parent::setUp();

		$this->boot();
	}

	public function testTheTitleTemplateAndTheFirstLongParagraphFillWhatTheFieldsLeaveEmpty(): void
	{
		$this->page(
			'brewery',
			['de' => 'Brauerei'],
			[
				'de' => [
					['heading', 'Willkommen in der Familienbrauerei mitten im schönen Frankenland'],
					'Grüß Gott!',
					self::LONG,
				],
			],
			[
				'de' => '/brauerei',
			],
		);

		$meta = $this->meta('brewery');

		$this->assertSame('Brauerei | Example', $meta->title);
		$this->assertNotNull($meta->description);
		$this->assertStringStartsWith('Seit 1874 braut die Familie', $meta->description);
		$this->assertStringEndsWith('…', $meta->description);
		$this->assertLessThanOrEqual(161, mb_strlen($meta->description));
		$this->assertSame('https://example.de/brauerei', $meta->canonical);
		$this->assertSame([], $meta->robots);
	}

	public function testOwnFieldsCountInTheirLocaleOnly(): void
	{
		$this->page(
			'own',
			['de' => 'Brauerei', 'en' => 'Brewery'],
			[
				'de' => [self::LONG],
				'en' => ['Brewed by the family since 1874, with hops from the region and water from its own well.'],
			],
			['de' => '/brauerei', 'en' => '/brewery'],
			['seoTitle' => ['de' => 'Familienbrauerei seit 1874'], 'seoDescription' => ['de' => 'Bier aus Franken.']],
		);

		$german = $this->meta('own');
		$english = $this->meta('own', 'en');

		$this->assertSame('Familienbrauerei seit 1874', $german->title);
		$this->assertSame('Bier aus Franken.', $german->description);
		$this->assertSame('Brewery | Example', $english->title);
		$this->assertStringStartsWith('Brewed by the family', (string) $english->description);
	}

	public function testTheHomePageIsTitledWithTheSiteName(): void
	{
		$this->page('home', ['de' => 'Startseite'], ['de' => [self::LONG]], ['de' => '/']);

		$this->assertSame('Example', $this->meta('home')->title);
	}

	public function testTranslatedLocalesAreAlternatesWithTheDefaultLocaleAsXDefault(): void
	{
		$this->page(
			'both',
			['de' => 'Brauerei', 'en' => 'Brewery'],
			['de' => [self::LONG]],
			['de' => '/brauerei', 'en' => '/brewery'],
		);

		$expected = [
			'de' => 'https://example.de/brauerei',
			'en' => 'https://example.com/brewery',
			'x-default' => 'https://example.de/brauerei',
		];
		$english = $this->meta('both', 'en');

		$this->assertSame($expected, $this->meta('both')->alternates);
		$this->assertSame($expected, $english->alternates);
		$this->assertSame('https://example.com/brewery', $english->canonical);
		$this->assertStringContainsString(
			'<link rel="alternate" hreflang="en" href="https://example.com/brewery">',
			(string) $english->head(),
		);
	}

	public function testAnUntranslatedLocaleCanonicalizesToTheFallbackAndIsNotIndexed(): void
	{
		$this->page(
			'german',
			['de' => 'Brauerei'],
			['de' => [self::LONG]],
			['de' => '/brauerei', 'en' => '/brauerei-en'],
		);

		$english = $this->meta('german', 'en');

		$this->assertSame('https://example.de/brauerei', $english->canonical);
		$this->assertSame([], $english->alternates);
		$this->assertSame(['de' => 'https://example.de/brauerei'], $this->resolver()->indexed($this->node('german')));
	}

	public function testATranslationWithoutAPathOfItsOwnHasItsAddressOnItsDomain(): void
	{
		$this->page('home', ['de' => 'Startseite', 'en' => 'Home'], ['de' => [self::LONG]], ['de' => '/']);
		$this->page('both', ['de' => 'Brauerei', 'en' => 'Brewery'], ['de' => [self::LONG]], ['de' => '/brauerei']);

		$this->assertSame('https://example.com/', $this->meta('home', 'en')->canonical);

		$expected = [
			'de' => 'https://example.de/brauerei',
			'en' => 'https://example.com/brauerei',
			'x-default' => 'https://example.de/brauerei',
		];
		$english = $this->meta('both', 'en');

		$this->assertSame('https://example.com/brauerei', $english->canonical);
		$this->assertSame($expected, $english->alternates);
		$this->assertSame($expected, $this->meta('both')->alternates);
	}

	public function testWithoutDomainsATranslationNeedsAPathOfItsOwn(): void
	{
		$this->domains = ['de' => null, 'en' => null];
		$this->boot();
		$this->page('both', ['de' => 'Brauerei', 'en' => 'Brewery'], ['de' => [self::LONG]], ['de' => '/brauerei']);

		$english = $this->meta('both', 'en');

		$this->assertSame('https://example.de/brauerei', $english->canonical);
		$this->assertSame([], $english->alternates);
		$this->assertSame(['de' => 'https://example.de/brauerei'], $this->resolver()->indexed($this->node('both')));
	}

	public function testAnAddressLocalesShareIsListedOnce(): void
	{
		$this->domains = ['de' => 'example.de', 'en' => 'example.de'];
		$this->boot();
		$this->page('both', ['de' => 'Brauerei', 'en' => 'Brewery'], ['de' => [self::LONG]], ['de' => '/brauerei']);

		$this->assertSame(['de' => 'https://example.de/brauerei'], $this->resolver()->indexed($this->node('both')));
	}

	public function testAPageThatIsNoAlternateNamesNone(): void
	{
		$this->domains['fr'] = 'example.fr';
		$this->boot();
		$this->page(
			'three',
			['de' => 'Brauerei', 'en' => 'Brewery'],
			['de' => [self::LONG]],
			['de' => '/brauerei', 'en' => '/brewery', 'fr' => '/brasserie'],
		);

		$french = $this->meta('three', 'fr');

		$this->assertSame('https://example.de/brauerei', $french->canonical);
		$this->assertSame([], $french->alternates);
		$this->assertCount(3, $this->meta('three', 'en')->alternates);
	}

	public function testPathsOfARemovedLocaleAreNotIndexed(): void
	{
		$this->domains['fr'] = 'example.fr';
		$this->boot();
		$this->page(
			'removed',
			['de' => 'Brauerei', 'fr' => 'Brasserie'],
			['de' => [self::LONG]],
			['de' => '/brauerei', 'fr' => '/brasserie'],
		);
		unset($this->domains['fr']);
		$this->boot();

		$this->assertSame(['de' => 'https://example.de/brauerei'], $this->resolver()->indexed($this->node('removed')));
	}

	public function testALoopOverTheLocalesCanAskForMetadata(): void
	{
		$this->page('both', ['de' => 'Brauerei', 'en' => 'Brewery'], ['de' => [self::LONG]], ['de' => '/brauerei']);
		$titles = [];

		foreach ($this->languages as $locale) {
			$titles[] = $this->meta('both', $locale->id)->title;
		}

		$this->assertSame(['Brauerei | Example', 'Brewery | Example'], $titles);
	}

	public function testNoindexAsksSearchEnginesToLeaveThePageOut(): void
	{
		$this->page(
			'not-found',
			['de' => 'Nicht gefunden', 'en' => 'Not found'],
			['de' => [self::LONG]],
			['de' => '/http404', 'en' => '/not-found'],
			['seoNoindex' => true],
		);

		$meta = $this->meta('not-found');

		$this->assertTrue($meta->noindex());
		$this->assertSame([], $meta->alternates);
		$this->assertStringContainsString('<meta name="robots" content="noindex">', (string) $meta->head());
		$this->assertSame([], $this->resolver()->indexed($this->node('not-found')));
	}

	public function testANodeChangesItsEntryThroughTheContract(): void
	{
		$this->writer->create(
			$this->writer
				->prepare(SeoDataPage::class, ['title' => ['de' => 'Rauchbier </script><script>alert(1)']])
				->uid('data')
				->path('de', '/rauchbier')
				->published(),
		);

		$meta = $this->meta('data');
		$head = (string) $meta->head();

		$this->assertSame('Computed: Rauchbier </script><script>alert(1)', $meta->title);
		$this->assertSame(
			[[
				'@context' => 'https://schema.org',
				'@type' => 'Product',
				'name' => 'Rauchbier </script><script>alert(1)',
			]],
			$meta->data,
		);
		$this->assertStringContainsString('<script type="application/ld+json">', $head);
		$this->assertStringNotContainsString('<script>alert(1)', $head);
		$this->assertStringContainsString('<title>Computed: Rauchbier &lt;/script&gt;', $head);
	}

	public function testANodeThatSetsNoindexNamesNoAlternates(): void
	{
		$this->writer->create(
			$this->writer
				->prepare(SeoHiddenPage::class, ['title' => ['de' => 'Intern', 'en' => 'Internal']])
				->uid('hidden')
				->path('de', '/intern')
				->path('en', '/internal')
				->published(),
		);

		$meta = $this->meta('hidden');

		$this->assertTrue($meta->noindex());
		$this->assertSame([], $meta->alternates);
	}

	public function testAPageWithoutNodeIsTitledWithTheSiteNameAndNotIndexed(): void
	{
		$meta = $this->cms->seo(null);

		$this->assertSame('Example', $meta->title);
		$this->assertTrue($meta->noindex());
		$this->assertNull($meta->canonical);
	}

	public function testTheConfiguredImageIsTheFallbackPreview(): void
	{
		$this->boot(['seo.image' => '/images/preview.jpg']);
		$this->page('image', ['de' => 'Bild'], ['de' => [self::LONG]], ['de' => '/bild']);

		$this->assertSame('https://example.de/images/preview.jpg', $this->meta('image')->image);
	}

	public function testANodeOffersItsOwnPreviewBeforeTheConfiguredImage(): void
	{
		$this->boot(['seo.image' => '/images/preview.jpg']);
		$this->writer->create(
			$this->writer
				->prepare(SeoDataPage::class, ['title' => ['de' => 'Rauchbier']])
				->uid('data')
				->path('de', '/rauchbier')
				->published(),
		);

		$this->assertSame('https://example.de/rauchbier.jpg', $this->meta('data')->image);
	}

	public function testWithoutAppUrlThereAreNoAddresses(): void
	{
		$this->boot(['app.url' => null]);
		$this->page(
			'local',
			['de' => 'Lokal', 'en' => 'Local'],
			['de' => [self::LONG]],
			[
				'de' => '/lokal',
				'en' => '/local',
			],
		);

		$meta = $this->meta('local');

		$this->assertNull($meta->canonical);
		$this->assertSame([], $meta->alternates);
	}

	/** @param array<string, mixed> $settings */
	private function boot(array $settings = []): void
	{
		$this->languages = new Locales();

		foreach ($this->domains as $id => $domain) {
			$this->languages->add(
				$id,
				$id,
				fallback: $id === 'de' ? null : 'de',
				pgDict: 'simple',
				domains: $domain === null ? null : [$domain],
			);
		}

		$container = $this->container();
		$container->tag(Bootstrap::NODE_TAG)->add('seo-page', SeoPage::class);
		$container->tag(Bootstrap::NODE_TAG)->add('seo-data-page', SeoDataPage::class);
		$container->tag(Bootstrap::NODE_TAG)->add('seo-hidden-page', SeoHiddenPage::class);
		$config = $this->config([
			'app.url' => 'https://example.de',
			'app.title' => 'Example',
			...$settings,
		]);
		$this->context = Context::console($this->db(), $config, $container, $this->factory(), $this->languages);
		$services = Services::withDefaults();
		$this->cms = new Cms($this->context, $services);
		$this->writer = new Writer($this->context, $this->cms, $services->types);
	}

	/**
	 * @param array<string, string> $titles
	 * @param array<string, list<string|array{string, string}>> $blocks body blocks by locale: paragraphs, or [type, text]
	 * @param array<string, string> $paths
	 * @param array<string, mixed> $fields
	 */
	private function page(string $uid, array $titles, array $blocks, array $paths, array $fields = []): void
	{
		$body = array_map(static fn(array $items): array => [
			'type' => 'doc',
			'content' => array_map(static function (string|array $item): array {
				[$type, $text] = is_array($item) ? $item : ['paragraph', $item];

				return [
					'type' => $type,
					...($type === 'heading' ? ['attrs' => ['level' => 2]] : []),
					'content' => [['type' => 'text', 'text' => $text]],
				];
			}, $items),
		], $blocks);
		$prepared = $this->writer->prepare(SeoPage::class, ['title' => $titles, 'body' => $body, ...$fields])->uid(
			$uid,
		);

		foreach ($paths as $locale => $path) {
			$prepared = $prepared->path($locale, $path);
		}

		$this->writer->create($prepared->published());
	}

	private function node(string $uid): object
	{
		$node = $this->cms->node->working($uid);
		$this->assertNotNull($node);

		return $node;
	}

	private function meta(string $uid, string $locale = 'de'): Meta
	{
		return $this->resolver()->meta($this->node($uid), $this->languages->get($locale));
	}

	private function resolver(): Resolver
	{
		return new Resolver($this->context, $this->cms, Services::withDefaults()->types);
	}
}
