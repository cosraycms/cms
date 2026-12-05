<?php

declare(strict_types=1);

namespace Cosray\Controller\Panel;

use Celema\Container\Container;
use Celema\Core\Factory\Factory;
use Celema\Core\Request;
use Celema\Core\Response;
use Cosray\Config;
use Cosray\Session;
use Cosray\User\Tokens as TokenStore;
use DateTimeImmutable;
use Throwable;
use ValueError;

/** The API tokens of the signed-in user, who manages only their own. */
final class Tokens extends Panel
{
	protected const string AREA = 'system';

	/** Carries a new token from its creation to the page that shows it once. */
	private const string CREATED = 'tokens.created';

	public function __construct(
		Config $config,
		Container $container,
		Request $request,
		private readonly TokenStore $tokens,
	) {
		parent::__construct($config, $container, $request);
	}

	/** @return array<string, mixed> */
	public function index(): array
	{
		$session = $this->session();
		$created = $session?->pull(self::CREATED, null);

		return $this->page(created: is_string($created) ? $created : null);
	}

	/**
	 * A created token is shown on the page a redirect leads to, so that
	 * reloading that page cannot send the form again and create another.
	 *
	 * @return array<string, mixed>|Response
	 */
	public function store(Factory $factory): array|Response
	{
		$data = $this->formData();
		$name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
		$expires = is_string($data['expires'] ?? null) ? trim($data['expires']) : '';

		try {
			$expiry = $expires === ''
				? null
				: new DateTimeImmutable($expires . ' 23:59:59', $this->timezone());
		} catch (Throwable) {
			return $this->page(error: __('tokens:error-expires'), name: $name);
		}

		try {
			$created = $this->tokens->create($this->currentUser(), $name, $this->actor(), $expiry);
		} catch (ValueError) {
			return $this->page(
				error: $expiry === null ? __('tokens:error-name') : __('tokens:error-invalid'),
				name: $name,
			);
		}

		$session = $this->session();

		if ($session === null) {
			return $this->page(created: $created['token']);
		}

		$session->set(self::CREATED, $created['token']);

		return Response::create($factory)->redirect($this->panelPath() . '/profile/tokens', 303);
	}

	public function revoke(Factory $factory, string $uid): Response
	{
		$this->tokens->revoke($this->currentUser(), $uid);

		return Response::create($factory)->redirect($this->panelPath() . '/profile/tokens', 303);
	}

	private function session(): ?Session
	{
		$session = $this->request->get('session', null);

		return $session instanceof Session && $session->active() ? $session : null;
	}

	/** @return array<string, mixed> */
	private function page(?string $created = null, ?string $error = null, string $name = ''): array
	{
		$timezone = $this->timezone();
		$date = static fn(?string $value): ?string => $value === null
			? null
			: new DateTimeImmutable($value)
				->setTimezone($timezone)
				->format('Y-m-d H:i');

		return $this->context([
			'created' => $created,
			'error' => $error,
			'name' => $name,
			'tokensUrl' => $this->panelPath() . '/profile/tokens',
			'profileUrl' => $this->panelPath() . '/profile',
			'tokens' => array_map(fn(array $entry): array => [
				'uid' => $entry['uid'],
				'name' => $entry['name'] !== '' ? $entry['name'] : __('tokens:unnamed'),
				'created' => $date($entry['created']),
				'expires' => $date($entry['expires']),
				'used' => $date($entry['used']),
				'revokeUrl' => $this->panelPath() . '/profile/tokens/' . rawurlencode($entry['uid']) . '/delete',
			], $this->tokens->list($this->currentUser())),
		]);
	}
}
