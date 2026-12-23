SELECT
	owner_type AS "ownerType",
	owner_uid AS "ownerUid",
	'assets' AS kind,
	asset_uid AS uid
FROM
	/*:cms.prefix:*/asset_references
WHERE
	owner_type IN :types
	AND owner_uid IN :uids

UNION ALL

SELECT
	owner_type,
	owner_uid,
	'nodes',
	target_uid
FROM
	/*:cms.prefix:*/node_references
WHERE
	owner_type IN :types
	AND owner_uid IN :uids;
