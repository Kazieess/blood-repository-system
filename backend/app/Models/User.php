<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role_id', 'active'])]
#[Hidden(['password', 'remember_token', 'provisioning_key', 'provisioning_hash', 'session_version'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Recheck the account authenticated by RequireActiveAccount inside the write
     * transaction. Lock all participating users in the same order, including self.
     *
     * @param  list<int>  $participantIds
     * @return Collection<int, User>
     */
    public function lockForWrite(string $permission, array $participantIds = []): Collection
    {
        $users = self::with('role')->whereKey([$this->id, ...$participantIds])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $actor = $users->get($this->id);
        abort_unless($actor?->active && $actor->session_version === ($this->session_version ?? 1), 401);
        abort_unless($actor->hasPermission($permission), 403);

        return $users;
    }

    public function hasPermission(string $permission): bool
    {
        return $this->active && in_array($permission, $this->role?->permissions() ?? [], true);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'role_id' => 'integer', 'version' => 'integer', 'session_version' => 'integer',
        ];
    }
}
