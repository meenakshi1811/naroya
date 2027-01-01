<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Refunds move real money, so only a logged-in admin may ask for one. */
class RefundAccessTest extends TestCase
{
    public function test_there_is_no_public_refund_api(): void
    {
        Http::fake();

        $this->postJson('/api/refund', ['payment_id' => 1])->assertMethodNotAllowed(); // 405: only the web page fallback (GET) matches

        Http::assertNothingSent();
    }

    public function test_the_admin_refund_needs_an_admin_login(): void
    {
        Http::fake();

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->postJson('/admin/refund', ['payment_id' => 1])
            ->assertUnauthorized();

        Http::assertNothingSent();
    }
}
