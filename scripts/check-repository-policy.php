<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__);
$errors = [];

$workflowFiles = glob($root . '/.github/workflows/*.{yml,yaml}', GLOB_BRACE) ?: [];
foreach ($workflowFiles as $workflow) {
	$lines = file($workflow, FILE_IGNORE_NEW_LINES) ?: [];
	foreach ($lines as $index => $line) {
		if (!preg_match('/^\s*(?:-\s+)?uses:\s*([^\s#]+)/', $line, $match)) {
			continue;
		}
		$reference = trim($match[1], '"\'');
		if (str_starts_with($reference, './')) {
			continue;
		}
		$at = strrpos($reference, '@');
		$revision = $at === false ? '' : substr($reference, $at + 1);
		if (!preg_match('/^[a-f0-9]{40}$/', $revision)) {
			$relative = substr($workflow, strlen($root) + 1);
			$errors[] = "{$relative}:" . ($index + 1)
				. ' must pin each external action to a full commit SHA';
		}
	}
}

function policyNormaliseName(string $name): string
{
	return strtolower((string) preg_replace('/[-_.]+/', '-', $name));
}

/** @return array<string, array{version: string, marker: string, hashes: int}> */
function policyParseLock(string $content): array
{
	$pins = [];
	$current = null;
	foreach (preg_split('/\R/', $content) ?: [] as $line) {
		if (preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]*)==([^\s;\\\\]+)\s*(?:;\s*([^\\\\]*?))?\s*\\\\?\s*$/', $line, $match)) {
			$current = policyNormaliseName($match[1]);
			$pins[$current] = ['version' => $match[2], 'marker' => trim($match[3] ?? ''), 'hashes' => 0];
			continue;
		}
		if ($current !== null && preg_match('/^\s+--hash=sha256:[0-9a-f]{64}\s*\\\\?\s*$/', $line)) {
			$pins[$current]['hashes']++;
		}
	}
	return $pins;
}

/** @return array<string, list<string>> */
function policyParseRequirements(string $content): array
{
	$requirements = [];
	foreach (preg_split('/\R/', $content) ?: [] as $line) {
		$line = (string) preg_replace('/(?:^|\s)#.*$/', '', $line);
		if (!preg_match('/^\s*([A-Za-z0-9][A-Za-z0-9._-]*)\s*(?:\[[^\]]*\])?\s*([^;]*)/', $line, $match)) {
			continue;
		}
		$specifiers = array_values(array_filter(
			array_map('trim', explode(',', $match[2])),
			static fn(string $specifier): bool => $specifier !== ''
		));
		$requirements[policyNormaliseName($match[1])] = $specifiers;
	}
	return $requirements;
}

function policySatisfies(string $version, string $specifier): ?bool
{
	if (!preg_match('/^(~=|===|==|!=|<=|>=|<|>)\s*(\d+(?:\.\d+)*)(\.\*)?$/', $specifier, $match)
		|| !preg_match('/^(\d+(?:\.\d+)*)/', $version, $locked)) {
		return null;
	}
	[, $operator, $wanted] = $match;
	$wildcard = isset($match[3]) && $match[3] !== '';
	$have = array_map('intval', explode('.', $locked[1]));
	$want = array_map('intval', explode('.', $wanted));
	$order = 0;
	for ($i = 0, $n = max(count($have), count($want)); $i < $n && $order === 0; $i++) {
		$order = ($have[$i] ?? 0) <=> ($want[$i] ?? 0);
	}
	$prefix = static fn(array $parts): bool => array_slice($have + array_fill(0, count($parts), 0), 0, count($parts)) === $parts;
	if ($wildcard) {
		return match ($operator) {
			'==' => $prefix($want),
			'!=' => !$prefix($want),
			default => null,
		};
	}
	return match ($operator) {
		'==', '===' => $order === 0,
		'!=' => $order !== 0,
		'>=' => $order >= 0,
		'<=' => $order <= 0,
		'>' => $order > 0,
		'<' => $order < 0,
		'~=' => count($want) > 1 ? $order >= 0 && $prefix(array_slice($want, 0, -1)) : null,
		default => null,
	};
}

$lockPins = [];
foreach ([$root . '/requirements-lock.txt', $root . '/requirements-dev-lock.txt'] as $lock) {
	$content = is_file($lock) ? (string) file_get_contents($lock) : '';
	$relative = basename($lock);
	if ($content === '' || !str_contains($content, '--hash=sha256:')) {
		$errors[] = "{$relative} is missing SHA-256 package hashes";
	}
	if (preg_match('/^\s*(?:-e|--editable|https?:|git\+)/mi', $content)) {
		$errors[] = "{$relative} contains an editable or direct unpinned dependency";
	}
	$lockPins[$relative] = policyParseLock($content);
	foreach ($lockPins[$relative] as $name => $pin) {
		if ($pin['hashes'] < 1) {
			$errors[] = "{$relative} pins {$name} without a SHA-256 hash";
		}
	}
}

$runtimePins = $lockPins['requirements-lock.txt'] ?? [];
$devPins = $lockPins['requirements-dev-lock.txt'] ?? [];
foreach ($runtimePins as $name => $pin) {
	if (!isset($devPins[$name])) {
		$errors[] = "requirements-dev-lock.txt does not pin {$name}, which requirements-lock.txt does";
	} elseif ($devPins[$name]['version'] !== $pin['version'] || $devPins[$name]['marker'] !== $pin['marker']) {
		$errors[] = "{$name} differs between the lock files ({$pin['version']} vs {$devPins[$name]['version']}); "
			. 'recompile both with the commands in tests/README.md';
	}
}

foreach (['requirements.txt' => 'requirements-lock.txt', 'requirements-dev.txt' => 'requirements-dev-lock.txt'] as $input => $lock) {
	$inputText = is_file($root . '/' . $input) ? (string) file_get_contents($root . '/' . $input) : '';
	foreach (policyParseRequirements($inputText) as $name => $specifiers) {
		$pin = $lockPins[$lock][$name] ?? null;
		if ($pin === null) {
			$errors[] = "{$lock} does not pin {$name} from {$input}";
			continue;
		}
		foreach ($specifiers as $specifier) {
			$satisfied = policySatisfies($pin['version'], $specifier);
			if ($satisfied === null) {
				$errors[] = "{$input} gives {$name} the specifier '{$specifier}', which this check cannot compare";
			} elseif (!$satisfied) {
				$errors[] = "{$lock} pins {$name}=={$pin['version']}, which does not satisfy {$name}{$specifier} "
					. "from {$input}; recompile the locks with the commands in tests/README.md";
			}
		}
	}
}

foreach ([$root . '/docker/Dockerfile', $root . '/docker-compose.yml'] as $containerFile) {
	$content = is_file($containerFile) ? (string) file_get_contents($containerFile) : '';
	$relative = substr($containerFile, strlen($root) + 1);
	if (preg_match('/(?:FROM\s+\S+:latest\b|image:\s*\S+:latest\b)/i', $content)) {
		$errors[] = "{$relative} uses a floating latest tag";
	}
	$references = [];
	if (preg_match_all('/^\s*FROM\s+(?:--platform=\S+\s+)?(\S+)/mi', $content, $found)) {
		$references = array_merge($references, $found[1]);
	}
	if (preg_match_all('/^\s*image:\s*(\S+)/mi', $content, $found)) {
		$references = array_merge($references, $found[1]);
	}
	foreach ($references as $reference) {
		if (strcasecmp($reference, 'scratch') !== 0 && !preg_match('/@sha256:[0-9a-f]{64}$/', $reference)) {
			$errors[] = "{$relative} references {$reference} without an @sha256 digest";
		}
	}
}

$versionSources = [
	'src/config.php' => "/define\\('APP_VERSION',\\s*'([^']+)'\\)/",
	'scripts/mail-worker.php' => "/define\\('APP_VERSION',\\s*'([^']+)'\\)/",
	'sidecar/config.py' => '/^SERVER_VERSION\s*=\s*"([^"]+)"/m',
	'docs/MIGRATION.md' => '/upgrades a running installation to \*\*([0-9][^*]*)\*\*/',
	'docs/P24.md' => '/\*\*Application version:\*\*\s*([0-9][^\s<]*)/',
	'docs/ROADMAP.md' => '/for version ([0-9][^\s]*)/',
];
$changelog = is_file($root . '/CHANGELOG.md') ? (string) file_get_contents($root . '/CHANGELOG.md') : '';
$versions = [];
if (preg_match('/^## \[(\d+\.\d+\.\d+[^\]]*)\]/m', $changelog, $match)) {
	$versions['CHANGELOG.md'] = $match[1];
} else {
	$errors[] = 'CHANGELOG.md has no released version heading';
}
foreach ($versionSources as $relative => $pattern) {
	$text = is_file($root . '/' . $relative) ? (string) file_get_contents($root . '/' . $relative) : '';
	if (preg_match($pattern, $text, $match)) {
		$versions[$relative] = $match[1];
	} else {
		$errors[] = "{$relative} does not state the application version";
	}
}
if (count(array_unique($versions)) > 1) {
	$summary = [];
	foreach ($versions as $relative => $value) {
		$summary[] = "{$relative}={$value}";
	}
	$errors[] = 'the application version differs between files: ' . implode(', ', $summary);
}

$workflowText = is_file($root . '/.github/workflows/ci.yml') ? (string) file_get_contents($root . '/.github/workflows/ci.yml') : '';
$testsReadme = is_file($root . '/tests/README.md') ? (string) file_get_contents($root . '/tests/README.md') : '';
if (preg_match_all('/phpunit_sha256:\s*([0-9a-f]{64})/', $workflowText, $found)) {
	foreach (array_unique($found[1]) as $hash) {
		if (!str_contains($testsReadme, $hash)) {
			$errors[] = "tests/README.md does not list the PHPUnit phar checksum {$hash} from .github/workflows/ci.yml";
		}
	}
}

$devRequirements = is_file($root . '/requirements-dev.txt') ? (string) file_get_contents($root . '/requirements-dev.txt') : '';
if (preg_match('/^\s*uv\s*==\s*([^\s;#]+)/mi', $devRequirements, $uvPin)) {
	preg_match_all('/\buv==([^\s`]+)/', $testsReadme, $documentedUv);
	if (array_values(array_unique($documentedUv[1])) !== [$uvPin[1]]) {
		$errors[] = "tests/README.md must install uv=={$uvPin[1]}, the version requirements-dev.txt pins";
	}
}

$supervisor = (string) @file_get_contents($root . '/docker/supervisord.conf');
$dockerfile = (string) @file_get_contents($root . '/docker/Dockerfile');
$waitForInstall = (string) @file_get_contents($root . '/docker/wait-for-install.sh');
$dockerSmoke = (string) @file_get_contents($root . '/tests/smoke/docker-transfer.sh');
if (!str_contains($supervisor, '[program:upload]')
	|| !str_contains($supervisor, 'command=/app/docker/wait-for-install.sh /app/venv/bin/python /app/upload_server.py')) {
	$errors[] = 'docker/supervisord.conf must keep the upload process named upload and gated by installation';
}
if (!str_contains($supervisor, 'command=/app/docker/wait-for-install.sh php /app/scripts/mail-worker.php')) {
	$errors[] = 'docker/supervisord.conf must gate the mail worker until installation';
}
if (!preg_match('/^\[program:mail-worker\]$(?:(?!^\[).)*^startretries=(\d+)$/ms', $supervisor, $retries) || (int) $retries[1] < 100000) {
	$errors[] = 'docker/supervisord.conf must keep restarting the mail worker while the database is down';
}
if (!str_contains($supervisor, 'command=/app/docker/wait-for-install.sh /bin/sh -c "while true; do php /app/scripts/cleanup.php')) {
	$errors[] = 'docker/supervisord.conf must gate cleanup until installation';
}
if (!str_contains($dockerfile, 'chmod 0755 /app/docker/wait-for-install.sh')
	|| !str_contains($waitForInstall, 'while [ ! -f /app/config/config.local.php ]')) {
	$errors[] = 'docker/wait-for-install.sh must be executable and wait for the persistent config';
}
if (!preg_match('/^(?![ \t]*#).*\bsupervisorctl\s+-c\s+\S+\s+pid\s+upload\b/m', $dockerSmoke)) {
	$errors[] = 'tests/smoke/docker-transfer.sh must target the upload Supervisor program';
}

foreach ([
	$root . '/src/includes/auth_modal.php',
	$root . '/src/includes/auth_scripts.php',
	$root . '/src/includes/header_ui.php',
	$root . '/src/includes/AdRenderer.php',
	$root . '/public/index.php',
	$root . '/public/collection.php',
	$root . '/public/download.php',
	$root . '/public/panel.php',
	$root . '/public/premium.php',
	$root . '/public/assets/js/auth.js',
	$root . '/public/assets/js/ads-consent.js',
	$root . '/public/assets/js/adsense-slots.js',
	$root . '/public/assets/js/collection.js',
	$root . '/public/assets/js/download.js',
	$root . '/public/assets/js/index.js',
	$root . '/public/assets/js/uploader.js',
	$root . '/public/assets/js/upload-results.js',
	$root . '/public/assets/js/upload-password.js',
	$root . '/public/assets/js/upload-collection.js',
	$root . '/public/assets/js/notifications.js',
	$root . '/public/assets/js/panel-events.js',
	$root . '/public/assets/js/panel-notifications.js',
	$root . '/public/assets/js/premium.js',
] as $authFile) {
	$content = is_file($authFile) ? (string) file_get_contents($authFile) : '';
	$relative = substr($authFile, strlen($root) + 1);
	if (preg_match('/\.(?:innerHTML|outerHTML)\s*=|insertAdjacentHTML\s*\(/', $content)) {
		$errors[] = "{$relative} must not render data through an HTML-string sink";
	}
	if (preg_match('/<[^>]+\son(?:click|submit|change|input|load|error)\s*=/i', $content)) {
		$errors[] = "{$relative} must use delegated listeners instead of inline handlers";
	}
}

$secretPatterns = [
	'private key' => '/-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----/',
	'AWS access key' => '/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/',
	'GitHub token' => '/\bgh[pousr]_[A-Za-z0-9]{36,255}\b/',
	'Slack token' => '/\bxox[baprs]-[A-Za-z0-9-]{20,255}\b/',
	'Google API key' => '/\bAIza[0-9A-Za-z_-]{35}\b/',
	'Stripe live key' => '/\b(?:sk|rk)_live_[0-9A-Za-z]{16,255}\b/',
];

$excludedDirectories = [
	'.git', '.idea', '.pytest_cache', '.vscode', 'data', 'node_modules',
	'tools', 'uploads', 'venv',
];
$excludedNames = ['config.local.php', '.env'];
$iterator = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		static function (SplFileInfo $item) use ($excludedDirectories, $excludedNames): bool {
			if ($item->isDir()) {
				return !in_array($item->getFilename(), $excludedDirectories, true)
					&& !str_starts_with($item->getFilename(), 'venv-');
			}
			return !in_array($item->getFilename(), $excludedNames, true)
				&& $item->getSize() <= 2 * 1024 * 1024;
		}
	)
);
foreach ($iterator as $file) {
	/** @var SplFileInfo $file */
	if (!$file->isFile()) {
		continue;
	}
	$content = @file_get_contents($file->getPathname());
	if ($content === false || str_contains($content, "\0")) {
		continue;
	}
	foreach ($secretPatterns as $label => $pattern) {
		if (preg_match($pattern, $content, $match, PREG_OFFSET_CAPTURE)) {
			$offset = $match[0][1];
			$line = substr_count(substr($content, 0, $offset), "\n") + 1;
			$relative = substr($file->getPathname(), strlen($root) + 1);
			$errors[] = "{$relative}:{$line} resembles a {$label}";
		}
	}
}

if ($errors) {
	foreach ($errors as $error) {
		fwrite(STDERR, "POLICY: {$error}\n");
	}
	exit(1);
}

echo "Repository policy checks passed.\n";
