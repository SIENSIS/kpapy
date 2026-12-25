<?php

namespace Tests\Kpapy;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Kpapy\Auth\AuthRoutes;
use Kpapy\Auth\Challenges;
use Kpapy\Auth\Context;
use Kpapy\Auth\TokenService;
use Kpapy\Auth\TwoFactor\TotpProvider;
use Kpapy\Config\Kpapy as KpapyConfig;
use Kpapy\Resource;

/**
 * Autenticació amb tokens de Shield, abasts, inici de sessió de les apps amb el codi del
 * perfil web i amb TOTP, renovació i tancament de sessió, CORS i límit de peticions.
 *
 * @internal
 */
final class AuthTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = false;
    protected $refresh     = true;
    protected $namespace   = null;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Context::reset();

        foreach (['kpapy-ip' . md5('0.0.0.0') . '-login', 'kpapy-login-' . md5('ana@example.com'), 'kpapy-failed-' . md5('0.0.0.0')] as $limit) {
            service('throttler')->remove($limit);
        }

        $forge = \Config\Database::forge($this->DBGroup);
        $forge->dropTable('kp_notes', true);
        $forge->addField([
            'id'    => ['type' => 'INTEGER', 'auto_increment' => true],
            'title' => ['type' => 'VARCHAR', 'constraint' => 80],
        ])->addPrimaryKey('id')->createTable('kp_notes');
        $this->db->table('kp_notes')->insert(['title' => 'Hello']);

        $users = auth()->getProvider();
        $users->save(new User(['username' => 'ana', 'email' => 'ana@example.com', 'password' => 'Secret-123-pass', 'active' => 1]));
        $this->user = $users->findById($users->getInsertID());

        $routes = service('routes');
        $routes->resetRoutes();
        AuthRoutes::register($routes, 'api/v1');
        Resource::routes($routes, 'api/v1/notes', static fn () => (new Resource())->setTable('kp_notes')->setResource('notes')->render(), ['filter' => 'kpapy']);
        Resource::routes($routes, 'api/v1/public-notes', static fn () => (new Resource())->setTable('kp_notes')->readOnly()->render(), ['filter' => 'kpapy:public']);
        $this->routes = $routes;
    }

    private function login(string $password = 'Secret-123-pass', mixed $scopes = null): array
    {
        $response = $this->withBodyFormat('json')->post('api/v1/auth/token', ['email' => 'ana@example.com', 'password' => $password, 'device_name' => 'Phone'] + ($scopes === null ? [] : ['scopes' => $scopes]));

        return [$response->response()->getStatusCode(), json_decode($response->response()->getBody() ?: "{}", true)];
    }

    public function testLoginWithTheWebCodeAndUseTheToken(): void
    {
        [$status, $body] = $this->login('wrong-password');
        $this->assertSame(401, $status);
        $this->assertSame('invalid-credentials', $body['code']);

        [$status, $body] = $this->login();
        $this->assertSame(202, $status);
        $this->assertSame('web', $body['data']['method'], 'without 2FA, the code is shown in the web profile');

        $pending = (new Challenges(new KpapyConfig()))->pendingFor($this->user->id);
        $this->assertCount(1, $pending);
        $this->assertSame('Phone', $pending[0]['device']);

        $wrong = $this->withBodyFormat('json')->post('api/v1/auth/token/verify', ['challenge' => $body['data']['challenge'], 'code' => '000000' === $pending[0]['code'] ? '111111' : '000000']);
        $wrong->assertStatus(422);

        $ok    = $this->withBodyFormat('json')->post('api/v1/auth/token/verify', ['challenge' => $body['data']['challenge'], 'code' => $pending[0]['code']]);
        $token = json_decode($ok->response()->getBody(), true)['data'];
        $ok->assertStatus(201);
        $this->assertSame('Bearer', $token['token_type']);
        $this->assertSame([], (new Challenges(new KpapyConfig()))->pendingFor($this->user->id), 'the challenge is used');

        // El repte no es pot reutilitzar
        $this->withBodyFormat('json')->post('api/v1/auth/token/verify', ['challenge' => $body['data']['challenge'], 'code' => $pending[0]['code']])->assertStatus(422);

        // Amb el token
        $this->get('api/v1/notes')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer ' . $token['token']])->get('api/v1/notes')->assertStatus(200);
        $this->withHeaders(['Authorization' => 'Bearer not-a-token'])->get('api/v1/notes')->assertStatus(401);
        $this->get('api/v1/public-notes')->assertStatus(200);

        // Llista de tokens, renovació i tancament de sessió
        $list = json_decode($this->withHeaders(['Authorization' => 'Bearer ' . $token['token']])->get('api/v1/me/tokens')->response()->getBody(), true);
        $this->assertTrue($list['data'][0]['current']);

        $refreshed = json_decode($this->withHeaders(['Authorization' => 'Bearer ' . $token['token']])->post('api/v1/auth/token/refresh')->response()->getBody(), true)['data']['token'];
        $this->withHeaders(['Authorization' => 'Bearer ' . $token['token']])->get('api/v1/notes')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer ' . $refreshed])->delete('api/v1/auth/token')->assertStatus(204);
        $this->withHeaders(['Authorization' => 'Bearer ' . $refreshed])->get('api/v1/notes')->assertStatus(401);
    }

    public function testDeniedFromTheWebProfile(): void
    {
        [, $body] = $this->login();
        $pending  = (new Challenges(new KpapyConfig()))->pendingFor($this->user->id);

        // The web profile view shows the device, the code and a deny form
        $html = html_entity_decode(AuthRoutes::pendingLogins($this->user->id, 'profile'));
        $this->assertStringContainsString('Phone', $html);
        $this->assertStringContainsString(chunk_split($pending[0]['code'], 3, ' '), $html);
        $this->assertStringContainsString('/profile/api-logins/' . $pending[0]['id'] . '/deny', $html);

        $this->assertTrue((new Challenges(new KpapyConfig()))->deny($pending[0]['id'], $this->user->id));
        $this->withBodyFormat('json')->post('api/v1/auth/token/verify', ['challenge' => $body['data']['challenge'], 'code' => $pending[0]['code']])->assertStatus(422);
    }

    public function testTokenScopesLimitTheOperations(): void
    {
        $token = (new TokenService())->create($this->user, 'Read only', ['notes.list', 'notes.show'])['token'];
        $auth  = ['Authorization' => 'Bearer ' . $token];

        $this->withHeaders($auth)->get('api/v1/notes')->assertStatus(200);
        $this->withHeaders($auth)->withBodyFormat('json')->post('api/v1/notes', ['title' => 'New'])->assertStatus(403);
        $this->assertSame(['notes.list', 'notes.show'], TokenService::cleanScopes(['notes.list', 'NOT VALID', 'notes.show']));
    }

    public function testTotpCodes(): void
    {
        $provider = new class () extends TotpProvider {
            protected function secretFor(object $user): ?string
            {
                return 'JBSWY3DPEHPK3PXP';
            }
        };

        // Vector de prova de l'RFC 6238 (secret "12345678901234567890", pas 1)
        $rfc = new TotpProvider();
        $this->assertSame('287082', $rfc->codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1));

        $challenges = new Challenges(new KpapyConfig());
        $code       = $provider->codeAt('JBSWY3DPEHPK3PXP', intdiv(time(), 30));

        $this->assertTrue($provider->isEnabledFor($this->user));
        $this->assertTrue($provider->verify($this->user, [], $code, $challenges));
        $this->assertFalse($provider->verify($this->user, [], '123456' === $code ? '654321' : '123456', $challenges));
    }

    public function testRateLimitAndCors(): void
    {
        $config                 = config('Kpapy');
        $config->rateLimitLogin = 2;
        $config->corsOrigins    = ['https://app.example.com'];

        $this->login('bad');
        $this->login('bad');
        [$status] = $this->login('bad');
        $this->assertSame(429, $status);

        $response = $this->withHeaders(['Origin' => 'https://app.example.com'])->get('api/v1/public-notes');
        $this->assertSame('https://app.example.com', $response->response()->getHeaderLine('Access-Control-Allow-Origin'));

        $response = $this->withHeaders(['Origin' => 'https://evil.example.com'])->get('api/v1/public-notes');
        $this->assertSame('', $response->response()->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public function testCustomLoginAndTokenControllers(): void
    {
        $routes = service('routes');
        $routes->resetRoutes();
        AuthRoutes::register($routes, 'api/v2', [], CustomLoginController::class, CustomTokenController::class);

        $this->assertSame('\\' . CustomLoginController::class . '::token', $routes->getRoutes('POST')['api/v2/auth/token']);
        $this->assertSame('\\' . CustomLoginController::class . '::refresh', $routes->getRoutes('POST')['api/v2/auth/token/refresh']);
        $this->assertSame('\\' . CustomTokenController::class . '::index', $routes->getRoutes('GET')['api/v2/me/tokens']);

        // From the configuration
        $config                  = config('Kpapy');
        $config->loginController = CustomLoginController::class;

        try {
            $routes->resetRoutes();
            AuthRoutes::register($routes, 'api/v3');
            $this->assertSame('\\' . CustomLoginController::class . '::verify', $routes->getRoutes('POST')['api/v3/auth/token/verify']);
            $this->assertSame('\\Kpapy\\Auth\\TokenController::index', $routes->getRoutes('GET')['api/v3/me/tokens']);
        } finally {
            $config->loginController = \Kpapy\Auth\LoginController::class;
        }

        $this->expectException(\InvalidArgumentException::class);
        AuthRoutes::register($routes, 'api/v4', [], \stdClass::class);
    }

    public function testManagingTokensNeedsTheTokensScope(): void
    {
        $service   = new TokenService();
        $limited   = $service->create($this->user, 'Limited', ['notes.list']);
        $manager   = $service->create($this->user, 'Manager', ['notes.list', 'tokens.manage']);
        $wildcard  = $service->create($this->user, 'Wildcard', ['tokens.*']);
        $unlimited = $service->create($this->user, 'Everything', ['*']);
        $as        = static fn (array $t): array => ['Authorization' => 'Bearer ' . $t['token']];

        $refused = $this->withHeaders($as($limited))->get('api/v1/me/tokens');
        $refused->assertStatus(403);
        $this->assertStringContainsString('tokens.manage', json_decode($refused->response()->getBody(), true)['detail']);
        $this->withHeaders($as($limited))->delete('api/v1/me/tokens/' . $manager['id'])->assertStatus(403);
        $this->withHeaders($as($limited))->get('api/v1/notes')->assertStatus(200);

        $this->withHeaders($as($manager))->get('api/v1/me/tokens')->assertStatus(200);
        $this->withHeaders($as($wildcard))->get('api/v1/me/tokens')->assertStatus(200);
        $this->withHeaders($as($unlimited))->get('api/v1/me/tokens')->assertStatus(200);
        $this->withHeaders($as($manager))->delete('api/v1/me/tokens/' . $limited['id'])->assertStatus(204);

        // Previous behaviour, for the projects that need it
        $config                      = config('Kpapy');
        $config->tokensScopeRequired = false;

        try {
            $other = $service->create($this->user, 'Other', ['notes.list']);
            $this->withHeaders($as($other))->get('api/v1/me/tokens')->assertStatus(200);
        } finally {
            $config->tokensScopeRequired = true;
        }
    }

    public function testTokenKindAndLastIpAddress(): void
    {
        $service  = new TokenService();
        $personal = $service->create($this->user, 'Personal', ['*'], null, ['kind' => 'personal']);
        $app      = $service->create($this->user, 'App', ['*']);

        $this->assertSame('personal', $personal['kind']);
        $this->assertNull($app['kind']);
        $this->assertSame('personal', $this->db->table('auth_identities')->where('id', $personal['id'])->get()->getRow()->secret2, 'stored in Shield\'s secret2 column');
        $this->assertSame([$personal['id']], array_column($service->list($this->user, 'personal'), 'id'));

        $events = [];
        \CodeIgniter\Events\Events::on('kpapy.token.used', static function (array $data) use (&$events): void {
            $events[] = $data;
        });

        // Without tracking: the event, but no last IP
        $this->withHeaders(['Authorization' => 'Bearer ' . $personal['token']])->get('api/v1/notes')->assertStatus(200);
        $this->assertSame($personal['id'], $events[0]['token_id']);
        $this->assertSame('0.0.0.0', $events[0]['ip']);
        $this->assertSame(0, $this->db->table('kpapy_token_usage')->countAllResults());

        $config                = config('Kpapy');
        $config->trackTokenIps = true;

        try {
            $this->withHeaders(['Authorization' => 'Bearer ' . $personal['token']])->get('api/v1/notes')->assertStatus(200);
            $list = json_decode($this->withHeaders(['Authorization' => 'Bearer ' . $personal['token']])->get('api/v1/me/tokens')->response()->getBody(), true)['data'];
            $byId = array_column($list, null, 'id');

            $this->assertSame('0.0.0.0', $byId[$personal['id']]['last_ip']);
            $this->assertSame('personal', $byId[$personal['id']]['kind']);
            $this->assertNull($byId[$app['id']]['last_ip']);

            // A refreshed token keeps its kind; a revoked one loses its usage row
            $refreshed = json_decode($this->withHeaders(['Authorization' => 'Bearer ' . $personal['token']])->post('api/v1/auth/token/refresh')->response()->getBody(), true)['data'];
            $this->assertSame(['personal'], array_column($service->list($this->user, 'personal'), 'kind'));
            $this->assertNotSame($personal['id'], $service->list($this->user, 'personal')[0]['id']);
            $this->assertNotEmpty($refreshed['token']);

            $this->withHeaders(['Authorization' => 'Bearer ' . $app['token']])->get('api/v1/notes')->assertStatus(200);
            $this->assertSame(1, $this->db->table('kpapy_token_usage')->where('token_id', $app['id'])->countAllResults());
            $this->assertTrue($service->revoke($this->user, $app['id']));
            $this->assertSame(0, $this->db->table('kpapy_token_usage')->where('token_id', $app['id'])->countAllResults());
        } finally {
            $config->trackTokenIps = false;
            \CodeIgniter\Events\Events::removeAllListeners('kpapy.token.used');
        }
    }

    private function verify(string $challenge, string $code): int
    {
        return $this->withBodyFormat('json')->post('api/v1/auth/token/verify', ['challenge' => $challenge, 'code' => $code])->response()->getStatusCode();
    }

    private function statusWith(string $token, string $path = 'api/v1/notes', string $method = 'get'): int
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $token])->{$method}($path)->response()->getStatusCode();
    }

    private function config(string $name, mixed $value): void
    {
        config('Kpapy')->{$name} = $value;
    }

    public function testADeactivatedAccountLosesTheApi(): void
    {
        $token = (new TokenService())->create($this->user, 'App')['token'];
        [, $body] = $this->login();
        $this->assertSame(200, $this->statusWith($token));

        $this->db->table('users')->where('id', $this->user->id)->update(['active' => 0]);
        $this->assertSame(401, $this->statusWith($token));
        $this->assertSame(401, $this->statusWith($token, 'api/v1/auth/token/refresh', 'post'));
        $this->assertSame(422, $this->verify($body['data']['challenge'], '000000'), 'nor finish a sign-in');
        $this->assertSame(403, $this->login()[0]);

        $this->config('requireActiveUser', false);
        $this->assertSame(200, $this->statusWith($token));
        $this->config('requireActiveUser', true);
    }

    public function testInvalidScopesNeverGiveEveryScope(): void
    {
        foreach ([[], ['notes:list'], ['notes.list', 'x y'], 'notes.list', [3], [['notes.list']]] as $scopes) {
            [$status, $body] = $this->login('Secret-123-pass', $scopes);
            $this->assertSame([422, 'validation'], [$status, $body['code']], json_encode($scopes));
            service('throttler')->remove('kpapy-ip' . md5('0.0.0.0') . '-login');
            service('throttler')->remove('kpapy-login-' . md5('ana@example.com'));
        }

        $this->assertSame(202, $this->login('Secret-123-pass', ['notes.list'])[0]);

        // A token without scopes can do nothing, and neither can the one that renews it
        $empty = $this->user->generateAccessToken('Empty', [])->raw_token;
        $this->assertSame(403, $this->statusWith($empty));
        $renewed = json_decode($this->withHeaders(['Authorization' => 'Bearer ' . $empty])->post('api/v1/auth/token/refresh')->response()->getBody(), true)['data'];
        $this->assertSame([], $renewed['scopes']);
        $this->assertSame(403, $this->statusWith($renewed['token']));
    }

    public function testWrongCodesCountForTheUserWhateverTheChallenge(): void
    {
        $this->config('codeAttemptsPerUser', 7);
        $challenges = new Challenges(config('Kpapy'));
        $ids        = [];

        for ($i = 0; $i < 3; $i++) {
            $ids[] = $challenges->create($this->user->id, 'web', 'Phone', '192.0.2.1', [])['id'];
            $code  = $challenges->issueCode($ids[$i], true);
        }

        $answers = [];

        foreach ([0, 0, 0, 0, 0, 0, 1, 1, 1] as $i) {
            service('throttler')->remove('kpapy-ip' . md5('0.0.0.0') . '-login');
            $answers[] = $this->verify($ids[$i], 'wrong');
        }

        $this->assertSame([422, 422, 422, 422, 422, 422, 422, 422, 429], $answers, 'five of the first challenge, which closes; two of the second');
        $this->assertSame(429, $this->verify($ids[2], $code), 'not even the right one');
        $this->assertSame(429, $this->login()[0], 'and the right password does not start again');
        $this->config('codeAttemptsPerUser', 10);
        $this->assertSame(201, $this->verify($ids[2], $code));
        $this->assertSame(422, $this->verify($ids[2], $code));
        $this->assertFalse($challenges->complete($ids[2]), 'only one request gets the token');
    }

    public function testAttemptsAreReservedBeforeTheCodeIsChecked(): void
    {
        $challenges = new Challenges(new KpapyConfig());
        $id         = $challenges->create($this->user->id, 'web', 'Phone', '192.0.2.1', [])['id'];

        $this->assertSame([true, true, true, true, true, false], array_map(static fn (): bool => $challenges->attempt($id), range(1, 6)));
        $this->assertFalse($challenges->closeIfExhausted($id));
        $this->assertNull($challenges->find($id));

        $other = $challenges->create($this->user->id, 'web', 'Phone', '192.0.2.1', [])['id'];
        $this->assertSame([true, true, true, true, false, false], array_map(static fn (): bool => $challenges->fail($other), range(1, 6)));
    }

    public function testUnknownTokensAreLimitedAndTheOthersAreNot(): void
    {
        $this->config('rateLimitFailures', 5);
        service('throttler')->remove('kpapy-failed-' . md5('0.0.0.0'));
        $token  = (new TokenService())->create($this->user, 'App')['token'];
        $answer = array_map(fn (int $i): int => $this->statusWith('guess-' . $i), range(1, 8));

        $this->assertSame([401, 401, 401, 401, 401, 429, 429, 429], $answer);
        $this->assertSame(5, $this->db->table('auth_token_logins')->where('success', 0)->countAllResults());
        $this->assertSame(200, $this->statusWith($token));
        $this->config('rateLimitFailures', 30);
    }

    public function testRenewedTokensKeepTheirLifetimeAndHaveAMaximumAge(): void
    {
        $events = [];
        \CodeIgniter\Events\Events::on('kpapy.auth.refreshed', static function (array $data) use (&$events): void {
            $events[] = $data['previous_token_id'];
        });
        $refresh = fn (string $token): array => json_decode($this->withHeaders(['Authorization' => 'Bearer ' . $token])->post('api/v1/auth/token/refresh')->response()->getBody(), true);
        $short   = (new TokenService())->create($this->user, 'Short', ['*'], 60);
        $new     = $refresh($short['token'])['data'];
        $this->assertEqualsWithDelta(time() + 60, strtotime($new['expires_at']), 3, 'not the 30 days of a new sign-in');
        $this->assertSame([$short['id']], $events);

        $this->config('tokenMaxAge', 3600);
        $token = (new TokenService())->create($this->user, 'App');
        $this->db->table('auth_identities')->where('id', $token['id'])->update(['created_at' => date('Y-m-d H:i:s', time() - 3500)]);
        $second = $refresh($token['token'])['data'];
        $this->assertEqualsWithDelta(time() + 100, strtotime($second['expires_at']), 3);
        $id = $this->db->table('auth_identities')->select('id')->where('name', 'App')->get()->getRowArray()['id'];
        $this->db->table('kpapy_token_sessions')->where('token_id', $id)->update(['signed_in_at' => date('Y-m-d H:i:s', time() - 3700)]);
        $this->assertSame('unauthorized', $refresh($second['token'])['code'], 'the renewed one remembers when the session began');
        $this->config('tokenMaxAge', 0);
    }

    public function testHmacTokensAlsoFollowTheAccount(): void
    {
        config('AuthToken')->hmacEncryptionKeys = ['k1' => ['key' => str_repeat('k', 32)]];
        $token  = $this->user->generateHmacToken('Server', ['notes.list']);
        $routes = service('routes');
        Resource::routes($routes, 'api/v1/hmac-notes', static fn () => (new Resource())->setTable('kp_notes')->setResource('notes')->render(), ['filter' => 'kpapy:hmac']);
        $header = ['Authorization' => 'HMAC-SHA256 ' . $token->secret . ':' . hash_hmac('sha256', '', $token->rawSecretKey ?? '')];
        $this->withHeaders($header)->get('api/v1/hmac-notes')->assertStatus(200);
        $this->db->table('users')->where('id', $this->user->id)->update(['active' => 0]);
        $this->withHeaders($header)->get('api/v1/hmac-notes')->assertStatus(401);
    }
}

final class CustomLoginController extends \Kpapy\Auth\LoginController
{
}

final class CustomTokenController extends \Kpapy\Auth\TokenController
{
}
