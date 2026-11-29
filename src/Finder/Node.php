<?php

declare(strict_types=1);

namespace Cosray\Finder;

use Celema\Core\Exception\HttpBadRequest;
use Cosray\Bootstrap;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Node\Diff;
use Cosray\Node\Factory;
use Cosray\Node\History;
use Cosray\Node\History\Change;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;

class Node
{
	public function __construct(
		private readonly Context $context,
		private readonly Cms $cms,
		private readonly Factory $nodeFactory,
		private readonly Types $types,
	) {}

	public function byPath(
		string $path,
		?bool $deleted = false,
		?bool $published = true,
	): ?Wrapper {
		return $this->get([
			'path' => $path,
			'published' => $published,
			'deleted' => $deleted,
		]);
	}

	public function byUid(
		string $uid,
		?bool $deleted = false,
		?bool $published = true,
	): ?Wrapper {
		return $this->get([
			'uid' => $uid,
			'published' => $published,
			'deleted' => $deleted,
		]);
	}

	public function byHandle(
		string $handle,
		?bool $deleted = false,
		?bool $published = true,
	): ?Wrapper {
		return $this->get([
			'handle' => $handle,
			'published' => $published,
			'deleted' => $deleted,
		]);
	}

	/**
	 * The node as the editor sees it: the working copy where one exists and
	 * the type has drafts, the live row otherwise. Published or not, never deleted. Given a user,
	 * that user's autosave goes on top, as a preview of their edits.
	 */
	public function working(string $uid, ?int $autosave = null): ?Wrapper
	{
		return $this->get([
			'uid' => $uid,
			'published' => null,
			'deleted' => false,
			'working' => true,
			// A working copy left on a type without drafts is not shown.
			'drafted' => Nodes::flagged(
				$this->context,
				/** @param class-string $class */
				fn(string $class): bool => (bool) $this->types->get($class, 'drafts', true),
			),
			...($autosave === null ? [] : ['autosave' => $autosave]),
		]);
	}

	/**
	 * What the node had and what was done to it, null for an unknown node
	 * or one in the trash. It checks no permissions: each caller checks
	 * them for its user.
	 */
	public function history(string $uid): ?History
	{
		return History::of($this->context->db, $uid);
	}

	/**
	 * How two states of a node differ, keyed by field, as `History::changes()`
	 * tells it for revisions. A state is an array with `content` and
	 * `settings` (handle and paths), as a snapshot or a user's unsaved edits
	 * hold them. It checks no permissions.
	 *
	 * @param array<mixed> $before
	 * @param array<mixed> $after
	 * @return array<string, Change>
	 */
	public function diff(array $before, array $after): array
	{
		return new Diff()->states($before, $after);
	}

	/**
	 * The node as an earlier revision holds it: the revision's content,
	 * handle and paths over the node, as `working()` lays its working copy
	 * over it. Its `revision` meta names the revision and its editor the
	 * revision's author. Null for an unknown revision or a node in the
	 * trash. It is for reading and previewing, not for saving. It checks
	 * no permissions.
	 */
	public function revision(int $id): ?Wrapper
	{
		$revision = $this->context->db->revisions->node(['revision' => $id])->first();

		if (!$revision) {
			return null;
		}

		$data = $this->context
			->db
			->nodes
			->find(['uid' => $revision['uid'], 'published' => null, 'deleted' => false])
			->first();

		if (!$data) {
			return null;
		}

		$settings = json_decode((string) $revision['settings'], true);
		$settings = is_array($settings) ? $settings : [];
		$data = [
			...$data,
			'revision' => (int) $revision['revision'],
			'content' => $revision['content'],
			// The stored title is the main version's; without one, labels resolve the revision's.
			'title' => '{}',
			'editor_usr' => $revision['editor_usr'],
			'editor_uid' => $revision['editor_uid'],
			'editor_email' => $revision['editor_email'],
			'editor_username' => $revision['editor_username'],
			'editor_data' => $revision['editor_data'],
		];

		if (array_key_exists('handle', $settings)) {
			$data['handle'] = $settings['handle'];
		}

		if (is_array($settings['paths'] ?? null)) {
			$data['paths'] = json_encode((object) $settings['paths']);
		}

		return $this->hydrate($data);
	}

	/** @param array<string, mixed> $params */
	public function get(
		array $params,
	): ?Wrapper {
		$data = $this->context
			->db
			->nodes
			->find($params)
			->first();

		return $data ? $this->hydrate($data) : null;
	}

	/** @param array<string, mixed> $data a `nodes/find` row */
	private function hydrate(array $data): Wrapper
	{
		$data['content'] = json_decode($data['content'], true);
		$data['title'] = json_decode($data['title'], true);
		$data['editor_data'] = json_decode((string) $data['editor_data'], true);
		$data['creator_data'] = json_decode($data['creator_data'], true);
		$data['paths'] = json_decode($data['paths'], true);
		$data = self::foldDraft($data);
		$class = $this->context
			->container
			->tag(Bootstrap::NODE_TAG)
			->entry($data['type_handle'])
			->definition();

		if ($this->types->isNode($class)) {
			$node = $this->nodeFactory->create($class, $this->context, $this->cms, $data);

			return $this->nodeFactory->proxy($node, $this->context, $this->cms);
		}

		throw new HttpBadRequest($this->context->request);
	}

	/** @return list<Wrapper> */
	public function find(
		string $query,
	): array {
		return [];
	}

	/**
	 * Folds the joined draft columns of a `nodes/find` row into one `draft`
	 * entry (null without a working copy). When the working copy was
	 * requested, its handle and paths replace the row's live values the
	 * same way its content did.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function foldDraft(array $data): array
	{
		$hasDraft = (bool) ($data['has_draft'] ?? false);
		$data['draft'] = $hasDraft
			? [
				'revision' => (int) $data['draft_revision'],
				// The main revision it is up to date with; another one means it is stale.
				'base' => $data['draft_base'] === null ? null : (int) $data['draft_base'],
				'created' => $data['draft_created'],
				'changed' => $data['draft_changed'],
				'editor' => (int) $data['draft_editor'],
				'editorName' => $data['draft_editor_name'] ?? null,
			]
			: null;
		// A user's autosave facts, when the finder was asked for them.
		if (array_key_exists('mine_changed', $data)) {
			$data['mine'] = $data['mine_changed'] === null
				? null
				: [
					'changed' => (string) $data['mine_changed'],
					'base' => $data['mine_base'] === null ? null : (int) $data['mine_base'],
				];
			unset($data['mine_changed'], $data['mine_base']);
		}

		$settings = json_decode((string) ($data['draft_settings'] ?? ''), true);
		unset(
			$data['has_draft'],
			$data['draft_revision'],
			$data['draft_base'],
			$data['draft_created'],
			$data['draft_changed'],
			$data['draft_editor'],
			$data['draft_editor_name'],
			$data['draft_settings'],
		);

		if (!$hasDraft || !is_array($settings)) {
			return $data;
		}

		if (array_key_exists('handle', $settings)) {
			$data['handle'] = $settings['handle'];
		}

		if (is_array($settings['paths'] ?? null)) {
			$data['paths'] = $settings['paths'];
		}

		return $data;
	}
}
