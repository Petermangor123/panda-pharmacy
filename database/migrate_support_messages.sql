-- Customer and guest messages. No sample messages are inserted.
CREATE TABLE IF NOT EXISTS support_threads (
    thread_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NULL,
    sender_name VARCHAR(150) NOT NULL,
    sender_email VARCHAR(190) NOT NULL,
    subject VARCHAR(160) NOT NULL,
    status ENUM('pending', 'in_progress', 'resolved') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (thread_id),
    KEY idx_support_threads_status (status, created_at),
    KEY idx_support_threads_email (sender_email, created_at),
    KEY idx_support_threads_user (user_id, created_at),
    CONSTRAINT fk_support_threads_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_posts (
    post_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    thread_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    author_name VARCHAR(150) NOT NULL,
    author_role ENUM('guest', 'customer', 'clinic', 'pharmacist', 'admin') NOT NULL,
    body VARCHAR(2000) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id),
    KEY idx_support_posts_thread (thread_id, created_at),
    CONSTRAINT fk_support_posts_thread FOREIGN KEY (thread_id) REFERENCES support_threads (thread_id),
    CONSTRAINT fk_support_posts_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
