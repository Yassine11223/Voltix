<?php

declare(strict_types=1);

namespace Voltix\Controllers;

use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Services;

final class UserController
{
    public function __construct(private readonly Services $services)
    {
    }

    public function index(Context $context): JsonResponse
    {
        return JsonResponse::success($this->services->employees()->list($context->user, $context->request->query));
    }

    public function show(Context $context): JsonResponse
    {
        return JsonResponse::success(['user' => $this->services->employees()->get($context->user, $context->params['id'])]);
    }

    public function create(Context $context): JsonResponse
    {
        $user = $this->services->employees()->create($context->user, $context->request->json());
        return JsonResponse::success(['user' => $user], 201, ['Location' => '/api/users/' . $user['id']]);
    }

    public function update(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'user' => $this->services->employees()->update($context->user, $context->params['id'], $context->request->json()),
        ]);
    }

    public function delete(Context $context): JsonResponse
    {
        $context->request->requireEmptyBody();
        $user = $this->services->employees()->update($context->user, $context->params['id'], ['status' => 'suspended']);
        return JsonResponse::success(['user' => $user]);
    }
}
