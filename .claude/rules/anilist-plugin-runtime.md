---
description: Runtime conventions for the AniList plugin — transport law (blocking cURL is the default), 429 backoff with bounded caps, metadata persistence, timers
paths:
  - src/**/*.php
---

# AniList plugin runtime conventions

## HTTP

- **Blocking cURL is the shipped default transport.** `src/HttpClient.php`
  implements `src/HttpClientInterface.php` with a host-law transport choice
  (phlix-anilist-001, mirroring the host contract
  `phlix-server/src/Common/Http/EventLoopTls.php`): every request goes through
  `sendOnceCurl()` unless the cooperative path is proven safe for this exact
  call. This is deliberate — do NOT "fix" the default toward async-by-default,
  and do not churn the tests that pin the blocking posture.
- The cooperative `\Workerman\Http\Client` path (`sendOnceAsync()`) is valid
  ONLY with a proven workerman+coroutine context: a live Swoole coroutine
  (`cid > 0`) on a RUNNING Workerman worker whose runtime hooks carry
  `SWOOLE_HOOK_SLEEP` so the 1 ms tick yields, the vendor client class
  installed, and NOT the https-under-Workerman's-Swoole-loop regime the host
  registers as the blocking-cURL exception (`requiresBlockingCurl()`). Outside
  that gate there is nothing to yield to, and a spinning async wait could only
  false-timeout — a synchronous round-trip is both safe and required.
- HTTP 429 is retried transparently with bounded caps: `Retry-After` is obeyed
  only inside the floor/ceiling window (1 s floor — a zero-delay 429 never
  produces an instant re-ask; 60 s ceiling — above it the attempt falls back to
  the exponential ladder 2s/4s/8s), at most 3 retries, and a per-request wait
  bounded by `MAX_WAIT_SEC` measured against monotonic wall time. Backoff sleeps
  cooperatively via `\Workerman\Timer::sleep()` when available and fall back to
  a bounded blocking sleep outside a Workerman runtime.
- Both transports carry the same strict TLS law (verification on, peer-name
  pinned to the request host, HTTPS-only, no redirect following) and a bounded
  response-size ceiling; oversized or malformed bodies never reach the decoder.
- Failures throw `AniListApiException` (`src/AniListApiException.php`).

## Persistence

- Write metadata through the host `Phlix\Media\Library\ItemRepository::update()`
  with a `column => value` map; the blob lives in the `metadata_json` column.
- Merge with gap-fill semantics by default — never clobber existing fields.
  The one sanctioned exception: watchlist write-backs call
  `updateMediaItemMetadata()` with `incomingWins=true` (authoritative mode,
  M-ANILIST-01) because synced AniList fields are the source of truth for
  their own namespace — gap-fill alone could never move a stored status. In
  both modes an empty incoming value never contributes and never clears, and
  foreign namespaces (TMDB/IMDb) survive either way. Log write failures at
  `error` level rather than swallowing them.

## Timers and settings

- Periodic work reads `sync_interval_minutes` via `syncIntervalSeconds()` in
  `src/AniListPlugin.php`. The interval is clamped to 1..525600 minutes
  (one-minute floor, one-year ceiling) — at the parse boundary in
  `AniListSettings::fromArray()` and again in `syncIntervalSeconds()` itself, so
  no settings source can arm a zero, negative, or int-overflowing timer, and
  sub-one-minute values clamp UP to 1 minute (they do NOT revert to a default
  hour). `syncIntervalSeconds()` must never throw — it runs at boot in every
  forked worker. Do not arm `\Workerman\Timer::add()` with a hardcoded interval
  constant.
- The API token comes solely from the manual `access_token` setting — there is
  no AniList OAuth flow.
- `onEnable()` only wires services (no network, cannot throw at boot); the
  connect step is lazy in `ensureApi()`.
