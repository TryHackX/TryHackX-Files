<?php

require_once __DIR__ . '/../PremiumSettings.php';

final class PremiumController
{
	public static function handleInvoice()
	{
		if (Database::getSetting('invoice_enabled', '0') !== '1') {
			http_response_code(404);
			exit;
		}
		if (empty($_SESSION['user_id'])) {
			http_response_code(403);
			exit(__('api.not_logged_in'));
		}
		$payment = PaymentRepository::byExtOrderId((string) ($_GET['order'] ?? ''));
		$isAdmin = !empty($_SESSION['is_admin']) || Permissions::has('premium.payments');
		if (!$payment
			|| (!$isAdmin && (int) $payment['user_id'] !== (int) $_SESSION['user_id'])
			|| in_array($payment['kind'] ?? '', PaymentRepository::LEDGER_ONLY, true)
			|| !in_array($payment['status'], [PaymentRepository::COMPLETED, PaymentRepository::REFUNDED], true)) {
			http_response_code(404);
			exit(__('api.payment_not_found'));
		}

		$snapshot = json_decode((string) ($payment['product_snapshot'] ?? ''), true);
		$snapshot = is_array($snapshot) ? $snapshot : [];
		$invoiceSnapshot = is_array($snapshot['invoice'] ?? null) ? $snapshot['invoice'] : [];

		$item = PaymentRepository::productName($payment) ?: (string) $payment['ext_order_id'];
		$buyer = is_array($invoiceSnapshot['buyer'] ?? null)
			? $invoiceSnapshot['buyer']
			: (Database::getUserById((int) $payment['user_id']) ?: []);
		$paidAt = (int) ($payment['granted_at'] ?: $payment['updated_at'] ?: $payment['created_at']);
		$number = array_key_exists('prefix', $invoiceSnapshot)
			? trim((string) $invoiceSnapshot['prefix'])
			: trim((string) Database::getSetting('invoice_prefix', 'FH'));
		$number = $number ?: 'FH';
		$number .= '/' . date('Y', $paidAt) . '/' . (int) $payment['id'];
		$seller = array_key_exists('seller', $invoiceSnapshot)
			? (string) $invoiceSnapshot['seller']
			: (string) Database::getSetting('invoice_seller', '');
		$footer = array_key_exists('footer', $invoiceSnapshot)
			? (string) $invoiceSnapshot['footer']
			: (string) Database::getSetting('invoice_footer', '');
		$amount = number_format(((int) $payment['amount_minor']) / 100, 2, ',', ' ') . ' ' . $payment['currency'];
		$refunded = $payment['status'] === PaymentRepository::REFUNDED;

		$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex');
		header("Content-Security-Policy: default-src 'none'; script-src 'self'; script-src-attr 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
		echo '<!DOCTYPE html><html lang="' . Lang::current() . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . $h(__('invoice.title')) . ' ' . $h($number) . '</title><style>'
			. 'body{font:14px/1.5 system-ui,sans-serif;color:#111;max-width:720px;margin:40px auto;padding:0 20px;}'
			. 'h1{font-size:1.3rem;margin:0 0 2px;} .muted{color:#666;} .grid{display:flex;gap:40px;margin:26px 0;}'
			. '.grid>div{flex:1;} .grid h2{font-size:0.8rem;text-transform:uppercase;letter-spacing:0.06em;color:#666;margin:0 0 6px;}'
			. 'table{width:100%;border-collapse:collapse;margin:10px 0 4px;} th,td{text-align:left;padding:10px 12px;border-bottom:1px solid #ddd;}'
			. 'th{font-size:0.8rem;text-transform:uppercase;letter-spacing:0.05em;color:#666;} td.num,th.num{text-align:right;}'
			. '.total{text-align:right;font-size:1.1rem;font-weight:700;margin:12px 0 4px;}'
			. '.refund{border:2px solid #c00;color:#c00;display:inline-block;padding:4px 12px;border-radius:6px;font-weight:700;margin:12px 0;}'
			. '.foot{margin-top:30px;color:#444;white-space:pre-line;font-size:0.85rem;}'
			. '.actions{margin:26px 0;} .actions button{padding:10px 22px;font:inherit;cursor:pointer;}'
			. 'code{overflow-wrap:anywhere;} .grid>div{min-width:0;overflow-wrap:anywhere;}'
			. '@media screen and (max-width:560px){body{margin:20px auto;} .grid{flex-direction:column;gap:18px;} th,td{padding:8px 6px;} .actions button{width:100%;}}'
			. '@media print{.actions{display:none;} body{margin:0;}}'
			. '</style></head><body>'
			. '<h1>' . $h(__('invoice.title')) . ' ' . $h($number) . '</h1>'
			. '<div class="muted">' . $h(__('invoice.issued', ['date' => Clock::date($paidAt)])) . '</div>'
			. ($refunded ? '<div class="refund">' . $h(__('invoice.refunded')) . '</div>' : '')
			. '<div class="grid"><div><h2>' . $h(__('invoice.seller')) . '</h2>'
			. nl2br($h($seller)) . '</div>'
			. '<div><h2>' . $h(__('invoice.buyer')) . '</h2>'
			. $h((string) ($buyer['username'] ?? ('#' . $payment['user_id'])))
			. '<br><span class="muted">' . $h((string) ($buyer['email'] ?? '')) . '</span></div></div>'
			. '<table><thead><tr><th>' . $h(__('invoice.item')) . '</th><th>' . $h(__('invoice.order_id')) . '</th>'
			. '<th class="num">' . $h(__('invoice.amount')) . '</th></tr></thead><tbody>'
			. '<tr><td>' . $h($item) . '</td><td><code>' . $h((string) $payment['ext_order_id']) . '</code></td>'
			. '<td class="num">' . $h($amount) . '</td></tr></tbody></table>'
			. '<div class="total">' . $h(__('invoice.total', ['amount' => $amount])) . '</div>'
			. '<div class="muted">' . $h(__('invoice.paid_via', ['provider' => strtoupper((string) $payment['provider'])])) . '</div>'
			. '<div class="foot">' . nl2br($h($footer)) . '</div>'
			. '<div class="actions"><button type="button" id="invoicePrint">' . $h(__('invoice.print')) . '</button></div>'
			. '<script src="' . $h(APP_URL) . '/assets/js/invoice.js?v=' . $h(APP_VERSION) . '" defer></script>'
			. '</body></html>';
		exit;
	}

	public static function handleMyPremium()
	{
		$userId = (int) $_SESSION['user_id'];
		$user = Database::getUserById($userId);
		$group = Database::getUserGroup($userId);
		$effectiveGroup = Database::getUserEffectiveGroup($userId);
		$limits = StorageEnforcer::limitsFor($userId);
		$status = StorageEnforcer::status($userId);
		$transfer = TransferQuotaRepository::forUser($userId, $effectiveGroup);

		echo json_encode([
			'success' => true,
			'enabled' => PremiumSettings::isEnabled(),
			'invoicesEnabled' => Database::getSetting('invoice_enabled', '0') === '1',
			'plan' => PlanRepository::heldBy($userId),
			'group' => $group ? [
				'name' => (string) $group['name'],
				'quotaMb' => (int) ($effectiveGroup['storage_quota_mb'] ?? 0),
				'maxFileMb' => (int) ($effectiveGroup['max_file_size_mb'] ?? 0),
				'filesPerSession' => GroupRepository::filesPerSessionFor($effectiveGroup, true),
				'concurrent' => (int) ($effectiveGroup['concurrent_downloads'] ?? 0),
				'retentionDays' => GroupRepository::retentionDays($effectiveGroup),
				'transferLimit' => (int) ($effectiveGroup['transfer_quota_bytes'] ?? 0),
				'transferPeriod' => (string) ($effectiveGroup['transfer_quota_period'] ?? 'week'),
			] : null,
			'expiresAt' => isset($user['group_expires_at']) ? (int) $user['group_expires_at'] : 0,
			'usage' => [
				'used' => (int) $status['used'],
				'quota' => (int) $limits['quota'],
				'files' => (int) ($status['files'] ?? 0),
				'transfer' => $transfer,
			],
			'payments' => array_map(fn($p) => [
				'id' => (int) $p['id'],
				'planName' => (string) ($p['plan_name'] ?? ''),
				'adName' => (string) ($p['ad_name'] ?? ''),
				'held' => PaymentRepository::returnNotice($p) === 'held',
				'amountMinor' => (int) $p['amount_minor'],
				'currency' => (string) $p['currency'],
				'status' => (string) $p['status'],
				'kind' => (string) ($p['kind'] ?? 'purchase'),
				'actorName' => (string) ($p['actor_name'] ?? ''),
				'createdAt' => (int) $p['created_at'],
				'extOrderId' => (string) ($p['ext_order_id'] ?? ''),
			], PaymentRepository::forUser($userId)),
		]);
	}
}
