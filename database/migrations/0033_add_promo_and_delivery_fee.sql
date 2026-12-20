ALTER TABLE orders
  ADD COLUMN items_subtotal DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER total_amount,
  ADD COLUMN delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER items_subtotal,
  ADD COLUMN discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER delivery_fee,
  ADD COLUMN promo_first100 TINYINT(1) NOT NULL DEFAULT 0 AFTER discount_amount;

UPDATE orders SET items_subtotal = total_amount WHERE items_subtotal = 0;

ALTER TABLE pending_razorpay_orders
  ADD COLUMN items_subtotal DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER amount,
  ADD COLUMN delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER items_subtotal,
  ADD COLUMN discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER delivery_fee,
  ADD COLUMN promo_first100 TINYINT(1) NOT NULL DEFAULT 0 AFTER discount_amount;

CREATE TABLE IF NOT EXISTS promo_counters (
  promo_key VARCHAR(50) NOT NULL PRIMARY KEY,
  claimed_count INT NOT NULL DEFAULT 0,
  limit_count INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO promo_counters (promo_key, claimed_count, limit_count)
  VALUES ('first100', 0, 100)
  ON DUPLICATE KEY UPDATE promo_key = promo_key;
