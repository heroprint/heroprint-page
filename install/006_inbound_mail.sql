-- Optional incoming mail module
CREATE TABLE IF NOT EXISTS hp_inbound_mail (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 uid_validity BIGINT UNSIGNED NOT NULL,
 mailbox_uid BIGINT UNSIGNED NOT NULL,
 sender VARCHAR(254) NOT NULL,
 subject VARCHAR(512) NOT NULL,
 body MEDIUMTEXT NOT NULL,
 request_id VARCHAR(32) NULL,
 imported_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY mailbox_message(uid_validity,mailbox_uid),
 FOREIGN KEY(request_id) REFERENCES requests(request_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
