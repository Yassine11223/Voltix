<?php

declare(strict_types=1);

namespace Voltix\Controllers;

use Voltix\Auth\Authorization;
use Voltix\Commerce\Documents;
use Voltix\Commerce\Posting;
use Voltix\Commerce\Reporting;
use Voltix\Http\Context;
use Voltix\Http\CsvResponse;
use Voltix\Http\JsonResponse;
use Voltix\Services;
use Voltix\Validation\Validator;

final class CommerceController
{
    public function __construct(private readonly Services $services)
    {
    }

    private function documents(): Documents
    {
        return new Documents($this->services->connection());
    }

    private function reporting(): Reporting
    {
        return new Reporting($this->services->connection());
    }

    public function checkout(Context $c): JsonResponse
    {
        Validator::only($c->request->query, []);
        // Posting invokes this callback inside its existing transaction, before commit.
        $data = (new Posting($this->services->connection()))->checkout($c->user, $c->request->json('items'),
            fn (string $id) => $this->documents()->createdSale($c->user, $id));
        return JsonResponse::success($data, 201, ['Location' => '/api/sales/' . $data['sale']['id']]);
    }

    public function sales(Context $c): JsonResponse
    {
        return JsonResponse::success($this->documents()->sales($c->user, $c->request->query));
    }

    public function salesExport(Context $c): CsvResponse
    {
        $data = $this->documents()->saleExport($c->user, $c->request->query);
        return CsvResponse::fromRows($data['columns'], $data['rows'], 'sales.csv');
    }

    public function createReturn(Context $c): JsonResponse
    {
        Authorization::requireAccess($c->user, [$c->user['role_code'] === 'admin' ? 'returns:process:all' : 'returns:process:own']);
        Validator::only($c->request->query, []);
        $version = $c->request->hasHeader('X-Sale-Version') ? $c->request->header('X-Sale-Version') : null;
        // Keep refund document creation in Posting's callback, not after its commit.
        $data = (new Posting($this->services->connection()))->refund($c->user, $c->request->json('items'),
            fn (string $id) => $this->documents()->createdRefund($c->user, $id), $version);
        return JsonResponse::success($data, 201, ['Location' => '/api/returns/' . $data['return']['id']]);
    }

    public function returns(Context $c): JsonResponse
    {
        return JsonResponse::success($this->documents()->returns($c->user, $c->request->query));
    }

    public function sale(Context $c): JsonResponse
    {
        return $this->document($c, 'sale', false);
    }

    public function saleReceipt(Context $c): JsonResponse
    {
        return $this->document($c, 'sale', true);
    }

    public function refund(Context $c): JsonResponse
    {
        return $this->document($c, 'refund', false);
    }

    public function refundReceipt(Context $c): JsonResponse
    {
        return $this->document($c, 'refund', true);
    }

    private function document(Context $c, string $read, bool $receipt): JsonResponse
    {
        Validator::only($c->request->query, []);
        $data = $this->documents()->$read($c->user, $c->params['id'], $receipt);
        $headers = isset($data['sale'])
            ? ['X-Sale-Version' => (string) array_sum(array_column($data['sale']['items'], 'returned_quantity'))] : [];
        return JsonResponse::success($data, headers: $headers);
    }

    public function dashboard(Context $c): JsonResponse
    {
        return JsonResponse::success($this->reporting()->dashboard($c->user, $c->request->query));
    }

    public function summary(Context $c): JsonResponse
    {
        return $this->report($c, 'summary');
    }

    public function salesTrend(Context $c): JsonResponse
    {
        return $this->report($c, 'sales-trend');
    }

    public function products(Context $c): JsonResponse
    {
        return $this->report($c, 'products');
    }

    public function cashiers(Context $c): JsonResponse
    {
        return $this->report($c, 'cashiers');
    }

    public function inventory(Context $c): JsonResponse
    {
        return $this->report($c, 'inventory');
    }

    private function report(Context $c, string $type): JsonResponse
    {
        return JsonResponse::success($this->reporting()->report($c->user, $type, $c->request->query));
    }

    public function reportExport(Context $c): CsvResponse
    {
        $data = $this->reporting()->export($c->user, $c->params['type'], $c->request->query);
        return CsvResponse::fromRows($data['columns'], $data['rows'], 'voltix-' . $c->params['type'] . '.csv');
    }
}
