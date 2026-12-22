<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Celema\Container\Container;
use Celema\Core\Request;
use Cosray\Column;
use Cosray\Context;
use Cosray\Exception\NoSuchProperty;
use Cosray\Exception\RuntimeException;
use Cosray\Field\Schema\Registry;
use Cosray\Field\Services;
use Cosray\Locales;
use Cosray\Node\Factory;
use Cosray\Node\Serializer;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Cosray\Tests\Fixtures\FieldDefinition\OwnerAwareNode;
use Cosray\Tests\Fixtures\Node\NodeWithClassTitleAttribute;
use Cosray\Tests\Fixtures\Node\NodeWithInjectedType;
use Cosray\Tests\Fixtures\Node\NodeWithInvalidLegacyOrder;
use Cosray\Tests\Fixtures\Node\NodeWithLegacyOrder;
use Cosray\Tests\Fixtures\Node\NodeWithNumericTitleField;
use Cosray\Tests\Fixtures\Node\NodeWithPropertyTitleAttribute;
use Cosray\Tests\Fixtures\Node\NodeWithTitleMethodWithoutInterface;
use Cosray\Tests\Fixtures\Node\PlainBlock;
use Cosray\Tests\Fixtures\Node\PlainPage;
use Cosray\Tests\Fixtures\Node\PlainPageWithInit;
use Cosray\Tests\Fixtures\Node\TestBaseFields;
use Cosray\Tests\Fixtures\Node\TestEmbeddedDocument;
use Cosray\Tests\Fixtures\Node\TestNullableCheckbox;
use Cosray\Tests\Fixtures\Node\TestPage;
use Cosray\Tests\Fixtures\Node\TestReorderedFieldsetDocument;
use Cosray\Tests\Fixtures\Node\TestSplitFieldsetDocument;
use Cosray\Tests\TestCase;
use Cosray\Uid;
use Cosray\User\Avatar;
use stdClass;

/**
 * @internal
 *
 * @coversNothing
 */
final class NodeFactoryTest extends TestCase
{
	private Context $context;
	private \Cosray\Cms $cms;
	private Container $container;
	private Factory $factory;
	private Types $types;
	private Uid $uid;

	protected function setUp(): void
	{
		parent::setUp();
		$this->types = new Types();
		$this->uid = new Uid(Uid::ALPHABET_LOWERCASE_WORD_SAFE, 13);
		$this->container = $this->container();

		$this->context = $this->createContext();
		$this->cms = $this->createStub(\Cosray\Cms::class);
		$this->factory = new Factory(
			$this->container,
			new Services(Registry::withDefaults(), $this->types),
			$this->uid,
		);
	}

	private function createContext(): Context
	{
		$psrRequest = $this->psrRequest();
		$locales = new Locales();
		$locales->add('en', title: 'English', domains: ['www.example.com']);
		$locales->add('de', title: 'Deutsch', domains: ['www.example.de'], fallback: 'en');

		$psrRequest = $psrRequest
			->withAttribute('locales', $locales)
			->withAttribute('locale', $locales->get('en'))
			->withAttribute('defaultLocale', $locales->getDefault());

		$request = new Request($psrRequest);

		return new Context(
			$this->db(),
			$request,
			$this->config(['app.url_prefix' => '/cms']),
			$this->container,
			$this->factory(),
		);
	}

	// -- Plain object creation ------------------------------------------------

	public function testCreatePlainPage(): void
	{
		$data = [
			'uid' => 'plain-page-1',
			'content' => [
				'heading' => ['value' => ['en' => 'Hello World']],
				'body' => ['value' => ['en' => 'Some body text']],
			],
		];

		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, $data);

		$this->assertInstanceOf(PlainPage::class, $node);
	}

	public function testCreatePlainBlock(): void
	{
		$node = $this->factory->create(PlainBlock::class, $this->context, $this->cms, [
			'uid' => 'plain-block-1',
			'content' => [],
		]);

		$this->assertInstanceOf(PlainBlock::class, $node);
	}

	public function testCreateTestPage(): void
	{
		$node = $this->factory->create(TestPage::class, $this->context, $this->cms, [
			'uid' => 'test-page-1',
			'content' => [],
		]);

		$this->assertInstanceOf(TestPage::class, $node);
	}

	public function testCreateNodeWithInjectedType(): void
	{
		$node = $this->factory->create(NodeWithInjectedType::class, $this->context, $this->cms, [
			'uid' => 'typed-node-1',
			'content' => [],
		]);

		$this->assertInstanceOf(NodeWithInjectedType::class, $node);
		$this->assertSame('Type Injected Node', $node->title());
		$this->assertSame('node-with-injected-type', $node->typeHandle());
	}

	// -- Field hydration ------------------------------------------------------

	public function testPlainPageFieldsAreHydrated(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'hydrated-1',
			'content' => [
				'heading' => ['value' => ['en' => 'Test Heading']],
			],
		]);

		$fieldNames = Factory::fieldNamesFor($node);
		$this->assertContains('heading', $fieldNames);
		$this->assertContains('body', $fieldNames);
		$this->assertCount(2, $fieldNames);
	}

	public function testEmbeddedFieldsAreAutowiredAndHydratedFromFlatContent(): void
	{
		$node = $this->factory->create(TestEmbeddedDocument::class, $this->context, $this->cms, [
			'uid' => 'embedded-1',
			'content' => [
				'title' => ['value' => ['en' => 'Embedded title']],
				'body' => ['value' => ['zxx' => 'Embedded body']],
			],
		]);
		$embedded = Factory::embeddedFor($node, 'baseFields');

		$this->assertSame(['before', 'title', 'body', 'after'], Factory::fieldNamesFor($node));
		$this->assertSame('Embedded title', Factory::fieldFor($node, 'title')->value()->raw());
		$this->assertSame(
			Factory::fieldFor($node, 'title'),
			$this->factory->hydrator()->getField($node, 'title'),
		);
		$this->assertSame($node->baseFields(), $embedded);
		$this->assertSame('test-embedded-document', $node->baseFields()->typeHandle());
		$this->assertTrue($node->baseFields()->initialized);
		$this->assertTrue($node->initializedAfterEmbed);
		$this->assertSame(['baseFields' => $embedded], Factory::embedsFor($node));
		$this->assertSame('baseFields', Factory::fieldsetsFor($node)[0]->name);
	}

	public function testEmbeddedInstancesAreFreshForEveryNode(): void
	{
		$first = $this->factory->blueprint(TestEmbeddedDocument::class, $this->context, $this->cms);
		$second = $this->factory->blueprint(TestEmbeddedDocument::class, $this->context, $this->cms);

		$this->assertNotSame($first->baseFields(), $second->baseFields());
	}

	public function testEmbeddedFieldsSerializeUnderFlatNames(): void
	{
		$raw = [
			'content' => [
				'title' => ['value' => ['en' => 'Flat title']],
				'body' => ['value' => ['zxx' => 'Flat body']],
			],
		];
		$node = $this->factory->create(TestEmbeddedDocument::class, $this->context, $this->cms, $raw);
		$serializer = new Serializer($this->types, $this->uid);
		$fieldNames = Factory::fieldNamesFor($node);
		$content = $serializer->content($node, $raw, $fieldNames);
		$fieldsets = $serializer->fieldsets($node, $fieldNames);

		$this->assertSame(['before', 'title', 'body', 'after'], array_keys($content));
		$this->assertSame(['en' => 'Flat title'], $content['title']['value']);
		$this->assertArrayNotHasKey('baseFields', $content);
		$this->assertSame(
			[
				[
					'name' => 'baseFields',
					'label' => 'Document fields',
					'description' => 'Reusable document fields',
					'width' => 50,
					'fields' => ['title', 'body'],
				],
			],
			$fieldsets,
		);
	}

	public function testFieldOrderCannotSplitAFieldset(): void
	{
		$node = $this->factory->blueprint(TestSplitFieldsetDocument::class, $this->context, $this->cms);
		$serializer = new Serializer($this->types, $this->uid);
		$this->throws(RuntimeException::class, "splits fieldset 'baseFields'");

		$serializer->fieldsets($node, Factory::fieldNamesFor($node));
	}

	public function testFieldOrderMayMoveAWholeFieldset(): void
	{
		$node = $this->factory->blueprint(
			TestReorderedFieldsetDocument::class,
			$this->context,
			$this->cms,
		);
		$serializer = new Serializer($this->types, $this->uid);
		$fieldNames = Factory::fieldNamesFor($node);

		$this->assertSame(
			['after', 'title', 'body', 'before'],
			array_column($serializer->fields($node, $fieldNames), 'name'),
		);
		$this->assertSame(['title', 'body'], $serializer->fieldsets($node, $fieldNames)[0]['fields']);
	}

	public function testLegacyOrderMethodOrdersSerializedFields(): void
	{
		$node = $this->factory->blueprint(NodeWithLegacyOrder::class, $this->context, $this->cms);
		$serializer = new Serializer($this->types, $this->uid);
		$fields = $serializer->fields($node, Factory::fieldNamesFor($node));

		$this->assertSame(['body', 'heading'], array_column($fields, 'name'));
	}

	public function testLegacyOrderMethodCannotReferenceUnknownFields(): void
	{
		$node = $this->factory->blueprint(NodeWithInvalidLegacyOrder::class, $this->context, $this->cms);
		$serializer = new Serializer($this->types, $this->uid);
		$this->throws(RuntimeException::class, "references unknown field 'missing'");

		$serializer->fields($node, Factory::fieldNamesFor($node));
	}

	public function testFieldOrderToleratesSerializedFieldSubset(): void
	{
		$node = $this->factory->blueprint(PlainPage::class, $this->context, $this->cms);
		$serializer = new Serializer($this->types, $this->uid);
		$fields = $serializer->fields($node, ['body']);

		$this->assertSame(['body'], array_column($fields, 'name'));
	}

	public function testNodeProxyExposesFlatEmbeddedFieldsAndTheEmbeddedObject(): void
	{
		$node = $this->factory->create(TestEmbeddedDocument::class, $this->context, $this->cms, [
			'content' => ['title' => ['value' => ['en' => 'Proxy embedded title']]],
		]);
		$proxy = $this->factory->proxy($node, $this->context);

		$this->assertSame('Proxy embedded title', (string) $proxy->title);
		$this->assertSame('Proxy embedded title', $proxy->title());
		$this->assertSame($node->baseFields(), $proxy->baseFields);
		$this->assertTrue(isset($proxy->title));
		$this->assertTrue(isset($proxy->baseFields));
	}

	public function testEmbeddedTypeCannotInjectItsContainingNode(): void
	{
		$this->throws(RuntimeException::class, 'must not inject its containing node');

		$this->factory->blueprint(OwnerAwareNode::class, $this->context, $this->cms);
	}

	public function testEmbeddedTypeCannotBeRegisteredAsService(): void
	{
		$this->container->add(TestBaseFields::class, TestBaseFields::class);
		$this->throws(RuntimeException::class, 'must not be registered as a container service');

		$this->factory->blueprint(TestEmbeddedDocument::class, $this->context, $this->cms);
	}

	public function testPlainPageTitleResolution(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'titled-1',
			'content' => [
				'heading' => ['value' => ['en' => 'My Title']],
			],
		]);

		$serializer = new Serializer($this->types, $this->uid);
		$title = $serializer->resolveTitle($node);
		$this->assertEquals('My Title', $title);
	}

	public function testPlainPageTitleReturnsEmptyWhenNoContent(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'untitled-1',
			'content' => [],
		]);

		$serializer = new Serializer($this->types, $this->uid);
		$title = $serializer->resolveTitle($node);
		$this->assertSame('', $title);
	}

	public function testPropertyTitleAttributeResolvesNodeTitleFromField(): void
	{
		$node = $this->factory->create(
			NodeWithPropertyTitleAttribute::class,
			$this->context,
			$this->cms,
			[
				'uid' => 'property-title-1',
				'content' => [
					'heading' => ['value' => ['zxx' => 'Property Title']],
				],
			],
		);

		$serializer = new Serializer($this->types, $this->uid);
		$title = $serializer->resolveTitle($node);
		$this->assertSame('Property Title', $title);
	}

	public function testNodeTitleResolvesFromClassTitleAttribute(): void
	{
		$node = $this->factory->create(NodeWithClassTitleAttribute::class, $this->context, $this->cms, [
			'uid' => 'node-title-class-1',
			'content' => [
				'heading' => ['value' => ['zxx' => 'Node Class Title']],
			],
		]);

		$proxy = $this->factory->proxy($node, $this->context);

		$this->assertSame('Node Class Title', $proxy->title());
	}

	public function testNodeTitleResolvesFromPropertyTitleAttribute(): void
	{
		$node = $this->factory->create(
			NodeWithPropertyTitleAttribute::class,
			$this->context,
			$this->cms,
			[
				'uid' => 'node-title-property-1',
				'content' => [
					'heading' => ['value' => ['zxx' => 'Node Property Title']],
				],
			],
		);

		$proxy = $this->factory->proxy($node, $this->context);

		$this->assertSame('Node Property Title', $proxy->title());
	}

	public function testNodeTitleIgnoresMethodWithoutTitleInterface(): void
	{
		$node = $this->factory->create(
			NodeWithTitleMethodWithoutInterface::class,
			$this->context,
			$this->cms,
			[
				'uid' => 'node-title-no-interface-1',
				'content' => [
					'title' => ['value' => ['zxx' => 'Property fallback title']],
				],
			],
		);

		$proxy = $this->factory->proxy($node, $this->context);

		$this->assertSame('Property fallback title', $proxy->title());
	}

	public function testNodeTitleFieldMustBeText(): void
	{
		$node = $this->factory->create(NodeWithNumericTitleField::class, $this->context, $this->cms, [
			'uid' => 'node-title-number-1',
			'content' => [
				'count' => ['value' => 42],
			],
		]);

		$proxy = $this->factory->proxy($node, $this->context);

		$this->assertSame('', $proxy->title());
	}

	public function testColumnTitleResolvesFromClassTitleAttribute(): void
	{
		$node = $this->factory->create(NodeWithClassTitleAttribute::class, $this->context, $this->cms, [
			'uid' => 'column-title-class-1',
			'content' => [
				'heading' => ['value' => ['zxx' => 'Class Attribute Title']],
			],
		]);

		$column = Column::text('Title', 'title');
		$row = $column->get($this->factory->proxy($node, $this->context));

		$this->assertSame('Class Attribute Title', $row['value']);
	}

	public function testColumnTitleResolvesFromPropertyTitleAttribute(): void
	{
		$node = $this->factory->create(
			NodeWithPropertyTitleAttribute::class,
			$this->context,
			$this->cms,
			[
				'uid' => 'column-title-property-1',
				'content' => [
					'heading' => ['value' => ['zxx' => 'Property Attribute Title']],
				],
			],
		);

		$column = Column::text('Title', 'title');
		$row = $column->get($this->factory->proxy($node, $this->context));

		$this->assertSame('Property Attribute Title', $row['value']);
	}

	public function testEditorAndCreatorColumnsFallBackToEmail(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'column-email-1',
			'editor_usr' => 2,
			'editor_email' => 'editor@example.com',
			'creator_usr' => 3,
			'creator_email' => 'creator@example.com',
		]);
		$proxy = $this->factory->proxy($node, $this->context);

		$this->assertSame('editor@example.com', (string) Column::editor()->get($proxy)['value']);
		$this->assertSame('creator@example.com', (string) Column::creator()->get($proxy)['value']);
	}

	public function testEditorColumnHoldsTheEditorsAvatar(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'column-name-1',
			'editor_usr' => 4,
			'editor_data' => ['name' => 'Ann & Co'],
			'editor_username' => 'ann',
			'editor_email' => 'ann@example.com',
		]);

		$value = Column::editor()->get($this->factory->proxy($node, $this->context))['value'];

		$this->assertInstanceOf(Avatar::class, $value);
		$this->assertSame(new Avatar(4, null, 'ann', '')->hue, $value->hue);
		$this->assertSame('Ann & Co', $value->label);
	}

	public function testEditorColumnIsEmptyWithoutAnEditor(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, ['uid' => 'column-none-1']);

		$this->assertNull(
			Column::editor()->get($this->factory->proxy($node, $this->context))['value'],
		);
	}

	// -- WeakMap data storage -------------------------------------------------

	public function testDataForReturnsRawData(): void
	{
		$data = [
			'uid' => 'data-1',
			'handle' => 'plain-handle',
			'type_handle' => 'plain-page',
			'content' => ['heading' => ['value' => ['en' => 'Hello']]],
		];

		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, $data);
		$stored = Factory::dataFor($node);

		$this->assertEquals('data-1', $stored['uid']);
		$this->assertEquals('plain-handle', $stored['handle']);
	}

	public function testFieldNamesForReturnsFieldNames(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'fields-1',
			'content' => [],
		]);

		$fieldNames = Factory::fieldNamesFor($node);
		$this->assertEquals(['heading', 'body'], $fieldNames);
	}

	public function testMetaReturnsDataValue(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'meta-1',
			'handle' => 'plain-handle',
			'type_handle' => 'plain-page',
			'published' => true,
			'content' => [],
		]);

		$this->assertEquals('meta-1', Factory::meta($node, 'uid'));
		$this->assertEquals('plain-handle', Factory::meta($node, 'handle'));
		$this->assertTrue(Factory::meta($node, 'published'));
		$this->assertNull(Factory::meta($node, 'nonexistent'));
	}

	public function testDataForUnknownNodeReturnsEmpty(): void
	{
		$unknown = new stdClass();
		$this->assertEmpty(Factory::dataFor($unknown));
		$this->assertEmpty(Factory::fieldNamesFor($unknown));
	}

	// -- Init callback --------------------------------------------------------

	public function testInitIsCalledForPlainObject(): void
	{
		$node = $this->factory->create(PlainPageWithInit::class, $this->context, $this->cms, [
			'uid' => 'init-1',
			'content' => [],
		]);

		$this->assertInstanceOf(PlainPageWithInit::class, $node);
		$this->assertTrue($node->initialized);
	}

	// -- Blueprint creation ---------------------------------------------------

	public function testBlueprintCreatesEmptyPlainNode(): void
	{
		$node = $this->factory->blueprint(PlainPage::class, $this->context, $this->cms);

		$this->assertInstanceOf(PlainPage::class, $node);
		$fieldNames = Factory::fieldNamesFor($node);
		$this->assertCount(2, $fieldNames);
	}

	// -- NodeMeta with plain objects ------------------------------------------

	public function testNodeMetaRoutableForPlainPage(): void
	{
		$this->assertTrue((bool) $this->types->get(PlainPage::class, 'routable', false));
	}

	public function testNodeMetaNotRenderableForPlainBlock(): void
	{
		$this->assertFalse((bool) $this->types->get(PlainBlock::class, 'renderable', false));
	}

	public function testNodeMetaIsNodeForPlainPage(): void
	{
		$this->assertTrue($this->types->isNode(PlainPage::class));
	}

	public function testNodeMetaHandleForPlainPage(): void
	{
		$this->assertEquals('plain-page', $this->types->get(PlainPage::class, 'handle'));
	}

	public function testNodeMetaLabelForPlainPage(): void
	{
		$this->assertEquals('Plain Page', $this->types->get(PlainPage::class, 'label'));
	}

	public function testNodeMetaTitleFieldForPlainPage(): void
	{
		$this->assertEquals('heading', $this->types->get(PlainPage::class, 'titleField'));
	}

	public function testNodeMetaFieldOrderForPlainPage(): void
	{
		$this->assertEquals(['heading', 'body'], $this->types->get(PlainPage::class, 'fieldOrder'));
	}

	public function testNodeMetaDeletableForPlainBlock(): void
	{
		$this->assertFalse((bool) $this->types->get(PlainBlock::class, 'deletable', true));
	}

	public function testNodeMetaDeletableDefaultsToTrue(): void
	{
		$this->assertTrue((bool) $this->types->get(PlainPage::class, 'deletable', true));
	}

	// -- Serializer with plain objects ------------------------------------

	public function testSerializerFieldsForPlainPage(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'ser-1',
			'content' => [],
		]);

		$serializer = new Serializer($this->types, $this->uid);
		$fieldNames = Factory::fieldNamesFor($node);
		$fields = $serializer->fields($node, $fieldNames);

		$this->assertCount(2, $fields);
		$this->assertEquals('heading', $fields[0]['name']);
		$this->assertEquals('body', $fields[1]['name']);
	}

	public function testBlueprintDistinguishesOmittedCheckboxValuesFromExplicitNull(): void
	{
		$node = $this->factory->blueprint(TestNullableCheckbox::class, $this->context, $this->cms);
		$fields = Factory::fieldNamesFor($node);
		$serializer = new Serializer($this->types, $this->uid);
		$locales = $this->context->locales();

		$this->assertTrue($serializer->blueprint($node, $fields, $locales)['content']['flag']['value']['zxx']);
		$this->assertNull($serializer->blueprint($node, $fields, $locales, [
			'flag' => null,
		])['content']['flag']['value']['zxx']);
		$this->assertFalse($serializer->blueprint($node, $fields, $locales, [
			'flag' => false,
		])['content']['flag']['value']['zxx']);
	}

	public function testSerializerBlueprintForPlainPage(): void
	{
		$node = $this->factory->blueprint(PlainPage::class, $this->context, $this->cms);
		$fieldNames = Factory::fieldNamesFor($node);
		$locales = $this->context->locales();

		$serializer = new Serializer($this->types, $this->uid);
		$blueprint = $serializer->blueprint($node, $fieldNames, $locales);

		$this->assertArrayHasKey('uid', $blueprint);
		$this->assertArrayHasKey('content', $blueprint);
		$this->assertArrayHasKey('handle', $blueprint);
		$this->assertArrayHasKey('fields', $blueprint);
		$this->assertSame([], $blueprint['fieldsets']);
		$this->assertArrayHasKey('type', $blueprint);
		$this->assertTrue($blueprint['type']['routable']);
		$this->assertTrue($blueprint['type']['renderable']);
		$this->assertNull($blueprint['handle']);
		$this->assertEquals('plain-page', $blueprint['type']['handle']);
		$this->assertEquals(PlainPage::class, $blueprint['type']['class']);
		$this->assertArrayHasKey('route', $blueprint);
		$this->assertFalse($blueprint['published']);
	}

	// -- Wrapper wrapper with plain objects --------------------------------------

	public function testNodeFieldAccess(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'proxy-1',
			'content' => [
				'heading' => ['value' => ['en' => 'Proxy Title']],
			],
		]);

		$fieldNames = Factory::fieldNamesFor($node);
		$proxy = new Wrapper($node, $fieldNames, $this->types);

		$this->assertTrue(isset($proxy->heading));
		$this->assertEquals('Proxy Title', (string) $proxy->heading);
	}

	public function testNodeMethodDelegation(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'proxy-2',
			'content' => [
				'heading' => ['value' => ['en' => 'Method Test']],
			],
		]);

		$fieldNames = Factory::fieldNamesFor($node);
		$proxy = new Wrapper($node, $fieldNames, $this->types);

		$this->assertEquals('Method Test', $proxy->title());
	}

	public function testNodeMetaPropertyProvidesNodeData(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'proxy-meta-1',
			'published' => true,
			'content' => [],
		]);

		$fieldNames = Factory::fieldNamesFor($node);
		$proxy = new Wrapper($node, $fieldNames, $this->types);

		$this->assertEquals('proxy-meta-1', $proxy->meta->uid);
		$this->assertTrue($proxy->meta->published);
		$this->assertEquals('Plain Page', $proxy->meta->name);
	}

	public function testNodeMetaMethodCompatibility(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'proxy-meta-2',
			'published' => true,
			'content' => [],
		]);

		$fieldNames = Factory::fieldNamesFor($node);
		$proxy = new Wrapper($node, $fieldNames, $this->types);

		$this->assertSame('proxy-meta-2', $proxy->meta('uid'));
		$this->assertSame('fallback', $proxy->meta('missing', 'fallback'));
	}

	public function testNodeMetaPropertyFailsFastForUnknownKey(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'proxy-meta-3',
			'published' => true,
			'content' => [],
		]);

		$fieldNames = Factory::fieldNamesFor($node);
		$proxy = new Wrapper($node, $fieldNames, $this->types);

		$this->assertFalse(isset($proxy->meta->missing));
		$this->assertNull($proxy->meta->get('missing'));
		$this->assertSame('fallback', $proxy->meta->get('missing', 'fallback'));

		$this->throws(
			NoSuchProperty::class,
			"The node '" . PlainPage::class . "' doesn't have the meta property 'missing'",
		);
		$proxy->meta->missing;
	}

	public function testNodeUnsetFieldReturnsNull(): void
	{
		$node = $this->factory->create(PlainPage::class, $this->context, $this->cms, [
			'uid' => 'proxy-3',
			'content' => [],
		]);

		$fieldNames = Factory::fieldNamesFor($node);
		$proxy = new Wrapper($node, $fieldNames, $this->types);

		$this->assertNull($proxy->heading);
		$this->assertFalse(isset($proxy->heading));
	}
}
