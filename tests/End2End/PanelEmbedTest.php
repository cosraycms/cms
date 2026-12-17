<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Field\Textarea;
use Cosray\Panel\EmbedSessions;
use Cosray\Session;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Node\TestLocalesDocument;
use Override;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 *
 * @coversNothing
 */
final class PanelEmbedTest extends End2EndTestCase
{
	private const string ADMIN = 'https://admin.example';
	private const string KEY = '#^/panel/~([a-f0-9]{64})/node/#';

	protected function setUp(): void
	{
		parent::setUp();

		$this->app = $this->createApp(['api.path' => '/api', 'panel.embed' => [self::ADMIN]]);
		$this->loadFixtures('basic-types');
	}

	#[Override]
	protected function createBootstrap(Config $config): Bootstrap
	{
		$bootstrap = parent::createBootstrap($config);
		// Users of an embedding application: they edit embedded and never enter the panel.
		$bootstrap->policy()->role('member', 'Member');
		$bootstrap->policy()->allow('role:member', 'embed', 'read-nodes', 'edit-nodes');
		$bootstrap->policy()->role('reader', 'Reader');
		$bootstrap->policy()->allow('role:reader', 'embed', 'read-nodes');
		$bootstrap->node(TestLocalesDocument::class);

		return $bootstrap;
	}

	public function testAHandoffSignsInToThePanelOnce(): void
	{
		$this->authenticateAs('editor');
		$handoff = $this->handoff(['next' => '/node/doc']);

		$this->assertSame(201, $handoff['status']);
		$this->assertStringStartsWith('/panel/handoff/', $handoff['body']['url']);

		$first = $this->makeRequest('GET', $handoff['body']['url'], ['authToken' => '']);
		$this->assertSame(303, $first->getStatusCode());
		$this->assertSame('/panel/node/doc', $first->getHeaderLine('Location'));
		$this->assertResponseOk($this->makeRequest('GET', '/panel', ['authToken' => '']));

		$second = $this->makeRequest('GET', $handoff['body']['url'], ['authToken' => '']);
		$this->assertSame('/panel/login', $second->getHeaderLine('Location'));
	}

	public function testAHandoffKeepsTheUrlPrefix(): void
	{
		$this->app = $this->createApp([
			'api.path' => '/api',
			'app.url_prefix' => '/site',
			'panel.embed' => [self::ADMIN],
		]);
		$this->authenticateAs('editor');
		$this->document('doc');

		$signIn = $this->handoff(['next' => '/node/doc'], '/site/api')['body']['url'];
		$embed = $this->handoff(['edit' => 'doc'], '/site/api')['body']['url'];

		$this->assertStringStartsWith('/site/panel/handoff/', $signIn);
		$this->assertSame(
			'/site/panel/node/doc',
			$this->makeRequest('GET', $signIn, ['authToken' => ''])->getHeaderLine('Location'),
		);
		$this->assertMatchesRegularExpression('#^/site/panel/~[a-f0-9]{64}/node/doc$#', $embed);
		$this->assertResponseOk($this->makeRequest('GET', $embed, ['authToken' => '']));
	}

	public function testAHandoffLinksToTheConfiguredAddressWhateverAddressItWasAskedAt(): void
	{
		$this->app = $this->createApp([
			'api.path' => '/api',
			'app.url' => 'https://cms.example',
			'panel.embed' => [self::ADMIN],
		]);
		$this->authenticateAs('editor');
		$this->document('doc');

		$signIn = $this->handoff([], 'http://cms.internal:8080/api')['body']['url'];
		$embed = $this->handoff(['edit' => 'doc'], 'http://cms.internal:8080/api')['body']['url'];

		$this->assertStringStartsWith('https://cms.example/panel/handoff/', $signIn);
		$this->assertStringStartsWith('https://cms.example/panel/~', $embed);
	}

	public function testAnExpiredSignInLinkOpensNothing(): void
	{
		$this->authenticateAs('editor');
		$url = $this->handoff([])['body']['url'];
		$this->db()->execute("UPDATE cms.one_time_tokens SET created = now() - interval '6 minutes'")->run();

		$response = $this->makeRequest('GET', $url, ['authToken' => '']);

		$this->assertSame('/panel/login', $response->getHeaderLine('Location'));
	}

	public function testASignInLinkForAUserWithoutPanelAccessOpensNothing(): void
	{
		$usr = $this->createTestUser(['uid' => 'no-panel', 'role' => 'unknown-role']);
		$token = new \Cosray\Users($this->db())->createOneTimeToken($usr);

		$response = $this->makeRequest('GET', '/panel/handoff/' . $token, ['authToken' => '']);

		$this->assertSame('/panel/login', $response->getHeaderLine('Location'));
		$this->assertStringStartsWith('/panel/login', $this->makeRequest('GET', '/panel', [
			'authToken' => '',
		])->getHeaderLine('Location'));
	}

	public function testAHandoffNeedsTheTokenOfAPanelUser(): void
	{
		$this->assertSame(401, $this->handoff([])['status']);

		$this->defaultAuthToken = $this->createAuthenticatedUser('system');
		$this->assertSame(403, $this->handoff([])['status']);
	}

	public function testAUserWithEmbedAloneEditsEmbeddedAndGetsNoWayIntoThePanel(): void
	{
		$this->authenticateAs('member');
		$this->document('doc');

		$url = $this->handoff(['edit' => 'doc', 'fields' => ['intro']])['body']['url'] ?? '';
		$form = $this->makeRequest('GET', $url, ['authToken' => '']);
		$saved = $this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => ['HX-Request' => 'true', 'X-CSRF-Token' => $this->csrfTokenOf($form)],
			'body' => [
				'_complete' => '1',
				'apply' => 'publish',
				'content' => ['intro' => ['value' => ['en' => 'By a member']]],
			],
		]);

		$this->assertResponseOk($form);
		$this->assertResponseOk($saved);
		$this->assertSame(201, $this->handoff(['create' => 'test-document'])['status']);
		$this->assertSame(403, $this->handoff(['next' => '/node/doc'])['status']);
		$this->assertSame(403, $this->handoff([])['status']);
	}

	public function testAHandoffRefusesWhatItCannotOpen(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');

		$this->assertSame(400, $this->handoff(['next' => 'https://evil.example'])['status']);
		$this->assertSame(400, $this->handoff(['next' => '/node/doc', 'edit' => 'doc'])['status']);
		$this->assertSame(404, $this->handoff(['edit' => 'missing'])['status']);
		$this->assertSame(400, $this->handoff(['edit' => ['doc']])['status']);
		$this->document('binned');
		$this->db()->execute("UPDATE cms.nodes SET deleted = now() WHERE uid = 'binned'")->run();
		$this->assertSame(404, $this->handoff(['edit' => 'binned'])['status']);
		$this->assertSame(404, $this->handoff(['edit' => 'binned', 'within' => ['internalId' => 'an-id']])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'fields' => ['unknown']])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'fields' => 'intro'])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'locales' => ['xx']])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'locale' => 'xx'])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'locale' => ['de']])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'locales' => ['de'], 'locale' => 'en'])['status']);
		$this->assertSame(400, $this->handoff(['create' => 'unknown-type'])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'close' => 'yes'])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'scheme' => 'blue'])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'publish' => 'no'])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'title' => ' '])['status']);
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'title' => ['Title']])['status']);

		foreach ([
			['title' => 'Plain'],
			['title' => ['value' => 'Plain']],
			['unknown' => ['value' => ['zxx' => 'Value']]],
			['title'],
		] as $content) {
			$status = $this->handoff(['create' => 'test-document', 'content' => $content])['status'];
			$this->assertContains($status, [400, 422], json_encode($content));
		}
	}

	public function testAHandoffRefusesABodyThatIsNoJsonObject(): void
	{
		$this->authenticateAs('editor');

		foreach (['{', '"doc"', '["doc"]'] as $body) {
			$response = $this->makeRequest('POST', '/api/handoff', [
				'body' => $body,
				'headers' => ['Content-Type' => 'application/json'],
			]);

			$this->assertSame(400, $response->getStatusCode(), $body);
		}
	}

	public function testAHandoffOpensNoEditorForWhatTheUserMayNotChange(): void
	{
		$this->authenticateAs('reader');
		$this->document('doc');

		$this->assertSame(403, $this->handoff(['edit' => 'doc'])['status']);
		$this->assertSame(403, $this->handoff(['create' => 'test-document'])['status']);
		$this->assertSame(404, $this->handoff(['edit' => 'missing'])['status']);
	}

	public function testAHandoffOpensNoEditorForALockedNode(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$this->db()->execute("UPDATE cms.nodes SET locked = true WHERE uid = 'doc'")->run();

		$this->assertSame(409, $this->handoff(['edit' => 'doc'])['status']);
	}

	public function testWithoutEmbedOriginsNoEditorIsHandedOff(): void
	{
		$this->app = $this->createApp(['api.path' => '/api']);
		$this->authenticateAs('editor');
		$this->document('plain');

		$this->assertSame(400, $this->handoff(['edit' => 'plain'])['status']);
		$this->assertSame(201, $this->handoff(['next' => '/node/plain'])['status']);
	}

	public function testTheEmbeddedEditorWorksWithoutCookiesAndShowsOnlyTheAskedFields(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$handoff = $this->handoff(['edit' => 'doc', 'fields' => ['intro']]);

		$this->assertSame(201, $handoff['status'], json_encode($handoff['body']));
		$this->assertMatchesRegularExpression('#^/panel/~[a-f0-9]{64}/node/doc$#', $handoff['body']['url']);
		$base = $this->base($handoff['body']['url']);

		$response = $this->makeRequest('GET', $handoff['body']['url'], ['authToken' => '']);
		$html = $this->getHtmlResponse($response);

		$this->assertResponseOk($response);
		$this->assertSame([], $response->getHeader('Set-Cookie'));
		$this->assertSame("frame-ancestors 'self' " . self::ADMIN, $response->getHeaderLine('Content-Security-Policy'));
		$this->assertSame('same-origin', $response->getHeaderLine('Referrer-Policy'));
		$this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
		$this->assertStringContainsString('data-embed-uid="doc"', $html);
		$this->assertStringContainsString('data-embed-cancel', $html);
		$this->assertStringNotContainsString('data-embed-close', $html);
		$this->assertStringContainsString('name="apply" value="publish"', $html);
		$this->assertStringContainsString('content[intro]', $html);
		$this->assertStringNotContainsString('content[title]', $html);
		$this->assertStringNotContainsString('cms-shell', $html);
		$this->assertStringContainsString('action="' . $base . '/node/doc"', $html);
		$this->assertStringContainsString('window.COSRAY_BASE_PATH = "' . $base . '/"', $html);
	}

	public function testAnEmbedOpenedToCloseOffersToSaveAndClose(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');

		foreach ([
			$this->handoff(['edit' => 'doc', 'close' => true]),
			$this->handoff(['create' => 'test-document', 'close' => true]),
		] as $handoff) {
			$this->assertSame(201, $handoff['status'], json_encode($handoff['body']));
			$html = $this->getHtmlResponse($this->makeRequest('GET', $handoff['body']['url'], ['authToken' => '']));

			$this->assertStringContainsString('data-embed-close', $html);
		}
	}

	public function testAnEmbedSaysItIsEmbeddedAndTakesTheSchemeOfItsHost(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');

		$plain = $this->getHtmlResponse($this->makeRequest(
			'GET',
			$this->handoff(['edit' => 'doc'])['body']['url'],
			['authToken' => ''],
		));
		$dark = $this->getHtmlResponse($this->makeRequest(
			'GET',
			$this->handoff(['edit' => 'doc', 'scheme' => 'dark'])['body']['url'],
			['authToken' => ''],
		));
		$panel = $this->getHtmlResponse($this->makeRequest('GET', '/panel/node/doc'));

		$this->assertMatchesRegularExpression('#<html [^>]*data-embedded[ >]#', $plain);
		$this->assertStringContainsString('<meta name="color-scheme" content="light dark">', $plain);
		$this->assertDoesNotMatchRegularExpression('#<html [^>]*data-theme=#', $plain);
		$this->assertMatchesRegularExpression('#<html [^>]*data-theme="dark"#', $dark);
		$this->assertStringContainsString('<meta name="color-scheme" content="dark">', $dark);
		$this->assertDoesNotMatchRegularExpression('#<html [^>]*data-embedded#', $panel);
	}

	public function testTheEmbeddedEditorSavesOnlyItsFields(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$url = $this->handoff(['edit' => 'doc', 'fields' => ['intro']])['body']['url'];
		$token = $this->csrfTokenOf($this->makeRequest('GET', $url, ['authToken' => '']));

		$response = $this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => ['HX-Request' => 'true', 'X-CSRF-Token' => $token],
			'body' => [
				'_complete' => '1',
				'apply' => 'publish',
				'handle' => 'forged-handle',
				'content' => [
					'title' => ['value' => ['zxx' => 'Forged title']],
					'intro' => ['value' => ['en' => 'Embedded intro']],
				],
			],
		]);

		$this->assertResponseOk($response);
		$row = $this->db()->execute("SELECT content FROM cms.nodes WHERE uid = 'doc'")->one();
		$content = json_decode((string) $row['content'], true);
		$this->assertSame('A document', $content['title']['value']['zxx']);
		$this->assertSame('Embedded intro', $content['intro']['value']['en']);
		$this->assertSame(0, (int) $this->db()->execute('SELECT count(*) AS n FROM cms.handles')->one()['n']);
	}

	public function testAnEmbedThatLeavesPublicationToTheApplicationSavesTheMainVersionAsItIs(): void
	{
		$this->authenticateAs('editor');
		$this->document('online');
		$this->document('offline', published: false);

		foreach (['online' => true, 'offline' => false] as $uid => $published) {
			$url = $this->handoff(['edit' => $uid, 'publish' => false])['body']['url'];
			$html = $this->getHtmlResponse($this->makeRequest('GET', $url, ['authToken' => '']));
			$this->assertHtmlNodeMissing('//input[@name="apply"]', $html);

			// A form that asks to publish all the same does not.
			$response = $this->makeRequest('POST', $url, [
				'authToken' => '',
				'csrf' => false,
				'headers' => [
					'HX-Request' => 'true',
					'X-CSRF-Token' => $this->csrfTokenOf($this->makeRequest('GET', $url, ['authToken' => ''])),
				],
				'body' => [
					'_complete' => '1',
					'apply' => 'publish',
					'content' => [
						'title' => ['value' => ['zxx' => 'A document']],
						'intro' => ['value' => ['en' => "Saved {$uid}"]],
					],
				],
			]);

			$this->assertResponseOk($response);
			$row = $this->db()->execute(
				'SELECT n.content, p.published, (SELECT count(*) FROM cms.drafts d WHERE d.node = n.node) AS drafts
					FROM cms.nodes n JOIN cms.publications p ON p.node = n.node WHERE n.uid = :uid',
				['uid' => $uid],
			)->one();
			$this->assertSame("Saved {$uid}", json_decode((string) $row['content'], true)['intro']['value']['en']);
			$this->assertSame($published, (bool) $row['published']);
			$this->assertSame(0, (int) $row['drafts']);
		}
	}

	public function testAnEmbedThatLeavesPublicationToTheApplicationCreatesNodesOffline(): void
	{
		$this->authenticateAs('editor');
		$url = $this->handoff(['create' => 'test-document', 'publish' => false])['body']['url'];

		$this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => ['X-CSRF-Token' => $this->csrfTokenOf($this->makeRequest('GET', $url, ['authToken' => '']))],
			'body' => [
				'uid' => 'created-offline',
				'apply' => 'publish',
				'content' => ['title' => ['value' => ['zxx' => 'Created offline']]],
				'_complete' => '1',
			],
		]);

		$row = $this->db()->execute(
			"SELECT p.published FROM cms.nodes n JOIN cms.publications p ON p.node = n.node
				WHERE n.uid = 'created-offline'",
		)->one();
		$this->assertFalse((bool) $row['published']);
	}

	public function testAnEmbedThatLeavesPublicationToTheApplicationShowsWhetherTheNodeIsOnline(): void
	{
		$this->authenticateAs('editor');
		$this->document('online');
		$this->document('offline', published: false);
		$head = fn(array $body): string => $this->getHtmlResponse($this->makeRequest(
			'GET',
			$this->handoff($body)['body']['url'],
			['authToken' => ''],
		));

		$this->assertHtmlNodeExists(
			'//*[@id="editor-publication"][contains(@class, "is-published")][normalize-space()="Online"]',
			$head(['edit' => 'online', 'publish' => false]),
		);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-publication"][contains(@class, "is-unpublished")][normalize-space()="Offline"]',
			$head(['edit' => 'offline', 'publish' => false]),
		);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-publication"][normalize-space()="Offline"]',
			$head(['create' => 'test-document', 'publish' => false]),
		);
		// A save publishes, or the type has no publication: nothing to say.
		$this->assertHtmlNodeMissing('//*[@id="editor-publication"]', $head(['edit' => 'offline']));
		$this->assertHtmlNodeMissing(
			'//*[@id="editor-publication"]',
			$head(['create' => 'test-submission', 'publish' => false]),
		);
	}

	public function testAnEmbedNamesTheNodeAsTheApplicationDoes(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$head = fn(array $body): string => $this->getHtmlResponse($this->makeRequest(
			'GET',
			$this->handoff($body)['body']['url'],
			['authToken' => ''],
		));

		$this->assertHtmlNodeExists(
			'//h1[normalize-space()="Carado <T338> – Description"]',
			$head(['edit' => 'doc', 'title' => ' Carado <T338> – Description ']),
		);
		$this->assertHtmlNodeExists(
			'//h1[normalize-space()="Draft"]',
			$head(['create' => 'test-document', 'title' => 'Draft']),
		);
		$this->assertHtmlNodeExists('//h1[normalize-space()="A document"]', $head(['edit' => 'doc']));
	}

	public function testAnEmbedPublishesWithEachSaveByDefault(): void
	{
		$this->authenticateAs('editor');
		$this->document('offline', published: false);
		$url = $this->handoff(['edit' => 'offline'])['body']['url'];

		$this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => [
				'HX-Request' => 'true',
				'X-CSRF-Token' => $this->csrfTokenOf($this->makeRequest('GET', $url, ['authToken' => ''])),
			],
			'body' => [
				'_complete' => '1',
				'apply' => 'publish',
				'content' => ['title' => ['value' => ['zxx' => 'A document']]],
			],
		]);

		$row = $this->db()->execute(
			"SELECT p.published FROM cms.nodes n JOIN cms.publications p ON p.node = n.node WHERE n.uid = 'offline'",
		)->one();
		$this->assertTrue((bool) $row['published']);
	}

	public function testAnEmbedReachesOnlyItsNodeAndTheEditorsRoutes(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$this->document('other');
		$base = $this->base($this->handoff(['edit' => 'doc'])['body']['url']);

		$this->assertResponseOk($this->makeRequest('GET', $base . '/node/doc', ['authToken' => '']));
		$this->assertRefused($base, $this->makeRequest('GET', $base . '/node/other', ['authToken' => '']));
		$this->assertRefused($base, $this->makeRequest('GET', $base . '/node/create/test-document', [
			'authToken' => '',
		]));
		$this->assertSame(404, $this->makeRequest('GET', $base . '/users', ['authToken' => ''])->getStatusCode());
		$this->assertSame(204, $this->makeRequest('GET', $base . '/alive', ['authToken' => ''])->getStatusCode());
	}

	public function testAnEmbedWithoutTheLibraryUploadsAndBrowsesNothing(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$scripted = ['authToken' => '', 'headers' => ['HX-Request' => 'true']];

		$open = $this->handoff(['edit' => 'doc'])['body']['url'];
		$this->assertStringContainsString(
			'"library":true',
			$this->getHtmlResponse($this->makeRequest('GET', $open, ['authToken' => ''])),
		);
		$this->assertResponseOk($this->makeRequest('GET', $this->base($open) . '/media/picker', $scripted));

		$closed = $this->handoff(['edit' => 'doc', 'library' => false])['body']['url'];
		$this->assertStringContainsString(
			'"library":false',
			$this->getHtmlResponse($this->makeRequest('GET', $closed, ['authToken' => ''])),
		);

		foreach (['/media/picker', '/media/search?q=a'] as $path) {
			$refused = $this->makeRequest('GET', $this->base($closed) . $path, $scripted);
			$this->assertSame(403, $refused->getStatusCode(), $path);
		}

		// A string is kept free for a part of the library.
		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'library' => 'tenant-1'])['status']);
	}

	public function testAnEmbedWithoutPagesFindsNoneToLinkTo(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$this->document('other');

		$open = $this->handoff(['edit' => 'doc'])['body']['url'];
		$this->assertStringContainsString(
			'"pages":true',
			$this->getHtmlResponse($this->makeRequest('GET', $open, ['authToken' => ''])),
		);
		$this->assertSame(['other'], $this->picked($this->base($open) . '/reference/nodes?node=doc'));

		$closed = $this->handoff(['edit' => 'doc', 'pages' => false])['body']['url'];
		$this->assertStringContainsString(
			'"pages":false',
			$this->getHtmlResponse($this->makeRequest('GET', $closed, ['authToken' => ''])),
		);
		$refused = $this->makeRequest('GET', $this->base($closed) . '/reference/nodes?node=doc', [
			'authToken' => '',
			'headers' => ['HX-Request' => 'true'],
		]);
		$this->assertSame(403, $refused->getStatusCode());

		$this->assertSame(400, $this->handoff(['edit' => 'doc', 'pages' => 'no'])['status']);
	}

	public function testAnEmbedLimitedByAFilterOpensFindsAndNamesOnlyItsNodes(): void
	{
		$this->authenticateAs('editor');
		$this->document('mine', 'tenant-1');
		$this->document('also-mine', 'tenant-1');
		$this->document('theirs', 'tenant-2');
		$within = ['internalId' => 'tenant-1'];

		$this->assertSame(404, $this->handoff(['edit' => 'theirs', 'within' => $within])['status']);

		$limited = $this->base($this->handoff(['edit' => 'mine', 'within' => $within])['body']['url']);
		$open = $this->base($this->handoff(['edit' => 'mine'])['body']['url']);
		$named = '/reference/labels?uids=also-mine,theirs';

		$this->assertSame(['also-mine'], $this->picked($limited . '/reference/nodes?node=mine'));
		$this->assertSame(['also-mine'], $this->picked($limited . $named));
		$this->assertEqualsCanonicalizing(
			['also-mine', 'theirs'],
			$this->picked($open . '/reference/nodes?node=mine'),
		);
		$this->assertSame(['also-mine', 'theirs'], $this->picked($open . $named));
	}

	public function testAHandoffRefusesAFilterItCannotApply(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');

		// The last names a builtin that is none of a client's.
		foreach (['tenant-1', [], [['internalId' => 'tenant-1']], ['or' => 'tenant-1'], ['creator' => 1]] as $within) {
			$status = $this->handoff(['edit' => 'doc', 'within' => $within])['status'];
			$this->assertSame(400, $status, json_encode($within));
		}
	}

	public function testAnEmbedThatNamesItsLocalesEditsThoseAndNeedsTheFirst(): void
	{
		$this->authenticateAs('editor');
		$open = fn(array $locales): string => $this->handoff([
			'create' => 'test-locales-document',
			'fields' => ['name'],
			...$locales,
		])['body']['url'];
		$create = fn(string $url, string $uid): ResponseInterface => $this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => ['X-CSRF-Token' => $this->csrfTokenOf($this->makeRequest('GET', $url, ['authToken' => '']))],
			'body' => [
				'uid' => $uid,
				'content' => ['name' => ['value' => ['de' => 'Nur deutsch']]],
				'_complete' => '1',
			],
		]);

		$stored = fn(string $uid): ?array => $this->db()->execute('SELECT content FROM cms.nodes WHERE uid = :uid', [
			'uid' => $uid,
		])->first();

		$german = $open(['locales' => ['de']]);
		$html = $this->getHtmlResponse($this->makeRequest('GET', $german, ['authToken' => '']));
		$this->assertStringContainsString('content[name][value][de]', $html);
		$this->assertStringNotContainsString('content[name][value][en]', $html);

		// The configured default, `en`, has no name.
		$create($open([]), 'named-nowhere');
		$this->assertNull($stored('named-nowhere'));

		$created = $create($german, 'named-in-german');
		$this->assertSame(
			$this->base($german) . '/node/named-in-german?created=1',
			$created->getHeaderLine('Location'),
		);
		$this->assertNotNull($stored('named-in-german'));
	}

	public function testAHandoffOpensTheEditorInTheLocaleItNames(): void
	{
		$this->authenticateAs('editor');
		$url = $this->handoff(['create' => 'test-locales-document', 'locale' => 'de'])['body']['url'];

		$this->assertStringEndsWith('/node/create/test-locales-document?locale=de', $url);
		$html = $this->getHtmlResponse($this->makeRequest('GET', $url, ['authToken' => '']));
		$this->assertHtmlNodeExists('//form[@data-content-locale-start="de"]', $html);
	}

	public function testAnEmbedThatNamesItsLocalesLeavesTheOthersAsTheyAre(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$this->db()->execute(
			"UPDATE cms.nodes SET content = jsonb_set(content, '{intro}', :intro::jsonb) WHERE uid = 'doc'",
			['intro' => json_encode(['type' => Textarea::class, 'value' => ['en' => 'An intro', 'de' => 'Alt']])],
		)->run();
		$url = $this->handoff(['edit' => 'doc', 'locales' => ['de']])['body']['url'];

		$response = $this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => [
				'HX-Request' => 'true',
				'X-CSRF-Token' => $this->csrfTokenOf($this->makeRequest('GET', $url, ['authToken' => ''])),
			],
			'body' => [
				'_complete' => '1',
				'apply' => 'publish',
				'content' => [
					'title' => ['value' => ['zxx' => 'A document']],
					'intro' => ['value' => ['de' => 'Neu']],
				],
			],
		]);

		$this->assertResponseOk($response);
		$row = $this->db()->execute("SELECT content FROM cms.nodes WHERE uid = 'doc'")->one();
		// The database orders the keys.
		$this->assertEquals(
			['en' => 'An intro', 'de' => 'Neu'],
			json_decode((string) $row['content'], true)['intro']['value'],
		);
	}

	public function testWhatAnEmbedRefusesShowsItsOwnPageInTheFrame(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$this->document('other');
		$base = $this->base($this->handoff(['edit' => 'doc'])['body']['url']);

		// The page a refused page load leads to, and an address that is none of the editor's.
		foreach (['/unavailable', '/users', '/node/doc/unknown/page'] as $path) {
			$page = $this->makeRequest('GET', $base . $path, ['authToken' => '']);
			$html = $this->getHtmlResponse($page);

			$this->assertSame(404, $page->getStatusCode());
			$this->assertStringContainsString('data-embed-cancel', $html);
			$this->assertStringContainsString('data-embed-uid="doc"', $html);
			$this->assertMatchesRegularExpression('#<html [^>]*data-embedded[ >]#', $html);
			$this->assertSame("frame-ancestors 'self' " . self::ADMIN, $page->getHeaderLine('Content-Security-Policy'));
			$this->assertSame('no-store', $page->getHeaderLine('Cache-Control'));
		}

		// A script's request keeps its status and loads no page.
		$scripted = $this->makeRequest('GET', $base . '/node/other', [
			'authToken' => '',
			'headers' => ['HX-Request' => 'true'],
		]);
		$this->assertSame(403, $scripted->getStatusCode());
	}

	public function testTheKeyOfAnEmbedIsNoPanelSessionCookie(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');
		$url = $this->handoff(['edit' => 'doc', 'fields' => ['intro']])['body']['url'];

		// What PHP does with a session cookie: its value becomes the session id.
		session_id(substr($this->base($url), strlen('/panel/~')));
		$response = $this->makeRequest('GET', '/panel/node/doc', ['authToken' => '']);

		$this->assertSame(303, $response->getStatusCode());
		$this->assertStringStartsWith('/panel/login', $response->getHeaderLine('Location'));
	}

	public function testEmbedsKeepToThemselvesNextToEachOtherAndAPanelSession(): void
	{
		$this->authenticateAs('editor');
		$this->document('first');
		$this->document('second');
		$signIn = $this->handoff([])['body']['url'];
		$first = $this->base($this->handoff(['edit' => 'first'])['body']['url']);
		$second = $this->base($this->handoff(['edit' => 'second'])['body']['url']);
		$this->makeRequest('GET', $signIn, ['authToken' => '']);
		$panel = (string) session_id();

		$this->assertResponseOk($this->makeRequest('GET', $first . '/node/first', ['authToken' => '']));
		$this->assertResponseOk($this->makeRequest('GET', $second . '/node/second', ['authToken' => '']));
		$this->assertRefused($first, $this->makeRequest('GET', $first . '/node/second', ['authToken' => '']));
		$this->assertRefused($second, $this->makeRequest('GET', $second . '/node/first', ['authToken' => '']));

		$this->assertSame($panel, session_id());
		$this->assertResponseOk($this->makeRequest('GET', '/panel', ['authToken' => '']));
	}

	public function testAnUnknownOrEndedEmbedLeadsToThePageThatTellsTheFrame(): void
	{
		$unknown = '/panel/~' . str_repeat('0', 64) . '/node/doc';

		$response = $this->makeRequest('GET', $unknown, ['authToken' => '']);
		$this->assertSame(303, $response->getStatusCode());
		$this->assertSame('/panel/~expired', $response->getHeaderLine('Location'));

		// A script's request is told and goes nowhere: the editor stays open.
		foreach ([['HX-Request' => 'true'], ['X-Requested-With' => 'xmlhttprequest']] as $headers) {
			$scripted = $this->makeRequest('POST', $unknown, ['authToken' => '', 'headers' => $headers]);
			$this->assertSame(401, $scripted->getStatusCode());
			$this->assertSame('cosray:embed-expired', $scripted->getHeaderLine('HX-Trigger'));
			$this->assertFalse($scripted->hasHeader('HX-Redirect'));
			$this->assertFalse($scripted->hasHeader('Location'));
		}

		$page = $this->makeRequest('GET', '/panel/~expired', ['authToken' => '']);
		$html = $this->getHtmlResponse($page);
		$this->assertResponseOk($page);
		$this->assertStringContainsString('data-embed-expired', $html);
		$this->assertStringContainsString(json_encode([self::ADMIN], JSON_UNESCAPED_SLASHES), $html);
	}

	public function testAnEmbedEndsWhenUnusedOrTooOld(): void
	{
		$this->authenticateAs('editor');
		$this->document('doc');

		$unopened = $this->handoff(['edit' => 'doc'])['body']['url'];
		$this->age($this->base($unopened), opened: EmbedSessions::OPEN + 1, seen: null);
		$this->assertSame(303, $this->makeRequest('GET', $unopened, ['authToken' => ''])->getStatusCode());

		$idle = $this->handoff(['edit' => 'doc'])['body']['url'];
		$this->assertResponseOk($this->makeRequest('GET', $idle, ['authToken' => '']));
		$this->age($this->base($idle), opened: 60, seen: EmbedSessions::IDLE + 1);
		$this->assertSame(303, $this->makeRequest('GET', $idle, ['authToken' => ''])->getStatusCode());

		$old = $this->handoff(['edit' => 'doc'])['body']['url'];
		$this->age($this->base($old), opened: EmbedSessions::MAX + 1, seen: 1);
		$this->assertSame(303, $this->makeRequest('GET', $old, ['authToken' => ''])->getStatusCode());
	}

	public function testEmbeddedCreationPrefillsContentAndMovesOnToTheNewNode(): void
	{
		$this->authenticateAs('editor');
		$url = $this->handoff([
			'create' => 'test-document',
			'content' => ['title' => ['value' => ['zxx' => 'Prefilled title']]],
			'fields' => ['title'],
		])['body']['url'];
		$base = $this->base($url);

		$this->assertSame($base . '/node/create/test-document', $url);
		$form = $this->makeRequest('GET', $url, ['authToken' => '']);
		$this->assertStringContainsString('Prefilled title', $this->getHtmlResponse($form));

		$created = $this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => ['X-CSRF-Token' => $this->csrfTokenOf($form)],
			'body' => [
				'uid' => 'embedded-new',
				'content' => ['title' => ['value' => ['zxx' => 'Created inside']]],
				'_complete' => '1',
			],
		]);

		$this->assertSame(303, $created->getStatusCode());
		$this->assertSame($base . '/node/embedded-new?created=1', $created->getHeaderLine('Location'));
		$this->assertStringContainsString(
			'data-embed-created',
			$this->getHtmlResponse($this->makeRequest('GET', $base . '/node/embedded-new?created=1', [
				'authToken' => '',
			])),
		);
		$this->assertRefused($base, $this->makeRequest('GET', $url, ['authToken' => '']));
	}

	public function testEmbeddedCreationHasHtmxOpenTheNewNodesEditor(): void
	{
		$this->authenticateAs('editor');
		$url = $this->handoff(['create' => 'test-document', 'fields' => ['title']])['body']['url'];
		$form = $this->makeRequest('GET', $url, ['authToken' => '']);

		$created = $this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => ['HX-Request' => 'true', 'X-CSRF-Token' => $this->csrfTokenOf($form)],
			'body' => [
				'uid' => 'embedded-htmx',
				'content' => ['title' => ['value' => ['zxx' => 'Created by htmx']]],
				'_complete' => '1',
			],
		]);

		// The form swaps nothing, so a followed redirect would not show.
		$this->assertResponseOk($created);
		$location = json_decode($created->getHeaderLine('HX-Location'), true);
		$this->assertSame($this->base($url) . '/node/embedded-htmx?created=1', $location['path'] ?? null);
		$this->assertSame('#main', $location['target'] ?? null);
	}

	public function testEmbeddedCreationStoresTheGivenValuesOfFieldsTheFormDoesNotSet(): void
	{
		$this->authenticateAs('editor');
		// `intro` is outside the embed's fields; `internalId` is among them, but hidden and immutable.
		$url = $this->handoff([
			'create' => 'test-document',
			'content' => [
				'intro' => ['value' => ['en' => 'Given intro']],
				'internalId' => ['value' => ['zxx' => 'given-id']],
			],
			'fields' => ['title', 'internalId'],
		])['body']['url'];
		$form = $this->makeRequest('GET', $url, ['authToken' => '']);

		$created = $this->makeRequest('POST', $url, [
			'authToken' => '',
			'csrf' => false,
			'headers' => ['X-CSRF-Token' => $this->csrfTokenOf($form)],
			'body' => [
				'uid' => 'embedded-given',
				'content' => [
					'title' => ['value' => ['zxx' => 'Typed title']],
					'intro' => ['value' => ['en' => 'Forged intro']],
					'internalId' => ['value' => ['zxx' => 'forged-id']],
				],
				'_complete' => '1',
			],
		]);

		$this->assertSame(303, $created->getStatusCode());
		$row = $this->db()->execute("SELECT content FROM cms.nodes WHERE uid = 'embedded-given'")->one();
		$content = json_decode((string) $row['content'], true);
		$this->assertSame('Typed title', $content['title']['value']['zxx']);
		$this->assertSame('Given intro', $content['intro']['value']['en']);
		$this->assertSame('given-id', $content['internalId']['value']['zxx']);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function handoff(array $body, string $api = '/api'): array
	{
		$response = $this->makeRequest('POST', $api . '/handoff', [
			'body' => $body === [] ? '' : json_encode($body),
			'headers' => ['Content-Type' => 'application/json'],
		]);

		return [
			'status' => $response->getStatusCode(),
			'body' => json_decode((string) $response->getBody(), true) ?? [],
		];
	}

	/**
	 * The uids a picker's request answers with.
	 *
	 * @return list<string>
	 */
	private function picked(string $url): array
	{
		$response = $this->makeRequest('GET', $url, ['authToken' => '', 'headers' => ['HX-Request' => 'true']]);
		$this->assertResponseOk($response);

		return array_column(json_decode((string) $response->getBody(), true)['nodes'], 'uid');
	}

	/** A page load the embed refuses leads to its own page instead of showing anything. */
	private function assertRefused(string $base, ResponseInterface $response): void
	{
		$this->assertSame(303, $response->getStatusCode());
		$this->assertSame($base . '/unavailable', $response->getHeaderLine('Location'));
	}

	/** The embed's panel base, `/panel/~{key}`, of a handed-off editor URL. */
	private function base(string $url): string
	{
		$this->assertMatchesRegularExpression(self::KEY, $url);

		return substr($url, 0, strpos($url, '/node/'));
	}

	private function csrfTokenOf(ResponseInterface $response): string
	{
		preg_match('#<meta name="csrf-token" content="([^"]+)">#', $this->getHtmlResponse($response), $match);

		return $match[1] ?? '';
	}

	/** Moves the session's clock back: opened and last seen so many seconds ago. */
	private function age(string $base, int $opened, ?int $seen): void
	{
		$previous = (string) session_id();
		$session = new Session(['use_cookies' => false, 'use_strict_mode' => true, 'cache_limiter' => '']);
		session_id(substr($base, strlen('/panel/~')));
		$session->start();
		$data = $session->get('cosray_embed');
		$session->set('cosray_embed', [
			...$data,
			'opened' => time() - $opened,
			'seen' => $seen === null ? null : time() - $seen,
		]);
		$session->close();
		session_id($previous);
	}

	private function document(string $uid, string $internalId = 'an-id', bool $published = true): void
	{
		$type = (int) $this->db()->execute("SELECT type FROM cms.types WHERE handle = 'test-document'")->one()['type'];
		$this->createTestNode([
			'uid' => $uid,
			'type' => $type,
			'published' => $published,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['zxx' => 'A document']],
				'internalId' => ['type' => Text::class, 'value' => ['zxx' => $internalId]],
			],
		]);
	}
}
