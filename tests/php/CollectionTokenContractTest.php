<?php

require_once PROJECT_ROOT . '/src/includes/api/CollectionController.php';

final class CollectionTokenContractTest extends PHPUnit\Framework\TestCase
{
	public function testTheUploadServerGetsTheTokensItChecks(): void
	{
		$shared = json_decode((string) file_get_contents(PROJECT_ROOT . '/tests/fixtures/collection-token.json'), true, 512, JSON_THROW_ON_ERROR);
		$sign = static fn(string $method, mixed ...$more): string => (new ReflectionMethod(CollectionController::class, $method))
			->invoke(null, $shared['collection'], $shared['delete_token'], ...$more);
		$this->assertSame($shared['unlock'], $sign('collectionToken', $shared['until']));
		$this->assertSame($shared['members']['token'], $sign('collectionMemberToken', $shared['members']['files'], $shared['until']));
		$_SESSION['user_id'] = $shared['viewer']['user'];
		try {
			$this->assertSame($shared['viewer']['tag'], $sign('collectionViewerTag', $shared['until']));
		} finally {
			unset($_SESSION['user_id']);
		}
	}

	public function testATokenLastsAQuarterOfAnHour(): void
	{
		$until = static fn(string $token): int => (int) explode('.', $token)[0];
		$token = (new ReflectionMethod(CollectionController::class, 'collectionToken'))->invoke(null, 'a', 'b');
		$this->assertEqualsWithDelta(time() + 900, $until($token), 5);
	}
}
