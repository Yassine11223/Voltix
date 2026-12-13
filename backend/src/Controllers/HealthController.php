<?php

declare(strict_types=1);

namespace Voltix\Controllers;

use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Services;

final class HealthController
{
    public function __construct(private readonly Services $services)
    {
    }

    public function index(Context $context): JsonResponse
    {
        $this->services->checkDatabase();
        return JsonResponse::success(['status' => 'ok']);
    }
}
