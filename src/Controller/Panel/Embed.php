<?php

declare(strict_types=1);

namespace Cosray\Controller\Panel;

use Celema\Core\Factory\Factory;
use Celema\Core\Response;
use Cosray\Panel\Embed as EmbedScope;

/** The embedded editor's own pages, beside the editor routes it shares with the panel. */
final class Embed extends Panel
{
	/**
	 * Where a request lands whose embed session is unknown or over. The
	 * page tells the frame, which can open a new session.
	 *
	 * @return array<string, mixed>
	 */
	public function expired(): array
	{
		return $this->context(['origins' => $this->config->panel->embed]);
	}

	/**
	 * The page for what the embedded editor does not show: an address below
	 * its key that is none of the editor's, and where a page load lands that
	 * the editor refused. Its button and Escape let the frame close.
	 */
	public function unavailable(Factory $factory): Response
	{
		$scope = $this->request->get('embed', null);

		return $this->render(
			$factory,
			'embed-unavailable',
			$this->context([
				'origins' => $this->config->panel->embed,
				'uid' => $scope instanceof EmbedScope ? $scope->node : null,
			]),
			404,
		);
	}

	/** Keeps the session of an open editor alive; the session middleware did the work. */
	public function alive(Factory $factory): Response
	{
		return Response::create($factory)->status(204);
	}
}
