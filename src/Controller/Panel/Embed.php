<?php

declare(strict_types=1);

namespace Cosray\Controller\Panel;

use Celema\Core\Factory\Factory;
use Celema\Core\Response;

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

	/** Keeps the session of an open editor alive; the session middleware did the work. */
	public function alive(Factory $factory): Response
	{
		return Response::create($factory)->status(204);
	}
}
