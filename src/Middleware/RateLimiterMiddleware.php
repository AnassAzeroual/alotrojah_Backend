<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Core\Security;

final class RateLimiterMiddleware
{
    private int $maxAttempts;
    private int $decaySeconds;

    public function __construct(int $maxAttempts = 10, int $decaySeconds = 60)
    {
        $this->maxAttempts = $maxAttempts;
        $this->decaySeconds = $decaySeconds;
    }

    public function handle(Request $request): ?Response
    {
        $path = $request->getPath();
        $ip = $request->ip();

        // Two windows: one per IP+endpoint (credential stuffing across many
        // accounts) and one per account identity (brute-forcing one account).
        $ipKey = 'rl_ip_' . $ip . '_' . $path;
        $ipAllowed = Security::checkRateLimit($ipKey, max($this->maxAttempts * 3, 30), $this->decaySeconds);

        $email = strtolower(trim((string) $request->input('email', '')));
        $idAllowed = true;
        if ($email !== '') {
            $idKey = 'rl_id_' . $ip . '_' . $path . '_' . hash('sha256', $email);
            $idAllowed = Security::checkRateLimit($idKey, $this->maxAttempts, $this->decaySeconds);
        }

        if (!$ipAllowed || !$idAllowed) {
            return Response::fail('Too Many Attempts.', 429, ['code' => 'TOO_MANY_REQUESTS'])
                ->header('Retry-After', (string) $this->decaySeconds);
        }

        return null;
    }
}
