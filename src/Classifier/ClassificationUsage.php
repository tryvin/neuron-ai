<?php

declare(strict_types=1);

namespace NeuronAI\Classifier;

use JsonSerializable;

use function array_filter;
use function is_null;

class ClassificationUsage implements JsonSerializable
{
    public function __construct(
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly int $cachedInputTokens = 0,
        public readonly int $reasoningTokens = 0,
        public readonly int $cacheWriteTokens = 0,
        public readonly ?string $inputCost = null,
        public readonly ?string $outputCost = null,
        public readonly ?string $totalCost = null,
        public readonly ?string $currency = null,
    ) {
    }

    public function getTotal(): int
    {
        return $this->inputTokens + $this->outputTokens;
    }

    /**
     * @return array<string, int|string>
     */
    public function jsonSerialize(): array
    {
        return array_filter([
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'cached_input_tokens' => $this->cachedInputTokens,
            'reasoning_tokens' => $this->reasoningTokens,
            'cache_write_tokens' => $this->cacheWriteTokens,
            'input_cost' => $this->inputCost,
            'output_cost' => $this->outputCost,
            'total_cost' => $this->totalCost,
            'currency' => $this->currency,
        ], static fn (int|string|null $value): bool => !is_null($value));
    }
}
