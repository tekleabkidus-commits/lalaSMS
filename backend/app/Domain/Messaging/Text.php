<?php

namespace App\Domain\Messaging;

use Illuminate\Validation\ValidationException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

class Text
{
    public static function phone(string $input): string
    {
        $p = PhoneNumberUtil::getInstance();
        if (preg_match('/^\+?[\d ()-]{7,30}$/D', trim($input))) {
            try {
                $n = $p->parse(trim($input), 'ET');
                if ($p->isValidNumber($n)) {
                    return $p->format($n, PhoneNumberFormat::E164);
                }
            } catch (NumberParseException) {
            }
        }
        throw ValidationException::withMessages(['phone' => 'Invalid number']);
    }

    public static function measure(string $body): array
    {
        $basic = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
        $ext = "\f^{}\\[~]|€";
        $chars = mb_str_split($body);
        $unicode = false;
        foreach ($chars as $c) {
            if (! str_contains($basic.$ext, $c)) {
                $unicode = true;
                break;
            }
        }
        $units = array_map(fn ($c) => $unicode ? (mb_ord($c) > 65535 ? 2 : 1) : (str_contains($ext, $c) ? 2 : 1), $chars);
        $segments = 1;
        if (array_sum($units) > ($unicode ? 70 : 160)) {
            $limit = $unicode ? 67 : 153;
            $used = 0;
            foreach ($units as $size) {
                if ($used + $size > $limit) {
                    $segments++;
                    $used = 0;
                }$used += $size;
            }
        }

        return ['encoding' => $unicode ? 'UTF-16' : 'GSM-7', 'segments' => $segments];
    }
}
