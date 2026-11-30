-- Retrait en boutique (à exécuter une fois sur une base existante).
-- Fait aussi automatiquement par le site à la première commande (orders_fulfillment_ensure).
ALTER TABLE orders
  ADD COLUMN fulfillment ENUM('livraison','retrait') NOT NULL DEFAULT 'livraison' AFTER delivery_zone_id;
