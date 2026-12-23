<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Bulk\BulkTransaction;
use PDO;

/**
 * Dodací adresy odběratele (client_delivery_addresses): CRUD, archivace a snapshot pro doklad.
 *
 * Adresa se nikdy nemaže, jen archivuje, protože ji mohou odkazovat staré doklady.
 * Nejvýš jedna aktivní adresa klienta je výchozí; hlídá to aplikace v transakci se zámkem
 * řádku klienta. Supplier scope: volající (Action) ověřuje vlastnictví klienta, repository
 * ho navíc vynucuje přes `supplier_id` v každém dotazu.
 *
 * Chyby vstupu jsou \DomainException s čitelnou hláškou (Action je promítne do 422).
 */
final class ClientDeliveryAddressRepository
{
    public const MAX_PER_CLIENT = 50;

    public const LABEL_MAX = 120;
    public const NOTE_MAX = 1000;

    public function __construct(private readonly Connection $db) {}

    /** @return list<array<string,mixed>> */
    public function listForClient(int $clientId, int $supplierId, bool $includeArchived = false): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM client_delivery_addresses
              WHERE client_id = ? AND supplier_id = ?'
            . ($includeArchived ? '' : ' AND archived_at IS NULL')
            . ' ORDER BY (archived_at IS NOT NULL), is_default DESC, sort_order, id'
        );
        $stmt->execute([$clientId, $supplierId]);
        return array_map(self::cast(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return array<string,mixed>|null */
    public function find(int $id, int $clientId, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM client_delivery_addresses WHERE id = ? AND client_id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $clientId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::cast($row);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     * @throws \DomainException
     */
    public function create(int $clientId, int $supplierId, array $data): array
    {
        $pdo = $this->db->pdo();
        $id = BulkTransaction::run($pdo, function () use ($pdo, $clientId, $supplierId, $data): int {
            $clientCountry = $this->lockClient($clientId, $supplierId);
            $input = $this->normalize($data, $clientCountry, null);

            $maxSort = $this->assertBelowLimit($clientId);

            $pdo->prepare(
                'INSERT INTO client_delivery_addresses
                    (supplier_id, client_id, label, recipient_name, street, city, zip, country_iso2,
                     contact_name, phone, email, note, is_default, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $supplierId, $clientId, $input['label'], $input['recipient_name'], $input['street'],
                $input['city'], $input['zip'], $input['country_iso2'], $input['contact_name'],
                $input['phone'], $input['email'], $input['note'],
                $input['is_default'] ? 1 : 0,
                $input['sort_order'] ?? ($maxSort + 10),
            ]);
            $newId = (int) $pdo->lastInsertId();
            if ($input['is_default']) {
                $this->clearOtherDefaults($clientId, $newId);
            }
            return $newId;
        });

        return $this->find($id, $clientId, $supplierId)
            ?? throw new \RuntimeException('Dodací adresu se nepodařilo načíst.');
    }

    /**
     * Částečná aktualizace: chybějící klíč = beze změny. Archivovaná adresa se upravit nedá.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>|null null = adresa nenalezena
     * @throws \DomainException
     */
    public function update(int $id, int $clientId, int $supplierId, array $data): ?array
    {
        $pdo = $this->db->pdo();
        $found = BulkTransaction::run($pdo, function () use ($pdo, $id, $clientId, $supplierId, $data): bool {
            $clientCountry = $this->lockClient($clientId, $supplierId);
            $current = $this->find($id, $clientId, $supplierId);
            if ($current === null) {
                return false;
            }
            if ($current['archived_at'] !== null) {
                throw new \DomainException('Archivovanou dodací adresu nelze upravit, nejdřív ji obnovte.');
            }
            $input = $this->normalize($data + $current, $clientCountry, $current);

            $pdo->prepare(
                'UPDATE client_delivery_addresses
                    SET label = ?, recipient_name = ?, street = ?, city = ?, zip = ?, country_iso2 = ?,
                        contact_name = ?, phone = ?, email = ?, note = ?, is_default = ?, sort_order = ?
                  WHERE id = ? AND client_id = ? AND supplier_id = ?'
            )->execute([
                $input['label'], $input['recipient_name'], $input['street'], $input['city'], $input['zip'],
                $input['country_iso2'], $input['contact_name'], $input['phone'], $input['email'], $input['note'],
                $input['is_default'] ? 1 : 0, $input['sort_order'] ?? (int) $current['sort_order'],
                $id, $clientId, $supplierId,
            ]);
            if ($input['is_default']) {
                $this->clearOtherDefaults($clientId, $id);
            }
            return true;
        });

        return $found ? $this->find($id, $clientId, $supplierId) : null;
    }

    /** Archivuje adresu (a zruší jí výchozí příznak). False = adresa nenalezena. */
    public function archive(int $id, int $clientId, int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE client_delivery_addresses
                SET archived_at = COALESCE(archived_at, CURRENT_TIMESTAMP), is_default = 0
              WHERE id = ? AND client_id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $clientId, $supplierId]);
        return $this->find($id, $clientId, $supplierId) !== null;
    }

    /** Obnoví archivovanou adresu. False = adresa nenalezena. */
    public function unarchive(int $id, int $clientId, int $supplierId): bool
    {
        $pdo = $this->db->pdo();
        return BulkTransaction::run($pdo, function () use ($pdo, $id, $clientId, $supplierId): bool {
            $this->lockClient($clientId, $supplierId);
            $current = $this->find($id, $clientId, $supplierId);
            if ($current === null) {
                return false;
            }
            if ($current['archived_at'] !== null) {
                $this->assertBelowLimit($clientId);
                $pdo->prepare(
                    'UPDATE client_delivery_addresses SET archived_at = NULL
                      WHERE id = ? AND client_id = ? AND supplier_id = ?'
                )->execute([$id, $clientId, $supplierId]);
            }
            return true;
        });
    }

    /** Výchozí aktivní adresa klienta (pro předvýběr na novém dokladu). */
    public function defaultIdFor(int $clientId, int $supplierId): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM client_delivery_addresses
              WHERE client_id = ? AND supplier_id = ? AND is_default = 1 AND archived_at IS NULL
              LIMIT 1'
        );
        $stmt->execute([$clientId, $supplierId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Instanční vstup do {@see self::assertUsable()} pro akce.
     *
     * @throws \DomainException
     */
    public function usableId(mixed $value, int $clientId, int $supplierId, ?int $currentId = null): ?int
    {
        return self::assertUsable($this->db->pdo(), $value, $clientId, $supplierId, $currentId);
    }

    /**
     * Adresa použitelná na dokladu daného odběratele a firmy, jinak výjimka.
     *
     * Prázdná hodnota (null, '', 0) = bez adresy. Archivovaná adresa se nově vybrat nedá;
     * `$currentId` (už uložená volba dokladu) projde i archivovaná, ať jde koncept uložit dál.
     * Tutéž kontrolu používají akce (422) i InvoiceRepository (pojistka pro ostatní cesty zápisu).
     *
     * @throws \DomainException
     */
    public static function assertUsable(PDO $pdo, mixed $value, int $clientId, int $supplierId, ?int $currentId = null): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0' || $value === false) {
            return null;
        }
        $id = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($id === false) {
            throw new \DomainException('Neplatná dodací adresa.');
        }
        $stmt = $pdo->prepare(
            'SELECT archived_at FROM client_delivery_addresses WHERE id = ? AND client_id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $clientId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \DomainException('Dodací adresa nepatří odběrateli dokladu.');
        }
        if ($row['archived_at'] !== null && $id !== $currentId) {
            throw new \DomainException('Dodací adresa je archivovaná.');
        }
        return $id;
    }

    /**
     * Snapshot adresy pro doklad (bez interní poznámky), nebo null, když adresa neexistuje.
     * Klíč `id` slouží ke kontrole, že snapshot patří k aktuální volbě dokladu.
     *
     * @return array<string,mixed>|null
     */
    public function snapshotFor(int $addressId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT a.*, co.name_cs AS country_name_cs, co.name_en AS country_name_en
               FROM client_delivery_addresses a
          LEFT JOIN countries co ON co.iso2 = a.country_iso2
              WHERE a.id = ?'
        );
        $stmt->execute([$addressId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::snapshot($row);
    }

    /**
     * @param array<string,mixed> $row řádek client_delivery_addresses (volitelně s country_name_cs/en)
     * @return array<string,mixed>
     */
    public static function snapshot(array $row): array
    {
        return [
            'id'              => (int) $row['id'],
            'label'           => (string) $row['label'],
            'recipient_name'  => self::nullable($row['recipient_name'] ?? null),
            'street'          => self::nullable($row['street'] ?? null),
            'city'            => self::nullable($row['city'] ?? null),
            'zip'             => self::nullable($row['zip'] ?? null),
            'country_iso2'    => (string) $row['country_iso2'],
            'country_name_cs' => $row['country_name_cs'] ?? null,
            'country_name_en' => $row['country_name_en'] ?? null,
            'contact_name'    => self::nullable($row['contact_name'] ?? null),
            'phone'           => self::nullable($row['phone'] ?? null),
            'email'           => self::nullable($row['email'] ?? null),
        ];
    }

    /** Země klienta (iso2) a zámek jeho řádku; výjimka, když klient firmě nepatří. */
    private function lockClient(int $clientId, int $supplierId): string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT co.iso2 FROM clients c JOIN countries co ON co.id = c.country_id
              WHERE c.id = ? AND c.supplier_id = ? FOR UPDATE'
        );
        $stmt->execute([$clientId, $supplierId]);
        $iso = $stmt->fetchColumn();
        if ($iso === false) {
            throw new \DomainException('Klient nenalezen.');
        }
        return strtoupper((string) $iso);
    }

    /**
     * Ověří limit aktivních adres a vrátí nejvyšší pořadí mezi nimi.
     *
     * @throws \DomainException
     */
    private function assertBelowLimit(int $clientId): int
    {
        $count = $this->db->pdo()->prepare('SELECT COUNT(*), COALESCE(MAX(sort_order), 0) FROM client_delivery_addresses WHERE client_id = ? AND archived_at IS NULL');
        $count->execute([$clientId]);
        [$active, $maxSort] = array_map('intval', $count->fetch(PDO::FETCH_NUM));
        if ($active >= self::MAX_PER_CLIENT) {
            throw new \DomainException('Maximálně ' . self::MAX_PER_CLIENT . ' aktivních dodacích adres na odběratele.');
        }
        return $maxSort;
    }

    private function clearOtherDefaults(int $clientId, int $keepId): void
    {
        $this->db->pdo()->prepare(
            'UPDATE client_delivery_addresses SET is_default = 0 WHERE client_id = ? AND id <> ? AND is_default = 1'
        )->execute([$clientId, $keepId]);
    }

    /**
     * Validace a normalizace vstupu.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed>|null $current uložená adresa (u aktualizace)
     * @return array{label:string, recipient_name:?string, street:?string, city:?string, zip:?string,
     *               country_iso2:string, contact_name:?string, phone:?string, email:?string,
     *               note:?string, is_default:bool, sort_order:?int}
     */
    private function normalize(array $data, string $clientCountry, ?array $current): array
    {
        $label = self::text($data['label'] ?? '', 'Označení', self::LABEL_MAX);
        if ($label === null) {
            throw new \DomainException('Označení dodací adresy je povinné.');
        }
        $street = self::text($data['street'] ?? null, 'Ulice', 190);
        $city = self::text($data['city'] ?? null, 'Město', 120);
        if ($street === null && $city === null) {
            throw new \DomainException('Vyplňte alespoň ulici nebo město dodací adresy.');
        }
        $email = self::text($data['email'] ?? null, 'E-mail', 190);
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException("Neplatný e-mail dodací adresy: {$email}");
        }

        $country = strtoupper(trim((string) ($data['country_iso2'] ?? '')));
        if ($country === '') {
            $country = $clientCountry;
        }
        $exists = $this->db->pdo()->prepare('SELECT 1 FROM countries WHERE iso2 = ?');
        $exists->execute([$country]);
        if ($exists->fetchColumn() === false) {
            throw new \DomainException("Neznámá země dodací adresy: {$country}");
        }

        $sort = null;
        if (isset($data['sort_order']) && $data['sort_order'] !== '' && $current !== null) {
            $sort = filter_var($data['sort_order'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
            if ($sort === false) {
                throw new \DomainException('Neplatné pořadí dodací adresy.');
            }
        }

        return [
            'label'          => $label,
            'recipient_name' => self::text($data['recipient_name'] ?? null, 'Příjemce', 190),
            'street'         => $street,
            'city'           => $city,
            'zip'            => self::text($data['zip'] ?? null, 'PSČ', 10),
            'country_iso2'   => $country,
            'contact_name'   => self::text($data['contact_name'] ?? null, 'Kontaktní osoba', 120),
            'phone'          => self::text($data['phone'] ?? null, 'Telefon', 40),
            'email'          => $email,
            'note'           => self::text($data['note'] ?? null, 'Poznámka', self::NOTE_MAX),
            'is_default'     => filter_var($data['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'sort_order'     => $sort,
        ];
    }

    /** @throws \DomainException */
    private static function text(mixed $value, string $label, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \DomainException("{$label} dodací adresy musí být text.");
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \DomainException("{$label} dodací adresy musí být text v UTF-8.");
        }
        if (mb_strlen($text) > $max) {
            throw new \DomainException("{$label} dodací adresy může mít nejvýše {$max} znaků.");
        }
        return $text;
    }

    private static function nullable(mixed $value): ?string
    {
        return $value !== null && $value !== '' ? (string) $value : null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function cast(array $row): array
    {
        return [
            'id'             => (int) $row['id'],
            'client_id'      => (int) $row['client_id'],
            'label'          => (string) $row['label'],
            'recipient_name' => self::nullable($row['recipient_name']),
            'street'         => self::nullable($row['street']),
            'city'           => self::nullable($row['city']),
            'zip'            => self::nullable($row['zip']),
            'country_iso2'   => (string) $row['country_iso2'],
            'contact_name'   => self::nullable($row['contact_name']),
            'phone'          => self::nullable($row['phone']),
            'email'          => self::nullable($row['email']),
            'note'           => self::nullable($row['note']),
            'is_default'     => (bool) $row['is_default'],
            'sort_order'     => (int) $row['sort_order'],
            'archived_at'    => $row['archived_at'] !== null ? (string) $row['archived_at'] : null,
            'created_at'     => (string) $row['created_at'],
            'updated_at'     => (string) $row['updated_at'],
        ];
    }
}
