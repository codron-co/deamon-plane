<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A person who manages the mail of one or more mail-only customers on the customer host.
 * Never a Plane user: own table, guard (`mail`) and session cookie. What the person may open
 * is decided by the access rows alone (App\Services\MailCustomers\MailManagers).
 */
class MailManager extends Authenticatable
{
    use HasUlids;

    /** @var list<string> */
    protected $fillable = ['email', 'name'];

    /** @var list<string> */
    protected $hidden = ['password', 'session_key', 'reset_token_hash'];

    /** No "remember me": the session is the only way in. */
    protected $rememberTokenName = '';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'reset_expires_at' => 'datetime',
            'last_login_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<MailManagerAccess, $this>
     */
    public function accesses(): HasMany
    {
        return $this->hasMany(MailManagerAccess::class);
    }

    /**
     * Changes with the password (session_key when the mailbox has it); a session holding an older
     * one is signed out.
     */
    public function sessionStamp(): string
    {
        return hash_hmac('sha256', $this->getKey().'|'.$this->password.'|'.$this->session_key, (string) config('app.key'));
    }
}
