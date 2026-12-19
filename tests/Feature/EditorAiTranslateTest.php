<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use NickDeKruijk\Leap\Classes\AiTask;
use NickDeKruijk\Leap\Livewire\Editor;
use NickDeKruijk\Leap\Tests\Fixtures\User;
use NickDeKruijk\Leap\Tests\TestCase;
use RuntimeException;

class EditorAiTranslateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['leap.locales' => ['nl' => 'Nederlands', 'en' => 'English']]);

        // Authenticate so Leap::validatePermission('update') passes; the gate
        // bypass grants the ability without wiring up roles.
        $this->actingAs(User::create([
            'name' => 'Test User',
            'email' => 'test'.uniqid().'@example.com',
            'password' => bcrypt('password'),
        ]));
        Gate::before(fn () => true);
    }

    public function test_translate_is_disabled_without_a_provider_or_key(): void
    {
        config(['leap.ai.translate.provider' => null]);
        $this->assertFalse(AiTask::for('translate')->enabled());

        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => null]);
        $this->assertFalse(AiTask::for('translate')->enabled());

        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => 'k']);
        $this->assertTrue(AiTask::for('translate')->enabled());
    }

    public function test_translate_via_claude_preserves_keys_and_html(): void
    {
        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => 'k']);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => '```json'."\n"
                    .'{"title":"Hello","body":"<p><strong>Bold</strong> <a href=\"/x\">link</a></p>"}'."\n".'```']],
            ]),
        ]);

        $out = AiTask::for('translate')->translate([
            'title' => 'Hallo',
            'body' => '<p><strong>Vet</strong> <a href="/x">link</a></p>',
        ], 'en', 'nl');

        $this->assertSame([
            'title' => 'Hello',
            'body' => '<p><strong>Bold</strong> <a href="/x">link</a></p>',
        ], $out);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.anthropic.com/v1/messages'));
    }

    public function test_translate_refuses_a_reply_that_leaves_out_a_field(): void
    {
        config(['leap.ai.translate.provider' => 'openai', 'leap.ai.providers.openai.api_key' => 'k']);

        // Model returns only one of the two keys.
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => '{"title":"Hello"}']]],
            ]),
        ]);

        $this->expectException(RuntimeException::class);

        AiTask::for('translate')->translate(['title' => 'Hallo', 'body' => 'Tekst'], 'en', 'nl');
    }

    public function test_translate_reads_past_a_thinking_block(): void
    {
        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => 'k']);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [
                    ['type' => 'thinking', 'thinking' => '', 'signature' => 's'],
                    ['type' => 'text', 'text' => '{"title":"Hello"}'],
                ],
            ]),
        ]);

        $this->assertSame(['title' => 'Hello'], AiTask::for('translate')->translate(['title' => 'Hallo'], 'en', 'nl'));
    }

    public function test_long_content_is_translated_in_batches_and_keeps_its_order(): void
    {
        config([
            'leap.ai.translate.provider' => 'claude',
            'leap.ai.translate.batch_size' => 10,
            'leap.ai.providers.claude.api_key' => 'k',
        ]);
        $this->fakeClaudeUppercase();

        // "long" does not fit a batch of its own size either: it goes alone, uncut.
        $values = ['a' => 'een', 'b' => 'twee', 'long' => 'een heel lange tekst', 'c' => 'drie', 'd' => 'vier'];

        $this->assertSame(array_map('strtoupper', $values), AiTask::for('translate')->translate($values, 'en', 'nl'));

        $this->assertEqualsCanonicalizing(
            [['a', 'b'], ['long'], ['c', 'd']],
            Http::recorded()->map(fn ($pair) => array_keys($this->valuesIn($pair[0])))->all(),
        );
    }

    public function test_one_failed_batch_fails_the_whole_translation(): void
    {
        config([
            'leap.ai.translate.provider' => 'claude',
            'leap.ai.translate.batch_size' => 1,
            'leap.ai.providers.claude.api_key' => 'k',
        ]);
        Http::fake(fn ($request) => array_key_exists('b', $this->valuesIn($request))
            ? Http::response([], 529)
            : Http::response(['content' => [['type' => 'text', 'text' => '{"a":"Hello"}']]]));

        $this->expectExceptionMessage('Claude request failed: 529');

        AiTask::for('translate')->translate(['a' => 'Hallo', 'b' => 'Wereld'], 'en', 'nl');
    }

    public function test_instructions_for_every_language_and_for_the_target_reach_the_prompt(): void
    {
        config([
            'leap.ai.translate.provider' => 'claude',
            'leap.ai.translate.instructions' => ['*' => 'Keep Le Boat.', 'en' => 'Use British spelling.', 'de' => 'Use Sie.'],
            'leap.ai.providers.claude.api_key' => 'k',
        ]);
        $this->fakeClaudeUppercase();

        AiTask::for('translate')->translate(['title' => 'Hallo'], 'en', 'nl');

        Http::assertSent(function ($request) {
            $prompt = $request['messages'][0]['content'][0]['text'];

            return str_contains($prompt, 'Keep Le Boat.')
                && str_contains($prompt, 'Use British spelling.')
                && ! str_contains($prompt, 'Use Sie.');
        });
    }

    public function test_effort_is_only_sent_to_claude_when_it_is_set(): void
    {
        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => 'k']);
        $this->fakeClaudeUppercase();

        AiTask::for('translate')->translate(['title' => 'Hallo'], 'en', 'nl');
        config(['leap.ai.translate.effort' => 'low']);
        AiTask::for('translate')->translate(['title' => 'Hallo'], 'en', 'nl');

        $this->assertSame([null, 'low'], Http::recorded()->map(fn ($pair) => $pair[0]['output_config']['effort'] ?? null)->all());
    }

    public function test_editor_leaves_the_fields_alone_when_the_reply_is_cut_off(): void
    {
        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => 'k']);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'stop_reason' => 'max_tokens',
                'content' => [['type' => 'text', 'text' => '{"title":"Hal']],
            ]),
        ]);

        $editor = new Editor;
        $editor->activeLocale = 'nl';
        $editor->data = ['title' => ['nl' => '', 'en' => 'Hello']];

        $editor->translateField('data.title.nl', 'en');

        // Not the English source: that would look translated and be saved as Dutch.
        $this->assertSame('', $editor->data['title']['nl']);
    }

    /**
     * Claude as a fake that answers with every value in capitals.
     */
    private function fakeClaudeUppercase(): void
    {
        Http::fake(fn ($request) => Http::response(['content' => [[
            'type' => 'text',
            'text' => json_encode(array_map('strtoupper', $this->valuesIn($request))),
        ]]]));
    }

    /**
     * The fields a request to Claude asks to translate.
     *
     * @return array<string, string>
     */
    private function valuesIn(Request $request): array
    {
        return json_decode(str($request['messages'][0]['content'][0]['text'])->afterLast('JSON: '), true);
    }

    public function test_translate_via_deepl_maps_by_order_without_tag_handling_for_plain_text(): void
    {
        config(['leap.ai.translate.provider' => 'deepl', 'leap.ai.providers.deepl.api_key' => 'abc:fx']);

        Http::fake([
            'api-free.deepl.com/*' => Http::response([
                'translations' => [['text' => 'Hello'], ['text' => 'World']],
            ]),
        ]);

        // Plain-text values: no HTML markup.
        $out = AiTask::for('translate')->translate(['a' => 'Hallo', 'b' => 'Wereld'], 'en', 'nl');

        $this->assertSame(['a' => 'Hello', 'b' => 'World'], $out);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api-free.deepl.com/v2/translate')
                && $request['target_lang'] === 'EN-GB'    // target keeps the regional variant
                && $request['source_lang'] === 'NL'        // source is plain (never EN-GB)
                && ! isset($request['tag_handling'])       // plain text → no HTML handling
                && $request['text'] === ['Hallo', 'Wereld'];
        });
    }

    public function test_translate_via_deepl_uses_html_handling_for_markup(): void
    {
        config(['leap.ai.translate.provider' => 'deepl', 'leap.ai.providers.deepl.api_key' => 'abc:fx']);

        Http::fake([
            'api-free.deepl.com/*' => Http::response([
                'translations' => [['text' => '<p>Hello</p>']],
            ]),
        ]);

        $out = AiTask::for('translate')->translate(['body' => '<p>Hallo</p>'], 'en', 'nl');

        $this->assertSame(['body' => '<p>Hello</p>'], $out);

        Http::assertSent(fn ($request) => $request['tag_handling'] === 'html' && $request['text'] === ['<p>Hallo</p>']);
    }

    public function test_editor_translate_field_fills_the_active_locale(): void
    {
        Gate::before(fn () => true);
        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => 'k']);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => '{"title":"Hallo"}']],
            ]),
        ]);

        $editor = new Editor;
        $editor->activeLocale = 'nl';
        $editor->data = ['title' => ['nl' => '', 'en' => 'Hello']];

        $editor->translateField('data.title.nl', 'en');

        $this->assertSame('Hallo', $editor->data['title']['nl']);
        // The other locale is untouched.
        $this->assertSame('Hello', $editor->data['title']['en']);
    }

    public function test_editor_translate_field_resolves_a_section_path(): void
    {
        Gate::before(fn () => true);
        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => 'k']);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => '{"blocks.2.heading":"Hoi"}']],
            ]),
        ]);

        $editor = new Editor;
        $editor->activeLocale = 'nl';
        $editor->data = ['blocks' => [2 => ['heading' => ['nl' => '', 'en' => 'Hi']]]];

        $editor->translateField('data.blocks.2.heading.nl', 'en');

        $this->assertSame('Hoi', $editor->data['blocks'][2]['heading']['nl']);
    }

    public function test_editor_translate_field_skips_an_empty_source(): void
    {
        Gate::before(fn () => true);
        config(['leap.ai.translate.provider' => 'claude', 'leap.ai.providers.claude.api_key' => 'k']);
        Http::fake();

        $editor = new Editor;
        $editor->activeLocale = 'nl';
        $editor->data = ['title' => ['nl' => '', 'en' => '']];

        $editor->translateField('data.title.nl', 'en');

        $this->assertSame('', $editor->data['title']['nl']);
        Http::assertNothingSent();
    }
}
