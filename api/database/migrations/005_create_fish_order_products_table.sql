CREATE TABLE IF NOT EXISTS fish_order_products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    orderId INT NOT NULL,
    fishId INT NOT NULL,

    FOREIGN KEY (orderId)
        REFERENCES fish_orders(orderId)
        ON DELETE CASCADE
        ON UPDATE CASCADE,

    FOREIGN KEY (fishId)
        REFERENCES fish(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE
);