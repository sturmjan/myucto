<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Export;

use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Export\IsdocExporter;
use MyInvoice\Tests\Support\StandaloneIsdocTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * ISDOC 6.0.2: dodací adresa dokladu jde do `Delivery/Party` (místo dodání), bez adresy prvek chybí.
 * Výstup se validuje proti oficiálnímu XSD.
 */
final class IsdocDeliveryAddressTest extends TestCase
{
    use StandaloneIsdocTestTrait;

    private const NS = 'http://isdoc.cz/namespace/2013';

    protected function setUp(): void
    {
        $this->setupIsdocDatabase();
    }

    public function testDocumentWithoutDeliveryAddressHasNoDeliveryElement(): void
    {
        $xml = $this->xml($this->isdocInvoice());

        $this->assertIsdocSchema($xml);
        self::assertSame(0, $this->xpath($xml)->query('//i:Delivery')->length);
    }

    public function testDeliveryAddressIsExportedAsDeliveryPartyAndValidatesAgainstXsd(): void
    {
        $xml = $this->xml($this->isdocInvoice([
            'client_snapshot' => ['company_name' => 'Stavby s.r.o.', 'ic' => '12345678', 'country_iso2' => 'CZ'],
            'delivery_address' => [
                'id' => 5, 'label' => 'Stavba Lesní', 'recipient_name' => null, 'street' => 'Lesní 5/12', 'city' => 'Brno',
                'zip' => '60200', 'country_iso2' => 'CZ', 'country_name_cs' => 'Česká republika', 'country_name_en' => 'Czech Republic',
                'contact_name' => 'Karel Mistr', 'phone' => '+420 777 000 111', 'email' => 'mistr@example.test',
            ],
        ]));

        $this->assertIsdocSchema($xml);
        $x = $this->xpath($xml);
        self::assertSame('Stavby s.r.o. (Stavba Lesní)', $x->evaluate('string(//i:Delivery/i:Party/i:PartyName/i:Name)'));
        self::assertSame('12345678', $x->evaluate('string(//i:Delivery/i:Party/i:PartyIdentification/i:ID)'));
        self::assertSame('Lesní', $x->evaluate('string(//i:Delivery/i:Party/i:PostalAddress/i:StreetName)'));
        self::assertSame('5/12', $x->evaluate('string(//i:Delivery/i:Party/i:PostalAddress/i:BuildingNumber)'));
        self::assertSame('Brno', $x->evaluate('string(//i:Delivery/i:Party/i:PostalAddress/i:CityName)'));
        self::assertSame('Karel Mistr', $x->evaluate('string(//i:Delivery/i:Party/i:Contact/i:Name)'));
        self::assertSame('+420 777 000 111', $x->evaluate('string(//i:Delivery/i:Party/i:Contact/i:Telephone)'));
        self::assertSame('mistr@example.test', $x->evaluate('string(//i:Delivery/i:Party/i:Contact/i:ElectronicMail)'));
        // Zákazník v AccountingCustomerParty zůstává beze změny (bez kontaktu z adresy).
        self::assertSame(0, $x->query('//i:AccountingCustomerParty//i:Contact')->length);
    }

    public function testRecipientOfAddressReplacesCustomerNameAndForeignCountryIsKept(): void
    {
        $xml = $this->xml($this->isdocInvoice([
            'delivery_address' => [
                'id' => 6, 'label' => 'Sklad', 'recipient_name' => 'Příjemce s.r.o.', 'street' => 'Hlavná 12', 'city' => 'Bratislava',
                'zip' => '81101', 'country_iso2' => 'SK', 'country_name_cs' => 'Slovensko', 'contact_name' => null, 'phone' => null, 'email' => null,
            ],
        ]));

        $this->assertIsdocSchema($xml);
        $x = $this->xpath($xml);
        self::assertSame('Příjemce s.r.o. (Sklad)', $x->evaluate('string(//i:Delivery/i:Party/i:PartyName/i:Name)'));
        self::assertSame('SK', $x->evaluate('string(//i:Delivery/i:Party/i:PostalAddress/i:Country/i:IdentificationCode)'));
        self::assertSame(0, $x->query('//i:Delivery/i:Party/i:Contact')->length);
    }

    /** @param array<string,mixed> $invoice */
    private function xml(array $invoice): string
    {
        return (new IsdocExporter($this->createStub(InvoiceRepository::class), $this->db))->buildXml($invoice);
    }

    private function xpath(string $xml): \DOMXPath
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $x = new \DOMXPath($dom);
        $x->registerNamespace('i', self::NS);
        return $x;
    }
}
