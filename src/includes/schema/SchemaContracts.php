<?php

final class SchemaContracts
{
	private const FOREIGN_KEYS = [
		'user_group' => ['users', 'group_id', 'groups', 'id', 'SET NULL', 54],
		'file_owner' => ['files', 'user_id', 'users', 'id', 'RESTRICT', 54],
		'collection_owner' => ['collections', 'user_id', 'users', 'id', 'CASCADE', 54],
		'member_collection' => ['collection_files', 'collection_id', 'collections', 'id', 'CASCADE', 54],
		'member_file' => ['collection_files', 'file_id', 'files', 'id', 'CASCADE', 54],
		'report_file' => ['reports', 'file_id', 'files', 'id', 'SET NULL', 54, 66],
		'api_user' => ['api_keys', 'user_id', 'users', 'id', 'CASCADE', 54],
		'webhook_user' => ['webhooks', 'user_id', 'users', 'id', 'CASCADE', 54],
		'delivery_hook' => ['webhook_deliveries', 'webhook_id', 'webhooks', 'id', 'CASCADE', 54],
		'notification_user' => ['notifications', 'user_id', 'users', 'id', 'CASCADE', 54],
		'preference_user' => ['notification_prefs', 'user_id', 'users', 'id', 'CASCADE', 54],
		'recovery_user' => ['recovery_tokens', 'user_id', 'users', 'id', 'CASCADE', 54],
		'totp_user' => ['totp_recovery_codes', 'user_id', 'users', 'id', 'CASCADE', 54],
		'upload_token_user' => ['upload_tokens', 'user_id', 'users', 'id', 'CASCADE', 54],
		'download_token_user' => ['download_tokens', 'user_id', 'users', 'id', 'CASCADE', 54],
		'active_upload_user' => ['active_uploads', 'user_id', 'users', 'id', 'CASCADE', 54],
		'storage_res_user' => ['upload_storage_reservations', 'user_id', 'users', 'id', 'CASCADE', 54],
		'traffic_user' => ['traffic_logs', 'user_id', 'users', 'id', 'SET NULL', 54],
		'traffic_file' => ['traffic_logs', 'file_id', 'files', 'id', 'SET NULL', 54],
		'audit_user' => ['audit_log', 'user_id', 'users', 'id', 'SET NULL', 54],
		'plan_group' => ['plans', 'group_id', 'groups', 'id', 'SET NULL', 54, 55],
		'payment_user' => ['payments', 'user_id', 'users', 'id', 'SET NULL', 54],
		'payment_actor' => ['payments', 'actor_id', 'users', 'id', 'SET NULL', 54],
		'payment_plan' => ['payments', 'plan_id', 'plans', 'id', 'SET NULL', 54],
		'payment_ad' => ['payments', 'ad_id', 'ads', 'id', 'SET NULL', 54],
		'payment_package' => ['payments', 'package_id', 'ad_packages', 'id', 'SET NULL', 54],
		'ad_owner' => ['ads', 'owner_id', 'users', 'id', 'SET NULL', 54],
		'ad_approver' => ['ads', 'approved_by', 'users', 'id', 'SET NULL', 54],
		'ad_package' => ['ads', 'package_id', 'ad_packages', 'id', 'SET NULL', 54],
		'ad_stat' => ['ad_stats_daily', 'ad_id', 'ads', 'id', 'CASCADE', 54],
		'reservation_user' => ['download_reservations', 'user_id', 'users', 'id', 'SET NULL', 54],
		'effect_reservation' => ['download_reservation_effects', 'reservation_id', 'download_reservations', 'id', 'CASCADE', 54],
		'email_user' => ['email_reservations', 'user_id', 'users', 'id', 'SET NULL', 54],
		'promo_res_code' => ['promo_reservations', 'promo_id', 'promo_codes', 'id', 'RESTRICT', 54],
		'promo_res_order' => ['promo_reservations', 'ext_order_id', 'payments', 'ext_order_id', 'CASCADE', 54],
		'staff_group' => ['users', 'staff_group_id', 'groups', 'id', 'SET NULL', 59],
		'promo_plan' => ['promo_codes', 'plan_id', 'plans', 'id', 'SET NULL', 59],
		'remember_user' => ['remember_tokens', 'user_id', 'users', 'id', 'CASCADE', 63],
		'upload_part_user' => ['upload_parts', 'user_id', 'users', 'id', 'CASCADE', 65],
		'sign_in_user' => ['sign_ins', 'user_id', 'users', 'id', 'CASCADE', 66],
		'drop_box_user' => ['drop_boxes', 'user_id', 'users', 'id', 'CASCADE', 67],
	];

	private const STEPS = [
		1 => ['columns' => [
			'files' => [
				'id', 'original_name', 'mime_type', 'size', 'delete_token', 'uploaded_at', 'uploaded_ip', 'downloads', 'user_id',
			],
			'settings' => ['setting_key', 'setting_value'],
			'users' => [
				'id', 'username', 'email', 'password_hash', 'role', 'is_active', 'storage_limit', 'pending_email',
				'email_change_token', 'last_email_change_at', 'created_at',
			],
			'upload_tokens' => ['token', 'ip_address', 'user_id', 'created_at', 'files_count'],
			'blacklists' => ['id', 'type', 'value', 'created_at', 'expires_at', 'reason'],
			'reports' => [
				'id', 'file_id', 'reporter_name', 'reporter_email', 'report_title', 'additional_info', 'created_at', 'ip_address',
			],
			'download_tokens' => ['token', 'file_id', 'ip_address', 'user_id', 'created_at', 'used'],
			'active_downloads' => ['id', 'ip_address', 'file_id', 'started_at'],
			'recovery_tokens' => ['token', 'user_id', 'created_at', 'expires_at'],
			'recovery_attempts' => ['id', 'ip_address', 'attempted_at'],
			'security_events' => ['ip_address', 'event_type', 'counter', 'last_updated_at'],
			'traffic_logs' => [
				'id', 'ip_address', 'transfer_size', 'transfer_type', 'file_id', 'user_id', 'created_at',
			],
		]],
		2 => ['columns' => [
			'audit_log' => ['id', 'action', 'created_at'],
			'files' => ['expires_at', 'max_downloads', 'password_hash'],
		], 'indexes' => [
			'audit_log' => [
				'PRIMARY' => ['id'],
				'idx_created' => ['created_at'],
				'idx_action' => ['action'],
			],
		]],
		3 => [],
		4 => [
			'columns' => [
				'groups' => [
					'id', 'name', 'max_file_size_mb', 'max_files_per_session',
					'storage_quota_mb', 'limit_upload', 'limit_download',
					'concurrent_downloads', 'concurrent_connections_per_file',
					'is_default', 'created_at',
				],
				'users' => ['group_id'],
			],
			'indexes' => [
				'groups' => [
					'PRIMARY' => ['id'],
					'name' => ['name'],
					'idx_is_default' => ['is_default'],
				],
				'users' => ['idx_group_id' => ['group_id']],
			],
			'unique_indexes' => ['groups' => ['name']],
		],
		5 => ['columns' => ['files' => ['one_time', 'consumed_at']]],
		6 => [
			'columns' => [
				'collections' => [
					'id', 'name', 'user_id', 'delete_token', 'downloads', 'created_at',
				],
				'collection_files' => ['collection_id', 'file_id', 'position'],
			],
			'indexes' => [
				'collections' => [
					'PRIMARY' => ['id'],
					'idx_user_id' => ['user_id'],
					'idx_created' => ['created_at'],
				],
				'collection_files' => [
					'PRIMARY' => ['collection_id', 'file_id'],
					'idx_file' => ['file_id'],
				],
			],
		],
		7 => [
			'columns' => [
				'api_keys' => ['id', 'user_id', 'key_hash', 'key_prefix', 'created_at'],
			],
			'indexes' => ['api_keys' => [
				'PRIMARY' => ['id'],
				'uniq_hash' => ['key_hash'],
				'idx_user' => ['user_id'],
			]],
			'unique_indexes' => ['api_keys' => ['uniq_hash']],
		],
		8 => [
			'columns' => [
				'webhooks' => ['id', 'user_id', 'url', 'secret', 'events', 'is_active'],
				'webhook_deliveries' => [
					'id', 'webhook_id', 'event', 'payload', 'attempts', 'status',
					'next_attempt_at', 'created_at',
				],
			],
			'indexes' => [
				'webhooks' => [
					'PRIMARY' => ['id'],
					'idx_user' => ['user_id'],
				],
				'webhook_deliveries' => [
					'PRIMARY' => ['id'],
					'idx_pending' => ['status', 'next_attempt_at'],
					'idx_webhook' => ['webhook_id'],
				],
			],
		],
		9 => ['columns' => ['users' => ['totp_secret', 'totp_enabled']]],
		10 => [
			'columns' => ['rate_limits' => ['bucket', 'window_start', 'hits']],
			'indexes' => ['rate_limits' => [
				'PRIMARY' => ['bucket'],
				'idx_window' => ['window_start'],
			]],
		],
		11 => [],
		12 => [],
		13 => ['columns' => [
			'collections' => [
				'password_hash', 'expires_at', 'max_downloads', 'one_time', 'consumed_at',
			],
		]],
		14 => [
			'columns' => ['groups' => ['slug', 'is_system', 'permissions']],
			'indexes' => ['groups' => ['uniq_slug' => ['slug']]],
			'unique_indexes' => ['groups' => ['uniq_slug']],
		],
		15 => [
			'columns' => ['totp_recovery_codes' => [
				'id', 'user_id', 'code_hash', 'created_at', 'used_at',
			]],
			'indexes' => ['totp_recovery_codes' => [
				'PRIMARY' => ['id'],
				'idx_user_unused' => ['user_id', 'used_at'],
			]],
		],
		16 => ['columns' => ['users' => ['language']]],
		17 => ['columns' => [
			'files' => ['on_limit_action'],
			'collections' => ['on_limit_action'],
		]],
		18 => ['columns' => [
			'plans' => [
				'id', 'name', 'group_id', 'price', 'duration_days', 'description',
				'features', 'enabled', 'sort_order', 'created_at',
			],
			'users' => ['group_expires_at'],
		], 'indexes' => ['plans' => [
			'PRIMARY' => ['id'],
			'idx_enabled' => ['enabled'],
		]]],
		19 => ['columns' => ['users' => ['limits_over_since']]],
		20 => [
			'columns' => [
				'users' => ['registered_ip'],
				'email_reservations' => ['id', 'email', 'user_id', 'released_at'],
			],
			'indexes' => [
				'users' => ['idx_registered_ip' => ['registered_ip']],
				'email_reservations' => [
					'PRIMARY' => ['id'],
					'uniq_email' => ['email'],
					'idx_released' => ['released_at'],
				],
			],
			'unique_indexes' => ['email_reservations' => ['uniq_email']],
		],
		21 => [],
		22 => ['columns' => [
			'groups' => ['auto_delete_days'],
			'users' => ['group_changed_at'],
		]],
		23 => ['columns' => [
			'plans' => ['amount_minor', 'currency'],
			'payments' => [
				'id', 'ext_order_id', 'provider', 'plan_id', 'user_id', 'amount_minor',
				'currency', 'status', 'granted_at', 'created_at', 'updated_at',
			],
		], 'indexes' => ['payments' => [
			'PRIMARY' => ['id'],
			'uniq_ext_order' => ['ext_order_id'],
			'idx_user' => ['user_id'],
		]], 'unique_indexes' => ['payments' => ['uniq_ext_order']]],
		24 => [],
		25 => [
			'columns' => ['payments' => ['kind', 'actor_id']],
			'indexes' => ['payments' => ['idx_kind' => ['kind']]],
		],
		26 => ['columns' => ['plans' => ['kind', 'show_limits']]],
		27 => ['columns' => [
			'notifications' => [
				'id', 'user_id', 'type', 'group_key', 'subject', 'link', 'data',
				'count', 'created_at', 'updated_at', 'read_at',
			],
			'notification_prefs' => ['user_id', 'prefs', 'updated_at'],
		], 'indexes' => [
			'notifications' => [
				'PRIMARY' => ['id'],
				'idx_user_time' => ['user_id', 'updated_at'],
				'idx_user_unread' => ['user_id', 'read_at'],
			],
			'notification_prefs' => ['PRIMARY' => ['user_id']],
		]],
		28 => ['columns' => ['plans' => ['auto_content', 'is_system']]],
		29 => [
			'columns' => [
				'active_uploads' => ['id', 'ip_address', 'user_id', 'filename', 'started_at'],
			],
			'indexes' => ['active_uploads' => [
				'PRIMARY' => ['id'],
				'idx_started' => ['started_at'],
				'idx_updated' => ['updated_at'],
			]],
		],
		30 => [
			'columns' => [
				'ads' => ['id', 'owner_id', 'status', 'package_id', 'image_path', 'created_at'],
				'ad_packages' => ['id', 'name', 'amount_minor', 'currency', 'duration_days'],
				'ad_stats_daily' => ['day', 'ad_id', 'impressions', 'clicks'],
				'payments' => ['ad_id'],
			],
			'indexes' => [
				'ads' => [
					'PRIMARY' => ['id'],
					'idx_zone_status' => ['zone', 'status'],
					'idx_owner' => ['owner_id'],
					'idx_status' => ['status'],
				],
				'ad_packages' => ['PRIMARY' => ['id']],
				'ad_stats_daily' => ['PRIMARY' => ['ad_id', 'day']],
				'payments' => ['idx_ad' => ['ad_id']],
			],
		],
		31 => ['columns' => [
			'ad_packages' => ['kind', 'priority', 'weight_bonus'],
			'ads' => ['boost_weight', 'boost_until'],
			'payments' => ['package_id'],
		]],
		32 => ['columns' => [
			'ads' => ['parent_ad_id', 'self_paused', 'resubmitted_at'],
			'ad_packages' => ['addon_zones'],
			'users' => ['notification_seen_at'],
		], 'indexes' => ['ads' => ['idx_parent' => ['parent_ad_id']]]],
		33 => ['columns' => ['payments' => ['meta']]],
		34 => [],
		35 => [],
		36 => [
			'columns' => [
				'promo_codes' => [
					'id', 'code', 'percent_off', 'max_uses', 'used_count',
					'expires_at', 'enabled', 'created_at',
				],
			],
			'indexes' => ['promo_codes' => [
				'PRIMARY' => ['id'],
				'uniq_code' => ['code'],
			]],
			'unique_indexes' => ['promo_codes' => ['uniq_code']],
		],
		37 => [
			'columns' => ['payments' => [
				'processing_token', 'processing_started_at', 'processing_expires_at',
				'fulfillment_attempts', 'fulfillment_last_error',
			]],
			'indexes' => ['payments' => [
				'idx_fulfillment_lease' => ['status', 'processing_expires_at', 'granted_at'],
			]],
		],
		38 => ['columns' => ['users' => ['session_version']]],
		39 => [],
		40 => [
			'columns' => [
				'users' => [
					'activation_token', 'activation_expires_at',
					'last_activation_email_at', 'email_change_expires_at',
				],
				'recovery_tokens' => ['token', 'user_id', 'created_at', 'expires_at'],
			],
			'indexes' => ['recovery_tokens' => ['uniq_recovery_user' => ['user_id']]],
			'unique_indexes' => ['recovery_tokens' => ['uniq_recovery_user']],
		],
		41 => ['columns' => ['users' => ['totp_secret']]],
		42 => [
			'columns' => ['file_deletion_queue' => [
				'file_id', 'attempts', 'next_attempt_at', 'last_error', 'created_at',
			]],
			'indexes' => ['file_deletion_queue' => [
				'PRIMARY' => ['file_id'],
				'idx_deletion_due' => ['next_attempt_at', 'created_at'],
			]],
		],
		43 => [
			'columns' => [
				'payments' => ['product_snapshot'],
				'promo_codes' => ['reserved_count'],
				'promo_reservations' => [
					'ext_order_id', 'promo_id', 'status', 'created_at', 'updated_at',
				],
				'payment_events' => [
					'provider', 'event_id', 'ext_order_id', 'provider_status', 'received_at',
				],
				'ad_file_deletion_queue' => [
					'filename', 'attempts', 'next_attempt_at', 'last_error', 'created_at',
				],
			],
			'indexes' => [
				'promo_reservations' => [
					'PRIMARY' => ['ext_order_id'],
					'idx_promo_reservation' => ['promo_id', 'status'],
				],
				'payment_events' => [
					'PRIMARY' => ['provider', 'event_id'],
					'idx_payment_event_order' => ['ext_order_id', 'received_at'],
				],
				'ad_file_deletion_queue' => [
					'PRIMARY' => ['filename'],
					'idx_ad_deletion_due' => ['next_attempt_at', 'created_at'],
				],
			],
		],
		44 => [
			'columns' => ['upload_storage_reservations' => [
				'id', 'user_id', 'size', 'expires_at', 'created_at',
			]],
			'indexes' => ['upload_storage_reservations' => [
				'PRIMARY' => ['id'],
				'idx_upload_reservation_expiry' => ['expires_at'],
				'idx_upload_reservation_user' => ['user_id', 'expires_at'],
			]],
		],
		45 => ['columns' => ['ads' => ['purchase_duration_days']]],
		46 => ['columns' => ['users' => ['group_payment_ext_order_id']]],
		47 => [
			'columns' => ['migration_journal' => [
				'version', 'status', 'attempts', 'started_at', 'finished_at', 'last_error',
			]],
			'indexes' => [
				'migration_journal' => ['PRIMARY' => ['version']],
				'files' => [
					'idx_user_uploaded_id' => ['user_id', 'uploaded_at', 'id'],
				],
			],
		],
		48 => [
			'columns' => ['active_downloads' => ['instance_id', 'heartbeat_at']],
			'indexes' => ['active_downloads' => [
				'idx_active_heartbeat' => ['heartbeat_at'],
			]],
		],
		49 => [
			'columns' => ['webhook_deliveries' => [
				'event_id', 'lease_owner', 'lease_until', 'delivered_at',
			]],
			'indexes' => ['webhook_deliveries' => [
				'uniq_event_id' => ['event_id'],
				'idx_webhook_lease' => ['status', 'lease_until'],
			]],
			'unique_indexes' => ['webhook_deliveries' => ['uniq_event_id']],
		],
		50 => [
			'columns' => ['notifications' => ['open_stack_key', 'dedupe_key']],
			'indexes' => ['notifications' => [
				'uniq_open_stack' => ['user_id', 'open_stack_key'],
				'uniq_notification_dedupe' => ['user_id', 'dedupe_key'],
			]],
			'unique_indexes' => ['notifications' => [
				'uniq_open_stack', 'uniq_notification_dedupe',
			]],
		],
		51 => [
			'columns' => ['traffic_daily' => [
				'day', 'transfer_type', 'transfer_size', 'transfer_count',
			]],
			'indexes' => ['traffic_daily' => [
				'PRIMARY' => ['day', 'transfer_type'],
			]],
		],
		52 => [
			'columns' => ['download_reservations' => [
				'id', 'resource_type', 'resource_id', 'token_fingerprint',
				'active_download_id', 'user_id', 'ip_address', 'state', 'bytes_sent',
				'lease_until', 'created_at', 'started_at', 'finished_at', 'updated_at',
			]],
			'indexes' => ['download_reservations' => [
				'PRIMARY' => ['id'],
				'idx_download_reservation_lease' => ['state', 'lease_until'],
				'idx_download_reservation_resource' => ['resource_type', 'resource_id'],
			]],
		],
		53 => [
			'columns' => [
				'files' => ['consume_reservation_id'],
				'collections' => ['consume_reservation_id'],
				'download_tokens' => ['reservation_id', 'reserved_until', 'used_at'],
				'download_reservation_effects' => [
					'reservation_id', 'effect_type', 'resource_type', 'resource_id',
					'applied_at',
				],
			],
			'indexes' => [
				'download_tokens' => [
					'idx_download_token_reservation' => ['reservation_id', 'reserved_until'],
				],
				'download_reservation_effects' => [
					'PRIMARY' => [
						'reservation_id', 'effect_type', 'resource_type', 'resource_id',
					],
					'idx_download_effect_resource' => [
						'effect_type', 'resource_type', 'resource_id', 'reservation_id',
					],
				],
			],
		],
		54 => [],
		55 => [],
		56 => [
			'columns' => ['mail_outbox' => [
				'id', 'idempotency_key', 'content_hash', 'to_email', 'from_email',
				'subject', 'subject_header', 'headers', 'html_body', 'status',
				'attempts', 'max_attempts', 'next_attempt_at', 'lease_owner',
				'lease_until', 'last_error', 'created_at', 'updated_at', 'sent_at',
			]],
			'indexes' => ['mail_outbox' => [
				'PRIMARY' => ['id'],
				'uq_mail_outbox_idempotency' => ['idempotency_key'],
				'idx_mail_outbox_ready' => ['status', 'next_attempt_at', 'id'],
				'idx_mail_outbox_lease' => ['status', 'lease_until'],
			]],
			'unique_indexes' => ['mail_outbox' => ['uq_mail_outbox_idempotency']],
		],
		57 => ['indexes' => ['mail_outbox' => [
			'idx_mail_outbox_sent' => ['status', 'sent_at'],
		]]],
		58 => [
			'columns' => ['file_quarantine' => [
				'file_id', 'manifest_json', 'reason', 'actor_type', 'actor_id', 'size',
				'checksum', 'state', 'quarantine_until', 'attempts', 'next_attempt_at',
				'last_error', 'created_at', 'updated_at',
			]],
			'indexes' => ['file_quarantine' => [
				'PRIMARY' => ['file_id'],
				'idx_quarantine_due' => [
					'state', 'next_attempt_at', 'quarantine_until',
				],
			]],
		],
		59 => [
			'columns' => [
				'users' => ['staff_group_id'],
				'promo_codes' => ['scope', 'plan_id'],
			],
			'indexes' => [
				'users' => ['idx_staff_group_id' => ['staff_group_id']],
				'promo_codes' => ['idx_promo_scope_plan' => ['scope', 'plan_id']],
			],
		],
		60 => [],
		61 => [
			'columns' => [
				'groups' => ['transfer_quota_bytes', 'transfer_quota_period'],
				'plans' => ['limit_fields'],
				'active_uploads' => ['client_id', 'status'],
				'download_reservations' => [
					'quota_subject_type', 'quota_subject_key', 'quota_period',
					'quota_period_start', 'quota_reserved_bytes',
				],
				'transfer_quota_usage' => [
					'subject_type', 'subject_key', 'period', 'period_start',
					'used_bytes', 'reserved_bytes', 'updated_at',
				],
			],
			'indexes' => [
				'active_uploads' => [
					'idx_upload_client_status' => ['client_id', 'status', 'updated_at'],
				],
				'transfer_quota_usage' => [
					'PRIMARY' => ['subject_type', 'subject_key', 'period', 'period_start'],
					'idx_transfer_quota_updated' => ['updated_at'],
				],
			],
		],
		62 => [
			'indexes' => ['files' => [
				'idx_uploaded_ip' => ['uploaded_ip'],
			]],
		],
		63 => [
			'columns' => [
				'remember_tokens' => [
					'id', 'user_id', 'series', 'token_hash', 'expires_at',
					'created_at', 'last_used_at', 'last_ip', 'user_agent',
				],
			],
			'indexes' => [
				'remember_tokens' => [
					'PRIMARY' => ['id'],
					'uniq_remember_series' => ['series'],
					'idx_remember_user' => ['user_id'],
					'idx_remember_expires' => ['expires_at'],
				],
			],
			'unique_indexes' => ['remember_tokens' => ['uniq_remember_series']],
		],
		64 => [
			'columns' => ['users' => ['email_change_stage']],
		],
		65 => [
			'columns' => [
				'files' => ['retention_from', 'retention_warned', 'last_download_at', 'sha256'],
				'blocked_hashes' => [
					'sha256', 'file_name', 'size', 'blocked_by', 'created_at', 'attempts', 'announced',
					'last_attempt_at', 'last_user_id', 'last_ip',
				],
				'upload_parts' => [
					'id', 'file_id', 'folder', 'file_name', 'size', 'received', 'user_id', 'ip_address', 'upload_token',
					'reservation_id', 'client_id', 'live_row', 'created_at', 'updated_at', 'done_at',
				],
				'groups' => ['retention_since'],
				'users' => ['limits_over_kinds'],
				'file_quarantine' => ['owner_id', 'file_name', 'restore_requested_at'],
			],
			'indexes' => [
				'download_reservations' => ['idx_download_reservation_token' => ['token_fingerprint']],
				'file_quarantine' => ['idx_quarantine_owner' => ['owner_id', 'created_at']],
				'files' => ['idx_files_sha256' => ['sha256']],
				'blocked_hashes' => ['PRIMARY' => ['sha256']],
				'upload_parts' => ['PRIMARY' => ['id'], 'idx_upload_parts_updated' => ['updated_at']],
			],
		],
		66 => [
			'columns' => [
				'users' => ['devices_ended_at', 'banned_at', 'banned_until', 'ban_reason'],
				'blacklists' => ['user_id'],
				'collection_files' => ['password_checked'],
				'reports' => ['file_name', 'file_owner_id', 'status', 'resolved_at', 'resolved_by', 'resolved_name', 'resolution_note'],
				'notifications' => ['hidden_at'],
				'mail_outbox' => ['expires_at'],
				'settings_history' => ['id', 'saved_at', 'username', 'scope', 'undoes', 'changes'],
				'remember_tokens' => ['sign_in_id'],
				'api_keys' => ['scopes', 'expires_at'],
				'sign_ins' => [
					'id', 'user_id', 'browser', 'network', 'user_agent', 'last_ip', 'created_at', 'last_seen_at', 'ended_at', 'noticed_at', 'report_token',
				],
			],
			'indexes' => [
				'reports' => ['idx_report_status' => ['status', 'created_at']],
				'sign_ins' => [
					'idx_sign_in_user' => ['user_id', 'last_seen_at'],
					'idx_sign_in_seen' => ['last_seen_at'],
					'uniq_sign_in_report' => ['report_token'],
				],
			],
			'unique_indexes' => ['sign_ins' => ['uniq_sign_in_report']],
		],
		67 => [
			'columns' => [
				'site_pages' => ['page', 'lang', 'body', 'updated_at', 'updated_by'],
				'users' => ['terms_accepted_at'],
				'upload_passwords' => ['id', 'password_hash', 'created_at'],
				'drop_boxes' => ['id', 'user_id', 'title', 'note', 'password_hash', 'expires_at', 'max_bytes', 'max_files', 'collection_id', 'created_at'],
				'upload_tokens' => ['drop_box_id'],
				'upload_parts' => ['drop_box_id'],
				'upload_storage_reservations' => ['drop_box_id'],
			],
			'indexes' => [
				'site_pages' => ['PRIMARY' => ['page', 'lang']],
				'upload_passwords' => ['PRIMARY' => ['id']],
				'drop_boxes' => ['PRIMARY' => ['id'], 'idx_drop_box_owner' => ['user_id', 'created_at']],
			],
		],
		68 => [
			'columns' => [
				'payments' => ['is_test'],
				'ads' => ['former_owner', 'paused_at', 'banner_inherited'],
			],
			'indexes' => [
				'download_reservations' => ['idx_download_reservation_finished' => ['finished_at']],
				'notifications' => ['idx_notification_updated' => ['updated_at']],
			],
		],
	];

	/** @return array<int, array<string, array<string, array<int|string, mixed>>>> */
	public static function steps(): array
	{
		return self::STEPS;
	}

	public static function hash(): string
	{
		return hash('sha256', serialize([Database::CURRENT_SCHEMA_VERSION, self::STEPS, self::FOREIGN_KEYS]));
	}

	/**
	 * @return array{
	 *     columns: array<string, list<string>>,
	 *     indexes: array<string, array<string, list<string>>>,
	 *     unique: array<string, array<string, bool>>,
	 *     rules: array<string, string>
	 * }
	 */
	public static function structure(PDO $pdo, string $prefix): array
	{
		$structure = ['columns' => [], 'indexes' => [], 'unique' => [], 'rules' => []];
		$ofThisSite = addcslashes($prefix, '\\_%') . '%';
		$columns = $pdo->prepare(
			'SELECT `TABLE_NAME`, `COLUMN_NAME` FROM information_schema.COLUMNS
			 WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE ? ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`'
		);
		$columns->execute([$ofThisSite]);
		foreach ($columns->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
			$structure['columns'][$table][] = $column;
		}
		$indexes = $pdo->prepare(
			'SELECT `TABLE_NAME`, `INDEX_NAME`, `COLUMN_NAME`, `NON_UNIQUE` FROM information_schema.STATISTICS
			 WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE ? ORDER BY `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`'
		);
		$indexes->execute([$ofThisSite]);
		foreach ($indexes->fetchAll(PDO::FETCH_NUM) as [$table, $index, $column, $repeats]) {
			$structure['indexes'][$table][$index][] = $column;
			$structure['unique'][$table][$index] = (int) $repeats === 0;
		}
		$structure['rules'] = $pdo->query(
			"SELECT `CONSTRAINT_NAME`, IF(`DELETE_RULE` = 'NO ACTION', 'RESTRICT', `DELETE_RULE`)
			 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE `CONSTRAINT_SCHEMA` = DATABASE()"
		)->fetchAll(PDO::FETCH_KEY_PAIR);
		return $structure;
	}

	/**
	 * @template T
	 * @param array<string, array<T>> $byTable
	 * @return array<T>
	 */
	private static function of(array $byTable, string $table): array
	{
		return $byTable[$table] ?? $byTable[strtolower($table)] ?? [];
	}

	/**
	 * @param array<string, mixed>|null $structure
	 * @return list<string>
	 */
	public static function problems(PDO $pdo, string $prefix, int $step, ?array $structure = null): array
	{
		if (!isset(self::STEPS[$step])) {
			return ["Migration {$step} has no declared contract."];
		}
		$problems = self::missingParts($prefix, $step, $structure ?? self::structure($pdo, $prefix));
		return $problems ?: array_filter([self::dataProblem($pdo, $prefix, $step)]);
	}

	/** @return list<string> */
	public static function allProblems(PDO $pdo, string $prefix): array
	{
		$structure = self::structure($pdo, $prefix);
		$problems = [];
		foreach (array_keys(self::STEPS) as $step) {
			foreach (self::missingParts($prefix, $step, $structure) as $problem) {
				$problems[] = "v{$step}: {$problem}";
			}
		}
		if ($problems !== []) {
			return $problems;
		}
		foreach (array_keys(self::STEPS) as $step) {
			$problem = self::dataProblem($pdo, $prefix, $step);
			if ($problem !== '') {
				$problems[] = "v{$step}: {$problem}";
			}
		}
		return $problems;
	}

	/**
	 * @param array<string, mixed> $structure
	 * @return list<string>
	 */
	private static function missingParts(string $prefix, int $step, array $structure): array
	{
		$problems = [];
		foreach (self::STEPS[$step]['columns'] ?? [] as $table => $required) {
			$present = self::of($structure['columns'], $prefix . $table);
			if ($present === []) {
				$problems[] = "table {$prefix}{$table} is missing";
				continue;
			}
			$missing = array_diff($required, $present);
			if ($missing !== []) {
				$problems[] = "columns missing from {$prefix}{$table}: " . implode(', ', $missing);
			}
		}
		foreach (self::brokenIndexes($prefix, $step, $structure) as $table => $indexes) {
			foreach (array_keys($indexes) as $index) {
				$problems[] = "index {$prefix}{$table}.{$index} is missing or malformed";
			}
		}
		foreach (self::brokenForeignKeys($prefix, $step, $structure) as $name) {
			$problems[] = 'foreign key ' . self::foreignKeyName($prefix, $name) . ' is missing or malformed';
		}
		return $problems;
	}

	/**
	 * @param array<string, mixed> $structure
	 * @return array<string, array<string, array{columns: list<string>, unique: bool, present: bool}>>
	 */
	private static function brokenIndexes(string $prefix, int $step, array $structure): array
	{
		$broken = [];
		foreach (self::STEPS[$step]['indexes'] ?? [] as $table => $required) {
			$present = self::of($structure['indexes'], $prefix . $table);
			$unique = self::of($structure['unique'], $prefix . $table);
			foreach ($required as $index => $columns) {
				$mustBeUnique = $index === 'PRIMARY'
					|| in_array($index, self::STEPS[$step]['unique_indexes'][$table] ?? [], true);
				if (($present[$index] ?? null) !== $columns || ($mustBeUnique && !$unique[$index])) {
					$broken[$table][$index] = ['columns' => $columns, 'unique' => $mustBeUnique, 'present' => isset($present[$index])];
				}
			}
		}
		return $broken;
	}

	public static function repairIndexes(PDO $pdo, string $prefix, int $step): void
	{
		$structure = self::structure($pdo, $prefix);
		foreach (self::brokenIndexes($prefix, $step, $structure) as $table => $indexes) {
			$columnsOfTable = self::of($structure['columns'], $prefix . $table);
			foreach ($indexes as $index => ['columns' => $columns, 'unique' => $unique, 'present' => $present]) {
				if (array_diff($columns, $columnsOfTable) !== []) {
					continue;
				}
				[$drop, $add] = $index === 'PRIMARY'
					? ['DROP PRIMARY KEY', 'ADD PRIMARY KEY']
					: ["DROP INDEX `{$index}`", 'ADD ' . ($unique ? 'UNIQUE ' : '') . "INDEX `{$index}`"];
				$pdo->exec(
					"ALTER TABLE `{$prefix}{$table}` " . ($present ? "{$drop}, " : '') . $add
					. ' (`' . implode('`, `', $columns) . '`)'
				);
			}
		}
	}

	private static function foreignKeyName(string $prefix, string $name): string
	{
		return substr('fk_' . substr(hash('sha256', $prefix), 0, 8) . '_' . $name, 0, 64);
	}

	/**
	 * @param array<string, mixed> $structure
	 * @return list<string>
	 */
	private static function brokenForeignKeys(string $prefix, int $step, array $structure): array
	{
		$broken = [];
		foreach (self::FOREIGN_KEYS as $name => $key) {
			$settledIn = $key[6] ?? $key[5];
			if ($key[5] !== $step && $settledIn !== $step) {
				continue;
			}
			$rule = $structure['rules'][self::foreignKeyName($prefix, $name)] ?? null;
			if ($rule === null || ($settledIn === $step && $rule !== $key[4])) {
				$broken[] = $name;
			}
		}
		return $broken;
	}

	public static function repairForeignKeys(PDO $pdo, string $prefix, int $step): void
	{
		foreach (self::brokenForeignKeys($prefix, $step, self::structure($pdo, $prefix)) as $name) {
			self::dropOutdatedForeignKey($pdo, $prefix, $name);
			[$child, $column, $parent, $parentColumn, $onDelete] = self::FOREIGN_KEYS[$name];
			$constraint = self::foreignKeyName($prefix, $name);
			$pdo->exec(
				"ALTER TABLE `{$prefix}{$child}` ADD CONSTRAINT `{$constraint}` FOREIGN KEY (`{$column}`)
				 REFERENCES `{$prefix}{$parent}` (`{$parentColumn}`) ON DELETE {$onDelete}"
			);
		}
	}

	public static function dropOutdatedForeignKey(PDO $pdo, string $prefix, string $name): void
	{
		$constraint = self::foreignKeyName($prefix, $name);
		$rule = self::structure($pdo, $prefix)['rules'][$constraint] ?? null;
		if ($rule !== null && $rule !== self::FOREIGN_KEYS[$name][4]) {
			$pdo->exec("ALTER TABLE `{$prefix}" . self::FOREIGN_KEYS[$name][0] . "` DROP FOREIGN KEY `{$constraint}`");
		}
	}

	/** @return list<string> */
	public static function blockedExtensions(): array
	{
		return array_values(array_unique(array_filter(array_map(
			static fn(string $extension): string => strtolower(ltrim(trim($extension), '.')),
			explode(',', (string) Database::getSetting('blocked_extensions', ''))
		))));
	}

	private static function dataProblem(PDO $pdo, string $prefix, int $step): string
	{
		$count = static function (string $sql, array $values = []) use ($pdo): int {
			$statement = $pdo->prepare($sql);
			$statement->execute($values);
			return (int) $statement->fetchColumn();
		};
		$settings = "SELECT COUNT(*) FROM `{$prefix}settings` WHERE `setting_key` IN ";
		switch ($step) {
			case 3:
				return $count(
					"SELECT COUNT(*) FROM `{$prefix}reports` r LEFT JOIN `{$prefix}files` f ON f.`id` = r.`file_id`
					 WHERE r.`file_id` IS NOT NULL AND f.`id` IS NULL"
				) > 0 ? 'orphaned reports remain' : '';
			case 4:
				return $count("SELECT COUNT(*) FROM `{$prefix}groups` WHERE `is_default` = 1") < 1
					? 'default user group is missing' : '';
			case 11:
				return $count($settings . "('recaptcha_report_threshold_time', 'recaptcha_on_download')") > 0
					? 'legacy reCAPTCHA aliases remain' : '';
			case 12:
				$password = (string) Database::getSetting('smtp_pass', '');
				return $password !== '' && !Crypto::isEncrypted($password) ? 'SMTP password remains plaintext' : '';
			case 14:
				return $count(
					"SELECT COUNT(DISTINCT `slug`) FROM `{$prefix}groups` WHERE `slug` IN ('guest', 'user') AND `is_system` = 1"
				) !== 2 ? 'guest/user system groups are incomplete' : '';
			case 21:
				$column = $pdo->prepare(
					"SELECT `COLUMN_DEFAULT` FROM information_schema.COLUMNS
					 WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = 'storage_limit'"
				);
				$column->execute([$prefix . 'users']);
				return (string) $column->fetchColumn() !== '0' ? 'users.storage_limit default is not zero' : '';
			case 34:
				return $count($settings . "('ads_max_banner_mb')") > 0 ? 'legacy ads_max_banner_mb setting remains' : '';
			case 35:
				return $count($settings . "('ads_consent_required')") > 0 ? 'legacy ads_consent_required setting remains' : '';
			case 39:
				return array_diff(Database::ACTIVE_DOCUMENT_EXTENSIONS, self::blockedExtensions()) !== []
					? 'active-document extension blocklist is incomplete' : '';
			case 41:
				return $count(
					"SELECT COUNT(*) FROM `{$prefix}users`
					 WHERE `totp_secret` IS NOT NULL AND `totp_secret` <> '' AND `totp_secret` NOT LIKE 'enc:v1:%'"
				) > 0 ? 'plaintext TOTP secrets remain' : '';
			case 60:
				$moderator = $pdo->query(
					"SELECT `id` FROM `{$prefix}groups` WHERE `slug` = 'moderator' AND `is_system` = 1 AND `is_default` = 0"
				)->fetchAll(PDO::FETCH_COLUMN);
				if (count($moderator) !== 1) {
					return 'Moderator system group is missing or duplicated';
				}
				return $count(
					"SELECT COUNT(*) FROM `{$prefix}users`
					 WHERE (`role` = 'moderator' AND COALESCE(`staff_group_id`, 0) <> ?)
					    OR (`role` <> 'moderator' AND `staff_group_id` IS NOT NULL)",
					[(int) $moderator[0]]
				) > 0 ? 'role-bound Moderator group assignments are inconsistent' : '';
		}
		return '';
	}
}
