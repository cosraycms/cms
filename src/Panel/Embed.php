<?php

declare(strict_types=1);

namespace Cosray\Panel;

/**
 * What an embedded editor may do: edit one node, or create one node of a
 * type and then edit it, limited to fields and locales, with or without
 * the media library and links to pages, reading all nodes its user reads
 * or only those of a filter, publishing with each save or leaving
 * publication to the application. Requests below `{panel}/~{key}` carry it as
 * the request attribute `embed`.
 */
final readonly class Embed
{
	/**
	 * @param string $base the panel's base URL for the embed's requests, `{panel}/~{key}`
	 * @param ?list<string> $fields the fields shown and saved; null for all
	 * @param ?list<string> $locales the content locales edited, in the order values fall back along; null for all
	 * @param array<string, mixed> $content source values a node to create starts with
	 * @param list<string> $origins the origins messages go to, `panel.embed`
	 * @param bool $library whether the editor browses the media library; without it, it only uploads
	 * @param bool $pages whether the editor links to pages; without it, links go to addresses and files
	 * @param ?array<array-key, mixed> $within a filter, as Finder\Nodes::match() takes it, on the
	 *        nodes the editor's pickers find and name; null for all the user reads
	 * @param bool $close whether the editor offers to save and close, which tells the frame to close
	 * @param bool $fit whether the host sizes its frame to the height the editor reports
	 * @param ?string $scheme the colour scheme of the application around the frame, `light` or
	 *        `dark`; null to follow the system's
	 * @param bool $publish whether a save publishes the node; without it, a save writes the main
	 *        version and leaves the node online or offline as it is
	 * @param ?string $title what the editor's head calls the node, as the application names it;
	 *        null for the node's own title
	 */
	public function __construct(
		public string $base,
		public ?string $node,
		public ?string $type,
		public ?array $fields,
		public ?array $locales,
		public array $content,
		public array $origins,
		public bool $library = true,
		public ?array $within = null,
		public bool $pages = true,
		public bool $close = false,
		public bool $fit = false,
		public ?string $scheme = null,
		public bool $publish = true,
		public ?string $title = null,
	) {}

	public function edits(string $uid): bool
	{
		return $this->node !== null && $this->node === $uid;
	}

	/** Creating ends once the node exists: the embed edits it from then on. */
	public function creates(string $type): bool
	{
		return $this->node === null && $this->type === $type;
	}
}
