<?php

namespace App\Http\Responses;

use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;

/**
 * The answer of the forgotten password form, the same whether the address
 * belongs to an account or not (or a link was sent to it a minute ago), so
 * the form does not tell who has an account.
 */
class PasswordResetLinkRequestResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public function __construct(protected string $status = '') {}

    public static function message(): string
    {
        return __('If an account with this email address exists, we have emailed it a link to reset the password.');
    }

    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return response()->json(['message' => self::message()]);
        }

        return back()->with('status', self::message());
    }
}
