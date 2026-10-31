-- Multiple preview images per product (quick-view modal gallery/thumbnails),
-- matching js/products-data.js's `gallery` array per product.
ALTER TABLE products
  ADD COLUMN gallery JSON NULL AFTER image_url;
