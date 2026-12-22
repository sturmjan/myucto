<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Dodací adresa vydaného dokladu (`invoices.delivery_address_id` + `delivery_snapshot`).
 *
 * Doklad nese odkaz na adresu odběratele a snapshot jejích údajů z okamžiku vystavení
 * (stejně jako `client_snapshot`). Koncept zobrazuje živou adresu, vystavený doklad snapshot,
 * takže pozdější úprava adresy staré doklady nezmění.
 */
final class InvoiceDeliveryAddress
{
    /** Instalace pozadu s migrací (sloupec chybí) doklad bez dodací adresy zpracuje jako dosud. */
    public static function supported(Connection $db): bool
    {
        return $db->hasColumn('invoices', 'delivery_address_id');
    }

    /**
     * Přenese dodací adresu na doklad vzniklý z jiného dokladu (kopie, konečná faktura z proformy,
     * dobropis, daňový doklad k platbě, doklad z šablony). Adresa se přenese jen tehdy, když
     * patří stejnému odběrateli a firmě jako nový doklad; `$activeOnly` navíc vynechá archivovanou
     * adresu (nový doklad ji vybírat nemá; u opravného dokladu se archivovaná přenáší dál).
     *
     * @param array<string,mixed> $source doklad (výstup InvoiceRepository::find) nebo šablona s `delivery_address_id`
     */
    public static function carry(Connection $db, int $targetId, array $source, bool $withSnapshot = false, bool $activeOnly = false): void
    {
        $addressId = $source['delivery_address_id'] ?? null;
        if ($addressId === null || (int) $addressId <= 0 || !self::supported($db)) {
            return;
        }
        $snapshot = null;
        $view = $source['delivery_address'] ?? null;
        // Snapshot se přenáší jen ze zdroje, který ho má (vystavený doklad); koncept má jen živou adresu.
        if ($withSnapshot && (string) ($source['status'] ?? 'draft') !== 'draft' && is_array($view) && (int) ($view['id'] ?? 0) === (int) $addressId) {
            $snapshot = json_encode($view, JSON_UNESCAPED_UNICODE);
        }
        $db->pdo()->prepare(
            'UPDATE invoices i
               JOIN client_delivery_addresses a
                 ON a.id = ? AND a.client_id = i.client_id AND a.supplier_id = i.supplier_id'
            . ($activeOnly ? ' AND a.archived_at IS NULL' : '')
            . ' SET i.delivery_address_id = a.id, i.delivery_snapshot = ?
              WHERE i.id = ?'
        )->execute([(int) $addressId, $snapshot, $targetId]);
    }
}
