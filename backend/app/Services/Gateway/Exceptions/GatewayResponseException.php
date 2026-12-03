<?php

namespace App\Services\Gateway\Exceptions;

class GatewayResponseException extends GatewayException
{
    public function __construct(string $message, public readonly ?int $statusCode = null)
    {
        parent::__construct($message);
    }
}
