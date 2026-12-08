-- Apply after 001_quote_management.sql. Back up first.
ALTER TABLE hp_quotes ADD COLUMN IF NOT EXISTS pdf_snapshot MEDIUMBLOB NULL;
ALTER TABLE hp_quotes ADD COLUMN IF NOT EXISTS delivery_status VARCHAR(16) NOT NULL DEFAULT 'pending';
INSERT IGNORE INTO hp_settings VALUES ('issuer_name',''),('issuer_address',''),('tax_note','Steuerbefreiung für Kleinunternehmer gemäß § 19 UStG.');
CREATE TABLE IF NOT EXISTS hp_quote_mail_attempts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, quote_id BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, status VARCHAR(16) NOT NULL DEFAULT 'pending', FOREIGN KEY(quote_id) REFERENCES hp_quotes(id) ON DELETE RESTRICT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
