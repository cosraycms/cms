<?php

declare(strict_types=1);

namespace Cosray\References;

use Cosray\Assets\Asset;
use Cosray\Field\Field;
use Cosray\Field\Owner;
use Override;

/**
 * Production resolver backed by a field owner: assets from the
 * catalog repository, node paths from `url_paths`, locale maps
 * resolved along the owner's locale fallback chain.
 */
final class OwnerResolver implements Resolver
{
	/** @param bool $absolute whether asset URLs start with the owner's origin */
	public function __construct(
		private readonly Owner $owner,
		private readonly bool $absolute = false,
	) {}

	#[Override]
	public function asset(string $uid): ?Asset
	{
		$asset = $uid === '' ? null : $this->owner->assets()->get($uid);

		return $this->absolute ? $asset?->at($this->owner->origin()) : $asset;
	}

	#[Override]
	public function nodePath(string $uid): ?string
	{
		$map = $this->owner->paths()->map($uid);

		if ($map === []) {
			return null;
		}

		$path = $this->localize($map);

		return is_string($path) ? $path : null;
	}

	/** @param array<mixed> $map */
	#[Override]
	public function localize(array $map): mixed
	{
		$locale = $this->owner->locale();

		while ($locale) {
			if (
				($map[$locale->id] ?? null) !== null
				&& $map[$locale->id] !== ''
				&& $map[$locale->id] !== []
			) {
				return $map[$locale->id];
			}

			$locale = $locale->fallback();
		}

		return $map[Field::NEUTRAL_LOCALE] ?? null;
	}
}
