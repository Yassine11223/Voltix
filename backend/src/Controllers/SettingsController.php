<?php

declare(strict_types=1);

namespace Voltix\Controllers;

use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Services;

final class SettingsController
{
    public function __construct(private readonly Services $services)
    {
    }

    public function show(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'settings' => $this->services->settings()->get($context->user),
        ]);
    }

    public function update(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'settings' => $this->services->settings()->update($context->user, $context->request->json()),
        ]);
    }
}
