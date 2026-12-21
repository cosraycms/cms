<?php

declare(strict_types=1);

namespace Cosray\Assets;

use Cosray\Exception\RuntimeException;

class Util
{
	public static function isAnimatedGif(string $fileName): bool
	{
		// Check if the file exists
		if (!file_exists($fileName)) {
			throw new RuntimeException('File does not exist: ' . $fileName);
		}

		$fileHandle = fopen($fileName, 'rb');

		if ($fileHandle === false) {
			throw new RuntimeException('File could not be opened: ' . $fileName);
		}

		try {
			if (fread($fileHandle, 3) !== 'GIF') {
				return false;
			}

			rewind($fileHandle);
			$frameCount = 0;

			while (!feof($fileHandle)) {
				$chunk = fread($fileHandle, 1024 * 100);

				if ($chunk === false) {
					return false;
				}

				$frameCount += substr_count($chunk, "\x00\x21\xF9\x04");

				if ($frameCount > 1) {
					return true;
				}
			}

			return false;
		} finally {
			fclose($fileHandle);
		}
	}
}
