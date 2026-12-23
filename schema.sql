-- Galla Petti: MySQL version of the server database (for WampServer demo)
-- Same design as our SQLite server: append-only ledger, txn_id UNIQUE, balances computed.

CREATE DATABASE IF NOT EXISTS galla_petti CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE galla_petti;

-- Customers (editable records)
CREATE TABLE IF NOT EXISTS customers (
  id           VARCHAR(64)  PRIMARY KEY,
  name         VARCHAR(100) NOT NULL,
  phone        VARCHAR(15),
  credit_limit INT          NOT NULL DEFAULT 5000,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Append-only ledger. txn_id is UNIQUE, so the same entry sent twice is stored once.
CREATE TABLE IF NOT EXISTS entries (
  server_seq   INT          AUTO_INCREMENT PRIMARY KEY,
  txn_id       VARCHAR(64)  NOT NULL UNIQUE,
  type         ENUM('opening_balance','credit_sale','payment') NOT NULL,
  customer_id  VARCHAR(64)  NOT NULL,
  amount       INT          NOT NULL CHECK (amount > 0),
  payment_mode VARCHAR(10),
  device_id    VARCHAR(64)  NOT NULL,
  created_at   DATETIME     NOT NULL,
  received_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_entries_customer FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB;

-- Audit trail: every action recorded
CREATE TABLE IF NOT EXISTS audit_log (
  id       INT AUTO_INCREMENT PRIMARY KEY,
  at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  action   VARCHAR(30)  NOT NULL,
  ref_id   VARCHAR(64),
  summary  VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

-- Balance is never stored: it is computed from the ledger.
CREATE OR REPLACE VIEW customer_balance AS
SELECT c.id, c.name, c.phone,
       COALESCE(SUM(CASE
         WHEN e.type IN ('opening_balance','credit_sale') THEN e.amount
         WHEN e.type = 'payment' THEN -e.amount
         ELSE 0 END), 0) AS due
FROM customers c
LEFT JOIN entries e ON e.customer_id = c.id
GROUP BY c.id, c.name, c.phone;

-- Sample data
INSERT IGNORE INTO customers (id, name, phone, credit_limit) VALUES
  ('c1', 'Ramesh Naik',    '9000011005', 8000),
  ('c2', 'Sunita Sharma',  '9000011008', 5000),
  ('c3', 'Imran Jamadar',  '9000011014', 6000);

INSERT IGNORE INTO entries (txn_id, type, customer_id, amount, payment_mode, device_id, created_at) VALUES
  ('t-001', 'opening_balance', 'c1', 800, NULL,   'phone-A', '2026-12-01 09:00:00'),
  ('t-002', 'credit_sale',     'c2', 354, NULL,   'phone-A', '2026-12-02 10:15:00'),
  ('t-003', 'credit_sale',     'c3', 1246, NULL,  'phone-B', '2026-12-03 11:30:00'),
  ('t-004', 'payment',         'c1', 200, 'cash', 'phone-B', '2026-12-04 17:45:00');

INSERT INTO audit_log (action, ref_id, summary) VALUES ('seed', NULL, 'Sample data loaded');
