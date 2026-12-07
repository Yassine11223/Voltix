<?php

declare(strict_types=1);

namespace Voltix\Http;

final readonly class Context
{
    public function __construct(public Request $request, public array $params, public ?array $user)
    {
    }
}
