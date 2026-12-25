<?php

declare(strict_types=1);

namespace Kpapy\Auth;

use Kpapy\Config\Kpapy as KpapyConfig;
use Kpapy\Http\ClientAddress;

/**
 * Peticions amb un token que no és vàlid, per adreça IP o xarxa /64 en IPv6 (Config\Kpapy::$rateLimitFailures per minut).
 */
class FailedRequests
{
    protected int $limit;

    public function __construct()
    {
        $config      = config('Kpapy');
        $this->limit = ($config instanceof KpapyConfig ? $config : new KpapyConfig())->rateLimitFailures;
    }

    /**
     * Segons que ha d'esperar aquesta adreça (0 = cap).
     */
    public function blockedFor(string $ip): int
    {
        $throttler = service('throttler');

        // Cost 0: només mira si queden intents
        return $this->limit <= 0 || $throttler->check($this->key($ip), $this->limit, MINUTE, 0) ? 0 : max(1, $throttler->getTokenTime());
    }

    public function record(string $ip): void
    {
        if ($this->limit > 0) {
            service('throttler')->check($this->key($ip), $this->limit, MINUTE);
        }
    }

    protected function key(string $ip): string
    {
        return 'kpapy-failed-' . ClientAddress::key($ip);
    }
}
