-- Additive v2 schema. Legacy tables remain available to the original app.
CREATE TABLE IF NOT EXISTS fbv2_teacher_grants (
  netid VARCHAR(255) NOT NULL PRIMARY KEY,
  approved_by_netid VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_settings (
  setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO fbv2_settings (setting_key, setting_value) VALUES
  ('ai_provider', 'openrouter'),
  ('ai_openai_monthly_cap_usd', '10');

CREATE TABLE IF NOT EXISTS fbv2_courses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner_netid VARCHAR(255) NOT NULL,
  title VARCHAR(191) NOT NULL,
  description TEXT DEFAULT NULL,
  join_code VARCHAR(12) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_courses_join_code (join_code),
  KEY fbv2_courses_owner (owner_netid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_course_memberships (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  course_id BIGINT UNSIGNED NOT NULL,
  netid VARCHAR(255) NOT NULL,
  role VARCHAR(20) NOT NULL,
  source VARCHAR(20) NOT NULL DEFAULT 'local',
  joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_membership_unique (course_id, netid),
  KEY fbv2_membership_user (netid),
  CONSTRAINT fbv2_membership_course_fk FOREIGN KEY (course_id) REFERENCES fbv2_courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_texts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner_netid VARCHAR(255) DEFAULT NULL,
  kind VARCHAR(20) NOT NULL,
  legacy_passage_id INT UNSIGNED DEFAULT NULL,
  is_deleted TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_text_legacy_unique (legacy_passage_id),
  KEY fbv2_text_owner (owner_netid, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_text_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  text_id BIGINT UNSIGNED NOT NULL,
  version_num INT UNSIGNED NOT NULL,
  title VARCHAR(255) NOT NULL,
  source VARCHAR(255) DEFAULT NULL,
  body MEDIUMTEXT NOT NULL,
  word_count INT UNSIGNED NOT NULL,
  quiz_json JSON NOT NULL,
  vocab_json JSON NOT NULL,
  chunks_json JSON DEFAULT NULL,
  created_by_netid VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_text_version_unique (text_id, version_num),
  KEY fbv2_text_version_created (created_at),
  CONSTRAINT fbv2_text_version_text_fk FOREIGN KEY (text_id) REFERENCES fbv2_texts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_text_shares (
  text_id BIGINT UNSIGNED NOT NULL,
  recipient_netid VARCHAR(255) NOT NULL,
  shared_by_netid VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (text_id, recipient_netid),
  KEY fbv2_text_share_recipient (recipient_netid),
  CONSTRAINT fbv2_text_share_text_fk FOREIGN KEY (text_id) REFERENCES fbv2_texts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_assignments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  course_id BIGINT UNSIGNED NOT NULL,
  created_by_netid VARCHAR(255) NOT NULL,
  title VARCHAR(255) NOT NULL,
  instructions TEXT DEFAULT NULL,
  due_at DATETIME DEFAULT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'published',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY fbv2_assignment_course (course_id, status),
  CONSTRAINT fbv2_assignment_course_fk FOREIGN KEY (course_id) REFERENCES fbv2_courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_assignment_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  assignment_id BIGINT UNSIGNED NOT NULL,
  text_version_id BIGINT UNSIGNED NOT NULL,
  position INT UNSIGNED NOT NULL,
  requirements_json JSON NOT NULL,
  wpm_target INT UNSIGNED DEFAULT NULL,
  UNIQUE KEY fbv2_assignment_position (assignment_id, position),
  KEY fbv2_assignment_item_text_version (text_version_id),
  CONSTRAINT fbv2_assignment_item_assignment_fk FOREIGN KEY (assignment_id) REFERENCES fbv2_assignments (id) ON DELETE CASCADE,
  CONSTRAINT fbv2_assignment_item_version_fk FOREIGN KEY (text_version_id) REFERENCES fbv2_text_versions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  assignment_id BIGINT UNSIGNED DEFAULT NULL,
  item_id BIGINT UNSIGNED DEFAULT NULL,
  text_version_id BIGINT UNSIGNED NOT NULL,
  netid VARCHAR(255) NOT NULL,
  activity VARCHAR(20) NOT NULL,
  duration_ms INT UNSIGNED DEFAULT NULL,
  wpm DECIMAL(8,2) DEFAULT NULL,
  target_wpm INT UNSIGNED DEFAULT NULL,
  score_pct DECIMAL(5,2) DEFAULT NULL,
  quiz_correct INT UNSIGNED DEFAULT NULL,
  quiz_total INT UNSIGNED DEFAULT NULL,
  answers_json JSON DEFAULT NULL,
  request_key VARCHAR(64) DEFAULT NULL,
  completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_attempt_request (netid, request_key),
  KEY fbv2_attempt_assignment_user (assignment_id, netid),
  KEY fbv2_attempt_item_user_activity (item_id, netid, activity),
  KEY fbv2_attempt_personal (netid, text_version_id, completed_at),
  CONSTRAINT fbv2_attempt_assignment_fk FOREIGN KEY (assignment_id) REFERENCES fbv2_assignments (id) ON DELETE SET NULL,
  CONSTRAINT fbv2_attempt_item_fk FOREIGN KEY (item_id) REFERENCES fbv2_assignment_items (id) ON DELETE SET NULL,
  CONSTRAINT fbv2_attempt_version_fk FOREIGN KEY (text_version_id) REFERENCES fbv2_text_versions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_chunk_cache (
  cache_key VARCHAR(191) NOT NULL PRIMARY KEY,
  text_version_id BIGINT UNSIGNED DEFAULT NULL,
  text_hash CHAR(64) NOT NULL,
  boundaries_json JSON NOT NULL,
  provider VARCHAR(32) NOT NULL,
  model VARCHAR(191) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY fbv2_chunk_cache_hash (text_hash),
  KEY fbv2_chunk_cache_version (text_version_id),
  CONSTRAINT fbv2_chunk_cache_version_fk FOREIGN KEY (text_version_id) REFERENCES fbv2_text_versions (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_ai_usage (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(32) NOT NULL,
  model VARCHAR(191) NOT NULL,
  reservation_usd DECIMAL(10,6) NOT NULL DEFAULT 0,
  actual_usd DECIMAL(10,6) DEFAULT NULL,
  status VARCHAR(16) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY fbv2_ai_usage_month (provider, created_at, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
