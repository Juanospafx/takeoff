-- Template layers belong to a project before a drawing is assigned.
-- Match the unified schema. Existing drawing IDs are preserved.
-- Reverting to NOT NULL requires assigning drawings to any new unassigned layers.
SET SESSION lock_wait_timeout = 5;

ALTER TABLE takeoff_layers
    MODIFY COLUMN drawing_id BIGINT UNSIGNED NULL DEFAULT NULL,
    ALGORITHM=INPLACE,
    LOCK=NONE;
