<?php

namespace App\Actions;

use App\Models\GiftList;
use App\Models\User;
use Spatie\SlackAlerts\Facades\SlackAlert;

class CreateListAction
{
    public function execute(User $creator, string $name, ?string $description = null, bool $isDefault = false, ?string $occasion = null, ?string $occasionDate = null): GiftList
    {
        $list = GiftList::create([
            'creator_id' => $creator->id,
            'name' => $name,
            'description' => $description,
            'is_default' => $isDefault,
            'occasion' => $occasion,
            'occasion_date' => $occasionDate,
        ]);

        $list->users()->attach($creator->id, ['joined_at' => now()]);

        if (! $isDefault) {
            $adminUserUrl = route('admin.users.show', $creator);

            SlackAlert::message("📋 <{$adminUserUrl}|{$creator->email}> created a new list: \"{$name}\"");
        }

        return $list;
    }
}
