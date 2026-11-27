<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Plugin;

use Cosray\Config;
use Cosray\Contract\PublishOption;
use Cosray\Contract\StatusNote;
use Cosray\Node\Wrapper;
use Cosray\Panel\Inspector\Section;

final class TestPublishing implements StatusNote, PublishOption
{
	public function __construct(
		private readonly Config $config,
	) {}

	public function note(Wrapper $node): ?string
	{
		if ($node->meta->type->handle !== 'test-page') {
			return null;
		}

		return $node->meta->published ? 'Goes offline tomorrow' : 'Goes online tomorrow';
	}

	public function option(Wrapper $node): ?Section
	{
		if ($node->meta->type->handle !== 'test-page') {
			return null;
		}

		return new Section(
			'test-plugin',
			'Plan to publish',
			'test-plugin:plan',
			['online' => (bool) $node->meta->published],
			rtrim($this->config->panel->path, '/') . '/test-plugin/plans/' . $node->meta->uid,
		);
	}
}
