<?php

namespace Tests;

use App\Models\Role;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;

class LocalRecoveryMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_use_a_reset_link_delivered_over_local_smtp(): void
    {
        $binary = base_path('../.tools/mailpit-1.34.1/mailpit.exe');
        $this->assertFileExists($binary, 'Install Mailpit as described in docs/backend/OPERATIONS.md.');
        $smtp = random_int(22000, 31999);
        $http = random_int(32000, 41999);
        $environment = [];
        foreach (array_keys(getenv()) as $key) {
            if (str_starts_with(strtoupper($key), 'MP_')) {
                $environment[$key] = false;
            }
        }
        $mailbox = tempnam(sys_get_temp_dir(), 'repo-mail-');
        $this->assertIsString($mailbox);
        $inbox = new Process([$binary, '--listen', '127.0.0.1:'.$http, '--smtp', '127.0.0.1:'.$smtp, '--database', $mailbox, '--smtp-allowed-recipients', '^recovery@example\.test$'], null, $environment);
        $inbox->disableOutput();
        try {
            $inbox->start();
            $client = new Client(['base_uri' => 'http://127.0.0.1:'.$http, 'timeout' => 2, 'proxy' => '']);
            $ready = false;
            for ($attempt = 0; $attempt < 50 && $inbox->isRunning(); $attempt++) {
                try {
                    $ready = $client->get('/readyz')->getStatusCode() === 200;
                    break;
                } catch (ConnectException) {
                    usleep(100000);
                }
            }
            $this->assertTrue($ready && $inbox->isRunning(), 'Private test inbox failed to start.');
            config([
                'app.url' => 'http://127.0.0.1:8000',
                'mail.default' => 'local_capture',
                'mail.mailers.local_capture' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $smtp, 'timeout' => 3],
                'mail.from.address' => 'repository@example.test',
                'repository.password_reset_email' => true,
            ]);
            $role = Role::firstOrCreate(['name' => 'Report Viewer']);
            $user = User::factory()->create(['role_id' => $role->id, 'active' => true, 'email' => 'recovery@example.test']);
            $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();
            $list = json_decode((string) $client->get('/api/v1/messages')->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertCount(1, $list['messages']);
            $message = json_decode((string) $client->get('/api/v1/message/'.$list['messages'][0]['ID'])->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($user->email, $message['To'][0]['Address']);
            preg_match('~http://127\.0\.0\.1:8000/recovery#token=([a-zA-Z0-9]+)&email=([^"\\s<]+)~', html_entity_decode($message['HTML']), $link);
            $this->assertTrue(isset($link[2]) && rawurldecode($link[2]) === $user->email, 'Expected a reset link for the fictional account.');
            $page = $this->get(parse_url($link[0], PHP_URL_PATH))->assertOk();
            $this->assertFileEquals(base_path('../frontend/recovery.html'), $page->baseResponse->getFile()->getPathname());
            $password = 'Fictional-Recovery8!';
            $body = ['token' => $link[1], 'email' => $user->email, 'password' => $password, 'password_confirmation' => $password];
            $this->postJson('/api/v1/auth/reset-password', $body)->assertOk();
            $this->assertTrue(Hash::check($password, $user->fresh()->password));
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $password])->assertOk();
            $this->assertAuthenticatedAs($user, 'web');
            $this->getJson('/api/v1/me')->assertOk();
            $this->postJson('/api/v1/auth/logout')->assertNoContent();
            $this->app['auth']->forgetGuards();
            $this->postJson('/api/v1/auth/reset-password', $body)->assertUnprocessable()->assertJsonValidationErrors('token');
        } finally {
            $inbox->stop();
            foreach ([$mailbox, $mailbox.'.db', $mailbox.'-wal', $mailbox.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
