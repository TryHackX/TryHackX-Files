<?php

if (!defined('APP_ROOT')) {
	exit;
}
$accent = ['ok' => '#22c55e', 'ask' => '#f59e0b', 'bad' => '#ef4444'][$state] ?? '#6366f1';
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(Lang::current()) ?>"<?= Theme::attributes() ?>>

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<?= Theme::script(APP_URL) ?>
	<meta name="robots" content="noindex, nofollow">
	<title><?= htmlspecialchars($title) ?> — <?= htmlspecialchars(APP_NAME) ?></title>
	<link rel="stylesheet" href="<?= htmlspecialchars(APP_URL) ?>/assets/fontawesome/css/all.min.css?v=<?= APP_VERSION ?>">
	<style>
		:root {
			color-scheme: dark;
			--page-bg: #0f1117;
			--text: #e2e8f0;
			--muted: #94a3b8;
			--card-bg: #171a23;
			--card-line: #242836;
			--btn-bg: #1e2230;
			--btn-line: #2c3142;
			--btn-bg-hover: #242938;
			--btn-line-hover: #3a4055;
		}
		.light {
			color-scheme: light;
			--page-bg: #fafafa;
			--text: #09090b;
			--muted: #52525b;
			--card-bg: #ffffff;
			--card-line: #e4e4e7;
			--btn-bg: #f4f4f5;
			--btn-line: #e4e4e7;
			--btn-bg-hover: #e4e4e7;
			--btn-line-hover: #d4d4d8;
		}
		* { box-sizing: border-box; }
		body {
			margin: 0;
			min-height: 100vh;
			display: flex;
			align-items: center;
			justify-content: center;
			padding: 24px;
			background: var(--page-bg);
			color: var(--text);
			font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
		}
		.card {
			max-width: 460px;
			width: 100%;
			padding: 34px 30px;
			text-align: center;
			background: var(--card-bg);
			border: 1px solid var(--card-line);
			border-radius: 16px;
		}
		.icon { font-size: 2.6rem; color: <?= $accent ?>; margin-bottom: 16px; }
		h1 { margin: 0 0 10px; font-size: 1.28rem; }
		p { margin: 0 0 22px; color: var(--muted); line-height: 1.6; font-size: 0.95rem; word-break: break-word; }
		.btn {
			display: inline-flex;
			align-items: center;
			gap: 8px;
			padding: 11px 22px;
			border: 1px solid var(--btn-line);
			border-radius: 9px;
			background: var(--btn-bg);
			color: var(--text);
			text-decoration: none;
			font-size: 0.92rem;
			font-family: inherit;
			cursor: pointer;
			transition: background .15s, border-color .15s;
		}
		.btn:hover { background: var(--btn-bg-hover); border-color: var(--btn-line-hover); }
		.btn-danger { background: #dc2626; border-color: #dc2626; color: #fff; }
		.btn-danger:hover { background: #b91c1c; border-color: #b91c1c; }
		.btn-primary { background: #5b5eef; border-color: #5b5eef; color: #fff; }
		.btn-primary:hover { background: #4d50dc; border-color: #4d50dc; }
		.actions { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
	</style>
</head>

<body>
	<main class="card">
		<div class="icon"><i class="fa-solid <?= htmlspecialchars($icon) ?>"></i></div>
		<h1><?= htmlspecialchars($heading) ?></h1>
		<p><?= htmlspecialchars($message) ?></p>
		<div class="actions">
			<?php if ($state === 'ask' && !empty($linkForm)): ?>
				<form method="post" action="<?= htmlspecialchars((string) $linkForm['action'], ENT_QUOTES) ?>" class="actions">
					<?php foreach ($linkForm['fields'] as $name => $value): ?>
						<input type="hidden" name="<?= htmlspecialchars((string) $name, ENT_QUOTES) ?>" value="<?= htmlspecialchars((string) $value, ENT_QUOTES) ?>">
					<?php endforeach; ?>
					<?php foreach ($linkForm['buttons'] as $button): ?>
						<button class="btn <?= htmlspecialchars($button['class'], ENT_QUOTES) ?>" type="submit" name="answer" value="<?= htmlspecialchars($button['value'], ENT_QUOTES) ?>">
							<i class="fa-solid <?= htmlspecialchars($button['icon'], ENT_QUOTES) ?>" aria-hidden="true"></i> <?= htmlspecialchars($button['label']) ?>
						</button>
					<?php endforeach; ?>
				</form>
			<?php endif; ?>
			<a class="btn" href="<?= htmlspecialchars(APP_URL) ?>/">
				<i class="fa-solid fa-house"></i> <?= htmlspecialchars(__('common.back_home')) ?>
			</a>
		</div>
	</main>
</body>

</html>
