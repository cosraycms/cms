<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Celema\Core\Plugin as CorePlugin;
use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Locales;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Collection\TestArticlesCollection;

final class PanelEditorLocaleControlTest extends End2EndTestCase
{
	protected function createLocales(): CorePlugin
	{
		$locales = new Locales();
		$locales->add('en', title: 'English', pgDict: 'english');
		$locales->add('de', title: 'Deutsch', fallback: 'en', pgDict: 'german');
		$locales->add('es', title: 'Español', fallback: 'en', pgDict: 'simple');
		$locales->add('fr', title: 'Français', fallback: 'en', pgDict: 'simple');

		return $locales;
	}

	protected function createBootstrap(Config $config): Bootstrap
	{
		$plugin = parent::createBootstrap($config);
		$plugin->section('Content')->collection(TestArticlesCollection::class);

		return $plugin;
	}

	public function testFourLocalesUseASelect(): void
	{
		$this->authenticateAs('editor');
		$type = $this->createTestType('test-article');
		$this->createTestNode([
			'uid' => 'panel-editor-locales',
			'type' => $type,
			'published' => true,
			'content' => [
				'title' => [
					'type' => Text::class,
					'value' => ['en' => 'Panel editor locales'],
				],
			],
		]);

		$response = $this->makeRequest(
			'GET',
			'/panel/node/panel-editor-locales',
		);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists(
			'//select[@data-content-locale-control][@data-content-locale-select]'
				. '/option[@value="fr"]',
			$html,
		);
		// The collapsed strip keeps its column of locale ids at any count.
		$this->assertHtmlNodeMissing(
			'//*[contains(concat(" ", @class, " "), " drawer ")]//*[@data-content-locale-option]',
			$html,
		);
	}

	public function testAnExistingNodeOpensInTheLocaleItsAddressNames(): void
	{
		$this->authenticateAs('editor');
		$this->createTestNode([
			'uid' => 'panel-editor-start',
			'type' => $this->createTestType('test-article'),
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Panel editor start']],
			],
		]);
		$start = fn(string $query): string => $this->getHtmlResponse(
			$this->makeRequest('GET', '/panel/node/panel-editor-start' . $query),
		);

		// Without one, the browser's last choice applies.
		$this->assertHtmlNodeMissing('//form[@data-content-locale-start]', $start(''));
		$this->assertHtmlNodeExists('//form[@data-content-locale-start="fr"]', $start('?locale=fr'));
		$this->assertHtmlNodeMissing('//form[@data-content-locale-start]', $start('?locale=xx'));
	}

	public function testANewNodeOpensInTheDefaultLocale(): void
	{
		$this->authenticateAs('editor');
		$this->createTestType('test-article');
		$create = fn(string $query): string => $this->getHtmlResponse(
			$this->makeRequest('GET', '/panel/node/create/test-article' . $query),
		);

		$this->assertHtmlNodeExists('//form[@data-content-locale-start="en"]', $create(''));
		$this->assertHtmlNodeExists('//form[@data-content-locale-start="es"]', $create('?locale=es'));
	}
}
