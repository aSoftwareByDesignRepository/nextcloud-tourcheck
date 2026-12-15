<?php

declare(strict_types=1);

namespace OCA\TourCheck\Controller {
	// Fixture: a controller that lives inside the guarded namespace. PHPUnit
	// mocks land in a Mock_* namespace and would be (correctly) skipped.
	class SessionCsrfProbeController extends \OCP\AppFramework\Controller
	{
		public function __construct()
		{
		}
	}
}

namespace OCA\TourCheck\Tests\Unit\Middleware {

use OCA\TourCheck\Exception\SessionCsrfException;
use OCA\TourCheck\Middleware\SessionCsrfMiddleware;
use OCA\TourCheck\Service\CsrfTokenValidator;
use OCA\TourCheck\Tests\Support\CatalogL10n;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

final class SessionCsrfMiddlewareTest extends TestCase
{
	private function request(array $opts): IRequest
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn($opts['method'] ?? 'POST');
		$request->method('getHeader')->willReturnCallback(
			fn (string $name) => match (strtolower($name)) {
				'authorization' => $opts['authorization'] ?? '',
				'requesttoken' => $opts['headerToken'] ?? '',
				default => '',
			},
		);
		$request->method('getParam')->willReturnCallback(
			fn (string $name) => $name === 'requesttoken' ? ($opts['paramToken'] ?? null) : null,
		);
		return $request;
	}

	private function session(bool $loggedIn): IUserSession
	{
		$session = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$session->method('getUser')->willReturn($loggedIn ? $user : null);
		return $session;
	}

	private function validator(bool $valid): CsrfTokenValidator
	{
		$validator = $this->createMock(CsrfTokenValidator::class);
		$validator->method('isValid')->willReturn($valid);
		return $validator;
	}

	private function l10nFactory(?IL10N $l10n = null): IFactory
	{
		if ($l10n === null) {
			$l10n = $this->createMock(IL10N::class);
			$l10n->method('t')->willReturnCallback(static fn (string $text) => $text);
		}
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);
		return $factory;
	}

	private function controller(): object
	{
		return new \OCA\TourCheck\Controller\SessionCsrfProbeController();
	}

	/** The whole point of the middleware: OCS-APIRequest must not open the door. */
	public function testSessionMutationWithOcsHeaderButNoTokenIsRejected(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request(['headerToken' => '']),
			$this->session(true),
			$this->validator(true),
			$this->l10nFactory(),
		);
		$this->expectException(SessionCsrfException::class);
		$mw->beforeController($this->controller(), 'createSite');
	}

	public function testSessionMutationWithInvalidTokenIsRejected(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request(['headerToken' => 'bogus']),
			$this->session(true),
			$this->validator(false),
			$this->l10nFactory(),
		);
		$this->expectException(SessionCsrfException::class);
		$mw->beforeController($this->controller(), 'createSite');
	}

	public function testSessionMutationWithValidTokenPasses(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request(['headerToken' => 'good']),
			$this->session(true),
			$this->validator(true),
			$this->l10nFactory(),
		);
		$mw->beforeController($this->controller(), 'createSite');
		$this->addToAssertionCount(1);
	}

	public function testParamTokenIsAccepted(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request(['paramToken' => 'good']),
			$this->session(true),
			$this->validator(true),
			$this->l10nFactory(),
		);
		$mw->beforeController($this->controller(), 'createSite');
		$this->addToAssertionCount(1);
	}

	public function testGetRequestIsNeverChecked(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request(['method' => 'GET']),
			$this->session(true),
			$this->validator(false),
			$this->l10nFactory(),
		);
		$mw->beforeController($this->controller(), 'sites');
		$this->addToAssertionCount(1);
	}

	public function testBasicAuthRequestIsExempt(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request(['authorization' => 'Basic abc123']),
			$this->session(true),
			$this->validator(false),
			$this->l10nFactory(),
		);
		$mw->beforeController($this->controller(), 'rounds');
		$this->addToAssertionCount(1);
	}

	public function testAnonymousRequestIsNotGuardedHere(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request([]),
			$this->session(false),
			$this->validator(false),
			$this->l10nFactory(),
		);
		$mw->beforeController($this->controller(), 'createSite');
		$this->addToAssertionCount(1);
	}

	public function testNonTourCheckControllerIsSkipped(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request([]),
			$this->session(true),
			$this->validator(false),
			$this->l10nFactory(),
		);
		$mw->beforeController(new \stdClass(), 'anything');
		$this->addToAssertionCount(1);
	}

	public function testExceptionSerializesTo412WithStableCode(): void
	{
		$mw = new SessionCsrfMiddleware(
			$this->request([]),
			$this->session(true),
			$this->validator(false),
			$this->l10nFactory(),
		);
		$response = $mw->afterException($this->controller(), 'x', new SessionCsrfException());
		$this->assertSame(412, $response->getStatus());
		$this->assertSame('CSRF_FAILED', $response->getData()['error']);
	}

	public function testCsrfFailureMessageIsTranslated(): void
	{
		$l10n = CatalogL10n::forApp('de');
		$expected = $l10n->t('Session check failed — reload the page and retry.');
		$this->assertNotSame('Session check failed — reload the page and retry.', $expected);
		$mw = new SessionCsrfMiddleware(
			$this->request([]),
			$this->session(true),
			$this->validator(false),
			$this->l10nFactory($l10n),
		);

		$response = $mw->afterException($this->controller(), 'x', new SessionCsrfException());

		$this->assertSame($expected, $response->getData()['message']);
	}

	public function testCsrfFailureMessageFallsBackWhenL10nFails(): void
	{
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willThrowException(new \RuntimeException('l10n unavailable'));
		$mw = new SessionCsrfMiddleware(
			$this->request([]),
			$this->session(true),
			$this->validator(false),
			$factory,
		);

		$response = $mw->afterException($this->controller(), 'x', new SessionCsrfException());

		$this->assertSame('Session check failed — reload the page and retry.', $response->getData()['message']);
	}
}

}
