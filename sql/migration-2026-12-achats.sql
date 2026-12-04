CREATE TABLE IF NOT EXISTS purchases (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NULL,
  variant_id INT UNSIGNED NULL,
  product_name VARCHAR(160) NOT NULL,
  variant_label VARCHAR(110) NULL,
  quantity INT UNSIGNED NOT NULL,
  unit_cost INT UNSIGNED NOT NULL DEFAULT 0,
  supplier VARCHAR(160) NULL,
  purchase_date DATE NOT NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_purchases_date (purchase_date, id),
  FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL,
  FOREIGN KEY (variant_id) REFERENCES variants(id) ON DELETE SET NULL,
  FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
) ENGINE=InnoDB;

SET @purchases_expenses_column_exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'purchases'
    AND COLUMN_NAME = 'other_expenses'
);
SET @purchases_expenses_sql = IF(
  @purchases_expenses_column_exists = 0,
  'ALTER TABLE purchases ADD COLUMN other_expenses INT UNSIGNED NOT NULL DEFAULT 0 AFTER unit_cost',
  'SELECT 1'
);
PREPARE purchases_expenses_stmt FROM @purchases_expenses_sql;
EXECUTE purchases_expenses_stmt;
DEALLOCATE PREPARE purchases_expenses_stmt;
