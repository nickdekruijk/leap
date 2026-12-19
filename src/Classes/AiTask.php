<?php

namespace NickDeKruijk\Leap\Classes;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * A single configured AI task (e.g. 'alt_text', 'translate') bound to the
 * provider and model from config('leap.ai.<task>'). Provider-agnostic: the
 * same class backs image tasks (Gemini/Claude vision) and, later, text-only
 * translation (Gemini/Claude/DeepL).
 */
class AiTask
{
    public function __construct(
        public string $task,
        public ?string $provider,
        public ?string $model,
        public ?string $quality = null,
    ) {}

    /**
     * Build a task from its config entry, resolving the model default.
     */
    public static function for(string $task): self
    {
        $provider = config("leap.ai.$task.provider");

        return new self(
            $task,
            $provider,
            config("leap.ai.$task.model") ?: self::defaultModel($provider, $task),
            config("leap.ai.$task.quality") ?: null,
        );
    }

    /**
     * An image task for an explicit model and quality, as an image preset names them.
     * Both fall back to the older leap.ai.image.model / .quality, so a config written
     * before presets existed keeps resolving exactly as it did.
     *
     * The provider follows from the model itself: a preset may name a model from a
     * different provider than the next one, so there is nothing single to configure.
     */
    public static function forImage(?string $model = null, ?string $quality = null): self
    {
        $model = $model ?: config('leap.ai.image.model') ?: null;
        $provider = ($model ? self::providerFor($model) : null) ?: config('leap.ai.image.provider');

        return new self(
            'image',
            $provider,
            $model ?: self::defaultModel($provider, 'image'),
            $quality ?: config('leap.ai.image.quality') ?: null,
        );
    }

    /**
     * The provider a model belongs to, by its name. Model families are named after
     * their maker, which is what makes a preset able to carry its provider with it;
     * an unfamiliar name returns null so the caller can fall back to the config.
     */
    public static function providerFor(string $model): ?string
    {
        return match (true) {
            str_starts_with($model, 'gemini') => 'gemini',
            str_starts_with($model, 'gpt-'), str_starts_with($model, 'dall-e') => 'openai',
            str_starts_with($model, 'claude') => 'claude',
            default => null,
        };
    }

    /**
     * The task is usable when a provider is configured and it has an API key.
     */
    public function enabled(): bool
    {
        return $this->provider !== null
            && ! empty(config("leap.ai.providers.$this->provider.api_key"));
    }

    /**
     * Send a prompt (with optional images) to the task's provider and return
     * the model's raw text reply.
     *
     * @param  list<array{mime: string, data: string}>  $images  Base64-encoded images
     * @param  bool  $json  Request a JSON-formatted reply
     */
    public function prompt(string $text, array $images = [], bool $json = false): string
    {
        return $this->readReply($this->sendPrompt(Http::createPendingRequest(), $text, $images, $json));
    }

    /**
     * Send a prompt to the task's provider over the given request. On a request from a
     * pool this returns the promise, otherwise the response.
     *
     * @param  list<array{mime: string, data: string}>  $images
     */
    private function sendPrompt(PendingRequest $request, string $text, array $images, bool $json): mixed
    {
        $request->connectTimeout(10)->timeout((int) config('leap.ai.timeout', 60));

        return match ($this->provider) {
            'gemini' => $this->sendGemini($request, $text, $images, $json),
            'claude' => $this->sendClaude($request, $text, $images),
            'openai' => $this->sendOpenai($request, $text, $images, $json),
            'deepl' => throw new RuntimeException('DeepL supports translation only; use translate()'),
            default => throw new RuntimeException("No AI provider configured for task '$this->task'"),
        };
    }

    /**
     * The text of a chat provider's response.
     */
    private function readReply(Response $response): string
    {
        $name = ['gemini' => 'Gemini', 'claude' => 'Claude', 'openai' => 'OpenAI'][$this->provider] ?? $this->provider;

        if ($response->failed()) {
            throw new RuntimeException("$name request failed: ".$response->status());
        }

        $text = match ($this->provider) {
            'gemini' => $response->json('candidates.0.content.parts.0.text'),
            // Not simply the first block: a model that thinks puts a thinking block before it
            'claude' => collect($response->json('content'))->pluck('text')->filter()->first(),
            'openai' => $response->json('choices.0.message.content'),
            default => null,
        };

        if (! is_string($text) || $text === '') {
            throw new RuntimeException("$name returned an empty response");
        }

        return $text;
    }

    /**
     * Translate a map of values into $to (locale code), optionally from $from.
     * Keys are preserved; HTML markup is kept intact. Returns [key => translated].
     *
     * All or nothing: a reply that is cut off or leaves a field out throws, because a
     * source text handed back in its place would pass for a translation and be saved.
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    public function translate(array $values, string $to, ?string $from = null): array
    {
        if ($values === []) {
            return [];
        }

        // Waiting for the provider can outlast PHP's default limit for a web request
        $limit = (int) config('leap.ai.timeout', 60) + 30;
        if ((int) ini_get('max_execution_time') > 0 && (int) ini_get('max_execution_time') < $limit) {
            set_time_limit($limit);
        }

        if ($this->provider === 'deepl') {
            return $this->deeplTranslate($values, $to, $from);
        }

        // Chat providers (gemini/claude/openai): one JSON round-trip per batch, all at
        // the same time. A long page in a single request takes minutes to write.
        $batches = $this->batches($values);
        $prompts = array_map(fn (array $batch) => $this->translatePrompt($batch, $to, $from), $batches);

        $replies = count($prompts) === 1
            ? [$this->prompt($prompts[0], [], json: true)]
            : array_map(
                fn ($result) => $result instanceof Throwable ? throw $result : $this->readReply($result),
                Http::pool(fn (Pool $pool) => array_map(
                    fn (int $index) => $this->sendPrompt($pool->as((string) $index), $prompts[$index], [], true),
                    array_keys($prompts),
                )),
            );

        $translated = [];
        foreach ($batches as $index => $batch) {
            $decoded = self::decodeReply($replies[$index]);

            foreach ($batch as $key => $value) {
                $translation = $decoded[$key] ?? null;

                if (! is_scalar($translation) || trim((string) $translation) === '' && trim($value) !== '') {
                    throw new RuntimeException("The translation by $this->provider is cut off or leaves out '$key'");
                }

                $translated[$key] = (string) $translation;
            }
        }

        return $translated;
    }

    /**
     * Split values into batches of at most leap.ai.translate.batch_size characters, in
     * their own order. A value longer than that goes alone, it is never cut.
     *
     * @param  array<string, string>  $values
     * @return list<array<string, string>>
     */
    private function batches(array $values): array
    {
        $max = (int) config('leap.ai.translate.batch_size', 4000);
        $batches = [];
        $size = 0;

        foreach ($values as $key => $value) {
            $length = mb_strlen($value);

            if ($batches === [] || $max > 0 && $size + $length > $max) {
                $batches[] = [];
                $size = 0;
            }

            $batches[array_key_last($batches)][$key] = $value;
            $size += $length;
        }

        return $batches;
    }

    /**
     * The prompt that asks a chat provider to translate one batch of values.
     *
     * @param  array<string, string>  $values
     */
    private function translatePrompt(array $values, string $to, ?string $from): string
    {
        // The project's own wording: '*' for every language, a locale for that one only
        $instructions = (array) config('leap.ai.translate.instructions', []);
        $instructions = implode("\n", array_filter([$instructions['*'] ?? null, $instructions[$to] ?? null]));

        return 'Translate the string values of this JSON object'
            .($from ? ' from '.$this->languageName($from) : '')
            .' to '.$this->languageName($to).'. Preserve all HTML markup exactly — every tag, '
            .'attribute, link URL (href), image src, list and table structure must stay identical. '
            .'Translate only the human-readable text between tags (and visible link text); never '
            .'change tag names, attribute values, or URLs. '
            // Without this a model now and then takes a slug for an address to leave alone
            .'A value under the key "slug" is translated too, in lowercase words with hyphens. '
            .($instructions ? "Follow these instructions for the wording:\n$instructions\n" : '')
            .'Return ONLY a JSON object with the same keys and translated values. JSON: '
            // Unescaped slashes as well: without it the prompt shows the model <\/p>,
            // and a model told to preserve the markup exactly hands that back verbatim
            .json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Decode a JSON object from a provider reply. Providers wrap the object in a
     * ```json fence or surrounding prose despite instructions, so prefer a clean
     * decode of the fence-stripped reply and only then fall back to the outermost
     * brace pair — a greedy match alone corrupts replies whose prose contains "}".
     */
    public static function decodeReply(string $reply): ?array
    {
        $decoded = json_decode(trim(preg_replace('/^```\w*\s*$/m', '', $reply)), true);

        // Fall back to the first balanced brace pair; counting depth instead of a
        // greedy match keeps surrounding prose containing "}" from corrupting it.
        if (! is_array($decoded) && ($start = strpos($reply, '{')) !== false) {
            $depth = 0;
            for ($i = $start, $length = strlen($reply); $i < $length; $i++) {
                if ($reply[$i] === '{') {
                    $depth++;
                } elseif ($reply[$i] === '}' && --$depth === 0) {
                    $decoded = json_decode(substr($reply, $start, $i - $start + 1), true);
                    break;
                }
            }
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Generate an image from a text prompt.
     *
     * Returns the bytes together with their mime type rather than bare bytes, so a
     * vector-capable provider can be added later without changing the signature, and
     * the token usage the provider reported so the caller can price the call.
     *
     * @return array{mime: string, data: string, usage: array{input: int, output: int}|null}
     */
    public function image(string $prompt, string $orientation = 'landscape'): array
    {
        return match ($this->provider) {
            'gemini' => $this->imageGemini($prompt, $orientation),
            'openai' => $this->imageOpenai($prompt, $orientation),
            default => throw new RuntimeException("Provider '$this->provider' cannot generate images"),
        };
    }

    /**
     * What a call actually cost in US dollars, from the per-million-token rates in
     * leap.ai.pricing. Null when the model has no configured rates or the provider
     * reported no usage — the caller then shows nothing rather than a wrong zero.
     *
     * @param  array{input: int, output: int}|null  $usage
     */
    public function cost(?array $usage): ?float
    {
        $rates = $this->rates();

        if (! $usage || ! isset($rates['input']) && ! isset($rates['output'])) {
            return null;
        }

        return $usage['input'] / 1000000 * ($rates['input'] ?? 0)
            + $usage['output'] / 1000000 * ($rates['output'] ?? 0);
    }

    /**
     * The indicative price of one call, shown before the user commits to it. A flat
     * per-call figure rather than a token count to multiply, because the output size
     * is deterministic per model.
     *
     * Where a provider charges by quality the figure is per quality, and an unset or
     * 'auto' quality quotes the dearest of them: the provider is then free to pick
     * whichever it likes, and an estimate that can be exceeded is worse than a
     * generous one. The exact amount follows right after generating anyway.
     */
    public function estimatedCost(): ?float
    {
        $estimate = $this->rates()['estimate'] ?? null;

        if (is_array($estimate)) {
            $estimate = $estimate[$this->quality] ?? ($estimate ? max($estimate) : null);
        }

        return $estimate === null ? null : (float) $estimate;
    }

    /**
     * What each model costs, in US dollars per million tokens, with 'estimate' the
     * indicative price of a single image shown before generating.
     *
     * These live here rather than in the published config on purpose: a copy in an
     * application's config file freezes the prices of the day it was published and
     * silently goes stale, while leap.ai.pricing stays available to override any of
     * them. Not billed amounts — check them against the provider's pricing page.
     * Checked 2026-07-21.
     *
     * @var array<string, array{input?: float, output?: float, estimate?: float|array<string, float>}>
     */
    private const DEFAULT_PRICING = [
        // Gemini has no quality setting: one image is one price.
        'gemini-2.5-flash-image' => ['input' => 0.30, 'output' => 30.00, 'estimate' => 0.039],
        'gemini-3.1-flash-lite-image' => ['input' => 0.30, 'output' => 30.00, 'estimate' => 0.039],
        'gemini-3.1-flash-image' => ['input' => 0.30, 'output' => 60.00, 'estimate' => 0.078],
        'gemini-3-pro-image' => ['input' => 0.30, 'output' => 120.00, 'estimate' => 0.156],
        // OpenAI charges by quality, up to 35x between low and high, so one figure per
        // model would be meaningless. Each is the dearer of the square and the portrait
        // or landscape canvas, so the estimate is never lower than what is charged.
        'gpt-image-1-mini' => [
            'input' => 2.00, 'output' => 8.00,
            'estimate' => ['low' => 0.006, 'medium' => 0.015, 'high' => 0.052],
        ],
        'gpt-image-1.5' => [
            'input' => 5.00, 'output' => 32.00,
            'estimate' => ['low' => 0.013, 'medium' => 0.050, 'high' => 0.200],
        ],
        'gpt-image-2' => [
            'input' => 5.00, 'output' => 30.00,
            'estimate' => ['low' => 0.006, 'medium' => 0.053, 'high' => 0.211],
        ],
        'gpt-image-1' => [ // superseded; per-image prices published, no token rates listed
            'estimate' => ['low' => 0.016, 'medium' => 0.063, 'high' => 0.250],
        ],
    ];

    /**
     * The rates for this task's model: leap.ai.pricing when it names the model,
     * otherwise the shipped default. Read from the array rather than with a config()
     * dot-path because model names contain dots themselves ('gemini-2.5-flash-image'),
     * which dot notation would read as nesting.
     *
     * @return array{input?: float, output?: float, estimate?: float|array<string, float>}
     */
    private function rates(): array
    {
        return (array) ((config('leap.ai.pricing') ?? [])[$this->model] ?? self::DEFAULT_PRICING[$this->model] ?? []);
    }

    /**
     * The sensible default model per provider, used when a task omits 'model'.
     * Image generation runs on wholly different models than the chat tasks, so
     * the task decides which family the default comes from.
     */
    private static function defaultModel(?string $provider, string $task): ?string
    {
        if ($task === 'image') {
            return match ($provider) {
                'gemini' => 'gemini-2.5-flash-image',
                'openai' => 'gpt-image-1-mini',
                default => null,
            };
        }

        return match ($provider) {
            'gemini' => 'gemini-2.5-flash',
            'claude' => 'claude-haiku-4-5',
            'openai' => 'gpt-4o-mini',
            default => null,
        };
    }

    private function apiKey(): string
    {
        return (string) config("leap.ai.providers.$this->provider.api_key");
    }

    /**
     * @param  list<array{mime: string, data: string}>  $images
     */
    private function sendGemini(PendingRequest $request, string $text, array $images, bool $json): mixed
    {
        $parts = [];
        foreach ($images as $image) {
            $parts[] = ['inline_data' => ['mime_type' => $image['mime'], 'data' => $image['data']]];
        }
        $parts[] = ['text' => $text];

        return $request->withHeaders(['x-goog-api-key' => $this->apiKey()])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/$this->model:generateContent", [
                'contents' => [['parts' => $parts]],
                'generationConfig' => $json ? ['responseMimeType' => 'application/json'] : (object) [],
            ]);
    }

    /**
     * @param  list<array{mime: string, data: string}>  $images
     */
    private function sendClaude(PendingRequest $request, string $text, array $images): mixed
    {
        $content = [];
        foreach ($images as $image) {
            $content[] = [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => $image['mime'], 'data' => $image['data']],
            ];
        }
        $content[] = ['type' => 'text', 'text' => $text];

        return $request->withHeaders([
            'x-api-key' => $this->apiKey(),
            'anthropic-version' => '2023-06-01',
        ])
            ->post('https://api.anthropic.com/v1/messages', array_filter([
                'model' => $this->model,
                // Cap the reply; the default is generous so long translations aren't
                // silently truncated. Override per task with leap.ai.<task>.max_tokens.
                'max_tokens' => (int) config("leap.ai.$this->task.max_tokens", 8192),
                // Only when set: models without it refuse the request
                'output_config' => array_filter(['effort' => config("leap.ai.$this->task.effort")]),
                'messages' => [['role' => 'user', 'content' => $content]],
            ]));
    }

    /**
     * @param  list<array{mime: string, data: string}>  $images
     */
    private function sendOpenai(PendingRequest $request, string $text, array $images, bool $json): mixed
    {
        $content = [['type' => 'text', 'text' => $text]];
        foreach ($images as $image) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => ['url' => "data:{$image['mime']};base64,{$image['data']}"],
            ];
        }

        $body = [
            'model' => $this->model,
            'messages' => [['role' => 'user', 'content' => $content]],
        ];
        if ($json) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        return $request->withToken($this->apiKey())
            ->post('https://api.openai.com/v1/chat/completions', $body);
    }

    /**
     * Gemini image generation over generateContent. The orientation becomes the ratio
     * asked of the model; what it answers with is kept as it is.
     *
     * 4:3 and 3:4 rather than the wider 16:9 and 9:16, because every image model in the
     * family supports them and they sit closest to the canvas OpenAI returns — so the
     * same orientation produces a comparable shape whichever preset ran.
     *
     * @return array{mime: string, data: string, usage: array{input: int, output: int}|null}
     */
    private function imageGemini(string $prompt, string $orientation): array
    {
        $ratio = match ($orientation) {
            'square' => '1:1',
            'portrait' => '3:4',
            default => '4:3',
        };

        $response = Http::withHeaders(['x-goog-api-key' => $this->apiKey()])
            ->connectTimeout(10)->timeout((int) config('leap.ai.timeout', 60))
            ->post("https://generativelanguage.googleapis.com/v1beta/models/$this->model:generateContent", [
                'contents' => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => [
                    'responseModalities' => ['IMAGE'],
                    'imageConfig' => ['aspectRatio' => $ratio],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Gemini request failed: '.$response->status());
        }

        foreach ($response->json('candidates.0.content.parts') ?? [] as $part) {
            // Both spellings occur depending on the API version answering.
            $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
            if (! empty($inline['data'])) {
                return [
                    'mime' => $inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png',
                    'data' => (string) base64_decode($inline['data'], true),
                    'usage' => $this->usage(
                        $response->json('usageMetadata.promptTokenCount'),
                        $response->json('usageMetadata.candidatesTokenCount'),
                    ),
                ];
            }
        }

        throw new RuntimeException('Gemini returned no image');
    }

    /**
     * OpenAI image generation. It offers exactly three canvases, which is where the
     * square/landscape/portrait choice comes from in the first place.
     *
     * @return array{mime: string, data: string, usage: array{input: int, output: int}|null}
     */
    private function imageOpenai(string $prompt, string $orientation): array
    {
        $size = match ($orientation) {
            'square' => '1024x1024',
            'portrait' => '1024x1536',
            default => '1536x1024',
        };

        $response = Http::withToken($this->apiKey())
            ->connectTimeout(10)->timeout((int) config('leap.ai.timeout', 60))
            ->post('https://api.openai.com/v1/images/generations', array_filter([
                'model' => $this->model,
                'prompt' => $prompt,
                'size' => $size,
                'quality' => $this->quality,
            ]));

        if ($response->failed()) {
            throw new RuntimeException('OpenAI request failed: '.$response->status());
        }

        $data = $response->json('data.0.b64_json');
        if (! is_string($data) || $data === '') {
            throw new RuntimeException('OpenAI returned no image');
        }

        return [
            'mime' => 'image/'.($response->json('output_format') ?: 'png'),
            'data' => (string) base64_decode($data, true),
            'usage' => $this->usage($response->json('usage.input_tokens'), $response->json('usage.output_tokens')),
        ];
    }

    /**
     * The provider's token counts in one shape, or null when it reported none.
     *
     * @return array{input: int, output: int}|null
     */
    private function usage(mixed $input, mixed $output): ?array
    {
        if (! is_numeric($input) && ! is_numeric($output)) {
            return null;
        }

        return ['input' => (int) $input, 'output' => (int) $output];
    }

    /**
     * DeepL translation (text-only, form-encoded, order-based). Keeps HTML via
     * tag_handling=html. Free keys (suffixed ':fx') use the api-free host.
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private function deeplTranslate(array $values, string $to, ?string $from): array
    {
        // tag_handling=html HTML-encodes entities, which corrupts plain-text
        // fields ("A & B" → "A &amp; B"), so split by whether the value holds
        // markup and only enable HTML handling for the ones that do.
        $html = [];
        $plain = [];
        foreach ($values as $key => $value) {
            if ($value !== strip_tags($value)) {
                $html[$key] = $value;
            } else {
                $plain[$key] = $value;
            }
        }

        $translated = ($plain ? $this->deeplRequest($plain, $to, $from, false) : [])
            + ($html ? $this->deeplRequest($html, $to, $from, true) : []);

        // Preserve the original key order.
        $out = [];
        foreach ($values as $key => $value) {
            $out[$key] = $translated[$key] ?? $value;
        }

        return $out;
    }

    /**
     * One DeepL request for a batch of values (all HTML or all plain).
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private function deeplRequest(array $values, string $to, ?string $from, bool $html): array
    {
        $key = $this->apiKey();
        $host = str_ends_with($key, ':fx') ? 'https://api-free.deepl.com' : 'https://api.deepl.com';

        $response = Http::asForm()
            ->withHeaders(['Authorization' => 'DeepL-Auth-Key '.$key])
            ->connectTimeout(10)->timeout((int) config('leap.ai.timeout', 60))
            ->post("$host/v2/translate", array_filter([
                'text' => array_values($values),
                // Target accepts regional variants (EN-GB); source must be the
                // plain language (EN), so DeepL rejects a regional source_lang.
                'target_lang' => $this->deeplLang($to),
                'source_lang' => $from ? strtoupper(explode('-', $from)[0]) : null,
                'tag_handling' => $html ? 'html' : null,
            ]));

        if ($response->failed()) {
            throw new RuntimeException('DeepL request failed: '.$response->status());
        }

        $translations = $response->json('translations');
        if (! is_array($translations) || count($translations) !== count($values)) {
            throw new RuntimeException('DeepL returned an unexpected response');
        }

        // Zip the ordered results back onto the original keys.
        return array_combine(array_keys($values), array_map(fn ($t) => (string) ($t['text'] ?? ''), $translations));
    }

    /**
     * English language name for a locale code, used in chat-provider prompts.
     * Falls back to the raw code (models understand ISO codes too).
     */
    private function languageName(string $code): string
    {
        return [
            'nl' => 'Dutch',
            'en' => 'English',
            'de' => 'German',
            'fr' => 'French',
            'es' => 'Spanish',
            'it' => 'Italian',
            'pt' => 'Portuguese',
        ][strtolower($code)] ?? $code;
    }

    /**
     * DeepL target/source language code. DeepL rejects bare EN/PT as a target,
     * so map those to a regional variant; otherwise uppercase the locale.
     */
    private function deeplLang(string $code): string
    {
        return [
            'en' => 'EN-GB',
            'pt' => 'PT-PT',
        ][strtolower($code)] ?? strtoupper($code);
    }
}
