CREATE TABLE IF NOT EXISTS fish_orders (
    orderId INT AUTO_INCREMENT PRIMARY KEY,
    userId INT NOT NULL,

    FOREIGN KEY (userId)
        REFERENCES fish_users(userId)
        ON DELETE CASCADE
        ON UPDATE CASCADE
);