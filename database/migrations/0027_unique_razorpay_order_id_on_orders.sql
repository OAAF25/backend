-- NULLs don't collide under a UNIQUE index (COD orders all have NULL here),
-- so this only blocks two real orders ever sharing one razorpay_order_id —
-- the final safety net against the webhook and the client callback both
-- creating an order for the same payment in a race.
ALTER TABLE orders ADD UNIQUE KEY uniq_razorpay_order_id (razorpay_order_id);
