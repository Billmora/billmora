<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\Plugin;
use App\Models\Tld;
use App\Models\TldPrice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TldPricingSyncService
{
    /**
     * Build a preview of TLDs and calculated prices without mutating the database.
     *
     * @param  \App\Models\Plugin  $plugin
     * @param  array<string, array<string, mixed>>  $remotePricing
     * @param  \Illuminate\Support\Collection<int, \App\Models\Currency>  $targetCurrencies
     * @param  string  $markupType  'percent' or 'fixed'
     * @param  float  $markupValue
     * @param  string  $rounding  'none', 'ceil', 'dot_99', or 'nearest_1000'
     * @param  string  $search
     * @return array<int, array<string, mixed>>
     */
    public function buildPreview(
        Plugin $plugin,
        array $remotePricing,
        Collection $targetCurrencies,
        string $markupType = 'percent',
        float $markupValue = 0.0,
        string $rounding = 'none',
        string $search = '',
    ): array {
        $allCurrencies = Currency::all()->keyBy(fn (Currency $c) => strtoupper($c->code));
        $existingTlds = Tld::with('prices')->get()->keyBy(fn (Tld $t) => ltrim(strtolower($t->tld), '.'));

        $searchTerms = collect(explode(',', strtolower($search)))
            ->map(fn (string $term) => ltrim(trim($term), '.'))
            ->filter()
            ->values()
            ->all();

        $rows = [];

        ksort($remotePricing);

        foreach ($remotePricing as $rawTld => $pricing) {
            $tldKey = ltrim(strtolower(trim($rawTld)), '.');
            if ($tldKey === '') {
                continue;
            }

            if (!empty($searchTerms)) {
                $segments = explode('.', $tldKey);
                $matched = false;
                foreach ($searchTerms as $term) {
                    if ($tldKey === $term || in_array($term, $segments, true)) {
                        $matched = true;
                        break;
                    }
                }

                if (!$matched) {
                    continue;
                }
            }

            $sourceCode = strtoupper((string) ($pricing['currency'] ?? 'USD'));
            $sourceCurrency = $allCurrencies->get($sourceCode);
            $existing = $existingTlds->get($tldKey);

            $calculated = [];
            foreach ($targetCurrencies as $targetCurrency) {
                $calculated[$targetCurrency->code] = [
                    'register_price' => $this->calculateFinalPrice(
                        (float) ($pricing['register_price'] ?? 0),
                        $markupType,
                        $markupValue,
                        $rounding,
                        $sourceCurrency,
                        $targetCurrency,
                    ),
                    'transfer_price' => $this->calculateFinalPrice(
                        (float) ($pricing['transfer_price'] ?? 0),
                        $markupType,
                        $markupValue,
                        $rounding,
                        $sourceCurrency,
                        $targetCurrency,
                    ),
                    'renew_price' => $this->calculateFinalPrice(
                        (float) ($pricing['renew_price'] ?? 0),
                        $markupType,
                        $markupValue,
                        $rounding,
                        $sourceCurrency,
                        $targetCurrency,
                    ),
                ];
            }

            $currentPrices = [];
            if ($existing) {
                foreach ($existing->prices as $price) {
                    $currentPrices[$price->currency] = [
                        'register_price' => (float) $price->register_price,
                        'transfer_price' => (float) $price->transfer_price,
                        'renew_price' => (float) $price->renew_price,
                    ];
                }
            }

            $rows[] = [
                'tld' => $tldKey,
                'is_new' => $existing === null,
                'existing_id' => $existing?->id,
                'source_currency' => $sourceCode,
                'source_currency_missing' => $sourceCurrency === null && $targetCurrencies->contains(fn (Currency $c) => strtoupper($c->code) !== $sourceCode),
                'remote' => [
                    'register_price' => (float) ($pricing['register_price'] ?? 0),
                    'transfer_price' => (float) ($pricing['transfer_price'] ?? 0),
                    'renew_price' => (float) ($pricing['renew_price'] ?? 0),
                ],
                'current' => $currentPrices,
                'calculated' => $calculated,
                'min_years' => (int) ($pricing['min_years'] ?? 1),
                'max_years' => (int) ($pricing['max_years'] ?? 10),
            ];
        }

        return $rows;
    }

    /**
     * Persist selected TLDs and calculated pricing across target currencies.
     *
     * @param  \App\Models\Plugin  $plugin
     * @param  array<string, array<string, mixed>>  $remotePricing
     * @param  array<int, string>  $selectedTlds
     * @param  \Illuminate\Support\Collection<int, \App\Models\Currency>  $targetCurrencies
     * @param  array{
     *     markup_type?: string,
     *     markup_value?: float,
     *     rounding?: string,
     *     default_status?: string,
     *     assign_registrar?: bool,
     * }  $options
     * @return array{created: int, updated: int, skipped: int}
     */
    public function sync(
        Plugin $plugin,
        array $remotePricing,
        array $selectedTlds,
        Collection $targetCurrencies,
        array $options = [],
    ): array {
        $markupType = $options['markup_type'] ?? 'percent';
        $markupValue = (float) ($options['markup_value'] ?? 0.0);
        $rounding = $options['rounding'] ?? 'none';
        $defaultStatus = in_array($options['default_status'] ?? 'hidden', ['visible', 'hidden'], true)
            ? $options['default_status']
            : 'hidden';
        $assignRegistrar = (bool) ($options['assign_registrar'] ?? false);

        $allCurrencies = Currency::all()->keyBy(fn (Currency $c) => strtoupper($c->code));
        $normalizedSelected = collect($selectedTlds)
            ->map(fn ($t) => ltrim(strtolower(trim((string) $t)), '.'))
            ->filter()
            ->unique()
            ->values();

        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        DB::transaction(function () use (
            $plugin,
            $remotePricing,
            $normalizedSelected,
            $targetCurrencies,
            $allCurrencies,
            $markupType,
            $markupValue,
            $rounding,
            $defaultStatus,
            $assignRegistrar,
            &$stats
        ) {
            foreach ($normalizedSelected as $tldKey) {
                $pricing = $remotePricing[$tldKey] ?? null;
                if (!$pricing) {
                    $stats['skipped']++;
                    continue;
                }

                $sourceCode = strtoupper((string) ($pricing['currency'] ?? 'USD'));
                $sourceCurrency = $allCurrencies->get($sourceCode);

                $tld = Tld::where('tld', $tldKey)->first();
                if (!$tld) {
                    $tld = Tld::create([
                        'tld' => $tldKey,
                        'plugin_id' => $plugin->id,
                        'min_years' => max(1, (int) ($pricing['min_years'] ?? 1)),
                        'max_years' => max(1, min(10, (int) ($pricing['max_years'] ?? 10))),
                        'grace_period_days' => 0,
                        'redemption_period_days' => 0,
                        'status' => $defaultStatus,
                    ]);
                    $stats['created']++;
                } else {
                    if ($assignRegistrar && $tld->plugin_id !== $plugin->id) {
                        $tld->update(['plugin_id' => $plugin->id]);
                    }
                    $stats['updated']++;
                }

                foreach ($targetCurrencies as $targetCurrency) {
                    $registerPrice = $this->calculateFinalPrice(
                        (float) ($pricing['register_price'] ?? 0),
                        $markupType,
                        $markupValue,
                        $rounding,
                        $sourceCurrency,
                        $targetCurrency,
                    );
                    $transferPrice = $this->calculateFinalPrice(
                        (float) ($pricing['transfer_price'] ?? 0),
                        $markupType,
                        $markupValue,
                        $rounding,
                        $sourceCurrency,
                        $targetCurrency,
                    );
                    $renewPrice = $this->calculateFinalPrice(
                        (float) ($pricing['renew_price'] ?? 0),
                        $markupType,
                        $markupValue,
                        $rounding,
                        $sourceCurrency,
                        $targetCurrency,
                    );

                    TldPrice::updateOrCreate(
                        [
                            'tld_id' => $tld->id,
                            'currency' => $targetCurrency->code,
                        ],
                        [
                            'register_price' => $registerPrice,
                            'transfer_price' => $transferPrice,
                            'renew_price' => $renewPrice,
                        ],
                    );
                }
            }
        });

        return $stats;
    }

    /**
     * Apply currency conversion, markup, and rounding to a single wholesale price.
     */
    public function calculateFinalPrice(
        float $rawPrice,
        string $markupType,
        float $markupValue,
        string $rounding,
        ?Currency $sourceCurrency,
        Currency $targetCurrency,
    ): float {
        $price = max(0.0, $rawPrice);

        if (
            $sourceCurrency
            && strtoupper($sourceCurrency->code) !== strtoupper($targetCurrency->code)
            && (float) $sourceCurrency->base_rate > 0
            && (float) $targetCurrency->base_rate > 0
        ) {
            $price = ($price / (float) $sourceCurrency->base_rate) * (float) $targetCurrency->base_rate;
        }

        if ($markupType === 'percent') {
            $price *= (1 + ($markupValue / 100));
        } elseif ($markupType === 'fixed') {
            $price += $markupValue;
        }

        $price = max(0.0, $price);

        return match ($rounding) {
            'ceil' => (float) ceil($price),
            'dot_99' => round(floor($price) + 0.99, 2),
            'nearest_1000' => (float) (ceil($price / 1000) * 1000),
            default => round($price, 2),
        };
    }
}
