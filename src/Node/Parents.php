<?php

declare(strict_types=1);

namespace Cosray\Node;

use Celema\Core\Exception\HttpBadRequest;
use Celema\Sire\Issue;
use Cosray\Cms;

/**
 * Holds a new parent to the `#[Children]` of its type. Whoever sets a
 * node's parent asks here, and only when it changes: a node whose parent
 * no longer allows it stays editable where it is. The store does not
 * check, so a duplicate can stay beside such a node.
 */
final class Parents
{
	public function __construct(
		private readonly Cms $cms,
		private readonly Types $types,
	) {}

	/**
	 * Refuses a parent whose type does not allow the child. An unknown
	 * parent passes, as the store refuses it.
	 *
	 * @param class-string $child
	 */
	public function assertAllows(?string $parent, string $child): void
	{
		$class = $this->typeOf($parent);

		if ($class === null || $this->declares($class, $child)) {
			return;
		}

		$message = sprintf(
			'The parent is of the type `%s`, which does not allow children of the type `%s`.',
			(string) $this->types->get($class, 'handle'),
			(string) $this->types->get($child, 'handle'),
		);

		throw new HttpBadRequest(
			payload: ['message' => $message, 'errors' => [new Issue(['parent'], 'children', $message)]],
			// A migration or command shows the exception's own message.
			message: $message,
		);
	}

	/**
	 * Whether the parent exists and its type allows the child.
	 *
	 * @param class-string $child
	 */
	public function allows(string $parent, string $child): bool
	{
		$class = $this->typeOf($parent);

		return $class !== null && $this->declares($class, $child);
	}

	/** @return ?class-string */
	private function typeOf(?string $uid): ?string
	{
		$uid = trim((string) $uid);
		$node = $uid === '' ? null : $this->cms->node->byUid($uid, published: null);

		return $node === null ? null : Wrapper::unwrap($node)::class;
	}

	/**
	 * @param class-string $parent
	 * @param class-string $child
	 */
	private function declares(string $parent, string $child): bool
	{
		return in_array($child, (array) $this->types->get($parent, 'children', []), true);
	}
}
