<?php

namespace App\Support;

use App\Models\NumberSequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class DocumentNumberGenerator
{
    /**
     * Generate the next unique document number using a persistent O(1) sequence table.
     * On first use of a (type, format) pair, lazily seeds last_number from the highest
     * existing record matching the format template (continuing across date tokens).
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @param  string  $type  Logical sequence key (e.g. 'invoice', 'order', 'service', 'registrant')
     * @param  string  $column  Target column storing the generated number
     * @param  string  $format  Template supporting {number}, {year}, {month}, {day}
     * @param  int  $padding  Minimum digit width for {number}
     * @param  int  $increment  Step size (clamped to >= 1)
     * @return string
     */
    public static function generate(
        string $modelClass,
        string $type,
        string $column,
        string $format,
        int $padding,
        int $increment,
    ): string {
        $increment = max(1, $increment);
        $padding = max(0, $padding);
        $hasNumberToken = str_contains($format, '{number}');

        return DB::transaction(function () use ($modelClass, $type, $column, $format, $padding, $increment, $hasNumberToken) {
            $sequence = NumberSequence::where('type', $type)
                ->where('format', $format)
                ->lockForUpdate()
                ->first();

            if (!$sequence) {
                $seedNumber = $hasNumberToken
                    ? self::resolveMaxExistingNumber($modelClass, $column, $format)
                    : 0;

                $now = now();
                DB::table('number_sequences')->insertOrIgnore([
                    'type' => $type,
                    'format' => $format,
                    'last_number' => $seedNumber,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $sequence = NumberSequence::where('type', $type)
                    ->where('format', $format)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $nextNumber = $sequence->last_number + $increment;
            $candidate = self::formatNumber($format, $nextNumber, $padding);

            // Self-healing collision guard: advance sequence instead of appending "-1".
            while ($modelClass::where($column, $candidate)->exists()) {
                $nextNumber += $increment;
                $candidate = $hasNumberToken
                    ? self::formatNumber($format, $nextNumber, $padding)
                    : self::formatNumber($format, $nextNumber, $padding) . '-' . $nextNumber;
            }

            $sequence->last_number = $nextNumber;
            $sequence->save();

            return $candidate;
        });
    }

    /**
     * Format a document number from template tokens.
     */
    public static function formatNumber(string $format, int $number, int $padding): string
    {
        $paddedNumber = str_pad((string) $number, $padding, '0', STR_PAD_LEFT);

        return str_replace(
            ['{number}', '{day}', '{month}', '{year}'],
            [
                $paddedNumber,
                date('d'),
                date('m'),
                date('Y'),
            ],
            $format,
        );
    }

    /**
     * Scan existing records matching the raw format template and return the highest {number}.
     * Date tokens ({year}, {month}, {day}) match any digits so numbering continues across periods.
     * Anchored regex (^...$) ignores legacy collision-suffixed values like "INV-1000-1".
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @param  string  $column
     * @param  string  $format
     * @return int
     */
    public static function resolveMaxExistingNumber(string $modelClass, string $column, string $format): int
    {
        [$regex, $likePrefix] = self::buildPattern($format);

        if ($regex === null) {
            return 0;
        }

        /** @var \Illuminate\Database\Eloquent\Model $model */
        $model = new $modelClass();
        $keyName = $model->getKeyName();

        $query = $modelClass::query()
            ->select([$keyName, $column])
            ->whereNotNull($column);

        if ($likePrefix !== '') {
            $escapedPrefix = addcslashes($likePrefix, '\\%_');
            $query->where($column, 'like', $escapedPrefix . '%');
        }

        $max = 0;

        $query->chunkById(1000, function ($rows) use ($column, $regex, &$max) {
            foreach ($rows as $row) {
                $value = (string) $row->{$column};
                if (preg_match($regex, $value, $matches) && isset($matches['number'])) {
                    $num = (int) $matches['number'];
                    if ($num > $max) {
                        $max = $num;
                    }
                }
            }
        });

        return $max;
    }

    /**
     * Compile a format template into an anchored PCRE regex and static SQL LIKE prefix.
     *
     * @return array{0: string|null, 1: string}
     */
    public static function buildPattern(string $format): array
    {
        $tokens = preg_split(
            '/(\{number\}|\{year\}|\{month\}|\{day\})/',
            $format,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY,
        );

        if ($tokens === false || empty($tokens)) {
            return [null, ''];
        }

        $regexParts = [];
        $likePrefix = '';
        $prefixClosed = false;
        $capturedNumber = false;

        foreach ($tokens as $token) {
            if ($token === '{number}') {
                $prefixClosed = true;
                if (!$capturedNumber) {
                    $regexParts[] = '(?<number>\d+)';
                    $capturedNumber = true;
                } else {
                    $regexParts[] = '\d+';
                }
            } elseif ($token === '{year}') {
                $prefixClosed = true;
                $regexParts[] = '\d{4}';
            } elseif ($token === '{month}') {
                $prefixClosed = true;
                $regexParts[] = '\d{2}';
            } elseif ($token === '{day}') {
                $prefixClosed = true;
                $regexParts[] = '\d{2}';
            } else {
                if (!$prefixClosed) {
                    $likePrefix .= $token;
                }
                $regexParts[] = preg_quote($token, '/');
            }
        }

        if (!$capturedNumber) {
            return [null, $likePrefix];
        }

        return ['/^' . implode('', $regexParts) . '$/', $likePrefix];
    }
}
