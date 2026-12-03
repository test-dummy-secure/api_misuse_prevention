<?php

namespace App\Services;

use Illuminate\Support\Str;

class RedactionService
{
    private const SENSITIVE_PATTERN = '/authorization|cookie|password|passwd|secret|token|api[_-]?key|credential|private[_-]?key|session/i';

    /**
     * Redact sensitive keys recursively while preserving the evidence structure.
     */
    public function redact(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 12 || ! is_array($value)) {
            return $value;
        }

        $redacted = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match(self::SENSITIVE_PATTERN, $key) === 1) {
                $redacted[$key] = '[REDACTED]';
                continue;
            }

            $redacted[$key] = is_array($item)
                ? $this->redact($item, $depth + 1)
                : $item;
        }

        return $redacted;
    }

    /**
     * Remove secret values from error messages before persistence or logging.
     */
    public function sanitizeMessage(string $message, array $secrets = []): string
    {
        foreach ($secrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 4) {
                $message = str_replace($secret, '[REDACTED]', $message);
            }
        }

        $message = (string) preg_replace(
            '/(api[_-]?key|authorization|bearer|token|secret|password)\s*[:=]\s*\S+/i',
            '$1=[REDACTED]',
            $message
        );

        return Str::limit(trim($message), 500, '...');
    }
}
