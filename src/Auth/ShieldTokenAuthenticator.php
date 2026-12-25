<?php

declare(strict_types=1);

namespace Kpapy\Auth;

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Shield\Models\UserIdentityModel;
use Kpapy\Http\ApiException;
use RuntimeException;

/**
 * Tokens d'accés de CodeIgniter Shield: Authorization: Bearer <token>.
 * Els abasts (scopes) del token limiten el que pot fer (Context::scopes()).
 */
class ShieldTokenAuthenticator implements Authenticator
{
    protected string $authenticator = 'tokens';

    public function authenticate(IncomingRequest $request): ?array
    {
        helper('auth');

        if (! function_exists('auth')) {
            throw new RuntimeException(lang('Kpapy.exceptions.shieldRequired'));
        }

        $header = $request->getHeaderLine(config('AuthToken')->authenticatorHeader[$this->authenticator] ?? 'Authorization');

        if ($header === '') {
            return null;
        }

        $credentials = $this->credentials($header);
        $failures    = new FailedRequests();
        $ip          = $request->getIPAddress();

        // Una adreça que envia molts tokens inexistents s'ha d'esperar, i Shield no en desa cap fila
        // més. Els tokens que existeixen no en pateixen les conseqüències (p. ex. darrere d'un NAT).
        if ($failures->blockedFor($ip) > 0 && ! $this->exists($credentials)) {
            throw ApiException::tooManyRequests($failures->blockedFor($ip));
        }

        $auth   = auth($this->authenticator)->getAuthenticator();
        $result = $auth->attempt($credentials);

        if (! $result->isOK()) {
            $failures->record($ip);

            throw ApiException::unauthorized((string) $result->reason());
        }

        $user  = $auth->getUser();
        $token = $user === null ? null : $this->currentToken($user);

        if ($user === null || ! Accounts::canUseApi($user)) {
            throw ApiException::unauthorized();
        }

        // Un token sense abasts no pot fer res; null (sense límits) només quan no hi ha token
        $scopes = is_object($token) ? array_values((array) ($token->scopes ?? [])) : null;

        return ['user' => $user, 'scopes' => $scopes, 'token' => $token];
    }

    protected function currentToken(object $user): ?object
    {
        return method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
    }

    /**
     * El token existeix (encara que no sigui vàlid)?
     *
     * @param array<string, string> $credentials
     */
    protected function exists(array $credentials): bool
    {
        return $this->identityExists('access_token', hash('sha256', $credentials['token']));
    }

    protected function identityExists(string $type, string $secret): bool
    {
        return model(UserIdentityModel::class)->builder()->where(['type' => $type, 'secret' => $secret])->countAllResults() > 0;
    }

    /**
     * @return array<string, string>
     */
    protected function credentials(string $header): array
    {
        return ['token' => trim((string) preg_replace('/^Bearer\s+/i', '', $header))];
    }
}
