<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Tests\End2EndTestCase;
use Psr\Http\Message\UploadedFileInterface;

/**
 * @internal
 *
 * @covers \Cosray\Controller\Panel\Media
 */
final class PanelMediaPageTest extends End2EndTestCase
{
	private string $publicDir;

	protected function setUp(): void
	{
		parent::setUp();
		$this->publicDir = sys_get_temp_dir() . '/cosray-media-page-' . bin2hex(random_bytes(4));
		mkdir("{$this->publicDir}/assets", 0o755, true);
		$this->app = $this->createApp(['path.public' => $this->publicDir]);
		$this->authenticateAs('editor');
	}

	protected function tearDown(): void
	{
		try {
			$this->removeDir($this->publicDir);
		} finally {
			parent::tearDown();
		}
	}

	public function testMediaPageListsTheCatalogWithFiltersAndInspector(): void
	{
		$image = $this->upload('e2e-page-photo.png', 'image/png');
		$this->upload('e2e-page-notes.pdf', 'application/pdf', 'file');

		$html = $this->html('/panel/media');

		$this->assertHtmlNodeExists('//div[@data-content-locale-scope][@data-content-locale="en"][@data-media]', $html);
		$this->assertHtmlNodeExists("//a[@data-media-tile='{$image}'][contains(@href, 'file={$image}')]", $html);
		$this->assertHtmlNodeExists(
			"//a[@data-media-tile]//span[@class='cms-asset-grid-name'][text()='e2e-page-notes.pdf']",
			$html,
		);
		// The filters render into the shell's rail, with the counts per kind.
		$this->assertHtmlNodeExists(
			'//aside[@class="cms-sidebar"]//*[@data-media-rail]//input[@name="kind[]"][@value="image"]',
			$html,
		);
		$this->assertHtmlNodeExists('//div[@id="media-detail"]//*[@class="cms-media-detail-empty"]', $html);
		// Uploads report through the bridge the system payload installs.
		$this->assertStringContainsString('id="cosray-system-data"', $html);
		$this->assertStringContainsString('href="/panel/media"', $html);
		$this->assertStringNotContainsString('cosray-media-library', $html);
	}

	public function testFiltersNarrowTheListingAndKeepTheirState(): void
	{
		$this->upload('e2e-filter-photo.png', 'image/png');
		$this->upload('e2e-filter-notes.pdf', 'application/pdf', 'file');

		$images = $this->html('/panel/media', ['kind' => ['image']]);

		$this->assertStringContainsString('e2e-filter-photo.png', $images);
		$this->assertStringNotContainsString('e2e-filter-notes.pdf', $images);
		$this->assertHtmlNodeExists('//input[@name="kind[]"][@value="image"][@checked]', $images);
		// The search form carries the filters along; the reset clears them.
		$this->assertHtmlNodeExists(
			'//form[@class="cms-page-search"]/input[@type="hidden"][@name="kind"][@value="image"]',
			$images,
		);
		$this->assertHtmlNodeExists('//a[@class="cms-media-rail-reset"][@href="/panel/media"]', $images);
		// Both take the selected file from the URL at request time (behaviors/media.js).
		$this->assertHtmlNodeExists('//form[@class="cms-page-search"][@data-media-keep-file]', $images);
		$this->assertHtmlNodeExists('//*[@data-media-rail]/form[@data-media-keep-file]', $images);

		$search = $this->html('/panel/media', ['q' => 'notes']);

		$this->assertStringContainsString('e2e-filter-notes.pdf', $search);
		$this->assertStringNotContainsString('e2e-filter-photo.png', $search);
		$this->assertHtmlNodeExists('//*[@data-media-rail]//input[@type="hidden"][@name="q"][@value="notes"]', $search);
	}

	public function testTheDetailRendersAloneForTheInspector(): void
	{
		$uid = $this->upload('e2e-detail-photo.png', 'image/png');

		$html = $this->html(
			'/panel/media',
			['file' => $uid],
			['HX-Request' => 'true', 'HX-Target' => 'div#media-detail'],
		);

		$this->assertStringStartsWith('<div id="media-detail"', trim($html));
		$this->assertStringNotContainsString('cms-masthead', $html);
		$this->assertHtmlNodeExists("//form[@hx-post='/panel/media/{$uid}?file={$uid}']", $html);
		$this->assertHtmlNodeExists(
			'//div[@class="cms-locale-variant"][@data-locale="en"]//input[@name="meta[alt][en]"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//div[@class="cms-locale-variant"][@data-locale="de"][@hidden]//input[@name="meta[alt][de]"]',
			$html,
		);
		$this->assertHtmlNodeExists('//input[@type="hidden"][@name="meta[focal][x]"]', $html);
		$this->assertHtmlNodeExists(
			"//form[@id='media-detail-delete' and @hx-confirm and @action='/panel/media/{$uid}/delete?file={$uid}']",
			$html,
		);

		$this->db()->execute(
			"INSERT INTO cms.asset_references (owner_type, owner_uid, asset_uid)
			VALUES ('node', 'e2e-detail-owner', :uid)",
			['uid' => $uid],
		)->run();

		$used = $this->html(
			'/panel/media',
			['file' => $uid],
			['HX-Request' => 'true', 'HX-Target' => 'div#media-detail'],
		);

		$this->assertHtmlNodeExists(
			'//section[@class="cms-media-detail-usage"]//li/span[text()="e2e-detail-owner"]',
			$used,
		);
	}

	public function testTheNextPageSwapsInAfterTheTiles(): void
	{
		for ($i = 0; $i < 61; $i++) {
			$this->upload(sprintf('e2e-page-%02d.pdf', $i), 'application/pdf', 'file');
		}

		$first = $this->html('/panel/media', ['q' => 'e2e-page-']);

		$this->assertSame(60, substr_count($first, 'data-media-tile='));
		$this->assertHtmlNodeExists('//div[@data-media-grid]/a[@id="media-more"][contains(@href, "page=2")]', $first);

		$next = $this->html(
			'/panel/media',
			['q' => 'e2e-page-', 'page' => '2'],
			[
				'HX-Request' => 'true',
				'HX-Target' => 'a#media-more',
			],
		);

		$this->assertSame(1, substr_count($next, 'data-media-tile='));
		$this->assertStringNotContainsString('id="media-more"', $next);
		$this->assertStringNotContainsString('cms-masthead', $next);
	}

	public function testThePickerHandsTilesTheirAssetAndPagesInPlace(): void
	{
		$image = $this->upload('e2e-picker-photo.png', 'image/png');
		$this->upload('e2e-picker-notes.pdf', 'application/pdf', 'file');

		$html = $this->html('/panel/media/picker', ['kind' => 'image', 'file' => $image]);

		$this->assertStringStartsWith('<div class="cms-library" data-media-picker>', trim($html));
		$this->assertStringNotContainsString('cms-masthead', $html);
		$this->assertStringNotContainsString('e2e-picker-notes.pdf', $html);
		$this->assertHtmlNodeExists('//form[@hx-get="/panel/media/picker"]/input[@name="kind"][@value="image"]', $html);
		$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
		$tile = $document->querySelector('button.cms-asset-grid-tile.is-active[data-pick]');
		$this->assertNotNull($tile);
		$item = json_decode((string) $tile->getAttribute('data-pick'), true);
		$this->assertSame($image, $item['uid']);
		$this->assertSame('e2e-picker-photo.png', $item['filename']);
		$this->assertSame('image', $item['kind']);

		$more = $this->html(
			'/panel/media/picker',
			['kind' => 'image', 'page' => '2'],
			[
				'HX-Request' => 'true',
				'HX-Target' => 'a#media-more',
			],
		);

		$this->assertStringNotContainsString('data-media-picker', $more);
		$this->assertStringNotContainsString('data-media-tile', $more);
	}

	public function testTheSearchAnswersMatchingAssetsForTheMenuPicker(): void
	{
		$image = $this->upload('e2e-search-photo.png', 'image/png');
		$document = $this->upload('e2e-search-notes.pdf', 'application/pdf', 'file');
		$this->upload('e2e-other-photo.png', 'image/png');

		$all = $this->getJsonResponse($this->makeRequest('GET', '/panel/media/search', [
			'query' => ['kind' => '', 'q' => 'e2e-search'],
		]));

		$this->assertEqualsCanonicalizing([$image, $document], array_column($all['assets'], 'uid'));

		$images = $this->getJsonResponse($this->makeRequest('GET', '/panel/media/search', [
			'query' => ['kind' => 'image', 'q' => 'e2e-search'],
		]));

		$this->assertSame([$image], array_column($images['assets'], 'uid'));
		$this->assertSame('e2e-search-photo.png', $images['assets'][0]['filename']);
		$this->assertSame('image', $images['assets'][0]['kind']);
	}

	public function testAnImagesFormKeepsItsStoredTitleWithoutOfferingIt(): void
	{
		$uid = $this->upload('e2e-title-photo.png', 'image/png');
		$this->db()->execute(
			'UPDATE cms.assets SET meta = :meta WHERE uid = :uid',
			['uid' => $uid, 'meta' => json_encode(['title' => ['en' => 'Imported']])],
		)->run();

		$response = $this->makeRequest('POST', "/panel/media/{$uid}", [
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'HX-Request' => 'true'],
			'body' => http_build_query(['meta' => ['alt' => ['en' => 'A pixel']]]),
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringNotContainsString('meta[title]', $html);
		$meta = json_decode(
			(string) $this->db()->execute(
				'SELECT meta FROM cms.assets WHERE uid = :uid',
				['uid' => $uid],
			)->one()['meta'],
			true,
		);
		$this->assertEquals(['en' => 'Imported'], $meta['title']);
		$this->assertEquals(['en' => 'A pixel'], $meta['alt']);
	}

	public function testAFilesFormOffersTheTitle(): void
	{
		$uid = $this->upload('e2e-title-notes.pdf', 'application/pdf', 'file');

		$response = $this->makeRequest('GET', '/panel/media', ['query' => ['file' => $uid]]);

		$this->assertHtmlNodeExists('//input[@name="meta[title][en]"]', $this->getHtmlResponse($response));
	}

	public function testSavingMetaKeepsTheFormShapeAndConfirms(): void
	{
		$uid = $this->upload('e2e-save-photo.png', 'image/png');

		$response = $this->makeRequest('POST', "/panel/media/{$uid}", [
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'HX-Request' => 'true'],
			'body' => http_build_query([
				'meta' => [
					'alt' => ['en' => 'A single pixel', 'de' => 'Ein Pixel'],
					'caption' => ['en' => ''],
					'attribution' => ' Studio ',
					'focal' => ['x' => '0.25', 'y' => '0.75'],
				],
			]),
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists('//span[@class="cms-media-detail-saved"]', $html);
		$this->assertHtmlNodeExists('//input[@name="meta[alt][de]"][@value="Ein Pixel"]', $html);
		$meta = json_decode(
			(string) $this->db()->execute(
				'SELECT meta FROM cms.assets WHERE uid = :uid',
				['uid' => $uid],
			)->one()['meta'],
			true,
		);
		$this->assertEquals(['en' => 'A single pixel', 'de' => 'Ein Pixel'], $meta['alt']);
		$this->assertSame('Studio', $meta['attribution']);
		$this->assertEquals(['x' => 0.25, 'y' => 0.75], $meta['focal']);
		$this->assertArrayNotHasKey('caption', $meta);
	}

	public function testThePlainDetailFormCanBeSavedAgain(): void
	{
		$uid = $this->upload('e2e-save-plain-photo.png', 'image/png');
		$this->createTestUser(['uid' => 'media-session-user', 'username' => 'media-session']);
		$this->makeRequest('POST', '/panel/login', [
			'authToken' => '',
			'body' => ['login' => 'media-session', 'password' => 'password', 'rememberme' => false],
		]);
		$token = $this->csrfToken();

		foreach (['First pixel', 'Second pixel'] as $alt) {
			$response = $this->makeRequest('POST', "/panel/media/{$uid}", [
				'authToken' => '',
				'csrf' => false,
				'form' => ['_token' => $token, 'meta' => ['alt' => ['en' => $alt]]],
			]);

			$this->assertResponseOk($response);
			preg_match('/name="_token" value="([^"]*)"/', $this->getHtmlResponse($response), $field);
			$token = $field[1] ?? '';
		}

		$meta = json_decode(
			(string) $this->db()->execute(
				'SELECT meta FROM cms.assets WHERE uid = :uid',
				['uid' => $uid],
			)->one()['meta'],
			true,
		);
		$this->assertSame('Second pixel', $meta['alt']['en']);
	}

	public function testReplacingAFileKeepsItsUidAndTexts(): void
	{
		$uid = $this->upload('e2e-replace-old.png', 'image/png');
		$this->makeRequest('POST', "/panel/media/{$uid}", [
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'HX-Request' => 'true'],
			'body' => http_build_query(['meta' => ['alt' => ['en' => 'Stays']]]),
		]);
		$shard = substr($uid, 0, 2);
		$cacheDir = "{$this->publicDir}/cache/{$shard}/{$uid}";
		mkdir($cacheDir, 0o755, true);
		file_put_contents("{$cacheDir}/old-rendition.png", 'rendition');
		$oldFile = "{$this->publicDir}/assets/{$shard}/{$uid}/e2e-replace-old.png";
		$this->assertFileExists($oldFile);
		$image = imagecreatetruecolor(5, 3);
		ob_start();
		imagejpeg($image);
		$jpeg = (string) ob_get_clean();

		$json = $this->getJsonResponse($this->makeRequest('POST', "/panel/media/{$uid}/replace", [
			'files' => ['file' => $this->uploadedFile($jpeg, 'New Photo.jpg', 'image/jpeg')],
		]));

		$this->assertTrue($json['ok']);
		$row = $this->db()->execute('SELECT * FROM cms.assets WHERE uid = :uid', ['uid' => $uid])->one();
		$this->assertSame('New Photo.jpg', $row['filename']);
		$this->assertSame('image/jpeg', $row['mime']);
		$this->assertSame([5, 3], [$row['width'], $row['height']]);
		$this->assertSame(hash('sha256', $jpeg), $row['hash']);
		$this->assertSame('Stays', json_decode($row['meta'], true)['alt']['en']);
		$this->assertSame($jpeg, file_get_contents("{$this->publicDir}/assets/{$row['key']}"));
		$this->assertFileDoesNotExist($oldFile);
		$this->assertDirectoryDoesNotExist($cacheDir);
	}

	public function testReplacingWithTheSameNameMovesTheFileToANewAddress(): void
	{
		$uid = $this->upload('e2e-replace-same.png', 'image/png');
		$before = (string) $this->db()->execute('SELECT key FROM cms.assets WHERE uid = :uid', [
			'uid' => $uid,
		])->one()['key'];
		$other = imagecreatetruecolor(7, 7);
		ob_start();
		imagepng($other);
		$png = (string) ob_get_clean();

		$json = $this->getJsonResponse($this->makeRequest('POST', "/panel/media/{$uid}/replace", [
			'files' => ['file' => $this->uploadedFile($png, 'e2e-replace-same.png', 'image/png')],
		]));

		$this->assertTrue($json['ok']);
		$after = (string) $this->db()->execute('SELECT key FROM cms.assets WHERE uid = :uid', [
			'uid' => $uid,
		])->one()['key'];
		$this->assertNotSame($before, $after);
		$this->assertStringEndsWith('.png', $after);
		$this->assertFileExists("{$this->publicDir}/assets/{$after}");
		$this->assertFileDoesNotExist("{$this->publicDir}/assets/{$before}");
	}

	public function testAFileIsOnlyReplacedByOneOfItsKind(): void
	{
		$uid = $this->upload('e2e-replace-kind.png', 'image/png');

		$response = $this->makeRequest('POST', "/panel/media/{$uid}/replace", [
			'files' => ['file' => $this->uploadedFile("%PDF-1.4\n%%EOF\n", 'notes.pdf', 'application/pdf')],
		]);

		$this->assertSame(400, $response->getStatusCode());
		$this->assertFalse($this->getJsonResponse($response)['ok']);
		$row = $this->db()->execute('SELECT filename FROM cms.assets WHERE uid = :uid', ['uid' => $uid])->one();
		$this->assertSame('e2e-replace-kind.png', $row['filename']);
	}

	public function testDeletingSeveralSaysHowItWent(): void
	{
		$gone = $this->upload('e2e-many-gone.png', 'image/png');
		$used = $this->upload('e2e-many-used.png', 'image/png');
		$this->db()->execute(
			"INSERT INTO cms.asset_references (owner_type, owner_uid, asset_uid) VALUES ('node', 'an-owner', :uid)",
			['uid' => $used],
		)->run();

		$json = $this->getJsonResponse($this->makeRequest('POST', '/panel/media/delete-many', [
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
			'body' => http_build_query(['uids' => [$gone, $used]]),
		]));

		$this->assertSame(['ok' => true, 'deleted' => 1, 'kept' => 1], $json);
		$this->assertNull(
			$this->db()->execute('SELECT uid FROM cms.assets WHERE uid = :uid', ['uid' => $gone])->first(),
		);
	}

	public function testTheListingFiltersByStatus(): void
	{
		$used = $this->upload('e2e-status-used.png', 'image/png');
		$unused = $this->upload('e2e-status-unused.png', 'image/png');
		$this->db()->execute(
			"INSERT INTO cms.asset_references (owner_type, owner_uid, asset_uid) VALUES ('node', 'an-owner', :uid)",
			['uid' => $used],
		)->run();

		$html = $this->html('/panel/media', ['status' => 'unused']);

		$this->assertHtmlNodeExists("//a[@data-media-tile='{$unused}']", $html);
		$this->assertHtmlNodeMissing("//a[@data-media-tile='{$used}']", $html);
		$this->assertHtmlNodeExists('//input[@name="status"][@value="unused"][@checked]', $html);
	}

	public function testDeletingReturnsToTheListingOrNamesWhatStillUsesTheFile(): void
	{
		$gone = $this->upload('e2e-delete-page-gone.png', 'image/png');
		$used = $this->upload('e2e-delete-page-used.png', 'image/png');
		$shard = substr($gone, 0, 2);
		$assetDir = "{$this->publicDir}/assets/{$shard}/{$gone}";
		$cacheDir = "{$this->publicDir}/cache/{$shard}/{$gone}";
		mkdir($cacheDir, 0o755, true);
		file_put_contents("{$cacheDir}/e2e-delete-page-gone-thumb.png", 'rendition');
		$this->assertDirectoryExists($assetDir);
		$this->db()->execute(
			"INSERT INTO cms.asset_references (owner_type, owner_uid, asset_uid)
			VALUES ('node', 'e2e-media-page-owner', :uid)",
			['uid' => $used],
		)->run();

		$deleted = $this->makeRequest('POST', "/panel/media/{$gone}/delete", [
			'query' => ['kind' => 'image', 'file' => $gone],
			'headers' => ['HX-Request' => 'true'],
		]);

		$this->assertResponseOk($deleted);
		$this->assertSame(
			['path' => '/panel/media?kind=image', 'target' => '#main'],
			json_decode($deleted->getHeaderLine('HX-Location'), true),
		);
		$this->assertSame(
			[],
			$this->db()->execute(
				'SELECT 1 FROM cms.assets WHERE uid = :uid',
				['uid' => $gone],
			)->all(),
		);
		$this->assertDirectoryDoesNotExist($assetDir);
		$this->assertDirectoryDoesNotExist($cacheDir);

		$blocked = $this->makeRequest('POST', "/panel/media/{$used}/delete", [
			'headers' => ['HX-Request' => 'true'],
		]);

		$this->assertResponseOk($blocked);
		$html = $this->getHtmlResponse($blocked);
		$this->assertHtmlNodeExists(
			'//div[@class="cms-media-detail-blocked"]//li[contains(., "e2e-media-page-owner")]',
			$html,
		);
		$this->assertNotEmpty(
			$this->db()->execute('SELECT 1 FROM cms.assets WHERE uid = :uid', ['uid' => $used])->all(),
		);

		$plain = $this->makeRequest('POST', '/panel/media/nope-no-such-uid/delete');
		$this->assertSame(404, $plain->getStatusCode());
	}

	public function testTheInspectorArrivesInItsRememberedState(): void
	{
		$html = $this->html('/panel/media', [], [], ['cosray_panel' => 'inspector=collapsed']);

		$this->assertHtmlNodeExists('//aside[@class="cms-inspector"][@data-collapsed]', $html);
	}

	public function testMediaPageRequiresAuthentication(): void
	{
		$response = $this->makeRequest('GET', '/panel/media', ['authToken' => '']);

		$this->assertSame(303, $response->getStatusCode());
		$this->assertStringStartsWith('/panel/login', $response->getHeaderLine('Location'));
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, string> $headers
	 * @param array<string, string> $cookies
	 */
	private function html(string $path, array $query = [], array $headers = [], array $cookies = []): string
	{
		$response = $this->makeRequest('GET', $path, array_filter([
			'query' => $query,
			'headers' => $headers,
			'cookies' => $cookies,
		]));
		$this->assertResponseOk($response);

		return $this->getHtmlResponse($response);
	}

	private function upload(string $filename, string $mediaType, string $kind = 'image'): string
	{
		$json = $this->getJsonResponse($this->makeRequest('POST', "/panel/upload/{$kind}", [
			'files' => ['file' => $this->uploadedFile($this->contents($filename, $mediaType), $filename, $mediaType)],
		]));
		$this->assertTrue($json['ok'], (string) ($json['error'] ?? ''));

		return (string) $json['uid'];
	}

	/** Distinct bytes per file: the catalog dedupes uploads by content hash. */
	private function contents(string $filename, string $mediaType): string
	{
		if ($mediaType === 'application/pdf') {
			return "%PDF-1.4\n% {$filename}\n%%EOF\n";
		}

		$image = imagecreatetruecolor(1, 1);
		imagesetpixel($image, 0, 0, crc32($filename) & 0xffffff);
		ob_start();
		imagepng($image);

		return (string) ob_get_clean();
	}

	private function uploadedFile(string $contents, string $filename, string $mediaType): UploadedFileInterface
	{
		$stream = $this->factory()->streamFactory()->createStream($contents);

		return $this->factory()->uploadedFile($stream, strlen($contents), UPLOAD_ERR_OK, $filename, $mediaType);
	}

	private function removeDir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}

		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach ($files as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}

		rmdir($dir);
	}
}
