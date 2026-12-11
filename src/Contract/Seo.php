<?php

declare(strict_types=1);

namespace Cosray\Contract;

use Cosray\Seo\Meta;

/**
 * Lets a node change its search engine entry: it receives what Cosray
 * resolved from the node's SEO fields and fallbacks, and returns it changed
 * with the `with…()` methods, for example a computed title or the node's
 * schema.org data.
 *
 * @api
 */
interface Seo
{
	public function seo(Meta $meta): Meta;
}
