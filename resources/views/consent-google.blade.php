{{--
    Google Consent Mode, for a site that loads Google Tag Manager or gtag.js.

    Include it in the <head>, before the tag manager's own snippet: Google's tags read
    the consent state that is in the dataLayer when they start, so the default has to
    be there first. It is "denied" for every type the site maps (or "granted" with
    leap.consent.default at 'granted'), and the tags then measure without cookies.

    A visitor who already chose gets that choice straight after the default, read from
    the consent cookie here rather than waiting for consent.js at the end of the body,
    so no tag on any page runs on the default by mistake. A new choice is sent along
    through the 'consent:change' event that consent.js fires.

    Renders nothing with consent switched off, or without leap.consent.google: the
    tag manager then runs as it would without this file.
--}}
@php
    use NickDeKruijk\Leap\Classes\Consent;

    $googleConsent = Consent::enabled() ? Consent::google() : [];
@endphp

@if ($googleConsent)
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        (function () {
            var map = @json($googleConsent);
            var version = @json(Consent::version());
            var fallback = @json(Consent::defaultState());

            // The state of every mapped type for a choice: granted when a category that
            // grants it was granted. Without a choice, the configured default.
            var state = function (choice) {
                var out = {};
                Object.keys(map).forEach(function (category) {
                    var granted = choice ? choice[category] === true : fallback;
                    map[category].forEach(function (type) {
                        out[type] = out[type] === 'granted' || granted ? 'granted' : 'denied';
                    });
                });
                return out;
            };

            var defaults = state(null);
            defaults.wait_for_update = 500;
            gtag('consent', 'default', defaults);

            // The same cookie and the same check as consent.js: a choice given for an
            // older registry does not count.
            var match = document.cookie.match(/(?:^|;\s*)consent=([^;]*)/);
            if (match) {
                try {
                    var stored = JSON.parse(decodeURIComponent(match[1]));
                    if (stored && stored.v === version) {
                        gtag('consent', 'update', state(stored));
                    }
                } catch (e) {}
            }

            document.addEventListener('consent:change', function (event) {
                gtag('consent', 'update', state(event.detail || {}));
            });
        })();
    </script>
@endif
