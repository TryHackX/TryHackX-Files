<?php

require_once PROJECT_ROOT . '/src/includes/api/ApiSupport.php';
require_once PROJECT_ROOT . '/src/includes/Markdown.php';

final class ApiRoutePolicyTest extends RepoTestCase
{
	private array $routes;

	protected function setUp(): void
	{
		$this->routes = require PROJECT_ROOT . '/src/includes/api/routes.php';
	}

	public function testEveryControllerHandlerHasExactlyOneDeclarativeRoute(): void
	{
		$controllers = array_map(
			static fn(string $file): string => basename($file, '.php'),
			glob(PROJECT_ROOT . '/src/includes/api/*Controller.php') ?: []
		);
		$this->assertContains('LanguageController', $controllers);
		$declaredHandlers = [];
		foreach ($controllers as $controller) {
			$reflection = new ReflectionClass($controller);
			foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC) as $method) {
				if (str_starts_with($method->getName(), 'handle')) {
					$declaredHandlers[] = $controller . '::' . $method->getName();
				}
			}
		}
		sort($declaredHandlers);

		$mappedHandlers = array_map(
			static fn(array $route): string => $route['handler'][0] . '::' . $route['handler'][1],
			array_values($this->routes)
		);
		sort($mappedHandlers);
		$this->assertSame($declaredHandlers, $mappedHandlers);
	}

	public function testFullMethodMatrixDefaultsToDenyAndReturnsAllowSet(): void
	{
		$methods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];
		foreach ($this->routes as $action => $route) {
			foreach ($methods as $method) {
				$decision = ApiRoutePolicy::resolve($this->routes, $action, $method);
				$expected = in_array($method, $route['methods'], true) ? 200 : 405;
				$this->assertSame($expected, $decision['status'], $action . ' ' . $method);
				$this->assertSame($route['methods'], $decision['allow'], $action . ' Allow');
			}
		}

		$this->assertSame(404, ApiRoutePolicy::resolve($this->routes, 'not_declared', 'GET')['status']);
		$this->assertSame(404, ApiRoutePolicy::resolve($this->routes, '', 'GET')['status']);
		$this->assertSame(404, ApiRoutePolicy::resolve($this->routes, '', 'DELETE')['status']);
	}

	public function testAllBrowserWritesAreCsrfProtectedUnlessExplicitlySelfAuthorising(): void
	{
		$explicitExceptions = [
			'delete_link',
			'user_verify_email_change',
			'user_not_me',
			'premium_activate',
			'payu_notify',
			'p24_notify',
			'p24_refund_notify',
			'ad_track',
		];

		foreach ($this->routes as $action => $route) {
			if (!array_intersect($route['methods'], ['POST', 'PUT', 'PATCH', 'DELETE'])) {
				continue;
			}
			if (in_array($action, $explicitExceptions, true)) {
				$this->assertFalse($route['csrf'], $action);
			} else {
				$this->assertTrue($route['csrf'], $action);
			}
		}
	}

	public function testCheckoutRoutesArePostOnlyIdempotentAndUseSeeOther(): void
	{
		foreach (['checkout', 'ad_checkout'] as $action) {
			$route = $this->routes[$action];
			$this->assertSame(['POST'], $route['methods']);
			$this->assertTrue($route['csrf']);
			$this->assertTrue($route['auth']);
			$this->assertTrue($route['idempotency']);
			$this->assertSame(303, $route['redirect_status']);
		}
	}

	public function testIdempotencyKeyCanBeReservedOnlyOnce(): void
	{
		$_SESSION['api_idempotency_keys'] = [];
		$_POST = ['_idempotency_key' => 'checkout-test-key-1234567890'];
		unset($_SERVER['HTTP_IDEMPOTENCY_KEY']);

		$route = $this->routes['checkout'];
		$this->assertTrue(ApiRoutePolicy::reserveIdempotencyKey($route));
		$this->assertFalse(ApiRoutePolicy::reserveIdempotencyKey($route));

		$_POST = ['_idempotency_key' => 'short'];
		$this->assertFalse(ApiRoutePolicy::reserveIdempotencyKey($route));
	}

	/** @param array<string, mixed> $route */
	private static function describe(array $route): string
	{
		return implode(' ', array_filter([
			implode('|', $route['methods']),
			$route['auth'] ? ($route['permission'] ?? 'account') : 'anyone',
			$route['csrf'] ? 'csrf' : '',
			$route['panel'] ? 'panel' : '',
			$route['recent_auth'] ? 'password' : '',
			$route['idempotency'] ? 'once' : '',
			'rate:' . ($route['rate_limit'] ?? 'none'),
		]));
	}

	public function testWhoMayCallWhatIsWrittenDown(): void
	{
		$expected = json_decode(
			(string) file_get_contents(__DIR__ . '/fixtures/api-routes.json'),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$actual = array_map(self::describe(...), $this->routes);
		ksort($actual);
		$this->assertSame($expected, $actual, 'change tests/php/fixtures/api-routes.json only on purpose');
	}

	public function testEveryPermissionInTheTableExists(): void
	{
		foreach ($this->routes as $action => $route) {
			if ($route['permission'] !== null && $route['permission'] !== 'admin') {
				$this->assertSame([], array_diff(explode('|', $route['permission']), Permissions::all()), $action);
			}
		}
	}

	public function testPanelDataIsBehindThePanelPassword(): void
	{
		$shared = [
			'list', 'file_facets', 'collection_facets', 'check_files_protected', 'create_collection_from_all',
			'premium_overview', 'premium_payments', 'premium_refund_preview', 'premium_subscribers', 'premium_bulk_preview', 'premium_bulk_execute',
			'get_reported_files', 'get_report_details', 'reject_report', 'close_report', 'delete_reported_file',
		];
		foreach ($this->routes as $action => $route) {
			$expected = in_array($action, $shared, true)
				|| (str_starts_with($action, 'admin_') && $action !== 'admin_ad_upload');
			$this->assertSame($expected, $route['panel'], $action);
			if ($route['recent_auth'] && $route['permission'] !== null) {
				$this->assertTrue($route['panel'], $action);
			}
		}
		$this->assertTrue($this->routes['user_reauth']['csrf']);
		$this->assertTrue($this->routes['user_reauth']['auth']);
		$this->assertSame('auth', $this->routes['user_reauth']['rate_limit']);
	}

	public function testAPanelRouteMustBeASignedInOne(): void
	{
		$this->expectException(LogicException::class);
		ApiRoutePolicy::route([AuthController::class, 'handleConfig'], ['GET'], false, false, null, 'read', false, null, false, true);
	}

	public function testRecentAuthenticationOnlyFitsASignedInProtectedWrite(): void
	{
		$this->expectException(LogicException::class);
		ApiRoutePolicy::route([AuthController::class, 'handleConfig'], ['POST'], true, false, null, 'write', false, null, true);
	}

	public function testReadOnlyChecksNoLongerSpendTheSignInBudget(): void
	{
		$this->assertSame('lookup', $this->routes['check_username']['rate_limit']);
		$this->assertSame('lookup', $this->routes['check_email']['rate_limit']);
		$this->assertSame('read', $this->routes['user_2fa_status']['rate_limit']);
		$this->assertSame('read', $this->routes['user_remember_devices']['rate_limit']);
		foreach (['user_check', 'stats', 'get_user_stats'] as $removed) {
			$this->assertArrayNotHasKey($removed, $this->routes, $removed . ' had no caller and is gone');
		}
	}

	public function testDestructiveActionsRequireFreshAuthentication(): void
	{
		$previous = $_SESSION['recent_auth_at'] ?? null;
		try {
			unset($_SESSION['recent_auth_at']);
			$this->assertFalse(hasRecentAuthentication());
			$_SESSION['recent_auth_at'] = time() - 601;
			$this->assertFalse(hasRecentAuthentication());
			$_SESSION['recent_auth_at'] = time();
			$this->assertTrue(hasRecentAuthentication());
		} finally {
			if ($previous === null) {
				unset($_SESSION['recent_auth_at']);
			} else {
				$_SESSION['recent_auth_at'] = $previous;
			}
		}
	}
}
