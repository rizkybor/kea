<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class AuthSecurityTest extends TestCase
{
    use BuildsCatalog, RefreshDatabase;

    public function test_guest_api_request_without_json_accept_header_gets_401(): void
    {
        $this->get('/api/v1/me', ['Accept' => '*/*'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_spoofed_forwarded_for_from_untrusted_client_does_not_bypass_login_limit(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/auth/login', ['email' => "orang{$attempt}@contoh.id", 'password' => 'salah'], ['X-Forwarded-For' => "198.51.100.{$attempt}"])
                ->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'orang6@contoh.id', 'password' => 'salah'], ['X-Forwarded-For' => '198.51.100.6'])
            ->assertTooManyRequests();
    }

    public function test_forwarded_for_from_trusted_proxy_is_used_as_client_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        foreach (range(1, 6) as $attempt) {
            $this->postJson('/api/v1/auth/login', ['email' => "orang{$attempt}@contoh.id", 'password' => 'salah'], ['X-Forwarded-For' => "198.51.100.{$attempt}"])
                ->assertUnprocessable();
        }
    }

    public function test_login_attempts_on_one_email_are_limited_across_ips(): void
    {
        $user = $this->user();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'salah'], ['X-Forwarded-For' => "198.51.100.{$attempt}"])
                ->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', ['email' => strtoupper($user->email), 'password' => 'salah'], ['X-Forwarded-For' => '198.51.100.6'])
            ->assertTooManyRequests();
    }
}
