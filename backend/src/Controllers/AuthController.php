<?php

declare(strict_types=1);

namespace Voltix\Controllers;

use Voltix\Http\Context;
use Voltix\Http\JsonResponse;
use Voltix\Services;
use Voltix\Users\EmployeeInput;

final class AuthController
{
    public function __construct(private readonly Services $services)
    {
    }

    public function csrf(Context $context): JsonResponse
    {
        return JsonResponse::success(['csrf_token' => $this->services->session()->csrfToken()]);
    }

    public function login(Context $context): JsonResponse
    {
        $input = $context->request->json();
        return JsonResponse::success($this->services->auth()->login($input));
    }

    public function me(Context $context): JsonResponse
    {
        return JsonResponse::success([
            'user' => EmployeeInput::publicUser($context->user), 'permissions' => $context->user['permissions'], 'csrf_token' => $this->services->session()->csrfToken(),
        ]);
    }

    public function logout(Context $context): JsonResponse
    {
        $context->request->requireEmptyBody();
        $this->services->session()->destroy();
        return JsonResponse::success(['logged_out' => true]);
    }
}
