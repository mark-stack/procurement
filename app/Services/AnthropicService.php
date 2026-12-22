<?php

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Client as GuzzleClient;
use JsonException;
use RuntimeException;

/**
 * The whole of this app's contact with Anthropic: one call, one answer shape.
 *
 * Every caller wants structured data rather than prose, so the only method asks for a JSON schema
 * and hands back a decoded array. Anything that goes wrong - no key, a timeout, a 429, a refusal -
 * throws RuntimeException with a sentence fit to show an admin, because the feature this serves is
 * a convenience and must degrade rather than break.
 *
 * Tests replace this whole class in the container - see Tests\Support\FakeAnthropic - so nothing
 * in the suite reaches the network and nothing here needs a transport fake.
 */
class AnthropicService
{
    /**
     * Whether a key is configured at all. Callers check this first and skip the call entirely:
     * asking without a key wastes a request to be told what config already knows.
     */
    public function isConfigured(): bool
    {
        return filled(config('anthropic.key'));
    }

    /**
     * The cheaper model, for the calls that pick a row or normalise a line rather than write a
     * template. Falls back to the main model when none is configured.
     */
    public function lightModel(): string
    {
        return (string) (config('anthropic.light_model') ?: config('anthropic.model'));
    }

    public function model(): string
    {
        return (string) config('anthropic.model');
    }

    /**
     * Ask for one answer in the shape of $schema.
     *
     * $schema is a JSON Schema object. Structured outputs supports the subset where every object
     * sets additionalProperties to false, so the caller lists every property in "required" and
     * says a field that may be absent with a nullable type.
     *
     * @param  array<string, mixed>  $schema
     * @param  int|null  $timeout  Seconds, where this call should give up sooner than the default
     * @param  string|null  $model  A model other than the default, for a call simple enough not to need it - see lightModel()
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    public function structuredJson(string $schemaName, array $schema, string $instructions, string $input, ?int $timeout = null, ?string $model = null): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('ANTHROPIC_API_KEY is not set, so nothing was asked of Anthropic.');
        }

        try {
            $message = $this->client($timeout)->messages->create(
                model: $model ?? $this->model(),
                maxTokens: (int) config('anthropic.max_output_tokens'),
                system: $instructions,
                messages: [['role' => 'user', 'content' => $input]],
                outputConfig: [
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
            );
        }
        //The key is the one thing in this list an admin can fix from the sentence alone
        catch (AuthenticationException $exception) {
            throw new RuntimeException('Anthropic refused the API key (401). Check ANTHROPIC_API_KEY.');
        } catch (RateLimitException $exception) {
            throw new RuntimeException('Anthropic refused the request (429): '.$exception->getMessage());
        } catch (APIStatusException $exception) {
            /*
             * The API's own message names the real problem - a model this account cannot use, a
             * schema it will not accept, an overloaded service - and every one of those is
             * something the admin reading this can act on.
             */
            throw new RuntimeException('Anthropic refused the request: '.$exception->getMessage());
        }
        //A timeout or DNS failure is not an exception an admin should see a stack trace for
        catch (APIConnectionException $exception) {
            report($exception);

            throw new RuntimeException('Anthropic could not be reached, so nothing was suggested. Try again, or fill the form in by hand.');
        }

        return $this->decodeContent($message);
    }

    /**
     * The answer is the first text block, as JSON. A refusal arrives as a stop reason rather than
     * an error, and a reply cut short by the token ceiling arrives as JSON that stops mid-object -
     * both are reported rather than returned as an empty answer.
     *
     * @return array<string, mixed>
     */
    private function decodeContent(object $message): array
    {
        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('Anthropic declined to answer.');
        }

        if ($message->stopReason === 'max_tokens') {
            throw new RuntimeException('Anthropic ran out of output budget before finishing. Raise ANTHROPIC_MAX_OUTPUT_TOKENS or use a smaller sample.');
        }

        $content = null;

        //Thinking blocks come first on a model that thinks, so the text is not content[0]
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $content = $block->text;

                break;
            }
        }

        if (! is_string($content) || trim($content) === '') {
            throw new RuntimeException('Anthropic answered with no content.');
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Anthropic answered with something that is not JSON.');
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Anthropic answered with JSON that is not an object.');
        }

        return $decoded;
    }

    /**
     * The SDK does not enforce a 'timeout' request option, so the limit goes on the HTTP client.
     * An admin is sat in front of the form waiting: this is a "give up and say so" limit.
     */
    private function client(?int $timeout = null): Client
    {
        return new Client(
            apiKey: (string) config('anthropic.key'),
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => $timeout ?? (int) config('anthropic.timeout')]),
                'maxRetries' => 2,
            ],
        );
    }
}
