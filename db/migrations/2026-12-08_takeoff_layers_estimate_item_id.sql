-- The Takeoff relational mirror writes this optional estimate item reference.
SET @takeoff_layer_estimate_item_ddl = IF(
    EXISTS (
        SELECT 1
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'takeoff_layers'
          AND COLUMN_NAME = 'estimate_item_id'
    ),
    'DO 0',
    'ALTER TABLE takeoff_layers ADD COLUMN estimate_item_id BIGINT UNSIGNED NULL'
);

PREPARE takeoff_layer_estimate_item_stmt FROM @takeoff_layer_estimate_item_ddl;
EXECUTE takeoff_layer_estimate_item_stmt;
DEALLOCATE PREPARE takeoff_layer_estimate_item_stmt;
