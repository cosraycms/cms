<?php

declare(strict_types=1);

namespace Cosray\Api\Controller;

use Celema\Core\Exception\HttpBadRequest;
use Celema\Core\Exception\HttpConflict;
use Celema\Core\Exception\HttpForbidden;
use Celema\Core\Exception\HttpNotFound;
use Celema\Core\Exception\HttpUnauthorized;
use Celema\Core\Request;
use Celema\Quma\Exception\DataError;
use Cosray\Api\NodeQuery;
use Cosray\Api\Responses;
use Cosray\Api\Writer;
use Cosray\Cms;
use Cosray\Config;
use Cosray\Context;
use Cosray\Exception\ParserException;
use Cosray\Node\Factory;
use Cosray\Node\Wrapper;
use Cosray\Panel\EmbedSessions;
use Cosray\Security\NodeAccess;
use Cosray\Security\Policy;
use Cosray\User;
use Cosray\Users;
use JsonException;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Hands a user over from another application, given the user's API token.
 * `edit` or `create` open an embedded editor for a frame, in a session of
 * its own that needs no cookie, for a user with the permission `embed` or
 * `panel`; otherwise the link signs a panel user in to the panel, at `next`
 * if given, within five minutes and once.
 */
final class Handoff
{
	public const int LIFETIME = 300;

	public function __construct(
		private readonly Responses $responses,
		private readonly NodeAccess $access,
	) {}

	public function create(
		Request $request,
		Users $users,
		Policy $policy,
		Config $config,
		Context $context,
		Cms $cms,
		Writer $writer,
	): Response {
		$user = $request->get('user', null);

		if (!$user instanceof User) {
			throw new HttpUnauthorized($request, payload: ['message' => 'A handoff needs the token of a panel user.']);
		}

		if (!EmbedSessions::permits($policy, $user)) {
			throw new HttpForbidden($request, payload: [
				'message' => 'The token\'s user may use neither the panel nor an embedded editor.',
			]);
		}

		$body = $this->body($request);

		if (count(array_intersect(['next', 'edit', 'create'], array_keys($body))) > 1) {
			throw new HttpBadRequest($request, payload: ['message' => 'Send one of `next`, `edit` and `create`.']);
		}

		$embeds = array_key_exists('edit', $body) || array_key_exists('create', $body);

		if (!$embeds && !$policy->permits($user, 'panel')) {
			throw new HttpForbidden($request, payload: [
				'message' => 'The token\'s user may only edit embedded: send `edit` or `create`.',
			]);
		}

		// A browser opens the link, not the server that asks for it, which may
		// reach the API under another address than browsers reach the panel.
		$origin = $config->app->url ?? $context->origin();

		if ($embeds) {
			if ($config->panel->embed === []) {
				throw new HttpBadRequest($request, payload: [
					'message' => 'No application may frame the panel: `panel.embed` lists no origins.',
				]);
			}

			$within = self::within($request, $body, $cms);
			$scope = array_key_exists('edit', $body)
				? $this->editing($request, $body, $user, $context, $cms, $within)
				: $this->creating($request, $body, $user, $context, $cms, $writer);
			$key = new EmbedSessions($config)->open($user, [
				...$scope,
				'library' => self::library($request, $body),
				'pages' => self::pages($request, $body),
				'within' => $within,
				'close' => self::close($request, $body),
				'fit' => self::fit($request, $body),
				'scheme' => self::scheme($request, $body),
				'publish' => self::publish($request, $body),
				'title' => self::title($request, $body),
			]);
			$path = $scope['node'] !== null
				? '/node/' . rawurlencode($scope['node'])
				: '/node/create/' . rawurlencode((string) $scope['type']);
			$locale = $this->locale($request, $body, $context, $scope['locales']);

			if ($locale !== null) {
				$path .= '?locale=' . rawurlencode($locale);
			}

			return $this->responses->json([
				'url' => $origin . $config->panel->url . '/~' . $key . $path,
				'expires' => self::expires(EmbedSessions::OPEN),
			], 201);
		}

		$next = $this->next($request, $body);
		$url = $origin . $config->panel->url . '/handoff/' . $users->createOneTimeToken($user->id);

		if ($next !== null) {
			$url .= '?' . http_build_query(['next' => $config->panel->url . $next], '', '&', PHP_QUERY_RFC3986);
		}

		return $this->responses->json(['url' => $url, 'expires' => self::expires(self::LIFETIME)], 201);
	}

	/**
	 * @param array<array-key, mixed> $body
	 * @param ?array<array-key, mixed> $within
	 * @return array{node: string, type: null, fields: ?list<string>, locales: ?list<string>, content: array{}}
	 */
	private function editing(
		Request $request,
		array $body,
		User $user,
		Context $context,
		Cms $cms,
		?array $within,
	): array {
		$uid = $body['edit'];

		if (!is_string($uid) || $uid === '') {
			throw new HttpBadRequest($request, payload: ['message' => '`edit` names the uid of a node.']);
		}

		$node = $cms->node->byUid($uid, published: null);

		// A node outside `within` is as unknown as one the user may not read.
		if (
			$node === null
			|| !$this->access->reads($user, $node)
			|| $within !== null
			&& !self::matches($request, $cms, $uid, $within)
		) {
			throw new HttpNotFound($request, payload: ['message' => "There is no node '{$uid}'."]);
		}

		$inner = Wrapper::unwrap($node);

		if (!$this->access->allows($user, NodeAccess::CHANGE, $inner::class)) {
			throw new HttpForbidden($request, payload: ['message' => 'The token\'s user may not change this node.']);
		}

		if ((bool) Factory::meta($inner, 'locked')) {
			throw new HttpConflict($request, payload: ['message' => 'The node is locked.']);
		}

		return [
			'node' => $uid,
			'type' => null,
			'fields' => $this->fields($request, $body, Factory::fieldNamesFor($inner)),
			'locales' => $this->locales($request, $body, $context),
			'content' => [],
		];
	}

	/**
	 * @param array<array-key, mixed> $body
	 * @return array{node: null, type: string, fields: ?list<string>, locales: ?list<string>, content: array<string, mixed>}
	 */
	private function creating(
		Request $request,
		array $body,
		User $user,
		Context $context,
		Cms $cms,
		Writer $writer,
	): array {
		$type = $body['create'];
		$registered = $this->access->registered();

		if (!is_string($type) || !isset($registered[$type])) {
			throw new HttpBadRequest($request, payload: ['message' => '`create` names a known node type.']);
		}

		$class = $registered[$type];

		if (!$this->access->allows($user, NodeAccess::CREATE, $class)) {
			throw new HttpForbidden($request, payload: [
				'message' => 'The token\'s user may not create nodes of this type.',
			]);
		}

		$content = $body['content'] ?? [];

		if (!is_array($content) || $content !== [] && array_is_list($content)) {
			throw new HttpBadRequest($request, payload: ['message' => '`content` is an object of fields.']);
		}

		$blueprint = $cms->nodeFactory()->blueprint($class, $context, $cms);

		return [
			'node' => null,
			'type' => $type,
			'fields' => $this->fields($request, $body, Factory::fieldNamesFor($blueprint)),
			'locales' => $this->locales($request, $body, $context),
			'content' => $writer->prefill($class, $content),
		];
	}

	/**
	 * @param array<array-key, mixed> $body
	 * @param list<string> $known
	 * @return ?list<string>
	 */
	private function fields(Request $request, array $body, array $known): ?array
	{
		$fields = self::names($request, $body, 'fields');
		$unknown = $fields === null ? [] : array_diff($fields, $known);

		if ($unknown !== []) {
			throw new HttpBadRequest($request, payload: [
				'message' => 'The node type has no field ' . implode(', ', $unknown) . '.',
			]);
		}

		return $fields;
	}

	/**
	 * @param array<array-key, mixed> $body
	 * @return ?list<string>
	 */
	private function locales(Request $request, array $body, Context $context): ?array
	{
		$locales = self::names($request, $body, 'locales');
		$unknown = $locales === null
			? []
			: array_filter($locales, static fn(string $id): bool => !$context->locales()->exists($id));

		if ($unknown !== []) {
			throw new HttpBadRequest($request, payload: [
				'message' => 'There is no locale ' . implode(', ', $unknown) . '.',
			]);
		}

		return $locales;
	}

	/**
	 * The content locale the editor opens in, one of those it shows.
	 *
	 * @param array<array-key, mixed> $body
	 * @param ?list<string> $locales
	 */
	private function locale(Request $request, array $body, Context $context, ?array $locales): ?string
	{
		$locale = $body['locale'] ?? null;

		if ($locale === null) {
			return null;
		}

		if (
			!is_string($locale)
			|| ($locales === null ? !$context->locales()->exists($locale) : !in_array($locale, $locales, true))
		) {
			throw new HttpBadRequest($request, payload: [
				'message' => '`locale` names one of the locales the editor shows.',
			]);
		}

		return $locale;
	}

	/**
	 * The filter on the nodes the session reads, or null when the body
	 * leaves it out. Compiling it tells a malformed one before a frame opens.
	 *
	 * @param array<array-key, mixed> $body
	 * @return ?array<array-key, mixed>
	 */
	private static function within(Request $request, array $body, Cms $cms): ?array
	{
		$within = $body['within'] ?? null;

		if ($within === null) {
			return null;
		}

		// An empty filter would limit nothing, where its sender meant to limit.
		if (!is_array($within) || $within === [] || array_is_list($within)) {
			throw new HttpBadRequest($request, payload: ['message' => '`within` is a filter, an object with members.']);
		}

		try {
			$cms->nodes()->match($within, NodeQuery::BUILTINS);
		} catch (ParserException $e) {
			throw new HttpBadRequest($request, payload: ['message' => $e->getMessage()], previous: $e);
		}

		return $within;
	}

	/** @param array<array-key, mixed> $within */
	private static function matches(Request $request, Cms $cms, string $uid, array $within): bool
	{
		try {
			return $cms
				->nodes()
				->published(null)
				->hidden(null)
				->only($uid)
				->match($within, NodeQuery::BUILTINS)
				->count() > 0;
		} catch (DataError $e) {
			throw new HttpBadRequest(
				$request,
				payload: ['message' => '`within` does not fit the stored values.'],
				previous: $e,
			);
		}
	}

	/**
	 * Whether the editor browses the media library, which it does unless the
	 * body says `false`. A string is kept free for a part of the library.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private static function library(Request $request, array $body): bool
	{
		$library = $body['library'] ?? true;

		if (!is_bool($library)) {
			throw new HttpBadRequest($request, payload: ['message' => '`library` is true or false.']);
		}

		return $library;
	}

	/**
	 * Whether the editor links to pages, which it does unless the body says
	 * `false`: an application whose nodes are no pages its readers reach
	 * turns them off.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private static function pages(Request $request, array $body): bool
	{
		$pages = $body['pages'] ?? true;

		if (!is_bool($pages)) {
			throw new HttpBadRequest($request, payload: ['message' => '`pages` is true or false.']);
		}

		return $pages;
	}

	/**
	 * Whether a save publishes the node, as it does unless the body says
	 * `false` for an application that publishes through the API itself.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private static function publish(Request $request, array $body): bool
	{
		$publish = $body['publish'] ?? true;

		if (!is_bool($publish)) {
			throw new HttpBadRequest($request, payload: ['message' => '`publish` is true or false.']);
		}

		return $publish;
	}

	/**
	 * What the editor's head calls the node, as the application names what
	 * its user edits, or null for the node's own title.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private static function title(Request $request, array $body): ?string
	{
		$title = $body['title'] ?? null;

		if ($title !== null && (!is_string($title) || trim($title) === '')) {
			throw new HttpBadRequest($request, payload: ['message' => '`title` is a text.']);
		}

		return $title === null ? null : trim($title);
	}

	/**
	 * Whether the editor offers to save and close, for a host that closes its
	 * frame once told so. It does not unless the body says `true`.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private static function close(Request $request, array $body): bool
	{
		$close = $body['close'] ?? false;

		if (!is_bool($close)) {
			throw new HttpBadRequest($request, payload: ['message' => '`close` is true or false.']);
		}

		return $close;
	}

	/**
	 * Whether the host sizes its frame to the height the editor reports. It
	 * does not unless the body says `true`.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private static function fit(Request $request, array $body): bool
	{
		$fit = $body['fit'] ?? false;

		if (!is_bool($fit)) {
			throw new HttpBadRequest($request, payload: ['message' => '`fit` is true or false.']);
		}

		return $fit;
	}

	/**
	 * The colour scheme of the application around the frame, `light` or
	 * `dark`, or null to follow the system's.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private static function scheme(Request $request, array $body): ?string
	{
		$scheme = $body['scheme'] ?? null;

		if ($scheme !== null && !in_array($scheme, ['light', 'dark'], true)) {
			throw new HttpBadRequest($request, payload: ['message' => '`scheme` is light or dark.']);
		}

		return $scheme;
	}

	/**
	 * A list of names, or null when the body leaves it out.
	 *
	 * @param array<array-key, mixed> $body
	 * @return ?list<string>
	 */
	private static function names(Request $request, array $body, string $member): ?array
	{
		$names = $body[$member] ?? null;

		if ($names === null) {
			return null;
		}

		if (
			!is_array($names)
			|| !array_is_list($names)
			|| $names === []
			|| !array_all($names, static fn(mixed $name): bool => is_string($name))
		) {
			throw new HttpBadRequest($request, payload: ['message' => "`{$member}` is a list of names."]);
		}

		/** @var list<string> $names */
		return array_values(array_unique($names));
	}

	/**
	 * The panel path to open, relative to the panel, like `/node/abc`.
	 *
	 * @param array<array-key, mixed> $body
	 */
	private function next(Request $request, array $body): ?string
	{
		$next = $body['next'] ?? null;

		if ($next !== null && (!is_string($next) || !str_starts_with($next, '/') || str_starts_with($next, '//'))) {
			throw new HttpBadRequest($request, payload: [
				'message' => '`next` is a path inside the panel, like /node/abc.',
			]);
		}

		return $next;
	}

	/** @return array<array-key, mixed> */
	private function body(Request $request): array
	{
		$body = (string) $request->body();

		if (trim($body) === '') {
			return [];
		}

		try {
			$data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new HttpBadRequest($request, payload: ['message' => 'The body is not valid JSON.']);
		}

		if (!is_array($data) || $data !== [] && array_is_list($data)) {
			throw new HttpBadRequest($request, payload: ['message' => 'The body is a JSON object.']);
		}

		return $data;
	}

	private static function expires(int $seconds): string
	{
		return gmdate('Y-m-d\TH:i:s\Z', time() + $seconds);
	}
}
