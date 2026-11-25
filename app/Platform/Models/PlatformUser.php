<?php

namespace App\Platform\Models;

use Database\Factories\PlatformUserFactory;
use App\Core\Notifications\MailLocale;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class PlatformUser extends Authenticatable implements HasLocalePreference
{
    use HasFactory, Notifiable;

    protected static function newFactory(): PlatformUserFactory
    {
        return PlatformUserFactory::new();
    }

    protected $fillable = ['first_name', 'last_name', 'email', 'password', 'theme_preference'];

    protected $guarded = ['name'];

    protected $hidden = ['password', 'remember_token'];

    protected $appends = ['status', 'display_name'];

    public function getStatusAttribute(): string
    {
        return is_null($this->password) ? 'invited' : 'active';
    }

    public function getDisplayNameAttribute(): string
    {
        return trim($this->first_name . ' ' . $this->last_name);
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(PlatformRole::class, 'platform_role_user')
            ->withTimestamps();
    }

    public function hasRole(string $key): bool
    {
        return $this->roles()->where('key', $key)->exists();
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super_admin');
    }

    /**
     * C1 (ADR-907) — a permission held through a ROLE, without the super-admin bypass : used where the act must be
     * performed by a designated person (legal review), never by whoever has every right.
     */
    public function holdsExplicitly(string $key): bool
    {
        return $this->roles()->whereHas('permissions', fn ($q) => $q->where('key', $key))->exists();
    }

    public function hasPermission(string $key): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->roles()
            ->whereHas('permissions', fn ($q) => $q->where('key', $key))
            ->exists();
    }

    /**
     * @deprecated ADR-743 — mécanisme de capabilities abandonné au profit du RBAC
     * (permissions()). Ce stub renvoyait toujours true (gate inerte) et n'est plus
     * consommé par DashboardWidgetRegistry. Conservé pour rétrocompatibilité uniquement ;
     * NE JAMAIS l'utiliser pour autoriser un accès. Toute restriction = permissions().
     */
    public function hasCapability(string $key): bool
    {
        return true;
    }

    public function sendPasswordResetNotification($token): void
    {
        ResetPassword::createUrlUsing(fn ($notifiable, $token) => url("/platform/reset-password?token={$token}&email=" . urlencode($notifiable->getEmailForPasswordReset())));

        $this->notify(new ResetPassword($token));
    }

    /** ADR-813 — platform staff : the default market's language. */
    public function preferredLocale(): string
    {
        return MailLocale::fallback();
    }
}
