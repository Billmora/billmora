<?php

namespace App\Support;

use App\Models\Package;
use App\Models\Service;
use App\Models\VariantOption;

final readonly class ServiceCheckoutContext
{
    /**
     * @param  \App\Models\Package|null  $package
     * @param  array<int|string, int|string|array<int, int|string>|null>  $variantSelections
     * @param  array<string, mixed>  $variants  Resolved map of [variant_code => option_value|option_value[]]
     * @param  array<string, mixed>  $configuration  Submitted checkout schema input (populated during validateBeforeCart)
     * @param  array<string, mixed>  $fields  Submitted custom package fields (populated during validateBeforeCart)
     * @param  \App\Models\Service|null  $service  Existing service when editing or viewing
     */
    public function __construct(
        public ?Package $package = null,
        public array $variantSelections = [],
        public array $variants = [],
        public array $configuration = [],
        public array $fields = [],
        public ?Service $service = null,
    ) {}

    /**
     * Build a context instance and resolve selected variant options into [variant_code => value].
     *
     * @param  \App\Models\Package|null  $package
     * @param  array<int|string, mixed>  $variantSelections
     * @param  array<string, mixed>  $configuration
     * @param  array<string, mixed>  $fields
     * @param  \App\Models\Service|null  $service
     * @return self
     */
    public static function from(
        ?Package $package = null,
        array $variantSelections = [],
        array $configuration = [],
        array $fields = [],
        ?Service $service = null,
    ): self {
        $resolvedPackage = $package ?? $service?->package;
        $rawSelections = !empty($variantSelections)
            ? $variantSelections
            : ($service?->variant_selections ?? []);

        return new self(
            package: $resolvedPackage,
            variantSelections: $rawSelections,
            variants: self::resolveVariants($rawSelections),
            configuration: $configuration,
            fields: $fields,
            service: $service,
        );
    }

    /**
     * Clone this context with submitted checkout configuration and custom fields.
     * Reuses already-resolved variants without re-querying the database.
     *
     * @param  array<string, mixed>  $configuration
     * @param  array<string, mixed>  $fields
     * @return self
     */
    public function withInput(array $configuration, array $fields = []): self
    {
        return new self(
            package: $this->package,
            variantSelections: $this->variantSelections,
            variants: $this->variants,
            configuration: $configuration,
            fields: $fields,
            service: $this->service,
        );
    }

    /**
     * Retrieve a resolved variant value by its variant code.
     *
     * @param  string  $code
     * @param  mixed  $default
     * @return mixed
     */
    public function variant(string $code, mixed $default = null): mixed
    {
        return $this->variants[$code] ?? $default;
    }

    /**
     * Get the package provisioning config merged with resolved variant overrides.
     * Variant values take precedence over base package configuration.
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return array_merge(
            $this->package?->provisioning_config ?? [],
            $this->variants,
        );
    }

    /**
     * Resolve raw variant selections ([variant_id => option_id|option_id[]])
     * into a map keyed by variant code ([variant_code => value|value[]]).
     *
     * @param  array<int|string, mixed>  $variantSelections
     * @return array<string, mixed>
     */
    public static function resolveVariants(array $variantSelections): array
    {
        if (empty($variantSelections)) {
            return [];
        }

        $optionIds = collect($variantSelections)
            ->flatten()
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($optionIds)) {
            return [];
        }

        $options = VariantOption::with('variant')
            ->whereIn('id', $optionIds)
            ->get()
            ->keyBy('id');

        $resolved = [];

        foreach ($variantSelections as $selection) {
            $ids = is_array($selection) ? $selection : [$selection];

            foreach ($ids as $optionId) {
                if ($optionId === null || $optionId === '') {
                    continue;
                }

                $option = $options->get((int) $optionId);
                $variant = $option?->variant;
                $code = $variant?->code;

                if (!$option || !$variant || empty($code)) {
                    continue;
                }

                if ($variant->type === 'checkbox') {
                    $resolved[$code][] = $option->value;
                } else {
                    $resolved[$code] = $option->value;
                }
            }
        }

        return $resolved;
    }
}
