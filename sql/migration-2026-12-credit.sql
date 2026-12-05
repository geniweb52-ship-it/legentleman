-- Commandes à crédit (saisies dans l'admin) et leurs versements.
-- Fait aussi automatiquement par le site à l'ouverture des pages Commandes (orders_credit_ensure).
ALTER TABLE orders MODIFY payment_method ENUM('wave','orange','pay221','delivery','credit') NOT NULL;

CREATE TABLE IF NOT EXISTS order_payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  amount INT UNSIGNED NOT NULL,
  note VARCHAR(160) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_order_payments_order (order_id),
  FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;
