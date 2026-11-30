-- Paiement en ligne 221 Pay (à exécuter une fois sur une base existante).
-- Fait aussi automatiquement par le site à la première commande payée en ligne (orders_pay221_ensure).
ALTER TABLE orders
  MODIFY payment_method ENUM('wave','orange','pay221','delivery') NOT NULL,
  ADD COLUMN pay221_link_id VARCHAR(64) NULL AFTER wave_transaction_id,
  ADD INDEX idx_orders_pay221_link (pay221_link_id);
