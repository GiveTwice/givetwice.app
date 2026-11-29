<?php

namespace App\Models;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Lab404\Impersonate\Models\Impersonate;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $last_active_at
 * @property Carbon|null $inactive_warning_sent_at
 * @property Carbon|null $last_friend_digest_at
 * @property string|null $apple_id
 */
#[Fillable([
    'name',
    'email',
    'password',
    'avatar',
    'locale_preference',
    'google_id',
    'facebook_id',
    'email_verified_at',
    'friend_notifications_enabled',
    'last_friend_digest_at',
    'last_active_at',
    'inactive_warning_sent_at',
])]
#[Hidden([
    'password',
    'remember_token',
])]
class User extends Authenticatable implements HasLocalePreference, HasMedia, MustVerifyEmail
{
    use HasFactory;
    use Impersonate;
    use InteractsWithMedia;
    use Notifiable;
    use TwoFactorAuthenticatable;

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
            'is_admin' => 'boolean',
            'friend_notifications_enabled' => 'boolean',
            'last_friend_digest_at' => 'datetime',
            'last_active_at' => 'datetime',
            'inactive_warning_sent_at' => 'datetime',
        ];
    }

    /**
     * Returns the password hash, or an empty string for a user who only signs in with Google or Facebook.
     * Laravel ignores the remember-me cookie when this is not a string.
     * Without the empty string, those users were logged out each time their session expired.
     * An empty hash never matches a typed password, so it does not let anybody log in with one.
     */
    public function getAuthPassword(): string
    {
        return $this->password ?? '';
    }

    /**
     * @return HasMany<Gift, $this>
     */
    public function gifts(): HasMany
    {
        return $this->hasMany(Gift::class);
    }

    /**
     * @return BelongsToMany<GiftList, $this>
     */
    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(GiftList::class, 'list_user', 'user_id', 'list_id')
            ->withPivot('joined_at')
            ->withTimestamps();
    }

    /**
     * @return HasMany<GiftList, $this>
     */
    public function createdLists(): HasMany
    {
        return $this->hasMany(GiftList::class, 'creator_id');
    }

    /**
     * @return HasMany<ListInvitation, $this>
     */
    public function listInvitations(): HasMany
    {
        return $this->hasMany(ListInvitation::class, 'invitee_id');
    }

    /**
     * @return HasMany<ListInvitation, $this>
     */
    public function pendingListInvitations(): HasMany
    {
        return $this->listInvitations()->pending();
    }

    public function hasPendingListInvitations(): bool
    {
        return $this->pendingListInvitations()->exists();
    }

    /**
     * @return HasMany<Claim, $this>
     */
    public function claims(): HasMany
    {
        return $this->hasMany(Claim::class);
    }

    /**
     * @return HasMany<FollowedList, $this>
     */
    public function followedLists(): HasMany
    {
        return $this->hasMany(FollowedList::class);
    }

    /**
     * Follow a list if the user is eligible (not creator, not collaborator).
     */
    public function followListIfEligible(GiftList $list): void
    {
        if ($list->creator_id === $this->id || $list->hasUser($this)) {
            return;
        }

        FollowedList::firstOrCreate([
            'user_id' => $this->id,
            'list_id' => $list->id,
        ]);
    }

    public function defaultList(): ?GiftList
    {
        /** @var GiftList|null */
        return $this->lists()->where('lists.is_default', true)->first();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('profile')
            ->singleFile()
            ->useFallbackUrl($this->avatar ?? '')
            ->withResponsiveImages();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->nonQueued()
            ->performOnCollections('profile')
            ->fit(Fit::Crop, 96, 96);

        $this->addMediaConversion('medium')
            ->nonQueued()
            ->performOnCollections('profile')
            ->fit(Fit::Crop, 256, 256);
    }

    public function getProfileImageUrl(?string $conversion = null): ?string
    {
        $media = $this->getFirstMedia('profile');

        if ($media) {
            return $conversion ? $media->getUrl($conversion) : $media->getUrl();
        }

        return $this->avatar;
    }

    public function hasProfileImage(): bool
    {
        return $this->hasMedia('profile') || $this->avatar !== null;
    }

    public function getInitials(): string
    {
        $words = explode(' ', trim($this->name));

        if (count($words) >= 2) {
            return strtoupper(mb_substr($words[0], 0, 1).mb_substr(end($words), 0, 1));
        }

        return strtoupper(mb_substr($this->name, 0, 2));
    }

    public function canImpersonate(): bool
    {
        return $this->is_admin;
    }

    public function canBeImpersonated(): bool
    {
        return ! $this->is_admin;
    }

    public function preferredLocale(): string
    {
        return $this->locale_preference ?? config('app.locale', 'en');
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(
            (new VerifyEmail)->locale($this->locale_preference ?? config('app.locale'))
        );
    }

    #[Scope]
    protected function dueForFriendDigest(Builder $query): Builder
    {
        $today = now('Europe/Brussels')->toDateString();
        $soon = now('Europe/Brussels')->addDays(30)->toDateString();

        return $query->whereNotNull('email_verified_at')->where('friend_notifications_enabled', true)
            ->whereIn('id', FollowedList::query()->digestReady()->select('user_id'))
            ->where(fn ($cap) => $cap->whereNull('last_friend_digest_at')
                ->orWhere('last_friend_digest_at', '<=', now()->subDays(7))
                ->orWhere(fn ($daily) => $daily->where('last_friend_digest_at', '<=', now()->subHours(24))
                    ->whereIn('id', FollowedList::query()->digestReady()->select('user_id')
                        ->whereHas('list', fn ($list) => $list->whereDate('occasion_date', '>=', $today)->whereDate('occasion_date', '<=', $soon)))));
    }

    #[Scope]
    protected function inactiveSince(Builder $query, int $months): Builder
    {
        $cutoff = now()->subMonths($months);

        return $query->where(function (Builder $q) use ($cutoff) {
            $q->where('last_active_at', '<', $cutoff)
                ->orWhere(function (Builder $q) use ($cutoff) {
                    $q->whereNull('last_active_at')
                        ->where('created_at', '<', $cutoff);
                });
        })->where('is_admin', false);
    }
}
