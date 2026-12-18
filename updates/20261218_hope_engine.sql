-- Apply only after backup, in staging first. Existing Adena rows are not modified.
CREATE TABLE IF NOT EXISTS hope_products (
 id INT AUTO_INCREMENT PRIMARY KEY, external_product_id BIGINT NOT NULL UNIQUE,
 product_scope VARCHAR(12) NOT NULL DEFAULT 'hope', external_source VARCHAR(20) NOT NULL DEFAULT 'hope',
 external_product_type VARCHAR(20) NOT NULL DEFAULT 'raw_material',
 name VARCHAR(180) NOT NULL, unit VARCHAR(40) NOT NULL, production_method ENUM('bom','non_bom','ready') NOT NULL DEFAULT 'bom',
 transfer_price DECIMAL(18,2) NULL, last_synced_at DATETIME NOT NULL,
 legacy_finished_id INT NULL UNIQUE, active TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hope_bom_items (
 product_id INT NOT NULL, raw_material_id INT NOT NULL, qty_per_unit DECIMAL(18,6) NOT NULL,
 PRIMARY KEY(product_id,raw_material_id), FOREIGN KEY(product_id) REFERENCES hope_products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hope_productions (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, transaction_no VARCHAR(60) NOT NULL UNIQUE,
 request_id CHAR(32) NOT NULL UNIQUE, product_id INT NOT NULL, method ENUM('bom','non_bom','ready') NOT NULL,
 qty DECIMAL(18,4) NOT NULL, waste DECIMAL(18,4) NOT NULL DEFAULT 0, additional_cost DECIMAL(18,2) NOT NULL,
 total_cost DECIMAL(18,2) NOT NULL, unit_cost DECIMAL(18,6) NOT NULL, created_by INT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, reversed_at DATETIME NULL,
 FOREIGN KEY(product_id) REFERENCES hope_products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hope_production_items (
 production_id BIGINT NOT NULL, raw_material_id INT NOT NULL, qty DECIMAL(18,4) NOT NULL, unit_cost DECIMAL(18,6) NOT NULL,
 PRIMARY KEY(production_id,raw_material_id), FOREIGN KEY(production_id) REFERENCES hope_productions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hope_stock_ledger (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, product_id INT NOT NULL, movement VARCHAR(30) NOT NULL,
 ref_id BIGINT NOT NULL, qty_delta DECIMAL(18,4) NOT NULL, value_delta DECIMAL(18,6) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_movement(product_id,movement,ref_id), KEY idx_product(product_id),
 FOREIGN KEY(product_id) REFERENCES hope_products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hope_shipments (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, shipment_no VARCHAR(60) NOT NULL UNIQUE, request_id CHAR(32) NOT NULL UNIQUE,
 product_id INT NOT NULL, external_product_id BIGINT NOT NULL, branch_id INT NOT NULL,
 qty DECIMAL(18,4) NOT NULL, unit VARCHAR(40) NOT NULL, unit_cost DECIMAL(18,6) NULL, transfer_price DECIMAL(18,2) NOT NULL,
 status ENUM('draft','pending_sync','sent','partial','received','sync_failed','cancelled') NOT NULL DEFAULT 'draft',
 notes VARCHAR(500) NULL, created_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 dispatched_at DATETIME NULL, last_attempt_at DATETIME NULL, FOREIGN KEY(product_id) REFERENCES hope_products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hope_receipts (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, shipment_id BIGINT NOT NULL, receipt_key VARCHAR(80) NOT NULL UNIQUE,
 qty DECIMAL(18,4) NOT NULL, amount DECIMAL(18,2) NOT NULL, received_at DATETIME NOT NULL,
 received_by VARCHAR(180) NOT NULL, FOREIGN KEY(shipment_id) REFERENCES hope_shipments(id),
 KEY idx_receipt_date(received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hope_sync_logs (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, status VARCHAR(20) NOT NULL, detail VARCHAR(500) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS hope_branches (
 id INT PRIMARY KEY, name VARCHAR(180) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
