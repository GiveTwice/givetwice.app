<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers every reset link request the same way, whether or not the email has an account.
 * A different answer for an unknown email would tell anyone which emails are registered.
 * A throttled request gets the same answer too, because only a known email can be throttled.
 */
class PasswordResetLinkRequestResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public function toResponse($request): Response
    {
        $email = $request->input(Fortify::email());

        if ($request->wantsJson()) {
            return new JsonResponse(['message' => __('If :email has an account, the reset link is on its way.', ['email' => $email])]);
        }

        return back()->with('reset_link_email', $email);
    }
}
