-- 4.7.0: PC komponenty ve skladu produktů + historie kontrol PČR.
-- Pojistky za běhu: ensureProductsCrmColumns() (catalog_kind), afxEnsurePcrChecksTable().
ALTER TABLE products ADD COLUMN IF NOT EXISTS catalog_kind VARCHAR(16) NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS product_pcr_checks (
    id INT NOT NULL AUTO_INCREMENT,
    product_id INT NOT NULL,
    imei VARCHAR(32) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT '',
    result_text VARCHAR(500) DEFAULT NULL,
    kind VARCHAR(16) NOT NULL DEFAULT 'manual',
    checked_by VARCHAR(64) DEFAULT NULL,
    checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_pcr_checks_product (product_id, checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
