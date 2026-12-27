<?php

declare(strict_types=1);

// Gives the browser tests a fresh database of their own and the files they upload.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$setting = static fn(string $key, string $default): string => getenv($key) ?: $default;
$host = $setting('COSRAY_DB_HOST', 'localhost');
$user = $setting('COSRAY_DB_USER', 'cosray');
$password = $setting('COSRAY_DB_PASSWORD', 'cosray');
$database = $setting('COSRAY_BROWSER_DB', 'cosray_browser');
$run = __DIR__ . '/.run';

$remove = static function (string $dir) use (&$remove): void {
	foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $entry) {
		if ($entry !== '.' && $entry !== '..') {
			$path = "{$dir}/{$entry}";
			is_dir($path) && !is_link($path) ? $remove($path) : unlink($path);
		}
	}

	if (is_dir($dir)) {
		rmdir($dir);
	}
};
$remove($run);
mkdir("{$run}/public/assets", 0o755, true);
mkdir("{$run}/public/cache", 0o755, true);
mkdir("{$run}/files", 0o755, true);

$admin = new PDO(
	"pgsql:host={$host};dbname=" . $setting('COSRAY_DB_NAME', 'cosray'),
	$user,
	$password,
	[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$admin->exec("DROP DATABASE IF EXISTS {$database} WITH (FORCE)");
$admin->exec("CREATE DATABASE {$database}");
unset($admin);

$cms = dirname(__DIR__, 2);

foreach (['--namespace=install --apply', '--apply'] as $arguments) {
	$output = [];
	$command = sprintf(
		'cd %s && COSRAY_DB_NAME=%s php ./run db:migrations %s 2>&1',
		escapeshellarg($cms),
		escapeshellarg($database),
		$arguments,
	);
	exec($command, $output, $code);

	if ($code !== 0) {
		fwrite(STDERR, implode("\n", $output) . "\n");
		exit(1);
	}
}

$db = new PDO(
	"pgsql:host={$host};dbname={$database}",
	$user,
	$password,
	[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$db->prepare(
	"INSERT INTO cms.users (uid, username, email, password, roles, active, data, creator, editor)
	VALUES ('browsertester', 'tester', 'tester@example.com', :password, ARRAY['admin'], true, '{\"name\": \"Tester\"}', 1, 1)",
)->execute(['password' => password_hash('browser-tests-password', PASSWORD_ARGON2ID)]);
// The embed spec hands the tester over with this API token.
$db->prepare(
	"INSERT INTO cms.auth_tokens (token, uid, usr, name, creator, editor)
	SELECT :token, 'browsertoken', usr, 'browser tests', 1, 1 FROM cms.users WHERE uid = 'browsertester'",
)->execute(['token' => hash('sha256', 'browser-tests-api-token')]);
// A node and its main revision are written together.
$db->beginTransaction();
$type = (int) $db->query("INSERT INTO cms.types (handle) VALUES ('media-page') RETURNING type")->fetchColumn();

foreach ([
	'focal',
	'crop',
	'texts',
	'strict',
	'gallery',
	'video',
	'restore',
	'later',
	'stages',
	'section',
	'offline',
	'loaded',
	'asked',
	'chronicle',
	'archive',
	'discarded',
	'timeline',
] as $name) {
	$node = $db->prepare(
		'WITH n AS (
			INSERT INTO cms.nodes (uid, locked, type, creator, content, title)
			VALUES (:uid, false, :type, 1, :content, :title) RETURNING node
		), p AS (INSERT INTO cms.publications (node, published) SELECT node, true FROM n)
		SELECT node FROM n',
	);
	$node->execute([
		'uid' => "browser{$name}",
		'type' => $type,
		'content' => json_encode(['title' => ['type' => 'Cosray\\Field\\Text', 'value' => ['zxx' => ucfirst($name)]]]),
		'title' => json_encode(['en' => ucfirst($name)]),
	]);
	$db->prepare("INSERT INTO cms.url_paths (node, path, locale, creator, editor) VALUES (:node, :path, 'en', 1, 1)")
		->execute(['node' => (int) $node->fetchColumn(), 'path' => "/{$name}"]);
}

$type = (int) $db->query("INSERT INTO cms.types (handle) VALUES ('article') RETURNING type")->fetchColumn();
$node = $db->prepare(
	'WITH n AS (
		INSERT INTO cms.nodes (uid, locked, type, creator, content, title)
		VALUES (:uid, false, :type, 1, :content, :title) RETURNING node
	), p AS (INSERT INTO cms.publications (node, published) SELECT node, true FROM n)
	SELECT node FROM n',
);
$node->execute([
	'uid' => 'browserarticle',
	'type' => $type,
	'content' => json_encode([
		'title' => ['type' => 'Cosray\\Field\\Text', 'value' => ['zxx' => 'Article']],
		'date' => ['type' => 'Cosray\\Field\\Date', 'value' => ['zxx' => '2026-05-10']],
	]),
	'title' => json_encode(['en' => 'Article']),
]);
$db->prepare("INSERT INTO cms.url_paths (node, path, locale, creator, editor) VALUES (:node, '/article', 'en', 1, 1)")
	->execute(['node' => (int) $node->fetchColumn()]);

// Saved empty: its required element fields fail every save.
$type = (int) $db->query("INSERT INTO cms.types (handle) VALUES ('notice') RETURNING type")->fetchColumn();
$node->execute([
	'uid' => 'browsernotice',
	'type' => $type,
	'content' => json_encode(['title' => ['type' => 'Cosray\\Field\\Text', 'value' => ['zxx' => 'Notice']]]),
	'title' => json_encode(['en' => 'Notice']),
]);

// Online and without drafts, with texts in English alone.
$type = (int) $db->query("INSERT INTO cms.types (handle) VALUES ('venue') RETURNING type")->fetchColumn();

foreach (['direct', 'spoken', 'german'] as $name) {
	$node->execute([
		'uid' => "browser{$name}",
		'type' => $type,
		'content' => json_encode([
			'name' => ['type' => 'Cosray\\Field\\Text', 'value' => ['en' => 'Town hall']],
			'directions' => ['type' => 'Cosray\\Field\\Textarea', 'value' => ['en' => 'Next to the market']],
		]),
		'title' => json_encode(['en' => 'Town hall']),
	]);
}

$db->exec(
	"WITH revision AS (
		INSERT INTO cms.revisions (node, editor, content, settings)
		SELECT n.node, n.creator, n.content, jsonb_build_object('handle', NULL, 'paths', coalesce((
			SELECT jsonb_object_agg(p.locale, p.path) FROM cms.url_paths p WHERE p.node = n.node AND p.inactive IS NULL
		), '{}'))
		FROM cms.nodes n WHERE n.revision IS NULL
		RETURNING revision, node
	)
	UPDATE cms.nodes n SET revision = revision.revision FROM revision WHERE n.node = revision.node",
);
// A node whose history begins with its creation, as one the store creates.
$db->exec(
	"INSERT INTO cms.events (node, actor, action, revision, at)
	SELECT n.node, 1, a.action, n.revision, now() FROM cms.nodes n, (VALUES ('created'), ('published')) a (action)
	WHERE n.uid = 'browsertimeline'",
);
$db->commit();

/** Four colored quarters, so a cut shows in the pixels. */
$photo = static function (string $file, int $width, int $height, int $tint = 0): void {
	$image = imagecreatetruecolor($width, $height);
	$halfX = intdiv($width, 2);
	$halfY = intdiv($height, 2);
	imagefilledrectangle($image, 0, 0, $halfX, $halfY, 0xFF0000 + $tint);
	imagefilledrectangle($image, $halfX, 0, $width, $halfY, 0x00FF00 + $tint);
	imagefilledrectangle($image, 0, $halfY, $halfX, $height, 0x0000FF);
	imagefilledrectangle($image, $halfX, $halfY, $width, $height, 0xFFFFFF);
	imagejpeg($image, $file, 90);
};
file_put_contents("{$run}/files/clip.mp4", "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" . str_repeat("\0", 200));
$photo("{$run}/files/still.jpg", 640, 360, 40);

// An article with two versions whose comparison shows each kind of field,
// its cover two assets of the catalog.
foreach (['coverold' => 0, 'covernew' => 90] as $uid => $tint) {
	$key = substr($uid, 0, 2) . "/{$uid}/{$uid}.jpg";
	mkdir(dirname("{$run}/public/assets/{$key}"), 0o755, true);
	$photo("{$run}/public/assets/{$key}", 800, 500, $tint);
	$db->prepare(
		"INSERT INTO cms.assets (uid, key, filename, mime, bytes, width, height, creator)
		VALUES (:uid, :key, :filename, 'image/jpeg', :bytes, 800, 500, 1)",
	)->execute([
		'uid' => $uid,
		'key' => $key,
		'filename' => "summer-fest-{$uid}.jpg",
		'bytes' => filesize("{$run}/public/assets/{$key}"),
	]);
}

$text = static fn(string $value): array => ['type' => 'Cosray\\Field\\Text', 'value' => ['zxx' => $value]];
$rich = static fn(array $paragraphs): array => [
	'type' => 'Cosray\\Field\\RichText',
	'format' => 'cosray-richtext',
	'version' => 1,
	'value' => ['zxx' => [
		'type' => 'doc',
		'content' => array_map(
			static fn(string|array $block): array => (
				is_array($block)
					? $block
					: ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $block]]]
			),
			$paragraphs,
		),
	]],
];
$row = static fn(string $uid, string $words, int $at): array => [
	'uid' => $uid,
	'type' => 'Cosray\\Block\\RichText',
	'fields' => ['text' => $rich([$words])],
	'layout' => ['col' => 1, 'row' => $at, 'colspan' => 1, 'rowspan' => 1],
];
$heading = ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Directions']]];
$state = static fn(string $title, string $category, string $teaser, array $body, string $cover, array $rows): array => [
	'title' => $text($title),
	'date' => ['type' => 'Cosray\\Field\\Date', 'value' => ['zxx' => '2026-06-14']],
	'category' => ['type' => 'Cosray\\Field\\Option', 'value' => ['zxx' => $category]],
	'teaser' => ['type' => 'Cosray\\Field\\Textarea', 'value' => ['zxx' => $teaser]],
	'body' => $rich($body),
	'cover' => ['type' => 'Cosray\\Field\\Image', 'value' => ['zxx' => [['uid' => $cover]]]],
	'sections' => ['type' => 'Cosray\\Field\\Blocks', 'value' => ['zxx' => $rows]],
];
$before = $state(
	'Summer fest 2025 in the park',
	'announcement',
	'On the second Saturday in June we celebrate in the park again.',
	[
		'The gates open at noon.',
		'Music starts in the afternoon.',
		'Food comes from the friends of the school.',
		$heading,
		'Take the bus to the park.',
	],
	'coverold',
	[$row('rowwelcome', 'We look forward to many guests.', 1), $row('rowthanks', 'Thanks to all helpers.', 2)],
);
$after = $state(
	'Summer fest 2026 in the park',
	'event',
	'On the third Saturday in June we celebrate in the park again, with a stage for the school bands.',
	[
		'The gates open at noon.',
		'Music starts in the afternoon.',
		'Food comes from the parents of the school.',
		'If it rains, the fest moves into the hall.',
		[
			'type' => 'heading',
			'attrs' => ['level' => 2],
			'content' => [['type' => 'text', 'marks' => [['type' => 'italic']], 'text' => 'Directions']],
		],
		'Take the bus to the park.',
	],
	'covernew',
	[
		$row('rowwelcome', 'We look forward to all guests.', 1),
		$row('rowthanks', 'Thanks to all helpers.', 2),
		$row('rowprogram', 'The program follows soon.', 3),
	],
);
$type = (int) $db->query("SELECT type FROM cms.types WHERE handle = 'article'")->fetchColumn();
$db->beginTransaction();
$compared = (int) $db->query(
	"INSERT INTO cms.nodes (uid, locked, type, creator, content, title)
	VALUES ('browsercompared', false, {$type}, 1, "
		. $db->quote((string) json_encode($after))
		. ", '{\"en\": \"Summer fest\"}')
	RETURNING node",
)->fetchColumn();
$db->exec("INSERT INTO cms.publications (node, published) VALUES ({$compared}, true)");
$db->exec(
	"INSERT INTO cms.url_paths (node, path, locale, creator, editor) VALUES ({$compared}, '/compared', 'en', 1, 1)",
);
$revision = $db->prepare(
	"INSERT INTO cms.revisions (node, base, editor, created, content, settings)
	VALUES (:node, :base, 1, :created, :content, '{\"handle\": null, \"paths\": {\"en\": \"/compared\"}}') RETURNING revision",
);
$revision->execute([
	'node' => $compared,
	'base' => null,
	'created' => '2026-01-10 10:00:00+00',
	'content' => json_encode($before),
]);
$first = (int) $revision->fetchColumn();
$revision->execute([
	'node' => $compared,
	'base' => $first,
	'created' => '2026-01-12 09:30:00+00',
	'content' => json_encode($after),
]);
$second = (int) $revision->fetchColumn();
$db->exec("UPDATE cms.nodes SET revision = {$second} WHERE node = {$compared}");
$db->exec(
	"INSERT INTO cms.events (node, actor, action, revision, at) VALUES
	({$compared}, 1, 'created', {$first}, '2026-01-10 10:00:00+00'),
	({$compared}, 1, 'published', {$first}, '2026-01-10 10:00:00+00'),
	({$compared}, 1, 'saved', {$second}, '2026-01-12 09:30:00+00')",
);
$db->commit();
$photo("{$run}/files/landscape.jpg", 1200, 600);
$photo("{$run}/files/portrait.jpg", 600, 1200, 10);

for ($i = 1; $i <= 6; $i++) {
	$photo("{$run}/files/screen-{$i}.jpg", 640, 480, $i * 7);
}

for ($i = 1; $i <= 12; $i++) {
	$photo("{$run}/files/tile-{$i}.jpg", 800, 600, $i * 20);
}
