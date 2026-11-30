-- Add a persisted project accent from the app's fixed color palette.
ALTER TABLE projects
    ADD COLUMN color VARCHAR(16) NOT NULL DEFAULT 'blue'
    AFTER due_date;
