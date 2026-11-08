ALTER TABLE orders
  ADD COLUMN delhivery_sale_order_id VARCHAR(80) NULL,
  ADD COLUMN delhivery_status VARCHAR(150) NULL,
  ADD COLUMN delhivery_synced_at DATETIME NULL;
