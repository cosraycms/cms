<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Brick\Math\BigDecimal;
use Cosray\Assets\Asset;
use Cosray\Context;
use Cosray\Field\Decimal;
use Cosray\Node\FieldOwner;
use Cosray\Schema\TranslateMode;
use Cosray\Storage\Storage;
use Cosray\Tests\Fixtures\Block\TextBlock;
use Cosray\Tests\Fixtures\Field\TestCheckbox;
use Cosray\Tests\Fixtures\Field\TestCode;
use Cosray\Tests\Fixtures\Field\TestNumber;
use Cosray\Tests\Fixtures\Field\TestRichText;
use Cosray\Tests\Fixtures\Field\TestText;
use Cosray\Tests\TestCase;
use Cosray\Value\ValueContext;

/**
 * @internal
 *
 * @coversNothing
 */
final class PrimitiveValueTest extends TestCase
{
	private function createContext(string $locale = 'en'): Context
	{
		$psrRequest = $this->psrRequest();
		$locales = new \Cosray\Locales();
		$locales->add('en', title: 'English', domains: ['www.example.com']);
		$locales->add('de', title: 'Deutsch', domains: ['www.example.de'], fallback: 'en');

		$psrRequest = $psrRequest
			->withAttribute('locales', $locales)
			->withAttribute('locale', $locales->get($locale))
			->withAttribute('defaultLocale', $locales->getDefault());

		$request = new \Celema\Core\Request($psrRequest);

		return new Context(
			$this->db(),
			$request,
			$this->config(['app.url_prefix' => '/cms']),
			$this->container(),
			$this->factory(),
		);
	}

	private function createOwner(Context $context): FieldOwner
	{
		return new FieldOwner($context, 'test-node');
	}

	private function seedAsset(
		Context $context,
		string $uid,
		string $filename,
		array $meta = [],
		?string $mime = null,
	): void {
		$context->assets()->add(new Asset(
			uid: $uid,
			disk: 'local',
			key: Storage::key($uid, $filename),
			filename: $filename,
			mime: $mime,
			meta: $meta,
			assetsBase: '/cms/assets',
			cacheBase: '/cms/cache',
		));
	}

	public function testTextValueFallsBackToDefaultLocale(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new TestText('title', $owner, new ValueContext('title', [
			'value' => ['en' => 'Hello', 'de' => null],
		]));
		$field->translate();

		$value = $field->value();

		$this->assertSame('Hello', $value->raw());
		$this->assertSame('Hello', (string) $value);
		$this->assertTrue($value->isset());
	}

	public function testZeroIsPresentAsTextAndAsAChoice(): void
	{
		$owner = $this->createOwner($this->createContext());
		$text = new TestText('title', $owner, new ValueContext('title', ['value' => ['zxx' => '0']]));
		$radio = new \Cosray\Field\Radio('choice', $owner, new ValueContext('choice', ['value' => ['zxx' => '0']]));

		foreach ([$text->value(), $radio->value()] as $value) {
			$this->assertTrue($value->isset());
			$this->assertSame('0', $value->raw());
			$this->assertSame('0', $value->json());
		}
	}

	public function testTextValueReturnsEmptyWhenMissing(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new TestText('title', $owner, new ValueContext('title', [
			'value' => ['en' => null, 'de' => null],
		]));
		$field->translate();

		$value = $field->value();

		$this->assertSame('', $value->raw());
		$this->assertSame('', (string) $value);
		$this->assertFalse($value->isset());
	}

	public function testValueBaseExposesCustomAttributes(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new TestText('title', $owner, new ValueContext('title', [
			'value' => ['en' => 'Hello'],
			'meta' => [
				'class' => ['zxx' => 'hero'],
				'id' => ['zxx' => 'section'],
				'custom' => ['zxx' => 'custom-value'],
			],
		]));

		$value = $field->value();

		$this->assertSame('hero', $value->styleClass());
		$this->assertSame('section', $value->elementId());
		$this->assertSame('custom-value', $value->custom);

		$this->throws(
			\Cosray\Exception\NoSuchProperty::class,
			"The field 'title' doesn't have the property 'missing'",
		);
		$value->missing;
	}

	public function testRichTextValueUsesExcerptOnRenderedDocuments(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new TestRichText('body', $owner, new ValueContext('body', [
			'format' => 'cosray-richtext',
			'version' => 1,
			'value' => [
				'en' => [
					'type' => 'doc',
					'content' => [[
						'type' => 'paragraph',
						'content' => [
							['type' => 'text', 'text' => 'Hello '],
							['type' => 'text', 'text' => 'World', 'marks' => [['type' => 'bold']]],
							['type' => 'text', 'text' => ' and more'],
						],
					]],
				],
			],
		]));
		$field->translate();

		$value = $field->value();
		$this->assertSame('Hello World …', $value->excerpt(2)->html);
		$this->assertStringContainsString('<strong>World</strong>', (string) $value);
	}

	public function testRichTextExcerptSeparatesParagraphsAndLines(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$paragraph = static fn(array $content): array => ['type' => 'paragraph', 'content' => $content];
		$field = new TestRichText('body', $owner, new ValueContext('body', [
			'format' => 'cosray-richtext',
			'version' => 1,
			'value' => [
				'en' => [
					'type' => 'doc',
					'content' => [
						$paragraph([['type' => 'text', 'text' => 'Fish and burgers.']]),
						$paragraph([
							['type' => 'text', 'text' => 'Also:'],
							['type' => 'hardBreak'],
							['type' => 'text', 'text' => 'cake'],
						]),
					],
				],
			],
		]));
		$field->translate();

		$this->assertSame('Fish and burgers. Also: cake', $field->value()->excerpt()->html);
	}

	public function testCodeValueFallsBackToDefaultLocaleAndKeepsSyntax(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new TestCode('snippet', $owner, new ValueContext('snippet', [
			'value' => ['en' => '<?php echo 1;', 'de' => null],
			'meta' => ['syntax' => ['zxx' => 'php']],
		]));
		$field->translate();
		$field->syntaxes(['php', 'javascript']);

		$value = $field->value();

		$this->assertSame('<?php echo 1;', $value->raw());
		$this->assertSame('php', $value->syntax());
		$this->assertSame('&lt;?php echo 1;', (string) $value);
		$this->assertTrue($value->isset());
	}

	public function testCodeValueUsesConfiguredDefaultSyntax(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new TestCode('snippet', $owner, new ValueContext('snippet', [
			'value' => ['zxx' => 'const answer = 42;'],
		]));
		$field->syntaxes(['javascript', 'php']);

		$value = $field->value();

		$this->assertSame('const answer = 42;', $value->raw());
		$this->assertSame('javascript', $value->syntax());
	}

	public function testCodeStructureContainsSharedSyntaxAndLocaleValues(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new TestCode('snippet', $owner, new ValueContext('snippet', []));
		$field->translate();
		$field->syntaxes(['php', 'javascript']);

		$structure = $field->structure();

		$this->assertSame($field::class, $structure['type']);
		$this->assertSame('php', $structure['meta']['syntax'][\Cosray\Field\Field::NEUTRAL_LOCALE]);
		$this->assertIsArray($structure['value']);
		$this->assertArrayHasKey('en', $structure['value']);
		$this->assertArrayHasKey('de', $structure['value']);
	}

	public function testCodeShapeRejectsUnsupportedSyntax(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new TestCode('snippet', $owner, new ValueContext('snippet', []));
		$field->syntaxes(['php', 'javascript']);

		$shape = $field->shape();
		$valid = $shape->validate([
			'type' => $field::class,
			'meta' => ['syntax' => [\Cosray\Field\Field::NEUTRAL_LOCALE => 'php']],
			'value' => [\Cosray\Field\Field::NEUTRAL_LOCALE => '<?php echo 1;'],
		]);
		$invalid = $shape->validate([
			'type' => $field::class,
			'meta' => ['syntax' => [\Cosray\Field\Field::NEUTRAL_LOCALE => 'ruby']],
			'value' => [\Cosray\Field\Field::NEUTRAL_LOCALE => 'puts 1'],
		]);

		$this->assertTrue($valid->valid());
		$this->assertFalse($invalid->valid());
	}

	public function testNumberValueCastsNumeric(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new TestNumber('count', $owner, new ValueContext('count', [
			'value' => ['zxx' => '42'],
		]));

		$value = $field->value();
		$this->assertSame(42, $value->raw());
		$this->assertTrue($value->isset());
		$this->assertSame('42', (string) $value);
	}

	public function testNumberPreservesFractionsAndWholeNumbersThroughValidation(): void
	{
		$owner = $this->createOwner($this->createContext());
		$field = new TestNumber('amount', $owner, new ValueContext('amount', []));

		foreach ([-12.75, 0, 9_007_199_254_740_993] as $number) {
			$result = $field->shape()->validate(['type' => $field::class, 'value' => ['zxx' => (string) $number]]);
			$this->assertTrue($result->valid());
			$value = new TestNumber('amount', $owner, new ValueContext('amount', $result->values()))->value();

			$this->assertSame($number, $value->raw());
			$this->assertSame($number, $value->json());
			$this->assertSame((string) $number, (string) $value);
		}
	}

	public function testNumberValueIsNullWhenInvalid(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new TestNumber('count', $owner, new ValueContext('count', [
			'value' => ['zxx' => 'not-a-number'],
		]));

		$value = $field->value();
		$this->assertNull($value->raw());
		$this->assertFalse($value->isset());
		$this->assertSame('', (string) $value);
	}

	public function testDecimalArithmeticAndOutputPreservePrecisionAndScale(): void
	{
		$owner = $this->createOwner($this->createContext());
		$field = new Decimal('price', $owner, new ValueContext('price', []));
		$price = '9007199254740993.0100';

		foreach ([$price, BigDecimal::of($price)] as $input) {
			$data = $field->shape()->parse($field->structure($input));
			$this->assertSame($price, $data['value']['zxx']);
			$value = new Decimal('price', $owner, new ValueContext('price', $data))->value();
			$this->assertInstanceOf(BigDecimal::class, $value->raw());
			$this->assertSame('27021597764222979.0300', $value->raw()->multipliedBy(3)->toString());
			$this->assertSame($price, (string) $value);
			$this->assertSame($price, $value->json());
			$this->assertSame('9,007,199,254,740,993.0100', $value->localize(2, 'en'));
			$this->assertSame('$9,007,199,254,740,993.0100', $value->currency('USD', 2, 'en_US'));
		}
	}

	public function testDecimalRejectsLossyAndMalformedInputAndComparesBoundsExactly(): void
	{
		$owner = $this->createOwner($this->createContext());
		$field = new Decimal('amount', $owner, new ValueContext('amount', []));
		$shape = $field->shape();

		foreach ([1.25, INF, true, ' ', '1/8', '1e1000000000', 'NaN', 'n/a'] as $input) {
			$this->assertTrue($shape->validate($field->structure($input))->has(['value', 'zxx']));
		}

		$this->assertSame('0', $shape->parse($field->structure(0))['value']['zxx']);
		$this->assertNull($shape->parse($field->structure(''))['value']['zxx']);
		$field->required();
		$this->assertFalse($field->shape()->validate($field->structure(''))->valid());

		$field->addValidators('min:0.100000000000000001', 'max:0.100000000000000003');
		$bounded = $field->shape();
		$this->assertFalse($bounded->validate($field->structure('0.100000000000000000'))->valid());
		$this->assertTrue($bounded->validate($field->structure('0.100000000000000001'))->valid());
		$this->assertTrue($bounded->validate($field->structure('0.100000000000000003'))->valid());
		$this->assertFalse($bounded->validate($field->structure('0.100000000000000004'))->valid());
	}

	public function testDecimalFormattingKeepsSignsGroupsAndFractionalDigits(): void
	{
		$owner = $this->createOwner($this->createContext());
		$price = static fn(string $amount) => new Decimal('price', $owner, new ValueContext('price', [
			'value' => ['zxx' => $amount],
		]))->value();

		$large = $price('-123456789012345678901.00000000000000001');
		$this->assertSame('-123.456.789.012.345.678.901,00000000000000001', $large->localize(2, 'de'));
		$this->assertSame('-0,005', $price('-0.005')->localize(2, 'de'));
		$this->assertSame('12,34,567.80', $price('1234567.8')->localize(2, 'en_IN'));
		$this->assertSame('١٢٫٥٠', $price('12.5')->localize(2, 'ar_EG@numbers=arab'));
		$this->assertSame('12.50', $price('12.5')->localize(2, 'en'));
		$this->assertStringContainsString('12.000', $price('12')->currency('KWD', null, 'en'));
		$this->assertSame('0.000000000000000000001200', (string) $price('1.200e-21'));
	}

	public function testDecimalFormatsZeroButNotAnEmptyPrice(): void
	{
		$owner = $this->createOwner($this->createContext());
		$price = static fn(?string $value) => new Decimal(
			'price',
			$owner,
			new ValueContext('price', ['value' => ['zxx' => $value]]),
		)->value();

		$zero = $price('0.00');
		$this->assertTrue($zero->isset());
		$this->assertSame('0.00', $zero->json());
		$this->assertSame('0.00', $zero->localize(2, 'en'));
		$this->assertStringContainsString('0.00', $zero->currency('USD', 2, 'en'));

		$empty = $price(null);
		$this->assertFalse($empty->isset());
		$this->assertNull($empty->raw());
		$this->assertNull($empty->json());
		$this->assertSame('', (string) $empty);
		$this->assertSame('', $empty->localize(2, 'en'));
		$this->assertSame('', $empty->currency('USD', 2, 'en'));
	}

	public function testDecimalValueWithoutDigitsKeepsTheLocaleDefault(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$value = new Decimal('price', $owner, new ValueContext('price', ['value' => ['zxx' => '12.5']]))->value();

		$this->assertSame('12.5', $value->localize(null, 'en'));
		$this->assertStringContainsString('12.50', $value->currency('USD', null, 'en'));
	}

	public function testCheckboxValueDefaultsFalse(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new TestCheckbox('flag', $owner, new ValueContext('flag', [
			'value' => null,
		]));

		$value = $field->value();
		$this->assertFalse($value->raw());
		$this->assertSame('', (string) $value);
		$this->assertTrue($value->isset());
	}

	public function testFilesValueIteratesAndCounts(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$valueContext = new ValueContext('attachments', [
			'value' => [
				'zxx' => [
					['uid' => 'qonepdf123456'],
					['uid' => 'qtwopdf123456'],
				],
			],
		]);
		$field = new \Cosray\Field\File('attachments', $owner, $valueContext);
		$value = $field->value();

		$this->assertInstanceOf(\Cosray\Value\Files::class, $value);
		$this->assertSame(2, $value->count());
		$this->assertTrue($value->isset());
		$this->assertSame('Files: count(2)', (string) $value);
		$this->assertInstanceOf(\Cosray\Value\File::class, $value->first());

		$files = [];
		foreach ($value as $file) {
			$files[] = $file;
		}

		$this->assertCount(2, $files);
	}

	public function testFileValueRawAndIssetDescribeItsOwnItem(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Image('gallery', $owner, new ValueContext('gallery', [
			'value' => [
				'zxx' => [
					['uid' => 'oneimg1234567'],
					['uid' => 'twoimg1234567'],
				],
			],
		]));
		$value = $field->value();

		$this->assertSame(['uid' => 'twoimg1234567'], $value->get(1)->raw());
		$this->assertSame(
			['oneimg1234567', 'twoimg1234567'],
			array_map(static fn($image) => $image->raw()['uid'], iterator_to_array($value)),
		);
		$this->assertTrue($value->get(1)->isset());
		$this->assertNull($value->get(2)->raw());
		$this->assertFalse($value->get(2)->isset());
	}

	public function testTranslatedFileFallsBackToDefaultLocale(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\File('attachment', $owner, new ValueContext('attachment', [
			'value' => [
				'en' => [
					['uid' => 'qmanualpdf123', 'meta' => ['title' => ['zxx' => 'Manual']]],
				],
				'de' => [
					['uid' => null, 'meta' => ['title' => ['zxx' => null]]],
				],
			],
		]));
		$field->limit(1);
		$field->translate(TranslateMode::Asymmetric);

		$value = $field->value();

		$this->assertTrue($value->isset());
		$this->assertSame('Manual', $value->title());
	}

	public function testTranslatedFileIsEmptyWhenMissing(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\File('attachment', $owner, new ValueContext('attachment', [
			'value' => [
				'en' => [
					['uid' => null, 'meta' => ['title' => ['zxx' => null]]],
				],
				'de' => [
					['uid' => null, 'meta' => ['title' => ['zxx' => null]]],
				],
			],
		]));
		$field->limit(1);
		$field->translate(TranslateMode::Asymmetric);

		$value = $field->value();

		$this->assertFalse($value->isset());
		$this->assertSame('', $value->title());
	}

	public function testTranslatedFilesReturnsTranslatedFileInstances(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\File('attachments', $owner, new ValueContext('attachments', [
			'value' => [
				'en' => [
					['uid' => 'qspecpdf12345', 'meta' => ['title' => ['zxx' => 'Spec']]],
				],
				'de' => [
					['uid' => null, 'meta' => ['title' => ['zxx' => null]]],
				],
			],
		]));
		$field->translate(TranslateMode::Asymmetric);

		$value = $field->value();

		$this->assertInstanceOf(\Cosray\Value\TranslatedFiles::class, $value);
		$this->assertInstanceOf(\Cosray\Value\TranslatedFile::class, $value->current());
		$this->assertSame('Spec', $value->current()->title());
	}

	public function testImageValueBuildsMediaPaths(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'heroimg123456', 'hero.jpg');
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'value' => [
				'zxx' => [
					['uid' => 'heroimg123456', 'meta' => ['alt' => ['en' => 'Hero']]],
				],
			],
		]));
		$field->limit(1);

		$value = $field->value();
		$this->assertInstanceOf(\Cosray\Value\Image::class, $value);

		$this->assertStringContainsString(
			'/cms/assets/he/heroimg123456/hero.jpg',
			$value->publicPath(),
		);
		$this->assertStringContainsString('http://www.example.com', $value->url());
		$this->assertSame('Hero', $value->alt());
	}

	public function testFileUrlsOutsideARequestStartWithTheAppUrl(): void
	{
		$locales = new \Cosray\Locales();
		$locales->add('en', title: 'English');
		$config = $this->config(['app.url' => 'https://example.org', 'app.url_prefix' => '/cms']);
		$context = Context::console($this->db(), $config, $this->container(), $this->factory(), $locales);
		$this->seedAsset($context, 'heroimg123456', 'hero.jpg');
		$field = new \Cosray\Field\Image('hero', $this->createOwner($context), new ValueContext('hero', [
			'value' => ['zxx' => [['uid' => 'heroimg123456']]],
		]));
		$field->limit(1);

		$this->assertSame('https://example.org/cms/assets/he/heroimg123456/hero.jpg', $field->value()->url());
	}

	public function testImageTagUsesMediaUrlAndAlt(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'heroimg123456', 'hero.jpg');
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'value' => [
				'zxx' => [
					[
						'uid' => 'heroimg123456',
						'meta' => ['alt' => ['en' => 'Hero'], 'title' => ['en' => 'Hero Title']],
					],
				],
			],
		]));
		$field->limit(1);

		$value = $field->value();
		$this->assertInstanceOf(\Cosray\Value\Image::class, $value);
		$tag = $value->img('hero-image')->html;

		$this->assertStringContainsString('class="hero-image"', $tag);
		$this->assertStringContainsString(
			'src="/cms/assets/he/heroimg123456/hero.jpg"',
			$tag,
		);
		$this->assertStringContainsString('alt="Hero"', $tag);
	}

	public function testImageValueSizeUsesConfiguredRendition(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'heroimg123456', 'hero.jpg', mime: 'image/jpeg');
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'value' => ['zxx' => [['uid' => 'heroimg123456']]],
		]));
		$field->limit(1);

		$value = $field->value();
		$this->assertInstanceOf(\Cosray\Value\Image::class, $value);

		$this->assertSame(
			'/cms/cache/he/heroimg123456/hero-thumb.jpg',
			self::withoutFingerprints($value->size('thumb')->publicPath()),
		);
		// The unsized value keeps pointing at the original.
		$this->assertSame('/cms/assets/he/heroimg123456/hero.jpg', $value->publicPath());
	}

	public function testImageValueSizeKeepsOriginalForUnresizableMime(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'herosvg123456', 'logo.svg', mime: 'image/svg+xml');
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'value' => ['zxx' => [['uid' => 'herosvg123456']]],
		]));
		$field->limit(1);

		$this->assertSame(
			'/cms/assets/he/herosvg123456/logo.svg',
			$field->value()->size('thumb')->publicPath(),
		);
	}

	public function testImageValueSizeRejectsUnknownName(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'heroimg123456', 'hero.jpg', mime: 'image/jpeg');
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'value' => ['zxx' => [['uid' => 'heroimg123456']]],
		]));
		$field->limit(1);

		$this->expectException(\Cosray\Exception\RuntimeException::class);
		$this->expectExceptionMessage("Unknown media size 'nope'");

		$field->value()->size('nope');
	}

	public function testTranslatedImageFallsBackToDefaultLocale(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'heroimg123456', 'hero.jpg');
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'value' => [
				'en' => [
					['uid' => 'heroimg123456', 'meta' => ['alt' => ['zxx' => 'Hero']]],
				],
				'de' => [
					['uid' => null, 'meta' => ['alt' => ['zxx' => null]]],
				],
			],
		]));
		$field->limit(1);
		$field->translate(TranslateMode::Asymmetric);

		$value = $field->value();
		$this->assertInstanceOf(\Cosray\Value\TranslatedImage::class, $value);

		$this->assertTrue($value->isset());
		$this->assertSame('Hero', $value->alt());
		$this->assertStringContainsString(
			'/cms/assets/he/heroimg123456/hero.jpg',
			$value->publicPath(),
		);
	}

	public function testFileValueTitleFallsBackToDefaultLocale(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'qmanualpdf123', 'manual.pdf');
		$field = new \Cosray\Field\File('document', $owner, new ValueContext('document', [
			'value' => [
				'zxx' => [
					[
						'uid' => 'qmanualpdf123',
						'meta' => ['title' => [
							'en' => 'Manual',
							'de' => null,
						]],
					],
				],
			],
		]));
		$field->limit(1);
		$field->translate();

		$value = $field->value();

		$this->assertSame('manual.pdf', $value->filename());
		$this->assertSame('Manual', $value->title());
	}

	public function testImageValueUsesTranslatedAltAndTitle(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'value' => [
				'zxx' => [
					[
						'uid' => 'heroimg123456',
						'meta' => [
							'alt' => [
								'en' => 'Hero',
								'de' => null,
							],
							'title' => [
								'en' => 'Hero Image',
								'de' => null,
							],
						],
					],
				],
			],
		]));
		$field->limit(1);
		$field->translate();

		$value = $field->value();

		$this->assertSame('Hero', $value->alt());
		$this->assertSame('Hero Image', $value->title());
	}

	public function testMetaFallsBackToCatalogDefaults(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'heroimg123456', 'hero.jpg', meta: [
			'alt' => ['en' => 'Catalog Alt'],
			'title' => ['en' => 'Catalog Title'],
		]);
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'type' => \Cosray\Field\Image::class,
			'value' => [
				\Cosray\Field\Field::NEUTRAL_LOCALE => [
					// The upload UI creates empty locale maps; empty per-use
					// meta must not shadow the catalog default.
					['uid' => 'heroimg123456', 'meta' => ['alt' => ['en' => '']]],
				],
			],
		]));
		$field->limit(1);

		$value = $field->value();

		$this->assertSame('Catalog Alt', $value->alt());
		$this->assertSame('Catalog Title', $value->title());
	}

	public function testNonEmptyMetaOverridesCatalogDefaults(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$this->seedAsset($context, 'heroimg123456', 'hero.jpg', meta: [
			'alt' => ['en' => 'Catalog Alt'],
		]);
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'type' => \Cosray\Field\Image::class,
			'value' => [
				\Cosray\Field\Field::NEUTRAL_LOCALE => [
					['uid' => 'heroimg123456', 'meta' => ['alt' => ['en' => 'Node Alt']]],
				],
			],
		]));
		$field->limit(1);

		$value = $field->value();

		$this->assertSame('Node Alt', $value->alt());
	}

	public function testTranslatedImageFallsBackToDefaultLocaleWithTitle(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', [
			'value' => [
				'en' => [
					[
						'uid' => 'heroimg123456',
						'meta' => ['alt' => ['zxx' => 'Hero'], 'title' => ['zxx' => 'Hero Image'], 'link' => '/hero'],
					],
				],
				'de' => [
					['uid' => null, 'meta' => ['alt' => ['zxx' => null], 'title' => ['zxx' => null], 'link' => null]],
				],
			],
		]));
		$field->limit(1);
		$field->translate(TranslateMode::Asymmetric);

		$value = $field->value();

		$this->assertSame('Hero', $value->alt());
		$this->assertSame('Hero Image', $value->title());
	}

	/** @param array<string, mixed> $meta */
	private function videoValue(Context $context, array $meta = []): \Cosray\Value\Video
	{
		$this->seedAsset($context, 'videoasset001', 'clip.mp4', mime: 'video/mp4');
		$field = new \Cosray\Field\Video('clip', $this->createOwner($context), new ValueContext('clip', [
			'value' => ['zxx' => [['uid' => 'videoasset001', 'meta' => $meta]]],
		]));
		$field->limit(1);
		$value = $field->value();
		$this->assertInstanceOf(\Cosray\Value\Video::class, $value);

		return $value;
	}

	public function testAVideoPrintsItsPlayer(): void
	{
		$value = $this->videoValue($this->createContext());

		$this->assertSame(
			'<video controls preload="metadata"><source src="/cms/assets/vi/videoasset001/clip.mp4" type="video/mp4"></video>',
			(string) $value,
		);
		$this->assertSame((string) $value, (string) $value->video());
	}

	public function testAVideoTakesAClassAndAttributes(): void
	{
		$html = (string) $this->videoValue($this->createContext())->video(
			'clip',
			controls: false,
			autoplay: true,
			preload: null,
			title: 'A "quoted" title',
		);

		$this->assertStringStartsWith('<video class="clip" autoplay title="A &quot;quoted&quot; title"><source', $html);
	}

	public function testAVideoShowsItsPoster(): void
	{
		$context = $this->createContext();
		$this->seedAsset($context, 'posterimage01', 'still.jpg', mime: 'image/jpeg');
		$value = $this->videoValue($context, ['poster' => 'posterimage01']);

		$this->assertStringContainsString('/cms/cache/po/posterimage01/still-preview~', $value->poster());
		$this->assertStringContainsString(' poster="/cms/cache/po/posterimage01/still-preview~', (string) $value);
		$this->assertSame('http://www.example.com' . $value->poster(), $value->json()['poster']);
	}

	public function testAPosterThatIsGoneLeavesThePlayer(): void
	{
		$value = $this->videoValue($this->createContext(), ['poster' => 'nosuchasset00']);

		$this->assertSame('', $value->poster());
		$this->assertStringNotContainsString('poster=', (string) $value);
		$this->assertNull($value->json()['poster']);
	}

	public function testAVideoWhoseFileIsGonePrintsNothing(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\Video('clip', $this->createOwner($context), new ValueContext('clip', [
			'value' => ['zxx' => [['uid' => 'nosuchasset00']]],
		]));
		$field->limit(1);

		$this->assertSame('', (string) $field->value());
	}

	public function testTranslatedImagesReturnsTranslatedImageItems(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Image('gallery', $owner, new ValueContext('gallery', [
			'value' => [
				'en' => [
					['uid' => 'heroimg123456', 'meta' => ['alt' => ['zxx' => 'Hero']]],
				],
				'de' => [
					['uid' => null, 'meta' => ['alt' => ['zxx' => null]]],
				],
			],
		]));
		$field->translate(TranslateMode::Asymmetric);

		$value = $field->value();

		$this->assertInstanceOf(\Cosray\Value\TranslatedImages::class, $value);
		$this->assertInstanceOf(\Cosray\Value\TranslatedImage::class, $value->current());
		$this->assertSame('Hero', $value->current()->alt());
	}

	public function testImagesValueIteratesOverImages(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Image('gallery', $owner, new ValueContext('gallery', [
			'value' => [
				'zxx' => [
					['uid' => 'oneimg1234567', 'meta' => ['alt' => ['en' => 'One']]],
					['uid' => 'twoimg1234567', 'meta' => ['alt' => ['en' => 'Two']]],
				],
			],
		]));

		$value = $field->value();
		$this->assertInstanceOf(\Cosray\Value\Images::class, $value);

		$this->assertSame(2, $value->count());
		$this->assertInstanceOf(\Cosray\Value\Image::class, $value->first());
		$this->assertInstanceOf(\Cosray\Value\Image::class, $value->current());
		$this->assertInstanceOf(\Cosray\Value\Image::class, $value->get(1));
		$this->assertSame('One', $value->first()->alt());
		$this->assertSame('Two', $value->get(1)->alt());
	}

	public function testFileShapeRejectsMoreItemsThanLimitMax(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\File('downloads', $owner, new ValueContext('downloads', []));
		$field->limit(2);

		$shape = $field->shape();

		$valid = $shape->validate([
			'type' => $field::class,
			'value' => [
				\Cosray\Field\Field::NEUTRAL_LOCALE => [
					['uid' => 'qdocafile1234'],
					['uid' => 'qdocbfile1234'],
				],
			],
		]);
		$invalid = $shape->validate([
			'type' => $field::class,
			'value' => [
				\Cosray\Field\Field::NEUTRAL_LOCALE => [
					['uid' => 'qdocafile1234'],
					['uid' => 'qdocbfile1234'],
					['uid' => 'qdoccfile1234'],
				],
			],
		]);

		$this->assertTrue($valid->valid());
		$this->assertFalse($invalid->valid());
	}

	public function testFileShapeRejectsFewerItemsThanLimitMin(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\File('downloads', $owner, new ValueContext('downloads', []));
		$field->limit(3, 2);

		$shape = $field->shape();

		$valid = $shape->validate([
			'type' => $field::class,
			'value' => [
				\Cosray\Field\Field::NEUTRAL_LOCALE => [
					['uid' => 'qdocafile1234'],
					['uid' => 'qdocbfile1234'],
				],
			],
		]);
		$invalid = $shape->validate([
			'type' => $field::class,
			'value' => [
				\Cosray\Field\Field::NEUTRAL_LOCALE => [
					['uid' => 'qdocafile1234'],
				],
			],
		]);

		$this->assertTrue($valid->valid());
		$this->assertFalse($invalid->valid());
	}

	public function testTranslatedFileShapeAppliesLimitPerLocale(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\File('downloads', $owner, new ValueContext('downloads', []));
		$field->translate(TranslateMode::Asymmetric);
		$field->limit(1);

		$shape = $field->shape();

		$valid = $shape->validate([
			'type' => $field::class,
			'value' => [
				'en' => [
					['uid' => 'qdocafile1234'],
				],
				'de' => [
					['uid' => 'qdocbfile1234'],
				],
			],
		]);
		$invalid = $shape->validate([
			'type' => $field::class,
			'value' => [
				'en' => [
					['uid' => 'qdocafile1234'],
					['uid' => 'qdocbfile1234'],
				],
				'de' => [
					['uid' => 'qdoccfile1234'],
				],
			],
		]);

		$this->assertTrue($valid->valid());
		$this->assertFalse($invalid->valid());
	}

	public function testRequiredAsymmetricImageRequiresDefaultLocaleOnly(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Image('hero', $owner, new ValueContext('hero', []));
		$field->required();
		$field->translate(TranslateMode::Asymmetric);

		$shape = $field->shape();

		$valid = $shape->validate([
			'type' => $field::class,
			'value' => [
				'en' => [
					['uid' => 'heroimg123456'],
				],
			],
		]);
		$invalid = $shape->validate([
			'type' => $field::class,
			'value' => [
				'de' => [
					['uid' => 'heldimg123456'],
				],
			],
		]);

		$this->assertTrue($valid->valid());
		$this->assertFalse($invalid->valid());
	}

	public function testRequiredAsymmetricBlocksRequiresDefaultLocaleOnly(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Blocks('content', $owner, new ValueContext('content', []));
		$field->init(self::blockServices());
		$field->required();
		$field->translate(TranslateMode::Asymmetric);

		$shape = $field->shape();
		$block = [
			'uid' => 'block1',
			'type' => TextBlock::class,
			'layout' => ['colspan' => 1, 'rowspan' => 1, 'col' => 1, 'row' => 1],
			'fields' => [
				'text' => [
					'type' => \Cosray\Field\Textarea::class,
					'value' => [\Cosray\Field\Field::NEUTRAL_LOCALE => 'Hello'],
				],
			],
		];

		$valid = $shape->validate([
			'type' => $field::class,
			'value' => [
				'en' => [$block],
			],
		]);
		$invalid = $shape->validate([
			'type' => $field::class,
			'value' => [
				'de' => [$block],
			],
		]);

		$this->assertTrue($valid->valid());
		$this->assertFalse($invalid->valid());
	}

	public function testOptionValueUsesProvidedValue(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Option('status', $owner, new ValueContext('status', [
			'value' => ['zxx' => 'draft'],
		]));

		$value = $field->value();
		$this->assertSame('draft', $value->raw());
		$this->assertSame('draft', $value->json());
		$this->assertTrue($value->isset());
	}

	public function testOptionShapeAcceptsOnlyDeclaredOptions(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Option('slot', $owner, new ValueContext('slot', []));
		$field->options([
			['label' => 'Morning', 'value' => '10:30'],
			['label' => 'Split', 'value' => 'a,b'],
			['label' => 'Quoted', 'value' => "'it's'"],
			['label' => 'Path', 'value' => 'back\\slash'],
		]);
		$shape = $field->shape();
		$validate = static fn(?string $value): bool => $shape
			->validate([
				'type' => $field::class,
				'value' => [\Cosray\Field\Field::NEUTRAL_LOCALE => $value],
			])
			->valid();

		$this->assertTrue($validate('10:30'));
		$this->assertTrue($validate('a,b'));
		$this->assertTrue($validate("'it's'"));
		$this->assertTrue($validate('back\\slash'));
		$this->assertTrue($validate(null));
		$this->assertFalse($validate('10'));
		$this->assertFalse($validate('a'));
		$this->assertFalse($validate('Morning'));
	}

	public function testOptionShapeAcceptsKeyedOptionValues(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\Option('size', $this->createOwner($context), new ValueContext('size', []));
		$field->options(['small' => 'Small', 'large' => 'Large']);
		$shape = $field->shape();
		$validate = static fn(string $value): bool => $shape
			->validate(['type' => $field::class, 'value' => [\Cosray\Field\Field::NEUTRAL_LOCALE => $value]])
			->valid();

		$this->assertTrue($validate('small'));
		$this->assertFalse($validate('Small'));
	}

	public function testOptionShapeChecksPlainOptionsAndRequired(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Option('size', $owner, new ValueContext('size', []));
		$field->options(['small', 'large']);
		$field->required();
		$shape = $field->shape();
		$validate = static fn(?string $value): bool => $shape
			->validate([
				'type' => $field::class,
				'value' => [\Cosray\Field\Field::NEUTRAL_LOCALE => $value],
			])
			->valid();

		$this->assertTrue($validate('large'));
		$this->assertFalse($validate('medium'));
		$this->assertFalse($validate(''));
	}

	public function testOptionShapeWithoutOptionsAcceptsAnyString(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Option('status', $owner, new ValueContext('status', []));

		$result = $field
			->shape()
			->validate([
				'type' => $field::class,
				'value' => [\Cosray\Field\Field::NEUTRAL_LOCALE => 'anything'],
			]);

		$this->assertTrue($result->valid());
	}

	public function testRadioValueUsesStringValue(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Radio('choice', $owner, new ValueContext('choice', [
			'value' => ['zxx' => 'yes'],
		]));

		$value = $field->value();
		$this->assertSame('yes', $value->raw());
		$this->assertSame('yes', $value->json());
		$this->assertTrue($value->isset());
	}

	public function testStrValueEscapesHtml(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Radio('choice', $owner, new ValueContext('choice', [
			'value' => ['zxx' => '<strong>Yes</strong>'],
		]));

		$value = $field->value();

		$this->assertSame('<strong>Yes</strong>', $value->raw());
		$this->assertSame('<strong>Yes</strong>', $value->json());
		$this->assertSame('&lt;strong&gt;Yes&lt;/strong&gt;', (string) $value);
		$this->assertTrue($value->isset());
	}

	public function testStrValueIsEmptyWhenMissing(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Radio('choice', $owner, new ValueContext('choice', [
			'value' => ['zxx' => ''],
		]));

		$value = $field->value();

		$this->assertSame('', $value->raw());
		$this->assertNull($value->json());
		$this->assertSame('', (string) $value);
		$this->assertFalse($value->isset());
	}

	public function testDateTimeValueKeepsUtcStorageSeparateFromDisplayTimezone(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\DateTime('timestamp', $owner, new ValueContext('timestamp', [
			'value' => ['zxx' => '2025-01-31T13:45:10Z'],
			'meta' => ['timezone' => ['zxx' => 'Europe/Berlin']],
		]));

		$value = $field->value();
		$this->assertSame('2025-01-31 14:45:10', $value->format('Y-m-d H:i:s'));
		$this->assertSame('2025-01-31T13:45:10Z', (string) $value);
		$this->assertSame('2025-01-31T13:45:10Z', $value->json());
		$this->assertTrue($value->isset());
	}

	public function testDateTimeShapeNormalizesOffsetsAndRejectsLocalValues(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\DateTime(
			'timestamp',
			$this->createOwner($context),
			new ValueContext('timestamp', []),
		);
		$shape = $field->shape();
		$valid = $shape->validate([
			'type' => \Cosray\Field\DateTime::class,
			'value' => ['zxx' => '2025-01-31T14:45:10+01:00'],
			'meta' => ['timezone' => ['zxx' => 'Europe/Berlin']],
		]);

		$this->assertTrue($valid->valid());
		$this->assertSame('2025-01-31T13:45:10Z', $valid->values()['value']['zxx']);
		$this->assertFalse(
			$shape->validate([
				'type' => \Cosray\Field\DateTime::class,
				'value' => ['zxx' => '2025-01-31T14:45'],
			])->valid(),
		);
	}

	public function testDateValueFormatsToExpectedString(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Date('date', $owner, new ValueContext('date', [
			'value' => ['zxx' => '2025-01-31'],
		]));

		$value = $field->value();
		$this->assertSame('2025-01-31', $value->format(\Cosray\Value\Date::FORMAT));
		$this->assertSame('2025-01-31', (string) $value);
		$this->assertTrue($value->isset());
	}

	public function testTimeValueFormatsToExpectedString(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Time('time', $owner, new ValueContext('time', [
			'value' => ['zxx' => '13:45'],
		]));

		$value = $field->value();
		$this->assertSame('13:45', $value->format(\Cosray\Value\Time::FORMAT));
		$this->assertSame('13:45', (string) $value);
		$this->assertTrue($value->isset());
	}

	public function testColorValueReadsOnlyNormalizedHex(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$value = static fn(mixed $stored): \Cosray\Value\Color => new \Cosray\Field\Color(
			'color',
			$owner,
			new ValueContext('color', ['type' => \Cosray\Field\Color::class, 'value' => ['zxx' => $stored]]),
		)->value();

		$this->assertSame('#e54231', (string) $value('#E54231'));
		$this->assertSame('#e54231', $value('#E54231')->json());
		$this->assertSame('#aabbcc', $value('abc')->raw());
		$this->assertTrue($value('#e54231')->isset());

		// Anything else never reaches a style attribute.
		$this->assertSame('', (string) $value('red; background: url(x)'));
		$this->assertFalse($value('red; background: url(x)')->isset());
		$this->assertNull($value(null)->json());
	}

	public function testColorValueNamesPaletteColors(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$value = static function (mixed $stored) use ($owner): \Cosray\Value\Color {
			$field = new \Cosray\Field\Color(
				'color',
				$owner,
				new ValueContext('color', ['type' => \Cosray\Field\Color::class, 'value' => ['zxx' => $stored]]),
			);
			$field->options(['#e30613', ['value' => '#1d1d1b', 'label' => 'Anthracite']]);

			return $field->value();
		};

		$this->assertSame('Anthracite', $value('#1D1D1B')->label());
		$this->assertSame('', $value('#e30613')->label());
		$this->assertSame('', $value('#123456')->label());
		$this->assertSame('', $value(null)->label());
	}

	public function testColorShapeNormalizesHexAndRejectsOtherValues(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\Color('color', $this->createOwner($context), new ValueContext('color', []));
		$shape = $field->shape();
		$stored = static fn(mixed $color): mixed => $shape->validate([
			'type' => \Cosray\Field\Color::class,
			'value' => ['zxx' => $color],
		])->values()['value']['zxx'];

		$this->assertSame(['zxx' => '#e54231'], $field->structure('#e54231')['value']);
		$this->assertSame('#ffffff', $stored('#FFF'));
		$this->assertSame('#e54231', $stored(' e54231 '));
		$this->assertSame('', $stored(''));
		$this->assertNull($stored(null));

		foreach (['red', '#e5423', '#e54231ff', 'rgb(229 66 49)'] as $invalid) {
			$this->assertTrue(
				$shape->validate(['type' => \Cosray\Field\Color::class, 'value' => ['zxx' => $invalid]])->has([
					'value',
					'zxx',
				]),
				$invalid,
			);
		}

		$field->required();
		$this->assertFalse(
			$field
				->shape()
				->validate(['type' => \Cosray\Field\Color::class, 'value' => ['zxx' => '']])
				->valid(),
		);
	}

	public function testColorPaletteLeavesFreeInputValid(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\Color('color', $this->createOwner($context), new ValueContext('color', []));
		$field->options(['#e30613' => 'Brand red']);

		$this->assertTrue(
			$field
				->shape()
				->validate(['type' => \Cosray\Field\Color::class, 'value' => ['zxx' => '#123456']])
				->valid(),
		);
	}

	public function testYoutubeStructureAndMetaControlCarryTheAspectRatio(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\Youtube('video', $this->createOwner($context), new ValueContext('video', []));
		$structure = $field->structure('dQw4w9WgXcQ');
		$meta = $field->metaControl()?->array();

		$this->assertSame(['zxx' => 'dQw4w9WgXcQ'], $structure['value']);
		$this->assertSame(['zxx' => 16], $structure['meta']['aspectRatioX']);
		$this->assertSame(['zxx' => 9], $structure['meta']['aspectRatioY']);
		$this->assertSame('group', $meta['name']);
		$this->assertSame(['aspectRatioX', 'aspectRatioY'], array_column($meta['props']['fields'], 'key'));
		$this->assertSame('number', $meta['props']['fields'][0]['control']['name']);
	}

	public function testYoutubeShapeValidatesTheId(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\Youtube('video', $this->createOwner($context), new ValueContext('video', []));
		$shape = $field->shape();

		$this->assertTrue($shape->validate(['type' => $field::class, 'value' => ['zxx' => 'dQw4w9-WgX_c']])->valid());
		$this->assertTrue($shape->validate(['type' => $field::class, 'value' => ['zxx' => 'abc" onload="x']])->has([
			'value',
			'zxx',
		]));
		$this->assertTrue($shape->validate(['type' => $field::class, 'value' => ['zxx' => 'https://youtu.be/x']])->has([
			'value',
			'zxx',
		]));

		$field->translate();
		$field->required();
		$translated = $field->shape();

		$this->assertTrue(
			$translated->validate(['type' => $field::class, 'value' => ['en' => 'dQw4w9WgXcQ', 'de' => null]])->valid(),
		);
		$this->assertTrue($translated->validate([
			'type' => $field::class,
			'value' => ['en' => 'ok', 'de' => 'bad id!'],
		])->has(['value', 'de']));
		$this->assertTrue($translated->validate(['type' => $field::class, 'value' => ['de' => 'ok']])->has([
			'value',
			'en',
		]));
	}

	public function testIframeStructureCarriesTheFrameSize(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\Iframe('embed', $this->createOwner($context), new ValueContext('embed', []));
		$structure = $field->structure('<iframe></iframe>');

		$this->assertSame(['zxx' => '<iframe></iframe>'], $structure['value']);
		$this->assertSame(['zxx' => '100%'], $structure['meta']['iframeWidth']);
		$this->assertSame(['zxx' => '75%'], $structure['meta']['iframeHeight']);
	}

	public function testIframeValueFallsBackToDefaultLocale(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Iframe('embed', $owner, new ValueContext('embed', []));
		$field->translate();

		$value = new \Cosray\Value\Iframe($owner, $field, new ValueContext('embed', [
			'value' => ['en' => '<iframe></iframe>', 'de' => null],
		]));

		$this->assertSame('<iframe></iframe>', $value->raw());
		// Iframe values are trusted embed code and render raw.
		$this->assertSame('<iframe></iframe>', (string) $value);
		$this->assertTrue($value->isset());
	}

	public function testIframeValueIsEmptyWhenMissing(): void
	{
		$context = $this->createContext('de');
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Iframe('embed', $owner, new ValueContext('embed', []));
		$field->translate();

		$value = new \Cosray\Value\Iframe($owner, $field, new ValueContext('embed', [
			'value' => ['en' => null, 'de' => null],
		]));

		$this->assertSame('', $value->raw());
		$this->assertSame('', (string) $value);
		$this->assertFalse($value->isset());
	}

	public function testYoutubeRejectsInvalidDimensionsAndRendersOlderValuesSafely(): void
	{
		$owner = $this->createOwner($this->createContext());
		$field = new \Cosray\Field\Youtube('video', $owner, new ValueContext('video', []));
		$shape = $field->shape();
		$data = $field->structure('abc123');

		foreach (['0.0', 'wide', -1, 0, 1.5, '1e999', INF, NAN, true, []] as $invalid) {
			$data['meta']['aspectRatioX']['zxx'] = $invalid;
			$data['meta']['aspectRatioY']['zxx'] = $invalid;
			$result = $shape->validate($data);
			$this->assertTrue($result->has(['meta', 'aspectRatioX', 'zxx']));
			$this->assertTrue($result->has(['meta', 'aspectRatioY', 'zxx']));

			$value = new \Cosray\Field\Youtube('video', $owner, new ValueContext('video', $data))->value();
			$this->assertSame(['id' => 'abc123', 'ratio' => '16/9'], $value->json());
			$this->assertStringContainsString('padding-top: 56.25%', (string) $value);
		}

		$data['meta']['aspectRatioX']['zxx'] = '4';
		$data['meta']['aspectRatioY']['zxx'] = 3.0;
		$data['meta']['aspectRatioX']['en'] = 'wide';
		$this->assertTrue($shape->validate($data)->has(['meta', 'aspectRatioX', 'en']));
		unset($data['meta']['aspectRatioX']['en']);
		$parsed = $shape->parse($data);
		$value = new \Cosray\Field\Youtube('video', $owner, new ValueContext('video', $parsed))->value();
		$this->assertSame(['id' => 'abc123', 'ratio' => '4/3'], $value->json());
		$this->assertStringContainsString('padding-top: 75.00%', (string) $value);
	}

	public function testYoutubeValueUsesAspectRatio(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$field = new \Cosray\Field\Youtube('video', $owner, new ValueContext('video', [
			'value' => ['zxx' => 'abc123'],
			'meta' => ['id' => ['zxx' => 'abc123'], 'aspectRatioX' => ['zxx' => 16], 'aspectRatioY' => ['zxx' => 9]],
		]));

		$value = $field->value();
		$this->assertSame('abc123', $value->raw());
		$this->assertSame(['id' => 'abc123', 'ratio' => '16/9'], $value->json());
		$this->assertTrue($value->isset());
		$this->assertStringContainsString('padding-top: 56.25%', (string) $value);
	}

	public function testRichTextJsonCarriesTheRenderedHtml(): void
	{
		$context = $this->createContext();
		$field = new TestRichText('body', $this->createOwner($context), new ValueContext('body', [
			'format' => 'cosray-richtext',
			'version' => 1,
			'value' => [
				'en' => [
					'type' => 'doc',
					'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]],
				],
			],
		]));
		$field->translate();

		$this->assertSame(['html' => '<p>Hello</p>'], $field->value()->json());
	}

	public function testRichTextJsonCarriesAbsoluteAssetUrls(): void
	{
		$context = $this->createContext();
		$this->seedAsset($context, 'bodyimg123456', 'body.svg', mime: 'image/svg+xml');
		$this->seedAsset($context, 'bodypdf123456', 'body.pdf', mime: 'application/pdf');
		$value = new TestRichText('body', $this->createOwner($context), new ValueContext('body', [
			'format' => 'cosray-richtext',
			'version' => 1,
			'value' => [
				'zxx' => [
					'type' => 'doc',
					'content' => [
						['type' => 'image', 'attrs' => ['uid' => 'bodyimg123456']],
						[
							'type' => 'paragraph',
							'content' => [
								[
									'type' => 'text',
									'text' => 'Download',
									'marks' => [['type' => 'link', 'attrs' => ['asset' => 'bodypdf123456']]],
								],
								[
									'type' => 'text',
									'text' => 'About',
									'marks' => [['type' => 'link', 'attrs' => ['href' => '/about']]],
								],
							],
						],
					],
				],
			],
		]))->value();

		$html = $value->json()['html'];
		$this->assertStringContainsString('src="http://www.example.com/cms/assets/bo/bodyimg123456/body.svg"', $html);
		$this->assertStringContainsString('href="http://www.example.com/cms/assets/bo/bodypdf123456/body.pdf"', $html);
		$this->assertStringContainsString('href="/about"', $html);
		$this->assertStringContainsString('src="/cms/assets/bo/bodyimg123456/body.svg"', $value->raw());
	}

	public function testCodeJsonCarriesItsSyntax(): void
	{
		$context = $this->createContext();
		$field = new TestCode('snippet', $this->createOwner($context), new ValueContext('snippet', [
			'value' => ['en' => 'echo 1;'],
			'meta' => ['syntax' => ['zxx' => 'php']],
		]));
		$field->translate();
		$field->syntaxes(['php', 'javascript']);

		$this->assertSame(['code' => 'echo 1;', 'syntax' => 'php'], $field->value()->json());
	}

	public function testImageJsonResolvesTheUrlAndEveryNamedSize(): void
	{
		$context = $this->createContext();
		$this->seedAsset(
			$context,
			'heroimg123456',
			'hero.jpg',
			meta: [
				'alt' => ['en' => 'A hero'],
				'focal' => ['x' => 0.25, 'y' => 0.75],
			],
			mime: 'image/jpeg',
		);
		$field = new \Cosray\Field\Image('hero', $this->createOwner($context), new ValueContext('hero', [
			'value' => ['zxx' => [['uid' => 'heroimg123456']]],
		]));
		$field->limit(1);

		$json = $field->value()->json();

		$this->assertSame('heroimg123456', $json['uid']);
		$this->assertSame('http://www.example.com/cms/assets/he/heroimg123456/hero.jpg', $json['url']);
		$this->assertSame('A hero', $json['alt']);
		$this->assertSame(['x' => 0.25, 'y' => 0.75], $json['focal']);
		$this->assertSame(
			'http://www.example.com/cms/cache/he/heroimg123456/hero-thumb.jpg',
			self::withoutFingerprints($json['sizes']['thumb']),
		);
		$this->assertSame(
			'http://www.example.com/cms/cache/he/heroimg123456/hero-block-lg.jpg',
			self::withoutFingerprints($json['sizes']['block-lg']),
		);
	}

	public function testImageJsonGivesTheOriginalForEverySizeOfAnUnresizableAsset(): void
	{
		$context = $this->createContext();
		$this->seedAsset($context, 'herosvg123456', 'logo.svg', mime: 'image/svg+xml');
		$field = new \Cosray\Field\Image('logo', $this->createOwner($context), new ValueContext('logo', [
			'value' => ['zxx' => [['uid' => 'herosvg123456']]],
		]));
		$field->limit(1);

		$this->assertSame(
			['http://www.example.com/cms/assets/he/herosvg123456/logo.svg'],
			array_values(array_unique(
				$field->value()->json()['sizes'],
			)),
		);
	}

	public function testFilesJsonSkipsFilesWhoseAssetIsGone(): void
	{
		$context = $this->createContext();
		$this->seedAsset($context, 'qmanualpdf123', 'manual.pdf', mime: 'application/pdf');
		$field = new \Cosray\Field\File('downloads', $this->createOwner($context), new ValueContext('downloads', [
			'value' => ['zxx' => [['uid' => 'qgonefile1234'], ['uid' => 'qmanualpdf123']]],
		]));

		$json = $field->value()->json();

		$this->assertCount(1, $json);
		$this->assertSame('manual.pdf', $json[0]['filename']);
		$this->assertSame('application/pdf', $json[0]['mime']);
	}

	public function testEmptyNonTextValuesJsonAsNull(): void
	{
		$context = $this->createContext();
		$owner = $this->createOwner($context);
		$empty = static fn(string $name): ValueContext => new ValueContext($name, ['value' => ['zxx' => null]]);
		$image = new \Cosray\Field\Image('hero', $owner, $empty('hero'));
		$image->limit(1);

		$this->assertNull(new \Cosray\Field\Date('day', $owner, $empty('day'))->value()->json());
		$this->assertNull(new \Cosray\Field\DateTime('at', $owner, $empty('at'))->value()->json());
		$this->assertNull(new TestNumber('count', $owner, $empty('count'))->value()->json());
		$this->assertNull(new \Cosray\Field\Option('status', $owner, $empty('status'))->value()->json());
		$this->assertNull(new \Cosray\Field\Youtube('video', $owner, $empty('video'))->value()->json());
		$this->assertNull(new TestRichText('body', $owner, $empty('body'))->value()->json());
		$this->assertNull(new TestCode('snippet', $owner, $empty('snippet'))->value()->json());
		$this->assertNull($image->value()->json());
		$this->assertSame('', new TestText('title', $owner, $empty('title'))->value()->json());
	}

	public function testReferenceJsonListsTheReferencedUids(): void
	{
		$context = $this->createContext();
		$field = new \Cosray\Field\Reference('related', $this->createOwner($context), new ValueContext('related', [
			'value' => ['zxx' => [['uid' => 'first'], ['uid' => 'second']]],
		]));

		$this->assertSame([['uid' => 'first'], ['uid' => 'second']], $field->value()->json());
	}
}
