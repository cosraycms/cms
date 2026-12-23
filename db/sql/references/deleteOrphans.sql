-- References of owners that are gone. Owner types the rebuild does not
-- know keep theirs: dropping them would leave their files unprotected.
DELETE FROM
	/*:cms.prefix:*/asset_references r
WHERE
	(
		r.owner_type IN ('node', 'draft')
		AND NOT EXISTS (
			SELECT FROM /*:cms.prefix:*/nodes n WHERE n.uid = r.owner_uid AND n.deleted IS NULL
		)
	)
	OR (
		r.owner_type = 'user'
		AND NOT EXISTS (
			SELECT FROM /*:cms.prefix:*/users u WHERE u.uid = r.owner_uid AND u.deleted IS NULL
		)
	)
	OR (
		r.owner_type = 'menu'
		AND NOT EXISTS (SELECT FROM /*:cms.prefix:*/menu_items m WHERE m.item = r.owner_uid)
	);

DELETE FROM
	/*:cms.prefix:*/node_references r
WHERE
	(
		r.owner_type IN ('node', 'draft')
		AND NOT EXISTS (
			SELECT FROM /*:cms.prefix:*/nodes n WHERE n.uid = r.owner_uid AND n.deleted IS NULL
		)
	)
	OR (
		r.owner_type = 'user'
		AND NOT EXISTS (
			SELECT FROM /*:cms.prefix:*/users u WHERE u.uid = r.owner_uid AND u.deleted IS NULL
		)
	)
	OR (
		r.owner_type = 'menu'
		AND NOT EXISTS (SELECT FROM /*:cms.prefix:*/menu_items m WHERE m.item = r.owner_uid)
	);
