<?php

declare(strict_types=1);

namespace NeuronAI\Classifier\TypeSafeAI;

use InvalidArgumentException;
use JsonException;
use NeuronAI\Classifier\Boolean;
use NeuronAI\Classifier\BooleanResult;
use NeuronAI\Classifier\Choice;
use NeuronAI\Classifier\ChoiceResult;
use NeuronAI\Classifier\ClassificationRequest;
use NeuronAI\Classifier\ClassificationResult;
use NeuronAI\Classifier\ClassificationUsage;
use NeuronAI\Classifier\ClassifierInterface;
use NeuronAI\Classifier\Score;
use NeuronAI\Classifier\ScoreResult;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\HttpClient\GuzzleHttpClient;
use NeuronAI\HttpClient\HasHttpClient;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\HttpClient\HttpMethod;
use NeuronAI\HttpClient\HttpRequest;

use function array_diff_key;
use function count;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function max;
use function preg_split;
use function rtrim;
use function str_contains;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function stripos;
use function strpos;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

class TypeSafeAI implements ClassifierInterface
{
    use HasHttpClient;

    protected string $baseUri = 'https://api.typesafe.ai/v1';

    public function __construct(
        protected string $key,
        protected string $model = 'jev-latest',
        ?HttpClientInterface $httpClient = null,
    ) {
        if (trim($key) === '') {
            throw new InvalidArgumentException('TypeSafeAI requires a non-empty API key.');
        }

        if (trim($model) === '') {
            throw new InvalidArgumentException('TypeSafeAI requires a non-empty model name.');
        }

        $this->httpClient = $httpClient ?? new GuzzleHttpClient();
    }

    /**
     * @throws ProviderException
     * @throws HttpException
     * @throws JsonException
     */
    public function classify(ClassificationRequest $request): ClassificationResult
    {
        $questions = [];

        foreach ($request->questions as $id => $question) {
            $questions[$id] = $this->mapQuestion($id, $question);
        }

        $response = $this->httpClient->request(new HttpRequest(
            method: HttpMethod::POST,
            uri: $this->baseUri.'/systemone',
            headers: [
                'Authorization' => 'Bearer '.$this->key,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            // Structured state may contain "contents"; force JSON instead of multipart inference.
            body: json_encode([
                'model' => $this->model,
                'state' => $request->input,
                'questions' => $questions,
            ], JSON_THROW_ON_ERROR),
        ));

        try {
            $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ProviderException('TypeSafeAI returned invalid JSON.', 0, $exception);
        }

        if (!is_array($data) || !isset($data['answers']) || !is_array($data['answers'])) {
            throw new ProviderException('TypeSafeAI response must contain an answers map.');
        }

        if (count($data['answers']) !== count($request->questions)
            || array_diff_key($request->questions, $data['answers']) !== []) {
            throw new ProviderException('TypeSafeAI answers must match the requested question identifiers.');
        }

        $answers = [];

        foreach ($request->questions as $id => $question) {
            $answers[$id] = $this->mapAnswer($id, $question, $data['answers'][$id]);
        }

        $usage = $this->parseUsage($data['usage'] ?? null, $data['currency'] ?? null);

        return new ClassificationResult($request, $answers, $usage);
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapQuestion(string $id, Choice|Score|Boolean $question): array
    {
        $mapped = [
            'type' => $this->questionType($question),
            'instructions' => $question->instructions,
        ];

        if ($question instanceof Choice) {
            if (count($question->options) > 255) {
                throw new InvalidArgumentException("TypeSafeAI choice '{$id}' supports at most 255 options.");
            }

            $mapped['criteria'] = $question->options;
        } elseif ($question instanceof Score) {
            if (count($question->levels) > 10) {
                throw new InvalidArgumentException("TypeSafeAI score '{$id}' supports at most 10 levels.");
            }

            $mapped['criteria'] = $question->levels;
        }

        return $mapped;
    }

    /**
     * @throws ProviderException
     */
    protected function mapAnswer(string $id, Choice|Score|Boolean $question, mixed $answer): ChoiceResult|ScoreResult|BooleanResult
    {
        $type = $this->questionType($question);

        if (!is_array($answer) || ($answer['type'] ?? null) !== $type) {
            throw new ProviderException("TypeSafeAI answer '{$id}' must have type '{$type}'.");
        }

        try {
            if ($question instanceof Boolean) {
                $probability = $answer['noul'] ?? null;

                if (!is_int($probability) && !is_float($probability)) {
                    throw new InvalidArgumentException('The noul probability must be a number.');
                }

                return new BooleanResult($question, $probability);
            }

            $probabilities = $answer['probabilities'] ?? null;

            if (!is_array($probabilities)) {
                throw new InvalidArgumentException('The probabilities field must contain a distribution.');
            }

            return $question instanceof Choice
                ? new ChoiceResult($question, $probabilities)
                : new ScoreResult($question, $probabilities);
        } catch (InvalidArgumentException $exception) {
            throw new ProviderException("Invalid TypeSafeAI answer '{$id}': {$exception->getMessage()}", 0, $exception);
        }
    }

    protected function questionType(Choice|Score|Boolean $question): string
    {
        return match (true) {
            $question instanceof Choice => 'choice',
            $question instanceof Score => 'score',
            $question instanceof Boolean => 'noul',
        };
    }

    protected function parseUsage(mixed $usage, mixed $payloadCurrency = null): ?ClassificationUsage
    {
        if (!is_array($usage) || $usage === []) {
            return null;
        }

        $inputCost = $this->parseCost($usage['input_cost'] ?? null);
        $outputCost = $this->parseCost($usage['output_cost'] ?? null);
        $totalCost = $this->parseCost($usage['cost'] ?? $usage['total_cost'] ?? null);

        $currency = $usage['currency'] ?? $payloadCurrency;
        $currency = is_string($currency) && trim($currency) !== '' ? trim($currency) : null;

        if ($currency === null && ($inputCost !== null || $outputCost !== null || $totalCost !== null)) {
            $currency = 'USD';
        }

        return new ClassificationUsage(
            inputTokens: $this->parseTokens($usage['input_tokens'] ?? null),
            outputTokens: $this->parseTokens($usage['output_tokens'] ?? null),
            cachedInputTokens: $this->parseTokens(
                $usage['cached_input_tokens'] ?? $this->usageDetail($usage, 'input_tokens_details', 'cached_tokens'),
            ),
            reasoningTokens: $this->parseTokens(
                $usage['reasoning_tokens'] ?? $this->usageDetail($usage, 'output_tokens_details', 'reasoning_tokens'),
            ),
            cacheWriteTokens: $this->parseTokens($usage['cache_write_tokens'] ?? null),
            inputCost: $inputCost,
            outputCost: $outputCost,
            totalCost: $totalCost,
            currency: $currency,
        );
    }

    /**
     * @param array<string, mixed> $usage
     */
    protected function usageDetail(array $usage, string $group, string $key): mixed
    {
        $details = $usage[$group] ?? null;

        return is_array($details) ? ($details[$key] ?? null) : null;
    }

    protected function parseTokens(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_float($value) && is_finite($value)) {
            return max(0, (int) $value);
        }

        if (is_string($value) && is_numeric($value) && is_finite((float) $value)) {
            return max(0, (int) $value);
        }

        return 0;
    }

    protected function parseCost(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value) && is_finite($value)) {
            $encoded = json_encode($value);

            return is_string($encoded) ? $this->decimalString($encoded) : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed !== '' && is_numeric($trimmed) && is_finite((float) $trimmed)) {
                return $this->decimalString($trimmed);
            }
        }

        return null;
    }

    protected function decimalString(string $value): string
    {
        if (stripos($value, 'e') === false) {
            return $value;
        }

        $parts = preg_split('/[eE]/', $value);

        if ($parts === false || count($parts) !== 2) {
            return $value;
        }

        $mantissa = $parts[0];
        $exponent = (int) $parts[1];
        $sign = str_starts_with($mantissa, '-') ? '-' : '';
        $digits = str_replace('.', '', ltrim($mantissa, '+-'));
        $dot = strpos($mantissa, '.');
        $point = ($dot === false ? strlen($digits) : $dot) + $exponent;

        $decimal = match (true) {
            $point <= 0 => '0.'.str_repeat('0', -$point).$digits,
            $point >= strlen($digits) => $digits.str_repeat('0', $point - strlen($digits)),
            default => substr($digits, 0, $point).'.'.substr($digits, $point),
        };

        if (str_contains($decimal, '.')) {
            $decimal = rtrim(rtrim($decimal, '0'), '.');
        }

        return $sign.$decimal;
    }
}
