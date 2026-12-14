<?php

namespace App\Modules\Pets\Needs;

use InvalidArgumentException;

final readonly class NeedDefinition
{
    /**
     * @var array<string, int>
     */
    private const DEPLETION_HOURS = [
        'hunger' => 24,
        'thirst' => 16,
        'happiness' => 48,
    ];

    private function __construct(
        public string $key,
        public int $depletionHours,
    ) {}

    public static function for(string $key): self
    {
        $depletionHours = self::DEPLETION_HOURS[$key] ?? throw new InvalidArgumentException(
            "Unknown pet need [{$key}].",
        );

        return new self($key, $depletionHours);
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::DEPLETION_HOURS);
    }
}
