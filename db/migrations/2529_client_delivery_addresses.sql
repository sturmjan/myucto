-- Dodací adresy odběratele
--
-- Odběratel (clients) může mít víc dodacích adres, každou s vlastním kontaktem
-- (typicky stavby jedné firmy). Adresa se nikdy nemaže, jen archivuje (`archived_at`),
-- protože ji mohou odkazovat staré doklady. Na dokladu je `delivery_address_id`
-- (odkaz, při smazání adresy se nuluje) a `delivery_snapshot` (JSON jako `client_snapshot`:
-- údaje adresy v okamžiku vystavení, aby PDF a ISDOC starého dokladu zůstaly stabilní).
-- Šablona pravidelné fakturace nese `delivery_address_id` a přenáší ho do vygenerovaných dokladů.
--
-- Nejvýš jedna výchozí (`is_default`) adresa na odběratele hlídá aplikace v transakci.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS client_delivery_addresses (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  supplier_id    INT UNSIGNED NOT NULL,
  client_id      BIGINT UNSIGNED NOT NULL,
  label          VARCHAR(120) NOT NULL COMMENT 'Označení adresy (např. název stavby)',
  recipient_name VARCHAR(190) NULL COMMENT 'Příjemce; prázdné = název odběratele',
  street         VARCHAR(190) NULL,
  city           VARCHAR(120) NULL,
  zip            VARCHAR(10) NULL,
  country_iso2   CHAR(2) NOT NULL DEFAULT 'CZ',
  contact_name   VARCHAR(120) NULL,
  phone          VARCHAR(40) NULL,
  email          VARCHAR(190) NULL,
  note           VARCHAR(1000) NULL COMMENT 'Interní poznámka, na doklad se netiskne',
  is_default     TINYINT(1) NOT NULL DEFAULT 0,
  sort_order     INT UNSIGNED NOT NULL DEFAULT 0,
  archived_at    TIMESTAMP NULL DEFAULT NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_cda_client (client_id, archived_at, sort_order, id),
  KEY idx_cda_supplier_client (supplier_id, client_id),
  CONSTRAINT fk_cda_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT fk_cda_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE invoices
  ADD COLUMN IF NOT EXISTS delivery_address_id BIGINT UNSIGNED NULL AFTER client_id,
  ADD COLUMN IF NOT EXISTS delivery_snapshot JSON NULL AFTER client_snapshot,
  ADD KEY IF NOT EXISTS idx_invoices_delivery_address (delivery_address_id);

ALTER TABLE invoices
  ADD CONSTRAINT fk_invoices_delivery_address
    FOREIGN KEY IF NOT EXISTS (delivery_address_id) REFERENCES client_delivery_addresses(id) ON DELETE SET NULL;

ALTER TABLE recurring_invoice_templates
  ADD COLUMN IF NOT EXISTS delivery_address_id BIGINT UNSIGNED NULL AFTER client_id,
  ADD KEY IF NOT EXISTS idx_recurring_delivery_address (delivery_address_id);

ALTER TABLE recurring_invoice_templates
  ADD CONSTRAINT fk_recurring_delivery_address
    FOREIGN KEY IF NOT EXISTS (delivery_address_id) REFERENCES client_delivery_addresses(id) ON DELETE SET NULL;
