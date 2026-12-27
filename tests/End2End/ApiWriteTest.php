<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Celema\Quma\Database;
use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Node\TestHierarchyChild;
use Cosray\Tests\Fixtures\Node\TestHierarchyParent;
use Cosray\Tests\Fixtures\Node\TestLocalesDocument;
use Override;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 *
 * @coversNothing
 */
final class ApiWriteTest extends End2EndTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		$this->app = $this->createApp(['api.path' => '/api', 'api.anonymous' => true]);
		$this->loadFixtures('basic-types');
	}

	#[Override]
	protected function createBootstrap(Config $config): Bootstrap
	{
		$bootstrap = parent::createBootstrap($config);
		$bootstrap->node(TestLocalesDocument::class);
		$bootstrap->node(TestHierarchyParent::class);
		$bootstrap->node(TestHierarchyChild::class);

		return $bootstrap;
	}

	public function testCreatingANodeGeneratesItsUid(): void
	{
		$this->authenticateAs('editor');

		$response = $this->send('POST', '/api/nodes', [
			'type' => 'test-document',
			'published' => true,
			'content' => ['title' => ['value' => ['zxx' => 'Created document']]],
		]);

		$node = $this->json($response, 201);
		$this->assertSame('/api/nodes/' . $node['uid'], $response->getHeaderLine('Location'));
		$this->assertSame(
			$response->getHeaderLine('ETag'),
			$this->makeRequest('GET', '/api/nodes/' . $node['uid'])->getHeaderLine('ETag'),
		);
		$this->assertSame('Created document', $node['fields']['title']);
		$this->assertSame('auto-generated-id', $node['fields']['internalId']);
		$this->assertTrue($node['published']);
	}

	public function testCreatingNeedsAKnownTypeAndThePermission(): void
	{
		$body = ['type' => 'test-document', 'content' => ['title' => ['value' => ['zxx' => 'Nope']]]];

		$this->problem($this->send('POST', '/api/nodes', $body), 403);

		$this->authenticateAs('editor');
		$this->problem($this->send('POST', '/api/nodes', ['content' => []]), 400);
		$this->problem($this->send('POST', '/api/nodes', ['type' => 'nope']), 400);
		$this->problem($this->send('POST', '/api/nodes', ['type' => 'test-document', 'uid' => 'no spaces']), 400);
	}

	public function testAChosenUidKeepsToWhatTheDatabaseTakes(): void
	{
		$this->authenticateAs('editor');
		$body = ['type' => 'test-document', 'content' => ['title' => ['value' => ['zxx' => 'Chosen']]]];

		foreach (['_abc', 'abc-', 'a..b', 'no spaces', "abc\n"] as $uid) {
			$this->problem($this->send('POST', '/api/nodes', [...$body, 'uid' => $uid]), 400);
		}

		$this->problem($this->send('PUT', '/api/nodes/_abc', $body), 400);
		$this->json($this->send('POST', '/api/nodes', [...$body, 'uid' => 'a.b_c-1']), 201);
		$this->json($this->send('PUT', '/api/nodes/55eb7bf7-6e16-41f0-8a6c-1d1b7a4c3f10', $body), 201);
	}

	public function testInvalidContentAnswersWithItsIssues(): void
	{
		$this->authenticateAs('editor');

		$tooShort = $this->problem($this->send('POST', '/api/nodes', [
			'type' => 'test-document',
			'content' => ['title' => ['value' => ['zxx' => 'ab']]],
		]), 422);
		$this->assertSame(['content', 'title', 'value', 'zxx'], $tooShort['errors'][0]['path']);

		$unknown = $this->problem($this->send('POST', '/api/nodes', [
			'type' => 'test-document',
			'content' => ['titel' => ['value' => ['zxx' => 'Typo']]],
		]), 422);
		$this->assertSame(['content', 'titel'], $unknown['errors'][0]['path']);

		$this->problem($this->send('POST', '/api/nodes', [
			'type' => 'test-document',
			'content' => ['title' => 'not an object'],
		]), 422);
		$this->problem($this->send('POST', '/api/nodes', ['type' => 'test-document', 'published' => 'yes']), 422);
		$this->problem($this->send('POST', '/api/nodes', ['type' => 'test-document', 'colour' => 'red']), 400);
	}

	public function testPutCreatesUnderTheClientsUidAndThenReplacesTheContent(): void
	{
		$this->authenticateAs('editor');

		$created = $this->json($this->send('PUT', '/api/nodes/client-chosen', [
			'type' => 'test-document',
			'published' => true,
			'content' => [
				'title' => ['value' => ['zxx' => 'First version']],
				'intro' => ['value' => ['en' => 'An intro']],
			],
		]), 201);
		$this->assertSame('client-chosen', $created['uid']);

		$replaced = $this->json($this->send('PUT', '/api/nodes/client-chosen', [
			'content' => ['title' => ['value' => ['zxx' => 'Second version']]],
		]));

		$this->assertSame('Second version', $replaced['fields']['title']);
		$this->assertSame('', $replaced['fields']['intro']);
		$this->assertTrue($replaced['published']);
	}

	public function testARequiredValueIsNeededInTheFirstLocaleARequestNames(): void
	{
		$this->authenticateAs('editor');
		$body = [
			'type' => 'test-locales-document',
			'content' => ['name' => ['value' => ['de' => 'Nur deutsch']]],
		];

		// The configured default, `en`, has no name.
		$this->problem($this->send('POST', '/api/nodes', $body), 422);
		$this->problem($this->send('POST', '/api/nodes?locales=en,de', $body), 422);

		$created = $this->json($this->send('POST', '/api/nodes?locales=de', $body), 201);
		$this->assertSame('de', $created['locale']);
		$this->assertSame('Nur deutsch', $created['fields']['name']);
		$this->assertSame('Nur deutsch', $created['title']);
	}

	public function testAWriteLeavesTheLocalesItsRequestDoesNotNameAsTheyAre(): void
	{
		$this->authenticateAs('editor');
		$uri = '/api/nodes/two-languages';
		$doc = static fn(string $text): array => [
			'type' => 'doc',
			'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
		];
		$stored = fn(): array => $this->json($this->makeRequest('GET', $uri, [
			'query' => ['view' => 'locales'],
		]))['fields'];
		$this->json($this->send('PUT', $uri, [
			'type' => 'test-locales-document',
			'content' => [
				'name' => ['value' => ['en' => 'Name', 'de' => 'Namen']],
				'body' => [
					'format' => 'cosray-richtext',
					'version' => 1,
					'value' => ['en' => $doc('Hello'), 'de' => $doc('Hallo')],
				],
			],
		]), 201);

		// A value for a locale the request left out is refused, in a body and in a patch.
		$english = ['content' => ['name' => ['value' => ['en' => 'Other']]]];
		$this->problem($this->send('PUT', "{$uri}?locales=de", $english), 422);
		$this->problem($this->send('PUT', "{$uri}?locales=de", ['paths' => ['en' => '/other']]), 422);
		$this->problem(
			$this->send('PATCH', "{$uri}?locales=de", $english, contentType: 'application/merge-patch+json'),
			422,
		);

		// The body leaves the text out: it returns to its default in `de` alone.
		$this->json($this->send('PUT', "{$uri}?locales=de", [
			'content' => ['name' => ['value' => ['de' => 'Neu']]],
		]));
		$this->assertSame(['en' => 'Name', 'de' => 'Neu'], $stored()['name']);
		$this->assertSame(['en' => ['html' => '<p>Hello</p>']], $stored()['body']);

		// A patch that drops a field drops what the request's locales hold of it.
		$drop = fn(string $field): ResponseInterface => $this->send(
			'PATCH',
			"{$uri}?locales=de",
			['content' => [$field => null]],
			contentType: 'application/merge-patch+json',
		);
		$this->problem($drop('name'), 422);
		$this->json($drop('body'));
		$this->assertSame(['en' => 'Name', 'de' => 'Neu'], $stored()['name']);
		$this->assertSame(['en' => ['html' => '<p>Hello</p>']], $stored()['body']);
	}

	public function testConditionalRequestsGuardAgainstLostUpdates(): void
	{
		$this->authenticateAs('editor');
		$this->page('guarded', ['en' => 'Guarded']);
		$etag = $this->makeRequest('GET', '/api/nodes/guarded')->getHeaderLine('ETag');
		$body = ['content' => ['title' => ['value' => ['en' => 'Changed']]]];

		$this->problem($this->send('PUT', '/api/nodes/guarded', $body, ['If-None-Match' => '*']), 412);
		$this->problem($this->send('PUT', '/api/nodes/guarded', $body, ['If-Match' => '"stale"']), 412);
		$this->problem($this->send('PUT', '/api/nodes/not-there', ['type' => 'test-page'], ['If-Match' => $etag]), 412);

		$changed = $this->send('PATCH', '/api/nodes/guarded', $body, ['If-Match' => $etag]);
		$this->json($changed);
		$this->assertNotSame($etag, $changed->getHeaderLine('ETag'));
		$this->problem($this->send('PATCH', '/api/nodes/guarded', $body, ['If-Match' => $etag]), 412);
	}

	public function testAWriteCannotChangeTheTypeOrTheUid(): void
	{
		$this->authenticateAs('editor');
		$this->page('fixed', ['en' => 'Fixed']);

		$this->problem($this->send('PUT', '/api/nodes/fixed', ['type' => 'test-document']), 409);
		$this->problem($this->send('PUT', '/api/nodes/fixed', ['uid' => 'other']), 400);
		$this->problem($this->send('PATCH', '/api/nodes/fixed', ['uid' => 'other']), 422);
	}

	public function testPatchMergesContentAndNodeMembers(): void
	{
		$this->authenticateAs('editor');
		$this->page('patched', ['en' => 'English', 'de' => 'Deutsch']);

		$node = $this->json($this->send(
			'PATCH',
			'/api/nodes/patched',
			[
				'hidden' => true,
				'content' => ['title' => ['value' => ['de' => 'Neu']]],
			],
			contentType: 'application/merge-patch+json',
		));

		$this->assertTrue($node['hidden']);
		$this->assertTrue($node['published']);

		$source = $this->json($this->makeRequest('GET', '/api/nodes/patched', ['query' => ['view' => 'source']]));
		$this->assertEquals(['en' => 'English', 'de' => 'Neu'], $source['content']['title']['value']);
		$this->problem($this->send('PATCH', '/api/nodes/patched', [], contentType: 'text/plain'), 415);
	}

	public function testDecimalDigitsSurviveStorageAndEveryApiView(): void
	{
		$this->authenticateAs('editor');
		$uri = '/api/nodes/decimal-round-trip';
		$price = '9007199254740993.01000000000000000010';
		$body = [
			'type' => 'test-locales-document',
			'content' => [
				'name' => ['value' => ['en' => 'Exact price']],
				'price' => ['value' => ['zxx' => $price]],
			],
		];

		$created = $this->json($this->send('PUT', $uri, $body), 201);
		$this->assertSame($price, $created['fields']['price']);

		$invalid = $this->problem($this->send('PATCH', $uri, [
			'content' => ['price' => ['value' => ['zxx' => 12.75]]],
		]), 422);
		$this->assertSame(['content', 'price', 'value', 'zxx'], $invalid['errors'][0]['path']);

		$read = fn(string $view): array => $this->json($this->makeRequest('GET', $uri, ['query' => ['view' => $view]]));
		$this->assertSame($price, $read('source')['content']['price']['value']['zxx']);
		$this->assertSame($price, $read('resolved')['fields']['price']);
		$this->assertSame($price, $read('locales')['fields']['price']);
	}

	public function testASourceViewWritesBackUnchanged(): void
	{
		$this->authenticateAs('editor');
		$this->page('round-trip', ['en' => 'Round trip', 'de' => 'Rundreise']);
		$source = $this->json($this->makeRequest('GET', '/api/nodes/round-trip', ['query' => ['view' => 'source']]));

		$written = $this->json($this->send('PUT', '/api/nodes/round-trip', $source), 200);

		$this->assertSame('Round trip', $written['fields']['title']);
		$this->assertSame($source['paths'], $written['paths']);
	}

	public function testPatchKeepsAnEditorsWorkingCopyInStep(): void
	{
		$this->authenticateAs('editor');
		$nodeId = $this->page('drafted', ['en' => 'Live', 'de' => 'Live DE']);
		$this->draft($nodeId, ['en' => 'Draft', 'de' => 'Draft DE']);

		$this->json($this->send('PATCH', '/api/nodes/drafted', [
			'content' => ['title' => ['value' => ['de' => 'API']]],
		]));

		$live = $this->json($this->makeRequest('GET', '/api/nodes/drafted', ['query' => ['view' => 'source']]));
		$this->assertEquals(['en' => 'Live', 'de' => 'API'], $live['content']['title']['value']);
		$this->assertEquals(['en' => 'Draft', 'de' => 'API'], $this->draftTitle($nodeId));
		$this->problem($this->send('PUT', '/api/nodes/drafted', ['content' => []]), 409);
	}

	public function testUnpublishingMakesTheWorkingCopyMain(): void
	{
		$this->authenticateAs('editor');
		$nodeId = $this->page('offline', ['en' => 'Live']);
		$this->draft($nodeId, ['en' => 'Draft']);

		$node = $this->json($this->send('PATCH', '/api/nodes/offline', ['published' => false]));

		$this->assertFalse($node['published']);
		$this->assertSame('Draft', $node['fields']['title']);
		$this->assertNull($this->draftTitle($nodeId));
	}

	public function testDeletingSoftDeletesTheNodeAndOptionallyItsChildren(): void
	{
		$this->authenticateAs('editor');
		$parentId = $this->page('parent-page', ['en' => 'Parent']);
		$this->page('child-page', ['en' => 'Child'], parent: $parentId);
		$this->page('lonely', ['en' => 'Lonely']);

		$this->assertSame(204, $this->makeRequest('DELETE', '/api/nodes/lonely')->getStatusCode());
		$this->problem($this->makeRequest('GET', '/api/nodes/lonely'), 404);
		$this->assertNotNull($this->json($this->makeRequest('GET', '/api/nodes/lonely', ['query' => [
			'deleted' => 'true',
		]]))['deleted']);
		$this->problem($this->send('PATCH', '/api/nodes/lonely', ['hidden' => true]), 404);

		$this->problem($this->makeRequest('DELETE', '/api/nodes/parent-page'), 409);
		$this->assertSame(204, $this->makeRequest('DELETE', '/api/nodes/parent-page', ['query' => [
			'children' => 'true',
		]])->getStatusCode());
		$this->problem($this->makeRequest('GET', '/api/nodes/child-page'), 404);
	}

	public function testWritesNeedTheirPermissionsAndAreAttributedToTheTokensUser(): void
	{
		$this->page('anonymous-target', ['en' => 'Public']);

		$this->problem($this->send('PATCH', '/api/nodes/anonymous-target', ['hidden' => true]), 403);
		$this->problem($this->makeRequest('DELETE', '/api/nodes/anonymous-target'), 403);

		$this->authenticateAs('editor');
		$this->json($this->send('PATCH', '/api/nodes/anonymous-target', ['hidden' => true]));
		$editor = $this->db()->execute(
			"SELECT u.uid FROM cms.events e JOIN cms.nodes n ON n.node = e.node JOIN cms.users u ON u.usr = e.actor
				WHERE n.uid = 'anonymous-target' AND e.action = 'hidden'",
		)->one()['uid'];
		$this->assertStringStartsWith('test-auth-', $editor);
	}

	public function testALockedNodeRefusesWrites(): void
	{
		$this->authenticateAs('editor');
		$this->page('locked-page', ['en' => 'Locked']);
		$this->db()->execute("UPDATE cms.nodes SET locked = true WHERE uid = 'locked-page'")->run();

		$this->problem($this->send('PATCH', '/api/nodes/locked-page', ['hidden' => true]), 409);
		$this->problem($this->makeRequest('DELETE', '/api/nodes/locked-page'), 409);
		$this->assertNull(
			$this->db()->execute(
				"SELECT deleted FROM cms.nodes WHERE uid = 'locked-page'",
			)->one()['deleted'],
		);
	}

	public function testAWriteWaitsWhileAnotherSessionHoldsTheNode(): void
	{
		$this->authenticateAs('editor');
		$this->page('contested', ['en' => 'Contested']);
		$other = new Database($this->conn());
		$other->begin();
		$other->nodes->lock(['uid' => 'contested'])->run();
		// Waiting would block the single-threaded test; a timeout shows it.
		$this->db()->execute("SET LOCAL lock_timeout = '100ms'")->run();

		try {
			$response = $this->send('PATCH', '/api/nodes/contested', ['hidden' => true]);
		} finally {
			$other->rollback();
		}

		$this->assertGreaterThanOrEqual(500, $response->getStatusCode());
		$this->assertFalse(
			(bool) $this->db()->execute(
				"SELECT p.hidden FROM cms.nodes n LEFT JOIN cms.publications p ON p.node = n.node WHERE n.uid = 'contested'",
			)->one()['hidden'],
		);
	}

	public function testDeletingASubtreeStopsAtALockedDescendant(): void
	{
		$this->authenticateAs('editor');
		$parent = $this->page('open-parent', ['en' => 'Parent']);
		$this->page('locked-child', ['en' => 'Child'], $parent);
		$this->db()->execute("UPDATE cms.nodes SET locked = true WHERE uid = 'locked-child'")->run();

		$this->problem($this->makeRequest('DELETE', '/api/nodes/open-parent', ['query' => [
			'children' => 'true',
		]]), 409);
		$this->assertSame(
			0,
			(int) $this->db()->execute(
				"SELECT count(*) AS deleted FROM cms.nodes WHERE uid IN ('open-parent', 'locked-child') AND deleted IS NOT NULL",
			)->one()['deleted'],
		);
	}

	public function testAPatchPassesOverStoredValuesOfRemovedFields(): void
	{
		$this->authenticateAs('editor');
		$type = $this->db()->execute("SELECT type FROM cms.types WHERE handle = 'test-page'")->one();
		$this->createTestNode([
			'uid' => 'outgrown',
			'type' => (int) $type['type'],
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Old']],
				'removed' => ['type' => Text::class, 'value' => ['en' => 'Left over']],
			],
			'title' => ['en' => 'Old'],
		]);

		$node = $this->json($this->send('PATCH', '/api/nodes/outgrown?view=source', [
			'content' => ['title' => ['value' => ['en' => 'New']]],
		]));
		$this->assertSame('New', $node['content']['title']['value']['en']);

		$this->problem($this->send('PATCH', '/api/nodes/outgrown', [
			'content' => ['removed' => ['value' => ['en' => 'Again']]],
		]), 422);
	}

	public function testAParentTakesOnlyTheChildrenItsTypeAllows(): void
	{
		$this->authenticateAs('editor');
		$title = ['title' => ['value' => ['en' => 'Some title']]];
		$document = ['type' => 'test-document', 'content' => ['title' => ['value' => ['zxx' => 'A document']]]];
		$this->json($this->send('PUT', '/api/nodes/family', [
			'type' => 'test-hierarchy-parent',
			'content' => $title,
		]), 201);

		$child = $this->json($this->send('PUT', '/api/nodes/child', [
			'type' => 'test-hierarchy-child',
			'parent' => 'family',
			'content' => $title,
		]), 201);
		$this->assertSame('family', $child['parent']);

		foreach ([['POST', '/api/nodes'], ['PUT', '/api/nodes/stranger']] as [$method, $uri]) {
			$refused = $this->problem($this->send($method, $uri, [...$document, 'parent' => 'family']), 422);
			$this->assertSame(['parent'], $refused['errors'][0]['path']);
			$this->assertStringContainsString('test-hierarchy-parent', $refused['detail']);
			$this->assertStringContainsString('test-document', $refused['detail']);
		}

		// A stored node moves by the same rule.
		$this->json($this->send('PUT', '/api/nodes/stranger', $document), 201);
		$this->problem($this->send('PATCH', '/api/nodes/stranger', ['parent' => 'family']), 422);
		$this->problem($this->send('PUT', '/api/nodes/stranger', [...$document, 'parent' => 'family']), 422);
		$this->problem($this->send('PATCH', '/api/nodes/family', ['parent' => 'child']), 422);
		$this->assertNull($this->json($this->makeRequest('GET', '/api/nodes/stranger'))['parent']);

		$this->assertNull($this->json($this->send('PATCH', '/api/nodes/child', ['parent' => null]))['parent']);
		$this->assertSame(
			'family',
			$this->json($this->send('PATCH', '/api/nodes/child', ['parent' => 'family']))['parent'],
		);
	}

	public function testANodeKeepsAPlaceItsParentNoLongerAllows(): void
	{
		$this->authenticateAs('editor');
		$this->page('old-child', ['en' => 'Child'], $this->page('old-parent', ['en' => 'Parent']));

		$patched = $this->json($this->send('PATCH', '/api/nodes/old-child', [
			'parent' => 'old-parent',
			'content' => ['title' => ['value' => ['en' => 'Patched']]],
		]));
		$this->assertSame(['Patched', 'old-parent'], [$patched['title'], $patched['parent']]);

		// A node read in the source view can be written back as it is.
		$source = $this->json($this->makeRequest('GET', '/api/nodes/old-child?view=source'));
		$this->assertSame('old-parent', $this->json($this->send('PUT', '/api/nodes/old-child', $source))['parent']);

		$this->json($this->send('PATCH', '/api/nodes/old-child', ['parent' => null]));
		$this->problem($this->send('PATCH', '/api/nodes/old-child', ['parent' => 'old-parent']), 422);
	}

	public function testANodeCannotMoveBelowItsOwnDescendant(): void
	{
		$this->authenticateAs('editor');

		foreach (['upper' => null, 'lower' => 'upper'] as $uid => $parent) {
			$this->json($this->send('PUT', "/api/nodes/{$uid}", [
				'type' => 'test-hierarchy-parent',
				'parent' => $parent,
				'content' => ['title' => ['value' => ['en' => $uid]]],
			]), 201);
		}

		foreach (['upper', 'lower'] as $parent) {
			$refused = $this->problem($this->send('PATCH', '/api/nodes/upper', ['parent' => $parent]), 422);
			$this->assertSame(['parent'], $refused['errors'][0]['path']);
			$this->assertStringContainsString('upper', $refused['detail']);
		}

		$this->assertNull($this->json($this->makeRequest('GET', '/api/nodes/upper'))['parent']);
	}

	/** @param array<string, string> $title */
	private function page(string $uid, array $title, ?int $parent = null): int
	{
		$type = $this->db()->execute("SELECT type FROM cms.types WHERE handle = 'test-page'")->one();
		$nodeId = $this->createTestNode([
			'uid' => $uid,
			'type' => (int) $type['type'],
			'parent' => $parent,
			'content' => ['title' => ['type' => Text::class, 'value' => $title]],
			'title' => $title,
		]);
		$this->createTestPath($nodeId, "/test/{$uid}");

		return $nodeId;
	}

	/** @param array<string, string> $title */
	private function draft(int $nodeId, array $title): void
	{
		$this->createTestDraft($nodeId, ['title' => ['type' => Text::class, 'value' => $title]]);
	}

	/** @return ?array<string, string> */
	private function draftTitle(int $nodeId): ?array
	{
		$row = $this->db()->execute(
			'SELECT r.content FROM cms.drafts d JOIN cms.revisions r ON r.revision = d.revision WHERE d.node = :node',
			['node' => $nodeId],
		)->first();

		return $row === null ? null : json_decode($row['content'], true)['title']['value'];
	}

	/**
	 * @param array<array-key, mixed> $body
	 * @param array<string, string> $headers
	 */
	private function send(
		string $method,
		string $uri,
		array $body,
		array $headers = [],
		string $contentType = 'application/json',
	): ResponseInterface {
		return $this->makeRequest($method, $uri, [
			'body' => json_encode($body === [] ? new \stdClass() : $body),
			'headers' => ['Content-Type' => $contentType, ...$headers],
		]);
	}

	/** @return array<string, mixed> */
	private function json(ResponseInterface $response, int $status = 200): array
	{
		$this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());

		return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
	}

	/** @return array<string, mixed> */
	private function problem(ResponseInterface $response, int $status): array
	{
		$this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
		$this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

		return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
	}
}
