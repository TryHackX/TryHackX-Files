<?php

require_once __DIR__ . '/LocalConfig.php';
require_once __DIR__ . '/InputLimits.php';
require_once __DIR__ . '/PasswordPolicy.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Clock.php';
require_once __DIR__ . '/Crypto.php';
require_once __DIR__ . '/exceptions/AccountAlreadyExistsException.php';
require_once __DIR__ . '/exceptions/MigrationUnavailableException.php';
require_once __DIR__ . '/repositories/SettingsRepository.php';
require_once __DIR__ . '/repositories/AuditService.php';
require_once __DIR__ . '/repositories/CaptchaService.php';
require_once __DIR__ . '/repositories/MailService.php';
require_once __DIR__ . '/repositories/TokenRepository.php';
require_once __DIR__ . '/repositories/BanRepository.php';
require_once __DIR__ . '/repositories/ActiveDownloadRepository.php';
require_once __DIR__ . '/FileSharing.php';
require_once __DIR__ . '/repositories/CollectionRepository.php';
require_once __DIR__ . '/repositories/GroupRepository.php';
require_once __DIR__ . '/repositories/ApiKeyRepository.php';
require_once __DIR__ . '/repositories/WebhookRepository.php';
require_once __DIR__ . '/repositories/TrafficRepository.php';
require_once __DIR__ . '/repositories/TransferQuotaRepository.php';
require_once __DIR__ . '/UploadRefusal.php';
require_once __DIR__ . '/UploadPasswords.php';
require_once __DIR__ . '/DropBoxes.php';
require_once __DIR__ . '/repositories/ReportRepository.php';
require_once __DIR__ . '/BlockedFiles.php';
require_once __DIR__ . '/repositories/FileRepository.php';
require_once __DIR__ . '/FileAccess.php';
require_once __DIR__ . '/FileDeletion.php';
require_once __DIR__ . '/FileBrowser.php';
require_once __DIR__ . '/repositories/UserRepository.php';
require_once __DIR__ . '/repositories/AccountRegistration.php';
require_once __DIR__ . '/repositories/AccountCredentials.php';
require_once __DIR__ . '/repositories/EmailChange.php';
require_once __DIR__ . '/repositories/TotpRepository.php';
require_once __DIR__ . '/repositories/AccountAdministration.php';
require_once __DIR__ . '/repositories/RecoveryRepository.php';
require_once __DIR__ . '/repositories/RecoveryCodeRepository.php';
require_once __DIR__ . '/repositories/RememberTokenRepository.php';
require_once __DIR__ . '/repositories/SignInRepository.php';
require_once __DIR__ . '/repositories/PlanRepository.php';
require_once __DIR__ . '/repositories/PromoCodeRepository.php';
require_once __DIR__ . '/repositories/PaymentPlugins.php';
require_once __DIR__ . '/repositories/PaymentRepository.php';
require_once __DIR__ . '/repositories/RefundLedger.php';
require_once __DIR__ . '/repositories/GrantLedger.php';
require_once __DIR__ . '/repositories/PaymentStats.php';
require_once __DIR__ . '/repositories/NotificationRepository.php';
require_once __DIR__ . '/Notifications.php';
require_once __DIR__ . '/repositories/ProviderHttp.php';
require_once __DIR__ . '/repositories/PayU.php';
require_once __DIR__ . '/repositories/P24.php';
require_once __DIR__ . '/repositories/PaymentCheckout.php';
require_once __DIR__ . '/repositories/PaymentRefunds.php';
require_once __DIR__ . '/repositories/PaymentReconciler.php';
require_once __DIR__ . '/repositories/AdRepository.php';
require_once __DIR__ . '/repositories/AdPackageRepository.php';
require_once __DIR__ . '/repositories/AdStats.php';
require_once __DIR__ . '/repositories/AdBanner.php';
require_once __DIR__ . '/repositories/AdPricing.php';
require_once __DIR__ . '/repositories/AdReview.php';
require_once __DIR__ . '/repositories/AdLifecycle.php';
require_once __DIR__ . '/repositories/StorageEnforcer.php';
require_once __DIR__ . '/Retention.php';
require_once __DIR__ . '/repositories/RegistrationGuard.php';
require_once __DIR__ . '/repositories/SecurityEventRepository.php';
require_once __DIR__ . '/repositories/ExpiredRows.php';
require_once __DIR__ . '/Permissions.php';

class Database
{
	public const CURRENT_SCHEMA_VERSION = 68;
	public const SCHEMA_CONTRACT = '21a8af12777807fbda28578e0d82142030b92ff5b0fe534550bc462568434495';
	public const SCHEMA_RECHECK_SECONDS = 86400;

	public const ACTIVE_DOCUMENT_EXTENSIONS = ['html', 'htm', 'xhtml', 'svg', 'svgz', 'shtml', 'xml'];
	public const WINDOWS_PROGRAM_EXTENSIONS = ['scr', 'com', 'pif', 'msi', 'lnk', 'hta', 'vbs', 'ps1'];
	private static ?PDO $instance = null;
	private static ?float $connectFailedAt = null;
	private const CONNECT_RETRY_SECONDS = 5.0;

	public static function resetInstance(): void
	{
		self::$instance = null;
		self::$connectFailedAt = null;
	}

	public static function getInstance(): ?PDO
	{
		if (self::$instance !== null) {
			return self::$instance;
		}
		if (!defined('DB_HOST') || !defined('DB_NAME') || empty(DB_HOST) || empty(DB_NAME)) {
			return null;
		}
		if (self::$connectFailedAt !== null && microtime(true) - self::$connectFailedAt < self::CONNECT_RETRY_SECONDS) {
			return null;
		}
		return self::connectWith(DB_HOST, DB_USER, DB_PASS, DB_NAME);
	}

	public static function connectWith(string $host, string $user, string $pass, string $name): ?PDO
	{
		try {
			self::$instance = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::ATTR_EMULATE_PREPARES => false,
			]);
			self::$connectFailedAt = null;
			return self::$instance;
		} catch (PDOException $e) {
			self::$connectFailedAt = microtime(true);
			error_log('Database connection failed: ' . $e->getMessage());
			return null;
		}
	}

	/** @return array{success: bool, error?: string} */
	public static function createTables(string $prefix): array
	{
		$pdo = self::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => 'Cannot connect to the database'];
		}
		require_once __DIR__ . '/schema/Migrator.php';
		try {
			BaseSchema::create($pdo, $prefix);
			return ['success' => true];
		} catch (PDOException $e) {
			error_log('Failed to create tables: ' . $e->getMessage());
			return ['success' => false, 'error' => $e->getMessage()];
		}
	}

	public static function schemaPublished(?int $checkedWithin = null): bool
	{
		return (int) self::getSetting('schema_version', 1) === self::CURRENT_SCHEMA_VERSION
			&& (string) self::getSetting('schema_ready', '0') === '1'
			&& hash_equals(self::SCHEMA_CONTRACT, (string) self::getSetting('schema_contract_hash', ''))
			&& ($checkedWithin === null || (int) self::getSetting('schema_contract_checked_at', 0) > time() - $checkedWithin);
	}

	public static function migrate(
		bool $retryFailedStepNow = PHP_SAPI === 'cli',
		int $recheckAfter = self::SCHEMA_RECHECK_SECONDS
	): void {
		if (self::getInstance() !== null && !self::schemaPublished($recheckAfter)) {
			require_once __DIR__ . '/schema/Migrator.php';
			Migrator::run($retryFailedStepNow, $recheckAfter);
		}
	}

	/** @return list<string> */
	public static function schemaContractProblems(): array
	{
		if (self::getInstance() === null) {
			return ['The database is unavailable.'];
		}
		require_once __DIR__ . '/schema/Migrator.php';
		return Migrator::problems();
	}

	public static function table(string $name): string
	{
		$prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
		return $prefix . $name;
	}

	/** @param array<string, string> $settings */
	public static function insertMissingSettings(array $settings, string $prefix = ''): bool
	{
		return self::seedSettings($settings, $prefix, 'INSERT IGNORE INTO `%s` (`setting_key`, `setting_value`) VALUES (?, ?)');
	}

	public static function likeContains(string $text): string
	{
		return '%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
	}

	public static function insertDefaultSettings(array $settings, string $prefix = ''): bool
	{
		return self::seedSettings(
			$settings,
			$prefix,
			'INSERT INTO `%s` (`setting_key`, `setting_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)'
		);
	}

	/** @param array<string, string> $settings */
	private static function seedSettings(array $settings, string $prefix, string $statement): bool
	{
		$pdo = self::getInstance();
		if (!$pdo)
			return false;

		if (empty($prefix) && defined('DB_PREFIX')) {
			$prefix = DB_PREFIX;
		}
		$table = $prefix . 'settings';

		try {
			$stmt = $pdo->prepare(sprintf($statement, $table));
			foreach ($settings as $key => $value) {
				$stmt->execute([$key, $value]);
			}

			self::invalidateSettingsCache();
			return true;
		} catch (PDOException $e) {
			error_log("Failed to insert settings: " . $e->getMessage());
			return false;
		}
	}

	public static function createAdmin(string $username, string $password, string $email, string $prefix = ''): array
	{
		return AccountRegistration::createAdmin($username, $password, $email, $prefix);
	}

	public static function invalidateSettingsCache(): void
	{
		SettingsRepository::invalidateCache();
	}

	public static function forgetLocalSettingsCache(): void
	{
		SettingsRepository::forgetLocalCache();
	}

	public static function getSetting(string $key, $default = null)
	{
		return SettingsRepository::get($key, $default);
	}

	public static function getSecretSetting(string $key, $default = null)
	{
		return SettingsRepository::getSecret($key, $default);
	}

	public static function setSecretSetting(string $key, string $value): bool
	{
		return SettingsRepository::setSecret($key, $value);
	}

	/** @return list<string> */
	public static function unreadableSecrets(): array
	{
		return SettingsRepository::unreadableSecrets();
	}

	/**
	 * @param array<string, string|int> $values
	 * @param array<string, string> $secrets
	 */
	public static function setSettings(array $values, array $secrets = [], ?SettingsHistory $history = null): bool
	{
		return SettingsRepository::setMany($values, $secrets, $history);
	}

	public static function setSetting(string $key, $value): bool
	{
		return SettingsRepository::set($key, $value);
	}

	public static function getAllSettings(): array
	{
		return SettingsRepository::all();
	}

	public static function getGroups(): array
	{
		return GroupRepository::all();
	}

	public static function getGroupById(int $id): ?array
	{
		return GroupRepository::getById($id);
	}

	public static function getUserGroup(int $userId): ?array
	{
		return GroupRepository::forUser($userId);
	}

	public static function getUserEffectiveGroup(int $userId): ?array
	{
		return GroupRepository::effectiveForUser($userId);
	}

	public static function getUserStaffGroup(int $userId): ?array
	{
		return GroupRepository::staffForUser($userId);
	}

	public static function saveGroup(?int $id, array $data): array
	{
		return GroupRepository::save($id, $data);
	}

	public static function deleteGroup(int $id): array
	{
		return GroupRepository::delete($id);
	}

	public static function setUserGroup(int $userId, ?int $groupId): bool
	{
		return GroupRepository::assignUser($userId, $groupId);
	}

	/** @param array<string, mixed> $changes */
	public static function setFileOptions(string $fileId, ?int $ownerId, array $changes): bool
	{
		return FileRepository::setOptions($fileId, $ownerId, $changes);
	}

	public static function getFileSharingState(string $fileId): array
	{
		return FileRepository::sharingState($fileId);
	}

	public static function fileIsProtected(string $fileId): bool
	{
		return FileRepository::isProtected($fileId);
	}

	public static function logAudit(string $action, string $details = '', ?int $userId = null, ?string $username = null): void
	{
		AuditService::log($action, $details, $userId, $username);
	}

	public static function getAuditLog(int $page = 1, int $perPage = 30): array
	{
		return AuditService::getLog($page, $perPage);
	}

	public static function createUploadToken(string $ip, ?int $userId = null): ?string
	{
		return TokenRepository::createUpload($ip, $userId);
	}

	public static function verifyUploadToken(string $token, string $ip): bool
	{
		return TokenRepository::verifyUpload($token, $ip);
	}

	public static function deleteUploadToken(string $token): bool
	{
		return TokenRepository::deleteUpload($token);
	}

	public static function createDownloadToken(string $fileId, string $ip, ?int $userId = null): ?string
	{
		return TokenRepository::createDownload($fileId, $ip, $userId);
	}

	public static function unavailable(string $what, Throwable $e): RuntimeException
	{
		error_log("{$what} could not be read: " . $e->getMessage());
		return new RuntimeException('The database refused the query.', 503, $e);
	}

	public static function getTokenInfo(string $token, string $ip, int $size = 0): ?array
	{
		return TokenRepository::uploadInfo($token, $ip, $size);
	}

	public static function verifyRecaptcha(string $response, string $ip): bool
	{
		return CaptchaService::verify($response, $ip);
	}

	public static function isRecaptchaEnabled(): bool
	{
		return CaptchaService::isEnabled();
	}

	public static function addActiveDownload(string $ip, string $fileId): ?int
	{
		return ActiveDownloadRepository::add($ip, $fileId);
	}

	public static function removeActiveDownload(int $id): void
	{
		ActiveDownloadRepository::remove($id);
	}

	public static function registerUser(string $username, string $email, string $password, bool $acceptedTerms = false): array
	{
		return AccountRegistration::register($username, $email, $password, $acceptedTerms);
	}

	public static function verifyUserPassword(int $userId, string $password): bool
	{
		return AccountCredentials::verifyPassword($userId, $password);
	}

	public static function updateUserPassword(int $userId, string $newPassword): bool
	{
		return AccountCredentials::updatePassword($userId, $newPassword);
	}

	public static function requestEmailChange(int $userId, string $newEmail): array
	{
		return EmailChange::requestEmailChange($userId, $newEmail);
	}

	public static function confirmEmailChange(string $token): array
	{
		return EmailChange::confirmEmailChange($token);
	}

	public static function deleteUser(int $userId): bool
	{
		return AccountAdministration::delete($userId);
	}

	public static function rootAdminId(): int
	{
		return UserRepository::rootAdminId();
	}

	public static function isRootAdmin(int $userId): bool
	{
		return UserRepository::isRootAdmin($userId);
	}

	public static function loginUser(string $username, string $password): array
	{
		return AccountCredentials::login($username, $password);
	}

	public static function verifyUserByToken(string $token): array
	{
		return AccountRegistration::activateByToken($token);
	}

	public static function resendActivationEmailById(int $userId): array
	{
		return AccountRegistration::resendActivationById($userId);
	}

	public static function getUserFilesPage(
		int $userId,
		int $limit,
		?int $beforeUploadedAt = null,
		?string $beforeId = null
	): array {
		return FileRepository::pageForUser(
			$userId,
			$limit,
			$beforeUploadedAt,
			$beforeId
		);
	}

	public static function getUserFileById(int $userId, string $fileId): ?array
	{
		return FileRepository::oneForUser($userId, $fileId);
	}

	public static function getUserById(int $id): ?array
	{
		return UserRepository::getById($id);
	}

	public static function setTotpSecret(int $userId, string $secretB32): bool
	{
		return TotpRepository::setTotpSecret($userId, $secretB32);
	}

	public static function getTotpState(int $userId): array
	{
		return TotpRepository::getTotpState($userId);
	}

	public static function setTotpEnabled(int $userId, bool $enabled): bool
	{
		return TotpRepository::setTotpEnabled($userId, $enabled);
	}

	public static function enableTotpWithRecoveryCodes(int $userId): array
	{
		return TotpRepository::enableTotpWithRecoveryCodes($userId);
	}

	public static function regenerateRecoveryCodesAndInvalidateAccess(int $userId): array
	{
		return RecoveryCodeRepository::regenerateAndInvalidateAccess($userId);
	}

	public static function countRecoveryCodes(int $userId): int
	{
		return RecoveryCodeRepository::remaining($userId);
	}

	public static function consumeRecoveryCode(int $userId, string $code): bool
	{
		return RecoveryCodeRepository::consume($userId, $code);
	}

	public static function createCollectionWithFiles(
		string $id,
		string $name,
		int $userId,
		string $deleteTokenHash,
		array $fileIds,
		?int $fileOwnerId,
		array $options,
		int $minimumFiles = 2
	): array {
		return CollectionRepository::createWithFiles(
			$id,
			$name,
			$userId,
			$deleteTokenHash,
			$fileIds,
			$fileOwnerId,
			$options,
			$minimumFiles
		);
	}

	public static function addFilesToCollection(string $collectionId, array $fileIds, ?int $ownerId): int
	{
		return CollectionRepository::addFiles($collectionId, $fileIds, $ownerId);
	}

	public static function getCollection(string $id): ?array
	{
		return CollectionRepository::get($id);
	}

	public static function getUserCollections(int $userId): array
	{
		return CollectionRepository::forUser($userId);
	}

	public static function browseCollections(array $opts): array
	{
		return CollectionRepository::browse($opts);
	}

	public static function collectionOwnerFacets(): array
	{
		return CollectionRepository::ownerFacets();
	}

	public static function deleteCollection(string $id, ?int $ownerId): bool
	{
		return CollectionRepository::delete($id, $ownerId);
	}

	public static function renameCollection(string $id, string $name, ?int $ownerId): bool
	{
		return CollectionRepository::rename($id, $name, $ownerId);
	}

	public static function setCollectionOptions(string $id, ?int $ownerId, array $opts): bool
	{
		return CollectionRepository::setOptions($id, $ownerId, $opts);
	}

	/** @param list<string>|null $scopes */
	public static function createApiKey(int $userId, string $keyHash, string $prefix, string $label, ?array $scopes = null, ?int $expiresAt = null): int|false
	{
		return ApiKeyRepository::create($userId, $keyHash, $prefix, $label, $scopes, $expiresAt);
	}

	public static function getUserApiKeys(int $userId): array
	{
		return ApiKeyRepository::forUser($userId);
	}

	public static function countUserApiKeys(int $userId): int
	{
		return ApiKeyRepository::countForUser($userId);
	}

	public static function revokeApiKey(int $id, int $userId): bool
	{
		return ApiKeyRepository::revoke($id, $userId);
	}

	public static function resolveApiKeyIdentity(string $raw): ?array
	{
		return ApiKeyRepository::resolveIdentity($raw);
	}

	public static function createWebhook(int $userId, string $url, string $secret, string $events): int|false
	{
		return WebhookRepository::create($userId, $url, $secret, $events);
	}

	public static function getUserWebhooks(int $userId): array
	{
		return WebhookRepository::forUser($userId);
	}

	public static function countUserWebhooks(int $userId): int
	{
		return WebhookRepository::countForUser($userId);
	}

	public static function deleteWebhook(int $id, int $userId): bool
	{
		return WebhookRepository::delete($id, $userId);
	}

	public static function enqueueWebhookEvent(int $userId, string $event, array $payload): int
	{
		return WebhookRepository::enqueueEvent($userId, $event, $payload);
	}

	public static function isUsernameAvailable(string $username): bool
	{
		return AccountRegistration::usernameAvailable($username);
	}

	public static function isEmailAvailable(string $email): bool
	{
		return AccountRegistration::emailAvailable($email);
	}

	public static function updateUserStatus(int $id, int $active, ?int $until = null, string $reason = ''): bool
	{
		return AccountAdministration::setActive($id, $active, $until, $reason);
	}

	public static function adminUpdateUser(int $id, array $data, ?int $actorId = null): array
	{
		return AccountAdministration::adminUpdate($id, $data, $actorId);
	}

	public static function removeFromBlacklist(int $id): bool
	{
		return BanRepository::remove($id);
	}

	public static function isBlacklisted(string $type, string $value): bool
	{
		return BanRepository::isBanned($type, $value);
	}

	public static function getBlacklists(int $page = 1, int $limit = 20, string $search = ''): array
	{
		return BanRepository::list($page, $limit, $search);
	}

	public static function getUserStats(int $userId): array
	{
		return FileRepository::statsForUser($userId);
	}

	public static function addReport(string $fileId, array $data): array
	{
		return ReportRepository::add($fileId, $data);
	}

	public static function logRecoveryAttempt(string $ip): void
	{
		RecoveryRepository::logAttempt($ip);
	}

	public static function getRecoveryAttemptsCount(string $ip, int $hours = 48): int
	{
		return RecoveryRepository::attemptsCount($ip, $hours);
	}

	public static function createRecoveryToken(int $userId): ?string
	{
		return RecoveryRepository::createToken($userId);
	}

	public static function consumeRecoveryTokenAndResetPassword(
		string $token,
		string $newPassword
	): int {
		return RecoveryRepository::consumeAndResetPassword($token, $newPassword);
	}

	public static function getUserByEmailOrUsername(string $input): ?array
	{
		return UserRepository::getByEmailOrUsername($input);
	}

	public static function getSecurityEvent(string $ip, string $type): int
	{
		return SecurityEventRepository::count($ip, $type);
	}

	public static function securityEventSecondsLeft(string $ip, string $type): int
	{
		return SecurityEventRepository::secondsLeft($ip, $type);
	}

	public static function incrementSecurityEvent(string $ip, string $type): void
	{
		SecurityEventRepository::add($ip, $type);
	}

	public static function clearSecurityEvent(string $ip, string $type): void
	{
		SecurityEventRepository::clear($ip, $type);
	}

	/** @return array<string, int> */
	public static function cleanupExpired(): array
	{
		return ExpiredRows::delete();
	}

	public static function markReportVerified(string $ip): void
	{
		ReportRepository::markVerified($ip);
	}

	public static function getReportCount(string $ip): int
	{
		return ReportRepository::countForIP($ip);
	}

	public static function getTrafficStats(string $period = 'day'): int
	{
		return TrafficRepository::stats($period);
	}

	public static function getTopTrafficIPs(int $hours = 24, int $limit = 50): array
	{
		return TrafficRepository::topIPs($hours, $limit);
	}

	public static function getTrafficSeriesRange(int $from, int $to, string $bucket = 'day'): array
	{
		return TrafficRepository::seriesRange($from, $to, $bucket);
	}

	public static function getTopFiles(int $limit = 5, ?int $from = null, ?int $to = null): array
	{
		return TrafficRepository::topFiles($limit, $from, $to);
	}

	public static function getActiveDownloadCount(): int
	{
		return ActiveDownloadRepository::count();
	}

	public static function getActiveDownloads(int $limit = 100): array
	{
		return ActiveDownloadRepository::listActive($limit);
	}

	public static function killActiveDownload(int $id): bool
	{
		return ActiveDownloadRepository::kill($id);
	}

	public static function countSuspiciousIPs(int $thresholdBytes, int $hours = 24): int
	{
		return TrafficRepository::countSuspiciousIPs($thresholdBytes, $hours);
	}

	public static function getSuspiciousIPs(int $thresholdBytes, int $hours = 24): array
	{
		return TrafficRepository::suspiciousIPs($thresholdBytes, $hours);
	}
}
