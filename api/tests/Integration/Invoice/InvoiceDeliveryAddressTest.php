<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\BulkReissueAction;
use MyInvoice\Action\Invoice\CancelInvoiceAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientDeliveryAddressRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\RecurringTemplateRepository;
use MyInvoice\Repository\StockDocumentRepository;
use MyInvoice\Service\Client\ClientMergeService;
use MyInvoice\Service\Invoice\FinalFromProformaCreator;
use MyInvoice\Service\Invoice\RecurringInvoiceGenerator;
use MyInvoice\Service\Invoice\SnapshotBuilder;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Support\PaymentMethods;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Dodací adresa na dokladu (`delivery_address_id`, `delivery_snapshot`): výběr adresy odběratele,
 * validace vlastnictví (422), zrušení adresy při změně odběratele, snapshot při vystavení
 * (pozdější úprava adresy vystavený doklad nezmění) a přenos adresy do dokladů vzniklých z jiného
 * dokladu (kopie, konečná faktura ze zálohy, dobropis, pravidelná fakturace) i při sloučení odběratelů.
 *
 * Akce si otevírají vlastní transakce, proto test zapisuje naostro a uklízí v tearDown.
 * Data jsou syntetická.
 */
#[Group('integration')]
final class InvoiceDeliveryAddressTest extends TestCase
{
    private ContainerInterface $container;
    private Connection $db;
    private InvoiceRepository $repo;
    private ClientDeliveryAddressRepository $addresses;
    private int $supplierId = 0;
    private int $userId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $countryId = 0;
    private int $clientId = 0;
    private int $otherClientId = 0;
    /** @var array<string,mixed> */
    private array $address = [];
    /** @var array<string,mixed> */
    private array $otherAddress = [];
    /** @var list<int> */
    private array $templateIds = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        try {
            $this->container = Bootstrap::buildContainer();
            $this->db = $this->container->get(Connection::class);
            $this->repo = $this->container->get(InvoiceRepository::class);
            $this->addresses = $this->container->get(ClientDeliveryAddressRepository::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query(
            "SELECT id FROM vat_rates WHERE UPPER(COALESCE(country, 'CZ')) = 'CZ' AND is_reverse_charge = 0 AND valid_to IS NULL
              ORDER BY rate_percent DESC, id LIMIT 1"
        )->fetchColumn() ?: 0);
        $stmt = $pdo->prepare("SELECT id FROM currencies WHERE supplier_id = ? AND is_active = 1 AND code = 'CZK' ORDER BY is_default DESC, id LIMIT 1");
        $stmt->execute([$this->supplierId]);
        $this->currencyId = (int) $stmt->fetchColumn();
        $this->countryId = (int) ($pdo->query("SELECT id FROM countries WHERE UPPER(iso2) = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if (in_array(0, [$this->supplierId, $this->userId, $this->vatRateId, $this->currencyId, $this->countryId], true)) {
            $this->markTestSkipped('Chybí základní data (supplier, users, sazba, CZK, CZ).');
        }
        $this->clientId = $this->createClient('Odběratel A');
        $this->otherClientId = $this->createClient('Odběratel B');
        $this->address = $this->addresses->create($this->clientId, $this->supplierId, [
            'label' => 'Stavba Lesní', 'street' => 'Lesní 5', 'city' => 'Brno', 'zip' => '60200',
            'contact_name' => 'Karel Mistr', 'phone' => '+420 777 000 111', 'note' => 'interní',
        ]);
        $this->otherAddress = $this->addresses->create($this->otherClientId, $this->supplierId, [
            'label' => 'Cizí stavba', 'street' => 'Cizí 1', 'city' => 'Ostrava',
        ]);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $pdo = $this->db->pdo();
        $clients = array_filter([$this->clientId, $this->otherClientId]);
        foreach ($clients as $clientId) {
            $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE client_id = ?)')->execute([$clientId]);
            $pdo->prepare('DELETE FROM invoices WHERE client_id = ? AND parent_invoice_id IS NOT NULL')->execute([$clientId]);
            $pdo->prepare('DELETE FROM invoices WHERE client_id = ?')->execute([$clientId]);
        }
        foreach ($this->templateIds as $templateId) {
            $pdo->prepare('DELETE FROM recurring_invoice_template_items WHERE template_id = ?')->execute([$templateId]);
            $pdo->prepare('DELETE FROM recurring_invoice_templates WHERE id = ?')->execute([$templateId]);
        }
        foreach ($clients as $clientId) {
            $pdo->prepare('DELETE FROM client_revenue_cache WHERE client_id = ?')->execute([$clientId]);
            $pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$clientId]);
        }
        $this->db->close();
    }

    public function testDocumentWithoutAddressBehavesAsBefore(): void
    {
        $id = $this->createInvoice();

        $invoice = $this->repo->find($id);

        self::assertNull($invoice['delivery_address_id']);
        self::assertNull($invoice['delivery_address']);
        self::assertArrayNotHasKey('delivery_snapshot', $invoice);
    }

    public function testCreateWithAddressReturnsItAndDraftShowsLiveData(): void
    {
        $created = $this->create(['delivery_address_id' => $this->address['id']]);

        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame($this->address['id'], $created['body']['delivery_address_id']);
        $view = $created['body']['delivery_address'];
        self::assertSame('Stavba Lesní', $view['label']);
        self::assertSame('Karel Mistr', $view['contact_name']);
        self::assertSame('Brno', $view['city']);
        self::assertArrayNotHasKey('note', $view, 'Interní poznámka adresy se na doklad nedostává.');
        self::assertArrayNotHasKey('delivery_snapshot', $created['body']);

        $this->addresses->update($this->address['id'], $this->clientId, $this->supplierId, ['city' => 'Zlín']);
        self::assertSame('Zlín', $this->repo->find((int) $created['body']['id'])['delivery_address']['city'], 'Koncept ukazuje živou adresu.');
    }

    public function testCreateRejectsForeignArchivedAndUnknownAddress(): void
    {
        foreach ([$this->otherAddress['id'], 999999999, 'abc'] as $bad) {
            $res = $this->create(['delivery_address_id' => $bad]);
            self::assertSame(422, $res['status'], 'Adresa ' . $bad);
            self::assertSame('invalid_delivery_address', $res['body']['error']['code']);
        }
        $this->addresses->archive($this->address['id'], $this->clientId, $this->supplierId);
        self::assertSame(422, $this->create(['delivery_address_id' => $this->address['id']])['status'], 'Archivovanou adresu nelze nově vybrat.');

        foreach ([null, '', 0] as $none) {
            $res = $this->create(['delivery_address_id' => $none]);
            self::assertSame(201, $res['status']);
            self::assertNull($res['body']['delivery_address_id']);
        }
    }

    public function testCreateDraftThroughRepositoryAlsoValidatesOwnership(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->createDraft($this->payload(['delivery_address_id' => $this->otherAddress['id']]), $this->userId);
    }

    public function testUpdateKeepsClearsAndValidatesAddress(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];

        $kept = $this->update($id, ['note_above_items' => 'Jen poznámka']);
        self::assertSame(200, $kept['status'], json_encode($kept['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame($this->address['id'], $this->repo->find($id)['delivery_address_id'], 'Vynechaný klíč adresu zachová.');

        $foreign = $this->update($id, ['delivery_address_id' => $this->otherAddress['id']]);
        self::assertSame(422, $foreign['status']);
        self::assertSame($this->address['id'], $this->repo->find($id)['delivery_address_id']);

        self::assertSame(200, $this->update($id, ['delivery_address_id' => null])['status']);
        self::assertNull($this->repo->find($id)['delivery_address_id']);
        self::assertNull($this->repo->find($id)['delivery_address']);
    }

    public function testArchivedAddressAlreadyOnDocumentSurvivesUnrelatedUpdate(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        $this->addresses->archive($this->address['id'], $this->clientId, $this->supplierId);

        $res = $this->update($id, ['delivery_address_id' => $this->address['id'], 'note_above_items' => 'Uložení s archivovanou adresou']);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        self::assertSame($this->address['id'], $this->repo->find($id)['delivery_address_id']);
    }

    /** BEZ OPRAVY PADÁ: doklad po změně odběratele zůstal s adresou původního odběratele. */
    public function testChangingClientDropsAddress(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];

        $res = $this->update($id, ['client_id' => $this->otherClientId]);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        $invoice = $this->repo->find($id);
        self::assertSame($this->otherClientId, $invoice['client_id']);
        self::assertNull($invoice['delivery_address_id']);
        self::assertNull($invoice['delivery_address']);

        // Nová adresa nového odběratele se naopak vybrat dá, adresa původního ne.
        self::assertSame(422, $this->update($id, ['delivery_address_id' => $this->address['id']])['status']);
        self::assertSame(200, $this->update($id, ['delivery_address_id' => $this->otherAddress['id']])['status']);
        self::assertSame($this->otherAddress['id'], $this->repo->find($id)['delivery_address_id']);
    }

    /** BEZ OPRAVY PADÁ: vystavený doklad přebíral pozdější úpravy adresy. */
    public function testIssueFreezesSnapshotAndLaterEditsDoNotChangeIssuedDocument(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        self::assertNull($this->column($id, 'delivery_snapshot'), 'Koncept snapshot nemá.');

        $this->issue($id);

        $stored = json_decode((string) $this->column($id, 'delivery_snapshot'), true);
        self::assertSame('Brno', $stored['city']);
        self::assertSame($this->address['id'], $stored['id']);
        self::assertArrayNotHasKey('note', $stored);

        $this->addresses->update($this->address['id'], $this->clientId, $this->supplierId, ['city' => 'Zlín', 'contact_name' => 'Nový kontakt']);

        $invoice = $this->repo->find($id);
        self::assertNotSame('draft', $invoice['status']);
        self::assertSame('Brno', $invoice['delivery_address']['city'], 'Vystavený doklad drží snapshot z vystavení.');
        self::assertSame('Karel Mistr', $invoice['delivery_address']['contact_name']);
        self::assertSame($this->address['id'], $invoice['delivery_address_id']);

        // Vědomá přestavba snapshotů (úprava vystaveného dokladu, „Obnovit údaje stran") přepíše i adresu,
        // stejně jako snapshot odběratele.
        $this->container->get(InvoicePdfRenderer::class)->rebuildSnapshots($id);
        self::assertSame('Zlín', $this->repo->find($id)['delivery_address']['city']);

        // Změna adresy na vystaveném dokladu se po přestavbě projeví údaji nové adresy.
        $second = $this->addresses->create($this->clientId, $this->supplierId, ['label' => 'Druhá', 'street' => 'Druhá 2', 'city' => 'Plzeň']);
        $this->db->pdo()->prepare('UPDATE invoices SET delivery_address_id = ? WHERE id = ?')->execute([$second['id'], $id]);
        $this->container->get(InvoicePdfRenderer::class)->rebuildSnapshots($id);
        self::assertSame('Plzeň', $this->repo->find($id)['delivery_address']['city']);
    }

    public function testDeletingAddressRowKeepsSnapshotOnIssuedDocument(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        $this->issue($id);

        $this->db->pdo()->prepare('DELETE FROM client_delivery_addresses WHERE id = ?')->execute([$this->address['id']]);

        $invoice = $this->repo->find($id);
        self::assertNull($invoice['delivery_address_id'], 'Odkaz se při smazání adresy nuluje.');
        self::assertSame('Brno', $invoice['delivery_address']['city'], 'Údaje zůstávají ve snapshotu.');
    }

    public function testCloneCarriesActiveAddressButNotArchivedOne(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        $bulk = $this->container->get(BulkReissueAction::class);

        $clone = $this->repo->find($bulk->cloneOne($id, date('Y-m-d'), false, $this->userId));
        self::assertSame($this->address['id'], $clone['delivery_address_id']);
        self::assertSame('Brno', $clone['delivery_address']['city']);

        $this->addresses->archive($this->address['id'], $this->clientId, $this->supplierId);
        $second = $this->repo->find($bulk->cloneOne($id, date('Y-m-d'), false, $this->userId));
        self::assertNull($second['delivery_address_id'], 'Archivovaná adresa se do nové kopie nepřenáší.');
    }

    public function testFinalInvoiceFromProformaCarriesAddressAndSnapshot(): void
    {
        $proformaId = (int) $this->create(['invoice_type' => 'proforma', 'delivery_address_id' => $this->address['id']])['body']['id'];
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")
            ->execute(['ZD' . random_int(10000000, 99999999), $proformaId]);
        $this->container->get(SnapshotBuilder::class)->storeDeliverySnapshot($proformaId);
        $this->addresses->update($this->address['id'], $this->clientId, $this->supplierId, ['city' => 'Zlín']);

        $finalId = $this->container->get(FinalFromProformaCreator::class)->create($proformaId, $this->userId);

        $final = $this->repo->find($finalId);
        self::assertSame($this->address['id'], $final['delivery_address_id']);
        $stored = json_decode((string) $this->column($finalId, 'delivery_snapshot'), true);
        self::assertSame('Brno', $stored['city'], 'Snapshot se přenáší ze zálohy.');
        self::assertSame('Brno', $final['delivery_address']['city'], 'Koncept konečné faktury ukazuje snapshot zálohy.');
    }

    public function testCreditNoteCarriesAddressAndSnapshot(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        $this->issue($id);
        // Adresa se po vystavení originálu změní: dobropis musí nést údaje z originálu, ne dnešní.
        $this->addresses->update($this->address['id'], $this->clientId, $this->supplierId, ['city' => 'Zlín']);

        $res = $this->container->get(CancelInvoiceAction::class)(
            $this->request('POST', ['mode' => 'credit_note', 'reason' => 'Vrácení zboží'])->withAttribute(AuthMiddleware::ATTR_METHOD, 'session'),
            new Response(),
            ['id' => (string) $id],
        );
        $body = self::decode($res);
        self::assertSame(201, $body['status'], json_encode($body['body'], JSON_UNESCAPED_UNICODE));

        $creditNote = $this->repo->find((int) $body['body']['credit_note_id']);
        self::assertSame($this->address['id'], $creditNote['delivery_address_id']);
        $stored = json_decode((string) $this->column((int) $creditNote['id'], 'delivery_snapshot'), true);
        self::assertSame('Brno', $stored['city']);
        self::assertSame('Brno', $creditNote['delivery_address']['city'], 'Koncept dobropisu ukazuje snapshot originálu.');

        // Vystavení dobropisu snapshot zdroje nepřepíše.
        $this->issue((int) $creditNote['id']);
        $issued = $this->repo->find((int) $creditNote['id']);
        self::assertSame('Brno', $issued['delivery_address']['city']);
        self::assertSame('Brno', json_decode((string) $this->column((int) $creditNote['id'], 'delivery_snapshot'), true)['city']);
    }

    public function testRecurringTemplateCarriesAddressToGeneratedInvoice(): void
    {
        $today = date('Y-m-d');
        $templates = $this->container->get(RecurringTemplateRepository::class);
        $templateId = $templates->create([
            'supplier_id' => $this->supplierId, 'client_id' => $this->clientId, 'project_id' => null,
            'name' => 'TEST dodací adresa (PHPUnit)', 'frequency' => 'monthly', 'day_of_month' => null, 'end_of_month' => false,
            'anchor_date' => $today, 'next_run_date' => $today, 'end_date' => null, 'invoice_type' => 'invoice',
            'currency_id' => $this->currencyId, 'language' => 'cs', 'payment_method' => 'bank_transfer', 'reverse_charge' => false,
            'payment_due_days' => 14, 'note_above_items' => null, 'note_below_items' => null,
            'increment_month_in_descriptions' => false, 'auto_issue' => false, 'auto_send_email' => false, 'status' => 'active',
            'delivery_address_id' => $this->address['id'],
        ], $this->userId);
        $this->templateIds[] = $templateId;
        $templates->replaceItems($templateId, [[
            'description' => 'Hosting', 'quantity' => 1.0, 'unit' => 'měs', 'unit_price_without_vat' => 500.0,
            'vat_rate_id' => $this->vatRateId, 'order_index' => 0,
        ]]);
        self::assertSame($this->address['id'], (int) $templates->find($templateId)['delivery_address_id']);

        $result = $this->container->get(RecurringInvoiceGenerator::class)->generate($templateId, $today, $this->userId, '127.0.0.1', 'phpunit');

        self::assertSame($this->address['id'], $this->repo->find((int) $result['invoice_id'])['delivery_address_id']);

        // Změna odběratele šablony adresu zruší, cizí adresa se do šablony uložit nedá.
        $templates->update($templateId, $this->templateData($templateId, ['client_id' => $this->otherClientId]));
        self::assertNull($templates->find($templateId)['delivery_address_id']);
        $this->expectException(\InvalidArgumentException::class);
        $templates->update($templateId, $this->templateData($templateId, ['delivery_address_id' => $this->address['id']]));
    }

    public function testPdfPrintsDeliveryBlockOnlyWhenAddressIsSelected(): void
    {
        $plain = $this->pdfHtml($this->createInvoice());
        self::assertStringNotContainsString('class="delivery', $plain);
        self::assertStringNotContainsString('Dodací adresa', $plain);

        $id = $this->createInvoice(['delivery_address_id' => $this->address['id']]);
        $html = $this->pdfHtml($id);
        self::assertSame(1, preg_match('~<div class="delivery[^"]*">(.*?)</div>\s*</td>~s', $html, $m), 'Blok dodací adresy je v buňce odběratele.');
        $block = strip_tags($m[1]);
        self::assertStringContainsString('Dodací adresa', $block);
        self::assertStringContainsString('Stavba Lesní', $block);
        self::assertStringContainsString('Lesní 5', $block);
        self::assertStringContainsString('60200 Brno', $block);
        self::assertStringContainsString('Kontakt: Karel Mistr, tel. +420 777 000 111', $block);
        self::assertStringNotContainsString('interní', $block, 'Interní poznámka adresy se netiskne.');
        self::assertStringNotContainsString('Česká republika', $block, 'Tuzemská země se v bloku netiskne.');
    }

    public function testPdfDeliveryBlockIsEnglishAndPrintsForeignCountryAndRecipient(): void
    {
        $address = $this->addresses->create($this->clientId, $this->supplierId, [
            'label' => 'Warehouse', 'recipient_name' => 'Receiver Ltd.', 'street' => 'Hlavná 12', 'city' => 'Bratislava',
            'zip' => '81101', 'country_iso2' => 'SK', 'contact_name' => 'Peter Novak', 'email' => 'peter@example.test',
        ]);
        $id = $this->createInvoice(['delivery_address_id' => $address['id'], 'language' => 'en']);

        $html = $this->pdfHtml($id);

        self::assertSame(1, preg_match('~<div class="delivery[^"]*">(.*?)</div>\s*</td>~s', $html, $m));
        $block = strip_tags($m[1]);
        self::assertStringContainsString('Delivery address', $block);
        self::assertStringContainsString('Receiver Ltd.', $block);
        self::assertStringContainsString('Slovakia', $block);
        self::assertStringContainsString('Contact: Peter Novak, peter@example.test', $block);
    }

    public function testIssuedDocumentPdfKeepsAddressFromIssue(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        $this->issue($id);
        $this->addresses->update($this->address['id'], $this->clientId, $this->supplierId, ['city' => 'Zlín']);

        $html = $this->pdfHtml($id);

        self::assertStringContainsString('60200 Brno', $html);
        self::assertStringNotContainsString('Zlín', $html);
    }

    private function pdfHtml(int $id): string
    {
        return $this->container->get(InvoicePdfRenderer::class)->renderHtml($this->repo->find($id), includeCss: false, includeWorkReport: false);
    }

    public function testMergingClientsMovesAddressesAndKeepsDocumentLinks(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];

        $this->container->get(ClientMergeService::class)->merge($this->supplierId, $this->clientId, $this->otherClientId, $this->userId);

        $moved = $this->addresses->find($this->address['id'], $this->otherClientId, $this->supplierId);
        self::assertNotNull($moved, 'Adresa přešla na cílového odběratele.');
        self::assertFalse($moved['is_default']);
        $invoice = $this->repo->find($id);
        self::assertSame($this->otherClientId, $invoice['client_id']);
        self::assertSame($this->address['id'], $invoice['delivery_address_id'], 'Doklad si adresu drží.');
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    /** Snapshot zapsaný konceptu předem (žádost o schválení) se při vystavení bere znovu z adresy. */
    public function testIssueRefreshesSnapshotWrittenToDraftEarlier(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        $this->container->get(SnapshotBuilder::class)->storeDeliverySnapshot($id);
        $this->addresses->update($this->address['id'], $this->clientId, $this->supplierId, ['city' => 'Zlín']);

        $this->issue($id);

        self::assertSame('Zlín', $this->repo->find($id)['delivery_address']['city']);
    }

    public function testImportedIssuedDocumentGetsSnapshotAfterAddressChange(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        $this->issue($id);
        $second = $this->addresses->create($this->clientId, $this->supplierId, ['label' => 'Druhá', 'street' => 'Druhá 2', 'city' => 'Plzeň']);
        // Stav po změně volby u převzatého dokladu: nová adresa, snapshot smazaný.
        $this->db->pdo()->prepare('UPDATE invoices SET delivery_address_id = ?, delivery_snapshot = NULL WHERE id = ?')->execute([$second['id'], $id]);

        $renderer = $this->container->get(InvoicePdfRenderer::class);
        $renderer->fillDeliverySnapshot($id);
        $this->addresses->update($second['id'], $this->clientId, $this->supplierId, ['city' => 'Zlín']);
        $renderer->fillDeliverySnapshot($id);

        self::assertSame('Plzeň', $this->repo->find($id)['delivery_address']['city'], 'Doplněný snapshot se už nepřepisuje.');
    }

    public function testRestoringArchivedAddressRespectsLimit(): void
    {
        $this->addresses->archive($this->address['id'], $this->clientId, $this->supplierId);
        for ($i = 0; $i < ClientDeliveryAddressRepository::MAX_PER_CLIENT; $i++) {
            $this->addresses->create($this->clientId, $this->supplierId, ['label' => "Stavba {$i}", 'city' => 'Brno']);
        }

        $this->expectException(\DomainException::class);
        $this->addresses->unarchive($this->address['id'], $this->clientId, $this->supplierId);
    }

    /** Výdejka k faktuře adresu nekopíruje, ukazuje tu z faktury. */
    public function testStockIssueOfInvoiceShowsInvoiceDeliveryAddress(): void
    {
        $id = (int) $this->create(['delivery_address_id' => $this->address['id']])['body']['id'];
        $this->issue($id);
        $this->addresses->update($this->address['id'], $this->clientId, $this->supplierId, ['city' => 'Zlín']);
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO warehouses (supplier_id, code, name) VALUES (?, "DODACI", "Testovací sklad")')->execute([$this->supplierId]);
        $warehouseId = (int) $pdo->lastInsertId();
        $docs = $this->container->get(StockDocumentRepository::class);
        $documentId = $docs->insertHeader($this->supplierId, [
            'doc_type' => 'issue', 'origin' => 'invoice', 'warehouse_id' => $warehouseId,
            'doc_date' => date('Y-m-d'), 'description' => 'Výdej k faktuře', 'invoice_id' => $id,
        ]);

        $document = $docs->findWithLines($this->supplierId, $documentId);
        $pdo->prepare('DELETE FROM stock_documents WHERE id = ?')->execute([$documentId]);
        $pdo->prepare('DELETE FROM warehouses WHERE id = ?')->execute([$warehouseId]);

        self::assertSame('Brno', $document['delivery_address']['city']);
        self::assertSame($this->clientId, $document['delivery_address']['client_id']);
    }

    private function createClient(string $name): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Testovací 1", "Praha", "11000", ?, "dodaci-doklad@example.test", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, 'TEST ' . $name . ' (PHPUnit)', $this->countryId, $this->currencyId]);
        return (int) $pdo->lastInsertId();
    }

    /** @param array<string,mixed> $extra */
    private function createInvoice(array $extra = []): int
    {
        $created = $this->create($extra);
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        return (int) $created['body']['id'];
    }

    /**
     * @param array<string,mixed> $extra
     * @return array{status:int, body:array<mixed>}
     */
    private function create(array $extra = []): array
    {
        return self::decode($this->container->get(CreateInvoiceAction::class)($this->request('POST', $this->payload($extra)), new Response()));
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int, body:array<mixed>}
     */
    private function update(int $id, array $body): array
    {
        return self::decode($this->container->get(UpdateInvoiceAction::class)($this->request('PUT', $body), new Response(), ['id' => (string) $id]));
    }

    private function issue(int $id): void
    {
        $res = self::decode($this->container->get(IssueInvoiceAction::class)(
            $this->request('POST', []),
            new Response(),
            ['id' => (string) $id],
        ));
        self::assertSame(200, $res['status'], 'Vystavení selhalo: ' . json_encode($res['body'], JSON_UNESCAPED_UNICODE));
    }

    private function column(int $id, string $column): mixed
    {
        $stmt = $this->db->pdo()->prepare("SELECT `{$column}` FROM invoices WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetchColumn();
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function templateData(int $templateId, array $extra): array
    {
        $stored = $this->container->get(RecurringTemplateRepository::class)->find($templateId);
        return $extra + [
            'supplier_id' => $this->supplierId, 'client_id' => $stored['client_id'], 'name' => $stored['name'],
            'frequency' => 'monthly', 'day_of_month' => null, 'end_of_month' => false,
            'anchor_date' => $stored['anchor_date'], 'end_date' => null, 'invoice_type' => 'invoice',
            'currency_id' => $this->currencyId, 'language' => 'cs', 'payment_method' => 'bank_transfer',
            'reverse_charge' => false, 'payment_due_days' => 14,
        ];
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function payload(array $extra): array
    {
        return $extra + [
            'invoice_type'   => 'invoice',
            'client_id'      => $this->clientId,
            'issue_date'     => date('Y-m-d'),
            'tax_date'       => date('Y-m-d'),
            'due_date'       => date('Y-m-d', strtotime('+14 days')),
            'currency_id'    => $this->currencyId,
            'payment_method' => PaymentMethods::DEFAULT,
            'language'       => 'cs',
            'items'          => [[
                'description'            => 'Dřevo (PHPUnit)',
                'quantity'               => 1,
                'unit'                   => 'ks',
                'unit_price_without_vat' => 1000.0,
                'vat_rate_id'            => $this->vatRateId,
            ]],
        ];
    }

    /** @param array<string,mixed> $body */
    private function request(string $method, array $body): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, '/api/invoices')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($body);
    }

    /** @return array{status:int, body:array<mixed>} */
    private static function decode(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
