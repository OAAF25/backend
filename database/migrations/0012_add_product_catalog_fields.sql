-- Brings the products table up to the real catalogue shape from
-- js/products-data.js: multiple selectable sizes, a review count
-- separate from the star rating, and the swatch colour's hex value.
ALTER TABLE products
  ADD COLUMN color_hex VARCHAR(10) NULL AFTER color_label,
  ADD COLUMN sizes JSON NULL AFTER size,
  ADD COLUMN reviews_count INT NOT NULL DEFAULT 0 AFTER rating;
