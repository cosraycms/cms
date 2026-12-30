<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Collection\TestArticlesCollection;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * The masthead's areas, the gear opening the system area, and their rails.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelAreasTest extends End2EndTestCase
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
		$logbook = $plugin->section('Logbook');
		$logbook->link('Guide', '/panel/guide');
		$logbook->link('Logs', '/panel/logs')->permission('read-logs');
		$plugin->section('Audit')->link('Audit', '/panel/audit')->permission('read-logs');
		$plugin->policy()->allow('role:admin', 'read-logs');

		return $plugin;
	}

	public function testOnlyAnAreaWithARailRendersOne(): void
	{
		$this->assertStringContainsString(
			'class="cms-sidebar"',
			$this->html('/panel/collection/test-articles'),
		);
		$this->assertStringNotContainsString('class="cms-sidebar"', $this->html('/panel'));
	}

	public function testTheMediaRailIsNotAnnouncedAsNavigation(): void
	{
		$html = $this->html('/panel/media');

		$this->assertHtmlNodeExists('//aside[@class="cms-sidebar"]//*[@data-media-rail]', $html);
		$this->assertHtmlNodeMissing('//aside[@class="cms-sidebar"]//nav', $html);
	}

	public function testEachAreaMarksItselfCurrent(): void
	{
		$dashboard = $this->html('/panel');
		$this->assertStringContainsString('aria-current', $this->area($dashboard, '/panel'));
		$this->assertStringNotContainsString('aria-current', $this->area($dashboard, '/panel/media'));

		$media = $this->html('/panel/media');
		$this->assertStringContainsString('aria-current', $this->area($media, '/panel/media'));
		$this->assertStringNotContainsString('aria-current', $this->area($media, '/panel'));

		// Content is current for the whole area, not for one collection URL:
		// the entry points at the first collection and a second one is open.
		$collection = $this->html('/panel/collection/test-articles');
		$this->assertStringContainsString(
			'aria-current',
			$this->area($collection, '/panel/collection/all-content'),
		);
		$this->assertStringNotContainsString('aria-current', $this->area($collection, '/panel'));
	}

	public function testTheContentEntryIsLabelledAndOpensTheFirstRailEntry(): void
	{
		$html = $this->html('/panel');

		$this->assertHtmlNodeCount(
			3,
			'//a[contains(concat(" ", normalize-space(@class), " "), " cms-masthead-area ")]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//a[@href="/panel/collection/all-content" and contains(concat(" ", normalize-space(@class), " "), " cms-masthead-area ") and normalize-space(.)="Content"]',
			$html,
		);

		// Switching areas replaces everything below the masthead, so the whole
		// nav swaps the frame rather than the content region.
		$this->assertStringContainsString('hx-target:inherited="#frame"', $html);
	}

	public function testWithoutTheCollectionOfAllContentTheRailStartsWithTheSitesOwn(): void
	{
		$this->app = $this->createApp(['panel.all_content' => false]);

		$html = $this->html('/panel');
		$this->assertStringNotContainsString('all-content', $html);
		$this->assertHtmlNodeExists(
			'//a[@href="/panel/collection/test-articles" and contains(concat(" ", normalize-space(@class), " "), " cms-masthead-area ") and normalize-space(.)="Content"]',
			$html,
		);
		$this->assertStringNotContainsString('all-content', $this->html('/panel/collection/test-articles'));
		$this->assertSame(404, $this->makeRequest('GET', '/panel/collection/all-content')->getStatusCode());
	}

	public function testTheContentRailLeavesOutWhatTheUserMayNotOpen(): void
	{
		$editor = $this->html('/panel/collection/test-articles');
		$this->assertHtmlNodeExists('//*[@id="collection-nav"]//a[@href="/panel/guide"]', $editor);
		$this->assertHtmlNodeMissing('//*[@id="collection-nav"]//a[@href="/panel/logs"]', $editor);
		// A section left without entries goes with them.
		$this->assertHtmlNodeMissing('//*[@id="collection-nav"]//span[text()="Audit"]', $editor);

		$this->authenticateAs('admin');

		$admin = $this->html('/panel/collection/test-articles');
		$this->assertHtmlNodeExists('//*[@id="collection-nav"]//a[@href="/panel/logs"]', $admin);
		$this->assertHtmlNodeExists('//*[@id="collection-nav"]//a[@href="/panel/audit"]', $admin);
	}

	public function testEverySignedInUserOpensTheSystemAreaAtTheirFirstEntry(): void
	{
		$this->assertHtmlNodeExists('//a[@id="system-link" and @href="/panel/profile"]', $this->html('/panel'));
		$this->assertSame(['/panel/profile'], $this->systemEntries($this->html('/panel/profile')));

		$this->authenticateAs('admin');

		$this->assertHtmlNodeExists('//a[@id="system-link" and @href="/panel/users"]', $this->html('/panel'));
		$this->assertSame(['/panel/users', '/panel/profile'], $this->systemEntries($this->html('/panel/profile')));
	}

	public function testTheProfileEntryStaysCurrentOnItsTokenScreen(): void
	{
		$html = $this->html('/panel/profile/tokens');

		$this->assertHtmlNodeExists('//a[@id="system-link" and @aria-current="page"]', $html);
		$this->assertHtmlNodeExists('//*[@id="system-nav"]//a[@href="/panel/profile" and @aria-current="page"]', $html);
	}

	/** The account menu's language select has to show the language the panel is showing. */
	public function testTheLanguageSwitcherSelectsTheActiveLocale(): void
	{
		$german = $this->html('/panel', 'de');
		$this->assertHtmlNodeExists($this->localeOption('de', true), $german);
		$this->assertHtmlNodeExists($this->localeOption('en', false), $german);
		$this->assertStringContainsString('<html lang="de"', $german);

		$english = $this->html('/panel', 'en');
		$this->assertHtmlNodeExists($this->localeOption('en', true), $english);
		$this->assertHtmlNodeExists($this->localeOption('de', false), $english);
		$this->assertStringContainsString('<html lang="en"', $english);
	}

	private function localeOption(string $locale, bool $selected): string
	{
		$state = $selected ? '@selected' : 'not(@selected)';

		return "//form[@action=\"/panel/locale\"]//select[@name=\"locale\"]/option[@value=\"{$locale}\" and {$state}]";
	}

	private function html(string $path, ?string $language = null): string
	{
		$response = $this->makeRequest(
			'GET',
			$path,
			$language === null ? [] : ['headers' => ['Accept-Language' => $language]],
		);
		$this->assertResponseOk($response);

		return $this->getHtmlResponse($response);
	}

	/** @return list<string> the system rail's links, in rail order */
	private function systemEntries(string $html): array
	{
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$document->loadHTML($html);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		$links = [];

		foreach (new DOMXPath($document)->query('//*[@id="system-nav"]//a') ?: [] as $link) {
			if ($link instanceof DOMElement) {
				$links[] = $link->getAttribute('href');
			}
		}

		return $links;
	}

	/** The opening tag of the masthead area pointing at `$href`. */
	private function area(string $html, string $href): string
	{
		$found = preg_match(
			'/<a\s[^>]*class="cms-masthead-area"[^>]*href="' . preg_quote($href, '/') . '"[^>]*>/',
			$html,
			$matches,
		);
		$this->assertSame(1, $found, "No masthead area for {$href}");

		return $matches[0];
	}
}
