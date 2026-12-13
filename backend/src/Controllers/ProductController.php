<?php

declare(strict_types=1);

namespace Voltix\Controllers;

use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Http\CsvResponse;
use Voltix\Services;

final class ProductController
{
    public function __construct(private readonly Services $services)
    {
    }

    public function index(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->products()->list($context->user, $context->request->query));
    }

    public function export(Context $context): CsvResponse
    {
        $admin = $context->user['role_code'] === 'admin';
        $items = $this->services->products()->export($context->user, $context->request->query);
        $fields = ['id', 'product_code', 'sku', 'name', 'category_id', 'category_name', 'supplier_id', 'price',
            'low_stock_threshold', 'description', 'status', 'stock', 'stock_status', 'created_at', 'updated_at'];
        if ($admin) {
            $fields = array_merge($fields, ['cost', 'supplier_code', 'supplier_name', 'supplier_contact_person', 'supplier_phone',
                'supplier_email', 'supplier_address', 'supplier_status']);
        }
        return CsvResponse::fromRows($fields, array_map(static fn (array $item): array => array_map(
            static fn (string $field): mixed => $item[$field] ?? '', $fields), $items), 'voltix-products.csv');
    }

    public function show(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'product' => $this->services->products()->get($context->user, $context->params['id']),
        ]);
    }

    public function create(Context $context): JsonResponse
    {
        $product = $this->services->products()->create($context->user, $context->request->json());
        return JsonResponse::success(['product' => $product], 201, ['Location' => '/api/products/' . $product['id']]);
    }

    public function update(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'product' => $this->services->products()->update($context->user, $context->params['id'], $context->request->json()),
        ]);
    }

    public function delete(Context $context): JsonResponse
    {
        $context->request->requireEmptyBody();
        return JsonResponse::success($this->services->products()->delete($context->user, $context->params['id']));
    }

    public function categories(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->products()->categories($context->user, $context->request->query));
    }

    public function createCategory(Context $context): JsonResponse
    {
        $category = $this->services->products()->createCategory($context->user, $context->request->json());
        return JsonResponse::success(['category' => $category], 201, ['Location' => '/api/categories/' . $category['id']]);
    }

    public function updateCategory(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'category' => $this->services->products()->updateCategory($context->user, $context->params['id'], $context->request->json()),
        ]);
    }

    public function deleteCategory(Context $context): JsonResponse
    {
        $context->request->requireEmptyBody();
        return JsonResponse::success($this->services->products()->deleteCategory($context->user, $context->params['id']));
    }
}
