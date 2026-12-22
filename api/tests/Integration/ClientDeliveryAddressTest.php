<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration;

use MyInvoice\Action\Client\ClientDeliveryAddressAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientDeliveryAddressRepository;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Dodací adresy odběratele: CRUD, archivace místo mazání, jediná výchozí adresa, validace vstupu,
 * vlastnictví (odběratel i firma) a HTTP vrstva (/api/clients/{id}/delivery-addresses).
 *
 * Data jsou syntetická, odběratelé se v tearDown mažou (adresy zaniknou kaskádou).
 */
#[Group('integration')]
final class ClientDeliveryAddressTest extends TestCase
{
    private Connection $db;
    private ClientDeliveryAddressRepository $repo;
    private ClientDeliveryAddressAction $action;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $clientId = 0;
    private int $otherClientId = 0;
    private int $countryId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 3) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->repo = $container->get(ClientDeliveryAddressRepository::class);
            $this->action = $container->get(ClientDeliveryAddressAction::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->countryId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if (in_array(0, [$this->supplierId, $this->userId, $this->countryId], true)) {
            $this->markTestSkipped('Chybí základní data (supplier, users, CZ).');
        }
        $this->clientId = $this->createClient('Odběratel s adresami');
        $this->otherClientId = $this->createClient('Jiný odběratel');
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        foreach ([$this->clientId, $this->otherClientId] as $id) {
            if ($id > 0) {
                $this->db->pdo()->prepare('DELETE FROM clients WHERE id = ?')->execute([$id]);
            }
        }
        $this->db->close();
    }

    public function testCreateDefaultsCountryFromClientAndTrimsInput(): void
    {
        $address = $this->repo->create($this->clientId, $this->supplierId, [
            'label' => '  Stavba Pod lesem  ', 'street' => ' Lesní 5 ', 'city' => 'Brno', 'zip' => '60200',
            'contact_name' => 'Karel Mistr', 'phone' => '+420 777 000 111', 'email' => 'mistr@example.test',
            'note' => 'Zvonit předem', 'recipient_name' => '',
        ]);

        self::assertSame('Stavba Pod lesem', $address['label']);
        self::assertSame('Lesní 5', $address['street']);
        self::assertSame('CZ', $address['country_iso2'], 'Země se přebírá z odběratele.');
        self::assertNull($address['recipient_name'], 'Prázdný příjemce = název odběratele.');
        self::assertFalse($address['is_default']);
        self::assertNull($address['archived_at']);
        self::assertSame($this->clientId, $address['client_id']);
    }

    public function testUpdateIsPartialAndKeepsOmittedKeys(): void
    {
        $address = $this->repo->create($this->clientId, $this->supplierId, ['label' => 'A', 'street' => 'Ulice 1', 'city' => 'Praha', 'phone' => '123456']);

        $updated = $this->repo->update($address['id'], $this->clientId, $this->supplierId, ['city' => 'Plzeň']);

        self::assertNotNull($updated);
        self::assertSame('Plzeň', $updated['city']);
        self::assertSame('Ulice 1', $updated['street']);
        self::assertSame('123456', $updated['phone']);
        self::assertSame('A', $updated['label']);

        $cleared = $this->repo->update($address['id'], $this->clientId, $this->supplierId, ['phone' => null]);
        self::assertNull($cleared['phone']);
    }

    public function testDefaultAddressIsUniquePerClient(): void
    {
        $first = $this->repo->create($this->clientId, $this->supplierId, ['label' => 'První', 'city' => 'Praha', 'is_default' => true]);
        $second = $this->repo->create($this->clientId, $this->supplierId, ['label' => 'Druhá', 'city' => 'Brno', 'is_default' => true]);
        $other = $this->repo->create($this->otherClientId, $this->supplierId, ['label' => 'Cizí výchozí', 'city' => 'Ostrava', 'is_default' => true]);

        self::assertFalse($this->repo->find($first['id'], $this->clientId, $this->supplierId)['is_default']);
        self::assertTrue($this->repo->find($second['id'], $this->clientId, $this->supplierId)['is_default']);
        self::assertTrue($this->repo->find($other['id'], $this->otherClientId, $this->supplierId)['is_default'], 'Výchozí adresa jiného odběratele zůstává.');
        self::assertSame($second['id'], $this->repo->defaultIdFor($this->clientId, $this->supplierId));

        $this->repo->update($first['id'], $this->clientId, $this->supplierId, ['is_default' => true]);
        self::assertSame($first['id'], $this->repo->defaultIdFor($this->clientId, $this->supplierId));
        $defaults = array_filter($this->repo->listForClient($this->clientId, $this->supplierId), static fn (array $a): bool => $a['is_default']);
        self::assertCount(1, $defaults);
        self::assertSame($first['id'], $this->repo->listForClient($this->clientId, $this->supplierId)[0]['id'], 'Výchozí adresa je v seznamu první.');
    }

    public function testArchiveKeepsRowHidesItAndDropsDefault(): void
    {
        $address = $this->repo->create($this->clientId, $this->supplierId, ['label' => 'Archivovaná', 'city' => 'Praha', 'is_default' => true]);

        self::assertTrue($this->repo->archive($address['id'], $this->clientId, $this->supplierId));

        self::assertSame([], $this->repo->listForClient($this->clientId, $this->supplierId));
        $all = $this->repo->listForClient($this->clientId, $this->supplierId, includeArchived: true);
        self::assertCount(1, $all);
        self::assertNotNull($all[0]['archived_at']);
        self::assertFalse($all[0]['is_default'], 'Archivovaná adresa není výchozí.');
        self::assertNull($this->repo->defaultIdFor($this->clientId, $this->supplierId));

        try {
            $this->repo->update($address['id'], $this->clientId, $this->supplierId, ['city' => 'Brno']);
            self::fail('Archivovanou adresu nelze upravit.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Archivovanou', $e->getMessage());
        }

        self::assertTrue($this->repo->unarchive($address['id'], $this->clientId, $this->supplierId));
        self::assertCount(1, $this->repo->listForClient($this->clientId, $this->supplierId));
        self::assertFalse($this->repo->archive(999999999, $this->clientId, $this->supplierId));
    }

    /** @param array<string,mixed> $input */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInputs')]
    public function testInvalidInputIsRejected(array $input, string $message): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($message);
        $this->repo->create($this->clientId, $this->supplierId, $input);
    }

    /** @return array<string,array{0:array<string,mixed>,1:string}> */
    public static function invalidInputs(): array
    {
        return [
            'chybí označení' => [['city' => 'Praha'], 'Označení'],
            'bez ulice i města' => [['label' => 'X'], 'ulici nebo město'],
            'špatný e-mail' => [['label' => 'X', 'city' => 'Praha', 'email' => 'neni-email'], 'e-mail'],
            'neznámá země' => [['label' => 'X', 'city' => 'Praha', 'country_iso2' => 'ZZ'], 'země'],
            'dlouhé označení' => [['label' => str_repeat('a', 121), 'city' => 'Praha'], '120'],
            'pole místo textu' => [['label' => 'X', 'city' => ['Praha']], 'text'],
        ];
    }

    public function testLimitOfActiveAddressesPerClient(): void
    {
        for ($i = 0; $i < ClientDeliveryAddressRepository::MAX_PER_CLIENT; $i++) {
            $this->repo->create($this->clientId, $this->supplierId, ['label' => "Adresa {$i}", 'city' => 'Praha']);
        }
        $this->expectException(\DomainException::class);
        $this->repo->create($this->clientId, $this->supplierId, ['label' => 'Přes limit', 'city' => 'Praha']);
    }

    public function testAddressBelongsOnlyToItsClientAndSupplier(): void
    {
        $address = $this->repo->create($this->clientId, $this->supplierId, ['label' => 'Moje', 'city' => 'Praha']);

        self::assertNull($this->repo->find($address['id'], $this->otherClientId, $this->supplierId));
        self::assertNull($this->repo->find($address['id'], $this->clientId, $this->supplierId + 1000));
        self::assertNull($this->repo->update($address['id'], $this->otherClientId, $this->supplierId, ['city' => 'Brno']));
        self::assertFalse($this->repo->archive($address['id'], $this->otherClientId, $this->supplierId));
        self::assertSame('Praha', $this->repo->find($address['id'], $this->clientId, $this->supplierId)['city']);

        $this->expectException(\DomainException::class);
        $this->repo->create($this->clientId, $this->supplierId + 1000, ['label' => 'Cizí firma', 'city' => 'Praha']);
    }

    public function testAssertUsableChecksClientArchiveAndCurrentChoice(): void
    {
        $pdo = $this->db->pdo();
        $mine = $this->repo->create($this->clientId, $this->supplierId, ['label' => 'Moje', 'city' => 'Praha']);
        $foreign = $this->repo->create($this->otherClientId, $this->supplierId, ['label' => 'Cizí', 'city' => 'Brno']);

        self::assertNull(ClientDeliveryAddressRepository::assertUsable($pdo, null, $this->clientId, $this->supplierId));
        self::assertNull(ClientDeliveryAddressRepository::assertUsable($pdo, '', $this->clientId, $this->supplierId));
        self::assertSame($mine['id'], ClientDeliveryAddressRepository::assertUsable($pdo, (string) $mine['id'], $this->clientId, $this->supplierId));

        foreach ([$foreign['id'], 999999999, 'abc'] as $bad) {
            try {
                ClientDeliveryAddressRepository::assertUsable($pdo, $bad, $this->clientId, $this->supplierId);
                self::fail('Adresa ' . $bad . ' nesmí projít.');
            } catch (\DomainException) {
                self::addToAssertionCount(1);
            }
        }

        $this->repo->archive($mine['id'], $this->clientId, $this->supplierId);
        try {
            ClientDeliveryAddressRepository::assertUsable($pdo, $mine['id'], $this->clientId, $this->supplierId);
            self::fail('Archivovanou adresu nelze nově vybrat.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('archivovaná', $e->getMessage());
        }
        self::assertSame($mine['id'], ClientDeliveryAddressRepository::assertUsable($pdo, $mine['id'], $this->clientId, $this->supplierId, $mine['id']), 'Už uložená volba dokladu projde.');
    }

    public function testSnapshotHasNoInternalNoteAndCarriesCountryNames(): void
    {
        $address = $this->repo->create($this->clientId, $this->supplierId, [
            'label' => 'Snapshot', 'city' => 'Praha', 'note' => 'interní', 'contact_name' => 'Jana',
        ]);

        $snapshot = $this->repo->snapshotFor($address['id']);

        self::assertNotNull($snapshot);
        self::assertSame($address['id'], $snapshot['id']);
        self::assertSame('Jana', $snapshot['contact_name']);
        self::assertArrayNotHasKey('note', $snapshot);
        self::assertNotEmpty($snapshot['country_name_cs']);
        self::assertNull($this->repo->snapshotFor(999999999));
    }

    public function testDeletingClientRemovesItsAddresses(): void
    {
        $address = $this->repo->create($this->otherClientId, $this->supplierId, ['label' => 'Zanikne', 'city' => 'Praha']);

        $this->db->pdo()->prepare('DELETE FROM clients WHERE id = ?')->execute([$this->otherClientId]);
        $this->otherClientId = 0;

        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM client_delivery_addresses WHERE id = ?');
        $stmt->execute([$address['id']]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testHttpLayerCrudArchiveAndErrors(): void
    {
        $created = $this->call('create', 'POST', $this->clientId, null, [
            'label' => 'Stavba A', 'street' => 'Hlavní 1', 'city' => 'Praha', 'is_default' => true,
        ]);
        self::assertSame(201, $created['status'], json_encode($created['body']));
        $id = (int) $created['body']['id'];

        $bad = $this->call('create', 'POST', $this->clientId, null, ['label' => '', 'city' => 'Praha']);
        self::assertSame(422, $bad['status']);
        self::assertSame('invalid_delivery_address', $bad['body']['error']['code']);

        $list = $this->call('list', 'GET', $this->clientId);
        self::assertSame(200, $list['status']);
        self::assertSame([$id], array_column($list['body'], 'id'));

        $put = $this->call('update', 'PUT', $this->clientId, $id, ['city' => 'Brno']);
        self::assertSame(200, $put['status']);
        self::assertSame('Brno', $put['body']['city']);
        self::assertSame(422, $this->call('update', 'PUT', $this->clientId, $id, ['email' => 'x'])['status']);

        // Cizí firma a cizí odběratel dostanou 404, ne cizí data.
        self::assertSame(404, $this->call('get', 'GET', $this->clientId, $id, null, $this->supplierId + 1000)['status']);
        self::assertSame(404, $this->call('list', 'GET', $this->clientId, null, null, $this->supplierId + 1000)['status']);
        self::assertSame(404, $this->call('get', 'GET', $this->otherClientId, $id)['status']);
        self::assertSame(404, $this->call('archive', 'DELETE', $this->otherClientId, $id)['status']);

        $deleted = $this->call('archive', 'DELETE', $this->clientId, $id);
        self::assertSame(200, $deleted['status']);
        self::assertSame([], $this->call('list', 'GET', $this->clientId)['body']);
        $withArchived = $this->call('list', 'GET', $this->clientId, null, null, null, ['include_archived' => '1']);
        self::assertSame([$id], array_column($withArchived['body'], 'id'));
        self::assertNotNull($withArchived['body'][0]['archived_at']);

        $restored = $this->call('unarchive', 'POST', $this->clientId, $id);
        self::assertSame(200, $restored['status']);
        self::assertNull($restored['body']['archived_at']);
    }

    private function createClient(string $name): int
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id FROM currencies WHERE supplier_id = ? ORDER BY id LIMIT 1');
        $stmt->execute([$this->supplierId]);
        $currencyId = (int) ($stmt->fetchColumn() ?: 0);
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Testovací 1", "Praha", "11000", ?, "dodaci-adresy@example.test", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, 'TEST ' . $name . ' (PHPUnit)', $this->countryId, $currencyId ?: null]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string> $query
     * @return array{status:int, body:array<mixed>}
     */
    private function call(string $method, string $verb, int $clientId, ?int $addressId = null, ?array $body = null, ?int $supplierId = null, array $query = []): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($verb, '/api/clients/' . $clientId . '/delivery-addresses')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId ?? $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withQueryParams($query);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $args = ['id' => (string) $clientId] + ($addressId !== null ? ['addressId' => (string) $addressId] : []);
        $response = $this->action->{$method}($request, new Response(), $args);
        return self::decode($response);
    }

    /** @return array{status:int, body:array<mixed>} */
    private static function decode(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
