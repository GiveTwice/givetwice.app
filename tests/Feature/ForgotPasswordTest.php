<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
});

function requestResetLink(string $email): TestResponse
{
    return test()->from('/en/forgot-password')->post('/forgot-password', ['email' => $email]);
}

it('answers an unknown email the same way as a known one', function () {
    User::factory()->create(['email' => 'known@example.com']);

    foreach (['known@example.com', 'nobody@example.com'] as $email) {
        requestResetLink($email)
            ->assertRedirect('/en/forgot-password')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('reset_link_email', $email);
    }
    Notification::assertSentTimes(ResetPassword::class, 1);
});

it('sends the reset notification to a known email', function () {
    $user = User::factory()->create(['email' => 'known@example.com']);

    requestResetLink('known@example.com');

    Notification::assertSentTo($user, ResetPassword::class);
});

it('answers a throttled repeat request like any other', function () {
    User::factory()->create(['email' => 'known@example.com']);

    requestResetLink('known@example.com');

    requestResetLink('known@example.com')
        ->assertRedirect('/en/forgot-password')
        ->assertSessionHasNoErrors()
        ->assertSessionHas('reset_link_email', 'known@example.com');
    Notification::assertSentTimes(ResetPassword::class, 1);
});

it('gives the same json answer for known and unknown emails', function () {
    User::factory()->create(['email' => 'known@example.com']);

    $known = $this->postJson('/forgot-password', ['email' => 'known@example.com'])->assertOk();
    $unknown = $this->postJson('/forgot-password', ['email' => 'nobody@example.com'])->assertOk();

    expect($known->json('message'))->toContain('known@example.com')
        ->and($unknown->json('message'))->toBe(str_replace('known@', 'nobody@', $known->json('message')));
});
