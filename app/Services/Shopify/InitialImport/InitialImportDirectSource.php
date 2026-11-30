<?php

namespace App\Services\Shopify\InitialImport;

/** Small interactive requests; retries continue from the saved checkpoint. */
class InitialImportDirectSource extends InitialImportSource
{
    protected function requestAttempts(): int { return 1; }
    protected function requestTimeout(): int { return 10; }
    protected function requestConnectTimeout(): int { return 3; }

    public function verifyAll(): void { $this->verifyAccess(); }

    protected function observeCost(array $cost): void
    {
        parent::observeCost($cost);
        $available = (float) ($this->throttle['currentlyAvailable'] ?? 2000);
        $rate = (float) ($this->throttle['restoreRate'] ?? 100);
        if ($rate <= 0 || $available < min(100, (float) ($this->throttle['maximumAvailable'] ?? 2000)) - 2 * $rate) {
            throw new \RuntimeException('Shopify requiere una pausa. Reintenta para continuar desde el avance guardado.');
        }
    }
}
