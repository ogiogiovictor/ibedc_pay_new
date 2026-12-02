<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Wallet\WalletUser;
use App\Models\VirtualAccount;
use App\Enums\RoleEnum;
use Spatie\Permission\Traits\HasRoles;
use App\Models\Agency\Agents;
use App\Models\Transactions\PaymentTransactions;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, SoftDeletes, Notifiable, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * 'authority' (role), 'status' (activation) and 'pin' (activation marker) are
     * deliberately NOT here, so request data can never set them through
     * create()/update()/fill(). Trusted server-side code sets them explicitly
     * with forceFill() or forceCreate().
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'meter_no_primary',
        'agency',
        'account_type',
        'region',
        'business_hub',
        'sc',
        'default_password'
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pin'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    public function wallet(): HasOne {
        return $this->hasOne(WalletUser::class, "user_id");
    }

    public function virtualAccount() : HasOne {
        return $this->hasOne(VirtualAccount::class, 'user_id');
    }

    public static function userCount(): int {
        return self::count();
    }

    public static function userCountFormatted(): string {
        return number_format(self::count());
    }

    public function isAdmin()
    {
        return $this->authority === RoleEnum::admin()->value; 
    }

    public function isSuperAdmin()
    {
        return $this->authority === RoleEnum::super_admin()->value;
    }

    public function isManager()
    {
        return $this->authority === RoleEnum::manager()->value;
    }

    public function isSupervisor()
    {
        return $this->authority === RoleEnum::supervisor()->value;
    }

    public function isCustomer()
    {
        return $this->authority === RoleEnum::customer()->value;
    }

    public function isAgent()
    {
        return $this->authority === RoleEnum::agent()->value;
    }

    public function isPaymentChannel()
    {
        return $this->authority === RoleEnum::payment_channel()->value;
    }

    public function isAgencyAdmin()
    {
        return $this->authority === RoleEnum::agency_admin()->value;
    }

    public function agency()
    {
        return $this->belongsTo(Agents::class, 'id');  // This is the Agency not Agents
    }

    public function PaymentTransactions() {
        return $this->hasMany(PaymentTransactions::class, "user_id");
    }


    public function isdtm()
    {
        return $this->authority === RoleEnum::dtm()->value;
    }

    public function isbhm()
    {
        return $this->authority === RoleEnum::bhm()->value;
    }

    public function isregion()
    {
        return $this->authority === RoleEnum::region()->value;
    }

    public function isbilling()
    {
        return $this->authority === RoleEnum::billing()->value;
    }

     public function isMso()
    {
        return $this->authority === RoleEnum::mso()->value;
    }

     public function isauditor()
    {
        return $this->authority === RoleEnum::audit()->value;
    }

     public function isrico()
    {
        return $this->authority === RoleEnum::rico()->value;
    }

      public function isviewonly()
    {
        return $this->authority === RoleEnum::view_only()->value;
    }


    

}
