<?php

namespace NickDeKruijk\Leap\Tests\Feature;

use NickDeKruijk\Leap\Classes\Consent;
use NickDeKruijk\Leap\Tests\TestCase;

class ConsentGoogleTest extends TestCase
{
    /**
     * The mapping a site with GA4 and Google Ads would use.
     */
    protected function useGoogle(): void
    {
        config()->set('leap.consent.enabled', true);
        config()->set('leap.consent.categories.marketing', [
            'services' => [['name' => 'Google Ads', 'cookies' => [['name' => '_gcl_au', 'retention' => '90 days']]]],
        ]);
        config()->set('leap.consent.google', [
            'analytics' => ['analytics_storage'],
            'marketing' => ['ad_storage', 'ad_user_data', 'ad_personalization'],
        ]);
    }

    public function test_it_renders_nothing_without_a_google_mapping(): void
    {
        config()->set('leap.consent.enabled', true);

        $this->assertSame('', trim(view('leap::consent-google')->render()));
    }

    public function test_it_renders_nothing_while_consent_is_switched_off(): void
    {
        // Switched off, nobody can grant anything: a default of "denied" would then keep
        // every tag cookieless for good, which is not what switching the banner off means.
        $this->useGoogle();
        config()->set('leap.consent.enabled', false);

        $this->assertSame('', trim(view('leap::consent-google')->render()));
    }

    public function test_it_sets_the_default_before_anything_else_and_follows_the_choice(): void
    {
        $this->useGoogle();

        $html = view('leap::consent-google')->render();

        $this->assertStringContainsString('function gtag() { dataLayer.push(arguments); }', $html);
        $this->assertStringContainsString("gtag('consent', 'default', defaults)", $html);
        $this->assertStringContainsString('"analytics":["analytics_storage"]', $html);
        $this->assertStringContainsString('"marketing":["ad_storage","ad_user_data","ad_personalization"]', $html);
        $this->assertStringContainsString('var version = "'.Consent::version().'"', $html);
        $this->assertStringContainsString('var fallback = false', $html);
        $this->assertStringContainsString("addEventListener('consent:change'", $html);
    }

    public function test_it_maps_only_categories_a_visitor_is_asked_about(): void
    {
        $this->useGoogle();
        config()->set('leap.consent.google.necessary', ['security_storage']);
        config()->set('leap.consent.google.unknown', ['ad_storage']);
        config()->set('leap.consent.google.analytics', []);

        $this->assertSame(['marketing' => ['ad_storage', 'ad_user_data', 'ad_personalization']], Consent::google());
    }

    public function test_a_category_set_to_false_is_left_out(): void
    {
        // The package's example categories are merged into a site's config key by key,
        // so leaving one out of the site's config keeps it. false removes it.
        $before = Consent::version();

        config()->set('leap.consent.categories.embeds', false);

        $this->assertSame(['necessary', 'analytics'], Consent::categories()->keys()->all());
        $this->assertSame(['analytics'], Consent::optionalCategories()->keys()->all());
        $this->assertSame(['analytics'], Consent::toArray()['categories']);
        $this->assertNotContains('embeds', Consent::cookies()->pluck('category')->all());
        $this->assertNotSame($before, Consent::version());
    }
}
