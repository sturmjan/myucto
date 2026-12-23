<?php

declare(strict_types=1);

namespace MyInvoice\Action\Client;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\ClientDeliveryAddressRepository;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Dodací adresy odběratele: /api/clients/{id}/delivery-addresses.
 *
 * DELETE adresu jen archivuje (odkazují ji staré doklady), obnovení je POST .../unarchive.
 * Oprávnění řeší RoutePermissionMap (`clients` čtení/zápis), přes veřejné API stejně jako ostatní
 * podzdroje klienta.
 */
final class ClientDeliveryAddressAction
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly ClientDeliveryAddressRepository $addresses,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly InvoicePdfRenderer $pdf,
    ) {}

    public function list(Request $request, Response $response, array $args): Response
    {
        $client = $this->ownedClient($request, (int) ($args['id'] ?? 0));
        if ($client === null) {
            return Json::error($response, 'not_found', 'Klient nenalezen.', 404);
        }
        $includeArchived = filter_var($request->getQueryParams()['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return Json::ok($response, $this->addresses->listForClient((int) $client['id'], (int) $client['supplier_id'], $includeArchived));
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        $client = $this->ownedClient($request, (int) ($args['id'] ?? 0));
        if ($client === null) {
            return Json::error($response, 'not_found', 'Klient nenalezen.', 404);
        }
        try {
            $address = $this->addresses->create(
                (int) $client['id'],
                (int) $client['supplier_id'],
                (array) ($request->getParsedBody() ?? []),
            );
        } catch (\DomainException $e) {
            return Json::error($response, 'invalid_delivery_address', $e->getMessage(), 422);
        }
        $this->audit($request, 'client.delivery_address_created', (int) $client['id'], (int) $address['id']);
        return Json::ok($response, $address, 201);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        $client = $this->ownedClient($request, (int) ($args['id'] ?? 0));
        $address = $client === null ? null : $this->addresses->find((int) ($args['addressId'] ?? 0), (int) $client['id'], (int) $client['supplier_id']);
        return $address === null
            ? Json::error($response, 'not_found', 'Dodací adresa nebyla nalezena.', 404)
            : Json::ok($response, $address);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $client = $this->ownedClient($request, (int) ($args['id'] ?? 0));
        if ($client === null) {
            return Json::error($response, 'not_found', 'Klient nenalezen.', 404);
        }
        try {
            $address = $this->addresses->update(
                (int) ($args['addressId'] ?? 0),
                (int) $client['id'],
                (int) $client['supplier_id'],
                (array) ($request->getParsedBody() ?? []),
            );
        } catch (\DomainException $e) {
            return Json::error($response, 'invalid_delivery_address', $e->getMessage(), 422);
        }
        if ($address === null) {
            return Json::error($response, 'not_found', 'Dodací adresa nebyla nalezena.', 404);
        }
        $this->pdf->invalidateDraftsByDeliveryAddress((int) $address['id'], (int) $client['supplier_id']);
        $this->audit($request, 'client.delivery_address_updated', (int) $client['id'], (int) $address['id']);
        return Json::ok($response, $address);
    }

    public function archive(Request $request, Response $response, array $args): Response
    {
        $client = $this->ownedClient($request, (int) ($args['id'] ?? 0));
        $addressId = (int) ($args['addressId'] ?? 0);
        if ($client === null || !$this->addresses->archive($addressId, (int) $client['id'], (int) $client['supplier_id'])) {
            return Json::error($response, 'not_found', 'Dodací adresa nebyla nalezena.', 404);
        }
        $this->audit($request, 'client.delivery_address_archived', (int) $client['id'], $addressId);
        return Json::ok($response, ['archived' => true]);
    }

    public function unarchive(Request $request, Response $response, array $args): Response
    {
        $client = $this->ownedClient($request, (int) ($args['id'] ?? 0));
        $addressId = (int) ($args['addressId'] ?? 0);
        try {
            $restored = $client !== null && $this->addresses->unarchive($addressId, (int) $client['id'], (int) $client['supplier_id']);
        } catch (\DomainException $e) {
            return Json::error($response, 'invalid_delivery_address', $e->getMessage(), 422);
        }
        if (!$restored) {
            return Json::error($response, 'not_found', 'Dodací adresa nebyla nalezena.', 404);
        }
        $this->audit($request, 'client.delivery_address_restored', (int) $client['id'], $addressId);
        return Json::ok($response, $this->addresses->find($addressId, (int) $client['id'], (int) $client['supplier_id']));
    }

    /** @return array<string,mixed>|null */
    private function ownedClient(Request $request, int $id): ?array
    {
        $client = $this->clients->find($id);
        return SupplierGuard::owns($request, $client) ? $client : null;
    }

    private function audit(Request $request, string $action, int $clientId, int $addressId): void
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $this->logger->log(
            $action,
            isset($user['id']) ? (int) $user['id'] : null,
            'client',
            $clientId,
            ['delivery_address_id' => $addressId],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
        );
    }
}
