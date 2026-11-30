-- Run once on an existing Task Flow database to record successful Admin overrides.
CREATE TABLE admin_override_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    admin_id INT NULL,
    admin_name VARCHAR(100) NOT NULL,
    admin_email VARCHAR(150) NOT NULL,
    `action` ENUM('review_approve', 'review_return', 'project_complete', 'project_reopen') NOT NULL,
    target_type ENUM('task', 'project') NOT NULL,
    target_id INT UNSIGNED NOT NULL,
    project_id INT UNSIGNED NOT NULL,
    reason VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_admin_override_project (project_id, created_at),
    CONSTRAINT fk_admin_override_admin
        FOREIGN KEY (admin_id) REFERENCES users (id)
        ON DELETE SET NULL
) ENGINE = InnoDB;
