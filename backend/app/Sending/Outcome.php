<?php

namespace App\Sending;

/** What a failed SMS result from Android means, and what to do about it. */
enum Outcome
{
    /** The SIM or phone cannot send now. The text did nothing wrong, so it keeps all its tries. */
    case SimProblem;

    /** The phone or carrier says "too fast". Slow this SIM down. */
    case TooFast;

    /** This text can never be sent. Do not try again. */
    case Permanent;

    /** Anything else. Try again, on another SIM when there is one. */
    case Retry;

    public static function of(int $code): self
    {
        return match (true) {
            in_array($code, [2, 4, 9, 19, 32, 33, 100, 110, 115, 116, 120, 122], true) => self::SimProblem,
            in_array($code, [5, 22, 106, 118], true) => self::TooFast,
            in_array($code, [3, 6, 7, 8, 11, 14, 18, 104, 107, 109], true) => self::Permanent,
            default => self::Retry,
        };
    }

    public static function reason(int $code, ?int $modem = null): string
    {
        return match ($code) {
            2 => 'Phone radio is off',
            4, 116 => 'No mobile signal',
            9, 100, 115 => 'Mobile network is not available on the phone',
            120 => 'No SIM card',
            19, 110 => 'The SIM has a wrong message centre number',
            32, 33 => 'Android did not allow this app to send SMS',
            122 => 'The network blocked SMS from this SIM',
            5, 22, 106, 118 => 'Sending too fast for this SIM',
            3, 11, 14, 18, 104, 107, 109 => 'The message could not be prepared for this number',
            6 => 'The SIM only allows fixed numbers',
            7, 8 => 'Android blocked this short number',
            10, 102 => 'The network rejected the message',
            17, 112 => 'Network error',
            default => 'The network did not accept the message. Check the SIM balance.',
        }.($modem ? " (code $code/$modem)" : " (code $code)");
    }
}
