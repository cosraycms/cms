INSERT INTO /*:cms.prefix:*/users (
	uid,
	type,
	username,
	email,
	password,
	active,
	data,
	creator,
	editor
) VALUES (
	'0000000000000',
	'system',
	'system',
	'system@cosray.dev',
	'$2y$13$r30g3d99Nf5r4t6L1eDAa.FcMNazGHpwndT0Ak6Bvfhr7SEhaeepC',
	true,
	'{}'::jsonb,
	1,
	1
);

INSERT INTO migrations (migration, applied) VALUES
	('cms:261127-224809-apply-unpublished-drafts.php', now());
