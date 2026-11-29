-- A node's revisions without their content, oldest first.
SELECT
	r.revision,
	r.base,
	r.created,
	coalesce(u.data->>'name', u.username, u.email) AS editor
FROM
	/*:cms.prefix:*/revisions r
	INNER JOIN /*:cms.prefix:*/users u ON u.usr = r.editor
WHERE
	r.node = :node
ORDER BY
	r.revision;
