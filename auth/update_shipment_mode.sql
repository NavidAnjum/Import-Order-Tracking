-- Add shipment_mode and endorsed copy document fields to purchase_orders table
-- Run this SQL to update your existing database

-- Add shipment_mode field
ALTER TABLE `purchase_orders`
ADD COLUMN `shipment_mode` ENUM('by_sea', 'by_road', 'by_air', 'from_epz', 'from_local_warehouse') DEFAULT NULL AFTER `ship_on_board_date`;

-- Add truck receipt and airway bill fields
ALTER TABLE `purchase_orders`
ADD COLUMN `truck_receipt_number` VARCHAR(100) DEFAULT NULL AFTER `bl_number`,
ADD COLUMN `airway_bill_number` VARCHAR(100) DEFAULT NULL AFTER `truck_receipt_number`,
ADD COLUMN `fcr_details` TEXT DEFAULT NULL AFTER `airway_bill_number`;

-- Add endorsed copy document fields
ALTER TABLE `purchase_orders`
ADD COLUMN `endorsed_copy_receiving_date` DATE DEFAULT NULL AFTER `doc_shared_to_logistics_date`,
ADD COLUMN `endorsed_copy_sharing_date` DATE DEFAULT NULL AFTER `endorsed_copy_receiving_date`;

-- Update existing records to set default shipment_mode as 'by_sea' for records with BL numbers
UPDATE `purchase_orders`
SET `shipment_mode` = 'by_sea'
WHERE `bl_number` IS NOT NULL AND `bl_number` != '' AND `shipment_mode` IS NULL;
