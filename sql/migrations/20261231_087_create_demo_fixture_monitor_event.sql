CREATE TABLE app_demo_fixture_monitor_event (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user BIGINT UNSIGNED NOT NULL,status TINYINT UNSIGNED NOT NULL,
 created DATETIME NOT NULL,created_at BIGINT UNSIGNED NOT NULL,modified DATETIME NOT NULL,modified_at BIGINT UNSIGNED NOT NULL,`by` BIGINT UNSIGNED NOT NULL,
 monitor_id BIGINT UNSIGNED NOT NULL,
 sequence_no INT UNSIGNED NOT NULL,
 phase ENUM('START','RESULT','STOP') NOT NULL,
 event_ms BIGINT UNSIGNED NOT NULL,
 terminal TINYINT UNSIGNED NOT NULL,
 evidence_body MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_demo_monitor_event(monitor_id,sequence_no),
 CHECK(user>0 AND status=1 AND monitor_id>0 AND sequence_no>0 AND event_ms>0 AND terminal IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
