<?php

use App\Events\GiftClaimed;
use App\Jobs\SendListUpdate;
use App\Jobs\SendReservationAlert;
use App\Mail\FriendDigestMail;
use App\Mail\ReservationAlertMail;
use App\Mail\ReservationMail;
use App\Models\Claim;
use App\Models\Gift;
use App\Models\GiftList;
use App\Models\ReservationAlert;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 3)->setTime(12, 0));
    Mail::fake();
    Queue::fake()->except([SendListUpdate::class]);
    $this->list = GiftList::factory()->create();
    $this->list->users()->attach($this->list->creator_id);
    $this->gift = Gift::factory()->create(['user_id' => $this->list->creator_id, 'title' => 'Old title', 'url' => 'https://shop.example/old']);
    $this->list->gifts()->attach($this->gift);
    $this->claim = Claim::factory()->anonymous()->confirmed()->create(['gift_id' => $this->gift->id]);
});

it('alerts only reserved gifts on relevant changes', function (string $field, mixed $value, bool $alerted) {
    $this->gift->update([$field => $value]);
    expect(ReservationAlert::count())->toBe($alerted ? 1 : 0);
    $free = Gift::factory()->create();
    $free->update([$field => $value]);
    expect(ReservationAlert::count())->toBe($alerted ? 1 : 0);
})->with([['title', 'New title', true], ['price_in_cents', 1999, true], ['url', 'https://shop.example/new', true], ['owner_note', 'Bordeaux please', true], ['description', 'Scraped description', false], ['original_image_url', 'https://shop.example/photo.jpg', false]]);

it('batches ten minutes into one delayed mail with the first and final values', function () {
    $this->freezeTime();
    $this->gift->update(['title' => 'Second']);
    $this->travel(9)->minutes();
    $this->gift->update(['title' => 'Final', 'price_in_cents' => 1999]);
    Queue::assertPushed(SendReservationAlert::class, 1);
    Queue::assertPushed(SendReservationAlert::class, fn ($job) => $job->delay->equalTo(now()->addMinute()));
    $alert = ReservationAlert::sole();
    expect($alert->before['title'])->toBe('Old title')->and($alert->after['title'])->toBe('Final');
    $this->travel(10)->minutes();
    (new SendReservationAlert($alert->id))->handle();
    (new SendReservationAlert($alert->id))->handle();
    Mail::assertSent(ReservationAlertMail::class, 1);
    Mail::assertSent(ReservationAlertMail::class, fn ($mail) => $mail->hasTo($this->claim->claimer_email));
    expect($alert->fresh()->sent_at)->not->toBeNull();
    $this->travel(2)->minutes();
    $this->gift->update(['owner_note' => 'Another batch']);
    expect(ReservationAlert::count())->toBe(2);
});

it('does not mail reverted changes, cancelled reservations, or corrected addresses', function (string $case) {
    $this->gift->update(['title' => 'Changed']);
    $alert = ReservationAlert::sole();
    match ($case) {
        'reverted' => $this->gift->update(['title' => 'Old title']),
        'cancelled' => $this->claim->delete(),
        'corrected' => $this->claim->update(['claimer_email' => 'corrected@example.test']),
    };
    (new SendReservationAlert($alert->id))->handle();
    Mail::assertNothingOutgoing();
})->with(['reverted', 'cancelled', 'corrected']);

it('confirms edited gift decisions without notifying or broadcasting to the owner', function (string $choice) {
    $this->gift->update(['title' => 'New title']);
    $alert = ReservationAlert::sole();
    Event::fake();
    $this->get($alert->choiceUrl($choice))->assertOk();
    expect($this->claim->fresh()->reservation['title'])->toBe('Old title');
    $this->post($alert->choiceUrl($choice))->assertRedirect();
    expect($this->claim->fresh()?->reservation['title'])->toBe(match ($choice) {
        'new' => 'New title', 'old' => 'Old title', default => null
    });
    Mail::assertNothingOutgoing();
    Event::assertNotDispatched(GiftClaimed::class);
    Event::assertNotDispatched(BroadcastEvent::class);
})->with(['new', 'old', 'release']);

it('records gift and list deletions and confirms opt-out for only that list', function (bool $deleteList) {
    $deleteList ? $this->list->delete() : $this->gift->delete();
    $alert = ReservationAlert::sole();
    expect($alert->after['deleted'])->toBeTrue();
    $this->get($alert->choiceUrl('mute'))->assertOk()->assertDontSee('data-muted', false);
    expect($alert->fresh()->muted_at)->toBeNull();
    $this->post($alert->choiceUrl('mute'))->assertOk()->assertSee('data-muted', false);
    expect($alert->fresh()->muted_at)->not->toBeNull();
    (new SendReservationAlert($alert->id))->handle();
    Mail::assertNothingOutgoing();
})->with([true, false]);

it('keeps a reserved gift out of follower digests', function (string $state) {
    $follower = User::factory()->create(['last_friend_digest_at' => now()->subWeeks(2)]);
    $follower->followedLists()->create(['list_id' => $this->list->id, 'notifications' => true]);
    $this->gift->update(['title' => 'Changed']);
    if ($state === 'sent') {
        $this->travel(11)->minutes();
        (new SendReservationAlert(ReservationAlert::sole()->id))->handle();
    }
    $this->travel(11)->minutes();
    $this->artisan('friends:send-digest')->assertSuccessful();
    Mail::assertNotSent(FriendDigestMail::class);
})->with(['pending', 'sent']);

it('shows a released gift to other followers but not to the buyer who released it', function () {
    $buyer = User::factory()->create(['email' => $this->claim->claimer_email, 'last_friend_digest_at' => now()->subWeeks(2)]);
    $other = User::factory()->create(['last_friend_digest_at' => now()->subWeeks(2)]);
    foreach ([$buyer, $other] as $user) {
        $user->followedLists()->create(['list_id' => $this->list->id, 'notifications' => true]);
    }
    $this->gift->update(['title' => 'Changed']);
    $this->post(ReservationAlert::sole()->choiceUrl('release'))->assertRedirect();
    $this->travel(11)->minutes();
    $this->artisan('friends:send-digest')->assertSuccessful();
    Mail::assertSent(FriendDigestMail::class, 1);
    Mail::assertSent(FriendDigestMail::class, fn ($mail) => $mail->hasTo($other->email));
});

it('keeps opt-out after cancellation, applies it to future alerts, and honours follower settings', function () {
    $buyer = User::factory()->create(['email' => $this->claim->claimer_email]);
    $follow = $buyer->followedLists()->create(['list_id' => $this->list->id, 'notifications' => true]);
    $this->gift->update(['title' => 'Changed']);
    $alert = ReservationAlert::sole();
    $url = $alert->choiceUrl('mute');
    $this->claim->delete();
    $this->post($url)->assertOk();
    expect($follow->fresh()->notifications)->toBeFalse();
    $claim = Claim::factory()->anonymous()->confirmed()->create(['gift_id' => $this->gift->id, 'claimer_email' => $buyer->email]);
    $this->gift->update(['title' => 'Again']);
    (new SendReservationAlert($claim->alerts()->sole()->id))->handle();
    Mail::assertNothingOutgoing();
    $otherList = GiftList::factory()->create();
    $otherGift = Gift::factory()->create();
    $otherList->gifts()->attach($otherGift);
    $otherClaim = Claim::factory()->anonymous()->confirmed()->create(['gift_id' => $otherGift->id, 'claimer_email' => $buyer->email]);
    $otherGift->update(['title' => 'Different list']);
    $this->travel(11)->minutes();
    (new SendReservationAlert($otherClaim->alerts()->sole()->id))->handle();
    Mail::assertSent(ReservationAlertMail::class, 1);
});

it('rejects old decision links after another edit and keeps digest dedupe after release', function () {
    $this->gift->update(['title' => 'First']);
    $first = ReservationAlert::sole();
    $this->travel(11)->minutes();
    (new SendReservationAlert($first->id))->handle();
    $this->gift->update(['title' => 'Second']);
    $this->post($first->choiceUrl('old'))->assertConflict();
    $this->post(ReservationAlert::latest('id')->first()->choiceUrl('release'))->assertRedirect();
    expect(ReservationAlert::where('email', $this->claim->claimer_email)->count())->toBe(2);
});

it('bundles two changed reservations for one buyer and list after the last edit', function () {
    $second = Gift::factory()->skipped()->create(['user_id' => $this->list->creator_id]);
    $this->list->gifts()->attach($second);
    Claim::factory()->anonymous()->confirmed()->create(['gift_id' => $second->id, 'claimer_email' => $this->claim->claimer_email]);
    $this->gift->update(['title' => 'Changed first']);
    $this->travel(9)->minutes();
    $second->update(['title' => 'Changed second']);
    $this->travel(1)->minutes();
    $first = ReservationAlert::first();
    (new SendReservationAlert($first->id))->handle();
    Mail::assertNothingSent();
    $this->travel(9)->minutes();
    (new SendReservationAlert($first->id))->handle();
    (new SendReservationAlert(ReservationAlert::latest('id')->first()->id))->handle();
    Mail::assertSent(ReservationAlertMail::class, fn ($mail) => $mail->alerts->count() === 2);
    Mail::assertSentCount(1);
});

it('never sends a reservation bundle to a current manager', function () {
    $this->claim->update(['claimer_email' => $this->list->creator->email]);
    $this->gift->update(['title' => 'Changed']);
    $this->travel(11)->minutes();
    expect(ReservationAlert::count())->toBe(0);
    Mail::assertNothingSent();
});

it('keeps a continuous edit session in one alert even beyond ten minutes', function () {
    $this->gift->update(['title' => 'First edit']);
    $this->travel(9)->minutes();
    $this->gift->update(['title' => 'Second edit']);
    $this->travel(9)->minutes();
    $this->gift->update(['title' => 'Final edit']);
    expect(ReservationAlert::count())->toBe(1);
    $alert = ReservationAlert::sole();
    expect($alert->before['title'])->toBe('Old title')->and($alert->after['title'])->toBe('Final edit');
    $this->travel(11)->minutes();
    (new SendReservationAlert($alert->id))->handle();
    (new SendReservationAlert($alert->id))->handle();
    Mail::assertSent(ReservationAlertMail::class, fn ($mail) => $mail->alerts->count() === 1);
    Mail::assertSentCount(1);
});

it('delivers the removal alert safely after its list has been deleted', function () {
    $this->list->delete();
    $alert = ReservationAlert::sole();
    $this->travel(11)->minutes();
    (new SendReservationAlert($alert->id))->handle();
    Mail::assertSent(ReservationAlertMail::class, 1);
    expect((new ReservationAlertMail($alert->fresh()))->render())->not->toBeEmpty();
});

it('protects a newly added manager even when the list is deleted before delivery', function () {
    $this->gift->update(['title' => 'Changed']);
    $alert = ReservationAlert::sole();
    $manager = User::factory()->create(['email' => $this->claim->claimer_email]);
    $this->list->users()->attach($manager);
    $this->list->delete();
    $this->travel(11)->minutes();
    (new SendReservationAlert($alert->id))->handle();
    Mail::assertNothingSent();
    expect($alert->fresh()->resolved_at)->not->toBeNull();
});

it('includes working signed decisions for every alert in both mail alternatives', function () {
    $this->gift->update(['title' => 'Updated gift']);
    $alert = ReservationAlert::sole();
    $mailer = (new MailManager(app()))->mailer('array');
    $sent = $mailer->to($alert->email)->send(new ReservationAlertMail($alert));
    $message = $sent->getSymfonySentMessage()->getOriginalMessage();

    expect($message->getHtmlBody())->not->toBeEmpty();
    foreach (['new', 'old', 'release', 'mute'] as $choice) {
        expect($message->getTextBody())->toContain($alert->choiceUrl($choice));
    }
});

it('summarizes only changed fields and uses one removal summary', function () {
    $this->gift->update(['title' => 'New title']);
    $alert = ReservationAlert::sole();
    expect($alert->changedFields())->toBe(['title' => ['before' => 'Old title', 'after' => 'New title']]);
    $this->gift->delete();
    expect($alert->fresh()->changedFields())->toBe([]);
    expect((new ReservationAlertMail($alert))->content()->text)->not->toBeNull();
});

it('only mails reservations that are still open', function (int $confirmedDaysAgo, ?int $occasionDays, bool $deleted, bool $mailed) {
    $this->claim->update(['confirmed_at' => now()->subDays($confirmedDaysAgo)]);
    $this->list->update(['occasion_date' => $occasionDays === null ? null : now('Europe/Brussels')->addDays($occasionDays)]);
    $deleted ? $this->gift->delete() : $this->gift->update(['title' => 'Updated']);
    $this->travel(11)->minutes();
    ReservationAlert::whereNull('resolved_at')->each(fn (ReservationAlert $alert) => (new SendReservationAlert($alert->id))->handle());
    Mail::assertSentCount($mailed ? 1 : 0);
})->with([
    'recent removal' => [1, null, true, true],
    'removal at twenty-nine days' => [29, null, true, true],
    'removal after thirty days' => [31, null, true, false],
    'edit after thirty days' => [31, null, false, false],
    'removal after the occasion' => [1, -1, true, false],
    'edit after the occasion' => [1, -1, false, false],
    'removal on the occasion day' => [1, 0, true, true],
]);

it('drops a queued edit when the reservation settles before a removal', function () {
    $this->claim->update(['confirmed_at' => now()->subDays(30)->addMinutes(5)]);
    $this->gift->update(['title' => 'Updated']);
    $this->travel(6)->minutes();
    $this->gift->delete();
    $this->travel(11)->minutes();
    (new SendReservationAlert(ReservationAlert::sole()->id))->handle();
    Mail::assertNothingSent();
    expect(ReservationAlert::whereNull('resolved_at')->count())->toBe(0);
});

it('lets a settled removal replace an edit alert that was already sent', function () {
    $this->gift->update(['title' => 'Updated']);
    $this->travel(11)->minutes();
    (new SendReservationAlert(ReservationAlert::sole()->id))->handle();
    $this->travel(31)->days();
    $this->gift->delete();
    $claim = $this->claim->fresh(['alerts', 'gift']);
    expect($claim->latestAlert())->toBeNull()->and($claim->isRemoved())->toBeTrue();
    Mail::assertSentCount(1);
});

it('clears a sent edit when the removal for a muted buyer settles while queued', function () {
    $this->claim->update(['confirmed_at' => now()->subDays(30)->addMinutes(30)]);
    $this->gift->update(['title' => 'Updated']);
    $this->travel(11)->minutes();
    (new SendReservationAlert(ReservationAlert::sole()->id))->handle();
    $this->post(ReservationAlert::sole()->choiceUrl('mute'))->assertOk();
    $this->gift->delete();
    $this->travel(30)->minutes();
    (new SendReservationAlert(ReservationAlert::latest('id')->first()->id))->handle();
    expect($this->claim->fresh('alerts')->latestAlert())->toBeNull();
    Mail::assertSentCount(1);
});

it('checks the current occasion date when a queued alert is delivered', function (?int $occasionDays, bool $mailed) {
    $this->list->update(['occasion_date' => now('Europe/Brussels')->addDays(2)]);
    $this->gift->update(['title' => 'Updated']);
    $this->list->update(['occasion_date' => $occasionDays === null ? null : now('Europe/Brussels')->addDays($occasionDays)]);
    $this->travel(11)->minutes();
    (new SendReservationAlert(ReservationAlert::sole()->id))->handle();
    Mail::assertSentCount($mailed ? 1 : 0);
})->with([
    'moved into the past' => [-1, false],
    'moved later' => [5, true],
    'cleared' => [null, true],
]);

it('uses the occasion date of a deleted list as it was at deletion', function (int $savedDays, int $currentDays, int $travelDays, bool $mailed) {
    $this->claim->update(['reservation' => array_replace($this->claim->reservation, ['date' => now('Europe/Brussels')->addDays($savedDays)->toDateString()])]);
    $this->list->update(['occasion_date' => now('Europe/Brussels')->addDays($currentDays)]);
    $this->list->delete();
    $this->travel($travelDays)->days();
    $this->travel(11)->minutes();
    (new SendReservationAlert(ReservationAlert::sole()->id))->handle();
    Mail::assertSentCount($mailed ? 1 : 0);
})->with([
    'rescheduled to later' => [-1, 5, 0, true],
    'passed before delivery' => [5, 1, 2, false],
]);

it('keeps the occasion the buyer reserved for after the list is repurposed and an edit is accepted', function () {
    $this->list->update(['occasion' => 'birthday', 'occasion_date' => '2026-12-12']);
    $this->claim->update(['reservation' => $this->claim->snapshot()]);
    $this->list->update(['occasion' => 'christmas', 'occasion_date' => '2026-12-25']);
    $this->gift->update(['title' => 'New title']);
    $this->post(ReservationAlert::sole()->choiceUrl('new'))->assertRedirect();
    $this->get((new ReservationMail($this->claim->fresh()))->undoUrl)->assertOk()->assertSeeText(['New title', 'Birthday · 12 December 2026'])->assertDontSeeText('25 December');
});
