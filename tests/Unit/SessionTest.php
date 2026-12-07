<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Session;
use Cosray\Tests\TestCase;
use Cosray\Token;
use Cosray\User;

/**
 * @internal
 *
 * @coversNothing
 */
final class SessionTest extends TestCase
{
	protected function tearDown(): void
	{
		if (session_status() === PHP_SESSION_ACTIVE) {
			$_SESSION = [];
			session_unset();
			session_destroy();
		}

		parent::tearDown();
	}

	public function testAuthenticatedUserIdRoundTrip(): void
	{
		$session = new Session(['use_cookies' => 0], 'test-session');
		$session->start();
		$session->setUser($this->user('hash'));

		$this->assertSame(42, $session->authenticatedUserId());
	}

	public function testASessionStopsCountingOnceThePasswordChanged(): void
	{
		$session = new Session(['use_cookies' => 0], 'test-session');
		$session->start();
		$session->setUser($this->user('hash'));

		$this->assertTrue($session->holds($this->user('hash')));
		$this->assertFalse($session->holds($this->user('another hash')));
	}

	public function testASessionFindsItsCookieAfterACookielessOneInTheSameProcess(): void
	{
		$first = new Session([], 'test-session');
		$first->start();
		$id = $first->id();
		$first->set('kept', 'yes');
		$first->close();

		// An embedded editor's session, which a worker serves between two
		// requests of the panel. Destroying it leaves no id behind, as a new
		// request starts.
		session_id(str_repeat('a', 32));
		$cookieless = new Session(['use_cookies' => false, 'use_strict_mode' => false], 'test-session');
		$cookieless->start();
		$cookieless->destroy();
		$_COOKIE['test-session'] = $id;

		try {
			$session = new Session([], 'test-session');
			$session->start();
		} finally {
			unset($_COOKIE['test-session']);
		}

		$this->assertSame($id, $session->id());
		$this->assertSame('yes', $session->get('kept'));
	}

	private function user(string $hash): User
	{
		return new User([
			'usr' => 42,
			'uid' => 'someone',
			'email' => 'someone@example.com',
			'password' => $hash,
			'active' => true,
			'created' => '2024-01-01T00:00:00+00:00',
			'changed' => '2024-01-01T00:00:00+00:00',
			'deleted' => null,
		]);
	}

	public function testSignalActivityPersistsTimestamp(): void
	{
		$session = new Session(['use_cookies' => 0], 'test-session');
		$session->start();
		$session->signalActivity();

		$this->assertIsInt($session->lastActivity());
		$this->assertGreaterThan(0, $session->lastActivity());
	}

	public function testAuthTokenComesFromTheDefaultCookie(): void
	{
		$session = new Session(cookies: ['cosray_auth' => 'token-value']);

		$this->assertSame('token-value', $session->getAuthToken());
	}

	public function testAuthTokenComesFromTheNamedCookie(): void
	{
		$session = new Session(['use_cookies' => 0], 'test-session', cookies: [
			'cosray_auth' => 'other-value',
			'test-session_auth' => 'token-value',
		]);

		$this->assertSame('token-value', $session->getAuthToken());
	}

	public function testRememberedTokenIsReadableInTheSameRequest(): void
	{
		$session = new Session(['use_cookies' => 0], 'test-session');

		$session->remember(new Token('secret', 'token-value'), time() + 3600);
		$this->assertSame('token-value', $session->getAuthToken());

		$session->forgetRemembered();
		$this->assertNull($session->getAuthToken());
	}

	public function testReadsWithoutAnActiveSessionFindNothing(): void
	{
		$session = new Session(['use_cookies' => 0], 'test-session');

		$this->assertNull($session->authenticatedUserId());
		$this->assertNull($session->lastActivity());
		$this->assertTrue($session->holds($this->user('hash')));
	}
}
