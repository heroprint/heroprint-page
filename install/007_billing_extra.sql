-- Payment requests and immutable full invoice cancellations
CREATE TABLE IF NOT EXISTS hp_payment_requests (
 order_id BIGINT UNSIGNED PRIMARY KEY,
 amount_cents BIGINT UNSIGNED NOT NULL,
 snapshot JSON NOT NULL,
 mail_status VARCHAR(16) NOT NULL DEFAULT 'pending',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(order_id) REFERENCES hp_orders(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hp_invoice_cancellations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 invoice_id BIGINT UNSIGNED NOT NULL UNIQUE,
 cancellation_number VARCHAR(48) NOT NULL UNIQUE,
 issued_on DATE NOT NULL,
 reason VARCHAR(255) NOT NULL,
 pdf_snapshot MEDIUMBLOB NOT NULL,
 mail_status VARCHAR(16) NOT NULL DEFAULT 'pending',
 FOREIGN KEY(invoice_id) REFERENCES hp_invoices(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
