-- A revision with the node it belongs to and its author.
SELECT
	r.revision,
	n.uid,
	r.content,
	r.settings,
	u.usr AS editor_usr,
	u.uid AS editor_uid,
	u.email AS editor_email,
	u.username AS editor_username,
	u.data AS editor_data
FROM
	/*:cms.prefix:*/revisions r
	INNER JOIN /*:cms.prefix:*/nodes n ON n.node = r.node
	INNER JOIN /*:cms.prefix:*/users u ON u.usr = r.editor
WHERE
	r.revision = :revision;
