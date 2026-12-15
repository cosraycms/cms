<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Cosray\Actor;
use Cosray\Assets\Ingest;
use Cosray\Config;
use Cosray\Exception\IngestError;
use Cosray\Exception\RuntimeException;
use Cosray\Tests\IntegrationTestCase;
use Cosray\Tests\Unit\AssetDimensionsTest;
use Nyholm\Psr7\Factory\Psr17Factory;

/**
 * @internal
 *
 * @coversNothing
 */
final class AssetsIngestTest extends IntegrationTestCase
{
	private string $dir;

	protected function setUp(): void
	{
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/cosray-ingest-' . bin2hex(random_bytes(4));
		mkdir("{$this->dir}/assets", 0o755, true);
	}

	protected function tearDown(): void
	{
		$this->removeDir($this->dir);
		parent::tearDown();
	}

	private function ingest(): Ingest
	{
		return new Ingest($this->ingestConfig(), $this->db());
	}

	private function ingestConfig(): Config
	{
		return $this->config(['path.public' => $this->dir]);
	}

	private function locatedJpeg(): string
	{
		ob_start();
		imagejpeg(imagecreatetruecolor(4, 2));
		$jpeg = (string) ob_get_clean();
		$xmp = '<rdf:Description exif:GPSLatitude="49,53.1N"/>';

		return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($xmp) + 2) . $xmp . substr($jpeg, 2);
	}

	private function pngBytes(): string
	{
		$image = imagecreatetruecolor(3, 2);
		ob_start();
		imagepng($image);

		return (string) ob_get_clean();
	}

	public function testIngestsBytesWithoutRequestOrSession(): void
	{
		$result = $this->ingest()->ingest($this->pngBytes(), 'tiny.png', 'image');

		$this->assertTrue($result->created);

		$row = $this->db()->execute(
			'SELECT filename, mime, width, height, creator, meta FROM cms.assets WHERE uid = :uid',
			['uid' => $result->uid()],
		)->one();

		$this->assertSame('tiny.png', $row['filename']);
		$this->assertSame('image/png', $row['mime']);
		$this->assertSame(3, $row['width']);
		$this->assertSame(2, $row['height']);
		$this->assertSame(1, (int) $row['creator']);
		$this->assertSame('{}', (string) $row['meta']);
		$this->assertFileExists("{$this->dir}/assets/{$result->row['key']}");
	}

	public function testStoresARotatedPhotosDimensionsAsDelivered(): void
	{
		$result = $this->ingest()->ingest(AssetDimensionsTest::jpeg(30, 20, 6), 'phone.jpg', 'image');

		$this->assertSame([20, 30], $this->stored($result->uid()));
	}

	/** @return array{mixed, mixed} */
	private function stored(string $uid): array
	{
		$row = $this->db()->execute('SELECT width, height FROM cms.assets WHERE uid = :uid', ['uid' => $uid])->one();

		return [$row['width'], $row['height']];
	}

	public function testDeduplicatesByHash(): void
	{
		$ingest = $this->ingest();
		$first = $ingest->ingest($this->pngBytes(), 'one.png', 'image');
		$second = $ingest->ingest($this->pngBytes(), 'two.png', 'image');

		$this->assertTrue($first->created);
		$this->assertFalse($second->created);
		$this->assertSame($first->uid(), $second->uid());

		$count = $this->db()->execute(
			'SELECT count(*) AS n FROM cms.assets WHERE uid = :uid',
			['uid' => $first->uid()],
		)->one();

		$this->assertSame(1, (int) $count['n']);
	}

	public function testAPhotoLosesItsLocationBeforeItIsStored(): void
	{
		$photo = $this->locatedJpeg();
		$this->assertStringContainsString('49,53.1N', $photo);

		$result = $this->ingest()->ingest($photo, 'photo.jpg', 'image');
		$stored = (string) file_get_contents("{$this->dir}/assets/{$result->row['key']}");

		$this->assertStringNotContainsString('49,53.1N', $stored);
		$this->assertSame(hash('sha256', $stored), $result->row['hash']);
		$this->assertTrue($this->ingest()->ingest($photo, 'again.jpg', 'image')->created === false);
	}

	public function testAVideoLimitOfItsOwn(): void
	{
		$config = $this->config([
			'path.public' => $this->dir,
			'upload.maxsize' => 10,
			'upload.maxsize.video' => 1000,
		]);
		$ingest = new Ingest($config, $this->db());
		$mp4 = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" . str_repeat("\0", 80);

		$this->assertTrue($ingest->ingest($mp4, 'clip.mp4', 'video')->created);

		$this->expectException(IngestError::class);
		$ingest->ingest($this->pngBytes(), 'pic.png', 'image');
	}

	public function testALargeUploadDoesNotGoThroughMemory(): void
	{
		$path = "{$this->dir}/large-upload.mp4";
		$bytes = 64 * 1024 * 1024;
		file_put_contents($path, "\0\0\0\x18ftypmp42\0\0\0\0mp42isom");
		$handle = fopen($path, 'ab');
		ftruncate($handle, $bytes);
		fclose($handle);
		$factory = new \Nyholm\Psr7\Factory\Psr17Factory();
		$upload = $factory->createUploadedFile(
			$factory->createStreamFromFile($path),
			$bytes,
			UPLOAD_ERR_OK,
			'Large.mp4',
			'video/mp4',
		);

		memory_reset_peak_usage();
		$before = memory_get_usage();
		$result = $this->ingest()->ingestUpload($upload, 'video');
		$used = memory_get_peak_usage() - $before;

		$this->assertLessThan($bytes / 2, $used, (string) $used);
		$this->assertSame($bytes, filesize("{$this->dir}/assets/{$result->row['key']}"));
		$this->assertSame($bytes, $result->row['bytes']);
		$this->assertSame(hash_file('sha256', $path), $result->row['hash']);
		$this->assertTrue($this->ingest()->ingestUpload($upload, 'video')->created === false);
	}

	public function testAnUnreadableUploadIsNotMistakenForAnUnsupportedType(): void
	{
		$path = "{$this->dir}/upload.pdf";
		$bytes = file_put_contents($path, "%PDF-1.4\n%%EOF\n");
		$factory = new Psr17Factory();
		$upload = $factory->createUploadedFile(
			$factory->createStreamFromFile($path),
			$bytes,
			UPLOAD_ERR_OK,
			'file.pdf',
		);
		chmod($path, 0o000);

		if (is_readable($path)) {
			$this->markTestSkipped('This user can read files regardless of permissions.');
		}

		$this->throws(RuntimeException::class, 'Could not determine the uploaded file type');
		set_error_handler(static fn(): bool => true, E_WARNING);

		try {
			$this->ingest()->ingestUpload($upload, 'file');
		} finally {
			restore_error_handler();
		}
	}

	public function testAStreamedReplacementStoresTheNewFilesSizeAndHash(): void
	{
		$ingest = $this->ingest();
		$asset = $ingest->ingest("%PDF-1.4\n%%EOF\n", 'file.pdf', 'file');
		$path = "{$this->dir}/replacement.pdf";
		$contents = "%PDF-1.4\n% new contents\n%%EOF\n";
		file_put_contents($path, $contents);
		$factory = new Psr17Factory();
		$upload = $factory->createUploadedFile(
			$factory->createStreamFromFile($path),
			strlen($contents),
			UPLOAD_ERR_OK,
			'file.pdf',
		);

		$ingest->replace($asset->row, $upload);
		$row = $this->db()->assets->byUid(['uid' => $asset->uid()])->one();

		$this->assertSame(strlen($contents), $row['bytes']);
		$this->assertSame(hash('sha256', $contents), $row['hash']);
		$this->assertSame($contents, file_get_contents("{$this->dir}/assets/{$row['key']}"));
	}

	public function testAnImageUploadFromAFileStillLosesItsLocation(): void
	{
		$path = "{$this->dir}/located.jpg";
		file_put_contents($path, $this->locatedJpeg());
		$factory = new \Nyholm\Psr7\Factory\Psr17Factory();
		$upload = $factory->createUploadedFile(
			$factory->createStreamFromFile($path),
			(int) filesize($path),
			UPLOAD_ERR_OK,
			'Located.jpg',
			'image/jpeg',
		);

		$result = $this->ingest()->ingestUpload($upload, 'image');

		$this->assertStringNotContainsString(
			'49,53.1N',
			(string) file_get_contents("{$this->dir}/assets/{$result->row['key']}"),
		);
	}

	public function testStoresInitialMetaAndActor(): void
	{
		$result = $this->ingest()->ingest(
			$this->pngBytes(),
			'meta.png',
			'image',
			new Actor(1),
			['alt' => ['de' => 'Ein Bild']],
		);

		$row = $this->db()->execute(
			'SELECT meta FROM cms.assets WHERE uid = :uid',
			['uid' => $result->uid()],
		)->one();

		$this->assertSame(['alt' => ['de' => 'Ein Bild']], json_decode((string) $row['meta'], true));
	}

	public function testSanitizesSvgBeforeCataloging(): void
	{
		$svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect/></svg>';
		$result = $this->ingest()->ingest($svg, 'icon.svg', 'image');

		$stored = (string) file_get_contents("{$this->dir}/assets/{$result->row['key']}");

		$this->assertStringNotContainsString('<script', $stored);
		$this->assertStringContainsString('<rect', $stored);
	}

	public function testSanitizesSvgDetectedUnderAnotherExtension(): void
	{
		$ingest = new Ingest(
			$this->config([
				'path.public' => $this->dir,
				'upload.mimetypes.file' => ['image/svg+xml' => ['svg', 'xml']],
			]),
			$this->db(),
		);
		$svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect/></svg>';
		$result = $ingest->ingest($svg, 'drawing.xml', 'file');

		$stored = (string) file_get_contents("{$this->dir}/assets/{$result->row['key']}");

		$this->assertStringNotContainsString('<script', $stored);
		$this->assertStringContainsString('<rect', $stored);
	}

	public function testRejectsSvgThatCannotBeSanitized(): void
	{
		$svg = '<!DOCTYPE svg [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>';

		try {
			$this->ingest()->ingest($svg, 'entities.svg', 'image');
			$this->fail('Expected an IngestError');
		} catch (IngestError $e) {
			$this->assertSame('SVG markup rejected by the sanitizer', $e->getMessage());
		}

		$this->assertEmpty(glob("{$this->dir}/assets/*/*"));
	}

	public function testRejectsDisallowedMimeType(): void
	{
		$this->throws(IngestError::class, 'File type not allowed');
		$this->ingest()->ingest('plain text', 'note.png', 'image');
	}

	public function testRejectsWrongExtension(): void
	{
		$this->throws(IngestError::class, "File extension 'gif' not allowed");
		$this->ingest()->ingest($this->pngBytes(), 'tiny.gif', 'image');
	}

	public function testRejectsEmptyFilename(): void
	{
		$this->throws(IngestError::class, 'No usable filename');
		$this->ingest()->ingest($this->pngBytes(), '../..', 'image');
	}

	public function testRejectsUnknownMediatype(): void
	{
		$this->throws(RuntimeException::class, 'Media type not supported: audio');
		$this->ingest()->ingest($this->pngBytes(), 'tiny.png', 'audio');
	}

	public function testErrorCarriesBothAudiencesMessages(): void
	{
		try {
			$this->ingest()->ingest('plain text', 'note.png', 'image');
			$this->fail('Expected IngestError');
		} catch (IngestError $e) {
			$this->assertSame('File type not allowed: text/plain', $e->getMessage());
			$this->assertSame('text/plain', $e->mime);
			// No translator is active outside a request, where verba falls back
			// to the id. The rendered message is covered through the HTTP path.
			$this->assertSame('media:disallowed-type', $e->userMessage);
		}
	}

	private function removeDir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}

		foreach (scandir($dir) ?: [] as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$path = "{$dir}/{$item}";
			is_dir($path) && !is_link($path) ? $this->removeDir($path) : unlink($path);
		}

		rmdir($dir);
	}
}
