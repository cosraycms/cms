<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Collection\TestArticlesCollection;

/**
 * How much of the panel a response renders. htmx names the region it swaps and
 * the layer templates stop there; whatever stays in the page and carries an
 * active mark patches itself in out of band.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelLayersTest extends End2EndTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->loadFixtures('basic-types');
		$this->authenticateAs('editor');
	}

	protected function createBootstrap(Config $config): Bootstrap
	{
		$plugin = parent::createBootstrap($config);
		$plugin->section('Inhalt')->collection(TestArticlesCollection::class);

		return $plugin;
	}

	public function testAPlainRequestRendersTheWholeDocument(): void
	{
		$html = $this->layerHtml();

		$this->assertStringContainsString('<!DOCTYPE html>', $html);
		$this->assertHtmlNodeExists(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-masthead ")]',
			$html,
		);
		$this->assertHtmlNodeExists('//*[@id="frame"]', $html);
		$this->assertHtmlNodeExists(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-page ") and contains(concat(" ", normalize-space(@class), " "), " cms-collection ")]',
			$html,
		);
		$this->assertHtmlNodeExists('//*[@id="verba-catalog"]', $html);
		$this->assertHtmlNodeExists('//*[@hx-history-elt]', $html);
	}

	public function testTheDocumentMapsVendoredModulesToServedUrls(): void
	{
		$html = $this->layerHtml();
		$this->assertMatchesRegularExpression('~window\.COSRAY_ASSETS_PATH = "/panel/assets/[0-9a-z]+/";~', $html);
		$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
		$script = $document->querySelector('script[type="importmap"]');
		$this->assertNotNull($script);
		$map = json_decode($script->textContent, true, flags: JSON_THROW_ON_ERROR);
		$this->assertIsArray($map);

		$url = $map['imports']['prosemirror-view'] ?? null;
		$this->assertIsString($url);
		$this->assertMatchesRegularExpression('~\A/panel/assets/[0-9a-z]+/modules/prosemirror-view/~', $url);

		$response = $this->makeRequest('GET', $url);

		$this->assertResponseOk($response);
		$this->assertSame('text/javascript', $response->getHeaderLine('Content-Type'));
	}

	public function testTheDocumentLoadsTheLiveReloadScriptWhileTheDevServerWatches(): void
	{
		putenv('CELEMA_LIVE_RELOAD=http://localhost:19830/celema-live-reload.js');

		try {
			$html = $this->layerHtml();
		} finally {
			putenv('CELEMA_LIVE_RELOAD');
		}

		$this->assertHtmlNodeExists('//script[contains(@src, ":19830/celema-live-reload.js")]', $html);
		$this->assertHtmlNodeExists('//meta[@name="celema-live-reload" and @content="reload"]', $html);
		$this->assertHtmlNodeMissing('//script[contains(@src, "celema-live-reload.js")]', $this->layerHtml());
	}

	public function testNavigatingInsideAnAreaRendersTheContentRegionAlone(): void
	{
		$html = $this->layerHtml([
			'HX-Request' => 'true',
			'HX-Boosted' => 'true',
			'HX-Target' => 'main#main',
		]);

		$this->assertHtmlNodeExists(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-page ") and contains(concat(" ", normalize-space(@class), " "), " cms-collection ")]',
			$html,
		);
		$this->assertStringNotContainsString('<!DOCTYPE html>', $html);
		$this->assertHtmlNodeMissing(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-masthead ")]',
			$html,
		);
		$this->assertHtmlNodeMissing(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-sidebar ")]',
			$html,
		);
	}

	/**
	 * The rail stays in the page during such a swap, so the response carries
	 * the tree with the mark the new URL puts on it.
	 */
	public function testNavigatingInsideAnAreaPatchesTheRail(): void
	{
		$html = $this->layerHtml([
			'HX-Request' => 'true',
			'HX-Boosted' => 'true',
			'HX-Target' => 'main#main',
		]);

		$this->assertHtmlNodeExists('//*[@id="collection-nav" and @hx-swap-oob="true"]', $html);
		$this->assertHtmlNodeExists(
			'//a[@href="/panel/collection/test-articles" and @aria-current="page"]',
			$html,
		);
	}

	public function testAnAreaSwitchRendersTheFrameContentsAndPatchesTheMasthead(): void
	{
		$html = $this->layerHtml([
			'HX-Request' => 'true',
			'HX-Boosted' => 'true',
			'HX-Target' => 'div#frame',
		]);

		$swapped = '<div id="frame" class="cms-shell-frame">' . $html . '</div>';
		$this->assertHtmlNodeExists(
			'/html/body/div[@id="frame"]/aside[contains(concat(" ", normalize-space(@class), " "), " cms-sidebar ")]',
			$swapped,
		);
		$this->assertHtmlNodeExists(
			'/html/body/div[@id="frame"]/main[@id="main"]/div[contains(concat(" ", normalize-space(@class), " "), " cms-collection ")]',
			$swapped,
		);
		$this->assertStringNotContainsString('<!DOCTYPE html>', $html);
		$this->assertHtmlNodeMissing(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-masthead ")]',
			$html,
		);

		// The masthead is not part of the swap, so its own mark comes along.
		$this->assertHtmlNodeExists('//*[@id="area-nav" and @hx-swap-oob="true"]', $html);
	}

	/** The panel reloads when a page names other assets than the document it is swapped into. */
	public function testASwappedPageNamesTheAssetsOfItsDocument(): void
	{
		$found = [];
		$this->assertSame(
			1,
			preg_match('~COSRAY_ASSETS_PATH = "([^"]+)"~', $this->layerHtml(), $found),
		);

		foreach (['main#main', 'div#frame'] as $target) {
			$html = $this->layerHtml(['HX-Request' => 'true', 'HX-Boosted' => 'true', 'HX-Target' => $target]);
			$this->assertHtmlNodeCount(1, "//meta[@name='panel-assets' and @content='{$found[1]}']", $html);
		}
	}

	/**
	 * htmx restores history by swapping the element marked `hx-history-elt`,
	 * which is the shell. The scripts sit outside it and stay untouched, and
	 * nothing in the response may re-run: htmx executes the scripts it inserts.
	 *
	 * A restore carries this one header and none of the others, so it cannot be
	 * recognised by the target or the request type.
	 */
	public function testAHistoryRestoreRendersTheShellAlone(): void
	{
		$html = $this->layerHtml(['HX-History-Restore-Request' => 'true']);

		$this->assertHtmlNodeExists('//*[@hx-history-elt]', $html);
		$this->assertHtmlNodeExists(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-masthead ")]',
			$html,
		);
		$this->assertHtmlNodeExists('//*[@id="frame"]', $html);
		$this->assertHtmlNodeExists(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-page ") and contains(concat(" ", normalize-space(@class), " "), " cms-collection ")]',
			$html,
		);
		$this->assertStringNotContainsString('<!DOCTYPE html>', $html);
		$this->assertHtmlNodeMissing('//script[@src]', $html);
	}

	public function testARequestAimedAtTheBodyRendersTheShell(): void
	{
		$html = $this->layerHtml([
			'HX-Request' => 'true',
			'HX-Request-Type' => 'full',
			'HX-Target' => 'body',
		]);

		$this->assertHtmlNodeExists(
			'//*[contains(concat(" ", normalize-space(@class), " "), " cms-masthead ")]',
			$html,
		);
		$this->assertStringNotContainsString('<!DOCTYPE html>', $html);
	}

	/** @param array<string, string> $headers */
	private function layerHtml(array $headers = []): string
	{
		$response = $this->makeRequest(
			'GET',
			'/panel/collection/test-articles',
			$headers === [] ? [] : ['headers' => $headers],
		);
		$this->assertResponseOk($response);

		return $this->getHtmlResponse($response);
	}
}
