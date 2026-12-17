-- Canvas LTI 1.3 state and grade delivery. This migration is additive so the
-- legacy reader may continue using its existing tables during the parallel term.
CREATE TABLE IF NOT EXISTS fbv2_lti_states (
  state_hash CHAR(64) NOT NULL PRIMARY KEY,
  nonce VARCHAR(100) NOT NULL,
  target_uri VARCHAR(2000) NOT NULL,
  expires_at DATETIME NOT NULL,
  consumed_at DATETIME DEFAULT NULL,
  KEY fbv2_lti_states_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_lti_users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  issuer VARCHAR(255) NOT NULL,
  deployment_id VARCHAR(255) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  netid VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_lti_user_subject (issuer, deployment_id, subject),
  UNIQUE KEY fbv2_lti_user_netid (issuer, deployment_id, netid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_lti_courses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  course_id BIGINT UNSIGNED NOT NULL,
  issuer VARCHAR(255) NOT NULL,
  deployment_id VARCHAR(255) NOT NULL,
  context_id VARCHAR(255) NOT NULL,
  title VARCHAR(255) NOT NULL,
  nrps_url VARCHAR(2000) DEFAULT NULL,
  last_roster_sync_at DATETIME DEFAULT NULL,
  last_roster_error TEXT DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_lti_course_context (issuer, deployment_id, context_id),
  UNIQUE KEY fbv2_lti_course_local (course_id),
  CONSTRAINT fbv2_lti_courses_course_fk FOREIGN KEY (course_id) REFERENCES fbv2_courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_lti_roster (
  course_id BIGINT UNSIGNED NOT NULL,
  subject VARCHAR(255) NOT NULL,
  role VARCHAR(20) NOT NULL,
  display_name VARCHAR(255) DEFAULT NULL,
  email VARCHAR(255) DEFAULT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (course_id, subject),
  CONSTRAINT fbv2_lti_roster_course_fk FOREIGN KEY (course_id) REFERENCES fbv2_courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_lti_assignments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  course_id BIGINT UNSIGNED NOT NULL,
  assignment_id BIGINT UNSIGNED NOT NULL,
  resource_link_id VARCHAR(255) NOT NULL,
  lineitem_url VARCHAR(2000) DEFAULT NULL,
  canvas_assignment_id VARCHAR(255) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_lti_assignment_resource (course_id, resource_link_id),
  KEY fbv2_lti_assignment_local (assignment_id),
  CONSTRAINT fbv2_lti_assignments_course_fk FOREIGN KEY (course_id) REFERENCES fbv2_courses(id) ON DELETE CASCADE,
  CONSTRAINT fbv2_lti_assignments_assignment_fk FOREIGN KEY (assignment_id) REFERENCES fbv2_assignments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fbv2_lti_grade_queue (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  assignment_link_id BIGINT UNSIGNED NOT NULL,
  subject VARCHAR(255) NOT NULL,
  netid VARCHAR(255) NOT NULL,
  grade_pct DECIMAL(5,2) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  last_http_status SMALLINT UNSIGNED DEFAULT NULL,
  last_error TEXT DEFAULT NULL,
  last_attempt_at DATETIME DEFAULT NULL,
  sent_at DATETIME DEFAULT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY fbv2_lti_grade_unique (assignment_link_id, subject),
  KEY fbv2_lti_grade_status (status, last_attempt_at),
  CONSTRAINT fbv2_lti_grade_assignment_fk FOREIGN KEY (assignment_link_id) REFERENCES fbv2_lti_assignments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
