<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Classifier\TypeSafeAI;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use NeuronAI\Classifier\Boolean;
use NeuronAI\Classifier\Choice;
use NeuronAI\Classifier\ClassificationRequest;
use NeuronAI\Classifier\ClassificationUsage;
use NeuronAI\Classifier\Score;
use NeuronAI\Classifier\TypeSafeAI\TypeSafeAI;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\HttpClient\GuzzleHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionObject;
use ReflectionProperty;

use function array_fill;
use function array_map;
use function file_get_contents;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

class TypeSafeAITest extends TestCase
{
    public function test_classifies_all_three_primitives_in_one_authenticated_request(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, body: file_get_contents(__DIR__.'/fixtures/systemone.json')),
        ]));
        $stack->push(Middleware::history($history));
        $classifier = new TypeSafeAI(key: 'test-key', httpClient: new GuzzleHttpClient(handler: $stack));
        $input = ['ticket' => 'Please refund my missing package.', 'customer' => ['orders' => 2]];
        $questions = [
            'department' => new Choice('Which department?', ['billing' => 'Payments', 'shipping' => 'Deliveries']),
            'severity' => new Score('How severe?', ['Cosmetic', 'Workaround available', 'Blocked']),
            'refund' => new Boolean('Is a refund requested?'),
        ];

        $result = $classifier->classify(new ClassificationRequest($input, $questions));

        self::assertSame('shipping', $result->choice('department')->choice);
        self::assertSame(0.8, $result->choice('department')->distribution->probabilities['shipping']);
        self::assertEqualsWithDelta(1.6, $result->score('severity')->score, 1e-12);
        self::assertSame([2 => 0.65, 0 => 0.05, 1 => 0.3], $result->score('severity')->distribution->probabilities);
        self::assertSame(0.92, $result->boolean('refund')->probability);
        self::assertSame($questions['refund'], $result->boolean('refund')->definition);
        self::assertInstanceOf(ClassificationUsage::class, $result->getUsage());
        self::assertSame(312, $result->usage->inputTokens);
        self::assertSame(48, $result->usage->outputTokens);
        self::assertSame(360, $result->getUsage()->getTotal());
        self::assertNull($result->getUsage()->totalCost);
        self::assertNull($result->getUsage()->currency);
        self::assertCount(1, $history);
        $sent = $history[0]['request'];
        self::assertSame('POST', $sent->getMethod());
        self::assertSame('https://api.typesafe.ai/v1/systemone', (string) $sent->getUri());
        self::assertSame('Bearer test-key', $sent->getHeaderLine('Authorization'));
        self::assertSame('application/json', $sent->getHeaderLine('Content-Type'));
        self::assertSame('application/json', $sent->getHeaderLine('Accept'));
        self::assertSame([
            'model' => 'jev-latest',
            'state' => $input,
            'questions' => [
                'department' => [
                    'type' => 'choice',
                    'instructions' => 'Which department?',
                    'criteria' => ['billing' => 'Payments', 'shipping' => 'Deliveries'],
                ],
                'severity' => [
                    'type' => 'score',
                    'instructions' => 'How severe?',
                    'criteria' => ['Cosmetic', 'Workaround available', 'Blocked'],
                ],
                'refund' => ['type' => 'noul', 'instructions' => 'Is a refund requested?'],
            ],
        ], json_decode((string) $sent->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_http_client_replacement_preserves_authentication_and_custom_model(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, body: '{"answers":{"check":{"type":"noul","noul":0}}}'),
        ]));
        $stack->push(Middleware::history($history));
        $classifier = (new TypeSafeAI(key: 'test-key', model: 'custom-model'))
            ->setHttpClient(new GuzzleHttpClient(handler: $stack));

        $result = $classifier->classify(new ClassificationRequest('Plain text', ['check' => new Boolean('True?')]));

        self::assertSame(0.0, $result->boolean('check')->probability);
        self::assertSame('Bearer test-key', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertSame('https://api.typesafe.ai/v1/systemone', (string) $history[0]['request']->getUri());
        $payload = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('custom-model', $payload['model']);
        self::assertSame('Plain text', $payload['state']);
    }

    public function test_calls_do_not_leak_questions_input_or_credentials(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, body: '{"answers":{"first":{"type":"noul","noul":0}}}'),
            new Response(200, body: '{"answers":{"second":{"type":"noul","noul":1}}}'),
            new Response(200, body: '{"answers":{"first":{"type":"noul","noul":0}}}'),
        ]));
        $stack->push(Middleware::history($history));
        $client = new GuzzleHttpClient(handler: $stack);
        $first = new TypeSafeAI(key: 'first-key', httpClient: $client);
        $second = new TypeSafeAI(key: 'second-key', httpClient: $client);

        $first->classify(new ClassificationRequest('First input', ['first' => new Boolean('First?')]));
        $result = $second->classify(new ClassificationRequest(['Second input'], ['second' => new Boolean('Second?')]));
        $first->classify(new ClassificationRequest('Third input', ['first' => new Boolean('Third?')]));

        self::assertSame(1.0, $result->boolean('second')->probability);
        self::assertSame('Bearer first-key', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertSame('Bearer second-key', $history[1]['request']->getHeaderLine('Authorization'));
        self::assertSame('Bearer first-key', $history[2]['request']->getHeaderLine('Authorization'));
        $payload = json_decode((string) $history[1]['request']->getBody(), true);
        self::assertSame(['Second input'], $payload['state']);
        self::assertSame(['second' => ['type' => 'noul', 'instructions' => 'Second?']], $payload['questions']);
        $payload = json_decode((string) $history[2]['request']->getBody(), true);
        self::assertSame('Third input', $payload['state']);
        self::assertSame('Third?', $payload['questions']['first']['instructions']);
    }

    public function test_structured_state_is_never_inferred_as_multipart(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, body: '{"answers":{"check":{"type":"noul","noul":0}}}'),
        ]));
        $stack->push(Middleware::history($history));
        $input = ['contents' => 'This is application data, not an upload.'];

        (new TypeSafeAI('test-key', httpClient: new GuzzleHttpClient(handler: $stack)))
            ->classify(new ClassificationRequest($input, ['check' => new Boolean('True?')]));

        self::assertSame('application/json', $history[0]['request']->getHeaderLine('Content-Type'));
        self::assertSame($input, json_decode((string) $history[0]['request']->getBody(), true)['state']);
    }

    #[DataProvider('invalid_configuration')]
    public function test_rejects_invalid_configuration(string $key, string $model, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new TypeSafeAI($key, $model);
    }

    public static function invalid_configuration(): iterable
    {
        yield 'missing key' => ['', 'jev-latest', 'API key'];
        yield 'blank key' => [' ', 'jev-latest', 'API key'];
        yield 'missing model' => ['test-key', '', 'model name'];
    }

    #[DataProvider('oversized_questions')]
    public function test_provider_limits_fail_before_sending(Choice|Score $question, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->classifier('')->classify(new ClassificationRequest('Input', ['oversized' => $question]));
    }

    public static function oversized_questions(): iterable
    {
        $options = [];
        for ($index = 0; $index < 256; $index++) {
            $options['option_'.$index] = 'Option '.$index;
        }

        yield 'choice' => [new Choice('Which?', $options), "choice 'oversized' supports at most 255"];
        yield 'score' => [new Score('How much?', array_fill(0, 11, 'Level')), "score 'oversized' supports at most 10"];
    }

    #[DataProvider('malformed_responses')]
    public function test_rejects_malformed_responses(string $body, string $message): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage($message);

        $this->classifier($body)->classify(new ClassificationRequest('Input', ['check' => new Boolean('True?')]));
    }

    public static function malformed_responses(): iterable
    {
        yield 'invalid json' => ['not json', 'invalid JSON'];
        yield 'null response' => ['null', 'answers map'];
        yield 'scalar response' => ['42', 'answers map'];
        yield 'missing answers' => ['{}', 'answers map'];
        yield 'invalid answers' => ['{"answers":false}', 'answers map'];
        yield 'missing question' => ['{"answers":{}}', 'question identifiers'];
        yield 'extra question' => ['{"answers":{"check":{"type":"noul","noul":0.5},"extra":{}}}', 'question identifiers'];
        yield 'unknown question' => ['{"answers":{"other":{"type":"noul","noul":0.5}}}', 'question identifiers'];
        yield 'invalid answer' => ['{"answers":{"check":null}}', "answer 'check' must have type 'noul'"];
        yield 'missing type' => ['{"answers":{"check":{"noul":0.5}}}', "answer 'check' must have type 'noul'"];
        yield 'wrong type' => ['{"answers":{"check":{"type":"choice","noul":0.5}}}', "answer 'check' must have type 'noul'"];
        yield 'missing probability' => ['{"answers":{"check":{"type":"noul"}}}', "Invalid TypeSafeAI answer 'check'"];
        yield 'string probability' => ['{"answers":{"check":{"type":"noul","noul":"0.5"}}}', 'must be a number'];
        yield 'boolean probability' => ['{"answers":{"check":{"type":"noul","noul":true}}}', 'must be a number'];
        yield 'out of range' => ['{"answers":{"check":{"type":"noul","noul":1.1}}}', 'between zero and one'];
    }

    #[DataProvider('invalid_distributions')]
    public function test_response_distributions_must_match_the_definition(Choice|Score $question, array $answer, string $message): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage("Invalid TypeSafeAI answer 'check': ".$message);

        $this->classifier(json_encode(['answers' => ['check' => $answer]], JSON_THROW_ON_ERROR))
            ->classify(new ClassificationRequest('Input', ['check' => $question]));
    }

    public static function invalid_distributions(): iterable
    {
        $choice = new Choice('Which?', ['a' => 'A', 'b' => 'B']);
        $score = new Score('How much?', ['Low', 'High']);

        yield 'missing distribution' => [$choice, ['type' => 'choice'], 'The probabilities field'];
        yield 'scalar distribution' => [$score, ['type' => 'score', 'probabilities' => 1], 'The probabilities field'];
        yield 'missing option' => [$choice, ['type' => 'choice', 'probabilities' => ['a' => 1]], 'Choice probabilities'];
        yield 'unknown option' => [$choice, ['type' => 'choice', 'probabilities' => ['a' => 0.5, 'c' => 0.5]], 'Choice probabilities'];
        yield 'unknown level' => [$score, ['type' => 'score', 'probabilities' => [1 => 0.5, 2 => 0.5]], 'Score probabilities'];
        yield 'invalid mass' => [$score, ['type' => 'score', 'probabilities' => [0.1, 0.2]], 'Probabilities must sum to one'];
        yield 'string probabilities' => [$score, ['type' => 'score', 'probabilities' => ['0.5', '0.5']], 'Probabilities must be finite numbers'];
    }

    public function test_choice_ties_follow_the_shared_definition_order(): void
    {
        $classifier = $this->classifier('{"answers":{"check":{"type":"choice","choice":"b","probabilities":{"b":0.5,"a":0.5}}}}');

        $result = $classifier->classify(new ClassificationRequest('Input', [
            'check' => new Choice('Which?', ['a' => 'A', 'b' => 'B']),
        ]));

        self::assertSame('a', $result->choice('check')->choice);
    }

    public function test_questions_at_the_provider_limits_are_supported(): void
    {
        $options = [];
        $probabilities = [];
        for ($index = 0; $index < 255; $index++) {
            $id = 'option_'.$index;
            $options[$id] = 'Option '.$index;
            $probabilities[$id] = $index === 0 ? 1 : 0;
        }
        $scoreProbabilities = array_fill(0, 10, 0);
        $scoreProbabilities[9] = 1;
        $classifier = $this->classifier(json_encode(['answers' => [
            'choice' => ['type' => 'choice', 'probabilities' => $probabilities],
            'score' => ['type' => 'score', 'probabilities' => $scoreProbabilities],
        ]], JSON_THROW_ON_ERROR));

        $result = $classifier->classify(new ClassificationRequest('Input', [
            'choice' => new Choice('Which?', $options),
            'score' => new Score('How much?', array_fill(0, 10, 'Level')),
        ]));

        self::assertSame('option_0', $result->choice('choice')->choice);
        self::assertSame(9.0, $result->score('score')->score);
    }

    #[DataProvider('http_errors')]
    public function test_http_errors_preserve_the_response(int $status): void
    {
        $body = '{"detail":"Request failed"}';
        $classifier = new TypeSafeAI('test-key', httpClient: new GuzzleHttpClient(
            handler: HandlerStack::create(new MockHandler([new Response($status, body: $body)])),
        ));

        try {
            $classifier->classify(new ClassificationRequest('Input', ['check' => new Boolean('True?')]));
            self::fail('Expected an HTTP exception.');
        } catch (HttpException $exception) {
            self::assertNotNull($exception->response);
            self::assertSame($status, $exception->response->statusCode);
            self::assertSame($body, $exception->response->body);
        }
    }

    public static function http_errors(): iterable
    {
        yield [401];
        yield [422];
        yield [429];
        yield [529];
    }

    public function test_network_errors_remain_http_exceptions(): void
    {
        $classifier = new TypeSafeAI('test-key', httpClient: new GuzzleHttpClient(
            handler: HandlerStack::create(new MockHandler([
                new ConnectException('Connection failed', new Request('POST', 'https://api.typesafe.ai/v1/systemone')),
            ])),
        ));

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Connection failed');

        $classifier->classify(new ClassificationRequest('Input', ['check' => new Boolean('True?')]));
    }

    public function test_parses_full_usage_and_cost_metadata(): void
    {
        $body = json_encode([
            'answers' => ['refund' => ['type' => 'noul', 'noul' => 0.92]],
            'usage' => [
                'input_tokens' => 120,
                'output_tokens' => 8,
                'cached_input_tokens' => 20,
                'reasoning_tokens' => 3,
                'cache_write_tokens' => 4,
                'cost' => 0.0002,
                'currency' => 'EUR',
            ],
        ], JSON_THROW_ON_ERROR);

        $usage = $this->classifier($body)
            ->classify(new ClassificationRequest('Input', ['refund' => new Boolean('Refund?')]))
            ->getUsage();

        self::assertInstanceOf(ClassificationUsage::class, $usage);
        self::assertSame(120, $usage->inputTokens);
        self::assertSame(8, $usage->outputTokens);
        self::assertSame(20, $usage->cachedInputTokens);
        self::assertSame(3, $usage->reasoningTokens);
        self::assertSame(4, $usage->cacheWriteTokens);
        self::assertNull($usage->inputCost);
        self::assertNull($usage->outputCost);
        self::assertSame('0.0002', $usage->totalCost);
        self::assertSame('EUR', $usage->currency);
        self::assertSame(128, $usage->getTotal());
        self::assertSame([
            'input_tokens' => 120,
            'output_tokens' => 8,
            'cached_input_tokens' => 20,
            'reasoning_tokens' => 3,
            'cache_write_tokens' => 4,
            'total_cost' => '0.0002',
            'currency' => 'EUR',
        ], $usage->jsonSerialize());
    }

    public function test_cost_defaults_currency_to_usd_and_preserves_precision(): void
    {
        $body = json_encode([
            'answers' => ['refund' => ['type' => 'noul', 'noul' => 0.92]],
            'usage' => [
                'input_tokens' => '314',
                'output_tokens' => 33,
                'input_cost' => '0.00020000000000000001',
                'output_cost' => 0,
                'cost' => 0.000013188,
            ],
        ], JSON_THROW_ON_ERROR);

        $usage = $this->classifier($body)
            ->classify(new ClassificationRequest('Input', ['refund' => new Boolean('Refund?')]))
            ->getUsage();

        self::assertInstanceOf(ClassificationUsage::class, $usage);
        self::assertSame(314, $usage->inputTokens);
        self::assertSame(33, $usage->outputTokens);
        self::assertSame('0.00020000000000000001', $usage->inputCost);
        self::assertSame('0', $usage->outputCost);
        self::assertSame('0.000013188', $usage->totalCost);
        self::assertSame('USD', $usage->currency);
    }

    public function test_nested_usage_details_fill_cached_and_reasoning_tokens(): void
    {
        $body = json_encode([
            'answers' => ['refund' => ['type' => 'noul', 'noul' => 0.92]],
            'usage' => [
                'input_tokens' => 475,
                'output_tokens' => 74,
                'cost' => 0.00001995,
                'input_tokens_details' => ['cached_tokens' => 100],
                'output_tokens_details' => ['reasoning_tokens' => 12],
            ],
        ], JSON_THROW_ON_ERROR);

        $usage = $this->classifier($body)
            ->classify(new ClassificationRequest('Input', ['refund' => new Boolean('Refund?')]))
            ->getUsage();

        self::assertInstanceOf(ClassificationUsage::class, $usage);
        self::assertSame(475, $usage->inputTokens);
        self::assertSame(74, $usage->outputTokens);
        self::assertSame(100, $usage->cachedInputTokens);
        self::assertSame(12, $usage->reasoningTokens);
        self::assertSame('0.00001995', $usage->totalCost);
        self::assertSame('USD', $usage->currency);
        self::assertSame(549, $usage->getTotal());
    }

    public function test_flat_usage_fields_take_precedence_over_nested_details(): void
    {
        $body = json_encode([
            'answers' => ['refund' => ['type' => 'noul', 'noul' => 0.92]],
            'usage' => [
                'input_tokens' => 120,
                'output_tokens' => 8,
                'cached_input_tokens' => 20,
                'reasoning_tokens' => 3,
                'input_tokens_details' => ['cached_tokens' => 99],
                'output_tokens_details' => ['reasoning_tokens' => 77],
            ],
        ], JSON_THROW_ON_ERROR);

        $usage = $this->classifier($body)
            ->classify(new ClassificationRequest('Input', ['refund' => new Boolean('Refund?')]))
            ->getUsage();

        self::assertInstanceOf(ClassificationUsage::class, $usage);
        self::assertSame(20, $usage->cachedInputTokens);
        self::assertSame(3, $usage->reasoningTokens);
    }

    public function test_malformed_nested_usage_details_are_ignored(): void
    {
        $body = json_encode([
            'answers' => ['check' => ['type' => 'noul', 'noul' => 0.75]],
            'usage' => [
                'input_tokens' => 10,
                'output_tokens' => 2,
                'input_tokens_details' => 'unavailable',
                'output_tokens_details' => ['reasoning_tokens' => 'not-a-number'],
            ],
        ], JSON_THROW_ON_ERROR);

        $usage = $this->classifier($body)
            ->classify(new ClassificationRequest('Input', ['check' => new Boolean('True?')]))
            ->getUsage();

        self::assertInstanceOf(ClassificationUsage::class, $usage);
        self::assertSame(0, $usage->cachedInputTokens);
        self::assertSame(0, $usage->reasoningTokens);
    }

    #[DataProvider('tiny_costs')]
    public function test_small_float_costs_are_expanded_to_decimal_strings(float $cost, string $expected): void
    {
        $body = json_encode([
            'answers' => ['refund' => ['type' => 'noul', 'noul' => 0.92]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 0, 'cost' => $cost],
            'currency' => 'USD',
        ], JSON_THROW_ON_ERROR);

        $usage = $this->classifier($body)
            ->classify(new ClassificationRequest('Input', ['refund' => new Boolean('Refund?')]))
            ->getUsage();

        self::assertInstanceOf(ClassificationUsage::class, $usage);
        self::assertSame($expected, $usage->totalCost);
        self::assertSame('USD', $usage->currency);
    }

    public static function tiny_costs(): iterable
    {
        yield '1e-5' => [1e-5, '0.00001'];
        yield '2e-13' => [2.0e-13, '0.0000000000002'];
        yield 'zero' => [0.0, '0'];
    }

    #[DataProvider('missing_usage')]
    public function test_missing_or_empty_usage_yields_null(string $usageJson): void
    {
        $body = '{"answers":{"check":{"type":"noul","noul":0.75}}'.$usageJson.'}';

        $result = $this->classifier($body)
            ->classify(new ClassificationRequest('Input', ['check' => new Boolean('True?')]));

        self::assertSame(0.75, $result->boolean('check')->probability);
        self::assertNull($result->usage);
        self::assertNull($result->getUsage());
    }

    public static function missing_usage(): iterable
    {
        yield 'absent' => [''];
        yield 'null' => [',"usage":null'];
        yield 'empty object' => [',"usage":{}'];
        yield 'empty list' => [',"usage":[]'];
        yield 'scalar' => [',"usage":"unavailable"'];
        yield 'number' => [',"usage":42'];
    }

    public function test_malformed_usage_metadata_does_not_fail_classification(): void
    {
        $body = json_encode([
            'answers' => ['check' => ['type' => 'noul', 'noul' => 0.75]],
            'usage' => [
                'input_tokens' => 'not-a-number',
                'output_tokens' => -5,
                'cached_input_tokens' => 12.9,
                'reasoning_tokens' => ['unexpected'],
                'cost' => 'free',
                'input_cost' => true,
                'currency' => ['USD'],
            ],
        ], JSON_THROW_ON_ERROR);

        $result = $this->classifier($body)
            ->classify(new ClassificationRequest('Input', ['check' => new Boolean('True?')]));

        self::assertSame(0.75, $result->boolean('check')->probability);
        $usage = $result->getUsage();
        self::assertInstanceOf(ClassificationUsage::class, $usage);
        self::assertSame(0, $usage->inputTokens);
        self::assertSame(0, $usage->outputTokens);
        self::assertSame(12, $usage->cachedInputTokens);
        self::assertSame(0, $usage->reasoningTokens);
        self::assertSame(0, $usage->cacheWriteTokens);
        self::assertNull($usage->inputCost);
        self::assertNull($usage->outputCost);
        self::assertNull($usage->totalCost);
        self::assertNull($usage->currency);
    }

    public function test_usage_lives_on_each_result_without_provider_state(): void
    {
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, body: '{"answers":{"check":{"type":"noul","noul":0.2}},"usage":{"input_tokens":10,"output_tokens":1,"cost":0.00000042}}'),
            new Response(200, body: '{"answers":{"check":{"type":"noul","noul":0.8}},"usage":{"input_tokens":99,"output_tokens":0,"cost":0.000004158}}'),
        ]));
        $classifier = new TypeSafeAI('test-key', httpClient: new GuzzleHttpClient(handler: $stack));
        $request = new ClassificationRequest('Input', ['check' => new Boolean('True?')]);

        $first = $classifier->classify($request);
        $second = $classifier->classify($request);

        $firstUsage = $first->getUsage();
        $secondUsage = $second->getUsage();

        self::assertSame(0.2, $first->boolean('check')->probability);
        self::assertSame(0.8, $second->boolean('check')->probability);
        self::assertInstanceOf(ClassificationUsage::class, $firstUsage);
        self::assertInstanceOf(ClassificationUsage::class, $secondUsage);
        self::assertSame(10, $firstUsage->inputTokens);
        self::assertSame('0.00000042', $firstUsage->totalCost);
        self::assertSame('USD', $firstUsage->currency);
        self::assertSame(99, $secondUsage->inputTokens);
        self::assertSame('0.000004158', $secondUsage->totalCost);
        self::assertNotSame($firstUsage, $secondUsage);

        $properties = array_map(
            static fn (ReflectionProperty $property): string => $property->getName(),
            (new ReflectionObject($classifier))->getProperties(),
        );
        self::assertNotContains('usage', $properties);
        self::assertNotContains('lastUsage', $properties);
    }

    protected function classifier(string $body): TypeSafeAI
    {
        return new TypeSafeAI('test-key', httpClient: new GuzzleHttpClient(
            handler: HandlerStack::create(new MockHandler([new Response(200, body: $body)])),
        ));
    }
}
