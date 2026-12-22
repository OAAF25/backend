ALTER TABLE pending_razorpay_orders
  ADD COLUMN taxable_value DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER discount_amount,
  ADD COLUMN cgst_total DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER taxable_value,
  ADD COLUMN sgst_total DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER cgst_total,
  ADD COLUMN igst_total DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER sgst_total,
  ADD COLUMN gst_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER igst_total;
