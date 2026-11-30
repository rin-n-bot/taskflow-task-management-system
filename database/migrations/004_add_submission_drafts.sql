-- Run once on an existing Task Flow database to support private draft attachments.
ALTER TABLE submissions
    ADD COLUMN status ENUM('draft', 'submitted') NOT NULL DEFAULT 'submitted'
    AFTER note;
