<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Collection;

use Cosray\Schema\Handle;
use Cosray\Schema\Label;
use Cosray\Schema\Listing;
use Cosray\Schema\Types;
use Cosray\Tests\Fixtures\Node\TestHierarchyParent;

/** A hierarchy without the child type its parents allow. */
#[
	Label('Test narrow hierarchy'),
	Handle('test-narrow-hierarchy'),
	Listing(children: true),
	Types(TestHierarchyParent::class, 'test-sortable-parent'),
]
final class TestNarrowHierarchyCollection {}
