<?php

require_once dirname(__DIR__) . '/Lang.php';

final class MailService
{
	public const DEFAULT_LEASE_SECONDS = 120;
	public const KEEP_DAYS = 30;
	public const RETRY_HOURS = 48;
	private const RETRY_DELAY = 30;
	private const RETRY_DELAY_MAX = 4 * 3600;
	private const UNCONFIRMED_DELAY = 900;

	private const RECIPIENT = 'RCPT TO';
	private const CONTENT = 'end of DATA';
	private const REFUSED = 1;
	private const UNCONFIRMED = 2;

	private const DEFAULT_LOCAL_MTA = '127.0.0.1:25';
	private const LOCAL_MTA_CONNECT_TIMEOUT = 5;
	private const LOCAL_MTA_IO_TIMEOUT = 15;
	private const LOCAL_MTA_DEADLINE = 30;
	private const SMTP_CONNECT_TIMEOUT = 10;
	private const SMTP_IO_TIMEOUT = 30;
	private const SMTP_DEADLINE = 60;
	private const CONVERSATION_LIMIT = 110;

	private static ?bool $noNewPrivileges = null;

	public const RUNTIME_FRESH_SECONDS = 120;

	private static string $runtimeFingerprint = '';
	private static int $runtimeWrittenAt = 0;
	private static bool $senderReported = false;

	public static function send(
		string $to,
		string $subject,
		string $message,
		?string $idempotencyKey = null,
		?string $language = null,
		?int $expiresAt = null
	): bool {
		return self::enqueue(
			self::renderEnvelope($to, $subject, $message, false, $language),
			$idempotencyKey,
			$expiresAt
		);
	}

	public static function sendTemplate(
		string $to,
		string $subject,
		string $html,
		?string $idempotencyKey = null,
		?string $language = null,
		?int $expiresAt = null
	): bool {
		return self::enqueue(
			self::renderEnvelope($to, $subject, $html, true, $language),
			$idempotencyKey,
			$expiresAt
		);
	}

	public static function button(string $link, string $label): string
	{
		$link = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$label = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		return "<div style='text-align: center; margin: 32px 0;'><a href='{$link}' style='display: inline-block; padding: 12px 32px; background-color: #3182ce; color: white; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 16px; box-shadow: 0 2px 4px rgba(49,130,206,0.3);'>{$label}</a></div>";
	}

	public static function sanitizeHtmlFragment(string $html): string
	{
		$html = mb_substr($html, 0, 20000);
		$html = preg_replace(
			'~<(script|style|iframe|object|embed|form|input|button|link|meta|base|svg|math|video|audio)\b[^>]*>.*?</\1\s*>~is',
			'',
			$html
		) ?? '';
		$html = preg_replace(
			'~<(script|style|iframe|object|embed|form|input|button|link|meta|base|svg|math|video|audio)\b[^>]*/?\s*>~is',
			'',
			$html
		) ?? '';

		if (!class_exists('DOMDocument')) {
			return nl2br(htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
		}

		$document = new DOMDocument('1.0', 'UTF-8');
		$previous = libxml_use_internal_errors(true);
		$loaded = $document->loadHTML(
			'<?xml encoding="UTF-8"><div id="fh-mail-root">' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
		);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if (!$loaded) {
			return '';
		}

		$root = $document->getElementById('fh-mail-root');
		if (!$root) {
			return '';
		}
		$allowed = array_fill_keys([
			'div', 'span', 'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'a',
			'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'blockquote', 'code', 'pre',
			'hr', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
		], true);
		$elements = [];
		foreach ($root->getElementsByTagName('*') as $element) {
			$elements[] = $element;
		}
		foreach ($elements as $element) {
			$tag = strtolower($element->tagName);
			if (!isset($allowed[$tag])) {
				$parent = $element->parentNode;
				if ($parent) {
					while ($element->firstChild) {
						$parent->insertBefore($element->firstChild, $element);
					}
					$parent->removeChild($element);
				}
				continue;
			}

			$attributes = [];
			foreach ($element->attributes as $attribute) {
				$attributes[] = $attribute->name;
			}
			foreach ($attributes as $name) {
				$keep = ($tag === 'a' && in_array($name, ['href', 'title'], true))
					|| (in_array($tag, ['td', 'th'], true)
						&& in_array($name, ['colspan', 'rowspan'], true));
				if (!$keep) {
					$element->removeAttribute($name);
				}
			}
			if ($tag === 'a' && $element->hasAttribute('href')) {
				$href = html_entity_decode(trim($element->getAttribute('href')), ENT_QUOTES, 'UTF-8');
				if (preg_match('~^(https?://|mailto:)~i', $href) !== 1) {
					$element->removeAttribute('href');
				}
			}
		}

		$output = '';
		foreach ($root->childNodes as $child) {
			$output .= $document->saveHTML($child);
		}
		return $output;
	}

	/** @param list<string> $idempotencyKeys */
	public static function queuedSince(array $idempotencyKeys, int $since): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $idempotencyKeys === []) {
			return false;
		}
		$hashes = array_values(array_unique(array_map(
			static fn($key): string => hash('sha256', (string) $key),
			$idempotencyKeys
		)));
		try {
			foreach (array_chunk($hashes, 500) as $chunk) {
				$stmt = $pdo->prepare(
					"SELECT 1 FROM `" . Database::table('mail_outbox') . "` WHERE `idempotency_key` IN ("
					. implode(',', array_fill(0, count($chunk), '?')) . ") AND `created_at` >= ? LIMIT 1"
				);
				$stmt->execute([...$chunk, $since]);
				if ($stmt->fetchColumn()) {
					return true;
				}
			}
			return false;
		} catch (PDOException $e) {
			return false;
		}
	}

	/** @param array<string,string>|null $envelope */
	private static function enqueue(?array $envelope, ?string $idempotencyKey, ?int $expiresAt): bool
	{
		if ($envelope === null) {
			return false;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}

		$keyMaterial = $idempotencyKey ?? bin2hex(random_bytes(32));
		$key = hash('sha256', $keyMaterial);
		$contentHash = hash('sha256', implode("\0", [
			$envelope['to_email'],
			$envelope['from_email'],
			$envelope['subject'],
			$envelope['subject_header'],
			$envelope['headers'],
			$envelope['html_body'],
		]));
		$now = time();
		$table = Database::table('mail_outbox');
		try {
			$stmt = $pdo->prepare(
				"INSERT INTO `{$table}`
				 (`idempotency_key`,`content_hash`,`to_email`,`from_email`,`subject`,
				  `subject_header`,`headers`,`html_body`,`status`,`attempts`,`max_attempts`,
				  `next_attempt_at`,`created_at`,`updated_at`,`expires_at`)
				 VALUES (?,?,?,?,?,?,?,?,'pending',0,?,?,?,?,?)"
			);
			$stmt->execute([
				$key,
				$contentHash,
				$envelope['to_email'],
				$envelope['from_email'],
				$envelope['subject'],
				$envelope['subject_header'],
				$envelope['headers'],
				$envelope['html_body'],
				self::attemptsWithin((int) Database::getSetting('email_retry_hours', self::RETRY_HOURS)),
				$now,
				$now,
				$now,
				$expiresAt,
			]);
			return true;
		} catch (PDOException $e) {
			if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
				error_log('Mail outbox enqueue failed: ' . $e->getMessage());
				return false;
			}
			try {
				$stmt = $pdo->prepare(
					"SELECT `content_hash` FROM `{$table}` WHERE `idempotency_key` = ?"
				);
				$stmt->execute([$key]);
				$existingHash = $stmt->fetchColumn();
				return is_string($existingHash) && hash_equals($existingHash, $contentHash);
			} catch (Throwable $lookupError) {
				error_log('Mail outbox idempotency lookup failed: ' . $lookupError->getMessage());
				return false;
			}
		}
	}

	private static function delay(int $attempt): int
	{
		return min(self::RETRY_DELAY_MAX, self::RETRY_DELAY * 2 ** max(0, min(20, $attempt - 1)));
	}

	public static function attemptsWithin(int $hours): int
	{
		$attempts = 1;
		for ($waited = 0; $waited < $hours * 3600; $attempts++) {
			$waited += self::delay($attempts);
		}
		return $attempts;
	}

	/** @return array{claimed:int,sent:int,retried:int,dead:int,error?:string} */
	public static function processBatch(
		string $workerId,
		int $limit = 25,
		int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
		?callable $delivery = null,
		?callable $progress = null
	): array {
		$worker = hash('sha256', $workerId);
		$lease = max(30, min(900, $leaseSeconds));
		$result = ['claimed' => 0, 'sent' => 0, 'retried' => 0, 'dead' => 0];
		[$rows, $result['dead']] = self::claimBatch($worker, max(1, min(100, $limit)), $lease);
		$result['claimed'] = count($rows);
		$firstError = '';
		foreach ($rows as $row) {
			$id = (int) $row['id'];
			if (!self::beginAttempt($row, $worker, $lease)) {
				continue;
			}
			$failure = null;
			try {
				if (!($delivery !== null ? $delivery($row) : self::deliverFrozen($row))) {
					$failure = new RuntimeException('Mail transport returned failure.');
				}
			} catch (Throwable $e) {
				$failure = $e;
			}
			$state = self::finishAttempt($id, $worker, $failure);
			if (isset($result[$state])) {
				$result[$state]++;
			}
			if ($failure !== null && $firstError === '') {
				$firstError = '#' . $id . ': ' . get_class($failure) . ': ' . $failure->getMessage();
			}
			if ($progress !== null && $progress() === false) {
				self::release($worker);
				break;
			}
		}
		if ($firstError !== '') {
			$result['error'] = preg_replace('/[^\s<>"\'@]+@[^\s<>"\'@]+/u', '***', self::sanitizeError($firstError)) ?? '';
		}
		return $result;
	}

	/** @return array{pending:int,sending:int,sent:int,dead:int,oldest_pending_age:int} */
	public static function stats(): array
	{
		$empty = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'dead' => 0, 'oldest_pending_age' => 0];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $empty;
		}
		try {
			$table = Database::table('mail_outbox');
			$counted = $pdo->query("SELECT `status`, COUNT(*) FROM `{$table}` GROUP BY `status`")->fetchAll(PDO::FETCH_KEY_PAIR);
			$stats = array_replace($empty, array_map('intval', array_intersect_key($counted, $empty)));
			if ($stats['pending'] > 0) {
				$oldest = (int) $pdo->query("SELECT MIN(`created_at`) FROM `{$table}` WHERE `status` = 'pending'")->fetchColumn();
				$stats['oldest_pending_age'] = max(0, time() - $oldest);
			}
			return $stats;
		} catch (Throwable $e) {
			return $empty;
		}
	}

	public static function forgetRecipient(PDO $pdo, string $email): void
	{
		if ($email === '') {
			return;
		}
		$pdo->prepare(
			"DELETE FROM `" . Database::table('mail_outbox') . "` WHERE `to_email` = ? AND `status` <> 'sending'"
		)->execute([mb_strtolower($email)]);
	}

	public static function prune(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('mail_outbox');
		$before = time() - self::KEEP_DAYS * 86400;
		try {
			$pruned = 0;
			foreach (["`status` = 'sent' AND `sent_at` < ?", "`status` IN ('dead', 'expired') AND `updated_at` < ?"] as $old) {
				$stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE {$old}");
				$stmt->execute([$before]);
				$pruned += $stmt->rowCount();
			}
			return $pruned;
		} catch (Throwable $e) {
			return 0;
		}
	}

	public static function requeueDead(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('mail_outbox');
		$now = time();
		$pdo->prepare(
			"UPDATE `{$table}` SET `status` = 'expired', `html_body` = '', `headers` = '', `updated_at` = ?
			 WHERE `status` = 'dead' AND `expires_at` <= ?"
		)->execute([$now, $now]);
		$stmt = $pdo->prepare(
			"UPDATE `{$table}` SET `status` = 'pending', `attempts` = 0, `next_attempt_at` = ?, `last_error` = NULL, `updated_at` = ?
			 WHERE `status` = 'dead'"
		);
		$stmt->execute([$now, $now]);
		return $stmt->rowCount();
	}

	/** @return array{waiting: int, oldest: int, sent_today: int, dead: int, failures: list<array<string, mixed>>} */
	public static function overview(): array
	{
		$pdo = Database::getInstance();
		$table = Database::table('mail_outbox');
		if (!$pdo) {
			throw new RuntimeException('No database connection for the mail outbox.');
		}
		$counts = $pdo->prepare(
			"SELECT SUM(`status` IN ('pending', 'sending')) AS `waiting`,
			        MIN(CASE WHEN `status` IN ('pending', 'sending') THEN `created_at` END) AS `oldest`,
			        SUM(`status` = 'sent' AND `sent_at` >= ?) AS `sent_today`, SUM(`status` = 'dead') AS `dead`
			 FROM `{$table}`"
		);
		$counts->execute([Clock::startOf(1)]);
		$failures = $pdo->query(
			"SELECT `id`, `to_email`, `subject`, `status`, `attempts`, `last_error`, `updated_at`, `next_attempt_at` FROM `{$table}`
			 WHERE `status` = 'dead' OR (`status` = 'pending' AND `last_error` IS NOT NULL)
			 ORDER BY `updated_at` DESC, `id` DESC LIMIT 10"
		)->fetchAll(PDO::FETCH_ASSOC);
		return array_map('intval', $counts->fetch(PDO::FETCH_ASSOC)) + ['failures' => $failures];
	}

	/** @return array{status: string, error: string}|null */
	public static function state(string $idempotencyKey): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$stmt = $pdo->prepare(
			'SELECT `status`, `last_error` FROM `' . Database::table('mail_outbox') . '` WHERE `idempotency_key` = ?'
		);
		$stmt->execute([hash('sha256', $idempotencyKey)]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ? ['status' => (string) $row['status'], 'error' => (string) $row['last_error']] : null;
	}

	/** @return array{0: list<array<string,mixed>>, 1: int} */
	private static function claimBatch(string $worker, int $limit, int $lease): array
	{
		$table = Database::table('mail_outbox');
		$now = time();
		try {
			return self::withLiveConnection(
				/** @return array{0: list<array<string,mixed>>, 1: int} */
				static function (PDO $pdo) use ($table, $worker, $limit, $now, $lease): array {
					try {
						$pdo->beginTransaction();
						$dead = $pdo->prepare(
							"UPDATE `{$table}` SET `status` = 'dead', `lease_owner` = NULL, `lease_until` = NULL, `updated_at` = ?,
							 `last_error` = 'The mail worker died while sending it.'
							 WHERE `status` = 'sending' AND `lease_until` <= ? AND `attempts` >= `max_attempts`"
						);
						$dead->execute([$now, $now]);
						$ids = $pdo->query(
							"SELECT `id` FROM `{$table}`
							 WHERE (`status` = 'pending' AND `next_attempt_at` <= {$now})
							    OR (`status` = 'sending' AND `lease_until` <= {$now})
							 ORDER BY `next_attempt_at`, `id`
							 LIMIT {$limit} FOR UPDATE SKIP LOCKED"
						)->fetchAll(PDO::FETCH_COLUMN);
						if ($ids === []) {
							$pdo->commit();
							return [[], $dead->rowCount()];
						}
						$in = implode(',', array_map('intval', $ids));
						$claim = $pdo->prepare(
							"UPDATE `{$table}` SET `status` = 'sending', `lease_owner` = ?, `lease_until` = ?, `updated_at` = ?
							 WHERE `id` IN ({$in})"
						);
						$claim->execute([$worker, $now + $lease, $now]);
						$rows = $pdo->query("SELECT * FROM `{$table}` WHERE `id` IN ({$in}) ORDER BY `id`")->fetchAll(PDO::FETCH_ASSOC);
						$pdo->commit();
						return [$rows, $dead->rowCount()];
					} catch (Throwable $e) {
						try {
							if ($pdo->inTransaction()) {
								$pdo->rollBack();
							}
						} catch (Throwable) {
						}
						throw $e;
					}
				}
			);
		} catch (Throwable $e) {
			error_log('Mail outbox claim failed: ' . $e->getMessage());
			return [[], 0];
		}
	}

	/** @param array<string, mixed> $row */
	private static function beginAttempt(array $row, string $worker, int $lease): bool
	{
		$table = Database::table('mail_outbox');
		$now = time();
		$expired = $row['expires_at'] !== null && (int) $row['expires_at'] <= $now;
		$change = $expired
			? "`status` = 'expired', `html_body` = '', `headers` = '', `lease_owner` = NULL, `lease_until` = NULL"
			: '`attempts` = `attempts` + 1, `last_error` = NULL, `lease_until` = ' . ($now + $lease);
		try {
			$mine = self::withLiveConnection(static function (PDO $pdo) use ($table, $change, $now, $row, $worker): bool {
				$stmt = $pdo->prepare(
					"UPDATE `{$table}` SET {$change}, `updated_at` = ? WHERE `id` = ? AND `status` = 'sending' AND `lease_owner` = ?"
				);
				$stmt->execute([$now, (int) $row['id'], $worker]);
				return $stmt->rowCount() === 1;
			});
			return $mine && !$expired;
		} catch (Throwable $e) {
			error_log('Mail outbox attempt failed: ' . $e->getMessage());
			return false;
		}
	}

	private static function release(string $worker): void
	{
		$table = Database::table('mail_outbox');
		self::withLiveConnection(static function (PDO $pdo) use ($table, $worker): void {
			$pdo->prepare(
				"UPDATE `{$table}` SET `status` = 'pending', `lease_owner` = NULL, `lease_until` = NULL
				 WHERE `status` = 'sending' AND `lease_owner` = ?"
			)->execute([$worker]);
		});
	}

	private static function finishAttempt(int $id, string $worker, ?Throwable $failure): string
	{
		$table = Database::table('mail_outbox');
		$now = time();
		try {
			return self::withLiveConnection(
				static function (PDO $pdo) use ($table, $now, $id, $worker, $failure): string {
					if ($failure === null) {
						$stmt = $pdo->prepare(
							"UPDATE `{$table}` SET `status` = 'sent', `sent_at` = ?, `html_body` = '', `headers` = '',
							 `lease_owner` = NULL, `lease_until` = NULL, `last_error` = NULL,
							 `updated_at` = ?
							 WHERE `id` = ? AND `status` = 'sending' AND `lease_owner` = ?"
						);
						$stmt->execute([$now, $now, $id, $worker]);
						return $stmt->rowCount() === 1 ? 'sent' : '';
					}

					$stmt = $pdo->prepare(
						"SELECT `attempts`, `max_attempts` FROM `{$table}`
						 WHERE `id` = ? AND `status` = 'sending' AND `lease_owner` = ?"
					);
					$stmt->execute([$id, $worker]);
					$row = $stmt->fetch(PDO::FETCH_ASSOC);
					if (!$row) {
						return '';
					}
					$dead = $failure->getCode() === self::REFUSED || (int) $row['attempts'] >= (int) $row['max_attempts'];
					$delay = max(self::delay((int) $row['attempts']), $failure->getCode() === self::UNCONFIRMED ? self::UNCONFIRMED_DELAY : 0);
					$update = $pdo->prepare(
						"UPDATE `{$table}` SET `status` = ?, `next_attempt_at` = ?,
						 `lease_owner` = NULL, `lease_until` = NULL, `last_error` = ?,
						 `updated_at` = ?
						 WHERE `id` = ? AND `status` = 'sending' AND `lease_owner` = ?"
					);
					$update->execute([
						$dead ? 'dead' : 'pending',
						$dead ? $now : $now + $delay,
						self::sanitizeError($failure->getMessage()),
						$now,
						$id,
						$worker,
					]);
					if ($update->rowCount() !== 1) {
						return '';
					}
					return $dead ? 'dead' : 'retried';
				}
			);
		} catch (Throwable $e) {
			error_log('Mail outbox finalization failed: ' . $e->getMessage());
			return '';
		}
	}

	/**
	 * One more try on a new connection: a lost result would send the letter again.
	 * @template T
	 * @param callable(PDO): T $operation
	 * @return T
	 */
	private static function withLiveConnection(callable $operation)
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			throw new RuntimeException('No database connection for the mail outbox.');
		}
		try {
			return $operation($pdo);
		} catch (PDOException $e) {
			if (!self::isConnectionLost($e)) {
				throw $e;
			}
			Database::resetInstance();
			$reconnected = Database::getInstance();
			if (!$reconnected) {
				throw $e;
			}
			return $operation($reconnected);
		}
	}

	private static function isConnectionLost(PDOException $e): bool
	{
		if (in_array((int) ($e->errorInfo[1] ?? 0), [2006, 2013, 4031], true)) {
			return true;
		}
		$message = $e->getMessage();
		return str_contains($message, 'server has gone away')
			|| str_contains($message, 'Lost connection');
	}

	private static function sanitizeError(string $error): string
	{
		return mb_substr(
			preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $error) ?? 'Mail transport failure.',
			0,
			1000
		);
	}

	/** @return array<string,string>|null */
	private static function renderEnvelope(
		string $to,
		string $subject,
		string $message,
		bool $messageIsHtml = false,
		?string $language = null
	): ?array
	{
		$from = trim((string) Database::getSetting(
			'email_from',
			'noreply@' . (self::siteHost() ?: 'localhost')
		));
		$fromName = Database::getSetting(
			'email_from_name',
			filehostAppName()
		);
		if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
			if (!self::$senderReported) {
				self::$senderReported = true;
				error_log('Mail not queued: the sender in the e-mail settings is not a valid address.');
			}
			return null;
		}
		if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
			return null;
		}
		$subject = preg_replace('/[\r\n]+/', ' ', trim($subject)) ?? '';
		$subject = mb_substr($subject, 0, 255);
		if ($subject === '') {
			return null;
		}
		$fromName = preg_replace('/[\r\n]+/', ' ', trim((string) $fromName)) ?? '';
		$subjectHeader = self::encodedWords($subject);
		$fromNameHeader = self::encodedWords($fromName);
		$headers = "MIME-Version: 1.0\r\n";
		$headers .= "Content-type: text/html; charset=UTF-8\r\n";
		$headers .= "From: {$fromNameHeader} <{$from}>\r\n";
		$headers .= "Reply-To: {$from}\r\n";
		$headers .= 'X-Mailer: TryHackX-Files/' . (defined('APP_VERSION') ? APP_VERSION : '1.0');

		$appNamePlain = filehostAppName();
		$footerLanguage = self::footerLanguage($language);
		$sentBy = htmlspecialchars(
			Lang::translateFor($footerLanguage, 'mail.footer_sent_by', ['app' => "\u{1}"]),
			ENT_QUOTES | ENT_SUBSTITUTE,
			'UTF-8'
		);
		$sentBy = str_replace(
			"\u{1}",
			'<strong>' . htmlspecialchars($appNamePlain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>',
			$sentBy
		);
		$ignoreNote = htmlspecialchars(
			Lang::translateFor($footerLanguage, 'mail.footer_ignore'),
			ENT_QUOTES | ENT_SUBSTITUTE,
			'UTF-8'
		);
		$body = $messageIsHtml
			? $message
			: nl2br(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
		$htmlMessage = "
		<html>
		<body style='font-family: -apple-system, BlinkMacSystemFont, \"Segoe UI\", Roboto, Helvetica, Arial, sans-serif; background-color: #f6f9fc; padding: 40px 0; margin: 0; color: #333;'>
			<div style='max-width: 600px; margin: 0 auto; background: #ffffff; padding: 40px; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); text-align: left;'>
				<h2 style='color: #1a1a1a; margin-top: 0; margin-bottom: 24px; font-size: 24px; font-weight: 600; text-align: center;'>" . htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</h2>
				<div style='color: #4a5568; line-height: 1.6; font-size: 16px;'>
					{$body}
				</div>
				<div style='margin-top: 40px; padding-top: 20px; border-top: 1px solid #e2e8f0; font-size: 14px; color: #718096; text-align: center;'>
					{$sentBy}<br>
					<small>{$ignoreNote}</small>
				</div>
			</div>
		</body>
		</html>
		";

		return [
			'to_email' => strtolower(trim($to)),
			'from_email' => strtolower($from),
			'subject' => $subject,
			'subject_header' => $subjectHeader,
			'headers' => $headers,
			'html_body' => $htmlMessage,
		];
	}

	private static function encodedWords(string $text): string
	{
		$words = [''];
		foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
			$last = count($words) - 1;
			if (strlen($words[$last] . $character) > 45) {
				$words[] = $character;
			} else {
				$words[$last] .= $character;
			}
		}
		return implode("\r\n ", array_map(static fn(string $word): string => '=?UTF-8?B?' . base64_encode($word) . '?=', $words));
	}

	private static function footerLanguage(?string $language): string
	{
		$language = trim((string) $language);
		if ($language !== '') {
			return $language;
		}
		if (PHP_SAPI !== 'cli') {
			return Lang::current();
		}
		return (string) Database::getSetting('default_language', 'pl');
	}

	/** @param array<string, mixed> $row */
	private static function deliverFrozen(array $row): bool
	{
		$to = (string) $row['to_email'];
		$from = (string) $row['from_email'];
		$subject = (string) $row['subject_header'];
		if (!filter_var($to, FILTER_VALIDATE_EMAIL)
			|| !filter_var($from, FILTER_VALIDATE_EMAIL)
			|| preg_match('/[\r\n]/', $to . $from . str_replace("\r\n ", '', $subject)) === 1) {
			return false;
		}
		[$method, $refusal] = self::resolveTransport(
			self::method(),
			self::noNewPrivileges(),
			self::phpMailGuard()
		);
		if ($refusal !== '') {
			throw new RuntimeException($refusal);
		}
		if ($method === 'php') {
			return @mail($to, $subject, (string) $row['html_body'], $row['headers'] . "\r\n" . self::messageId($row), '-f' . $from);
		}
		self::submit(self::transport($method), $row);
		return true;
	}

	private static function messageId(array $row): string
	{
		$domain = substr(strrchr((string) $row['from_email'], '@') ?: '@localhost', 1);
		return 'Message-ID: <' . substr(hash('sha256', 'message:' . $row['idempotency_key']), 0, 32) . '@' . $domain . '>';
	}

	/**
	 * NoNewPrivileges takes the setgid bit from Postfix's postdrop, and mail() then never returns.
	 * @return array{0:string,1:string}
	 */
	public static function resolveTransport(
		string $method,
		bool $noNewPrivileges,
		string $guard
	): array {
		if ($method !== 'php' || !$noNewPrivileges) {
			return [$method, ''];
		}
		if ($guard === 'off') {
			return ['php', ''];
		}
		if ($guard === 'local') {
			return ['local', ''];
		}
		return ['', 'PHP mail() is refused under NoNewPrivileges: a setgid postdrop cannot run '
			. 'there and mail() would block instead of failing. Choose the local mail server in '
			. 'Settings -> E-mail, or change the safeguard for PHP mail() if this host uses a '
			. 'mail agent that needs no privilege transition.'];
	}

	private static function runtimePath(): string
	{
		$directory = defined('DATA_DIR') ? DATA_DIR : dirname(__DIR__, 3) . '/data';
		return $directory . DIRECTORY_SEPARATOR . 'mail-worker.json';
	}

	/** @param array<string,mixed> $queue */
	public static function publishRuntime(array $queue, int $minimumIntervalSeconds = 30): void
	{
		$now = time();
		$snapshot = [
			'at' => $now,
			'pid' => getmypid(),
			'host' => gethostname() ?: '',
			'php' => PHP_VERSION,
			'version' => defined('APP_VERSION') ? APP_VERSION : '',
			'no_new_privs' => self::noNewPrivileges(),
			'supervised' => (string) (getenv('NOTIFY_SOCKET') ?: '') !== '',
			'method' => self::method(),
			'guard' => self::phpMailGuard(),
			'queue' => $queue,
		];
		$fingerprint = $snapshot;
		unset($fingerprint['at'], $fingerprint['queue']);
		$fingerprint = md5((string) json_encode($fingerprint));
		if (self::$runtimeFingerprint === $fingerprint
			&& $now - self::$runtimeWrittenAt < max(5, $minimumIntervalSeconds)) {
			return;
		}

		$path = self::runtimePath();
		$temporary = $path . '.' . getmypid() . '.tmp';
		$encoded = json_encode($snapshot, JSON_UNESCAPED_SLASHES);
		if ($encoded === false || @file_put_contents($temporary, $encoded, LOCK_EX) === false) {
			return;
		}
		if (!@rename($temporary, $path)) {
			@unlink($temporary);
			return;
		}
		@chmod($path, 0640);
		self::$runtimeFingerprint = $fingerprint;
		self::$runtimeWrittenAt = $now;
	}

	/** @return array<string,mixed>|null */
	public static function runtime(): ?array
	{
		$path = self::runtimePath();
		if (!is_file($path) || !is_readable($path)) {
			return null;
		}
		$raw = @file_get_contents($path);
		if ($raw === false) {
			return null;
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded) || !isset($decoded['at'])) {
			return null;
		}
		$decoded['stale'] = (time() - (int) $decoded['at']) > self::RUNTIME_FRESH_SECONDS;
		return $decoded;
	}

	public static function phpMailGuard(): string
	{
		$guard = strtolower(trim((string) Database::getSetting('email_php_mail_guard', 'fail')));
		return in_array($guard, ['fail', 'local', 'off'], true) ? $guard : 'fail';
	}

	public static function noNewPrivileges(): bool
	{
		if (self::$noNewPrivileges === null) {
			$status = is_readable('/proc/self/status')
				? (string) file_get_contents('/proc/self/status')
				: '';
			self::$noNewPrivileges = preg_match('/^NoNewPrivs:\s*1$/m', $status) === 1;
		}
		return self::$noNewPrivileges;
	}

	public static function method(): string
	{
		$method = strtolower(trim((string) Database::getSetting('email_method', 'php')));
		return in_array($method, ['php', 'local', 'smtp'], true) ? $method : 'php';
	}

	/** @return array{host:string,port:int,encryption:string,user:string,pass:string,connect:int,io:int,deadline:int} */
	private static function transport(string $method): array
	{
		if ($method === 'local') {
			[$host, $port] = self::localMtaEndpoint();
			return [
				'host' => $host,
				'port' => $port,
				'encryption' => '',
				'user' => '',
				'pass' => '',
				'connect' => self::LOCAL_MTA_CONNECT_TIMEOUT,
				'io' => self::LOCAL_MTA_IO_TIMEOUT,
				'deadline' => self::LOCAL_MTA_DEADLINE,
			];
		}
		return [
			'host' => trim((string) Database::getSetting('smtp_host', '')),
			'port' => max(1, min(65535, (int) Database::getSetting('smtp_port', 587))),
			'encryption' => strtolower(trim((string) Database::getSetting('smtp_encryption', 'tls'))),
			'user' => trim((string) Database::getSetting('smtp_user', '')),
			'pass' => (string) Database::getSecretSetting('smtp_pass', ''),
			'connect' => self::SMTP_CONNECT_TIMEOUT,
			'io' => self::SMTP_IO_TIMEOUT,
			'deadline' => self::SMTP_DEADLINE,
		];
	}

	/** @return array{0:string,1:int} */
	private static function localMtaEndpoint(): array
	{
		$configured = trim((string) (getenv('FILEHOST_LOCAL_MTA') ?: ''));
		if ($configured === '') {
			$configured = self::DEFAULT_LOCAL_MTA;
		}
		$host = $configured;
		$port = 25;
		if (preg_match('/\A(?<host>.+):(?<port>\d{1,5})\z/D', $configured, $match) === 1) {
			$host = $match['host'];
			$port = (int) $match['port'];
		}
		$host = trim($host, '[]');
		if ($host === '' || $port < 1 || $port > 65535) {
			return ['127.0.0.1', 25];
		}
		return [$host, $port];
	}

	/**
	 * @param array{host:string,port:int,encryption:string,user:string,pass:string,connect:int,io:int,deadline:int} $transport
	 * @param array<string, mixed> $row
	 */
	private static function submit(array $transport, array $row): void
	{
		$from = (string) $row['from_email'];
		if ($transport['host'] === '') {
			throw new RuntimeException('SMTP host is not configured.');
		}
		$encryption = $transport['encryption'];
		if (!in_array($encryption, ['', 'tls', 'ssl'], true)) {
			throw new RuntimeException('Unsupported SMTP encryption: ' . $encryption . '.');
		}
		$authority = (str_contains($transport['host'], ':')
			? '[' . $transport['host'] . ']'
			: $transport['host']) . ':' . $transport['port'];
		$started = microtime(true);
		$deadline = $started + $transport['deadline'];
		$errno = 0;
		$error = '';
		$socket = @stream_socket_client(
			($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $authority,
			$errno,
			$error,
			$transport['connect'],
			STREAM_CLIENT_CONNECT
		);
		if (!is_resource($socket)) {
			throw new RuntimeException(sprintf(
				'SMTP connect to %s failed: %s (%d).',
				$authority,
				$error !== '' ? $error : 'unknown error',
				$errno
			));
		}
		stream_set_timeout($socket, $transport['io']);
		try {
			self::expect($socket, [220], 'greeting', $deadline);
			$hello = self::heloName($from);
			self::command($socket, 'EHLO ' . $hello, [250], 'EHLO', $deadline);
			if ($encryption === 'tls') {
				self::command($socket, 'STARTTLS', [220], 'STARTTLS', $deadline);
				if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
					throw new RuntimeException('SMTP STARTTLS negotiation with ' . $authority . ' failed.');
				}
				self::command($socket, 'EHLO ' . $hello, [250], 'EHLO after STARTTLS', $deadline);
			}
			if ($transport['user'] !== '') {
				self::command($socket, 'AUTH LOGIN', [334], 'AUTH LOGIN', $deadline);
				self::command($socket, base64_encode($transport['user']), [334], 'AUTH user', $deadline);
				self::command($socket, base64_encode($transport['pass']), [235], 'AUTH password', $deadline);
			}
			self::command($socket, 'MAIL FROM:<' . $from . '>', [250], 'MAIL FROM', $deadline);
			self::command($socket, 'RCPT TO:<' . $row['to_email'] . '>', [250, 251], self::RECIPIENT, $deadline);
			self::command($socket, 'DATA', [354], 'DATA', $deadline);
			self::write($socket, self::dataPayload($row), $deadline);
			$wait = max(self::LOCAL_MTA_IO_TIMEOUT, self::CONVERSATION_LIMIT - (int) (microtime(true) - $started));
			stream_set_timeout($socket, $wait);
			self::expect($socket, [250], self::CONTENT, microtime(true) + $wait);
			stream_set_timeout($socket, 5);
			try {
				self::command($socket, 'QUIT', [221], 'QUIT', microtime(true) + 5);
			} catch (RuntimeException) {
			}
		} finally {
			fclose($socket);
		}
	}

	private static function siteHost(): string
	{
		return defined('APP_URL') ? (string) (parse_url((string) APP_URL, PHP_URL_HOST) ?: '') : '';
	}

	private static function heloName(string $from): string
	{
		$host = self::siteHost();
		if ($host === '') {
			$host = (string) substr(strrchr($from, '@') ?: '', 1);
		}
		return preg_match('/\A[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?\z/D', $host) === 1
			? $host
			: 'localhost';
	}

	private static function dataPayload(array $row): string
	{
		$body = (string) $row['html_body'];
		$message = 'Date: ' . date(DATE_RFC2822) . "\r\n"
			. self::messageId($row) . "\r\n"
			. "To: <{$row['to_email']}>\r\n"
			. "Subject: {$row['subject_header']}\r\n"
			. $row['headers'];
		if (preg_match('/^Content-Transfer-Encoding:/mi', $message) !== 1) {
			$message .= "\r\nContent-Transfer-Encoding: base64";
			$body = chunk_split(base64_encode($body), 76, "\r\n");
		}
		$payload = str_replace(["\r\n", "\r"], "\n", $message . "\r\n\r\n" . $body);
		$payload = preg_replace('/^\./m', '..', $payload) ?? $payload;
		$payload = str_replace("\n", "\r\n", $payload);
		if (!str_ends_with($payload, "\r\n")) {
			$payload .= "\r\n";
		}
		return $payload . ".\r\n";
	}

	/**
	 * @param resource $socket
	 * @param list<int> $expected
	 */
	private static function command(
		$socket,
		string $command,
		array $expected,
		string $label,
		float $deadline
	): void {
		self::write($socket, $command . "\r\n", $deadline);
		self::expect($socket, $expected, $label, $deadline);
	}

	/** @param resource $socket */
	private static function write($socket, string $payload, float $deadline): void
	{
		$offset = 0;
		$length = strlen($payload);
		while ($offset < $length) {
			if (microtime(true) > $deadline) {
				throw new RuntimeException('SMTP write exceeded the delivery deadline.');
			}
			$written = @fwrite($socket, substr($payload, $offset, 8192));
			if ($written === false || $written === 0) {
				throw new RuntimeException(
					'SMTP write failed after ' . $offset . ' of ' . $length . ' bytes.'
				);
			}
			$offset += $written;
		}
	}

	/**
	 * @param resource $socket
	 * @param list<int> $expected
	 */
	private static function expect($socket, array $expected, string $label, float $deadline): void
	{
		$code = 0;
		$text = [];
		do {
			if (microtime(true) > $deadline) {
				throw new RuntimeException('SMTP ' . $label . ' exceeded the delivery deadline.');
			}
			$line = fgets($socket, 4096);
			if ($line === false) {
				$meta = stream_get_meta_data($socket);
				throw new RuntimeException(sprintf(
					'SMTP %s got no reply (%s).',
					$label,
					empty($meta['timed_out']) ? 'connection closed' : 'timed out'
				), $label === self::CONTENT ? self::UNCONFIRMED : 0);
			}
			$code = (int) substr($line, 0, 3);
			$text[] = trim(substr($line, 4));
			$continued = isset($line[3]) && $line[3] === '-';
		} while ($continued);
		if (!in_array($code, $expected, true)) {
			$reply = self::sanitizeError(trim(implode(' ', array_filter($text))));
			$final = $code >= 500 && ($label === self::CONTENT || ($label === self::RECIPIENT && !str_starts_with($reply, '5.7.')));
			throw new RuntimeException(sprintf('SMTP %s rejected: %d %s', $label, $code, $reply), $final ? self::REFUSED : 0);
		}
	}
}
