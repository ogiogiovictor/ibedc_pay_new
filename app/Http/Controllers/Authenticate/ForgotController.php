<?php

namespace App\Http\Controllers\Authenticate;

use Illuminate\Http\Request;
use App\Models\User;
use Symfony\Component\HttpFoundation\Response;
use App\Http\Controllers\BaseAPIController;
use App\Jobs\PinJob;
use App\Services\PinService;
use Illuminate\Support\Facades\Hash;


class ForgotController extends BaseAPIController
{
    private const RESET_REQUESTED_MESSAGE = 'If an account exists for this email, a PIN has been sent to it. Please check your email for the PIN to continue the process.';

    public function forgotPass(Request $request, PinService $pins) {

        $validatedData = $request->validate([
            'email' => 'required|string',
        ]);

        // Placeholder addresses assigned to meter-login accounts cannot receive email.
        // This depends only on the input, so it reveals nothing about which accounts exist.
        if (str_starts_with(strtolower(trim($validatedData['email'])), 'default')) {
            return $this->sendError('Please update your email address, default email not allowed', 'ERROR', Response::HTTP_UNAUTHORIZED);
        }

        $user = $this->findUser($validatedData['email']);

        // The response is identical whether or not the account exists, so this
        // endpoint cannot be used to discover registered emails. The PIN is only
        // ever sent by email, never returned here.
        if ($user) {
            $pin = $pins->issue($user, PinService::PURPOSE_PASSWORD_RESET);

            if ($pin !== null) {
                dispatch(new PinJob($user, $pin));
            }
        }

        return $this->sendSuccess([
            'message' => self::RESET_REQUESTED_MESSAGE,
        ], 'PIN generated', Response::HTTP_OK);
    }


    public function verifyPass(Request $request, PinService $pins){

        $validatedData = $request->validate([
            'email' => 'required|string',
            'pin' => 'required|string',
        ]);

        $user = $this->findUser($validatedData['email']);

        // Not consumed here: the same PIN is submitted again to change-password.
        if (!$user || !$pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $validatedData['pin'], false)) {
            return $this->sendError('Invalid or expired PIN', 'ERROR', Response::HTTP_UNAUTHORIZED);
        }

        return $this->sendSuccess( [
            'payload' => $user,
            'message' => 'Successful',
        ], 'Successful', Response::HTTP_OK);

    }

    public function changePass(Request $request, PinService $pins){

        $validatedData = $request->validate([
            'email' => 'required|string',
            'password' => 'required|string',
            'confirm_password' => 'required|string|same:password',
            'pin' => 'required|string',
        ]);

        $user = $this->findUser($validatedData['email']);

        // Consumed on success, so a reset PIN can change the password only once.
        if (!$user || !$pins->verify($user, PinService::PURPOSE_PASSWORD_RESET, $validatedData['pin'])) {
            return $this->sendError('ERROR',  "Invalid or expired PIN, please request a new one", Response::HTTP_UNAUTHORIZED);
        }

        $user->password = Hash::make($validatedData['password']);
        $user->save();

        // Sign out every existing session, so anyone who had access before the reset loses it.
        $user->tokens()->delete();

        return $this->sendSuccess( [
            'payload' => $user,
            'message' => 'Password changed successfully',
        ], 'Successful', Response::HTTP_OK);
    }

    private function findUser(string $email): ?User
    {
        return User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
    }
}
