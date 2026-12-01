<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Erreur métier renvoyée aux applications mobiles avec un code stable.
 * Format : { "message": "...", "code": "OTP_EXPIRED" }, plus d'éventuels détails (ex. `retry_after`, en secondes,
 * repris dans l'en-tête Retry-After).
 */
class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status = 422,
        /** @var array<string, mixed> */
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        $headers = isset($this->details['retry_after']) ? ['Retry-After' => (string) $this->details['retry_after']] : [];

        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
        ] + $this->details, $this->status, $headers);
    }
}
