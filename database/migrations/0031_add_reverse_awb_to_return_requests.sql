ALTER TABLE return_requests
  ADD COLUMN reverse_awb VARCHAR(50) NULL,
  ADD COLUMN reverse_pickup_error TEXT NULL;
