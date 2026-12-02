<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/**
 * The /api-docs page must only be visible to the emails in config/api_docs.php.
 * Uses unsaved users only, so it never touches the database.
 */
class ApiDocsAccessTest extends TestCase
{
    private function user(string $email): User
    {
        $user = new User();
        $user->forceFill(['id' => 999999, 'name' => 'Test', 'email' => $email]);
        $user->exists = true;

        return $user;
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/api-docs')->assertRedirect('/login');
    }

    public function test_allowed_users_can_view_docs(): void
    {
        foreach (['victor.ogiogio@ibedc.com', 'Tolulope.Oladejo@ibedc.com'] as $email) {
            $this->actingAs($this->user($email))
                ->get('/api-docs')
                ->assertOk()
                ->assertSee('IBEDC Pay API documentation')
                ->assertSee('/V3_OUTRIBD_iOAUTH_markedxMONITOR/authenticate')
                ->assertSee('/V4IBEDC_new_account_setup_sync/initiate/register-customer');
        }
    }

    public function test_other_users_are_forbidden(): void
    {
        $this->actingAs($this->user('someone.else@ibedc.com'))
            ->get('/api-docs')
            ->assertForbidden();
    }
}
