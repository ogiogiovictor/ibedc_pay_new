<?php

namespace Tests\Unit;

use App\Mail\PinMail;
use App\Models\CustomerAccount;
use App\Models\User;
use App\Services\PinService;
use Tests\TestCase;

/**
 * Uses unsaved models and the array cache (see phpunit.xml), so it never touches the database.
 */
class PinServiceTest extends TestCase
{
    private PinService $pins;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pins = new PinService();
    }

    private function user(int $id = 1): User
    {
        $user = new User(['name' => 'Test User', 'email' => "user{$id}@example.com"]);
        $user->id = $id;

        return $user;
    }

    public function test_issued_pin_is_six_digits_and_verifies(): void
    {
        $user = $this->user();
        $pin = $this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);

        $this->assertMatchesRegularExpression('/^\d{6}$/', $pin);
        $this->assertTrue($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin));
    }

    public function test_pin_is_not_stored_on_the_user(): void
    {
        $user = $this->user();
        $pin = $this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);

        $this->assertNotEquals($pin, $user->pin);
    }

    public function test_consumed_pin_cannot_be_reused(): void
    {
        $user = $this->user();
        $pin = $this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);

        $this->assertTrue($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin));
        $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin));
    }

    public function test_unconsumed_pin_can_be_checked_again(): void
    {
        $user = $this->user();
        $pin = $this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);

        $this->assertTrue($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin, false));
        $this->assertTrue($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin));
    }

    public function test_pin_expires_after_fifteen_minutes(): void
    {
        $user = $this->user();
        $pin = $this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);

        $this->travel(16)->minutes();

        $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin));
    }

    public function test_pin_is_destroyed_after_five_wrong_attempts(): void
    {
        $user = $this->user();
        $pin = $this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);
        $wrong = $pin === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $wrong));
        }

        // Even the correct PIN no longer works.
        $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin));
    }

    public function test_wrong_attempts_below_the_limit_do_not_lock(): void
    {
        $user = $this->user();
        $pin = $this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);
        $wrong = $pin === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 4; $i++) {
            $this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $wrong);
        }

        $this->assertTrue($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin));
    }

    public function test_new_pin_replaces_the_old_one(): void
    {
        $user = $this->user();
        $first = $this->pins->issue($user, PinService::PURPOSE_REGISTRATION);
        do {
            $second = $this->pins->issue($user, PinService::PURPOSE_REGISTRATION);
        } while ($second === $first);

        $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_REGISTRATION, $first, false));
        $this->assertTrue($this->pins->verify($user, PinService::PURPOSE_REGISTRATION, $second));
    }

    public function test_issuing_is_limited_to_five_per_hour(): void
    {
        $user = $this->user();

        for ($i = 0; $i < 5; $i++) {
            $this->assertNotNull($this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET));
        }

        $this->assertNull($this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET));
    }

    public function test_pins_are_scoped_by_purpose(): void
    {
        $user = $this->user();
        $pin = $this->pins->issue($user, PinService::PURPOSE_BALANCE);

        $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $pin));
        $this->assertTrue($this->pins->verify($user, PinService::PURPOSE_BALANCE, $pin));
    }

    public function test_pins_are_scoped_by_user_and_model_type(): void
    {
        $user = $this->user(7);
        $otherUser = $this->user(8);
        $customer = new CustomerAccount();
        $customer->id = 7;

        $pin = $this->pins->issue($user, PinService::PURPOSE_BALANCE);

        $this->assertFalse($this->pins->verify($otherUser, PinService::PURPOSE_BALANCE, $pin));
        $this->assertFalse($this->pins->verify($customer, PinService::PURPOSE_BALANCE, $pin));
    }

    public function test_staff_upload_code_is_scoped_to_the_email(): void
    {
        $owner = new \App\Models\OustsourceEmail(['EMAIL_ADDRESS' => 'jane.doe@ibedc.com']);
        $sameOwner = new \App\Models\OustsourceEmail(['EMAIL_ADDRESS' => 'jane.doe@ibedc.com']);
        $someoneElse = new \App\Models\OustsourceEmail(['EMAIL_ADDRESS' => 'john.doe@ibedc.com']);

        $code = $this->pins->issue($owner, PinService::PURPOSE_STAFF_UPLOAD);

        $this->assertFalse($this->pins->verify($someoneElse, PinService::PURPOSE_STAFF_UPLOAD, $code, false));
        $this->assertTrue($this->pins->verify($sameOwner, PinService::PURPOSE_STAFF_UPLOAD, $code, false));
    }

    public function test_empty_or_non_scalar_input_is_rejected(): void
    {
        $user = $this->user();
        $this->pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);

        $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, ''));
        $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, null));
        $this->assertFalse($this->pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, ['123456']));
    }

    public function test_pin_email_shows_the_issued_pin_not_the_database_column(): void
    {
        $user = $this->user();
        $user->pin = PinService::PENDING_MARKER;

        $html = (new PinMail($user, '482913'))->render();

        $this->assertStringContainsString('482913', $html);
    }
}
