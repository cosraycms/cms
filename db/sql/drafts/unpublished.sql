SELECT
	n.uid
FROM
	/*:cms.prefix:*/drafts d
	INNER JOIN /*:cms.prefix:*/nodes n ON n.node = d.node
	INNER JOIN /*:cms.prefix:*/publications p ON p.node = n.node
WHERE
	NOT p.published
	AND n.deleted IS NULL
ORDER BY
	n.node;
