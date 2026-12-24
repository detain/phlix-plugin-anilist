<?php

/**
 * Namespace-shadow capture over the cURL option handoff
 * (phlix-plugin-anilist::S-anilist-031, finding anilist-019).
 *
 * Why this file exists: anilist-019's complaint is that the real
 * `sendOnceCurl()` never executes in CI, so its option matrix is defended by
 * regexes over the SOURCE TEXT (`AniListHttpClientTlsTest` reads
 * file_get_contents(src/HttpClient.php) and matches `CURLOPT_SSL_VERIFYPEER
 * => true`). Text pins survive every logic edit and catch no wiring mistake:
 * they prove the letters are in the file, not that the value reached libcurl.
 * To assert option VALUES as they arrive at the transport — and to let a
 * loopback stand-in be reached at all under the shipped HTTPS-only pin — the
 * test needs to see the array `curl_setopt_array()` is handed. ext-cURL ships
 * no readback for setopt, so the only venue is PHP's own name resolution: an
 * unqualified call inside a namespace binds to a same-namespaced function
 * FIRST, and src/HttpClient.php calls `curl_setopt_array()`/`curl_setopt()`
 * unqualified inside `Phlix\Plugins\Metadata\AniList`.
 *
 * The shape — transparent pass-through unless a test arms it, state in
 * `$GLOBALS` — follows the estate precedent at phlix-server
 * tests/Unit/Common/Process/SpawnSiteCorpusTest.php, so merely loading this
 * file cannot alter any other test's behavior.
 *
 * What is never touched: the matrix that reaches libcurl is the one production
 * built, and every recorded value is the pristine production array, stored
 * BEFORE any override below is applied. The overrides are opt-in per leg and
 * exist only to let a test reach a 127.0.0.1 stand-in (protocol), to serve as
 * the positive control for a TLS refusal (verification), or to count the
 * production sink's own invocations (a delegating wrapper that hands libcurl
 * back exactly what production returned). The shipped posture runs with
 * nothing overridden in the legs that pin it.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\AniList {
    /**
     * Stand-in for the global `curl_setopt_array()` inside this namespace.
     *
     * @param \CurlHandle       $handle  The handle production checked out
     * @param array<int, mixed> $options The option matrix exactly as src built it
     */
    function curl_setopt_array(\CurlHandle $handle, array $options): bool
    {
        if (anilistCaptureArmed() === false) {
            return \curl_setopt_array($handle, $options);
        }

        // Record first: the pins read production's own array, never the
        // adjusted copy this function applies below.
        anilistCaptureRecord($options);

        if (anilistCaptureWants('ANILIST_CURL_CAPTURE_RELAX_PROTOCOLS') === true) {
            // Loopback reach only. The HTTPS-only law is asserted from the
            // recorded value above, and the leg that proves the pin works (a
            // plaintext URL refused before a byte leaves) runs WITHOUT this.
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        $peerOverride = $GLOBALS['ANILIST_CURL_CAPTURE_VERIFY_PEER'] ?? null;

        if (is_bool($peerOverride) === true) {
            // Positive control for a TLS refusal leg: the same stand-in with
            // the same bytes must answer once peer verification is off, or the
            // refusal proves nothing but a broken fixture.
            $options[CURLOPT_SSL_VERIFYPEER] = $peerOverride;
        }

        $hostOverride = $GLOBALS['ANILIST_CURL_CAPTURE_VERIFY_HOST'] ?? null;

        if (is_int($hostOverride) === true) {
            $options[CURLOPT_SSL_VERIFYHOST] = $hostOverride;
        }

        if (anilistCaptureWants('ANILIST_CURL_CAPTURE_PROBE_SINK') === true) {
            $sink = $options[CURLOPT_WRITEFUNCTION] ?? null;

            if (is_callable($sink) === true) {
                $options[CURLOPT_WRITEFUNCTION] = static function (mixed $handle, string $chunk) use ($sink): int {
                    $accepted = $sink($handle, $chunk);
                    $counted = is_int($accepted) === true ? $accepted : -1;
                    anilistCaptureCountSinkCall(strlen($chunk), $counted);

                    // libcurl is handed back exactly what production answered
                    // with: the wrapper observes, it never negotiates.
                    return is_int($accepted) === true ? $accepted : 0;
                };
            }
        }

        return \curl_setopt_array($handle, $options);
    }

    /**
     * Stand-in for the global `curl_setopt()` inside this namespace — src's
     * single per-option call is the POST body handoff.
     *
     * @param mixed $value
     */
    function curl_setopt(\CurlHandle $handle, int $option, mixed $value): bool
    {
        if (anilistCaptureArmed() === false) {
            return \curl_setopt($handle, $option, $value);
        }

        $rows = $GLOBALS['ANILIST_CURL_CAPTURE_SINGLETONS'] ?? [];
        $list = is_array($rows) === true ? $rows : [];
        $list[] = ['option' => $option, 'value' => $value];
        $GLOBALS['ANILIST_CURL_CAPTURE_SINGLETONS'] = $list;

        return \curl_setopt($handle, $option, $value);
    }

    /**
     * Is a capture armed for this dial?
     */
    function anilistCaptureArmed(): bool
    {
        return ($GLOBALS['ANILIST_CURL_CAPTURE_ARMED'] ?? false) === true;
    }

    /**
     * One capture-mode flag.
     */
    function anilistCaptureWants(string $flag): bool
    {
        return ($GLOBALS[$flag] ?? false) === true;
    }

    /**
     * Arm the capture with no overrides at all: the shipped posture, recorded.
     */
    function anilistCaptureArm(): void
    {
        $GLOBALS['ANILIST_CURL_CAPTURE_ARMED'] = true;
        $GLOBALS['ANILIST_CURL_CAPTURE_MATRIX'] = [];
        $GLOBALS['ANILIST_CURL_CAPTURE_SINGLETONS'] = [];
        $GLOBALS['ANILIST_CURL_SINK_CALLS'] = [];
    }

    /**
     * Let the applied (never the recorded) matrix reach a plaintext loopback.
     */
    function anilistCaptureRelaxProtocols(): void
    {
        $GLOBALS['ANILIST_CURL_CAPTURE_RELAX_PROTOCOLS'] = true;
    }

    /**
     * Let the applied matrix complete an untrusted local handshake (control).
     */
    function anilistCaptureRelaxTls(): void
    {
        $GLOBALS['ANILIST_CURL_CAPTURE_VERIFY_PEER'] = false;
        $GLOBALS['ANILIST_CURL_CAPTURE_VERIFY_HOST'] = 0;
    }

    /**
     * Force CURLOPT_SSL_VERIFYHOST to one value on the applied matrix only,
     * leaving peer verification as production set it. Isolating the peer-NAME
     * check needs the shipped 2 kept while trust is relaxed.
     */
    function anilistCaptureSetVerifyHost(int $level): void
    {
        $GLOBALS['ANILIST_CURL_CAPTURE_VERIFY_HOST'] = $level;
    }

    /**
     * Force CURLOPT_SSL_VERIFYPEER to one value on the applied matrix only.
     */
    function anilistCaptureSetVerifyPeer(bool $enabled): void
    {
        $GLOBALS['ANILIST_CURL_CAPTURE_VERIFY_PEER'] = $enabled;
    }

    /**
     * Count the production write sink's own invocations through a delegating
     * wrapper that returns exactly what production returned.
     */
    function anilistCaptureProbeSink(): void
    {
        $GLOBALS['ANILIST_CURL_CAPTURE_PROBE_SINK'] = true;
    }

    /**
     * Disarm and drop everything recorded.
     */
    function anilistCaptureReset(): void
    {
        unset(
            $GLOBALS['ANILIST_CURL_CAPTURE_ARMED'],
            $GLOBALS['ANILIST_CURL_CAPTURE_RELAX_PROTOCOLS'],
            $GLOBALS['ANILIST_CURL_CAPTURE_VERIFY_PEER'],
            $GLOBALS['ANILIST_CURL_CAPTURE_VERIFY_HOST'],
            $GLOBALS['ANILIST_CURL_CAPTURE_PROBE_SINK'],
            $GLOBALS['ANILIST_CURL_CAPTURE_MATRIX'],
            $GLOBALS['ANILIST_CURL_CAPTURE_SINGLETONS'],
            $GLOBALS['ANILIST_CURL_SINK_CALLS']
        );
    }

    /**
     * Record one option matrix exactly as production passed it.
     *
     * @param array<int, mixed> $options
     */
    function anilistCaptureRecord(array $options): void
    {
        $rows = $GLOBALS['ANILIST_CURL_CAPTURE_MATRIX'] ?? [];
        $list = is_array($rows) === true ? $rows : [];
        $list[] = $options;
        $GLOBALS['ANILIST_CURL_CAPTURE_MATRIX'] = $list;
    }

    /**
     * One observed delivery of the production write sink.
     */
    function anilistCaptureCountSinkCall(int $bytes, int $accepted): void
    {
        $rows = $GLOBALS['ANILIST_CURL_SINK_CALLS'] ?? [];
        $list = is_array($rows) === true ? $rows : [];
        $list[] = ['bytes' => $bytes, 'accepted' => $accepted];
        $GLOBALS['ANILIST_CURL_SINK_CALLS'] = $list;
    }

    /**
     * Every matrix recorded since arming, oldest first.
     *
     * Re-narrowed on the way out rather than trusted: the store is a superglobal,
     * so the declared shapes below are what a caller may rely on.
     *
     * @return list<array<int, mixed>>
     */
    function anilistCaptureMatrix(): array
    {
        $rows = $GLOBALS['ANILIST_CURL_CAPTURE_MATRIX'] ?? [];

        if (is_array($rows) === false) {
            return [];
        }

        $matrix = [];

        foreach ($rows as $row) {
            if (is_array($row) === false) {
                continue;
            }

            $options = [];

            foreach ($row as $key => $value) {
                if (is_int($key) === false) {
                    continue;
                }

                $options[$key] = $value;
            }

            $matrix[] = $options;
        }

        return $matrix;
    }

    /**
     * The single-option handoffs recorded since arming (the POST body leg).
     *
     * @return list<array{option: int, value: mixed}>
     */
    function anilistCaptureSingletons(): array
    {
        $rows = $GLOBALS['ANILIST_CURL_CAPTURE_SINGLETONS'] ?? [];

        if (is_array($rows) === false) {
            return [];
        }

        $singletons = [];

        foreach ($rows as $row) {
            if (is_array($row) === false || isset($row['option']) === false) {
                continue;
            }

            $option = $row['option'];

            if (is_int($option) === false) {
                continue;
            }

            $singletons[] = ['option' => $option, 'value' => $row['value'] ?? null];
        }

        return $singletons;
    }

    /**
     * Per-invocation record of the production write sink: bytes handed to it
     * and the length it accepted back (0 is libcurl's abort signal).
     *
     * @return list<array{bytes: int, accepted: int}>
     */
    function anilistCaptureSinkCalls(): array
    {
        $rows = $GLOBALS['ANILIST_CURL_SINK_CALLS'] ?? [];

        if (is_array($rows) === false) {
            return [];
        }

        $calls = [];

        foreach ($rows as $row) {
            if (is_array($row) === false || isset($row['bytes'], $row['accepted']) === false) {
                continue;
            }

            $bytes = $row['bytes'];
            $accepted = $row['accepted'];

            if (is_int($bytes) === false || is_int($accepted) === false) {
                continue;
            }

            $calls[] = ['bytes' => $bytes, 'accepted' => $accepted];
        }

        return $calls;
    }
}
