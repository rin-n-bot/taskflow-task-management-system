-- Run once on an existing Task Flow database to support optional project due dates.
ALTER TABLE projects
    ADD COLUMN due_date DATE NULL
    AFTER description;
