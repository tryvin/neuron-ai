<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Classifier;

use JsonSerializable;
use NeuronAI\Classifier\ClassificationUsage;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function json_encode;

use const JSON_THROW_ON_ERROR;

class ClassificationUsageTest extends TestCase
{
    public function test_defaults_are_empty_and_cost_fields_stay_null(): void
    {
        $usage = new ClassificationUsage();

        self::assertSame(0, $usage->inputTokens);
        self::assertSame(0, $usage->outputTokens);
        self::assertSame(0, $usage->cachedInputTokens);
        self::assertSame(0, $usage->reasoningTokens);
        self::assertSame(0, $usage->cacheWriteTokens);
        self::assertNull($usage->inputCost);
        self::assertNull($usage->outputCost);
        self::assertNull($usage->totalCost);
        self::assertNull($usage->currency);
        self::assertSame(0, $usage->getTotal());
    }

    public function test_serializes_with_the_shared_snake_case_keys_and_omits_nulls(): void
    {
        $usage = new ClassificationUsage(
            inputTokens: 120,
            outputTokens: 8,
            cachedInputTokens: 10,
            reasoningTokens: 2,
            cacheWriteTokens: 5,
            inputCost: '0.00018',
            outputCost: '0.00002',
            totalCost: '0.0002',
            currency: 'USD',
        );

        self::assertInstanceOf(JsonSerializable::class, $usage);
        self::assertSame(128, $usage->getTotal());
        self::assertSame([
            'input_tokens' => 120,
            'output_tokens' => 8,
            'cached_input_tokens' => 10,
            'reasoning_tokens' => 2,
            'cache_write_tokens' => 5,
            'input_cost' => '0.00018',
            'output_cost' => '0.00002',
            'total_cost' => '0.0002',
            'currency' => 'USD',
        ], $usage->jsonSerialize());
        self::assertSame('{"input_tokens":120,"output_tokens":8,"cached_input_tokens":10,"reasoning_tokens":2,"cache_write_tokens":5,"input_cost":"0.00018","output_cost":"0.00002","total_cost":"0.0002","currency":"USD"}', json_encode($usage, JSON_THROW_ON_ERROR));
    }

    public function test_omits_unset_cost_metadata_from_json(): void
    {
        $usage = new ClassificationUsage(inputTokens: 312, outputTokens: 48);

        self::assertSame([
            'input_tokens' => 312,
            'output_tokens' => 48,
            'cached_input_tokens' => 0,
            'reasoning_tokens' => 0,
            'cache_write_tokens' => 0,
        ], $usage->jsonSerialize());
    }

    public function test_usage_is_immutable(): void
    {
        $property = new ReflectionProperty(ClassificationUsage::class, 'inputTokens');

        self::assertTrue($property->isReadOnly());
    }
}
