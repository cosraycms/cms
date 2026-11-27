<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Plugin\TestPlugin;

/**
 * Notes a plugin adds to a node's status and entries it adds to the menu
 * beside the editor's publish button: where they render, how an entry's
 * dialog posts and how they follow the node.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelPublishingTest extends End2EndTestCase
{
	private const string DIALOG = '//*[@id="editor-actions"]/dialog[@data-dialog="publish-option-test-plugin"]';

	protected function setUp(): void
	{
		parent::setUp();
		$this->loadFixtures('basic-types');
		$this->authenticateAs('editor');
	}

	protected function createBootstrap(Config $config): Bootstrap
	{
		$bootstrap = parent::createBootstrap($config);
		$bootstrap->plugin(TestPlugin::class);

		return $bootstrap;
	}

	public function testANoteJoinsTheStatusAndAnOptionTheMenuWithItsDialog(): void
	{
		$this->createNode('publishing-page', 'test-page');

		$html = $this->getHtmlResponse($this->makeRequest('GET', '/panel/node/publishing-page'));

		$this->assertHtmlNodeExists(
			'//*[@id="editor-status-panel"]//p[@class="cms-status-summary-note"][.="Goes online tomorrow"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-publish-menu"]/button[@data-dialog-open="publish-option-test-plugin"]'
				. '[normalize-space(.)="Plan to publish…"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			self::DIALOG
				. '/form[@id="cms-publish-form-test-plugin" and @action="/panel/test-plugin/plans/publishing-page"'
				. ' and @method="post" and not(ancestor::form)]/input[@name="_token"]',
			$html,
		);
		$this->assertHtmlNodeExists(self::DIALOG . '//input[@name="due" and @data-test-online="no"]', $html);
		$this->assertHtmlNodeExists(
			self::DIALOG . '//button[@type="submit" and @form="cms-publish-form-test-plugin"]',
			$html,
		);
	}

	public function testATypeTheOptionLeavesOutHasNoMenuWithoutADraft(): void
	{
		$this->createNode('publishing-article', 'test-article');

		$html = $this->getHtmlResponse($this->makeRequest('GET', '/panel/node/publishing-article'));

		$this->assertHtmlNodeMissing('//*[@id="editor-publish-menu"]', $html);
		$this->assertHtmlNodeMissing('//p[@class="cms-status-summary-note"]', $html);
	}

	public function testNotesAndOptionsFollowTheNodeAfterPublishing(): void
	{
		$this->createNode('publishing-save', 'test-page');

		$response = $this->makeRequest('POST', '/panel/node/publishing-save', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['apply' => 'publish', '_complete' => '1'],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-status-panel" and @hx-swap-oob="true"]//p[.="Goes offline tomorrow"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-actions" and @hx-swap-oob="true"]/dialog//input[@data-test-online="yes"]',
			$html,
		);
	}

	public function testAnOptionsRouteCanOpenTheEditorAgainAfterItsToast(): void
	{
		$this->createNode('publishing-plan', 'test-page');

		$response = $this->makeRequest('POST', '/panel/test-plugin/plans/publishing-plan', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['due' => '2030-01-01T08:00'],
		]);

		$this->assertResponseOk($response);
		$this->assertHtmlNodeExists(
			'//*[@data-toast="success"][contains(., "Planned")]',
			$this->getHtmlResponse($response),
		);
		$location = json_decode($response->getHeaderLine('HX-Location'), true);
		$this->assertSame('/panel/node/publishing-plan', $location['path'] ?? null);
		$this->assertSame('#main', $location['target'] ?? null);
	}

	private function createNode(string $uid, string $type): void
	{
		$this->createTestNode([
			'uid' => $uid,
			'type' => (int) $this->db()->execute('SELECT type FROM cms.types WHERE handle = :handle', [
				'handle' => $type,
			])->one()['type'],
			'published' => false,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Publishing']]],
		]);
	}
}
