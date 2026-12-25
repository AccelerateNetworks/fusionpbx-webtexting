<?php

//webtexting_threads.thread_uuid + webtexting_threads_last_seen + webtexting_message_templates
//schema reconciliation. the dsl in app_config.php declares the thread_uuid column but can't
//express DEFAULT uuid_generate_v4() or UNIQUE constraints; raw migrations encoded here.
//this lives in app_defaults.php (not app_config.php) because app_config.php is included by
//many regular pages where $database is not defined; app_defaults.php only runs from the
//upgrade/defaults process with $database set.
//pgsql-specific. uuid_generate_v4() requires uuid-ossp extension.
//note: $database->execute() swallows PDOExceptions and returns false, so check return values.

if ($domains_processed == 1 && isset($database)) {

	//run a statement, throwing on failure so the transaction below can roll back
		$webtexting_execute = function ($sql) use ($database) {
			if ($database->execute($sql) === false) {
				throw new Exception($database->message['message'] ?? 'unknown database error');
			}
		};

	//uuid-ossp is needed by the thread_uuid default and both tables below
		$database->execute("CREATE EXTENSION IF NOT EXISTS \"uuid-ossp\"");

	//webtexting_threads.thread_uuid default + unique constraint
		$default_applied = $database->select(
			"SELECT 1 FROM information_schema.columns
			 WHERE table_name = 'webtexting_threads'
			   AND column_name = 'thread_uuid'
			   AND column_default LIKE '%uuid_generate_v4%'",
			[], 'column'
		);
		$unique_applied = $database->select(
			"SELECT 1 FROM pg_constraint WHERE conname = 'webtexting_threads_thread_uuid_key'",
			[], 'column'
		);

		if (!$default_applied || !$unique_applied) {
			echo "webtexting: applying webtexting_threads.thread_uuid schema migration (one-time post-install)...<br/>";
			try {
				$webtexting_execute("BEGIN");

				// ADD COLUMN IF NOT EXISTS in case the dsl schema step hasn't added it yet.
				$webtexting_execute("ALTER TABLE webtexting_threads ADD COLUMN IF NOT EXISTS thread_uuid uuid");

				if (!$default_applied) {
					$webtexting_execute("UPDATE webtexting_threads SET thread_uuid = uuid_generate_v4() WHERE thread_uuid IS NULL");
					$webtexting_execute("ALTER TABLE webtexting_threads ALTER COLUMN thread_uuid SET DEFAULT uuid_generate_v4()");
				}

				if (!$unique_applied) {
					$webtexting_execute("ALTER TABLE webtexting_threads ADD CONSTRAINT webtexting_threads_thread_uuid_key UNIQUE (thread_uuid)");
				}

				$webtexting_execute("COMMIT");
				echo "webtexting: thread_uuid schema migration applied.<br/>";
			} catch (Throwable $e) {
				$database->execute("ROLLBACK");
				echo "webtexting: thread_uuid schema migration FAILED: " . htmlspecialchars($e->getMessage()) . "<br/>";
				echo "webtexting: apply manually: <code>BEGIN; CREATE EXTENSION IF NOT EXISTS \"uuid-ossp\"; ALTER TABLE webtexting_threads ADD COLUMN IF NOT EXISTS thread_uuid uuid; UPDATE webtexting_threads SET thread_uuid = uuid_generate_v4() WHERE thread_uuid IS NULL; ALTER TABLE webtexting_threads ALTER COLUMN thread_uuid SET DEFAULT uuid_generate_v4(); ALTER TABLE webtexting_threads ADD CONSTRAINT webtexting_threads_thread_uuid_key UNIQUE (thread_uuid); COMMIT;</code><br/>";
			}
		}

	//webtexting_threads_last_seen — read-state tracking table for the conversation viewer.
	//pgsql-specific (uuid, timestamptz). idempotent via IF NOT EXISTS.
		$database->execute("CREATE TABLE IF NOT EXISTS webtexting_threads_last_seen (
			thread_uuid    uuid NOT NULL,
			extension_uuid uuid NOT NULL,
			domain_uuid    uuid NOT NULL,
			timestamp      timestamptz,
			last_seen_uuid uuid NOT NULL DEFAULT uuid_generate_v4(),
			CONSTRAINT webtexting_threads_last_seen_pkey PRIMARY KEY (last_seen_uuid)
		)");

	//webtexting_message_templates — canned-reply / template storage.
	//pgsql-specific (uuid, timestamptz). idempotent via IF NOT EXISTS.
	//note: pkey constraint name has misspelled plural ("messages_templates") — replicated
	//verbatim to match production schema on sfo; cosmetic typo, harmless.
		$database->execute("CREATE TABLE IF NOT EXISTS webtexting_message_templates (
			email_template_uuid  uuid NOT NULL DEFAULT uuid_generate_v4(),
			domain_uuid          uuid,
			template_language    text,
			template_category    text,
			template_subcategory text,
			template_subject     text,
			template_body        text,
			template_type        text,
			template_enabled     text,
			template_description text,
			insert_date          timestamptz,
			insert_user          uuid,
			update_date          timestamptz,
			update_user          uuid,
			template_name        text,
			CONSTRAINT webtexting_messages_templates_pkey PRIMARY KEY (email_template_uuid)
		)");

	//webtexting_threads archive & soft-delete watermark columns (#59, #92, #106) and unread indexes (#49). idempotent.
		$database->execute("ALTER TABLE webtexting_threads ADD COLUMN IF NOT EXISTS archived_at timestamptz");
		$database->execute("ALTER TABLE webtexting_threads ADD COLUMN IF NOT EXISTS deleted_at timestamptz");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_threads_domain_local_last_msg ON webtexting_threads (domain_uuid, local_number, last_message DESC)");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_messages_domain_ext_stamp ON webtexting_messages (domain_uuid, extension_uuid, start_stamp DESC)");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_last_seen_domain_ext_thread ON webtexting_threads_last_seen (domain_uuid, extension_uuid, thread_uuid)");

	//webtexting_scheduled_messages — scheduled outbound SMS queue (#57). idempotent.
		$database->execute("CREATE TABLE IF NOT EXISTS webtexting_scheduled_messages (
			scheduled_message_uuid uuid NOT NULL DEFAULT uuid_generate_v4(),
			domain_uuid            uuid NOT NULL,
			extension_uuid         uuid NOT NULL,
			local_number           text NOT NULL,
			remote_number          text NOT NULL,
			group_uuid             uuid,
			message                text NOT NULL,
			scheduled_at           timestamptz NOT NULL,
			status                 text NOT NULL DEFAULT 'pending'
			                       CHECK (status IN ('pending', 'processing', 'sent', 'failed', 'cancelled')),
			error_message          text,
			sent_message_uuid      uuid,
			created_by             uuid,
			created_at             timestamptz NOT NULL DEFAULT NOW(),
			updated_at             timestamptz NOT NULL DEFAULT NOW(),
			sent_at                timestamptz,
			CONSTRAINT webtexting_scheduled_messages_pkey PRIMARY KEY (scheduled_message_uuid)
		)");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_scheduled_due ON webtexting_scheduled_messages (scheduled_at) WHERE status = 'pending'");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_scheduled_ext_convo ON webtexting_scheduled_messages (domain_uuid, extension_uuid, remote_number, scheduled_at)");

	//webtexting_auto_responses + webtexting_missed_call_log — missed-call SMS auto-responder (#35). idempotent.
		$database->execute("CREATE TABLE IF NOT EXISTS webtexting_auto_responses (
			auto_response_uuid uuid NOT NULL DEFAULT uuid_generate_v4(),
			domain_uuid        uuid NOT NULL,
			extension_uuid     uuid NOT NULL,
			local_number       text NOT NULL,
			destination_uuid   uuid,
			template_uuid      uuid,
			template_name      text,
			custom_message     text,
			enabled            boolean NOT NULL DEFAULT true,
			cooldown_minutes   integer NOT NULL DEFAULT 60
			                   CHECK (cooldown_minutes BETWEEN 5 AND 1440),
			updated_by         uuid,
			created_at         timestamptz NOT NULL DEFAULT NOW(),
			updated_at         timestamptz NOT NULL DEFAULT NOW(),
			CONSTRAINT webtexting_auto_responses_pkey PRIMARY KEY (auto_response_uuid),
			CONSTRAINT webtexting_auto_responses_domain_ext_num_key UNIQUE (domain_uuid, extension_uuid, local_number)
		)");
		$database->execute("CREATE TABLE IF NOT EXISTS webtexting_missed_call_log (
			xml_cdr_uuid       uuid NOT NULL,
			domain_uuid        uuid NOT NULL,
			extension_uuid     uuid NOT NULL,
			local_number       text NOT NULL,
			caller_number      text NOT NULL,
			sent_message_uuid  uuid,
			status             text NOT NULL
			                   CHECK (status IN ('processing', 'sent', 'failed', 'skipped')),
			error_message      text,
			created_at         timestamptz NOT NULL DEFAULT NOW(),
			updated_at         timestamptz NOT NULL DEFAULT NOW(),
			CONSTRAINT webtexting_missed_call_log_pkey PRIMARY KEY (xml_cdr_uuid)
		)");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_auto_responses_enabled ON webtexting_auto_responses (domain_uuid, local_number) WHERE enabled = true");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_missed_call_cooldown ON webtexting_missed_call_log (domain_uuid, local_number, caller_number, created_at DESC) WHERE status IN ('sent', 'processing', 'failed')");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_missed_call_rate_limit ON webtexting_missed_call_log (domain_uuid, local_number, created_at DESC) WHERE status IN ('sent', 'processing', 'failed')");

	//webtexting_unanswered_alert_settings + webtexting_unanswered_alert_log — unanswered incoming SMS email alerts (#54). idempotent.
		$database->execute("CREATE TABLE IF NOT EXISTS webtexting_unanswered_alert_settings (
			alert_setting_uuid uuid NOT NULL DEFAULT uuid_generate_v4(),
			domain_uuid        uuid NOT NULL,
			extension_uuid     uuid NOT NULL,
			local_number       text NOT NULL,
			email_address      text NOT NULL DEFAULT '',
			delay_minutes      integer NOT NULL DEFAULT 15
			                   CHECK (delay_minutes BETWEEN 5 AND 720),
			cooldown_minutes   integer NOT NULL DEFAULT 60
			                   CHECK (cooldown_minutes BETWEEN 15 AND 1440),
			enabled            boolean NOT NULL DEFAULT false,
			enabled_at         timestamptz,
			updated_by         uuid,
			created_at         timestamptz NOT NULL DEFAULT NOW(),
			updated_at         timestamptz NOT NULL DEFAULT NOW(),
			CONSTRAINT webtexting_unanswered_alert_settings_pkey PRIMARY KEY (alert_setting_uuid),
			CONSTRAINT webtexting_unanswered_alert_settings_domain_ext_num_key UNIQUE (domain_uuid, extension_uuid, local_number)
		)");
		$database->execute("ALTER TABLE webtexting_unanswered_alert_settings ADD COLUMN IF NOT EXISTS enabled_at timestamptz");
		$database->execute("CREATE TABLE IF NOT EXISTS webtexting_unanswered_alert_log (
			message_uuid       uuid NOT NULL,
			domain_uuid        uuid NOT NULL,
			extension_uuid     uuid NOT NULL,
			local_number       text NOT NULL,
			remote_number      text NOT NULL,
			recipient_email    text NOT NULL,
			status             text NOT NULL
			                   CHECK (status IN ('processing', 'sent', 'failed', 'skipped')),
			error_message      text,
			created_at         timestamptz NOT NULL DEFAULT NOW(),
			updated_at         timestamptz NOT NULL DEFAULT NOW(),
			CONSTRAINT webtexting_unanswered_alert_log_pkey PRIMARY KEY (message_uuid)
		)");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_unanswered_settings_enabled ON webtexting_unanswered_alert_settings (domain_uuid, extension_uuid, local_number) WHERE enabled = true");
		$database->execute("CREATE INDEX IF NOT EXISTS idx_webtexting_unanswered_log_cooldown ON webtexting_unanswered_alert_log (domain_uuid, extension_uuid, local_number, remote_number, created_at DESC) WHERE status IN ('sent', 'processing')");

		unset($webtexting_execute, $default_applied, $unique_applied);
}
