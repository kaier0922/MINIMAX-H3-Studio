-- Sanitized current H3 Studio database schema.
-- Extracted from live table definitions only; no production rows, users, task history, prompts, paths, or credentials are included.
CREATE DATABASE IF NOT EXISTS `h3studio_demo` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `h3studio_demo`;
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE `admins` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(80) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admin_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `media_assets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `original_name` varchar(255) NOT NULL,
  `stored_name` varchar(80) NOT NULL,
  `extension` varchar(16) NOT NULL,
  `category` varchar(20) NOT NULL,
  `mime_type` varchar(120) NOT NULL,
  `size_bytes` bigint(20) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `created_by` bigint(20) unsigned NOT NULL,
  `scope` varchar(20) NOT NULL DEFAULT 'current',
  `batch_code` varchar(40) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `archived_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_media_asset_stored_scope` (`stored_name`,`scope`),
  KEY `ix_media_asset_scope_created` (`scope`,`created_at`),
  KEY `ix_media_asset_batch` (`batch_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `postprocess_job_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL,
  `stage` varchar(120) NOT NULL DEFAULT '',
  `message` varchar(500) NOT NULL DEFAULT '',
  `details_json` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ix_postprocess_event` (`job_id`,`created_at`),
  CONSTRAINT `fk_postprocess_event_job` FOREIGN KEY (`job_id`) REFERENCES `postprocess_jobs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `postprocess_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_code` varchar(48) NOT NULL,
  `external_request_id` varchar(128) NOT NULL,
  `title` varchar(160) NOT NULL,
  `operation` varchar(40) NOT NULL DEFAULT 'assemble',
  `status` varchar(20) NOT NULL DEFAULT 'queued',
  `stage` varchar(120) NOT NULL DEFAULT '',
  `input_tasks_json` longtext NOT NULL,
  `input_files_json` longtext NOT NULL,
  `output_filename` varchar(255) NOT NULL DEFAULT '',
  `output_subfolder` varchar(240) NOT NULL DEFAULT '',
  `metadata_json` longtext NOT NULL,
  `error_text` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_postprocess_code` (`job_code`),
  UNIQUE KEY `uq_postprocess_external` (`external_request_id`),
  KEY `ix_postprocess_status_created` (`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `production_shots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `production_id` bigint(20) unsigned NOT NULL,
  `position` int(11) NOT NULL,
  `prompt_text` text NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `task_id` bigint(20) unsigned DEFAULT NULL,
  `carry_image` varchar(240) DEFAULT NULL,
  `last_frame_path` varchar(500) DEFAULT NULL,
  `reject_note` varchar(500) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_production_shot` (`production_id`,`position`),
  KEY `ix_production_shot_task` (`task_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `productions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `production_code` varchar(48) NOT NULL,
  `title` varchar(120) NOT NULL,
  `template_id` bigint(20) unsigned NOT NULL,
  `template_name` varchar(120) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `final_path` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_production_code` (`production_code`),
  KEY `ix_production_status` (`status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `scene_run_shots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `position` tinyint(3) unsigned NOT NULL,
  `scene_image` varchar(255) NOT NULL,
  `action_text` varchar(300) NOT NULL,
  `duration_seconds` tinyint(3) unsigned NOT NULL DEFAULT 6,
  `still_task_id` bigint(20) unsigned DEFAULT NULL,
  `video_task_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `error_text` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_scene_shot_run` (`run_id`,`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `scene_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(80) NOT NULL DEFAULT '',
  `person_image` varchar(255) NOT NULL,
  `person_note` varchar(80) NOT NULL DEFAULT '',
  `duration_seconds` tinyint(3) unsigned NOT NULL DEFAULT 6,
  `status` varchar(20) NOT NULL DEFAULT 'queued',
  `final_path` varchar(500) DEFAULT NULL,
  `error_text` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `finished_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `task_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `task_id` bigint(20) unsigned NOT NULL,
  `event_type` varchar(32) NOT NULL,
  `message` varchar(1000) NOT NULL,
  `details_json` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ix_task_event_time` (`task_id`,`created_at`),
  CONSTRAINT `fk_task_event_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tasks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `task_code` varchar(48) NOT NULL,
  `source` varchar(24) NOT NULL DEFAULT 'studio',
  `task_type` varchar(16) NOT NULL DEFAULT 'video',
  `external_request_id` varchar(128) DEFAULT NULL,
  `external_product_id` bigint(20) unsigned DEFAULT NULL,
  `external_product_title` varchar(255) NOT NULL DEFAULT '',
  `template_id` bigint(20) unsigned DEFAULT NULL,
  `template_name` varchar(120) NOT NULL,
  `prompt_id` varchar(80) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'queued',
  `prompt_text` longtext NOT NULL,
  `settings_json` longtext NOT NULL,
  `source_workflow_json` longtext NOT NULL,
  `workflow_json` longtext NOT NULL,
  `result_json` longtext DEFAULT NULL,
  `error_text` text DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_task_code` (`task_code`),
  UNIQUE KEY `uq_task_external_request` (`source`,`external_request_id`),
  KEY `ix_task_status_created` (`status`,`created_at`),
  KEY `ix_task_prompt` (`prompt_id`),
  KEY `ix_task_type_source_created` (`task_type`,`source`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `voice_generations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `generation_code` varchar(48) NOT NULL,
  `voice_profile_id` bigint(20) unsigned DEFAULT NULL,
  `voice_name` varchar(120) NOT NULL,
  `text_content` text NOT NULL,
  `language` varchar(40) NOT NULL DEFAULT '普通话',
  `emotion` varchar(40) NOT NULL DEFAULT '自然',
  `speed` varchar(20) NOT NULL DEFAULT '标准',
  `status` varchar(20) NOT NULL DEFAULT 'queued',
  `audio_path` varchar(500) DEFAULT NULL,
  `error_text` text DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_voice_generation_code` (`generation_code`),
  KEY `ix_voice_generation_status_created` (`status`,`created_at`),
  KEY `ix_voice_generation_profile` (`voice_profile_id`),
  CONSTRAINT `fk_voice_generation_profile` FOREIGN KEY (`voice_profile_id`) REFERENCES `voice_profiles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `voice_profiles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `language` varchar(40) NOT NULL DEFAULT '普通话',
  `sample_path` varchar(500) NOT NULL,
  `notes` varchar(1000) NOT NULL DEFAULT '',
  `status` varchar(20) NOT NULL DEFAULT 'uploaded',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ix_voice_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `workflow_templates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'video',
  `description` varchar(500) NOT NULL DEFAULT '',
  `workflow_json` longtext NOT NULL,
  `defaults_json` text NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ix_template_enabled` (`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Optional runtime table used by bin/process-shot-dub.php.
CREATE TABLE IF NOT EXISTS task_dubs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  task_id BIGINT UNSIGNED NOT NULL,
  line_text TEXT NOT NULL,
  voice_profile_id BIGINT UNSIGNED NULL,
  mode VARCHAR(16) NOT NULL DEFAULT 'voiceover',
  status VARCHAR(24) NOT NULL DEFAULT 'queued',
  output_path VARCHAR(500) NULL,
  error_text TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY ix_task_dub_task (task_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS=1;
