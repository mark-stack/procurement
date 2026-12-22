<?php

namespace Tests\Support;

use App\Services\AnthropicService;
use RuntimeException;
use Throwable;

/**
 * Stands in for AnthropicService in the container, so nothing in the suite reaches the network.
 *
 * It answers with what the test queued - an array is an answer, a Throwable is the failure the real
 * service would have raised - and records what it was asked, which is what the old transport fake's
 * assertSent() was for. A queue that runs dry fails the way a rate limit does, because a test that
 * asks more questions than it expected is wrong about how many calls one operation makes.
 */
class FakeAnthropic extends AnthropicService
{
    /** @var list<array{schemaName: string, schema: array<string, mixed>, instructions: string, input: string}> */
    public array $calls = [];

    /**
     * @param  list<array<string, mixed>|Throwable>  $queue
     */
    private function __construct(private array $queue, private readonly bool $repeatLast) {}

    /**
     * Each call takes the next answer; there are exactly as many as are given.
     *
     * @param  array<string, mixed>|Throwable  ...$answers
     */
    public static function sequence(array|Throwable ...$answers): static
    {
        return self::install(new static(array_values($answers), false));
    }

    /**
     * Every call gets the same answer.
     *
     * @param  array<string, mixed>|Throwable  $answer
     */
    public static function always(array|Throwable $answer): static
    {
        return self::install(new static([$answer], true));
    }

    /**
     * Configured and silent: for a test that is about nothing being asked. Anything that does ask
     * is answered with a failure, so it cannot pass by accident.
     */
    public static function expectingNoCalls(): static
    {
        return self::install(new static([], false));
    }

    private static function install(self $fake): static
    {
        config(['anthropic.key' => 'sk-ant-test', 'anthropic.model' => 'claude-opus-5-5']);
        app()->instance(AnthropicService::class, $fake);

        return $fake;
    }

    public function structuredJson(string $schemaName, array $schema, string $instructions, string $input, ?int $timeout = null, ?string $model = null): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('ANTHROPIC_API_KEY is not set, so nothing was asked of Anthropic.');
        }

        $this->calls[] = compact('schemaName', 'schema', 'instructions', 'input', 'model');

        if ($this->queue === []) {
            throw new RuntimeException('Anthropic refused the request (429): asked more times than the test queued answers for');
        }

        $next = $this->repeatLast ? $this->queue[0] : array_shift($this->queue);

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }
}
