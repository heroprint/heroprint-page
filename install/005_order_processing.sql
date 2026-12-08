-- Management 1.3 foundation
CREATE TABLE IF NOT EXISTS hp_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL,
 amount_cents BIGINT NOT NULL,
 method VARCHAR(24) NOT NULL,
 reference VARCHAR(255) NOT NULL DEFAULT '',
 booked_on DATE NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(order_id) REFERENCES hp_orders(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hp_shipments (
 order_id BIGINT UNSIGNED PRIMARY KEY,
 carrier VARCHAR(32) NOT NULL,
 tracking_number VARCHAR(100) NOT NULL,
 shipped_at TIMESTAMP NULL,
 notification_status VARCHAR(16) NOT NULL DEFAULT 'pending',
 FOREIGN KEY(order_id) REFERENCES hp_orders(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hp_invoice_sequences (
 invoice_year SMALLINT UNSIGNED NOT NULL,
 is_test TINYINT(1) NOT NULL,
 last_number BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(invoice_year,is_test)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hp_invoices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL UNIQUE,
 invoice_number VARCHAR(48) NOT NULL UNIQUE,
 issued_on DATE NOT NULL,
 supply_on DATE NOT NULL,
 total_cents BIGINT UNSIGNED NOT NULL,
 snapshot JSON NOT NULL,
 pdf_snapshot MEDIUMBLOB NOT NULL,
 mail_status VARCHAR(16) NOT NULL DEFAULT 'pending',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(order_id) REFERENCES hp_orders(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO hp_settings VALUES ('invoice_tax_id',''),('bank_holder',''),('bank_iban',''),('bank_bic',''),('paypal_email','');

ALTER TABLE hp_payments ADD COLUMN IF NOT EXISTS booking_key CHAR(64) NULL UNIQUE;
ALTER TABLE hp_payments ADD COLUMN IF NOT EXISTS notification_status VARCHAR(16) NOT NULL DEFAULT 'pending';
INSERT IGNORE INTO hp_settings VALUES ('invoice_live_enabled','0');
