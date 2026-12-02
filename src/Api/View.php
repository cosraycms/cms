<?php

declare(strict_types=1);

namespace Cosray\Api;

/** The forms a node's values come in. */
enum View: string
{
	/** Resolved for the locale, through its fallbacks. */
	case Resolved = 'resolved';

	/** Resolved, with every translated value by locale and without fallbacks. */
	case Locales = 'locales';

	/** The stored values, in the shape writes accept. */
	case Source = 'source';
}
