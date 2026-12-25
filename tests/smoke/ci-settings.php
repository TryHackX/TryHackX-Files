<?php

require 'src/config.php';

$changes = [
	'user_activation_mode' => 'auto',
	'system_max_file_size_mb' => '32',
	'max_upload_folder_mb' => '0',
	'concurrent_downloads_guest' => '2',
	'concurrent_downloads_user' => '2',
	'recaptcha_enabled' => '0',
	'recaptcha_download_threshold' => '-1',
	'download_token_ttl' => '900',
	'limit_upload_guest' => '0',
	'limit_download_guest' => '0',
	'limit_upload_user' => '0',
	'limit_download_user' => '0',
	'email_from' => 'noreply@example.invalid',
];
foreach ($changes as $key => $value) {
	Database::setSetting($key, $value);
}
Database::invalidateSettingsCache();

$problems = Database::schemaContractProblems();
if ($problems !== [] || Database::getSetting('schema_ready', '0') !== '1') {
	fwrite(STDERR, "The fresh installation breaks the schema contract:\n- " . implode("\n- ", $problems) . "\n");
	exit(70);
}
echo json_encode(['schema_version' => (int) Database::getSetting('schema_version', '0'), 'settings' => count($changes)]) . "\n";
