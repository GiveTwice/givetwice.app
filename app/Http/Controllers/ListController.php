<?php

namespace App\Http\Controllers;

use App\Actions\CreateListAction;
use App\Http\Requests\UpdateListRequest;
use App\Models\GiftList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ListController extends Controller
{
    public function show(Request $request, string $locale, GiftList $list): View|RedirectResponse
    {
        if ($request->user()->cannot('update', $list)) {
            return redirect()->to($list->getPublicUrl($locale));
        }

        $list->load([
            'gifts' => fn ($query) => $query->with('media')->orderBy('gifts.id'),
            'users:id,name,avatar',
        ])->loadCount('gifts');
        $list->applyOwnerClaimVisibility();

        return view('lists.show', [
            'list' => $list,
        ]);
    }

    public function create(): View
    {
        return view('lists.create');
    }

    public function store(Request $request, CreateListAction $action): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'occasion' => ['nullable', Rule::in(['sinterklaas', 'christmas', 'birthday', 'other'])],
            'occasion_date' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'occasion.in' => __('Pick an occasion from the list.'),
            'occasion_date.date_format' => __('Pick a valid date.'),
        ]);

        $list = $action->execute(
            $request->user(),
            $validated['name'],
            occasion: $validated['occasion'] ?? null,
            occasionDate: $validated['occasion_date'] ?? null,
        );

        return redirect()
            ->route('list.show', ['locale' => app()->getLocale(), 'list' => $list])
            ->with('success', __('List created successfully.'));
    }

    public function edit(string $locale, GiftList $list): View
    {
        $this->authorize('update', $list);

        return view('lists.edit', [
            'list' => $list,
        ]);
    }

    public function update(UpdateListRequest $request, string $locale, GiftList $list): RedirectResponse
    {
        $this->authorize('update', $list);

        $validated = $request->safe()->except('spoiler_confirmation');
        if ($request->boolean('spoiler_mode') && ! $list->spoiler_confirmed_at) {
            $validated['spoiler_confirmed_at'] = now();
        }
        $list->update($validated);

        return redirect()
            ->route('list.show', ['locale' => app()->getLocale(), 'list' => $list])
            ->with('success', __('List updated successfully.'));
    }

    public function destroy(string $locale, GiftList $list): RedirectResponse
    {
        $this->authorize('delete', $list);

        $list->delete();

        return redirect()
            ->route('dashboard.locale', ['locale' => app()->getLocale()])
            ->with('success', __('List deleted successfully.'));
    }
}
