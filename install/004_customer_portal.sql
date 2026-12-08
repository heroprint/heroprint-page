-- Management 1.2 foundation. Apply only after migrations 001-003.
CREATE TABLE IF NOT EXISTS hp_customer_tokens (
 quote_id BIGINT UNSIGNED PRIMARY KEY,
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 expires_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(quote_id) REFERENCES hp_quotes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hp_order_sequences (
 order_year SMALLINT UNSIGNED PRIMARY KEY,
 last_number BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hp_orders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_number VARCHAR(40) NOT NULL UNIQUE,
 quote_id BIGINT UNSIGNED NOT NULL UNIQUE,
 request_id VARCHAR(32) NOT NULL UNIQUE,
 total_cents BIGINT UNSIGNED NOT NULL,
 customer_email VARCHAR(254) NOT NULL,
 shipping_address JSON NOT NULL,
 billing_address JSON NOT NULL,
 customer_note TEXT NOT NULL,
 contract_snapshot JSON NOT NULL,
 accepted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 status VARCHAR(32) NOT NULL DEFAULT 'accepted',
 internal_mail VARCHAR(16) NOT NULL DEFAULT 'pending',
 customer_mail VARCHAR(16) NOT NULL DEFAULT 'pending',
 FOREIGN KEY(quote_id) REFERENCES hp_quotes(id) ON DELETE RESTRICT,
 FOREIGN KEY(request_id) REFERENCES requests(request_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hp_quote_decisions (
 quote_id BIGINT UNSIGNED PRIMARY KEY,
 decision VARCHAR(16) NOT NULL,
 decided_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(quote_id) REFERENCES hp_quotes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO hp_settings VALUES ('portal_enabled','0');

ALTER TABLE hp_customer_tokens ADD COLUMN IF NOT EXISTS contract_snapshot JSON NULL;
CREATE TABLE IF NOT EXISTS hp_portal_terms (quote_id BIGINT UNSIGNED PRIMARY KEY, delivery TEXT NOT NULL, payment TEXT NOT NULL, withdrawal TEXT NOT NULL, FOREIGN KEY(quote_id) REFERENCES hp_quotes(id) ON DELETE RESTRICT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO hp_settings VALUES ('portal_privacy_url',''),('portal_legal_url','');

INSERT IGNORE INTO hp_settings VALUES ('portal_test_email',''),('portal_live','0');

ALTER TABLE hp_orders ADD COLUMN IF NOT EXISTS is_test TINYINT(1) NOT NULL DEFAULT 0;
