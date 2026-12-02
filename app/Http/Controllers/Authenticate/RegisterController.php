<?php

namespace App\Http\Controllers\Authenticate;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Symfony\Component\HttpFoundation\Response;
use App\Http\Controllers\BaseAPIController;
use App\Http\Requests\RegisterRequest;
use App\Jobs\RegistrationJob;
use App\Services\PinService;
use App\Enums\RoleEnum;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use App\Events\VirtualAccount;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;


class RegisterController extends BaseAPIController
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    } 


    public function store(RegisterRequest $request, PinService $pins)  //RegisterRequest
    {

        DB::beginTransaction();

       // return $request->validated();
        try {
            $user = $this->createCustomer($request);
            $pin = $pins->issue($user, PinService::PURPOSE_REGISTRATION);

            // Dispatch welcome email
            if ($pin !== null) {
                dispatch(new RegistrationJob($user, $pin));
            }

            DB::commit(); // Commit transaction

            return $this->sendSuccess([
                'payload' => $user,
                'message' => 'A PIN has been generated for your account. Please check your email for the PIN to complete the registration process.',
            ], 'PIN generated', Response::HTTP_OK);

        } catch (\Exception $e) {
            DB::rollBack(); // Rollback transaction on error
            return $this->sendError('Error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        
    }


    /**
     * Create a self-registered customer account.
     *
     * Only the whitelisted fields below are taken from the request. The role is
     * always "customer" and the account starts inactive, pending PIN activation.
     * Never pass $request->all() to User::create(): it would let the caller
     * choose their own role, status or staff location.
     */
    private function createCustomer(RegisterRequest $request): User
    {
        $user = User::create(Arr::only($request->validated(), ['name', 'email', 'phone', 'password']));

        $user->forceFill([
            'authority' => RoleEnum::customer()->value,
            'status' => '0',
            'pin' => PinService::PENDING_MARKER,
        ])->save();

        return $user;
    }

    public function storeRegister(RegisterRequest $request){

        DB::beginTransaction();
        try {

            $user = $this->createCustomer($request);

            return $this->sendSuccess([
                'payload' => $user,
                'message' => 'A PIN has been generated for your account. Please check your email for the PIN to complete the registration process.',
            ], 'PIN generated', Response::HTTP_OK);

        } catch (\Exception $e) {
            DB::rollBack(); // Rollback transaction on error
            return $this->sendError('Error occurred: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store2(RegisterRequest $request, PinService $pins)
    {

        $user = $this->createCustomer($request);
        $pin = $pins->issue($user, PinService::PURPOSE_REGISTRATION);

        //dispatch a welcome email to the user
        if ($pin !== null) {
            dispatch(new RegistrationJob($user, $pin));
        }

       // VirtualAccount::dispatch($user);

       // event(new VirtualAccount($user));

        return $this->sendSuccess( [
            'payload' => $user,
            'message' => 'A PIN has been generated for your account. Please check your email for the PIN to complete the registration process.',
        ], 'PIN generated', Response::HTTP_OK);

       // return BaseAPIController::sendSuccess($user,  "SUCCESS", Response::HTTP_OK); 
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function verifyPin(Request $request, PinService $pins){

        if(!$request->pin || !$request->email){
            return $this->sendError('Please enter Pin', 'ERROR', Response::HTTP_UNAUTHORIZED);
        }

        $user = User::where('email', $request->email)->first();

        // PinService checks the hash, the expiry and the attempt limit, and
        // destroys the PIN on success so it cannot be reused.
        if ($user && $pins->verify($user, PinService::PURPOSE_REGISTRATION, $request->pin)) {
            // "0" clears the pending-activation marker
            $user->forceFill(['pin' => "0", "status" => 1])->save();

            // Return the user object, token, and authorization
            return $this->sendSuccess([
                'user' => $user,
            ], 'Pin successfully Verified', Response::HTTP_OK);
        }

        // Incorrect, expired or locked-out PIN
        return $this->sendError('Invalid PIN', 'The provided PIN is incorrect or has expired', Response::HTTP_UNAUTHORIZED);


    }

    public function retyCode(Request $request, PinService $pins){  // PINs expire after 15 minutes (see PinService)

        if(!$request->email){
            return $this->sendError('Please send email', 'ERROR', Response::HTTP_UNAUTHORIZED);
        }

        $user = User::where('email', $request->email)->first();

        // Placeholder "default..." addresses cannot receive email, so no PIN is issued for them.
        if ($user && !str_starts_with($request->email, 'default')) {
            $pin = $pins->issue($user, PinService::PURPOSE_REGISTRATION);

            if ($pin !== null) {
                dispatch(new RegistrationJob($user, $pin));
            }
        }

        // The same response whether or not the account exists. The PIN is only
        // ever sent by email, and the account details are not returned.
        return $this->sendSuccess([
            'message' => 'If an account exists for this email, a new PIN has been sent to it.',
        ], 'Pin successfully Generated', Response::HTTP_OK);


    }


    public function addMeter(Request $request){

        if(!$request->email || !$request->meter_no || !$request->account_type){
            return $this->sendError('Please enter your meter or account number and Select Account Type', 'ERROR', Response::HTTP_UNAUTHORIZED);  //meter_no_primary
        }

        $checkForMeter = User::where('email', $request->email)->first();

        if(!$checkForMeter->meter_no_primary) {
            $checkForMeter->update(['meter_no_primary' => $request->meter_no, 'account_type' => $request->account_type]);

            return $this->sendSuccess([
                'user' => $checkForMeter,
            ], 'User Meter Successfully Updated', Response::HTTP_OK);
        } else {

            return $this->sendError([
                'user' => "Continue",
            ], 'User Meter Already Exist. Use your meter/account number to login if you have not created a profile', Response::HTTP_BAD_REQUEST);
        }


    }


    

    
}
