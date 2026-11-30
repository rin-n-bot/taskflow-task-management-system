-- Run once on an existing Task Flow database to enable project completion.
ALTER TABLE projects
    ADD COLUMN status ENUM('active', 'completed') NOT NULL DEFAULT 'active'
    AFTER description;
