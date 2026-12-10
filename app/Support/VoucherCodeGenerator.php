<?php

namespace App\Support;

use App\Models\Voucher;

class VoucherCodeGenerator
{
    /**
     * Alphabet without easily-confused characters (0/O, 1/l/I).
     */
    public const CHARSET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function code(?string $prefix, int $length): string
    {
        $suffix = '';

        for ($i = 0; $i < $length; $i++) {
            $suffix .= self::CHARSET[random_int(0, strlen(self::CHARSET) - 1)];
        }

        return ($prefix ?? '').$suffix;
    }

    public function password(int $length = 6): string
    {
        return strtolower($this->code(null, $length));
    }

    /**
     * Generate a code unique within the tenant (team_id, code).
     */
    public function uniqueCode(int $teamId, ?string $prefix, int $length): string
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $code = $this->code($prefix, $length);

            $exists = Voucher::query()
                ->withoutGlobalScope('tenant')
                ->where('team_id', $teamId)
                ->where('code', $code)
                ->exists();

            if (! $exists) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not generate a unique voucher code.');
    }
}
