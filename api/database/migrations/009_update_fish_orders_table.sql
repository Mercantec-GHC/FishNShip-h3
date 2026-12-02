ALTER TABLE fish_orders
ADD COLUMN status ENUM('pending', 'processing', 'completed', 'cancelled')
DEFAULT 'pending';