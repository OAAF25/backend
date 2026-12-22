ALTER TABLE products
  ADD COLUMN gst_rate DECIMAL(5,2) NOT NULL DEFAULT 18.00 AFTER price,
  ADD COLUMN hsn_code VARCHAR(20) NULL AFTER gst_rate;

ALTER TABLE order_items
  ADD COLUMN gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER unit_price,
  ADD COLUMN hsn_code VARCHAR(20) NULL AFTER gst_rate,
  ADD COLUMN taxable_value DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER line_total,
  ADD COLUMN cgst_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER taxable_value,
  ADD COLUMN sgst_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER cgst_amount,
  ADD COLUMN igst_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER sgst_amount;

ALTER TABLE orders
  ADD COLUMN taxable_value DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER discount_amount,
  ADD COLUMN cgst_total DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER taxable_value,
  ADD COLUMN sgst_total DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER cgst_total,
  ADD COLUMN igst_total DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER sgst_total,
  ADD COLUMN gst_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER igst_total,
  ADD COLUMN seller_gstin VARCHAR(20) NULL AFTER gst_amount;

UPDATE orders SET taxable_value = items_subtotal - discount_amount WHERE taxable_value = 0;
