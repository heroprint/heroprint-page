CREATE TABLE IF NOT EXISTS hp_client_accounts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, display_name VARCHAR(480) NOT NULL, email VARCHAR(254) NOT NULL DEFAULT '', phone VARCHAR(80) NOT NULL DEFAULT '', address JSON NULL, legacy_key CHAR(64) NULL UNIQUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_client_email(email)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE requests ADD COLUMN IF NOT EXISTS client_id BIGINT UNSIGNED NULL;
ALTER TABLE requests ADD COLUMN IF NOT EXISTS entry_kind VARCHAR(24) NOT NULL DEFAULT 'request';
ALTER TABLE requests ADD COLUMN IF NOT EXISTS project_title VARCHAR(180) NOT NULL DEFAULT '';
ALTER TABLE hp_workflow ADD COLUMN IF NOT EXISTS intake_done TINYINT(1) NOT NULL DEFAULT 0;
INSERT IGNORE INTO hp_client_accounts(display_name,email,phone,legacy_key) SELECT MAX(name),LOWER(TRIM(email)),MAX(phone),SHA2(CONCAT('email:',LOWER(TRIM(email))),256) FROM requests WHERE TRIM(email)<>'' GROUP BY LOWER(TRIM(email));
INSERT IGNORE INTO hp_client_accounts(display_name,email,phone,legacy_key) SELECT name,'',phone,SHA2(CONCAT('request:',request_id),256) FROM requests WHERE TRIM(email)='';
UPDATE requests r JOIN hp_client_accounts c ON c.legacy_key=SHA2(IF(TRIM(r.email)='',CONCAT('request:',r.request_id),CONCAT('email:',LOWER(TRIM(r.email)))),256) SET r.client_id=c.id WHERE r.client_id IS NULL;
CREATE INDEX IF NOT EXISTS idx_request_client ON requests(client_id);
