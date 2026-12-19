<?php

namespace Tests\Feature;

use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

#[Group('sqlite-only')]
class HttpIntegrationTest extends TestCase
{
    /** @var list<Process> */
    private array $servers = [];

    private function withDatabase(callable $test): void
    {
        $database = storage_path('framework/testing-http-'.Str::uuid().'.sqlite');
        touch($database);
        $environment = [
            'APP_CONFIG_CACHE' => $database.'.config.php', 'APP_ENV' => 'local', 'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '',
            'SESSION_DRIVER' => 'database', 'CACHE_STORE' => 'database', 'LOG_CHANNEL' => 'null',
            'SESSION_SECURE_COOKIE' => 'false', 'SESSION_DOMAIN' => '',
        ];

        try {
            $migration = new Process([PHP_BINARY, 'artisan', 'migrate', '--seed', '--force', '--no-interaction'], base_path(), $environment);
            $migration->setTimeout(60);
            $migration->mustRun();
            config(['database.connections.http_smoke' => ['driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => true]]);
            $test($this->createStaff('Red Cross Administrator'), $environment);
        } finally {
            foreach ($this->servers as $server) {
                $server->stop(2);
            }
            DB::purge('http_smoke');
            if (is_file($database)) {
                unlink($database);
            }
        }
    }

    private function createStaff(string $role): User
    {
        $roleId = DB::connection('http_smoke')->table('roles')->where('name', $role)->value('id');
        $user = User::factory()->make(['role_id' => $roleId, 'active' => true]);
        $user->setConnection('http_smoke')->save();

        return $user;
    }

    private function startServer(array $environment, HandlerStack $handler): Client
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process([PHP_BINARY, '-S', $address, base_path('server.php')], public_path(), $environment);
        $server->disableOutput();
        $server->start();
        $this->servers[] = $server;
        $jar = new CookieJar;
        $client = new Client(['base_uri' => 'http://'.$address, 'handler' => $handler, 'cookies' => $jar, 'http_errors' => false, 'timeout' => 5, 'headers' => ['Accept' => 'application/json']]);

        $ready = false;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            try {
                $ready = $client->get('/api/v1/health')->getStatusCode() === 200;
            } catch (ConnectException) {
                usleep(100000);
            }

            if ($ready) {
                break;
            }
        }

        $this->assertTrue($ready, 'Isolated HTTP test server did not become ready.');
        $this->assertTrue($server->isRunning());

        return $client;
    }

    public function test_concurrent_registration_corrections_and_donation_references(): void
    {
        $this->withDatabase(function (User $admin, array $environment): void {
            // Share a multi handler so both requests are in flight before either response is awaited.
            $handler = HandlerStack::create(new CurlMultiHandler);
            $first = $this->startServer($environment, $handler);
            $second = $this->startServer($environment, $handler);
            $left = $this->signIn($first, $admin);
            $right = $this->signIn($second, $admin);
            $key = (string) Str::uuid();
            $input = ['name' => 'Fictional concurrent registration', 'blood_type' => 'B+', 'municipality' => 'Initial area'];
            $register = fn (Client $client, string $token) => $client->postAsync('/api/v1/donors', [
                'headers' => ['X-XSRF-TOKEN' => $token, 'Idempotency-Key' => $key], 'json' => $input,
            ]);
            $responses = Utils::unwrap([$register($first, $left()), $register($second, $right())]);
            $this->assertEqualsCanonicalizing([201, 200], array_map(fn ($r) => $r->getStatusCode(), $responses));
            $id = json_decode((string) $responses[0]->getBody(), true)['data']['id'];
            $this->assertSame($id, json_decode((string) $responses[1]->getBody(), true)['data']['id']);
            $db = DB::connection('http_smoke');
            $this->assertSame(1, $db->table('donors')->count());
            $this->assertSame(1, $db->table('audit_logs')->where('action', 'donor.created')->where('subject_id', $id)->count());

            $staff = $this->createStaff('Red Cross Personnel');
            $this->assertSame(204, $second->post('/api/v1/auth/logout', ['headers' => ['X-XSRF-TOKEN' => $right()]])->getStatusCode());
            $right = $this->signIn($second, $staff);
            $path = '/api/v1/donors/'.$id;
            $this->assertSame(404, $second->get($path)->getStatusCode());
            $assignment = ['user_id' => $staff->id, 'version' => 0, 'clinical_permissions' => [], 'reason' => 'Fictional shared assignment'];
            $this->assertSame(200, $first->put('/api/v1/assignments/'.$id, ['headers' => ['X-XSRF-TOKEN' => $left()], 'json' => $assignment])->getStatusCode());

            for ($version = 1; $version <= 5; $version++) {
                $correct = fn (Client $client, string $token, string $area) => $client->patchAsync($path, [
                    'headers' => ['X-XSRF-TOKEN' => $token],
                    'json' => [...$input, 'municipality' => $area, 'version' => $version, 'reason' => 'Fictional concurrent edit'],
                ]);
                $responses = Utils::unwrap([
                    $correct($first, $left(), 'First area '.$version),
                    $correct($second, $right(), 'Second area '.$version),
                ]);
                $statuses = array_map(fn ($r) => $r->getStatusCode(), $responses);
                $this->assertEqualsCanonicalizing([200, 409], $statuses);
                $firstWon = $statuses[0] === 200;
                $saved = $db->table('donors')->where('id', $id)->first();
                $this->assertSame($version + 1, $saved->version);
                $this->assertSame(($firstWon ? 'First area ' : 'Second area ').$version, $saved->municipality);
                $this->assertSame($firstWon ? $admin->id : $staff->id, $saved->updated_by);
                $audit = $db->table('audit_logs')->where('subject_id', $id)->where('action', 'donor.corrected');
                $this->assertSame($version, $audit->count());
                $this->assertSame($saved->updated_by, $audit->where('request_id', $responses[$firstWon ? 0 : 1]->getHeaderLine('X-Request-ID'))->value('actor_id'));
            }

            $donate = fn (Client $client, string $token) => $client->postAsync($path.'/donations', [
                'headers' => ['X-XSRF-TOKEN' => $token, 'Idempotency-Key' => (string) Str::uuid()],
                'json' => ['reference' => 'HTTP-SHARED-EVENT', 'donated_on' => now('Asia/Manila')->toDateString(), 'location' => 'Fictional collection'],
            ]);
            $responses = Utils::unwrap([$donate($first, $left()), $donate($second, $right())]);
            $this->assertEqualsCanonicalizing([201, 409], array_map(fn ($r) => $r->getStatusCode(), $responses));
            $this->assertSame(1, $db->table('donations')->where('donor_id', $id)->count());
            $this->assertSame(1, $db->table('audit_logs')->where('action', 'donation.created')->count());
            $this->assertSame(1, json_decode((string) $second->get($path)->getBody(), true)['data']['donation_count']);
        });
    }

    private function signIn(Client $client, User $staff): callable
    {
        $this->assertSame(204, $client->get('/sanctum/csrf-cookie')->getStatusCode());
        $token = fn (): string => rawurldecode($client->getConfig('cookies')->getCookieByName('XSRF-TOKEN')->getValue());
        $response = $client->post('/api/v1/auth/login', [
            'headers' => ['X-XSRF-TOKEN' => $token()], 'json' => ['email' => $staff->email, 'password' => 'password'],
        ]);
        $this->assertSame(200, $response->getStatusCode());

        return $token;
    }

    public function test_real_http_session_csrf_persistence_and_frontend_assets(): void
    {
        $this->withDatabase(function (User $user, array $environment): void {
            $email = $user->email;
            $client = $this->startServer($environment, HandlerStack::create());
            $jar = $client->getConfig('cookies');
            $home = $client->get('/');
            $this->assertSame(200, $home->getStatusCode());
            $this->assertStringContainsString('href="/availability"', (string) $home->getBody());
            $this->assertSame(404, $client->get('/src/model.js')->getStatusCode());
            $this->assertSame(404, $client->get('/src/data.js')->getStatusCode());
            $this->assertSame(401, $client->get('/api/v1/forecasts/releases')->getStatusCode());
            $asset = $client->get('/src/api.js');
            $this->assertSame(200, $asset->getStatusCode());
            $this->assertSame('text/javascript; charset=utf-8', $asset->getHeaderLine('Content-Type'));
            $this->assertSame('', $asset->getHeaderLine('Set-Cookie'));
            $this->assertSame('', $asset->getHeaderLine('X-Request-ID'));
            $this->assertSame('public, max-age=0, must-revalidate', $asset->getHeaderLine('Cache-Control'));
            $etag = $asset->getHeaderLine('ETag');
            $this->assertSame('"'.hash_file('sha256', base_path('../frontend/src/api.js')).'"', $etag);
            $cached = $client->get('/src/api.js', ['headers' => ['If-None-Match' => $etag]]);
            $this->assertSame(304, $cached->getStatusCode());
            $this->assertSame('', (string) $cached->getBody());
            $this->assertSame('', $cached->getHeaderLine('Set-Cookie'));
            $this->assertSame(200, $client->get('/src/api.js', ['headers' => ['If-None-Match' => '"old-content"']])->getStatusCode());
            $head = $client->head('/src/api.js');
            $this->assertSame(200, $head->getStatusCode());
            $this->assertSame('', (string) $head->getBody());
            $this->assertSame($etag, $head->getHeaderLine('ETag'));
            foreach (['/.env', '/backend/database/database.sqlite', '/src/missing.js', '/css/%2e%2e%2fREADME.md'] as $privatePath) {
                $this->assertSame(404, $client->get($privatePath)->getStatusCode());
            }
            $this->assertSame(401, $client->get('/api/v1/me')->getStatusCode());
            $this->assertSame(419, $client->post('/api/v1/auth/login', ['json' => ['email' => $email, 'password' => 'password']])->getStatusCode());
            $this->assertSame(204, $client->get('/sanctum/csrf-cookie')->getStatusCode());
            $token = fn (): string => rawurldecode($jar->getCookieByName('XSRF-TOKEN')->getValue());
            $signedIn = $client->post('/api/v1/auth/login', ['headers' => ['X-XSRF-TOKEN' => $token()], 'json' => ['email' => $email, 'password' => 'password']]);
            $this->assertSame(200, $signedIn->getStatusCode());
            $this->assertNotNull($jar->getCookieByName('blood_repository_session'));

            $key = (string) Str::uuid();
            $body = ['name' => 'HTTP Fictional Donor', 'blood_type' => 'B+', 'municipality' => 'Digos City'];
            $created = $client->post('/api/v1/donors', ['headers' => ['X-XSRF-TOKEN' => $token(), 'Idempotency-Key' => $key], 'json' => $body]);
            $this->assertSame(201, $created->getStatusCode());
            $id = json_decode((string) $created->getBody(), true)['data']['id'];
            $retrieved = $client->get('/api/v1/donors/'.$id);
            $this->assertSame('HTTP Fictional Donor', json_decode((string) $retrieved->getBody(), true)['data']['name']);
            $this->assertSame(1, DB::connection('http_smoke')->table('donors')->count());
            $this->assertSame(1, DB::connection('http_smoke')->table('audit_logs')->where('action', 'donor.created')->count());
            $donation = $client->post('/api/v1/donors/'.$id.'/donations', ['headers' => ['X-XSRF-TOKEN' => $token(), 'Idempotency-Key' => (string) Str::uuid()], 'json' => ['reference' => 'HTTP-QA-EVENT', 'donated_on' => now('Asia/Manila')->toDateString(), 'location' => 'Fictional collection']]);
            $this->assertSame(201, $donation->getStatusCode());
            $bag = $client->post('/api/v1/inventory', ['headers' => ['X-XSRF-TOKEN' => $token(), 'Idempotency-Key' => (string) Str::uuid()], 'json' => ['reference' => 'HTTP-QA-BAG', 'blood_type' => 'B+', 'component' => 'QA Component', 'location' => 'QA Store', 'collected_at' => now()->toISOString(), 'expires_at' => now()->addDay()->toISOString(), 'reason' => 'Fictional stock record']]);
            $this->assertSame(201, $bag->getStatusCode());
            $bagId = json_decode((string) $bag->getBody(), true)['data']['id'];
            $sourceBody = ['version' => 1, 'donation_reference' => 'HTTP-QA-EVENT', 'reason' => 'Fictional source link'];
            $this->assertSame(419, $client->post('/api/v1/inventory/'.$bagId.'/source', ['json' => $sourceBody])->getStatusCode());
            $this->assertSame(200, $client->post('/api/v1/inventory/'.$bagId.'/source', ['headers' => ['X-XSRF-TOKEN' => $token()], 'json' => $sourceBody])->getStatusCode());
            $this->assertSame(200, $client->post('/api/v1/inventory/'.$bagId.'/transitions', ['headers' => ['X-XSRF-TOKEN' => $token()], 'json' => ['version' => 2, 'action' => 'verify', 'verification_confirmed' => true, 'reason' => 'Fictional verification']])->getStatusCode());
            $publication = $client->post('/api/v1/publications', ['headers' => ['X-XSRF-TOKEN' => $token(), 'Idempotency-Key' => (string) Str::uuid()], 'json' => ['location' => 'QA Store', 'public_label' => 'QA Public Center', 'valid_minutes' => 15, 'confirmed' => true, 'reason' => 'Fictional public snapshot']]);
            $this->assertSame(201, $publication->getStatusCode());
            $publicClient = new Client(['base_uri' => $client->getConfig('base_uri'), 'http_errors' => false, 'timeout' => 5]);
            $public = json_decode((string) $publicClient->get('/api/v1/public/availability')->getBody(), true);
            $this->assertSame(1, $public['data'][0]['units']);
            $this->assertEqualsCanonicalizing(['blood_type', 'component', 'location', 'units'], array_keys($public['data'][0]));
            $this->assertSame(200, $client->get('/availability')->getStatusCode());
            $this->assertSame(200, $client->get('/recovery')->getStatusCode());
            $this->assertSame(200, $client->get('/src/availability.js')->getStatusCode());
            $this->assertSame(200, $client->get('/api/v1/reports/inventory')->getStatusCode());
            $this->assertSame(403, $client->get('/api/v1/staff')->getStatusCode());
            $history = $client->get('/api/v1/donors/'.$id.'/donations');
            $this->assertSame(1, json_decode((string) $history->getBody(), true)['completed_count']);
            $grant = $client->put('/api/v1/assignments/'.$id, ['headers' => ['X-XSRF-TOKEN' => $token()], 'json' => ['user_id' => $user->id, 'version' => 1, 'clinical_permissions' => ['screening.read', 'screening.write'], 'reason' => 'Fictional HTTP permission test']]);
            $this->assertSame(200, $grant->getStatusCode());
            $clinical = $client->post('/api/v1/donors/'.$id.'/clinical/screening', ['headers' => ['X-XSRF-TOKEN' => $token(), 'Idempotency-Key' => (string) Str::uuid()], 'json' => ['source_reference' => 'HTTP-QA-SOURCE', 'observed_at' => now()->subMinute()->toISOString(), 'payload' => ['decision' => 'recorded', 'notes' => 'Fictional private HTTP note']]]);
            $this->assertSame(201, $clinical->getStatusCode());
            $this->assertStringNotContainsString('Fictional private HTTP note', DB::connection('http_smoke')->table('clinical_entries')->value('payload'));
            $this->assertSame(403, $client->get('/api/v1/backups')->getStatusCode());
            $this->assertSame(200, $client->get('/workspace')->getStatusCode());
            $this->assertStringContainsString('src/connected.js', (string) $client->get('/workspace')->getBody());
            $this->assertStringContainsString('--navy', (string) $client->get('/css/styles.css')->getBody());
            $this->assertSame(200, $client->get('/assets/images/Logo%20-%20Primary.png')->getStatusCode());
            $this->assertSame(204, $client->post('/api/v1/auth/logout', ['headers' => ['X-XSRF-TOKEN' => $token()]])->getStatusCode());
            $this->assertSame(401, $client->get('/api/v1/donors')->getStatusCode());
        });
    }
}
