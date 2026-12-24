<?php

namespace App\Rules;

use App\Models\Expense;
use Closure;
use finfo;
use Illuminate\Contracts\Validation\ValidationRule;

class ReadableReceipt implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::mimeType($value->get())) {
            $fail('Der Beleg ist nicht lesbar. Bitte lade ein PDF oder ein intaktes Bild mit höchstens 32 Megapixeln hoch.');
        }
    }

    public static function mimeType(?string $contents): ?string
    {
        if ($contents === null || $contents === '') {
            return null;
        }

        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! in_array($type, Expense::RECEIPT_MIME_TYPES, true)) {
            return null;
        }

        if ($type === 'application/pdf') {
            return $type;
        }

        // Bound GD's memory use before decoding the full image.
        $size = @getimagesizefromstring($contents);
        if (! $size || $size[0] * $size[1] > 32_000_000) {
            return null;
        }

        return @imagecreatefromstring($contents) ? $type : null;
    }
}
