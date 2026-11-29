-- What a node's history is read against: its main revision, its working
-- copy and its publication, which a record does not have. A node in the
-- trash has no history to read.
SELECT
	n.node,
	n.revision,
	d.revision AS draft,
	p.node IS NOT NULL AS publication,
	p.published,
	p.hidden
FROM
	/*:cms.prefix:*/nodes n
	LEFT JOIN /*:cms.prefix:*/drafts d ON d.node = n.node
	LEFT JOIN /*:cms.prefix:*/publications p ON p.node = n.node
WHERE
	n.uid = :uid
	AND n.deleted IS NULL;
