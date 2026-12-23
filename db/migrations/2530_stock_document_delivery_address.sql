-- Dodací adresa na výdejce.
--
-- Výdejka k vydané faktuře adresu nekopíruje, čte ji z faktury. Tyhle sloupce nese jen ruční výdejka:
-- `delivery_address_id` je volba odběratelovy adresy (2529) a `delivery_snapshot` její údaje
-- v okamžiku zaúčtování, aby tisk starého dokladu zůstal stabilní.

SET NAMES utf8mb4;

ALTER TABLE stock_documents
  ADD COLUMN IF NOT EXISTS delivery_address_id BIGINT UNSIGNED NULL AFTER partner_name,
  ADD COLUMN IF NOT EXISTS delivery_snapshot JSON NULL AFTER delivery_address_id,
  ADD KEY IF NOT EXISTS idx_stock_documents_delivery_address (delivery_address_id);

ALTER TABLE stock_documents
  ADD CONSTRAINT fk_stock_documents_delivery_address
    FOREIGN KEY IF NOT EXISTS (delivery_address_id) REFERENCES client_delivery_addresses(id) ON DELETE SET NULL;
