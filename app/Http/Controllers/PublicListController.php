<?php

namespace App\Http\Controllers;

use App\Models\GiftList;
use App\Support\ListColour;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PublicListController extends Controller
{
    public function show(Request $request, string $locale, int $list, ?string $slug = null): Response|RedirectResponse
    {
        $list = GiftList::findOrFail($list);

        if ($redirect = $this->ensureOnCorrectSlugUrl($list, $slug, $locale)) {
            return $redirect;
        }

        $list->load(['creator:id,name,avatar', 'users:id,name']);

        $isOwner = auth()->check() && $list->hasUser(auth()->user());

        $isFollowing = false;
        if (auth()->check() && ! $isOwner) {
            $isFollowing = auth()->user()->followedLists()->where('list_id', $list->id)->exists();
        }

        $showReservations = ! $isOwner || $list->spoiler_mode;
        $filter = $showReservations && in_array($request->query('filter'), ['free', 'under20'], true)
            ? $request->query('filter') : 'all';
        $query = $list->gifts()->with('media');
        $totalGifts = (clone $query)->count();
        $availableGifts = null;
        if ($showReservations) {
            $free = fn ($query) => $query->where('allow_multiple_claims', true)
                ->orWhereDoesntHave('claims', fn ($query) => $query->confirmed());
            $availableGifts = (clone $query)->where($free)->count();
            $query->withCount(['claims' => fn ($query) => $query->confirmed()])
                ->with(['claims' => fn ($query) => $query->confirmed()]);
            if ($filter === 'free') {
                $query->where($free);
            } elseif ($filter === 'under20') {
                $query->where('currency', 'EUR')->where('price_in_cents', '<', 2000);
            }
        }
        if (! $isOwner) {
            $query->reorder()
                ->orderByRaw('case when gifts.allow_multiple_claims = 0 and exists (select 1 from claims where claims.gift_id = gifts.id and claims.confirmed_at is not null) then 1 else 0 end')
                ->orderByPivot('sort_order');
        }
        $gifts = $query->orderBy('gifts.id')->paginate(100)->withQueryString();
        if (! $showReservations) {
            $gifts->each(fn ($gift) => $gift->setRelation('claims', collect()));
        }

        $myReservationGiftIds = $isOwner ? collect() : $gifts->filter(fn ($gift) => $gift->claims->contains(fn ($claim) => $claim->belongsToBrowser($request)))->pluck('id');

        return response()->view('public.list', [
            'myReservationGiftIds' => $myReservationGiftIds,
            'showReservations' => $showReservations,
            'filter' => $filter,
            'totalGifts' => $totalGifts,
            'availableGifts' => $availableGifts,
            'list' => $list,
            'gifts' => $gifts,
            'isOwner' => $isOwner,
            'isFollowing' => $isFollowing,
            'colour' => ListColour::forPosition((int) $list->creator->lists()->orderBy('lists.created_at')->orderBy('lists.id')->pluck('lists.id')->search($list->id)),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function ensureOnCorrectSlugUrl(GiftList $list, ?string $slug, string $locale): ?RedirectResponse
    {
        if ($slug !== $list->slug) {
            return redirect($list->getPublicUrl($locale), 301);
        }

        return null;
    }
}
