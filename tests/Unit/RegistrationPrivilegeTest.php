<?php

namespace Tests\Unit;

use App\Http\Requests\RegisterRequest;
use App\Models\User;
use Tests\TestCase;

/**
 * Guards against self-registration choosing its own role, status or staff location.
 * Uses unsaved models only, so it never touches the database.
 */
class RegistrationPrivilegeTest extends TestCase
{
    public function test_role_status_and_pin_cannot_be_mass_assigned(): void
    {
        $user = new User([
            'name' => 'Attacker',
            'email' => 'attacker@example.com',
            'authority' => 'super_admin',
            'status' => '1',
            'pin' => '123456',
        ]);

        $this->assertSame('Attacker', $user->name);
        $this->assertNull($user->authority);
        $this->assertNull($user->status);
        $this->assertNull($user->pin);
    }

    public function test_trusted_code_can_still_set_role_explicitly(): void
    {
        $user = (new User())->forceFill(['authority' => 'dtm', 'status' => '1']);

        $this->assertSame('dtm', $user->authority);
        $this->assertSame('1', $user->status);
    }

    public function test_public_registration_does_not_accept_role_or_staff_location(): void
    {
        $rules = (new RegisterRequest())->rules();

        foreach (['authority', 'status', 'pin', 'region', 'business_hub', 'sc', 'agency'] as $field) {
            $this->assertArrayNotHasKey($field, $rules, "Public registration must not accept '{$field}'");
        }
    }
}
