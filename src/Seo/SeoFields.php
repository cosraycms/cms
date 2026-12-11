<?php

declare(strict_types=1);

namespace Cosray\Seo;

use Cosray\Contract\Embedded;
use Cosray\Field\Checkbox;
use Cosray\Field\Image;
use Cosray\Field\Text;
use Cosray\Field\Textarea;
use Cosray\Schema\Description;
use Cosray\Schema\Label;
use Cosray\Schema\Limit;
use Cosray\Schema\Translate;

/**
 * The fields editors set a page's search engine entry with. A node type
 * embeds them with `#[Fieldset] protected SeoFields $seo;`, and
 * [Resolver] reads them by their flat names. Each one is optional: an
 * empty field leaves its value to the resolver's fallback.
 *
 * @api
 */
#[Label('seo:fields')]
final class SeoFields implements Embedded
{
	#[Label('seo:title'), Description('seo:title-description'), Translate]
	protected Text $seoTitle;

	#[Label('seo:description'), Description('seo:description-description'), Translate]
	protected Textarea $seoDescription;

	#[Label('seo:image'), Description('seo:image-description'), Limit(1)]
	protected Image $seoImage;

	#[Label('seo:noindex'), Description('seo:noindex-description')]
	protected Checkbox $seoNoindex;
}
