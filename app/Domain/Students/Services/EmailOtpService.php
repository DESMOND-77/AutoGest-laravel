<?php

namespace App\Domain\Students\Services;

use App\Domain\Students\Exceptions\InvalidOtp;
use App\Domain\Students\Mail\EmailOtpMail;
use App\Domain\Students\Models\EmailOtp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The only place allowed to generate, resend, or verify an email OTP. A user
 * only ever has one active row (see the migration's unique(user_id)) -
 * generate() upserts, so a resend transparently replaces and invalidates
 * whatever code came before it.
 */
class EmailOtpService
{
    public function generate(User $user): string
    {
        $code = DB::transaction(function () use ($user) {
            // Serialize initial generation and resends, including when no OTP row exists yet.
            User::query()->withoutTenantScope()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $previous = EmailOtp::query()->where('user_id', $user->id)->first();
            do {
                $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            } while ($previous && hash_equals($previous->code_hash, $this->hashCode($code)));

            EmailOtp::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'code_hash' => $this->hashCode($code),
                    'expires_at' => now()->addMinutes((int) config('services.email_otp.expiry_minutes')),
                    'attempts' => 0,
                    'consumed_at' => null,
                ],
            );

            return $code;
        });

        Mail::to($user->email)->send(new EmailOtpMail($code));

        return $code;
    }

    public function resend(User $user): string
    {
        return $this->generate($user);
    }

    /**
     * @throws InvalidOtp
     */
    public function verify(User $user, string $code): void
    {
        // Return errors from the transaction rather than throwing inside it: a
        // failed attempt must be committed, not rolled back with the exception.
        $error = DB::transaction(function () use ($user, $code) {
            $otp = EmailOtp::query()->where('user_id', $user->id)->lockForUpdate()->first();

            if (! $otp || $otp->consumed_at !== null) {
                return InvalidOtp::invalid();
            }
            if ($otp->expires_at->isPast()) {
                return InvalidOtp::expired();
            }
            if ($otp->attempts >= (int) config('services.email_otp.max_attempts')) {
                return InvalidOtp::exhausted();
            }
            if (! hash_equals($otp->code_hash, $this->hashCode($code))) {
                $otp->increment('attempts');

                return InvalidOtp::invalid();
            }

            $otp->update(['consumed_at' => now()]);

            return null;
        });

        if ($error) {
            throw $error;
        }
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
