<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Core\Request;
use Cosray\Block\Heading;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Field\Option;
use Cosray\Field\Services;
use Cosray\Field\Text as TextField;
use Cosray\Locales;
use Cosray\Node\Classes;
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

	public function testTheHomePageOfALocalePrefixIsTitledWithTheSiteName(): void
	{
		$this->domains = ['de' => null, 'en' => null];
		$this->boot();
		$titles = ['de' => 'Startseite', 'en' => 'Home'];
		$this->page('home', $titles, ['de' => [self::LONG]], ['de' => '/de', 'en' => '/en']);
		$this->page('nested', $titles, ['de' => [self::LONG]], ['de' => '/de/start', 'en' => '/en/home']);

		$this->assertSame('Example', $this->meta('home', 'en')->title);
		$this->assertSame('Home | Example', $this->meta('nested', 'en')->title);
	}

	public function testTheDescriptionSkipsHeadingBlocks(): void
	{
		$heading = 'Willkommen in der Familienbrauerei mitten im schönen Frankenland';
		$this->page(
			'blocks',
			['de' => 'Brauerei'],
			['de' => [self::LONG]],
			['de' => '/brauerei'],
			[
				'blocks' => [[
					'uid' => 'heading',
					'type' => Heading::class,
					'layout' => ['colspan' => 12, 'rowspan' => 1],
					'fields' => [
						'text' => ['type' => TextField::class, 'value' => ['zxx' => $heading]],
						'level' => ['type' => Option::class, 'value' => ['zxx' => '2']],
					],
				]],
			],
		);

		$this->assertStringStartsWith('Seit 1874', (string) $this->meta('blocks')->description);
	}

	public function testACutDescriptionKeepsItsLastLetterWhole(): void
	{
		// The last byte of the Cyrillic letter is also one of the dash's.
		$word = str_repeat('б', 9) . 'р';
		$this->page('cut', ['de' => 'Text'], ['de' => [implode(' – ', array_fill(0, 20, $word))]], ['de' => '/text']);

		$description = (string) $this->meta('cut')->description;

		$this->assertTrue(mb_check_encoding($description, 'UTF-8'));
		$this->assertStringEndsWith("{$word}…", $description);
	}

	public function testAngleBracketsInTextsStay(): void
	{
		$text = 'Das Element <dialog> öffnet ein Fenster, und &lt; steht in HTML für das Zeichen <, auch im <b>Text</b>.';
		$this->page(
			'plain',
			['de' => 'HTML', 'en' => 'HTML'],
			['de' => [$text]],
			['de' => '/html'],
			['seoTitle' => ['en' => 'Use <dialog> & <b>'], 'seoDescription' => ['en' => 'Write &lt; for <']],
		);

		$this->assertSame($text, $this->meta('plain')->description);
		$this->assertSame('Use <dialog> & <b>', $this->meta('plain', 'en')->title);
		$this->assertSame('Write &lt; for <', $this->meta('plain', 'en')->description);
	}

	public function testFormattingInTextFieldsIsLeftOut(): void
	{
		$this->page(
			'markup',
			['de' => 'Land&shy;bier:<br><b>Mix</b>'],
			[],
			['de' => '/mix'],
			['lead' => [
				'de' => 'Wir haben viel vor.<br>Hier steht, <b class="x">was und wann</b>, für 2 <Personen> &amp; mehr.',
			]],
		);

		$this->assertSame("Land\u{AD}bier: Mix | Example", $this->meta('markup')->title);
		$this->assertSame(
			'Wir haben viel vor. Hier steht, was und wann, für 2 <Personen> & mehr.',
			$this->meta('markup')->description,
		);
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

	public function testAPreviewWhoseAssetIsGoneFallsBack(): void
	{
		$this->boot(['seo.image' => '/images/preview.jpg']);
		$this->page(
			'gone',
			['de' => 'Bild'],
			['de' => [self::LONG]],
			['de' => '/bild'],
			['seoImage' => [['uid' => 'nosuchasset']]],
		);

		$this->assertSame('https://example.de/images/preview.jpg', $this->meta('gone')->image);
	}

	public function testPreviewsStandBelowTheUrlPrefixOnThePagesDomain(): void
	{
		$this->boot(['seo.image' => '/images/preview.jpg', 'app.url_prefix' => '/site']);
		$this->db()->assets->create([
			'uid' => 'preview',
			'disk' => 'local',
			'key' => 'pr/preview/preview.jpg',
			'filename' => 'preview.jpg',
			'mime' => 'image/jpeg',
			'bytes' => 1,
			'width' => 1200,
			'height' => 630,
			'hash' => null,
			'meta' => '{}',
			'creator' => 1,
		])->run();
		$titles = ['de' => 'Bild', 'en' => 'Picture'];
		$this->page('configured', $titles, ['de' => [self::LONG]], ['de' => '/bild']);
		$this->page(
			'own',
			$titles,
			['de' => [self::LONG]],
			['de' => '/eigenes'],
			['seoImage' => [['uid' => 'preview']]],
		);

		$this->assertSame('https://example.de/site/images/preview.jpg', $this->meta('configured')->image);
		$this->assertSame('https://example.com/site/images/preview.jpg', $this->meta('configured', 'en')->image);
		$this->assertStringStartsWith('https://example.de/site/cache/', (string) $this->meta('own')->image);
	}

	public function testPreviewsDoNotTakeTheRequestsHost(): void
	{
		$this->boot(['seo.image' => '/images/preview.jpg']);
		$this->page('image', ['de' => 'Bild'], ['de' => [self::LONG]], ['de' => '/bild']);
		$_SERVER['HTTP_HOST'] = 'alias.example';
		$request = $this
			->psrRequest()
			->withAttribute('locales', $this->languages)
			->withAttribute('locale', $this->languages->get('de'));
		$context = new Context(
			$this->db(),
			new Request($request),
			$this->context->config,
			$this->context->container,
			$this->factory(),
		);
		$services = Services::withDefaults();
		$cms = new Cms($context, $services);

		$this->assertStringContainsString('alias.example', $context->origin());
		$this->assertSame('https://example.de/images/preview.jpg', $cms->seo($cms->node->working('image'))->image);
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
		$container->instance(Classes::class)->add('seo-page', SeoPage::class);
		$container->instance(Classes::class)->add('seo-data-page', SeoDataPage::class);
		$container->instance(Classes::class)->add('seo-hidden-page', SeoHiddenPage::class);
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
