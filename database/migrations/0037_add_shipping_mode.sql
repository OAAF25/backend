ALTER TABLE orders ADD COLUMN shipping_mode VARCHAR(10) NOT NULL DEFAULT 'Surface' AFTER delivery_fee;
ALTER TABLE pending_razorpay_orders ADD COLUMN shipping_mode VARCHAR(10) NOT NULL DEFAULT 'Surface' AFTER delivery_fee;
