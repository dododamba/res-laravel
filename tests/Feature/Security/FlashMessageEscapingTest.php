<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * UX-020 — les messages flash du layout back-office sont échappés (XSS réfléchi/stocké).
 */
class FlashMessageEscapingTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSecurityActors;

    public function test_les_messages_flash_sont_echappes(): void
    {
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');
        $payload = '<script>alert("TEST_xss")</script>';

        foreach (['success', 'error', 'warning', 'info'] as $type) {
            $response = $this->actingAs($admin)
                ->withSession([$type => $payload])
                ->get(route('recensement.index'));

            $response->assertOk();
            $this->assertStringNotContainsString($payload, $response->getContent(), $type);
            $this->assertStringContainsString('&lt;script&gt;alert(&quot;TEST_xss&quot;)&lt;/script&gt;', $response->getContent(), $type);
        }
    }
}
