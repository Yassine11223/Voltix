<?php

declare(strict_types=1);

namespace Voltix\Controllers;

use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Http\CsvResponse;
use Voltix\Services;

final class InventoryController
{
    public function __construct(private readonly Services $services)
    {
    }

    public function index(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->inventory()->list($context->user, $context->request->query));
    }

    public function export(Context $context): CsvResponse
    {
        $admin = $context->user['role_code'] === 'admin';
        $items = $this->services->inventory()->export($context->user, $context->request->query);
        $fields = ['id', 'product_code', 'sku', 'name', 'category_id', 'category_name', 'supplier_id', 'price',
            'low_stock_threshold', 'description', 'status', 'stock', 'stock_status', 'created_at', 'updated_at'];
        if ($admin) {
            $fields = array_merge($fields, ['cost', 'supplier_code', 'supplier_name', 'supplier_contact_person', 'supplier_phone',
                'supplier_email', 'supplier_address', 'supplier_status']);
        }
        return CsvResponse::fromRows($fields, array_map(static fn (array $item): array => array_map(
            static fn (string $field): mixed => $item[$field] ?? '', $fields), $items), 'voltix-inventory.csv');
    }

    public function summary(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->inventory()->summary($context->user, $context->request->query));
    }

    public function movements(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->inventory()->movements($context->user, $context->request->query));
    }

    public function movementExport(Context $context): CsvResponse
    {
        $fields = ['id', 'product_id', 'movement_type', 'quantity_change', 'stock_before', 'stock_after', 'reason', 'reference',
            'actor_id', 'actor_name', 'product_name', 'sku', 'occurred_at', 'recorded_at', 'sale_item_id', 'receipt_item_id', 'return_item_id'];
        $items = $this->services->inventory()->movementExport($context->user, $context->request->query);
        return CsvResponse::fromRows($fields, array_map(static fn (array $item): array => array_map(
            static fn (string $field): mixed => $item[$field] ?? '', $fields), $items), 'voltix-stock-movements.csv');
    }

    public function initial(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->inventory()->initial($context->user, $context->request->json()), 201);
    }

    public function adjust(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->inventory()->adjust($context->user, $context->request->json()), 201);
    }

    public function receipts(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->inventory()->receipts($context->user, $context->request->query));
    }

    public function receipt(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'receipt' => $this->services->inventory()->receipt($context->user, $context->params['id']),
        ]);
    }

    public function receive(Context $context): JsonResponse
    {
        $receipt = $this->services->inventory()->receive($context->user, $context->request->json());
        return JsonResponse::success(['receipt' => $receipt], 201, ['Location' => '/api/stock-receipts/' . $receipt['id']]);
    }
}
