<?php

declare(strict_types=1);

namespace Cosray\Controller\Panel;

use Celema\Core\Exception\HttpBadRequest;
use Celema\Core\Exception\HttpConflict;
use Celema\Core\Exception\HttpForbidden;
use Celema\Core\Exception\HttpNotFound;
use Celema\Core\Factory\Factory;
use Celema\Core\Response;
use Celema\Sire\Issue;
use Closure;
use Cosray\Api\PreviewToken;
use Cosray\Cms;
use Cosray\Collection\Listing;
use Cosray\Context;
use Cosray\Exception\NoSuchField;
use Cosray\Node\Classes;
use Cosray\Node\Duplicator;
use Cosray\Node\Edits;
use Cosray\Node\Essence;
use Cosray\Node\Factory as NodeFactory;
use Cosray\Node\History;
use Cosray\Node\History\Entry;
use Cosray\Node\Parents;
use Cosray\Node\RoutePathGenerator;
use Cosray\Node\Serializer;
use Cosray\Node\Store;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Cosray\Panel\CollectionQuery;
use Cosray\Panel\CollectionUrls;
use Cosray\Panel\Comparison;
use Cosray\Panel\Embed as EmbedScope;
use Cosray\Panel\EmbedSessions;
use Cosray\Panel\FieldNames;
use Cosray\Panel\FormPatch;
use Cosray\Panel\HistoryEntries;
use Cosray\Panel\Inspector;
use Cosray\Panel\Inspector\Section;
use Cosray\Panel\NodeStatus;
use Cosray\Panel\NodeUrls;
use Cosray\Panel\NodeVersions;
use Cosray\Panel\Publishing;
use Cosray\Panel\System;
use Cosray\Richtext\Normalizer;
use Cosray\Security\NodeAccess;
use Cosray\Session;
use Cosray\Value\Blocks as BlocksValue;
use DateTimeImmutable;
use IntlDateFormatter;
use Throwable;

/**
 * @phpstan-type AutosaveState array{
 *     url: string,
 *     base: ?int,
 *     restored: ?array{fields: list<string>, settings: list<string>},
 * }
 */
final class Editor extends Panel
{
	private const int LIMIT_DEFAULT = 50;
	private const int LIMIT_MAX = 250;
	private const int HISTORY_PAGE = 50;

	/** @return array<string, mixed> */
	public function edit(Context $context, Cms $cms, string $node): array
	{
		$this->assertInScope(node: $node);
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$serializer = new Serializer(
			$this->types(),
			$cms->nodeFactory()->uid(),
			$context->assets(),
			$context->paths(),
		);
		$data = $serializer->read(
			$nodeObj,
			NodeFactory::dataFor($nodeObj),
			NodeFactory::fieldNamesFor($nodeObj),
		);
		$autosave = null;
		$status = null;

		// An embedding application has its own idea of unsaved edits.
		if ($this->origin()['embed'] === null) {
			$saved = new Edits($context->db)->get($this->nodeId($nodeObj), $this->actor()->id);
			$status = $this->statusView($context, $cms, $data, $saved, !(bool) ($data['locked'] ?? false));

			if (!(bool) ($data['locked'] ?? false)) {
				[$data, $autosave] = $this->autosaveState($serializer, $node, $data, $saved);
			}
		}

		return $this->editorContext(
			mode: 'edit',
			node: $this->embedFields($data, $this->origin()['embed']),
			context: $context,
			generatedPaths: $this->generatedPaths($context, $nodeObj, $data),
			pathSourceFields: $this->pathSourceFields($context, $nodeObj),
			meta: $this->nodeMeta($data),
			autosave: $autosave,
			status: $status,
		);
	}

	/**
	 * Keeps the editor's unsaved edits as the user's autosave, or drops the
	 * autosave when the edits leave the node as it is stored.
	 */
	public function autosave(Context $context, Cms $cms, Factory $factory, string $node): Response
	{
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$data = $this->serializer($context, $cms)->read(
			$nodeObj,
			NodeFactory::dataFor($nodeObj),
			NodeFactory::fieldNamesFor($nodeObj),
		);
		$response = Response::create($factory);
		$kept = $this->keep($context, $nodeObj, $data, $this->formData());

		if ($kept === null) {
			return $response->json(['ok' => false])->status(422);
		}

		return $response->json(['ok' => true, 'kept' => $kept]);
	}

	/**
	 * Keeps the editor's edits as the user's autosave, without saving them,
	 * and shows the preview of the working state with them on top.
	 *
	 * @return array<string, mixed>
	 */
	public function preview(Context $context, Cms $cms, string $node): array
	{
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$data = $this->serializer($context, $cms)->read(
			$nodeObj,
			NodeFactory::dataFor($nodeObj),
			NodeFactory::fieldNamesFor($nodeObj),
		);
		$this->keep($context, $nodeObj, $data, $this->formData());
		$saved = new Edits($context->db)->get($this->nodeId($nodeObj), $this->actor()->id);

		return [
			'preview' => $this->previewPath($node, $this->actor()->id),
			'status' => $this->statusView($context, $cms, $data, $saved, true),
		];
	}

	/**
	 * Keeps the editor's edits as the user's autosave, or drops it when the
	 * edits leave the node as stored, and says which. Null when the edits
	 * cannot be kept: a truncated form would keep less than the editor shows.
	 *
	 * @param array<string, mixed> $data the stored working state
	 * @param array<array-key, mixed> $form
	 */
	private function keep(Context $context, object $node, array $data, array $form): ?bool
	{
		if (!$this->complete($form) || (bool) ($data['locked'] ?? false)) {
			return null;
		}

		$edited = $this->applyForm($data, $form);
		$edits = new Edits($context->db);
		$nodeId = $this->nodeId($node);
		$settings = $this->autosaveSettings($edited);

		if (
			Essence::same($edited['content'], $data['content'])
			&& Essence::same($settings, $this->autosaveSettings($data))
		) {
			$edits->delete($nodeId, $this->actor()->id);

			return false;
		}

		$base = $this->editsBase($data, $form);
		$stored = $edits->get($nodeId, $this->actor()->id);

		// Edits already moved onto the working revision stay there: a form
		// sent before the move, as when the user discarded the draft they
		// started from, names the one they left.
		if ($stored !== null && $stored['base'] !== null && $stored['base'] === $this->workingRevision($data)) {
			$base = $stored['base'];
		}

		$edits->save($nodeId, $this->actor()->id, $base, $edited['content'], $settings);

		return true;
	}

	/** @return array<string, mixed> */
	public function create(Context $context, Cms $cms, string $type): array
	{
		$this->assertInScope(type: $type);
		[$nodeObj, $data] = $this->blueprint($cms, $context, $type);
		$embed = $this->origin()['embed'];

		if ($embed !== null) {
			$data = $this->embedFields($this->prefill($data), $embed);
		}

		return $this->editorContext(
			mode: 'create',
			node: $data,
			context: $context,
			generatedPaths: $this->generatedPaths($context, $nodeObj, $data),
			pathSourceFields: $this->pathSourceFields($context, $nodeObj),
		);
	}

	/**
	 * The dialog that creates a node from its required fields alone; the
	 * editor opens once it exists. Its form posts to store().
	 *
	 * @return array<string, mixed>
	 */
	public function createDialog(Context $context, Cms $cms, string $type): array
	{
		[$nodeObj, $data] = $this->blueprint($cms, $context, $type);
		$fields = array_values(array_filter(
			is_array($data['fields'] ?? null) ? $data['fields'] : [],
			static fn(mixed $field): bool => is_array($field) && (bool) ($field['required'] ?? false),
		));
		$required = array_column($fields, 'name');
		$data['fields'] = $fields;
		$data['fieldsets'] = array_values(array_filter(
			array_map(
				static fn(mixed $fieldset): ?array => (
					is_array($fieldset)
						? [
							...$fieldset,
							'fields' => array_values(array_intersect((array) ($fieldset['fields'] ?? []), $required)),
						]
						: null
				),
				is_array($data['fieldsets'] ?? null) ? $data['fieldsets'] : [],
			),
			static fn(?array $fieldset): bool => $fieldset !== null && $fieldset['fields'] !== [],
		));

		return $this->editorContext(
			mode: 'create',
			node: $data,
			context: $context,
			pathSourceFields: $this->pathSourceFields($context, $nodeObj),
		);
	}

	/** @return Response|array<string, mixed> */
	public function save(
		Context $context,
		Cms $cms,
		Factory $factory,
		string $node,
	): Response|array {
		$this->assertInScope(node: $node);
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$serializer = new Serializer(
			$this->types(),
			$cms->nodeFactory()->uid(),
			$context->assets(),
			$context->paths(),
		);
		$data = $serializer->read(
			$nodeObj,
			NodeFactory::dataFor($nodeObj),
			NodeFactory::fieldNamesFor($nodeObj),
		);

		$form = $this->formData();

		if (!$this->complete($form)) {
			return $this->refuseIncomplete($data);
		}

		if ($this->conflicts($data, $form)) {
			return $this->refuseConflict($context, $cms, $nodeObj, $data, $form);
		}

		// An embedded editor saves only the fields it shows.
		$data = $this->applyForm($this->embedFields($data, $this->origin()['embed']), $form);
		$store = $this->nodeStore($context, $cms);
		$links = $this->origin()['links'];
		$htmx = $this->request->hasHeader('HX-Request');

		// Publishing takes the latest state, the user's edits included, into the main version and online.
		$publishes = $this->publishes($form);
		$replaced = NodeFactory::meta($nodeObj, 'revision');
		$replaced = is_int($replaced) || is_string($replaced) && ctype_digit($replaced) ? (int) $replaced : null;
		// The application around an embedded editor reads the main version.
		$drafting = !$publishes && $this->origin()['embed'] === null && $store->holdsDrafts($nodeObj);
		$wasPublished = (bool) NodeFactory::meta($nodeObj, 'published');

		try {
			if ($drafting) {
				$store->draft($nodeObj, $data, $context->locales(), $this->actor());
			} else {
				$store->apply($nodeObj, $data, $context->locales(), $this->actor());
			}
		} catch (HttpBadRequest $e) {
			if (!$htmx) {
				// Non-htmx fallback follows the PRG pattern; errors are
				// reported through the htmx path the panel always uses.
				return Response::create($factory)->redirect($links->edit($node), 303);
			}

			$payload = is_array($e->payload()) ? $e->payload() : [];

			return [
				'saved' => false,
				'message' => (string) ($payload['message'] ?? __('node:invalid-data')),
				'errors' => $this->issues($payload),
				'toast' => $this->origin()['embed'] === null,
				'online' => $wasPublished && !(bool) $this->types()->get($nodeObj::class, 'record', false),
			];
		}

		new Edits($context->db)->delete($this->nodeId($nodeObj), $this->actor()->id);

		if (!$htmx) {
			return Response::create($factory)->redirect($links->edit($node), 303);
		}

		$saved = $cms->node->working($node);
		$savedData = $saved === null
			? null
			: $serializer->read(
				Wrapper::unwrap($saved),
				NodeFactory::dataFor(Wrapper::unwrap($saved)),
				NodeFactory::fieldNamesFor(Wrapper::unwrap($saved)),
			);
		return [
			'saved' => true,
			'message' => __(match (true) {
				$publishes => $wasPublished ? 'editor:changes-published' : 'editor:published-done',
				$drafting => 'editor:draft-saved',
				$wasPublished => 'editor:saved-online',
				default => 'editor:saved',
			}),
			// The version a publication put in another's place, which a first one has none of.
			'action' =>
				$publishes
				&& $replaced !== null
				&& $savedData !== null
				&& $savedData['revision'] !== $replaced
				&& $this->origin()['embed'] === null
					? $this->historyAction(__('history:previous-version'), $node, $replaced)
					: null,
			'status' =>
				$savedData === null || $this->origin()['embed'] !== null
					? null
					: $this->statusView($context, $cms, $savedData, null, true),
			'errors' => [],
			'autosave' =>
				$saved === null || $this->origin()['embed'] !== null
					? null
					: [
						'url' => $links->autosave($node),
						'base' => $this->workingRevision(NodeFactory::dataFor(Wrapper::unwrap($saved))),
						'restored' => null,
					],
		];
	}

	/**
	 * Drops the node's draft. The user's autosave goes with it when the
	 * form says so; kept, it still holds the draft's changes.
	 */
	public function discard(
		Context $context,
		Cms $cms,
		Factory $factory,
		string $node,
	): Response {
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$links = $this->origin()['links'];
		$nodeObj = Wrapper::unwrap($result);
		$dropped = $this->nodeStore($context, $cms)->discard($nodeObj, $this->actor());
		$edits = new Edits($context->db);
		$main = NodeFactory::meta($nodeObj, 'revision');

		if (($this->formData()['mine'] ?? null) === 'discard') {
			$edits->delete($this->nodeId($nodeObj), $this->actor()->id);
		} elseif ($dropped !== null && is_int($main)) {
			// The edits the user keeps go on from the main version.
			$edits->rebase($this->nodeId($nodeObj), $this->actor()->id, $dropped, $main);
		}

		if (!$this->request->hasHeader('HX-Request')) {
			return Response::create($factory)->redirect($links->edit($node), 303);
		}

		$response = $this->render(
			$factory,
			'toast',
			[
				'kind' => 'success',
				'message' => __('editor:draft-discarded'),
				'action' => $dropped === null ? null : $this->historyAction(__('history:discarded'), $node, $dropped),
			],
			200,
		);

		return self::reloadTo($response, $links->edit($node));
	}

	/**
	 * Drops the user's autosave of the node. The restored editor asks with
	 * htmx and shows the stored state again; the offer to restore asks
	 * with a script and keeps showing it.
	 */
	public function discardAutosave(Context $context, Cms $cms, Factory $factory, string $node): Response
	{
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		new Edits($context->db)->delete($this->nodeId(Wrapper::unwrap($result)), $this->actor()->id);
		$response = Response::create($factory);

		if (!$this->request->hasHeader('HX-Request')) {
			return $response->json(['ok' => true]);
		}

		return self::reloadTo($response, $this->origin()['links']->edit($node));
	}

	/**
	 * The node's whole history for the history dialog, newest first and a
	 * page at a time: the dialog, or with `before` the page after that
	 * entry, which the open dialog appends. With `revision` the dialog
	 * reaches that version's entry, however far back, and chooses it.
	 *
	 * @return array<string, mixed>
	 */
	public function history(Context $context, Cms $cms, string $node): array
	{
		$result = $cms->node->working($node);
		$history = $result === null ? null : $cms->node->history($node);

		if ($result === null || $history === null) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$serializer = $this->serializer($context, $cms);
		$data = $serializer->read($nodeObj, NodeFactory::dataFor($nodeObj), NodeFactory::fieldNamesFor($nodeObj));
		$before = $this->stringParam('before', $this->request->params());
		$before = $before === '' ? null : $before;
		$revision = $this->request->param('revision', null);
		$target = is_string($revision) && ctype_digit($revision) ? $history->entry((int) $revision)?->id : null;
		$titles = [];
		$view = new HistoryEntries(
			$history,
			FieldNames::of($data),
			NodeStatus::dates($this->formatLocale(), $this->timezone()),
			$this->versionDate(...),
			fn(DateTimeImmutable $at): string => (
				$this->displayDate($at->format(DATE_ATOM), IntlDateFormatter::SHORT) ?? ''
			),
			static function (string $uid) use ($cms, $serializer, &$titles): ?string {
				if (!array_key_exists($uid, $titles)) {
					$parent = $cms->node->byUid($uid, published: null);
					$titles[$uid] = $parent === null ? null : $serializer->resolveTitle(Wrapper::unwrap($parent));
				}

				return $titles[$uid];
			},
		);
		['entries' => $entries, 'more' => $more] = $view->page(self::HISTORY_PAGE, $before, $target);
		$after = $entries === [] ? $before : $entries[array_key_last($entries)]->id;
		$links = $this->origin()['links'];
		$chosen = $before === null
			? $target ?? array_find($entries, static fn(Entry $entry): bool => $entry->revision !== null)?->id
			: null;

		$working = $this->workingRevision($data);
		// The online version differs from the current state only while a draft waits.
		$main = $data['revision'] ?? null;
		$online = (bool) ($data['published'] ?? false) && $this->draftOf($data) !== null && is_int($main)
			? $main
			: null;
		$against = $this->stringParam('against', $this->request->params());

		return [
			'uid' => $node,
			'title' => __('history:heading'),
			'entries' => array_map(
				static fn(Entry $entry): array => [
					...$view->row($entry),
					'load' => $entry->revision === null ? null : $links->loadVersion($node, $entry->revision),
					'diff' => $entry->revision === null ? null : $links->versionDiff($node, $entry->revision),
					'baselines' => array_filter(
						['previous' => $entry->previous, 'online' => $online, 'current' => $working],
						static fn(?int $revision): bool => $revision !== null,
					),
				],
				$entries,
			),
			'against' => in_array($against, ['previous', 'online', 'current'], true) ? $against : null,
			'chosen' => $chosen,
			'page' => $before !== null,
			'more' => $more ? $links->history($node, before: $after) : null,
			'complete' => $history->complete(),
			'loads' => $this->loads($context, $data),
			'asks' => new Edits($context->db)->get($this->nodeId($nodeObj), $this->actor()->id) !== null,
		];
	}

	/**
	 * How a revision of the node differs from another, its baseline in
	 * `against`, for the history dialog's detail: the changed fields as the
	 * editor words them. Both must be the node's revisions.
	 *
	 * @return array<string, mixed>
	 */
	public function versionDiff(Context $context, Cms $cms, string $node, string $revision): array
	{
		$result = $cms->node->working($node);
		$history = $result === null ? null : $cms->node->history($node);

		if ($result === null || $history === null) {
			throw new HttpNotFound($this->request);
		}

		$against = $this->stringParam('against', $this->request->params());
		$after = $history->snapshot((int) $revision);
		$before = ctype_digit($against) ? $history->snapshot((int) $against) : null;

		if ($after === null || $before === null) {
			throw new HttpBadRequest($this->request, payload: ['message' => __('node:unknown-revision')]);
		}

		$nodeObj = Wrapper::unwrap($result);
		$serializer = $this->serializer($context, $cms);
		$data = $serializer->read($nodeObj, NodeFactory::dataFor($nodeObj), NodeFactory::fieldNamesFor($nodeObj));
		$changes = $before->revision === $after->revision ? [] : $history->changes($before->revision, $after->revision);
		$wrappers = [];
		$output = static function (string $field) use ($cms, $before, $after, &$wrappers): ?array {
			$output = [];

			foreach ([$before->revision, $after->revision] as $id) {
				$wrappers[$id] ??= $cms->node->revision($id) ?? false;

				try {
					$output[] = $wrappers[$id] === false ? null : (string) $wrappers[$id]->{$field};
				} catch (Throwable) {
					return null;
				}
			}

			return $output[0] === $output[1] ? null : [$output[0], $output[1]];
		};
		$comparison = $this->comparison(
			$context,
			$cms,
			$data,
			$serializer->assetMap($before->content) + $serializer->assetMap($after->content),
			$output,
		);

		return [
			'fields' => $comparison->fields($changes),
			'same' => $changes === [],
		];
	}

	/**
	 * How the user's unsaved edits differ from the working state, for the
	 * banner of a conflict: what saving anyway would change in the state
	 * someone saved meanwhile. The edits are those the server keeps, the
	 * same state without any.
	 *
	 * @return array<string, mixed>
	 */
	public function editsDiff(Context $context, Cms $cms, string $node): array
	{
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$serializer = $this->serializer($context, $cms);
		$data = $serializer->read($nodeObj, NodeFactory::dataFor($nodeObj), NodeFactory::fieldNamesFor($nodeObj));
		$content = is_array($data['content'] ?? null) ? $data['content'] : [];
		$saved = new Edits($context->db)->get($this->nodeId($nodeObj), $this->actor()->id);
		$changes = $saved === null
			? []
			: $cms->node->diff(['content' => $content, 'settings' => $this->autosaveSettings($data)], $saved);
		$assets = $serializer->assetMap($content) + $serializer->assetMap($saved['content'] ?? []);

		return [
			'title' => __('editor:conflict-diff-title'),
			'fields' => $this->comparison($context, $cms, $data, $assets)->fields($changes),
			'same' => $changes === [],
		];
	}

	/**
	 * Words a comparison of two states of a node as the editor shows its
	 * fields.
	 *
	 * @param array<string, mixed> $data the serialized working state
	 * @param array<string, array<string, mixed>> $assets the assets either state holds, by uid
	 * @param ?Closure(string): ?array{?string, ?string} $output
	 */
	private function comparison(
		Context $context,
		Cms $cms,
		array $data,
		array $assets,
		?Closure $output = null,
	): Comparison {
		$serializer = $this->serializer($context, $cms);
		$titles = [];
		$locales = [];

		foreach ($context->locales() as $locale) {
			$locales[$locale->id] = $locale->title;
		}

		return new Comparison(
			is_array($data['fields'] ?? null) ? array_values($data['fields']) : [],
			$locales,
			$this->formatDay(...),
			fn(string $value): ?string => $this->displayDate($value, IntlDateFormatter::SHORT),
			static function (string $uid) use ($assets): ?array {
				$asset = $assets[$uid] ?? null;

				if ($asset === null) {
					return null;
				}

				$image = is_string($asset['mime'] ?? null) && str_starts_with($asset['mime'], 'image/');

				return [
					'name' => (string) ($asset['filename'] ?? $uid),
					'thumb' => $image && is_string($asset['thumbUrl'] ?? null) ? $asset['thumbUrl'] : null,
				];
			},
			static function (string $uid) use ($cms, $serializer, &$titles): ?string {
				if (!array_key_exists($uid, $titles)) {
					$found = $cms->node->byUid($uid, published: null);
					$titles[$uid] = $found === null ? null : $serializer->resolveTitle(Wrapper::unwrap($found));
				}

				return $titles[$uid];
			},
			$output,
		);
	}

	/**
	 * Loads an earlier version into the editor as the user's unsaved edits,
	 * in place of any they hold, as an autosave of it would keep them. It
	 * writes nothing to the node: saving or publishing does, and discarding
	 * the edits undoes it. A version equal to the working state loads nothing.
	 */
	public function loadVersion(
		Context $context,
		Cms $cms,
		Factory $factory,
		NodeAccess $access,
		string $node,
		string $revision,
	): Response {
		$result = $cms->node->working($node);
		$history = $result === null ? null : $cms->node->history($node);

		if ($result === null || $history === null) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$refuse = fn(string $message, int $status): Response => $this->render(
			$factory,
			'toast',
			['kind' => 'error', 'message' => $message],
			$status,
		);

		if (!$access->allows($this->currentUser(), NodeAccess::CHANGE, $nodeObj::class)) {
			return $refuse(__('history:not-permitted'), 403);
		}

		if ((bool) NodeFactory::meta($nodeObj, 'locked')) {
			return $refuse(__('node:locked'), 409);
		}

		$snapshot = $history->snapshot((int) $revision);
		$entry = $history->entry((int) $revision);

		if ($snapshot === null || $entry === null) {
			return $refuse(__('node:unknown-revision'), 400);
		}

		$serializer = $this->serializer($context, $cms);
		$fields = NodeFactory::fieldNamesFor($nodeObj);
		$data = $serializer->read($nodeObj, NodeFactory::dataFor($nodeObj), $fields);
		// Fields the type gained since load empty, as the version held none.
		$content = $serializer->content($nodeObj, ['content' => $snapshot->content], $fields);
		$stored = $this->autosaveSettings($data);
		$settings = [
			'handle' => array_key_exists('handle', $snapshot->settings)
				? $snapshot->settings['handle']
				: $stored['handle'],
			'paths' => array_key_exists('paths', $snapshot->settings)
				? array_map(trim(...), $snapshot->settings['paths'])
				: $stored['paths'],
		];

		if (Essence::same($content, $data['content']) && Essence::same($settings, $stored)) {
			return $this->render($factory, 'toast', ['kind' => 'info', 'message' => __('history:same')], 200);
		}

		new Edits($context->db)->save(
			$this->nodeId($nodeObj),
			$this->actor()->id,
			$this->workingRevision($data),
			$content,
			$settings,
		);
		$response = $this->render(
			$factory,
			'toast',
			['kind' => 'success', 'message' => __('history:loaded', ['date' => $this->versionDate($entry->at)])],
			200,
		);

		return self::reloadTo($response, $this->origin()['links']->edit($node));
	}

	/**
	 * Whether the edits started from another state than the working one,
	 * which someone saved meanwhile, or from one they no longer know, and
	 * the user did not say to save anyway. Publishing such edits is refused
	 * either way.
	 *
	 * @param array<string, mixed> $data the stored working state
	 * @param array<array-key, mixed> $form
	 */
	private function conflicts(array $data, array $form): bool
	{
		$base = $form['_base'] ?? null;

		return (
			is_string($base)
				&& $base !== ''
				&& $base !== (string) $this->workingRevision($data)
				&& (($form['force'] ?? null) !== '1' || ($form['apply'] ?? null) !== null)
		);
	}

	/**
	 * The revision unsaved edits start from: the one the form names, the
	 * working one when it names none, and no revision when it names
	 * something else, such as `none`, which keeps a conflict.
	 *
	 * @param array<string, mixed> $data the stored working state
	 * @param array<array-key, mixed> $form
	 */
	private function editsBase(array $data, array $form): ?int
	{
		$base = $form['_base'] ?? null;

		return match (true) {
			$base === null || $base === '' => $this->workingRevision($data),
			is_string($base) && ctype_digit($base) => (int) $base,
			default => null,
		};
	}

	/**
	 * Refuses edits on an outdated state. They stay the user's autosave,
	 * with the base they started from, so the conflict shows until the user
	 * saves anyway or discards them.
	 *
	 * @param array<string, mixed> $data the stored working state
	 * @param array<array-key, mixed> $form
	 * @return array<string, mixed>
	 */
	private function refuseConflict(Context $context, Cms $cms, object $node, array $data, array $form): array
	{
		$this->keep($context, $node, $data, $form);
		$saved = new Edits($context->db)->get($this->nodeId($node), $this->actor()->id);

		return [
			'saved' => false,
			'message' => __('editor:conflict-refused'),
			'errors' => [],
			'toast' => true,
			'status' => $this->statusView($context, $cms, $data, $saved, true),
		];
	}

	/**
	 * Takes the node offline and shows or hides it in listings, at once and
	 * apart from the editor's save. The listing switch submits this form with
	 * its state, and taking the node offline says so outright; publishing
	 * goes through the save, which takes the latest state along. A working
	 * copy becomes the main version of a node going offline, which a locked
	 * node refuses.
	 *
	 * @return array<string, mixed>
	 */
	public function visibility(Context $context, Cms $cms, string $node): array
	{
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);

		if ((bool) $this->types()->get($nodeObj::class, 'record', false)) {
			throw new HttpBadRequest($this->request);
		}

		$form = $this->formData();
		$store = $this->nodeStore($context, $cms);
		$actor = $this->actor();
		$hidden = ($form['listed'] ?? null) !== '1';
		$kind = 'success';
		$message = null;
		$action = null;

		if (($form['offline'] ?? null) === '1' && (bool) NodeFactory::meta($nodeObj, 'published')) {
			$folds = $store->holdsDrafts($nodeObj) && NodeFactory::meta($nodeObj, 'draft') !== null;

			try {
				$store->published($nodeObj, false, $context->locales(), $actor);
				$message = $folds ? __('editor:offline-draft-done') : __('editor:offline-done');
				$online = $folds ? $cms->node->history($node)?->lastOnline()?->revision : null;
				$action = $online === null
					? null
					: $this->historyAction(__('history:last-online-version'), $node, $online);
			} catch (HttpBadRequest $e) {
				$payload = $e->payload();
				$kind = 'error';
				$message = is_array($payload) && is_string($payload['message'] ?? null)
					? $payload['message']
					: __('node:invalid-data');
			}
		}

		if ($kind !== 'error' && $hidden !== (bool) NodeFactory::meta($nodeObj, 'hidden')) {
			$store->hide($nodeObj, $hidden, $actor);
			$message ??= __($hidden ? 'editor:unlisted-done' : 'editor:listed-done');
		}

		$fresh = Wrapper::unwrap($cms->node->working($node) ?? $result);
		$data = $this->serializer($context, $cms)->read(
			$fresh,
			NodeFactory::dataFor($fresh),
			NodeFactory::fieldNamesFor($fresh),
		);
		$saved = new Edits($context->db)->get($this->nodeId($fresh), $actor->id);

		return [
			'kind' => $kind,
			'message' => $message,
			'action' => $action,
			'status' => $this->statusView($context, $cms, $data, $saved, !(bool) ($data['locked'] ?? false)),
		];
	}

	/**
	 * Copies the node, unpublished, and opens the copy.
	 */
	public function duplicate(Context $context, Cms $cms, Factory $factory, string $node): Response
	{
		$result = $cms->node->byUid($node, published: null);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$copy = new Duplicator($context, $cms, $this->types())->duplicate($result, $this->actor());
		$edit = $this->origin()['links']->edit($copy['created'][0]);
		$response = Response::create($factory);

		if (!$this->request->hasHeader('HX-Request')) {
			return $response->redirect($edit, 303);
		}

		return self::reloadTo($response, $edit);
	}

	/**
	 * The editor's view of the node's status, from NodeStatus, and what the
	 * head and the inspector offer for it.
	 *
	 * @param array<string, mixed> $data the serialized working state
	 * @param ?array{changed: string, base: ?int} $autosave the user's
	 * @return array<string, mixed>
	 */
	private function statusView(Context $context, Cms $cms, array $data, ?array $autosave, bool $autosaves): array
	{
		$type = is_array($data['type'] ?? null) ? $data['type'] : [];
		$publication = !(bool) ($type['record'] ?? false);
		$drafts = (bool) ($type['drafts'] ?? true);
		$published = $publication && (bool) ($data['published'] ?? false);
		$draft = $this->draftOf($data);
		$status = NodeStatus::of(
			drafts: $drafts,
			publication: $publication,
			published: $published,
			edited: (string) ($data['edited'] ?? ''),
			editor: is_string($data['applier'] ?? null) ? $data['applier'] : null,
			draft: $draft === null
				? null
				: [
					'changed' => (string) ($draft['changed'] ?? ''),
					'editorName' => is_string($draft['editorName'] ?? null) ? $draft['editorName'] : null,
					'revision' => is_int($draft['revision'] ?? null) ? $draft['revision'] : null,
				],
			autosave: $autosave === null ? null : ['changed' => $autosave['changed'], 'base' => $autosave['base']],
			revision: is_int($data['revision'] ?? null) ? $data['revision'] : null,
		);
		$stages = $status->stages(NodeStatus::dates($this->formatLocale(), $this->timezone()));
		$editor = match (true) {
			$draft === null => is_string($data['applier'] ?? null) ? $data['applier'] : null,
			is_string($draft['editorName'] ?? null) => $draft['editorName'],
			default => null,
		};
		$history = $cms->node->history((string) ($data['uid'] ?? ''));

		return [
			'drafts' => $drafts,
			'publication' => $publication,
			'published' => $published,
			'stages' => $stages,
			'sentence' => NodeStatus::sentence(array_values(array_filter(
				$stages,
				static fn(array $stage): bool => $stage['state'] !== 'none',
			))),
			// Who saved the state the user's edits are older than, and when.
			'conflict' => $status->mine === 'conflict'
				? [
					'draft' => $draft !== null,
					'editor' => $editor ?? '',
					'time' => $this->displayDate($this->workingChanged($data), IntlDateFormatter::SHORT) ?? '',
					'diff' => $this->origin()['links']->editsDiff((string) ($data['uid'] ?? '')),
				]
				: null,
			'draft' => $status->draft,
			'mine' => $status->mine,
			'autosave' => $autosaves,
			'liveUrl' => $published && (bool) ($type['routable'] ?? false)
				? $this->liveUrl($context, $cms, $data)
				: null,
			'visibility' => !$publication
				? null
				: [
					'published' => $published,
					'hidden' => (bool) ($data['hidden'] ?? false),
				],
			'versions' => $history === null ? [] : $this->versions($history, $data),
			'entries' => $history === null ? 0 : HistoryEntries::count($history),
			'history' => $this->origin()['links']->history((string) ($data['uid'] ?? '')),
			// The draft against the version online, which only a published node holds beside it.
			'compare' => $published && is_int($draft['revision'] ?? null)
				? $this->origin()['links']->history(
					(string) ($data['uid'] ?? ''),
					revision: $draft['revision'],
					against: 'online',
				)
				: null,
			...$this->extras($context, $cms, (string) ($data['uid'] ?? '')),
		];
	}

	/**
	 * A toast's action that opens the node's history at a revision's entry.
	 *
	 * @return array{label: string, attributes: array<string, string>}
	 */
	private function historyAction(string $label, string $uid, int $revision): array
	{
		return [
			'label' => $label,
			'attributes' => [
				'data-history-open' => $this->origin()['links']->history($uid, revision: $revision),
				'data-history-title' => __('history:heading'),
			],
		];
	}

	/** A stored date without a time of day, `Y-m-d`, in the panel's words. */
	private function formatDay(string $value): ?string
	{
		try {
			$date = new DateTimeImmutable($value, new \DateTimeZone('UTC'));
		} catch (Throwable) {
			return null;
		}

		$formatted = new IntlDateFormatter(
			$this->formatLocale(),
			IntlDateFormatter::MEDIUM,
			IntlDateFormatter::NONE,
			'UTC',
		)->format($date);

		return $formatted === false ? null : $formatted;
	}

	/** When a version was written, as "the version of" names it. */
	private function versionDate(DateTimeImmutable $at): string
	{
		return NodeStatus::dates($this->formatLocale(), $this->timezone(), relative: false)(
			$at->format(DATE_ATOM),
			true,
		);
	}

	/**
	 * Whether the user may load an earlier version into the editor: the
	 * permission to change the node, which a locked node refuses anyway.
	 *
	 * @param array<string, mixed> $data the serialized working state
	 */
	private function loads(Context $context, array $data): bool
	{
		$class = is_array($data['type'] ?? null) ? $data['type']['class'] ?? null : null;

		return (
			!(bool) ($data['locked'] ?? false)
				&& is_string($class)
				&& class_exists($class)
				&& $context->container->get(NodeAccess::class)->allows($this->currentUser(), NodeAccess::CHANGE, $class)
		);
	}

	/**
	 * The earlier versions the status tab lists, each with the address of the
	 * history at it, compared with the current state.
	 *
	 * @param array<string, mixed> $data the serialized working state
	 * @return list<array<string, mixed>>
	 */
	private function versions(History $history, array $data): array
	{
		$uid = (string) ($data['uid'] ?? '');
		$rows = new NodeVersions(
			FieldNames::of($data),
			NodeStatus::dates($this->formatLocale(), $this->timezone()),
			$this->versionDate(...),
		)->rows($history, is_int($data['revision'] ?? null) ? $data['revision'] : null);
		$links = $this->origin()['links'];

		return array_map(
			static fn(array $row): array => [
				...$row,
				'compare' => $links->history($uid, revision: $row['revision'], against: 'current'),
			],
			$rows,
		);
	}

	/**
	 * What sites and plugins add to the editor for the node as it is stored
	 * now: sections of the inspector, notes in the status and entries of the
	 * publish menu.
	 *
	 * @return array{sections: list<Section>, notes: list<string>, options: list<Section>}
	 */
	private function extras(Context $context, Cms $cms, string $uid): array
	{
		$inspector = $context->container->has(Inspector::class) ? $context->container->get(Inspector::class) : null;
		$publishing = $context->container->has(Publishing::class) ? $context->container->get(Publishing::class) : null;
		$inspector = $inspector instanceof Inspector && !$inspector->isEmpty() ? $inspector : null;
		$publishing = $publishing instanceof Publishing ? $publishing : null;
		$node = $inspector === null && $publishing === null ? null : $cms->node->working($uid);

		if ($node === null) {
			return ['sections' => [], 'notes' => [], 'options' => []];
		}

		return [
			'sections' => $inspector?->of($node, $context, $cms) ?? [],
			'notes' => $publishing?->notes($node, $context, $cms) ?? [],
			'options' => $publishing?->options($node, $context, $cms) ?? [],
		];
	}

	/**
	 * Where visitors find the node: its live path in the default locale, or
	 * the first one it has. A working copy may hold other paths, so they are
	 * read from the live node then.
	 *
	 * @param array<string, mixed> $data
	 */
	private function liveUrl(Context $context, Cms $cms, array $data): ?string
	{
		$paths = $data['paths'] ?? [];

		if (($data['draft'] ?? null) !== null) {
			$live = $cms->node->byUid((string) ($data['uid'] ?? ''), published: null);
			$paths = $live === null ? [] : NodeFactory::meta(Wrapper::unwrap($live), 'paths');
		}

		$paths = array_filter(
			is_array($paths) ? $paths : [],
			static fn(mixed $path): bool => is_string($path) && $path !== '',
		);
		$default = $context->locales()->getDefault()->id;

		$path = $paths[$default] ?? reset($paths);

		return is_string($path) ? $path : null;
	}

	private function nodeStore(Context $context, Cms $cms): Store
	{
		return Store::of($context, $cms, $this->types());
	}

	/** @return Response|array<string, mixed> */
	public function store(
		Context $context,
		Cms $cms,
		Factory $factory,
		string $type,
	): Response|array {
		$this->assertInScope(type: $type);
		[$nodeObj, $data] = $this->blueprint($cms, $context, $type);
		// An embedded editor saves only the fields it shows. The others start
		// from the values its application gave, which the form cannot change.
		$data = $this->embedFields($this->prefill($data), $this->origin()['embed']);

		$form = $this->formData();

		if (!$this->complete($form)) {
			return $this->refuseIncomplete($data);
		}

		$patch = new FormPatch($data['fields']);
		$submitted = $form['content'] ?? [];
		$data['content'] = $patch->content(
			$data['content'],
			is_array($submitted) ? $submitted : [],
		);
		$data = $this->applySettings($data, $form);

		$uid = $this->submittedUid($form);

		if ($uid !== null) {
			// Honour the uid the create form pre-generated so media uploaded
			// to node/<uid>/ before the first save resolves to the node.
			$data['uid'] = $uid;
		}

		$store = $this->nodeStore($context, $cms);
		$links = $this->origin()['links'];

		try {
			$result = $store->create($nodeObj, $data, $context->locales(), $this->actor());
		} catch (HttpBadRequest $e) {
			if (!$this->request->hasHeader('HX-Request')) {
				return Response::create($factory)->redirect($links->create($type, $data['parent'] ?? null), 303);
			}

			$payload = is_array($e->payload()) ? $e->payload() : [];

			return [
				'saved' => false,
				'message' => (string) ($payload['message'] ?? __('node:invalid-data')),
				'errors' => $this->issues($payload),
				'toast' => $this->origin()['embed'] === null,
			];
		}

		$created = (string) ($result['uid'] ?? $data['uid']);
		$edit = $links->edit($created);
		$session = $this->request->get('session', null);

		if ($this->request->get('embed', null) instanceof EmbedScope && $session instanceof Session) {
			new EmbedSessions($this->config)->created($session, $created);
		}

		// The create dialog opens the editor in the panel's main area, a new
		// page in the history. The dialog is gone by then, so it is no source.
		// The editor shows the locale the dialog asked the required values in.
		if ($this->request->hasHeader('HX-Request') && ($form['dialog'] ?? null) === '1') {
			$locale = $context->selected()->getDefault()->id;

			return Response::create($factory)->header('HX-Location', json_encode([
				'path' => $edit . (str_contains($edit, '?') ? '&' : '?') . 'locale=' . rawurlencode($locale),
				'target' => '#main',
				'swap' => 'innerHTML show:top',
			], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		}

		// An embedded editor tells its frame that the node now exists.
		if ($this->origin()['embed'] !== null) {
			$edit .= (str_contains($edit, '?') ? '&' : '?') . 'created=1';
		}

		$response = Response::create($factory);

		return $this->request->hasHeader('HX-Request')
			? self::reloadTo($response, $edit)
			: $response->redirect($edit, 303);
	}

	/** @return Response|array<string, mixed> */
	public function delete(
		Context $context,
		Cms $cms,
		Factory $factory,
		string $node,
	): Response|array {
		$origin = $this->origin();
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$store = $this->nodeStore($context, $cms);

		try {
			$store->delete($nodeObj, $this->actor());
		} catch (HttpConflict $e) {
			$payload = is_array($e->payload()) ? $e->payload() : [];

			return [
				'kind' => 'error',
				'message' => (string) ($payload['message'] ?? __('node:has-children')),
			];
		}

		$response = Response::create($factory);
		$back = $origin['backUrl'];

		// A collection says so in a toast; the redirect has to carry it.
		if ($origin['activeCollection'] !== null) {
			$back .= (str_contains($back, '?') ? '&' : '?') . 'notice=deleted%3A1';
		}

		if (!$this->request->hasHeader('HX-Request')) {
			return $response->redirect($back, 303);
		}

		return $response->header('HX-Location', json_encode([
			'path' => $back,
			'target' => '#frame',
			'swap' => 'innerHTML show:top',
			'source' => '#editor-leave',
			'confirm' => false,
		], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}

	/** @return array<string, mixed> */
	public function paths(Context $context, Cms $cms, string $node): array
	{
		$this->assertInScope(node: $node);
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$pathsUrl = new NodeUrls($this->panelPath())->paths($node);

		if (!(bool) $this->types()->get($nodeObj::class, 'routable', false)) {
			return ['paths' => [], 'pathsUrl' => $pathsUrl];
		}

		$serializer = new Serializer(
			$this->types(),
			$cms->nodeFactory()->uid(),
			$context->assets(),
			$context->paths(),
		);
		$data = $serializer->read(
			$nodeObj,
			NodeFactory::dataFor($nodeObj),
			NodeFactory::fieldNamesFor($nodeObj),
		);
		$form = $this->formData();
		$data = $this->applyForm($data, $form);

		$generator = new RoutePathGenerator($context->db, $this->types());

		return [
			'paths' => $generator->preview($nodeObj::class, $data, $context->locales()),
			'pathsUrl' => $pathsUrl,
		];
	}

	/**
	 * Route-path preview for a not-yet-saved node, built from its blueprint.
	 *
	 * @return array<string, mixed>
	 */
	public function createPaths(Context $context, Cms $cms, string $type): array
	{
		$this->assertInScope(type: $type);
		[$nodeObj, $data] = $this->blueprint($cms, $context, $type);
		$pathsUrl = new NodeUrls($this->panelPath())->createPaths($type, $data['parent'] ?? null);

		if (!(bool) $this->types()->get($nodeObj::class, 'routable', false)) {
			return ['paths' => [], 'pathsUrl' => $pathsUrl];
		}

		$form = $this->formData();
		$data = $this->applyForm($data, $form);
		$uid = $this->submittedUid($form);

		if ($uid !== null) {
			$data['uid'] = $uid;
		}

		$generator = new RoutePathGenerator($context->db, $this->types());

		return [
			'paths' => $generator->preview($nodeObj::class, $data, $context->locales()),
			'pathsUrl' => $pathsUrl,
		];
	}

	/**
	 * The layout preview of a blocks field: the field as the site renders
	 * it, built from the submitted form on top of the working copy. Nothing
	 * is validated or saved — readers clamp what they load and an empty
	 * block renders nothing, so half-finished content previews as well.
	 *
	 * @return array<string, mixed>
	 */
	public function blocks(
		Context $context,
		Cms $cms,
		string $node,
		string $field,
	): array {
		$this->assertInScope(node: $node);
		$result = $cms->node->working($node);

		if (!$result) {
			throw new HttpNotFound($this->request);
		}

		$nodeObj = Wrapper::unwrap($result);
		$serializer = new Serializer(
			$this->types(),
			$cms->nodeFactory()->uid(),
			$context->assets(),
			$context->paths(),
		);
		$data = $serializer->read(
			$nodeObj,
			NodeFactory::dataFor($nodeObj),
			NodeFactory::fieldNamesFor($nodeObj),
		);

		return $this->blocksPreview($context, $cms, $nodeObj, $data, $field);
	}

	/**
	 * The layout preview for a not-yet-saved node, built from its blueprint.
	 *
	 * @return array<string, mixed>
	 */
	public function createBlocks(
		Context $context,
		Cms $cms,
		string $type,
		string $field,
	): array {
		$this->assertInScope(type: $type);
		[$nodeObj, $data] = $this->blueprint($cms, $context, $type);

		return $this->blocksPreview($context, $cms, $nodeObj, $data, $field);
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function blocksPreview(
		Context $context,
		Cms $cms,
		object $node,
		array $data,
		string $field,
	): array {
		$data = $this->applyForm($data, $this->formData());

		if (is_array($data['content'] ?? null)) {
			// The renderer reads the canonical richtext document the save
			// would store, not the envelope as the editor submits it.
			$data['content'] = new Normalizer()->content($data['content']);
		}

		$hydrated = $cms->nodeFactory()->create($node::class, $context, $cms, $data);

		try {
			$value = NodeFactory::fieldFor($hydrated, $field)->value();
		} catch (NoSuchField) {
			throw new HttpNotFound($this->request);
		}

		if (!$value instanceof BlocksValue) {
			throw new HttpNotFound($this->request);
		}

		$locales = $context->locales();
		$requested = $this->request->param('locale', '');
		$locale = is_string($requested) && $locales->exists($requested)
			? $locales->get($requested)
			: $locales->getDefault();

		return [
			'html' => $context->withLocale($locale, $value->render(...)),
			'stylesheet' => (string) file_get_contents(dirname(__DIR__, 3) . '/resources/blocks.css'),
			'locale' => $locale->id,
		];
	}

	/**
	 * The editor form renders a sentinel input as its LAST control; a
	 * submission without it lost its tail — typically a form-encoded POST
	 * silently truncated by PHP's max_input_vars, or a mangled JSON body.
	 *
	 * @param array<array-key, mixed> $form
	 */
	private function complete(array $form): bool
	{
		return ($form['_complete'] ?? null) === '1';
	}

	/**
	 * Saving an incomplete submission would silently delete the missing
	 * fields (entries rows are replaced wholesale), so this is a hard
	 * stop, not a validation issue.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function refuseIncomplete(array $data): array
	{
		if (!$this->request->hasHeader('HX-Request')) {
			throw new HttpBadRequest(
				$this->request,
				payload: ['message' => __('editor:incomplete-form')],
			);
		}

		return [
			'saved' => false,
			'message' => __('editor:incomplete-form'),
			'errors' => [],
			'toast' => $this->origin()['embed'] === null,
		];
	}

	/**
	 * The issues behind a rejected save, reduced to what the error box
	 * renders: the message, the data path locating the field — the
	 * client resolves the path to the matching form control — and the
	 * code that tells a missing value from an invalid one.
	 *
	 * @param array<string, mixed> $payload
	 * @return list<array{message: string, path: list<string|int>, code: string}>
	 */
	private function issues(array $payload): array
	{
		$issues = $payload['errors'] ?? null;

		if (!is_array($issues)) {
			return [];
		}

		return array_values(array_map(
			static fn(Issue $issue): array => [
				'message' => $issue->message,
				'path' => $issue->path,
				'code' => $issue->code,
			],
			array_filter($issues, static fn(mixed $issue): bool => $issue instanceof Issue),
		));
	}

	/**
	 * Apply the submitted editor form (content patch + settings).
	 *
	 * @param array<string, mixed> $data
	 * @param array<array-key, mixed> $form
	 * @return array<string, mixed>
	 */
	private function applyForm(array $data, array $form): array
	{
		$patch = new FormPatch($data['fields']);
		$submitted = $form['content'] ?? [];
		$data['content'] = $patch->content(
			$data['content'],
			is_array($submitted) ? $submitted : [],
		);

		return $this->applySettings($data, $form);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<array-key, mixed> $form
	 * @return array<string, mixed>
	 */
	private function applySettings(array $data, array $form): array
	{
		// An embedded editor shows no settings, so its form sets none.
		if ($this->request->get('embed', null) instanceof EmbedScope) {
			unset($form['handle'], $form['paths']);
		}

		if (array_key_exists('handle', $form)) {
			$data['handle'] = is_string($form['handle']) ? $form['handle'] : null;
		}

		if (is_array($form['paths'] ?? null)) {
			$paths = is_array($data['paths'] ?? null) ? $data['paths'] : [];

			foreach ($form['paths'] as $locale => $path) {
				if (is_string($locale) && is_string($path)) {
					$paths[$locale] = $path;
				}
			}

			$data['paths'] = $paths;
		}

		// Only publishing puts the node online with the save; taking it
		// offline and listing it are actions of their own, and a record has
		// no publication.
		if ($this->publishes($form) && !(bool) ($data['type']['record'] ?? false)) {
			$data['published'] = true;
		}

		return $data;
	}

	/**
	 * Whether the save publishes: the form asks for it, and an embedded
	 * editor's handoff did not leave publication to the application.
	 *
	 * @param array<array-key, mixed> $form
	 */
	private function publishes(array $form): bool
	{
		return ($form['apply'] ?? null) === 'publish' && ($this->origin()['embed']['publish'] ?? true);
	}

	/**
	 * The site's own preview, or the headless frontend's when `api.preview`
	 * names one, with a token that lets it read the working copy and, given
	 * a user, that user's edits on top.
	 */
	private function previewPath(string $uid, ?int $user = null): string
	{
		$template = $this->config->api->preview;
		$tokens = PreviewToken::fromConfig($this->config);

		if ($template === null || $tokens === null) {
			return rtrim($this->config->app->urlPrefix, '/') . '/preview/' . rawurlencode($uid);
		}

		return strtr($template, [
			'{uid}' => rawurlencode($uid),
			'{token}' => rawurlencode($tokens->issue($uid, user: $user)),
			'{locale}' => rawurlencode($this->localeId()),
		]);
	}

	/**
	 * Build a blueprint node object and its serialized create payload.
	 *
	 * @return array{0: object, 1: array<string, mixed>}
	 */
	private function blueprint(Cms $cms, Context $context, string $type): array
	{
		$classes = $this->container->instance(Classes::class);

		if (!$classes->has($type)) {
			throw new HttpNotFound($this->request);
		}

		$class = $classes->get($type);
		$parent = $this->stringParam('parent', $this->request->params());

		if ($parent !== '' && !new Parents($cms, $this->types())->allows($parent, $class)) {
			throw new HttpNotFound($this->request);
		}

		$factory = $cms->nodeFactory();
		$node = $factory->blueprint($class, $context, $cms);
		$serializer = new Serializer($this->types(), $factory->uid());
		$data = $serializer->blueprint($node, NodeFactory::fieldNamesFor($node), $context->locales());
		$data['parent'] = $parent === '' ? null : $parent;

		return [$node, $data];
	}

	/**
	 * The uid the create form pre-generated, if it is a well-formed handle;
	 * used only in create mode so uploads and the saved node share one uid.
	 *
	 * @param array<array-key, mixed> $form
	 */
	private function submittedUid(array $form): ?string
	{
		$uid = $form['uid'] ?? null;

		if (is_string($uid) && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,62}[A-Za-z0-9])?$/', $uid)) {
			return $uid;
		}

		return null;
	}

	/**
	 * @return array{
	 *     backUrl: string,
	 *     backLabel: string,
	 *     activeCollection: ?string,
	 *     links: NodeUrls,
	 *     embed: ?array{origins: list<string>, fields: ?list<string>, created: bool, close: bool, publish: bool, title: ?string},
	 * }
	 */
	private function origin(): array
	{
		$origin = [
			'backUrl' => $this->homeUrl(),
			'backLabel' => __('nav:home'),
			'activeCollection' => null,
			'links' => new NodeUrls($this->panelPath()),
			'embed' => null,
		];
		$from = $this->request->param('from', '');

		$scope = $this->request->get('embed', null);

		if ($scope instanceof EmbedScope) {
			return array_replace($origin, [
				'embed' => [
					'origins' => $scope->origins,
					'fields' => $scope->fields,
					'created' => $this->request->param('created', '') === '1',
					'close' => $scope->close,
					'publish' => $scope->publish,
					'title' => $scope->title,
				],
			]);
		}

		if ($from === 'dashboard' && $this->config->panel->dashboard) {
			return array_replace($origin, [
				'backLabel' => __('nav:dashboard'),
				'links' => new NodeUrls($this->panelPath(), 'dashboard'),
			]);
		}

		if (!is_string($from) || !str_starts_with($from, 'collection:')) {
			return $origin;
		}

		$slug = substr($from, strlen('collection:'));
		$ref = $this->navigation()->refs()[$slug] ?? null;

		if ($ref === null) {
			return $origin;
		}

		$query = $this->queryState($this->listing($ref));

		return [
			'backUrl' => new CollectionUrls($this->panelPath(), $slug, $query)->back(),
			'backLabel' => __($ref->meta->label),
			'activeCollection' => $slug,
			'links' => new NodeUrls($this->panelPath(), $from, $query),
			'embed' => null,
		];
	}

	/**
	 * Narrows an embedded editor to the fields it asked for. Fields left
	 * out are not submitted, and the save leaves them as they are.
	 *
	 * @param array<string, mixed> $data
	 * @param ?array{fields: ?list<string>} $embed
	 * @return array<string, mixed>
	 */
	private function embedFields(array $data, ?array $embed): array
	{
		$names = $embed['fields'] ?? null;

		if ($names === null) {
			return $data;
		}

		$data['fields'] = array_values(array_filter(
			is_array($data['fields'] ?? null) ? $data['fields'] : [],
			static fn(mixed $field): bool => is_array($field) && in_array($field['name'] ?? null, $names, true),
		));
		$data['fieldsets'] = array_values(array_filter(array_map(
			static function (mixed $fieldset) use ($names): ?array {
				if (!is_array($fieldset)) {
					return null;
				}

				$fieldset['fields'] = array_values(array_intersect(
					is_array($fieldset['fields'] ?? null) ? $fieldset['fields'] : [],
					$names,
				));

				return $fieldset['fields'] === [] ? null : $fieldset;
			},
			is_array($data['fieldsets'] ?? null) ? $data['fieldsets'] : [],
		)));

		return $data;
	}

	/**
	 * Fills in the values the embedding application gave for a new node,
	 * which the handoff checked against the type. The form shows them, and
	 * creating starts from them, so a field the form does not set keeps its
	 * value: a hidden or immutable one, or one the embed leaves out.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function prefill(array $data): array
	{
		$scope = $this->request->get('embed', null);

		if (!$scope instanceof EmbedScope || !is_array($data['content'] ?? null)) {
			return $data;
		}

		foreach ($scope->content as $name => $value) {
			if (is_array($data['content'][$name] ?? null) && is_array($value)) {
				$data['content'][$name] = array_replace_recursive($data['content'][$name], $value);
			}
		}

		return $data;
	}

	/**
	 * An embedded editor reaches only the node it was opened for, or the
	 * type it creates until the node exists.
	 */
	private function assertInScope(?string $node = null, ?string $type = null): void
	{
		$scope = $this->request->get('embed', null);

		if (
			$scope instanceof EmbedScope
			&& !($node !== null ? $scope->edits($node) : $scope->creates((string) $type))
		) {
			throw new HttpForbidden($this->request);
		}
	}

	private function types(): Types
	{
		return $this->container->instance(Types::class);
	}

	private function queryState(Listing $lister): CollectionQuery
	{
		$params = $this->request->param('list', []);

		if (!is_array($params)) {
			throw new HttpBadRequest($this->request);
		}

		$offset = $this->intParam('offset', $params, 0, min: 0);
		$limit = $this->intParam('limit', $params, self::LIMIT_DEFAULT, min: 1, max: self::LIMIT_MAX);
		$dir = strtolower($this->stringParam('dir', $params));

		if ($dir !== '' && !in_array($dir, ['asc', 'desc'], true)) {
			throw new HttpBadRequest($this->request);
		}

		$parent = $this->stringParam('parent', $params);
		$parent = $lister->meta->showChildren && $parent !== '' ? $parent : null;
		$view = $this->stringParam('view', $params);
		$open = $this->openParam($params);
		$sort = $this->stringParam('sort', $params);

		if ($sort !== '' && !array_key_exists($sort, $lister->sorts)) {
			throw new HttpBadRequest($this->request);
		}
		$defaultView = $lister->meta->showChildren && $parent === null ? 'tree' : 'list';

		if ($view === '') {
			$view = $defaultView;
		}

		if (!in_array($view, ['tree', 'list'], true)) {
			throw new HttpBadRequest($this->request);
		}

		if (!$lister->meta->showChildren) {
			$open = [];
		}

		return new CollectionQuery(
			q: $this->stringParam('q', $params),
			sort: $sort,
			dir: $dir,
			offset: $offset,
			limit: $limit,
			parent: $parent,
			view: $view,
			open: $open,
			defaultView: $defaultView,
		);
	}

	/**
	 * The route paths the current node would generate, previewed in the
	 * settings pane. Empty for non-routable types and create mode.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, string>
	 */
	private function generatedPaths(Context $context, object $node, array $data): array
	{
		if (!(bool) $this->types()->get($node::class, 'routable', false)) {
			return [];
		}

		return new RoutePathGenerator($context->db, $this->types())
			->preview($node::class, $data, $context->locales());
	}

	/**
	 * The node's own content-field names its route template references, so
	 * the editor marks exactly those inputs to live-refresh the path preview.
	 *
	 * @return list<string>
	 */
	private function pathSourceFields(Context $context, object $node): array
	{
		return new RoutePathGenerator($context->db, $this->types())
			->referencedFields($this->types()->get($node::class, 'route'));
	}

	/**
	 * @param array<string, mixed> $node
	 * @param array<string, string> $generatedPaths
	 * @param list<string> $pathSourceFields
	 * @param array<string, mixed> $meta
	 * @param ?AutosaveState $autosave
	 * @param ?array<string, mixed> $status
	 * @return array<string, mixed>
	 */
	private function editorContext(
		string $mode,
		array $node,
		Context $context,
		array $generatedPaths = [],
		array $pathSourceFields = [],
		array $meta = [],
		?array $autosave = null,
		?array $status = null,
	): array {
		$locales = array_map(
			static fn($locale) => [
				'id' => $locale->id,
				'title' => $locale->title,
				'fallback' => $locale->fallback,
			],
			// An embed that names its locales edits those, the first as the default.
			iterator_to_array($context->selected(), false),
		);
		$scope = $this->request->get('embed', null);

		return $this->context([
			...$this->origin(),
			'mode' => $mode,
			'node' => $node,
			'locales' => $locales,
			'defaultLocale' => $context->selected()->getDefault()->id,
			'startLocale' => $this->startLocale($mode, $context),
			'system' => new System(
				$this->config,
				$context->selected(),
				$this->csrfToken(),
				library: !$scope instanceof EmbedScope || $scope->library,
				pages: !$scope instanceof EmbedScope || $scope->pages,
			)->payload(),
			'generatedPaths' => $generatedPaths,
			'pathSourceFields' => $pathSourceFields,
			'meta' => $meta,
			'autosave' => $autosave,
			'status' => $status,
		]);
	}

	/**
	 * The content locale the editor opens in instead of the one the browser
	 * showed last: the one its address names with `?locale=`, or else for a
	 * new node the default, where its required values go.
	 */
	private function startLocale(string $mode, Context $context): ?string
	{
		$locale = $this->request->param('locale', '');

		foreach ($context->selected() as $selected) {
			if ($selected->id === $locale) {
				return $locale;
			}
		}

		return $mode === 'create' ? $context->selected()->getDefault()->id : null;
	}

	/**
	 * The inspector's fact rows: creation date in the panel locale and the
	 * last editor's display name. Only an existing node has either.
	 *
	 * @param array<string, mixed> $data
	 * @return array{created: ?string, editor: ?string}
	 */
	private function nodeMeta(array $data): array
	{
		return [
			'created' => $this->displayDate($data['created'] ?? null),
			'editor' => $this->userLabel($data['editor'] ?? null),
		];
	}

	/**
	 * The editor's autosave state and, with an autosave of the user's, the
	 * data with it in place of the stored content and settings, and which
	 * fields and settings it changes. The editor keeps the base the
	 * autosave started from, so edits on an older state stay a conflict
	 * until a save.
	 *
	 * @param array<string, mixed> $data
	 * @param ?array{changed: string, base: ?int, content: array<string, mixed>, settings: array<string, mixed>} $saved
	 * @return array{array<string, mixed>, AutosaveState}
	 */
	private function autosaveState(Serializer $serializer, string $uid, array $data, ?array $saved): array
	{
		$state = [
			'url' => $this->origin()['links']->autosave($uid),
			'base' => $saved === null ? $this->workingRevision($data) : $saved['base'],
			'restored' => null,
		];

		if ($saved === null) {
			return [$data, $state];
		}

		$stored = $this->autosaveSettings($data);
		$content = is_array($data['content'] ?? null) ? $data['content'] : [];
		$state['restored'] = [
			'fields' => $this->changedKeys($content, $saved['content']),
			'settings' => $this->changedKeys($stored, array_intersect_key($saved['settings'], $stored)),
		];
		$data['content'] = $saved['content'];
		$settings = $saved['settings'];

		if (array_key_exists('handle', $settings)) {
			$data['handle'] = is_string($settings['handle']) ? $settings['handle'] : null;
		}

		if (is_array($settings['paths'] ?? null)) {
			$data['paths'] = $settings['paths'];
		}

		$data['assets'] = $serializer->assetMap($data['content']);
		$data['nodePaths'] = $serializer->pathMap($data['content']);

		return [$data, $state];
	}

	/**
	 * The keys whose values an editor can tell apart.
	 *
	 * @param array<array-key, mixed> $stored
	 * @param array<array-key, mixed> $edited
	 * @return list<string>
	 */
	private function changedKeys(array $stored, array $edited): array
	{
		$keys = array_unique(array_map(strval(...), [...array_keys($stored), ...array_keys($edited)]));

		return array_values(array_filter(
			$keys,
			static fn(string $key): bool => !Essence::same($stored[$key] ?? null, $edited[$key] ?? null),
		));
	}

	/**
	 * What an autosave keeps besides the content.
	 *
	 * @param array<string, mixed> $data
	 * @return array{handle: ?string, paths: array<array-key, mixed>}
	 */
	private function autosaveSettings(array $data): array
	{
		$handle = $data['handle'] ?? null;

		return [
			'handle' => is_string($handle) ? $handle : null,
			'paths' => array_map(
				static fn(mixed $path): mixed => is_string($path) ? trim($path) : $path,
				is_array($data['paths'] ?? null) ? $data['paths'] : [],
			),
		];
	}

	/**
	 * When the content the editor shows was stored: its working copy's
	 * `changed`, or the node's `edited` without one.
	 *
	 * @param array<array-key, mixed> $data
	 */
	private function workingChanged(array $data): string
	{
		$draft = $this->draftOf($data);
		$changed = $draft !== null ? $draft['changed'] ?? null : $data['edited'] ?? null;

		return is_string($changed) ? $changed : '';
	}

	/**
	 * The revision the editor shows: its working copy's, or the main one.
	 *
	 * @param array<array-key, mixed> $data
	 */
	private function workingRevision(array $data): ?int
	{
		$draft = $this->draftOf($data);
		$revision = $draft !== null ? $draft['revision'] ?? null : $data['revision'] ?? null;

		return is_int($revision) ? $revision : null;
	}

	/**
	 * The working copy the editor shows: none for a type without drafts,
	 * whatever was left over from when it had them.
	 *
	 * @param array<array-key, mixed> $data
	 * @return ?array<array-key, mixed>
	 */
	private function draftOf(array $data): ?array
	{
		$type = is_array($data['type'] ?? null) ? $data['type'] : [];
		$draft = $data['draft'] ?? null;

		return (bool) ($type['drafts'] ?? true) && is_array($draft) ? $draft : null;
	}

	private function nodeId(object $node): int
	{
		$id = NodeFactory::meta($node, 'node');

		return is_int($id) || is_string($id) ? (int) $id : 0;
	}

	private function serializer(Context $context, Cms $cms): Serializer
	{
		return new Serializer(
			$this->types(),
			$cms->nodeFactory()->uid(),
			$context->assets(),
			$context->paths(),
		);
	}

	private function displayDate(mixed $value, int $time = IntlDateFormatter::NONE): ?string
	{
		if (!is_string($value) || trim($value) === '') {
			return null;
		}

		$timezone = $this->timezone();

		try {
			$date = new DateTimeImmutable($value, $timezone);
		} catch (Throwable) {
			return null;
		}

		$formatter = new IntlDateFormatter(
			$this->formatLocale(),
			IntlDateFormatter::MEDIUM,
			$time,
			$timezone,
		);
		$formatted = $formatter->format($date->getTimestamp());

		return $formatted === false ? null : $formatted;
	}

	private function userLabel(mixed $user): ?string
	{
		if (!is_array($user)) {
			return null;
		}

		$data = $user['data'] ?? null;

		if (is_string($data)) {
			$data = json_decode($data, true);
		}

		$candidates = [
			is_array($data) ? $data['name'] ?? null : null,
			$user['username'] ?? null,
			$user['email'] ?? null,
		];

		foreach ($candidates as $candidate) {
			if (is_string($candidate) && trim($candidate) !== '') {
				return $candidate;
			}
		}

		return null;
	}

	/** @param array<array-key, mixed> $params */
	private function intParam(
		string $key,
		array $params,
		int $default,
		int $min,
		?int $max = null,
	): int {
		$value = $params[$key] ?? $default;

		if (is_int($value)) {
			$int = $value;
		} elseif (is_string($value) && preg_match('/^-?[0-9]+$/', $value)) {
			$int = (int) $value;
		} else {
			throw new HttpBadRequest($this->request);
		}

		if ($int < $min) {
			throw new HttpBadRequest($this->request);
		}

		if ($max !== null && $int > $max) {
			throw new HttpBadRequest($this->request);
		}

		return $int;
	}

	/**
	 * @param array<array-key, mixed> $params
	 * @return list<string>
	 */
	private function openParam(array $params): array
	{
		$value = $params['open'] ?? '';

		if (!is_string($value)) {
			throw new HttpBadRequest($this->request);
		}

		$open = [];

		foreach (explode(',', $value) as $uid) {
			$uid = trim($uid);

			if ($uid !== '' && !in_array($uid, $open, true)) {
				$open[] = $uid;
			}
		}

		return $open;
	}

	/** @param array<array-key, mixed> $params */
	private function stringParam(string $key, array $params): string
	{
		$value = $params[$key] ?? '';

		if (!is_string($value)) {
			throw new HttpBadRequest($this->request);
		}

		return trim($value);
	}
}
