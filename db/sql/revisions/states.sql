-- The content, handle and paths of some revisions of a node.
SELECT
	r.revision,
	r.content,
	r.settings
FROM
	/*:cms.prefix:*/revisions r
WHERE
	r.node = :node
	AND r.revision IN :revisions;
