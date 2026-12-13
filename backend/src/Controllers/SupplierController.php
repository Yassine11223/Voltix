<?php

declare(strict_types=1);

namespace Voltix\Controllers;

use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Services;

final class SupplierController
{
    public function __construct(private readonly Services $services)
    {
    }

    public function index(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->suppliers()->list($context->user, $context->request->query));
    }

    public function show(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'supplier' => $this->services->suppliers()->get($context->user, $context->params['id']),
        ]);
    }

    public function create(Context $context): JsonResponse
    {
        $supplier = $this->services->suppliers()->create($context->user, $context->request->json());
        return JsonResponse::success(['supplier' => $supplier], 201, ['Location' => '/api/suppliers/' . $supplier['id']]);
    }

    public function update(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'supplier' => $this->services->suppliers()->update($context->user, $context->params['id'], $context->request->json()),
        ]);
    }

    public function delete(Context $context): JsonResponse
    {
        $context->request->requireEmptyBody();
        return JsonResponse::success($this->services->suppliers()->delete($context->user, $context->params['id']));
    }

    public function submitPublic(Context $context): JsonResponse
    {
        return JsonResponse::success($this->services->suppliers()->submitPublic($context->request->json()), 201);
    }

    public function requests(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->suppliers()->requests($context->user, $context->request->query));
    }

    public function request(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'request' => $this->services->suppliers()->request($context->user, $context->params['id']),
        ]);
    }

    public function review(Context $context): JsonResponse
    {
        return JsonResponse::success(
            $this->services->suppliers()->review($context->user, $context->params['id'], $context->request->json()));
    }
}
