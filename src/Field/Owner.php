<?php

declare(strict_types=1);

namespace Cosray\Field;

use Closure;
use Cosray\Assets\Repository;
use Cosray\Config;
use Cosray\Locale;
use Cosray\Locales;
use Cosray\Node\UrlPaths;

interface Owner
{
	public function uid(): string;

	public function locale(): Locale;

	public function defaultLocale(): Locale;

	public function locales(): Locales;

	/**
	 * The locales the request reads and writes, see Context::selected().
	 * A required value is needed in their default locale.
	 */
	public function selected(): Locales;

	/** Runs the callback with values resolving in another locale. */
	public function withLocale(Locale $locale, Closure $callback): mixed;

	public function origin(): string;

	public function config(): Config;

	public function assets(): Repository;

	public function paths(): UrlPaths;

	/**
	 * Builds a new object for the request this owner is rendered in, the
	 * way Context::create() does, for example a block type.
	 *
	 * @template T of object
	 * @param class-string<T> $class
	 * @param array<string, object> $types
	 * @return T
	 */
	public function create(string $class, array $types = []): object;
}
